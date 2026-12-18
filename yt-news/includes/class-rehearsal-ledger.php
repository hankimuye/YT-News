<?php
declare(strict_types=1);
namespace YTNews;
if (!defined('ABSPATH')) { exit; }

/**
 * Replay the bounded synthetic jobs by their zero-based frozen audience positions.
 * Reviews cover all outstanding positions. A manual run or scheduled tick
 * covers only the due prefix. Zero excludes, one survives the eligibility check.
 */
final class RehearsalLedger
{
    public const BATCH = 20;
    public const HOUR = 1000;
    public const LEASE = 120;
    private const RECOVERY = 'local-rehearsal-recovery-v1';
    private const RETRY_SECONDS = [1=>300, 2=>1800];
    private array $jobs = [];
    private bool $drill = false;
    private ?array $hold = null;
    private array $attempts = [];
    private array $retries = [];
    private string $state = 'empty';
    private int $generation = 0;
    private string $head = '';
    private string $last = '';
    private string $reviewed = '';
    private array $binding = [];

    public function __construct(private readonly string $campaign) {}

    private static function validTime(string $utc): bool
    {
        if (!preg_match('/\A[1-9][0-9]{3}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}\z/', $utc)) { return false; }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $utc, new \DateTimeZone('UTC'));
        return $date && $date->format('Y-m-d H:i:s') === $utc;
    }

    private static function validBinding(array $binding): bool
    {
        return array_keys($binding) === ['approval','due','total']
            && CampaignAudiencePlan::hex($binding['approval'])
            && is_string($binding['due']) && self::validTime($binding['due'])
            && is_int($binding['total']) && $binding['total'] > 0 && $binding['total'] <= CampaignAudiencePlan::MAX_RECIPIENTS;
    }

    public function binding(): array { return $this->binding; }
    public function generation(): int { return $this->generation; }

    /**
     * Allocate a single site batch in rounds. The input is already in rotating
     * cursor order. Stable sorting gives older work priority and preserves
     * that order for ties. The last slot can differ from the last transaction.
     */
    public static function plan(array $demand, int $capacity): ?array
    {
        if (count($demand) > self::BATCH || $capacity < 0 || $capacity > self::BATCH) { return null; }
        foreach ($demand as $id => $need) {
            if (!is_string($id) || !Campaigns::validId($id) || !is_array($need)
                || array_keys($need) !== ['count','since'] || !is_int($need['count'])
                || $need['count'] < 1 || $need['count'] > CampaignAudiencePlan::MAX_RECIPIENTS
                || !is_string($need['since']) || !self::validTime($need['since'])) { return null; }
        }
        uasort($demand, static fn(array $a, array $b): int => $a['since'] <=> $b['since']);
        $shares = [];
        $last = '';
        while ($capacity && $demand) {
            foreach ($demand as $id => $need) {
                $last = $id;
                $shares[$id] = ($shares[$id] ?? 0) + 1;
                if ($shares[$id] === $need['count']) { unset($demand[$id]); }
                if (--$capacity === 0) { break; }
            }
        }
        return compact('shares', 'last');
    }

    public function pending(): array
    {
        return array_keys(array_filter($this->jobs, static fn(string $state): bool =>
            $state === 'pending' || $state === 'retry'));
    }

    /** Earlier retries take priority. Break ties by original audience position. */
    public function due(string $now): array
    {
        if ($this->gate('run', $now) !== 'ok') { return []; }
        $retries = array_keys(array_filter($this->retries, static fn(string $time): bool => $time <= $now));
        usort($retries, fn(int $a, int $b): int =>
            ($this->retries[$a] <=> $this->retries[$b]) ?: ($a <=> $b));
        return array_merge($retries, array_keys($this->jobs, 'pending', true));
    }

    public function status(string $now): array
    {
        $due = $this->binding['due'];
        $counts = array_count_values($this->jobs);
        $retry = $this->retries ? min($this->retries) : null;
        $onlyRetries = !isset($counts['pending']) && $retry !== null;
        $activity = max($due, $this->reviewed);
        $opportunity = $onlyRetries ? max($activity, $retry) : $activity;
        $at = strtotime($now . ' UTC');
        return [
            'generation'=>$this->generation, 'state'=>$this->state, 'due'=>$due, 'since'=>$opportunity,
            'scheduled'=>$now < $due, 'late'=>$at - strtotime($opportunity . ' UTC') > 300,
            'stale'=>$at - strtotime($activity . ' UTC') > 86400,
            'drill'=>$this->drill, 'attempts'=>array_sum($this->attempts),
            'waiting'=>$onlyRetries && $retry > $now, 'next_retry'=>$retry, 'retry'=>count($this->retries),
            'failed'=>$counts['failed'] ?? 0, 'exhausted'=>$counts['exhausted'] ?? 0,
            'uncertain'=>$counts['uncertain'] ?? 0,
            'claimed'=>$counts['claimed'] ?? 0, 'in_progress'=>$counts['in_progress'] ?? 0,
            'recovery_kind'=>$this->hold['kind'] ?? null, 'position'=>$this->hold['position'] ?? null,
            'recovery_at'=>$this->hold['recovery_at'] ?? null,
            'recoverable'=>$this->hold !== null && $this->gate('recover', $now) === 'ok',
            'pending'=>$counts['pending'] ?? 0, 'simulated'=>$counts['simulated'] ?? 0,
            'excluded'=>$counts['excluded'] ?? 0, 'cancelled'=>$counts['cancelled'] ?? 0,
        ];
    }

    public function gate(string $action, string $now): string
    {
        if (!self::validTime($now) || $now < $this->last) { return 'blocked'; }
        $allowed = match ($this->state) {
            'empty'=>['stage','drill'],
            'ready'=>$this->drill ? ['run','tick','pause','stop'] : ['run','tick','pause','stop','claim','interrupt'],
            'paused'=>['resume','stop'], 'held'=>['stop','recover'], 'stopping'=>['recover'], default=>[],
        };
        if (!in_array($action, $allowed, true)) { return 'conflict'; }
        if ($action === 'recover') {
            return $now < $this->hold['recovery_at'] ? 'early' : 'ok';
        }
        if (in_array($action, ['run','tick','claim','interrupt'], true)) {
            $status = $this->status($now);
            if ($status['scheduled']) { return 'early'; }
            if ($status['stale']) { return 'stale'; }
            if ($status['waiting']) { return 'waiting'; }
        }
        return 'ok';
    }

    /** Correlate a hold and its disposition to the original test and frozen position. */
    private static function marker(string $kind, int $position, string $request, string $now, string $mask): ?array
    {
        $after = null;
        if ($mask === '1') {
            $after = gmdate('Y-m-d H:i:s', strtotime($now . ' UTC') + self::LEASE);
            if (!self::validTime($after)) { return null; }
        }
        return ['kind'=>$kind, 'position'=>$position, 'request_id'=>$request, 'recovery_at'=>$after];
    }

    /** Deterministic zero-network failures, selected once when staging the drill. */
    private static function outcome(int $ordinal, int $attempt): string
    {
        return match ($ordinal % 5) {
            0=>$attempt === 1 ? 'retry' : 'simulated',
            1=>'failed',
            2=>'uncertain',
            3=>isset(self::RETRY_SECONDS[$attempt]) ? 'retry' : 'exhausted',
            4=>'simulated',
        };
    }

    /**
     * Keep all existing masks byte-for-byte. Only stage, drill and resume
     * can span more than 100 positions. Store those decisions eight to a
     * byte, most significant bit first, within the 1 KiB journal ceiling.
     */
    private static function storeMask(string $mask): string
    {
        $length = strlen($mask);
        if ($length <= 100) { return $mask; }
        $bytes = '';
        foreach (str_split($mask, 8) as $bits) {
            $bytes .= chr(bindec(str_pad($bits, 8, '0')));
        }
        return 'b' . $length . ':' . base64_encode($bytes);
    }

    private static function readMask(string $stored): ?string
    {
        if (strlen($stored) <= 100 && preg_match('/\A[01]*\z/', $stored)) { return $stored; }
        if (!preg_match('~\Ab([1-9][0-9]{2,3}):([A-Za-z0-9+/]+={0,2})\z~', $stored, $parts)) { return null; }
        $length = (int) $parts[1];
        if ($length <= 100 || $length > CampaignAudiencePlan::MAX_RECIPIENTS) { return null; }
        $bytes = base64_decode($parts[2], true);
        if ($bytes === false || strlen($bytes) !== intdiv($length+7, 8)) { return null; }
        $bits = '';
        foreach (str_split($bytes) as $byte) { $bits .= sprintf('%08b', ord($byte)); }
        $mask = substr($bits, 0, $length);
        // Reject nonzero padding and alternate representations, even if a
        // record has a matching digest.
        return self::storeMask($mask) === $stored ? $mask : null;
    }

    /** The same transition constructs a new journal row and checks historical rows. */
    public function advance(string $action, string $now, int $actor, string $request, array $binding, string $mask): ?array
    {
        if ($this->gate($action, $now) !== 'ok' || !Campaigns::validId($this->campaign)
            || $actor < 1 || !Campaigns::validId($request) || !self::validBinding($binding)
            || ($this->generation && $binding !== $this->binding)
            || !preg_match('/\A[01]*\z/', $mask)) { return null; }

        $stage = $action === 'stage' || $action === 'drill';
        $batch = $action === 'run' || $action === 'tick';
        $interrupting = $action === 'claim' || $action === 'interrupt';
        $drill = $this->drill || $action === 'drill';
        $jobs = $stage ? array_fill(0, $binding['total'], 'pending') : $this->jobs;
        $pending = $stage ? array_keys($jobs) : ($batch || $interrupting ? $this->due($now) : $this->pending());
        $marker = $this->hold;
        $length = strlen($mask);
        if ($interrupting) {
            if ($length !== 1 || !$pending) { return null; }
            $marker = self::marker($action, $pending[0]+1, $request, $now, $mask);
            if (!$marker) { return null; }
        } elseif ($batch) {
            if ($length < 1 || $length > min(self::BATCH, count($pending))) { return null; }
        } elseif ($length !== ($stage || $action === 'resume' ? count($pending) : 0)) {
            return null;
        }
        $retries = $this->retries;
        $attempts = $this->attempts;
        $outcomes = [];
        foreach ($pending as $index=>$ordinal) {
            if ($action === 'stop') {
                $jobs[$ordinal] = 'cancelled';
                unset($retries[$ordinal]);
                continue;
            }
            if ($index >= $length) { break; }
            if ($mask[$index] === '0') {
                $jobs[$ordinal] = 'excluded';
                unset($retries[$ordinal]);
                continue;
            }
            if ($interrupting) {
                $jobs[$ordinal] = $action === 'claim' ? 'claimed' : 'in_progress';
                if ($action === 'interrupt') { $attempts[$ordinal] = 1; }
                break;
            }
            // Resume verifies eligibility but preserves the exact retry clock.
            if (!$batch) { continue; }
            unset($retries[$ordinal]);
            $attempt = $attempts[$ordinal] = ($attempts[$ordinal] ?? 0) + 1;
            $jobs[$ordinal] = $drill ? self::outcome($ordinal, $attempt) : 'simulated';
            if ($jobs[$ordinal] === 'retry') {
                $next = gmdate('Y-m-d H:i:s', strtotime($now . ' UTC') + self::RETRY_SECONDS[$attempt]);
                if (!self::validTime($next)) { return null; }
                $retries[$ordinal] = $next;
            }
            if ($drill) { $outcomes[] = [$ordinal, $attempt, $jobs[$ordinal]]; }
        }
        if ($action === 'recover') {
            // Expiry alone never releases work. A committed intent cannot return to pending.
            $jobs[$marker['position']-1] = $marker['kind'] === 'interrupt'
                ? 'uncertain' : ($this->state === 'stopping' ? 'cancelled' : 'pending');
        }
        $outstanding = $retries || in_array('pending', $jobs, true);
        $state = match ($action) {
            'stop'=>$this->hold ? 'stopping' : 'stopped',
            'recover'=>$this->state === 'stopping' ? 'stopped' : ($outstanding ? 'paused' : 'complete'),
            'claim','interrupt'=>$mask === '1' ? 'held' : ($outstanding ? 'ready' : 'complete'),
            'pause'=>'paused',
            default=>$outstanding ? 'ready' : 'complete',
        };
        $data = [
            'format'=>$drill ? 'local-rehearsal-drill-v1' : 'local-rehearsal-v1',
            'binding'=>$binding, 'previous'=>$this->head, 'mask'=>self::storeMask($mask),
        ];
        if ($marker) {
            $data['format'] = self::RECOVERY;
            $data['recovery'] = $marker;
        }
        if ($drill && $batch) { $data['outcomes'] = $outcomes; }
        $payload = CampaignAudiencePlan::encode($data);
        if ($payload === null || strlen($payload) > 1024) { return null; }
        $row = [
            'campaign_id'=>$this->campaign, 'generation'=>(string) ($this->generation + 1),
            'request_id'=>$request, 'actor_id'=>(string) $actor, 'action'=>$action, 'occurred_at'=>$now,
            'units'=>(string) ($batch || $action === 'interrupt' ? substr_count($mask, '1') : 0), 'payload'=>$payload,
        ];
        $encoded = CampaignAudiencePlan::encode($row);
        if ($encoded === null) { return null; }
        $this->head = hash('sha256', $encoded);
        $this->generation++;
        $this->last = $now;
        $this->binding = $binding;
        $this->jobs = $jobs;
        $this->drill = $drill;
        $this->hold = in_array($state, ['held','stopping'], true) ? $marker : null;
        $this->attempts = $attempts;
        $this->retries = $retries;
        $this->state = $state;
        // Staging an old approval must not silently renew it.
        if ($action === 'resume' || $batch || $interrupting) { $this->reviewed = $now; }
        return $row + ['digest'=>$this->head];
    }

    /** The site rate window can contain only part of the campaign history. */
    private static function validInterruption(array $row): bool
    {
        if (array_keys($row) !== ['campaign_id','generation','request_id','actor_id','action','occurred_at','units','payload']
            || !is_string($row['payload']) || strlen($row['payload']) > 1024
            || !is_string($row['request_id']) || !Campaigns::validId($row['request_id'])
            || !is_string($row['campaign_id']) || !Campaigns::validId($row['campaign_id'])
            || !is_string($row['actor_id']) || (string)(int)$row['actor_id'] !== $row['actor_id'] || (int)$row['actor_id'] < 1
            || !is_string($row['generation']) || (string)(int)$row['generation'] !== $row['generation']
            || (int)$row['generation'] < 2 || (int)$row['generation'] > 4294967295) { return false; }
        $data = json_decode($row['payload'], true, 5);
        $position = $data['recovery']['position'] ?? null;
        if (!is_array($data) || array_keys($data) !== ['format','binding','previous','mask','recovery']
            || $data['format'] !== self::RECOVERY || !CampaignAudiencePlan::hex($data['previous'])
            || !is_array($data['binding']) || !self::validBinding($data['binding'])
            || $row['occurred_at'] < $data['binding']['due']
            || !is_int($position) || $position < 1 || $position > $data['binding']['total']
            || !in_array($data['mask'], ['0','1'], true) || $row['units'] !== $data['mask']) { return false; }
        $expected = self::marker('interrupt', $position, $row['request_id'], $row['occurred_at'], $data['mask']);
        return $expected && $data['recovery'] === $expected && CampaignAudiencePlan::encode($data) === $row['payload'];
    }

    /** Site-wide rolling windows. A full page or unverifiable reservation cannot grant extra capacity. */
    public static function allowance(array $rows, string $now, ?string &$refresh = null, array $captures = []): ?int
    {
        $refresh = null;
        if (!self::validTime($now)) { return null; }
        if (count($rows) > self::HOUR) { return 0; }
        $at = strtotime($now . ' UTC');
        $reservations = [];
        foreach ($captures as $stamp) {
            if (!is_int($stamp) || $stamp < 1 || $stamp > $at) { return null; }
            $reservations[] = [$stamp, 1];
        }
        foreach ($rows as $row) {
            if (!is_array($row) || !is_string($row['occurred_at'] ?? null) || !is_string($row['units'] ?? null)) {
                return null;
            }
            $digest = $row['digest'] ?? null;
            unset($row['digest']);
            $raw = CampaignAudiencePlan::encode($row);
            if (!CampaignAudiencePlan::hex($digest) || !$raw || !hash_equals($digest, hash('sha256', $raw))
                || !in_array($row['action'] ?? null, ['run','tick','interrupt'], true) || !self::validTime($row['occurred_at'])
                || ($row['action'] === 'interrupt' && !self::validInterruption($row))
                || $row['occurred_at'] > $now || (string) (int) $row['units'] !== $row['units']
                || (int) $row['units'] < 0 || (int) $row['units'] > self::BATCH) { return null; }
            $units = (int) $row['units'];
            if (!$units) { continue; }
            $reservations[] = [strtotime($row['occurred_at'] . ' UTC'), $units];
        }
        $minute = $hour = 0;
        $minuteExpiry = $hourExpiry = PHP_INT_MAX;
        foreach ($reservations as [$when, $units]) {
            if ($at - $when < 60) {
                $minute += $units;
                $minuteExpiry = min($minuteExpiry, $when + 60);
            }
            if ($at - $when < 3600) {
                $hour += $units;
                $hourExpiry = min($hourExpiry, $when + 3600);
            }
        }
        if ($minute >= self::BATCH || $hour >= self::HOUR) {
            $refresh = gmdate('Y-m-d H:i:s', max($minute >= self::BATCH ? $minuteExpiry : 0,
                $hour >= self::HOUR ? $hourExpiry : 0));
            return 0;
        }
        return min(self::BATCH - $minute, self::HOUR - $hour);
    }

    /** Reject gaps, altered columns, unknown formats, illegal transitions and reordered events. */
    public function restore(array $row): ?self
    {
        if (!is_string($row['payload'] ?? null) || strlen($row['payload']) > 1024) { return null; }
        $data = json_decode($row['payload'], true, 5);
        if (!is_array($data['binding'] ?? null) || !is_string($data['mask'] ?? null)) { return null; }
        foreach (['action','occurred_at','actor_id','request_id'] as $column) {
            if (!is_string($row[$column] ?? null)) { return null; }
        }
        $mask = self::readMask($data['mask']);
        if ($mask === null) { return null; }
        $next = clone $this;
        $expected = $next->advance($row['action'], $row['occurred_at'], (int) $row['actor_id'],
            $row['request_id'], $data['binding'], $mask);
        return $row === $expected ? $next : null;
    }
}
