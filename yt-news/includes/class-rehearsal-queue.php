<?php
declare(strict_types=1);
namespace YTNews;
if (!defined('ABSPATH')) { exit; }

/**
 * Manual and scheduled zero-network simulations share one journal. One transactional event is both the
 * outcome of a batch and its site-wide budget reservation. There is deliberately
 * no dispatch hook or call between claiming work and recording its result.
 */
final class RehearsalQueue
{
    private readonly RehearsalStorage $storage;
    private readonly string $table;
    private const COLUMNS = 'campaign_id,generation,request_id,actor_id,action,occurred_at,units,
        IF(OCTET_LENGTH(payload)<=1024,payload,NULL) AS payload,digest';

    public function __construct(private $db, private Campaigns $campaigns, private CampaignAudience $audience,
        private CampaignApprovals $approvals)
    {
        $this->storage = new RehearsalStorage($db);
        $this->table = $db->prefix . 'yt_news_rehearsal_queue';
    }

    public static function allowed(): bool { return CampaignApprovals::allowed(); }
    public static function canRun(): bool { return self::allowed() && Access::can(Access::OPERATE); }
    public function ready(): bool { return self::allowed() && $this->storage->ready(); }

    public function initialize(string $campaign): bool
    {
        return Access::can(Access::SETUP) && self::allowed() && is_array($this->approvals->history($campaign))
            && $this->storage->initialize();
    }

    private static function binding(array|false|null $decision): ?array
    {
        if (!$decision || $decision['mode'] !== 'local-rehearsal-v1' || $decision['adapter'] !== 'disabled-v1'
            || $decision['batch'] !== RehearsalLedger::BATCH || $decision['per_minute'] !== RehearsalLedger::BATCH
            || $decision['per_hour'] !== RehearsalLedger::HOUR
            || !user_can($decision['actor'], Access::PREPARE) || !user_can($decision['actor'], Access::CONTROL)) { return null; }
        $raw = CampaignAudiencePlan::encode($decision);
        return $raw ? ['approval'=>hash('sha256', $raw), 'due'=>$decision['timing']['utc'], 'total'=>$decision['unique']] : null;
    }

    /** Read complete history in bounded pages. Never repair or skip an invalid event. */
    private function ledger(string $campaign, bool $lock): ?RehearsalLedger
    {
        $ledger = new RehearsalLedger($campaign);
        do {
            $rows = $this->db->get_results($this->db->prepare(
                'SELECT ' . self::COLUMNS . ' FROM %i WHERE campaign_id=%s AND generation>=%d ORDER BY generation LIMIT 128'
                . ($lock ? ' FOR UPDATE' : ''), $this->table, $campaign, $ledger->generation() ? $ledger->generation()+1 : 0
            ), ARRAY_A);
            if (!is_array($rows) || $this->db->last_error !== '') { return null; }
            foreach ($rows as $row) {
                $ledger = $ledger->restore($row);
                if (!$ledger) { return null; }
            }
        } while (count($rows) === 128);
        return $ledger;
    }

    /** Retired approvals leave counts visible and permit stop, never more simulation. */
    public function status(string $campaign): array|false|null
    {
        if (!Campaigns::validId($campaign) || !$this->ready()) { return false; }
        $old = $this->db->suppress_errors(true);
        try {
            $ledger = $this->ledger($campaign, false);
            if (!$ledger) { return false; }
            if (!$ledger->generation()) { return null; }
            $available = self::binding($this->approvals->history($campaign)) === $ledger->binding();
            $now = gmdate('Y-m-d H:i:s');
            $status = $ledger->status($now);
            $capacity = $refresh = null;
            if ($available && $status['state'] === 'ready' && !$status['scheduled'] && !$status['stale'] && !$status['waiting']) {
                $capacity = $this->allowance($now, false, $refresh);
            }
            return $status + compact('available', 'capacity', 'refresh');
        } finally { $this->db->suppress_errors($old); }
    }

    /**
     * Serialize all site operations with the existing privacy marker lock.
     * Verify the frozen inputs before any consistent read of current evidence.
     */
    private function checkInputs(string $id, array $decision, array $binding, array $positions, ?RehearsalWorker $worker): ?string
    {
        $db = $this->db;
        $prefix = $db->prefix . 'yt_news_';
        if ($db->get_var($db->prepare('SELECT id FROM %i WHERE id=%s FOR UPDATE', $prefix.'campaigns', $id)) !== $id
            || $db->last_error !== '') { return null; }
        $digest = $db->get_var($db->prepare('SELECT digest FROM %i WHERE campaign_id=%s FOR UPDATE',
            $prefix.'rehearsal_approvals', $id));
        if ($db->last_error !== '' || $digest !== $binding['approval']) { return null; }
        $intent = $decision['intent'];
        $counts = $this->audience->rehearsalEligibility($id, $intent['snapshot'], $intent['digest'], $positions, $worker);
        if ($counts === null || array_keys($counts) !== $positions || $this->approvals->history($id, $worker) !== $decision) { return null; }
        $campaign = $this->campaigns->find($id, $worker);
        if (!$campaign || !NewsletterMedia::unchanged($campaign['artifact']->images)) { return null; }
        return implode('', array_map(static fn(int $n): string => $n > 0 ? '1' : '0', $counts));
    }

    private function allowance(string $now, bool $lock, ?string &$refresh = null): ?int
    {
        $start = strtotime($now . ' UTC');
        $rows = $this->db->get_results($this->db->prepare(
            'SELECT ' . self::COLUMNS . " FROM %i FORCE INDEX (budget)
             WHERE occurred_at>%s AND (units>0 OR action IN ('run','tick')) ORDER BY occurred_at DESC LIMIT 1001" . ($lock ? ' FOR UPDATE' : ''),
            $this->table, gmdate('Y-m-d H:i:s', $start-3600)
        ), ARRAY_A);
        if (!is_array($rows) || $this->db->last_error !== '') { return null; }
        return RehearsalLedger::allowance($rows, $now, $refresh);
    }

    private function append(array $event, string $session): bool
    {
        $written = $this->db->query($this->db->prepare(
            'INSERT INTO %i (campaign_id,generation,request_id,actor_id,action,occurred_at,units,payload,digest)
             SELECT %s,%d,%s,%d,%s,%s,%d,%s,%s WHERE ' . Retirement::session_condition($session),
            $this->table, ...array_values($event)
        ));
        if ($written !== 1) { return false; }
        $saved = $this->db->get_row($this->db->prepare(
            'SELECT ' . self::COLUMNS . ' FROM %i WHERE request_id=%s FOR UPDATE', $this->table, $event['request_id']
        ), ARRAY_A);
        return $saved === $event && $this->db->last_error === '';
    }

    /** Require the exact displayed generation. A replay can never run a later batch. */
    public function apply(string $campaign, string $action, int $generation, string $request): string
    {
        if (!in_array($action, ['stage','drill','run','pause','resume','stop'], true)) { return 'blocked'; }
        return $this->execute($campaign, $action, $generation, $request, null);
    }

    /** Only an active, site-locked callback can ask for one automatic run. */
    public function opportunity(string $campaign, int $generation, RehearsalWorker $worker): string
    {
        if (!$worker->permits($campaign)) { return 'blocked'; }
        $ledger = $this->ledger($campaign, false);
        if (!$ledger || $ledger->generation() !== $generation) { return 'blocked'; }
        $gate = $ledger->gate('tick', gmdate('Y-m-d H:i:s'));
        if ($gate !== 'ok') { return $gate; }
        return $this->execute($campaign, 'tick', $generation, wp_generate_uuid4(), $worker);
    }

    private function authorized(string $campaign, string $action, int $actor, ?RehearsalWorker $worker): bool
    {
        if ($worker !== null) {
            return $action === 'tick' && $worker->permits($campaign) && $actor === $worker->operator()
                && $this->storage->ready() && (new Foundation($this->db))->readiness()['ready'];
        }
        return $action !== 'tick' && $actor === get_current_user_id() && $this->ready()
            && (!in_array($action, ['run','drill'], true) || self::canRun());
    }

    private function execute(string $campaign, string $action, int $generation, string $request, ?RehearsalWorker $worker): string
    {
        $start = hrtime(true);
        $actor = $worker ? $worker->operator() : get_current_user_id();
        if (!Campaigns::validId($campaign) || !Campaigns::validId($request) || $actor < 1 || $generation < 0
            || !$this->authorized($campaign, $action, $actor, $worker)) { return 'blocked'; }
        $batch = $action === 'run' || $action === 'tick';
        $check = !in_array($action, ['pause','stop'], true);
        $decision = $check ? $this->approvals->history($campaign, $worker) : null;
        $db = $this->db;
        $old = $db->suppress_errors(true);
        $keys = new SuppressionKeys($db);
        $started = false;
        try {
            $session = (string) $db->get_var('SELECT CONNECTION_ID()');
            if (!preg_match('/\A[1-9][0-9]{0,19}\z/', $session) || !$keys->acquire()
                || (string) $db->get_var('SELECT CONNECTION_ID()') !== $session
                || $db->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ') === false
                || $db->query('START TRANSACTION') === false) { return 'blocked'; }
            $started = true;
            $ledger = $this->ledger($campaign, true);
            if (!$ledger) { return 'blocked'; }
            $prior = $db->get_row($db->prepare(
                'SELECT campaign_id,generation,actor_id,action FROM %i WHERE request_id=%s FOR UPDATE', $this->table, $request
            ), ARRAY_A);
            if ($db->last_error !== '') { return 'blocked'; }
            if ($prior !== null) {
                return $prior['campaign_id'] === $campaign && (int) $prior['generation'] === $generation+1
                    && (int) $prior['actor_id'] === $actor && $prior['action'] === $action ? 'replay' : 'conflict';
            }
            if ($ledger->generation() !== $generation) { return 'conflict'; }
            $checkedAt = gmdate('Y-m-d H:i:s');
            $gate = $ledger->gate($action, $checkedAt);
            if ($gate !== 'ok') { return $gate; }
            $binding = $ledger->binding();
            $mask = '';
            if ($check) {
                $current = self::binding($decision);
                if (!$current || ($generation && $current !== $binding)) { return 'blocked'; }
                $binding = $current;
                $positions = $generation ? $ledger->pending() : range(0, $binding['total'] - 1);
                if ($batch) {
                    // Lock the site budget before touching recipients. Capacity can only
                    // increase while this connection holds the site lock and time advances.
                    $capacity = $this->allowance($checkedAt, true);
                    if ($capacity === null) { return 'blocked'; }
                    if (!$capacity) { return 'rate'; }
                    $positions = array_slice($ledger->due($checkedAt), 0, $capacity);
                }
                $mask = $this->checkInputs($campaign, $decision, $binding, $positions, $worker);
                if ($mask === null) { return 'blocked'; }
            }

            if (!$this->authorized($campaign, $action, $actor, $worker)
                || ($check && self::binding($decision) !== $binding)
                || (string) $db->get_var('SELECT CONNECTION_ID()') !== $session) { return 'blocked'; }
            $now = gmdate('Y-m-d H:i:s');
            // A retry can mature during the input check. Never apply a mask to
            // a different set of recipients, even when its length is unchanged.
            if ($now < $checkedAt || ($batch && array_slice($ledger->due($now), 0, count($positions)) !== $positions)) {
                return 'blocked';
            }
            $event = $ledger->advance($action, $now, $actor, $request, $binding, $mask);
            if (!$event || hrtime(true)-$start >= 20_000_000_000 || !$this->append($event, $session)
                || hrtime(true)-$start >= 20_000_000_000 || ($worker && !$worker->permits($campaign))
                || $db->query('COMMIT') === false) { return 'blocked'; }
            $started = false;
            return (string) $db->get_var('SELECT CONNECTION_ID()') === $session ? 'ok' : 'blocked';
        } finally {
            if ($started) { $db->query('ROLLBACK'); }
            $keys->release();
            $db->suppress_errors($old);
        }
    }
}
