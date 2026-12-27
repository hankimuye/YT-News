<?php
declare(strict_types=1);
namespace YTNews;
if (!defined('ABSPATH')) { exit; }

/** The caller owns the marker lock, transaction and connection checks. */
final class CampaignApprovalLocks
{
    /** Snapshot the core publication and permalink inputs before invoking site visibility filters.
     * Repeat only the SQL under lock. No WordPress content hooks run inside the approval transaction. */
    public static function articleState($db, array $campaign, bool $lock = false): ?array
    {
        if (empty($campaign['articles'])) { return []; }
        $ids = array_column($campaign['articles'], 'id');
        if (!$ids || count($ids) > NewsletterLayout::MAX_NODES) { return null; }
        sort($ids, SORT_NUMERIC);
        $slots = implode(',', array_fill(0, count($ids), '%d'));
        $sql = "SELECT ID,post_type,post_name,post_author,post_date,post_parent,post_modified_gmt
                FROM %i FORCE INDEX (PRIMARY) WHERE ID IN ($slots)
                AND post_type IN ('post','page') AND post_status='publish' AND post_password='' ORDER BY ID";
        $rows = $db->get_results($db->prepare($sql . ($lock ? ' FOR UPDATE' : ''), $db->posts, ...$ids), ARRAY_A);
        return $db->last_error === '' && is_array($rows) && array_map('intval', array_column($rows, 'ID')) === $ids
            ? $rows : null;
    }

    public static function reviewArticles($db, array $campaign, ?\WP_Error &$issue): ?array
    {
        $state = self::articleState($db, $campaign);
        $check = Campaigns::checkArticles($campaign);
        if ($check !== true || $state === null) {
            $issue = $check !== true ? $check : Campaigns::articleError();
            return null;
        }
        return $state;
    }

    private static function reader($db): \Closure
    {
        return static function (string $sql, ...$args) use ($db): ?array {
            $query = $db->prepare($sql . ' FOR UPDATE', ...$args);
            if (!is_string($query) || $query === '') { return null; }
            $rows = $db->get_results($query, ARRAY_A);
            return $db->last_error === '' && is_array($rows) ? $rows : null;
        };
    }

    /**
     * Call before the first consistent read in an InnoDB REPEATABLE READ
     * transaction. These are all locking reads. Roll back on any failure.
     */
    public static function acquire($db, array $ids): bool
    {
        $members = self::memberships($db, $ids);
        return $members !== null && self::evidence($db, $members);
    }

    private static function memberships($db, array $ids, bool $recheck=false): ?array
    {
        if (CampaignAudiencePlan::ids($ids) !== $ids) { return null; }
        $prefix = $db->prefix . 'yt_news_';
        $read = self::reader($db);

        $members = [];
        foreach ($ids as $list) {
            $active = $recheck ? "l.status IN ('active','archived')" : "l.status='active'";
            $purpose = $read(
                "SELECT l.id, p.version FROM %i l JOIN %i p ON p.list_id=l.id AND p.version=l.purpose_version
                 WHERE l.id=%d AND $active AND l.purpose_version>0",
                $prefix . 'lists', $prefix . 'purposes', $list
            );
            if ($purpose === null || count($purpose) !== 1) { return null; }

            // Exhaust each nonunique list_id range, including an empty one.
            // Each subscriber has at most one membership per list. Count
            // recipients only after the locked evidence is rechecked.
            $rows = $read(
                'SELECT subscriber_id FROM %i FORCE INDEX (list_id) WHERE list_id=%d LIMIT %d',
                $prefix . 'memberships', $list, Subscribers::MAX_SUBSCRIBERS + 1
            );
            if ($rows === null || count($rows) > Subscribers::MAX_SUBSCRIBERS) { return null; }
            foreach ($rows as $row) {
                $id = $row['subscriber_id'] ?? null;
                if (!is_string($id) || !Subscribers::valid_id($id)) { return null; }
                $members[$id][] = $list;
            }
        }

        return $members;
    }

    /**
     * Lock all inputs to SubscriberReview before the first consistent read.
     * A hold on another list can affect the decision. Exhaust the complete
     * subscriber_scope range for each identity, including gaps and list zero.
     */
    public static function subscribers($db, array $ids, bool $recheck=false): bool
    {
        $members = self::memberships($db, $ids, $recheck);
        if ($members===null || (!$members && !$recheck)) { return false; }
        return self::people($db,array_keys($members));
    }

    /** Lock every consent range for the selected people, including off-list holds. */
    public static function people($db,array $people): bool
    {
        sort($people, SORT_STRING);
        $prefix = $db->prefix . 'yt_news_';
        $read = self::reader($db);
        $pageSize = 1000;
        foreach (array_chunk($people, 100) as $batch) {
            $slots = implode(',', array_fill(0, count($batch), '%s'));
            $locked = $read(
                "SELECT id FROM %i FORCE INDEX (PRIMARY) WHERE id IN ($slots) ORDER BY id",
                $prefix . 'subscribers', ...$batch
            );
            if ($locked === null || array_column($locked, 'id') !== $batch) { return false; }

            $after = [];
            do {
                $cursor = $after
                    ? ' AND (subscriber_id,list_id,id) > (%s,CAST(%s AS UNSIGNED),CAST(%s AS UNSIGNED))'
                    : '';
                $events = $read(
                    "SELECT subscriber_id,list_id,id FROM %i FORCE INDEX (subscriber_scope)
                     WHERE subscriber_id IN ($slots)$cursor ORDER BY subscriber_id,list_id,id LIMIT %d",
                    $prefix . 'local_consent', ...[...$batch, ...$after, $pageSize]
                );
                if ($events === null) { return false; }
                if (count($events) < $pageSize) { break; }
                $last = end($events);
                $next = [$last['subscriber_id'] ?? '', $last['list_id'] ?? '', $last['id'] ?? ''];
                if (!in_array($next[0], $batch, true) || !ctype_digit((string)$next[1])
                    || !ctype_digit((string)$next[2]) || $next <= $after) { return false; }
                $after = $next;
            } while (true);
        }
        return true;
    }

    /** Lock consent for the caller's already locked list and membership pairs. */
    public static function evidence($db, array $members): bool
    {
        $prefix = $db->prefix . 'yt_news_';
        $read = self::reader($db);
        ksort($members, SORT_STRING);
        foreach ($members as $id => $lists) {
            $person = $read('SELECT status FROM %i WHERE id=%s', $prefix . 'subscribers', $id);
            if ($person === null || count($person) !== 1) { return false; }

            // subscriber_scope covers (subscriber_id,list_id,id). The zero
            // range holds site-wide withdrawals and holds for this identity.
            $globalCount = 0;
            foreach ([0, ...$lists] as $list) {
                $events = $read(
                    'SELECT kind,ref_id FROM %i FORCE INDEX (subscriber_scope)
                     WHERE subscriber_id=%s AND list_id=%d AND BINARY kind<>\'notice\' LIMIT %d',
                    $prefix . 'local_consent', $id, $list, 201 - $globalCount
                );
                if ($events === null || count($events) + $globalCount > 200) { return false; }
                if ($list === 0) { $globalCount = count($events); }

                // Legacy setup is optional. Touch it only for actual references.
                $refs = [];
                foreach ($events as $event) {
                    if ($event['kind'] !== 'legacy_grant') { continue; }
                    $ref = (int) $event['ref_id'];
                    if ($ref < 1 || (string) $ref !== (string) $event['ref_id']) { return false; }
                    $refs[$ref] = $ref;
                }
                if ($refs) {
                    sort($refs, SORT_NUMERIC);
                    $slots = implode(',', array_fill(0, count($refs), '%d'));
                    $legacy = $read(
                        "SELECT id FROM %i FORCE INDEX (PRIMARY) WHERE id IN ($slots) ORDER BY id",
                        $prefix . 'legacy_fixture', ...$refs
                    );
                    if ($legacy === null || count($legacy) !== count($refs)) { return false; }
                }
            }
        }
        return true;
    }
}
