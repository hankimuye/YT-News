<?php
declare(strict_types=1);
namespace YTNews;
if (!defined('ABSPATH')) { exit; }

/**
 * Replay the bounded synthetic jobs by their zero-based frozen audience positions.
 * Each event's mask covers the next pending positions in order. 0 excludes, 1
 * survives review (and only a run can turn that into a simulated completion).
 */
final class RehearsalLedger
{
    public const BATCH = 20;
    public const HOUR = 1000;
    private array $jobs = [];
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
            && is_int($binding['total']) && $binding['total'] > 0 && $binding['total'] <= CampaignAudiencePlan::MAX_MEMBERS;
    }

    public function binding(): array { return $this->binding; }
    public function generation(): int { return $this->generation; }

    public function pending(): array
    {
        return array_keys($this->jobs, 'pending', true);
    }

    public function status(string $now): array
    {
        $due = $this->binding['due'];
        $seconds = strtotime($now . ' UTC') - strtotime(max($due, $this->reviewed) . ' UTC');
        $counts = array_count_values($this->jobs);
        return [
            'generation'=>$this->generation, 'state'=>$this->state, 'due'=>$due,
            'scheduled'=>$now < $due, 'late'=>$seconds > 300, 'stale'=>$seconds > 86400,
            'pending'=>$counts['pending'] ?? 0, 'simulated'=>$counts['simulated'] ?? 0,
            'excluded'=>$counts['excluded'] ?? 0, 'cancelled'=>$counts['cancelled'] ?? 0,
        ];
    }

    public function gate(string $action, string $now): string
    {
        if (!self::validTime($now) || $now < $this->last) { return 'blocked'; }
        $allowed = match ($this->state) {
            'empty'=>['stage'], 'ready'=>['run','pause','stop'], 'paused'=>['resume','stop'], default=>[],
        };
        if (!in_array($action, $allowed, true)) { return 'conflict'; }
        if ($action === 'run') {
            $status = $this->status($now);
            if ($status['scheduled']) { return 'early'; }
            if ($status['stale']) { return 'stale'; }
        }
        return 'ok';
    }

    /** The same transition constructs a new journal row and checks historical rows. */
    public function advance(string $action, string $now, int $actor, string $request, array $binding, string $mask): ?array
    {
        if ($this->gate($action, $now) !== 'ok' || !Campaigns::validId($this->campaign)
            || $actor < 1 || !Campaigns::validId($request) || !self::validBinding($binding)
            || ($this->generation && $binding !== $this->binding)
            || !preg_match('/\A[01]*\z/', $mask)) { return null; }

        $jobs = $action === 'stage' ? array_fill(0, $binding['total'], 'pending') : $this->jobs;
        $pending = array_keys($jobs, 'pending', true);
        $length = strlen($mask);
        if ($action === 'run') {
            if ($length < 1 || $length > min(self::BATCH, count($pending))) { return null; }
        } elseif ($length !== (in_array($action, ['stage','resume'], true) ? count($pending) : 0)) {
            return null;
        }
        foreach ($pending as $index=>$ordinal) {
            if ($action === 'stop') { $jobs[$ordinal] = 'cancelled'; }
            if ($index >= $length) { continue; }
            if ($mask[$index] === '0') { $jobs[$ordinal] = 'excluded'; }
            elseif ($action === 'run') { $jobs[$ordinal] = 'simulated'; }
        }
        $state = match ($action) {
            'stop'=>'stopped', 'pause'=>'paused', default=>in_array('pending', $jobs, true) ? 'ready' : 'complete',
        };
        $payload = CampaignAudiencePlan::encode([
            'format'=>'local-rehearsal-v1', 'binding'=>$binding, 'previous'=>$this->head, 'mask'=>$mask,
        ]);
        if ($payload === null) { return null; }
        $row = [
            'campaign_id'=>$this->campaign, 'generation'=>(string) ($this->generation + 1),
            'request_id'=>$request, 'actor_id'=>(string) $actor, 'action'=>$action, 'occurred_at'=>$now,
            'units'=>(string) ($action === 'run' ? substr_count($mask, '1') : 0), 'payload'=>$payload,
        ];
        $encoded = CampaignAudiencePlan::encode($row);
        if ($encoded === null) { return null; }
        $this->head = hash('sha256', $encoded);
        $this->generation++;
        $this->last = $now;
        $this->binding = $binding;
        $this->jobs = $jobs;
        $this->state = $state;
        // Staging an old approval must not silently renew it.
        if ($action === 'resume' || $action === 'run') { $this->reviewed = $now; }
        return $row + ['digest'=>$this->head];
    }

    /** Site-wide rolling windows. A full page or unverifiable reservation cannot grant extra capacity. */
    public static function allowance(array $rows, string $now, ?string &$refresh = null): ?int
    {
        $refresh = null;
        if (!self::validTime($now)) { return null; }
        if (count($rows) > self::HOUR) { return 0; }
        $at = strtotime($now . ' UTC');
        $minute = $hour = 0;
        $minuteExpiry = $hourExpiry = PHP_INT_MAX;
        foreach ($rows as $row) {
            $digest = $row['digest'] ?? null;
            unset($row['digest']);
            $raw = CampaignAudiencePlan::encode($row);
            if (!CampaignAudiencePlan::hex($digest) || !$raw || !hash_equals($digest, hash('sha256', $raw))
                || $row['action'] !== 'run' || !self::validTime($row['occurred_at'])
                || $row['occurred_at'] > $now || (string) (int) $row['units'] !== $row['units']
                || (int) $row['units'] < 0 || (int) $row['units'] > self::BATCH) { return null; }
            $units = (int) $row['units'];
            if (!$units) { continue; }
            $when = strtotime($row['occurred_at'] . ' UTC');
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
        $next = clone $this;
        $expected = $next->advance($row['action'], $row['occurred_at'], (int) $row['actor_id'],
            $row['request_id'], $data['binding'], $data['mask']);
        return $row === $expected ? $next : null;
    }
}
