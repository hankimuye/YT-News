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
    private const WINDOW = RehearsalLedger::BATCH;
    private const BUDGET_NS = 20_000_000_000;
    private const PLAN_NS = 10_000_000_000;
    private array $totals = ['campaigns'=>0, 'positions'=>0, 'attempts'=>0];
    private static ?self $active = null;
    private static bool $newsletter = false;

    /** Share the site worker lock without delegating the rehearsal operator's permissions. */
    public static function forNewsletter($db, \Closure $work, int $seconds=0): bool
    {
        if (self::$newsletter || self::$active) { return false; }
        self::$newsletter=true;
        $session=null;
        $old=$db->suppress_errors(true);
        try {
            $session=self::acquire($db,$seconds);
            return $session!==null && $work($session)===true;
        } catch (\Throwable) { return false; }
        finally {
            if ($session!==null) { self::release($db); }
            $db->suppress_errors($old);
            self::$newsletter=false;
        }
    }
    private string $campaign = '';
    private ?CampaignAudience $audience = null;
    private bool $tablesChecked = false;
    private string $prefix = '';

    private function __construct(private $db, private array $settings, private string $session, private int $start, private string $guard) {}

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

    private static function identity($db, string $guard = ''): string
    {
        return hash_hmac('sha256', implode("\0", [DB_NAME, $db->prefix, home_url('/'), site_url('/'), $guard]), wp_salt('auth'));
    }

    private static function authorized($db, array $settings, ?string $guard = null): bool
    {
        $guard ??= RestoreGuard::automatic($db);
        if ($guard === null) { return false; }
        $id = $settings['actor'];
        return $settings['enabled'] && is_ssl() && !is_multisite() && !Foundation::retired()
            && hash_equals($settings['site'], self::identity($db, $guard))
            && user_can($id, Access::SETUP) && user_can($id, Access::PREPARE)
            && user_can($id, Access::CONTROL) && user_can($id, Access::OPERATE);
    }

    private static function lock($db): string
    {
        return 'ytnews_worker_' . substr(hash('sha256', DB_NAME . ':' . $db->prefix), 0, 44);
    }

    public static function owns($db, string $session): bool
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
        if (self::$newsletter || self::$active || !self::canManage()) { return false; }
        $old = $wpdb->suppress_errors(true);
        $session = null;
        try {
            $session = self::acquire($wpdb);
            if (!$session) { return false; }
            $raw = get_option(self::OPTION, false);
            $settings = self::settings($raw);
            if (!$settings || $settings['revision'] !== $revision || !self::current($wpdb, self::OPTION, $raw)) { return false; }
            if ($enable && (!RehearsalQueue::canRun() || !(new RehearsalStorage($wpdb))->ready()
                || !(new CampaignApprovalStorage($wpdb))->ready() || !RestoreGuard::enroll($wpdb, $session))) { return false; }
            $guard = $enable ? RestoreGuard::automatic($wpdb) : '';
            if ($guard === null) { return false; }
            $next = ['revision'=>wp_generate_uuid4(), 'enabled'=>$enable, 'actor'=>get_current_user_id(),
                'site'=>self::identity($wpdb, $guard), 'since'=>time()];
            if (!$enable) {
                // Disarm before requesting cleanup. An orphaned event cannot execute.
                if (!self::persist($wpdb, self::OPTION, $next)) { return false; }
                return is_int(wp_clear_scheduled_hook(self::HOOK, [], true)) && !wp_next_scheduled(self::HOOK);
            }
            if (!self::authorized($wpdb, $next, $guard)) { return false; }
            // A damaged heartbeat without a valid revision cannot be superseded
            // by a new settings ID. Keep it in place until both the trigger and
            // new authorization are confirmed under the site lock.
            $beat = get_option(self::HEARTBEAT, false);
            $bad = self::heartbeat($beat, $next['revision']) === null;
            // Replace only this plugin's recurring event, including any duplicates.
            if (!is_int(wp_clear_scheduled_hook(self::HOOK, [], true))
                || wp_schedule_event(time()+60, self::INTERVAL, self::HOOK, [], true) !== true
                || self::event() === null || !self::owns($wpdb, $session)
                || !self::current($wpdb, self::OPTION, $raw) || !self::authorized($wpdb, $next)
                || !self::persist($wpdb, self::OPTION, $next)
                || ($bad && (!self::owns($wpdb, $session) || self::event() === null
                    || !self::current($wpdb, self::HEARTBEAT, $beat) || !delete_option(self::HEARTBEAT)
                    || !self::current($wpdb, self::HEARTBEAT, false)))) {
                if (self::owns($wpdb, $session)) { wp_clear_scheduled_hook(self::HOOK, [], true); }
                return false;
            }
            return true;
        } finally {
            if ($session) { self::release($wpdb); }
            $wpdb->suppress_errors($old);
        }
    }

    /** Also rotate the settings revision on release to fence every earlier opt-in form. */
    public static function disarmForRestore(): bool
    {
        global $wpdb;
        if (!RestoreGuard::canManage()) { return false; }
        $raw = get_option(self::OPTION, false);
        if ($raw === false && get_option(RehearsalStorage::STATE, false) === false
            && self::current($wpdb, self::OPTION, false) && !wp_next_scheduled(self::HOOK)) { return true; }
        $settings = self::settings($raw);
        return $settings && self::configure(false, $settings['revision']);
    }

    /** Recheck the independent marker before committing each campaign or confirmation. */
    public function currentGuard(): bool
    {
        return self::$active === $this && RestoreGuard::automatic($this->db) === $this->guard;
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
        if ($raw === false || (is_array($raw) && is_string($raw['revision'] ?? null)
            && Campaigns::validId($raw['revision']) && $raw['revision'] !== $revision)) {
            return ['revision'=>$revision, 'last'=>null, 'campaign'=>'', 'result'=>'none'];
        }
        if (!is_array($raw) || ($raw['revision'] ?? null) !== $revision || !is_string($raw['campaign'] ?? null)
            || ($raw['campaign'] !== '' && !Campaigns::validId($raw['campaign']))
            || !in_array($raw['result'] ?? null, ['idle','processed','blocked','rate','waiting','scanning'], true)
            || !is_string($raw['last'] ?? null)
            || !preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}\z/', $raw['last'])) { return null; }
        // Earlier versions and an interrupted claim have no aggregate counts.
        $keys = ['revision','last','campaign','result'];
        if (array_keys($raw) !== $keys) {
            $keys = [...$keys,'campaigns','positions','attempts'];
            $notices = 0;
            if (array_keys($raw) === [...$keys,'confirmations','skipped']) {
                if (!is_int($raw['confirmations']) || !is_int($raw['skipped'])
                    || $raw['confirmations']<0 || $raw['skipped']<0) { return null; }
                $notices = $raw['confirmations']+$raw['skipped'];
                if ($notices<1 || $notices>ConfirmationRehearsal::WINDOW) { return null; }
            } elseif (array_keys($raw) !== $keys) { return null; }
            if (!is_int($raw['campaigns']) || !is_int($raw['positions']) || !is_int($raw['attempts'])
                || $raw['positions'] + ($raw['confirmations'] ?? 0) > RehearsalLedger::BATCH
                || $raw['campaigns'] < 0 || $raw['attempts'] < 0
                || $raw['campaigns'] > $raw['positions'] || $raw['attempts'] > $raw['positions']
                || ($raw['campaigns'] === 0) !== ($raw['positions'] === 0)
                || ($raw['result'] === 'processed') !== ($raw['positions'] > 0 || $notices > 0)
                || $raw['result'] === 'blocked') { return null; }
        }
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
        return compact('enabled','revision','next','last','result','healthy') + [
            'campaigns'=>$beat['campaigns'] ?? null, 'positions'=>$beat['positions'] ?? null,
            'attempts'=>$beat['attempts'] ?? null,
        ] + (isset($beat['confirmations']) ? ['confirmations'=>$beat['confirmations'], 'skipped'=>$beat['skipped']] : []);
    }

    public function operator(): int { return $this->settings['actor']; }

    /** No current-user switch. Authority exists only for this callback and the chosen campaign. */
    public function permits(string $campaign): bool
    {
        if (self::$active !== $this || $campaign === '' || $campaign !== $this->campaign
            || $this->prefix !== $this->db->prefix || !wp_doing_cron() || !doing_action(self::HOOK)
            || hrtime(true)-$this->start >= self::BUDGET_NS) { return false; }
        return $this->ownsOpportunity();
    }

    public function permitsNotices($db): bool
    {
        return self::$active === $this && $this->db === $db && $this->campaign === ''
            && $this->prefix === $db->prefix && wp_doing_cron() && doing_action(self::HOOK)
            && hrtime(true)-$this->start < self::PLAN_NS && $this->ownsOpportunity();
    }

    private function ownsOpportunity(): bool
    {
        // Check the current lock owner and both authoritative options in one
        // locking read. Cached settings cannot preserve a revoked authorization.
        $db = $this->db;
        $state = get_option(Foundation::STATE, false);
        if (!is_array($state) || ($state['phase'] ?? '') !== 'ready'
            || ($state['schema'] ?? null) !== Foundation::SCHEMA || ($state['dispatch_inhibited'] ?? null) !== true) {
            return false;
        }
        $row = $db->get_row($db->prepare(
            'SELECT w.option_value AS settings, f.option_value AS foundation FROM %i w JOIN %i f ON f.option_name=%s
             WHERE w.option_name=%s AND IS_USED_LOCK(%s)=CONNECTION_ID() AND '
                . Retirement::session_condition($this->session) . ' LOCK IN SHARE MODE',
            $db->options, $db->options, Foundation::STATE, self::OPTION, self::lock($db)
        ), ARRAY_A);
        return $db->last_error === '' && $row && $row['settings'] === maybe_serialize($this->settings)
            && $row['foundation'] === maybe_serialize($state) && self::authorized($db, $this->settings, $this->guard)
            && hrtime(true)-$this->start < self::BUDGET_NS;
    }

    /**
     * Only structure is shared across planning reads. The first locked read
     * of every share verifies all tables again after the evidence locks.
     * Never cache a permission, record, consent decision or media check here.
     */
    public function canRead(string $campaign, $db): bool
    {
        if ($db !== $this->db || !$this->audience || !$this->permits($campaign)) { return false; }
        if (!$this->tablesChecked) {
            if (!$this->audience->tablesReady() || !(new CampaignApprovalStorage($db))->ready()) { return false; }
            $this->tablesChecked = true;
        }
        return true;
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
        if (!self::authorized($db, $this->settings, $this->guard) || !$foundation->readiness()['ready']
            || !(new RehearsalStorage($db))->ready() || !(new CampaignApprovalStorage($db))->ready()) { return 'blocked'; }
        if (RehearsalRecovery::current($db) !== null) { return 'blocked'; }
        $this->prefix = $db->prefix;
        $notices = ConfirmationRehearsal::automatic($db, $this);
        if ($notices === null) { return 'blocked'; }
        if (array_sum($notices)>0) { $this->totals += $notices; }
        $rows = $this->candidates($cursor);
        if ($rows === null) { return 'blocked'; }
        $campaigns = new Campaigns($db, $foundation);
        $audience = $this->audience = new CampaignAudience($db, $foundation, $campaigns);
        $queue = new RehearsalQueue($db, $campaigns, $audience, new CampaignApprovals($db, $campaigns, $audience));
        $more = count($rows) > self::WINDOW;
        $state = $more ? 'scanning' : 'idle';
        $now = gmdate('Y-m-d H:i:s');
        $demand = $versions = [];
        $lastScanned = $cursor;
        foreach (array_slice($rows, 0, self::WINDOW) as $index=>$row) {
            $id = $row['campaign_id'];
            if (!Campaigns::validId($id) || hrtime(true)-$this->start >= self::BUDGET_NS) { return 'blocked'; }
            $this->campaign = $lastScanned = $id;
            $need = $queue->demand($id, (int) $row['generation'], $now, $this);
            if (is_array($need)) {
                $demand[$id] = $need;
                $versions[$id] = (int) $row['generation'];
            } elseif ($need === 'early' || $need === 'waiting') {
                if ($state === 'idle') { $state = 'waiting'; }
            } elseif ($need !== 'conflict') {
                // A held campaign has no claim on another campaign's slots.
                $state = 'blocked';
            }
            // Reserve the second half of a slow pass for the shares already
            // identified. A single read can exhaust even the hard budget.
            // In that case move on next minute without committing any work.
            $elapsed = hrtime(true)-$this->start;
            if ($elapsed >= self::BUDGET_NS) { $cursor = $lastScanned; return 'blocked'; }
            if ($elapsed >= self::PLAN_NS && $index+1 < count($rows)) {
                $more = true;
                if ($state !== 'blocked') { $state = 'scanning'; }
                break;
            }
        }
        if (!$demand) { $cursor = $lastScanned; return $state; }
        $capacity = $queue->remaining($this->campaign, $now, $this);
        if ($capacity === null) { return 'blocked'; }
        if ($capacity === 0) { return 'rate'; }
        $plan = RehearsalLedger::plan($demand, min($capacity, RehearsalLedger::BATCH - $notices['confirmations']));
        if (!$plan) { return 'blocked'; }

        // Each share commits separately. A manual operation may change the
        // generation or reduce capacity after planning. Never grow a share.
        foreach ($plan['shares'] as $id=>$limit) {
            // Never carry a planning or previous transaction check into a write.
            $this->tablesChecked = false;
            $this->campaign = $id;
            $result = $queue->opportunity($id, $versions[$id], $this, $limit);
            if ($result === 'rate') { return $this->totals['campaigns'] ? 'processed' : 'rate'; }
            $cursor = $id;
            if ($result === 'conflict') { continue; }
            if ($result === 'stale' || $result === 'held') { $state = 'blocked'; continue; }
            if (!is_array($result)) { return 'blocked'; }
            $this->totals['campaigns']++;
            $this->totals['positions'] += $result['positions'];
            $this->totals['attempts'] += $result['attempts'];
        }
        // Advance across a window of terminal records, even when only one
        // active campaign was found. For a full cycle, rotate the extra slot.
        $cursor = $more && count($plan['shares']) === count($demand) ? $lastScanned : $plan['last'];
        return $this->totals['campaigns'] ? 'processed' : $state;
    }

    public static function run(): void
    {
        global $wpdb;
        if (self::$newsletter || self::$active || !wp_doing_cron() || !doing_action(self::HOOK) || is_multisite() || Foundation::retired()) { return; }
        $start = hrtime(true);
        $old = $wpdb->suppress_errors(true);
        $session = null;
        try {
            $session = self::acquire($wpdb);
            if (!$session) { return; }
            $settings = self::settings(get_option(self::OPTION, false));
            if (!$settings || !$settings['enabled'] || !self::current($wpdb, self::OPTION, $settings) || !self::event()) { return; }
            $guard = RestoreGuard::automatic($wpdb);
            if ($guard === null || !hash_equals($settings['site'], self::identity($wpdb, $guard))) { return; }
            $raw = get_option(self::HEARTBEAT, false);
            $beat = self::heartbeat($raw, $settings['revision']);
            if (!$beat || !self::current($wpdb, self::HEARTBEAT, $raw)
                || ($beat['last'] && strtotime($beat['last'].' UTC') > time()-60)) { return; }
            $cursor = $beat['campaign'];
            // Claim this opportunity before processing. A crash leaves a short delay,
            // never a reason to replay an already committed journal event.
            $beat = ['revision'=>$settings['revision'], 'last'=>gmdate('Y-m-d H:i:s'), 'campaign'=>$cursor, 'result'=>'blocked'];
            if (!self::owns($wpdb, $session) || !self::persist($wpdb, self::HEARTBEAT, $beat)) { return; }
            self::$active = new self($wpdb, $settings, $session, $start, $guard);
            $beat['result'] = self::$active->process($cursor);
            if (isset(self::$active->totals['confirmations']) && $beat['result'] !== 'blocked') {
                $beat['result'] = 'processed';
            }
            $beat['campaign'] = $cursor;
            if ($beat['result'] !== 'blocked') { $beat += self::$active->totals; }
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
