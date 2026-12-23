<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/** Read individual and group delivery results, independently of later consent and sender changes. */
final class NewsletterDeliveryHistory
{
    public static function allowed(): bool
    {
        return ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET'
            && NewsletterSingle::allowed() && Access::can(Access::ACTIVITY);
    }

    /** The insertion order is stable even for attempts started in the same second. */
    public static function recent($db): array|false
    {
        return self::collect($db, null);
    }

    public static function forCampaigns($db, array $ids): array|false
    {
        if (count($ids) > 20) { return false; }
        foreach ($ids as $id) {
            if (!is_string($id) || !Campaigns::validId($id)) { return false; }
        }
        if (count(array_unique($ids)) !== count($ids)) { return false; }
        return self::collect($db, array_values($ids));
    }

    /** No option writes, current recipient resolution, mail hooks or queue preparation. */
    private static function collect($db, ?array $ids): array|false
    {
        global $wpdb;
        if ($db !== $wpdb || !self::allowed()) { return false; }
        $old = $db->suppress_errors(true);
        try {
            if (!RestoreGuard::open($db)) { return false; }
            if ($ids === []) { return []; }
            $prefix = NewsletterSingleRecord::PREFIX;
            $select = 'SELECT option_name,autoload,IF(OCTET_LENGTH(option_value)<='.NewsletterSingleRecord::MAX_BYTES.',option_value,NULL) AS record FROM %i ';
            if ($ids === null) {
                $sql = $db->prepare($select . 'WHERE option_name LIKE %s ORDER BY option_id DESC LIMIT 10',
                    $db->options, $db->esc_like($prefix) . '%');
            } else {
                $params = implode(',', array_fill(0, count($ids), '%s'));
                $keys = array_map(static fn($id) => $prefix . $id, $ids);
                $sql = $db->prepare($select . "WHERE option_name IN ($params)", $db->options, ...$keys);
            }
            $rows = $db->get_results($sql, ARRAY_A);
            if (!is_array($rows) || $db->last_error !== '') { return false; }
            if (!$rows) { return []; }
            $attempts = [];
            foreach ($rows as $row) {
                $key = $row['option_name'];
                $id = substr($key, strlen($prefix));
                if (!str_starts_with($key, $prefix) || !Campaigns::validId($id) || isset($attempts[$id])
                    || ($ids !== null && !in_array($id, $ids, true))) { return false; }
                $attempts[$id] = $row;
            }
            $campaigns = new Campaigns($db, new Foundation($db));
            if (!$campaigns->readiness() || !(new CampaignApprovalStorage($db, true))->ready()) { return false; }
            $results = self::resolve($db, $attempts);
            return self::allowed() && RestoreGuard::open($db) ? $results : false;
        } catch (\Throwable) { return false; }
        finally { $db->suppress_errors($old); }
    }

    /** A missing or damaged association never supplies a title, timestamp or successful outcome. */
    private static function resolve($db, array $attempts): array|false
    {
        $ids = array_keys($attempts);
        $params = implode(',', array_fill(0, count($ids), '%s'));
        $rows = $db->get_results($db->prepare(
            "SELECT a.campaign_id,a.snapshot_id,a.request_id,a.actor_id,a.approved_at,a.digest,
             IF(OCTET_LENGTH(a.payload)<=2048,a.payload,NULL) AS payload,
             c.id,c.subject,c.draft_revision,c.route_intent
             FROM %i a INNER JOIN %i c ON c.id=a.campaign_id AND c.state='draft'
             WHERE a.campaign_id IN ($params)",
             $db->prefix . 'yt_news_newsletter_approvals', $db->prefix . 'yt_news_campaigns', ...$ids
        ), ARRAY_A);
        if (!is_array($rows) || $db->last_error !== '') { return false; }
        $metadata = array_column($rows, null, 'id');
        $labels = RecordNames::campaignLabels($ids);
        if ($labels === false) { return false; }
        $results = [];
        foreach ($attempts as $id => $attempt) {
            $results[$id] = ['status'=>'invalid'];
            $row = $metadata[$id] ?? null;
            if (!$row || !in_array($row['route_intent'], ['wordpress', 'smtp'], true)) { continue; }
            $receipt = NewsletterApprovals::decodeHistory($id, $row);
            if (!$receipt || $receipt['revision'] !== (int)$row['draft_revision']) { continue; }
            $summary = NewsletterSingleRecord::summary($db, $receipt, $attempt);
            if (!$summary) { continue; }
            $results[$id] = $summary + ['revision'=>$receipt['revision'], 'name'=>$labels[$id] ?? $row['subject'],
                'route'=>$row['route_intent']];
        }
        return $results;
    }
}
