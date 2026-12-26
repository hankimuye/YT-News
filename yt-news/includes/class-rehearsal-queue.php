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
    /** Pre-lock approval reads for this one worker pass. Never used to authorize a commit. */
    private array $planned = [];
    private const COLUMNS = RehearsalBudget::COLUMNS;

    public function __construct(private $db, private Campaigns $campaigns, private CampaignAudience $audience,
        private CampaignApprovals $approvals)
    {
        $this->storage = new RehearsalStorage($db);
        $this->table = $db->prefix . 'yt_news_rehearsal_queue';
    }

    public static function allowed(): bool { return CampaignApprovals::allowed(); }
    /** Only alpha builds can initiate drills. Existing holds must still be recoverable. */
    public static function permitsAction(string $action): bool
    {
        return !in_array($action, ['init','drill','claim','interrupt'], true) || Foundation::alpha();
    }

    public static function canRun(): bool { return self::allowed() && Access::can(Access::OPERATE); }
    public static function canRecover(): bool { return self::canRun() && Access::can(Access::SETUP); }
    public function interruption(): string|false|null
    {
        if (!$this->ready()) { return false; }
        $old = $this->db->suppress_errors(true);
        try { return RehearsalRecovery::current($this->db); }
        finally { $this->db->suppress_errors($old); }
    }
    public function ready(): bool { return self::allowed() && $this->storage->ready(); }

    public function initialize(string $campaign): bool
    {
        return Access::can(Access::SETUP) && self::allowed() && RestoreGuard::open($this->db) && is_array($this->approvals->history($campaign))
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
            return $status + compact('available', 'capacity', 'refresh') + ['due_count'=>count($ledger->due($now))];
        } finally { $this->db->suppress_errors($old); }
    }

    /**
     * Read-only list projection. Replay the displayed campaigns in one ordered
     * stream. A bad chain makes only its own row unavailable. The status never
     * authorizes an action or returns an address, snapshot or message body.
     */
    public function summaries(array $ids): array
    {
        if (!$ids || count($ids) > 20 || get_option(RehearsalStorage::STATE, false) === false || !self::allowed()) { return []; }
        $ledgers = [];
        foreach ($ids as $id) {
            if (!is_string($id) || !Campaigns::validId($id) || isset($ledgers[$id])) { return []; }
            $ledgers[$id] = new RehearsalLedger($id);
        }
        $failure = array_fill_keys($ids, false);
        if (!$this->storage->ready()) { return $failure; }
        $db = $this->db;
        $old = $db->suppress_errors(true);
        try {
            $in = implode(',', array_fill(0, count($ids), '%s'));
            $last = '';
            $generation = 0;
            do {
                $rows = $db->get_results($db->prepare(
                    'SELECT ' . self::COLUMNS . " FROM %i WHERE campaign_id IN ($in)
                     AND (campaign_id>%s OR (campaign_id=%s AND generation>%d))
                     ORDER BY campaign_id,generation LIMIT 128",
                    array_merge([$this->table], $ids, [$last,$last,$generation])
                ), ARRAY_A);
                if (!is_array($rows) || $db->last_error !== '') { return $failure; }
                foreach ($rows as $row) {
                    $last = $row['campaign_id'];
                    $generation = (int) $row['generation'];
                    if (!array_key_exists($last, $ledgers)) { return $failure; }
                    $ledgers[$last] = $ledgers[$last]?->restore($row);
                }
            } while (count($rows) === 128);
            $now = gmdate('Y-m-d H:i:s');
            $result = $failure;
            $active = [];
            foreach ($ledgers as $id=>$ledger) {
                if (!$ledger) { continue; }
                if (!$ledger->generation()) { $result[$id] = null; continue; }
                $status = $ledger->status($now);
                $result[$id] = $status + ['available'=>false, 'capacity'=>null, 'refresh'=>null,
                    'due_count'=>count($ledger->due($now))];
                if ($status['state'] === 'ready') { $active[] = $id; }
            }
            if (!$active) { return $result; }
            $bindings = $this->summaryBindings($active);
            $capacity = $this->allowance($now, false, $refresh);
            foreach ($active as $id) {
                if (($bindings[$id] ?? null) !== $ledgers[$id]->binding()) { continue; }
                $result[$id]['available'] = true;
                if ($result[$id]['due_count']) {
                    $result[$id]['capacity'] = $capacity;
                    $result[$id]['refresh'] = $refresh;
                }
            }
            return $result;
        } finally { $db->suppress_errors($old); }
    }

    /** Check the frozen fingerprints together. Detail and execution still reopen all records. */
    private function summaryBindings(array $ids): array
    {
        if (!$this->approvals->ready() || !$this->audience->readiness()) { return []; }
        $prefix = $this->db->prefix . 'yt_news_';
        $in = implode(',', array_fill(0, count($ids), '%s'));
        $rows = $this->db->get_results($this->db->prepare(
            "SELECT a.campaign_id,a.actor_id,a.snapshot_id,a.digest,a.payload,
                    c.artifact_hash,c.artifact_digest,s.digest AS snapshot_digest
             FROM %i a JOIN %i c ON c.id=a.campaign_id JOIN %i s ON s.id=a.snapshot_id AND s.campaign_id=c.id
             WHERE a.campaign_id IN ($in) AND OCTET_LENGTH(a.payload)<=4096 AND c.state='draft'
               AND OCTET_LENGTH(c.artifact)<=%d AND SHA2(c.artifact,256)=c.artifact_hash
               AND OCTET_LENGTH(s.payload)<=%d AND SHA2(s.payload,256)=s.digest",
            array_merge([$prefix.'rehearsal_approvals',$prefix.'campaigns',$prefix.'audience_snapshots'],
                $ids, [CampaignArtifact::MAX_PAYLOAD,CampaignAudiencePlan::MAX_PAYLOAD])
        ), ARRAY_A);
        if (!is_array($rows) || $this->db->last_error !== '') { return []; }
        $bindings = [];
        foreach ($rows as $row) {
            if (!hash_equals($row['digest'], hash('sha256', $row['payload']))) { continue; }
            $a = json_decode($row['payload'], true, 8);
            $id = $row['campaign_id'];
            if (!is_array($a) || ($a['actor'] ?? null) !== (int) $row['actor_id']
                || ($a['intent']['campaign'] ?? null) !== $id || ($a['intent']['snapshot'] ?? null) !== $row['snapshot_id']
                || ($a['intent']['digest'] ?? null) !== $row['snapshot_digest']
                || ($a['artifact_hash'] ?? null) !== $row['artifact_hash'] || ($a['artifact'] ?? null) !== $row['artifact_digest']
                || !isset($a['mode'],$a['adapter'],$a['batch'],$a['per_minute'],$a['per_hour'],$a['timing']['utc'],$a['unique'])) { continue; }
            $bindings[$id] = self::binding($a);
        }
        return $bindings;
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
        if ($counts === null || array_keys($counts) !== $positions
            || $this->approvals->history($id, $worker, true) !== $decision) { return null; }
        return implode('', array_map(static fn(int $n): string => $n > 0 ? '1' : '0', $counts));
    }

    private function allowance(string $now, bool $lock, ?string &$refresh = null,
        ?RehearsalWorker $worker = null): ?int
    {
        return RehearsalBudget::remaining($this->db, $now, $lock, $refresh, $worker);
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
    public function apply(string $campaign, string $action, int $generation, string $request,
        int $limit = RehearsalLedger::BATCH): string
    {
        if (!self::permitsAction($action) || !in_array($action, ['stage','drill','run','pause','resume','stop','claim','interrupt','recover'], true)) { return 'blocked'; }
        if ($limit < 1 || $limit > RehearsalLedger::BATCH || ($action !== 'run' && $limit !== RehearsalLedger::BATCH)) {
            return 'blocked';
        }
        return $this->execute($campaign, $action, $generation, $request, null, $limit);
    }

    /** Planning reads never reserve capacity. Recheck the exact generation under lock. */
    public function demand(string $campaign, int $generation, string $now, RehearsalWorker $worker): array|string
    {
        if (!$worker->permits($campaign)) { return 'blocked'; }
        $ledger = $this->ledger($campaign, false);
        if (!$ledger) { return 'blocked'; }
        if ($ledger->generation() !== $generation) { return 'conflict'; }
        $gate = $ledger->gate('tick', $now);
        if ($gate !== 'ok') { return $gate; }
        // A revoked approval or a retired snapshot must not take the only
        // available slot from another campaign. Execution rechecks under lock.
        $decision = $this->approvals->history($campaign, $worker, true);
        if (self::binding($decision) !== $ledger->binding()) { return 'held'; }
        $this->planned[$campaign] = $decision;
        return ['count'=>count($ledger->due($now)), 'since'=>$ledger->status($now)['since']];
    }

    public function remaining(string $campaign, string $now, RehearsalWorker $worker): ?int
    {
        return $worker->permits($campaign) ? $this->allowance($now, false, worker: $worker) : null;
    }

    /** Only report counts when the journal commit is confirmed on this connection. */
    public function opportunity(string $campaign, int $generation, RehearsalWorker $worker, int $limit): array|string
    {
        if ($limit < 1 || $limit > RehearsalLedger::BATCH || !$worker->permits($campaign)) { return 'blocked'; }
        $result = $this->execute($campaign, 'tick', $generation, wp_generate_uuid4(), $worker, $limit, $counts);
        return $result === 'ok' ? $counts : $result;
    }

    private function authorized(string $campaign, string $action, int $actor, ?RehearsalWorker $worker): bool
    {
        if ($worker !== null) {
            return $action === 'tick' && $worker->permits($campaign) && $actor === $worker->operator()
                && $this->storage->ready() && (new Foundation($this->db))->readiness()['ready'];
        }
        return $action !== 'tick' && $actor === get_current_user_id() && $this->ready()
            && (!in_array($action, ['run','drill'], true) || self::canRun())
            && (!in_array($action, ['claim','interrupt','recover'], true) || self::canRecover());
    }

    private function execute(string $campaign, string $action, int $generation, string $request, ?RehearsalWorker $worker,
        int $limit = RehearsalLedger::BATCH, ?array &$counts = null): string
    {
        $start = hrtime(true);
        $actor = $worker ? $worker->operator() : get_current_user_id();
        if (!Campaigns::validId($campaign) || !Campaigns::validId($request) || $actor < 1 || $generation < 0
            || !$this->authorized($campaign, $action, $actor, $worker)) { return 'blocked'; }
        $interrupting = $action === 'claim' || $action === 'interrupt';
        $batch = $action === 'run' || $action === 'tick' || $interrupting;
        if ($interrupting) { $limit = 1; }
        $check = !in_array($action, ['pause','stop','recover'], true);
        // The planning and manual paths both compare a pre-lock decision
        // against the full record, frozen images and audience under lock.
        $decision = $worker ? ($this->planned[$campaign] ?? null) : ($check ? $this->approvals->history($campaign) : null);
        unset($this->planned[$campaign]);
        if ($worker && !$decision) { return 'blocked'; }
        // Resolving the approver's capabilities can read WordPress options.
        // Compare again after locking the evidence and before recording work.
        $current = $check ? self::binding($decision) : null;
        $db = $this->db;
        $old = $db->suppress_errors(true);
        $keys = new SuppressionKeys($db);
        $started = false;
        try {
            $session = (string) $db->get_var('SELECT CONNECTION_ID()');
            if (!preg_match('/\A[1-9][0-9]{0,19}\z/', $session) || !$keys->acquire()) { return 'blocked'; }
            // Reconcile manual work under the same site lock as a hold writer.
            // A plain SELECT inside REPEATABLE READ would freeze consent too early.
            $clear = !$batch || $worker !== null || RehearsalRecovery::current($db) === null;
            if ((string) $db->get_var('SELECT CONNECTION_ID()') !== $session
                || $db->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ') === false
                || $db->query('START TRANSACTION') === false) { return 'blocked'; }
            $started = true;
            $protect = !in_array($action, ['pause','stop'], true);
            if ($protect && !$worker && !RestoreGuard::open($db)) { return 'blocked'; }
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
            if ($action === 'recover' && RehearsalRecovery::current($db, true) !== $campaign) { return 'blocked'; }
            $binding = $ledger->binding();
            $mask = '';
            if ($check) {
                if (!$clear || !$current || ($generation && $current !== $binding)) { return 'blocked'; }
                $binding = $current;
                $positions = $generation ? $ledger->pending() : range(0, $binding['total'] - 1);
                if ($batch) {
                    // Lock the site budget before touching recipients. Capacity can only
                    // increase while this connection holds the site lock and time advances.
                    $capacity = $this->allowance($checkedAt, true, worker: $worker);
                    if ($capacity === null) { return 'blocked'; }
                    if (!$capacity) { return 'rate'; }
                    $positions = array_slice($ledger->due($checkedAt), 0, min($capacity, $limit));
                }
                $mask = $this->checkInputs($campaign, $decision, $binding, $positions, $worker);
                if ($mask === null) {
                    // No event attempted. Continue only after a verified rollback
                    // on the same connection, with the original worker fence.
                    if (!$worker || $db->last_error !== '' || $db->query('ROLLBACK') === false) { return 'blocked'; }
                    $started = false;
                    return $worker->permits($campaign) ? 'held' : 'blocked';
                }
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
                || !RehearsalRecovery::record($db, $event, $session)
                || (string) $db->get_var('SELECT CONNECTION_ID()') !== $session
                || (($interrupting || $action === 'recover') && !$this->authorized($campaign, $action, $actor, $worker))
                || hrtime(true)-$start >= 20_000_000_000 || ($worker && !$worker->permits($campaign))
                || ($protect && !($worker ? $worker->currentGuard() : RestoreGuard::open($db)))
                || $db->query('COMMIT') === false) { return 'blocked'; }
            $started = false;
            if ((string) $db->get_var('SELECT CONNECTION_ID()') !== $session) { return 'blocked'; }
            if ($interrupting || $action === 'recover') { RehearsalRecovery::invalidate(); }
            $counts = ['positions'=>strlen($mask), 'attempts'=>(int) $event['units']];
            return 'ok';
        } finally {
            if ($started) { $db->query('ROLLBACK'); }
            $keys->release();
            $db->suppress_errors($old);
        }
    }
}
