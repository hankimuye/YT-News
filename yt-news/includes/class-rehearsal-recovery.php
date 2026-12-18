<?php
declare(strict_types=1);
namespace YTNews;
if (!defined('ABSPATH')) { exit; }

/**
 * A single site-wide interruption. Both records live in the queue transaction.
 * Always read durable state directly. Neither cron nor a clock can release it.
 */
final class RehearsalRecovery
{
    private const KEY = 'yt_news_rehearsal_hold_v1';

    /** Check the indexed option on every worker reservation, even after a clean scan. */
    public static function unmarked($db, bool $lock): bool
    {
        $marker = $db->get_var($db->prepare(
            'SELECT option_name FROM %i WHERE option_name=%s' . ($lock ? ' FOR UPDATE' : ''), $db->options, self::KEY
        ));
        return $db->last_error === '' && $marker === null;
    }

    /** A missing or unreadable half of the pair must never reopen the site. */
    public static function current($db, bool $lock = false): string|false|null
    {
        $hold = $db->get_row($db->prepare(
            'SELECT option_name,autoload,IF(OCTET_LENGTH(option_value)<=160,option_value,NULL) AS marker
             FROM %i WHERE option_name=%s' . ($lock ? ' FOR UPDATE' : ''), $db->options, self::KEY
        ), ARRAY_A);
        if ($db->last_error !== '') { return false; }
        // Mask zero is an exclusion. Stop leaves a hold in place. Only a later
        // recovery in this same chain can retire the interrupted position.
        $table = $db->prefix . 'yt_news_rehearsal_queue';
        $rows = $db->get_results($db->prepare(
            "SELECT q.campaign_id,q.request_id,q.digest FROM %i q
             WHERE q.action IN ('claim','interrupt') AND LOCATE(%s,q.payload)=0 AND NOT EXISTS
             (SELECT 1 FROM %i r WHERE r.campaign_id=q.campaign_id AND r.generation>q.generation AND r.action='recover')
             LIMIT 2", $table, '"mask":"0"', $table
        ), ARRAY_A);
        if (!is_array($rows) || $db->last_error !== '') { return false; }
        if (!$rows && $hold === null) { return null; }
        if (count($rows) !== 1 || !$hold || $hold['option_name'] !== self::KEY || $hold['autoload'] !== 'no'
            || !is_string($hold['marker']) || !Campaigns::validId($rows[0]['campaign_id'])
            || !Campaigns::validId($rows[0]['request_id']) || !CampaignAudiencePlan::hex($rows[0]['digest'])
            || !hash_equals(self::marker($rows[0]), $hold['marker'])) { return false; }
        return $rows[0]['campaign_id'];
    }

    private static function marker(array $event): string
    {
        return implode('|', [$event['campaign_id'], $event['request_id'], $event['digest']]);
    }

    /** Called only after locked replay, a successful append and a verified read-back. */
    public static function record($db, array $event, string $session): bool
    {
        $action = $event['action'];
        if (!in_array($action, ['claim','interrupt','recover'], true)) { return true; }
        $payload = json_decode($event['payload'], true, 5);
        if (!isset($payload['recovery']['request_id']) || !Retirement::safe_table($db, $db->options)) { return false; }
        $fence = Retirement::session_condition($session);
        if ($action === 'recover') {
            $id = $payload['recovery']['request_id'];
            $original = $db->get_row($db->prepare(
                'SELECT campaign_id,request_id,digest FROM %i WHERE request_id=%s AND campaign_id=%s FOR UPDATE',
                $db->prefix . 'yt_news_rehearsal_queue', $id, $event['campaign_id']
            ), ARRAY_A);
            if (!$original || $db->last_error !== '') { return false; }
            $sql = $db->prepare("DELETE FROM %i WHERE option_name=%s AND BINARY option_value=%s AND $fence",
                $db->options, self::KEY, self::marker($original));
            $expected = null;
        } else {
            if ($payload['mask'] === '0') { return self::current($db, true) === null; }
            $sql = $db->prepare("INSERT INTO %i (option_name,option_value,autoload) SELECT %s,%s,'no' WHERE $fence",
                $db->options, self::KEY, self::marker($event));
            $expected = $event['campaign_id'];
        }
        return $db->query($sql) === 1 && self::current($db, true) === $expected;
    }

    public static function invalidate(): void
    {
        wp_cache_delete(self::KEY, 'options');
        wp_cache_delete('notoptions', 'options');
    }
}
