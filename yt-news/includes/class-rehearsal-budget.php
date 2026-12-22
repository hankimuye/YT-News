<?php
declare(strict_types=1);
namespace YTNews;
if (!defined('ABSPATH')) { exit; }

/**
 * One rolling allowance across campaign runs and local test captures.
 * Writers hold the same site lock and transaction as RehearsalQueue.
 * No address, newsletter body or live token belongs in the receipt window.
 */
final class RehearsalBudget
{
    public const COLUMNS = 'campaign_id,generation,request_id,actor_id,action,occurred_at,units,
        IF(OCTET_LENGTH(payload)<=1024,payload,NULL) AS payload,digest';
    private const RECEIPTS = 'yt_news_test_receipts_v1';
    private const TEST_MINUTE = 5;
    private const TEST_HOUR = 50;
    private const RESULTS = ['test_wordpress', 'test_smtp', 'test_failed', 'test_uncertain', 'test_accepted'];

    /** A bounded, self-checking list. A damaged row must never restore capacity. */
    private static function encode(array $rows): string
    {
        $data = json_encode($rows, JSON_THROW_ON_ERROR);
        return hash('sha256', $data) . '.' . $data;
    }

    private static function receipts($db, int $now, bool $lock): ?array
    {
        $record = $db->get_row($db->prepare(
            'SELECT option_name,autoload,IF(OCTET_LENGTH(option_value)<=8192,option_value,NULL) AS raw
             FROM %i WHERE option_name=%s' . ($lock ? ' FOR UPDATE' : ''),
            $db->options, self::RECEIPTS
        ), ARRAY_A);
        if ($db->last_error !== '') { return null; }
        if ($record === null) { return []; }
        if ($record['option_name'] !== self::RECEIPTS || $record['autoload'] !== 'no'
            || !is_string($record['raw'])) { return null; }
        $rows = json_decode(substr($record['raw'], 65), true, 4);
        if (!is_array($rows) || !$rows || !array_is_list($rows) || count($rows) > self::TEST_HOUR) { return null; }
        $last = 1;
        $seen = [];
        foreach ($rows as $row) {
            // Download receipts and older builds use three fields. Settings tests also keep a safe result.
            if (!is_array($row) || !array_is_list($row)
                || !(count($row) === 3 || (count($row) === 4 && in_array($row[3], self::RESULTS, true)))
                || !is_string($row[0]) || !Campaigns::validId($row[0]) || isset($seen[$row[0]])
                || !is_int($row[1]) || $row[1] < $last || $row[1] > $now
                || !CampaignAudiencePlan::hex($row[2])) { return null; }
            $seen[$row[0]] = true;
            $last = $row[1];
        }
        return hash_equals(self::encode($rows), $record['raw']) ? $rows : null;
    }

    /** Return only times, outcomes and slot usage. Reading does not expire or reserve a slot. */
    public static function testActivity($db): ?array
    {
        $now = time();
        $old = $db->suppress_errors(true);
        try { $rows = self::receipts($db, $now, false); }
        finally { $db->suppress_errors($old); }
        if ($rows === null) { return null; }

        $minute = $hour = 0;
        $entries = [];
        foreach (array_reverse($rows) as $row) {
            if ($row[1] <= $now - 3600) { break; }
            ++$hour;
            if ($row[1] > $now - 60) { ++$minute; }
            // A download or a confirmation rehearsal has no recorded mail result.
            if (!isset($row[3])) { continue; }
            $result = match ($row[3]) {
                'test_accepted'=>'accepted', 'test_failed'=>'failed', 'test_uncertain'=>'uncertain',
                'test_wordpress'=>'local-wordpress', 'test_smtp'=>'local-smtp',
            };
            $entries[] = ['time'=>$row[1], 'result'=>$result];
        }
        return ['entries'=>$entries, 'minute'=>$minute, 'hour'=>$hour,
            'minute_limit'=>self::TEST_MINUTE, 'hour_limit'=>self::TEST_HOUR];
    }

    /** Include even expired receipts still on disk when checking a restored backup. */
    public static function receiptProof($db): ?string
    {
        $rows = self::receipts($db, time(), false);
        return $rows === null ? null : hash('sha256', self::encode($rows));
    }

    private static function campaigns($db, int $now, bool $lock): ?array
    {
        $rows = $db->get_results($db->prepare(
            'SELECT ' . self::COLUMNS . " FROM %i FORCE INDEX (budget)
             WHERE occurred_at>%s AND (units>0 OR action IN ('run','tick','interrupt')) ORDER BY occurred_at DESC LIMIT 1001"
                . ($lock ? ' FOR UPDATE' : ''),
            $db->prefix . 'yt_news_rehearsal_queue', gmdate('Y-m-d H:i:s', $now-3600)
        ), ARRAY_A);
        return is_array($rows) && $db->last_error === '' ? $rows : null;
    }

    /** Used for both the estimate shown on a form and the locked execution check. */
    public static function remaining($db, string $now, bool $lock, ?string &$refresh = null,
        ?RehearsalWorker $worker = null): ?int
    {
        $at = strtotime($now . ' UTC');
        if ($at === false) { return null; }
        // Manual admission reconciles the journal before opening the transaction.
        // The worker reconciles it before planning. Use only locking reads until the
        // recipient evidence is locked, including on an installation with no hold.
        if (($lock || $worker) ? !RehearsalRecovery::unmarked($db, $lock) : RehearsalRecovery::current($db) !== null) {
            return null;
        }
        $tests = self::receipts($db, $at, $lock);
        $campaigns = self::campaigns($db, $at, $lock);
        if ($tests === null || $campaigns === null) { return null; }
        return RehearsalLedger::allowance($campaigns, $now, $refresh, array_column($tests, 1));
    }

    /** A repeated download may reuse its slot. A repeated Settings test returns only its saved result. */
    public static function reserveTest($db, int $now, string $session, string $request, string $binding,
        ?string $initial = null): int|string
    {
        if (!RestoreGuard::open($db) || !Campaigns::validId($request) || !CampaignAudiencePlan::hex($binding)) { return 503; }
        if ($initial !== null && !in_array($initial, self::RESULTS, true)) { return 503; }
        $all = self::receipts($db, $now, true);
        if ($all === null) { return 503; }
        $rows = [];
        $minute = 0;
        foreach ($all as $row) {
            if ($row[0] === $request) {
                if (!hash_equals($row[2], $binding)) { return 409; }
                if ($initial !== null) { return $row[3] ?? 409; }
                return isset($row[3]) ? 409 : 200;
            }
            if ($row[1] > $now-3600) { $rows[] = $row; }
            if ($row[1] > $now-60) { ++$minute; }
        }
        if ($minute >= self::TEST_MINUTE || count($rows) >= self::TEST_HOUR) { return 429; }

        $storage = new RehearsalStorage($db);
        if ($storage->absent()) {
            // A partially restored site can retain a hold without its queue table.
            if (!RehearsalRecovery::unmarked($db, true)) { return 503; }
        } else {
            if (!$storage->ready() || RehearsalRecovery::current($db, true) !== null) { return 503; }
            $campaigns = self::campaigns($db, $now, true);
            if ($campaigns === null) { return 503; }
            $capacity = RehearsalLedger::allowance($campaigns, gmdate('Y-m-d H:i:s', $now),
                $refresh, array_column($rows, 1));
            if ($capacity === null) { return 503; }
            if (!$capacity) { return 429; }
        }

        $rows[] = $initial === null ? [$request, $now, $binding] : [$request, $now, $binding, $initial];
        return self::store($db, $now, $session, $all, $rows);
    }

    /** Re-read under lock so completing one attempt cannot overwrite intervening reservations. */
    public static function finishTest($db, int $now, string $session, string $request, string $binding,
        string $result): int
    {
        if (!in_array($result, self::RESULTS, true)) { return 503; }
        $all = self::receipts($db, $now, true);
        foreach ($all ?? [] as $i=>$row) {
            if ($row[0] !== $request) { continue; }
            if (!hash_equals($row[2], $binding) || ($row[3] ?? '') !== 'test_uncertain') { return 409; }
            $rows = $all;
            $rows[$i][3] = $result;
            return self::store($db, $now, $session, $all, $rows);
        }
        return 503;
    }

    private static function store($db, int $now, string $session, array $all, array $rows): int
    {
        $value = self::encode($rows);
        $fence = Retirement::session_condition($session);
        $query = $all
            ? $db->prepare("UPDATE %i SET option_value=%s WHERE option_name=%s AND BINARY option_value=%s AND $fence",
                $db->options, $value, self::RECEIPTS, self::encode($all))
            : $db->prepare("INSERT INTO %i (option_name,option_value,autoload) SELECT %s,%s,'no' WHERE $fence",
                $db->options, self::RECEIPTS, $value);
        if ($db->query($query) !== 1 || self::receipts($db, $now, true) !== $rows) { return 503; }
        return 200;
    }

    public static function invalidate(): void
    {
        wp_cache_delete(self::RECEIPTS, 'options');
        wp_cache_delete('notoptions', 'options');
    }
}
