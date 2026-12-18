<?php
declare(strict_types=1);
namespace YTNews;
if (!defined('ABSPATH')) { exit; }

/** One opt-in site opportunity. The journal owns all job state and rate reservations. */
final class RehearsalWorker
{
    public const HOOK = 'yt_news_rehearsal_tick';
    private const INTERVAL = 'yt_news_rehearsal_minute';
    private const OPTION = 'yt_news_rehearsal_worker';
    private const HEARTBEAT = 'yt_news_rehearsal_heartbeat';
    private const WINDOW = 20;
    private static ?self $active = null;
    private string $campaign = '';

    private function __construct(private $db, private array $settings, private string $session, private int $start) {}

    public static function register(): void
    {
        add_filter('cron_schedules', static function (array $schedules): array {
            $schedules[self::INTERVAL] = ['interval'=>60, 'display'=>__('YT News rehearsal every minute', 'yt-news')];
            return $schedules;
        });
        add_action(self::HOOK, [self::class, 'run'], 10, 0);
    }

    public static function canManage(): bool
    {
        return is_ssl() && !is_multisite() && !Foundation::retired()
            && Access::can(Access::SETUP) && Access::can(Access::OPERATE) && Access::can(Access::CONTROL)
            && Access::can(Access::PREPARE);
    }

    private static function identity($db): string
    {
        return hash_hmac('sha256', implode("\0", [DB_NAME, $db->prefix, home_url('/'), site_url('/')]), wp_salt('auth'));
    }

    private static function authorized($db, array $settings): bool
    {
        $id = $settings['actor'];
        return $settings['enabled'] && is_ssl() && !is_multisite() && !Foundation::retired()
            && hash_equals($settings['site'], self::identity($db))
            && user_can($id, Access::SETUP) && user_can($id, Access::PREPARE)
            && user_can($id, Access::CONTROL) && user_can($id, Access::OPERATE);
    }

    private static function lock($db): string
    {
        return 'ytnews_worker_' . substr(hash('sha256', DB_NAME . ':' . $db->prefix), 0, 44);
    }

    private static function owns($db, string $session): bool
    {
        return (string) $db->get_var($db->prepare(
            'SELECT IS_USED_LOCK(%s)=CONNECTION_ID() AND ' . Retirement::session_condition($session), self::lock($db)
        )) === '1' && $db->last_error === '';
    }

    private static function acquire($db, int $seconds = 0): ?string
    {
        $session = (string) $db->get_var('SELECT CONNECTION_ID()');
        if (!preg_match('/\A[1-9][0-9]{0,19}\z/', $session)
            || (string) $db->get_var($db->prepare('SELECT GET_LOCK(%s,%d)', self::lock($db), $seconds)) !== '1') { return null; }
        if (self::owns($db, $session)) { return $session; }
        self::release($db);
        return null;
    }

    private static function release($db): void
    {
        $db->get_var($db->prepare('SELECT RELEASE_LOCK(%s)', self::lock($db)));
    }

    /** Refuse cached decisions that no longer match their authoritative site option. */
    private static function current($db, string $name, mixed $expected): bool
    {
        $raw = $db->get_var($db->prepare('SELECT option_value FROM %i WHERE option_name=%s LOCK IN SHARE MODE', $db->options, $name));
        return $db->last_error === '' && ($expected === false ? $raw === null : $raw === maybe_serialize($expected));
    }

    private static function persist($db, string $name, array $value): bool
    {
        update_option($name, $value, false);
        return get_option($name, false) === $value && self::current($db, $name, $value);
    }

    private static function settings(mixed $value): ?array
    {
        if ($value === false) {
            return ['revision'=>'none', 'enabled'=>false, 'actor'=>0, 'site'=>'', 'since'=>0];
        }
        if (!is_array($value) || array_keys($value) !== ['revision','enabled','actor','site','since']
            || !is_string($value['revision']) || !Campaigns::validId($value['revision']) || !is_bool($value['enabled'])
            || !is_int($value['actor']) || $value['actor'] < ($value['enabled'] ? 1 : 0)
            || !CampaignAudiencePlan::hex($value['site']) || !is_int($value['since']) || $value['since'] < 1) { return null; }
        return $value;
    }

    private static function event(): ?int
    {
        $event = wp_get_scheduled_event(self::HOOK);
        return $event && $event->schedule === self::INTERVAL && ($event->interval ?? null) === 60
            && $event->args === [] && is_int($event->timestamp) && $event->timestamp > 0 ? $event->timestamp : null;
    }

    /** Signed settings use a revision independent of the campaign being viewed. */
    public static function configure(bool $enable, string $revision): bool
    {
        global $wpdb;
        if (self::$active || !self::canManage()) { return false; }
        $old = $wpdb->suppress_errors(true);
        $session = null;
        try {
            $session = self::acquire($wpdb);
            if (!$session) { return false; }
            $raw = get_option(self::OPTION, false);
            $settings = self::settings($raw);
            if (!$settings || $settings['revision'] !== $revision || !self::current($wpdb, self::OPTION, $raw)) { return false; }
            $next = ['revision'=>wp_generate_uuid4(), 'enabled'=>$enable, 'actor'=>get_current_user_id(),
                'site'=>self::identity($wpdb), 'since'=>time()];
            if (!$enable) {
                // Disarm before requesting cleanup. An orphaned event cannot execute.
                if (!self::persist($wpdb, self::OPTION, $next)) { return false; }
                return is_int(wp_clear_scheduled_hook(self::HOOK, [], true)) && !wp_next_scheduled(self::HOOK);
            }
            if (!self::authorized($wpdb, $next) || !RehearsalQueue::canRun()
                || !(new RehearsalStorage($wpdb))->ready() || !(new CampaignApprovalStorage($wpdb))->ready()) { return false; }
            // Replace only this plugin's recurring event, including any duplicates.
            if (!is_int(wp_clear_scheduled_hook(self::HOOK, [], true))
                || wp_schedule_event(time()+60, self::INTERVAL, self::HOOK, [], true) !== true
                || self::event() === null || !self::owns($wpdb, $session)
                || !self::current($wpdb, self::OPTION, $raw) || !self::authorized($wpdb, $next)
                || !self::persist($wpdb, self::OPTION, $next)) {
                if (self::owns($wpdb, $session)) { wp_clear_scheduled_hook(self::HOOK, [], true); }
                return false;
            }
            return true;
        } finally {
            if ($session) { self::release($wpdb); }
            $wpdb->suppress_errors($old);
        }
    }

    public static function deactivate(): void
    {
        global $wpdb;
        // Invalidate even a signed first-time opt-in form still open in a tab.
        // Wait for the active site callback, but still disarm on lock failure.
        $old = $wpdb->suppress_errors(true);
        $session = null;
        try {
            if (get_option(RehearsalStorage::STATE, false) !== false || get_option(self::OPTION, false) !== false) {
                $session = self::acquire($wpdb, 3);
                self::persist($wpdb, self::OPTION, ['revision'=>wp_generate_uuid4(), 'enabled'=>false, 'actor'=>0,
                    'site'=>self::identity($wpdb), 'since'=>time()]);
            }
            wp_clear_scheduled_hook(self::HOOK, [], true);
        } finally {
            if ($session) { self::release($wpdb); }
            $wpdb->suppress_errors($old);
        }
    }

    private static function heartbeat(mixed $raw, string $revision): ?array
    {
        if ($raw === false || (is_array($raw) && ($raw['revision'] ?? null) !== $revision)) {
            return ['revision'=>$revision, 'last'=>null, 'campaign'=>'', 'result'=>'none'];
        }
        if (!is_array($raw) || !is_string($raw['campaign'] ?? null)
            || ($raw['campaign'] !== '' && !Campaigns::validId($raw['campaign']))
            || !in_array($raw['result'] ?? null, ['idle','processed','blocked','rate','waiting','scanning'], true)
            || !is_string($raw['last'] ?? null)
            || !preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}\z/', $raw['last'])) { return null; }
        $at = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $raw['last'], new \DateTimeZone('UTC'));
        return $at && $at->format('Y-m-d H:i:s') === $raw['last'] ? $raw : null;
    }

    public static function report(): array
    {
        global $wpdb;
        $settings = self::settings(get_option(self::OPTION, false));
        $revision = $settings['revision'] ?? 'none';
        $enabled = $settings['enabled'] ?? false;
        $beat = self::heartbeat(get_option(self::HEARTBEAT, false), $revision);
        $last = $beat['last'] ?? null;
        $result = $beat['result'] ?? 'none';
        $event = self::event();
        $next = $event ? gmdate('Y-m-d H:i:s', $event) : null;
        $activity = $last ? strtotime($last . ' UTC') : ($settings['since'] ?? 0);
        $healthy = $settings !== null && (!$enabled ? !$event : ($beat && self::authorized($wpdb, $settings)
            && $event && $event >= time()-300 && $activity <= time() && $activity >= time()-300 && $result !== 'blocked'));
        return compact('enabled','revision','next','last','result','healthy');
    }

    public function operator(): int { return $this->settings['actor']; }

    /** No current-user switch. Authority exists only for this callback and the chosen campaign. */
    public function permits(string $campaign): bool
    {
        return self::$active === $this && $campaign !== '' && $campaign === $this->campaign
            && wp_doing_cron() && doing_action(self::HOOK) && hrtime(true)-$this->start < 20_000_000_000
            && self::owns($this->db, $this->session) && self::current($this->db, self::OPTION, $this->settings)
            && self::authorized($this->db, $this->settings);
    }

    /** Bounded round-robin scan by campaign key, wrapping at most once. */
    private function candidates(string $after): ?array
    {
        $table = $this->db->prefix . 'yt_news_rehearsal_queue';
        $rows = [];
        $limit = self::WINDOW + 1;
        foreach (['>', '<='] as $op) {
            if ($op === '<=' && ($after === '' || count($rows) === $limit)) { break; }
            $page = $this->db->get_results($this->db->prepare(
                "SELECT q.campaign_id,q.generation FROM %i q WHERE q.campaign_id $op %s
                 AND q.action NOT IN ('stop','pause')
                 AND q.generation=(SELECT MAX(j.generation) FROM %i j WHERE j.campaign_id=q.campaign_id)
                 ORDER BY q.campaign_id LIMIT %d", $table, $after, $table, $limit-count($rows)
            ), ARRAY_A);
            if (!is_array($page) || $this->db->last_error !== '') { return null; }
            $rows = array_merge($rows, $page);
        }
        return $rows;
    }

    private function process(string &$cursor): string
    {
        $db = $this->db;
        $foundation = new Foundation($db);
        if (!self::authorized($db, $this->settings) || !$foundation->readiness()['ready']
            || !(new RehearsalStorage($db))->ready() || !(new CampaignApprovalStorage($db))->ready()) { return 'blocked'; }
        $rows = $this->candidates($cursor);
        if ($rows === null) { return 'blocked'; }
        $campaigns = new Campaigns($db, $foundation);
        $audience = new CampaignAudience($db, $foundation, $campaigns);
        $queue = new RehearsalQueue($db, $campaigns, $audience, new CampaignApprovals($db, $campaigns, $audience));
        $state = count($rows) > self::WINDOW ? 'scanning' : 'idle';
        foreach (array_slice($rows, 0, self::WINDOW) as $row) {
            if (!Campaigns::validId($row['campaign_id']) || hrtime(true)-$this->start >= 20_000_000_000) { return 'blocked'; }
            $this->campaign = $cursor = $row['campaign_id'];
            $result = $queue->opportunity($cursor, (int) $row['generation'], $this);
            if ($result === 'ok') { return 'processed'; }
            if ($result === 'rate') { return 'rate'; }
            if ($result === 'conflict') { continue; }
            if ($result === 'early' || $result === 'waiting') {
                if ($state === 'idle') { $state = 'waiting'; }
                continue;
            }
            if ($result === 'stale') { $state = 'blocked'; continue; }
            // On ambiguous storage failure, never start another batch in this opportunity.
            return 'blocked';
        }
        return $state;
    }

    public static function run(): void
    {
        global $wpdb;
        if (self::$active || !wp_doing_cron() || !doing_action(self::HOOK) || is_multisite() || Foundation::retired()) { return; }
        $start = hrtime(true);
        $old = $wpdb->suppress_errors(true);
        $session = null;
        try {
            $session = self::acquire($wpdb);
            if (!$session) { return; }
            $settings = self::settings(get_option(self::OPTION, false));
            if (!$settings || !$settings['enabled'] || !self::current($wpdb, self::OPTION, $settings) || !self::event()) { return; }
            $raw = get_option(self::HEARTBEAT, false);
            $beat = self::heartbeat($raw, $settings['revision']);
            if (!$beat || !self::current($wpdb, self::HEARTBEAT, $raw)
                || ($beat['last'] && strtotime($beat['last'].' UTC') > time()-60)) { return; }
            $cursor = $beat['campaign'];
            // Claim this opportunity before processing. A crash leaves a short delay,
            // never a reason to replay an already committed journal event.
            $beat = ['revision'=>$settings['revision'], 'last'=>gmdate('Y-m-d H:i:s'), 'campaign'=>$cursor, 'result'=>'blocked'];
            if (!self::owns($wpdb, $session) || !self::persist($wpdb, self::HEARTBEAT, $beat)) { return; }
            self::$active = new self($wpdb, $settings, $session, $start);
            $beat['result'] = self::$active->process($cursor);
            $beat['campaign'] = $cursor;
            if (self::owns($wpdb, $session) && self::current($wpdb, self::OPTION, $settings)) {
                self::persist($wpdb, self::HEARTBEAT, $beat);
            }
        } catch (\Throwable $e) {
            // Preserve the fail-closed heartbeat without persisting exception details or retrying.
        } finally {
            self::$active = null;
            if ($session) { self::release($wpdb); }
            $wpdb->suppress_errors($old);
        }
    }
}
