<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/**
 * Site-local display names are independent of the content history and approved
 * campaign bytes. A non-autoloaded option per renamed item provides a unique
 * key on existing installations, including the first concurrent rename.
 */
final class RecordNames
{
    private const PREFIX = 'yt_news_record_name_v1_';

    public static function validTarget(string $kind, string $id): bool
    {
        return match ($kind) {
            'newsletter' => (int) $id > 0 && (string) (int) $id === $id,
            'campaign' => Campaigns::validId($id),
            default => false,
        };
    }

    private static function validName(string $name): bool
    {
        return strlen($name) <= 640 && preg_match('/\A[^<>\p{Cc}\p{Zl}\p{Zp}]{1,160}\z/u', $name) === 1
            && preg_match('/[^\p{Z}\p{C}]/u', $name) === 1;
    }

    private static function key(string $kind, string $id): string
    {
        return self::PREFIX . $kind . '_' . $id;
    }

    /** Read directly so stale WordPress option caches cannot authorize an overwrite. */
    private static function stored(string $key): array|false|null
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT option_name, IF(OCTET_LENGTH(option_value)<=4096, option_value, NULL) AS raw, autoload
             FROM %i WHERE option_name=%s', $wpdb->options, $key
        ), ARRAY_A);
        if ($wpdb->last_error !== '') { return false; }
        if ($row === null) { return null; }
        return self::decode($key, $row);
    }

    /** Resolve a page of private campaign labels without reading any newsletter bodies. */
    public static function campaignLabels(array $ids): array|false
    {
        global $wpdb;
        if (!$ids) { return []; }
        if (count($ids)>20 || !Access::can(Access::PREPARE) || !is_ssl() || is_multisite() || Foundation::retired()) {
            return false;
        }
        $keys = [];
        foreach ($ids as $id) {
            if (!is_string($id) || !Campaigns::validId($id)) { return false; }
            $keys[self::key('campaign', $id)] = $id;
        }
        $params = implode(',', array_fill(0, count($keys), '%s'));
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT option_name, IF(OCTET_LENGTH(option_value)<=4096, option_value, NULL) AS raw, autoload
             FROM %i WHERE option_name IN ($params)", $wpdb->options, ...array_keys($keys)
        ), ARRAY_A);
        if ($wpdb->last_error !== '' || !is_array($rows)) { return false; }
        $out = [];
        foreach ($rows as $row) {
            $key = $row['option_name'];
            if (!isset($keys[$key])) { return false; }
            $out[$keys[$key]] = self::decode($key, $row)['name'] ?? null;
        }
        return $out;
    }

    private static function decode(string $key, array $row): array|false
    {
        if ($row['option_name'] !== $key || $row['autoload'] !== 'no' || !is_string($row['raw'])) { return false; }
        $data = json_decode($row['raw'], true, 4);
        if (!is_array($data) || array_keys($data) !== ['key','name','version','actor','utc']
            || $data['key'] !== $key || !is_string($data['name']) || !self::validName($data['name'])
            || !is_string($data['version']) || !Campaigns::validId($data['version'])
            || !is_int($data['actor']) || $data['actor'] < 1 || !is_string($data['utc'])
            || json_encode($data) !== $row['raw']) { return false; }
        return ['name'=>$data['name'], 'version'=>$data['version'], 'raw'=>$row['raw']];
    }

    /** The caller has already loaded the authorized draft or campaign summary. */
    public static function read(string $kind, string $id, string $fallback): array
    {
        global $wpdb;
        $unavailable = ['name'=>$fallback, 'version'=>''];
        if (!self::validTarget($kind, $id) || !is_ssl() || is_multisite() || Foundation::retired()
            || !(Access::can(Access::PREPARE) || ($kind === 'newsletter' && Access::can(Access::NEWSLETTERS)))) {
            return $unavailable;
        }
        $old = $wpdb->suppress_errors(true);
        try {
            $row = self::stored(self::key($kind, $id));
            if ($row === false) { return $unavailable; }
            return ['name'=>$row['name'] ?? $fallback, 'version'=>$row['version'] ?? 'initial'];
        } finally { $wpdb->suppress_errors($old); }
    }

    public static function rename(string $kind, string $id, string $version, string $name): string
    {
        global $wpdb;
        if (!self::validTarget($kind, $id) || ($version !== 'initial' && !Campaigns::validId($version))) { return 'denied'; }
        $actor = get_current_user_id();
        if ($actor < 1) { return 'denied'; }
        if ($kind === 'newsletter') {
            $record = NewsletterDrafts::find((int) $id);
            if (!$record) { return 'denied'; }
            $original = $record['title'];
            $source = $wpdb->prepare("SELECT 1 FROM %i WHERE ID=%d AND post_type=%s AND post_status='private'",
                $wpdb->posts, (int) $id, NewsletterDrafts::TYPE);
        } else {
            $campaigns = new Campaigns($wpdb, new Foundation($wpdb));
            $record = $campaigns->find($id);
            if (!$record) { return 'denied'; }
            $original = $record['subject'];
            $source = $wpdb->prepare('SELECT 1 FROM %i WHERE id=%s AND artifact_hash=%s',
                $wpdb->prefix . 'yt_news_campaigns', $id, $record['artifact_hash']);
        }
        $name = trim($name, ' ');
        if (!self::validName($name)) { return 'invalid'; }
        $key = self::key($kind, $id);
        $old = $wpdb->suppress_errors(true);
        try {
            $prior = self::stored($key);
            if ($prior === false || !$source) { return 'unavailable'; }
            if (($prior['version'] ?? 'initial') !== $version) { return 'stale'; }
            if (($prior['name'] ?? $original) === $name) { return 'unchanged'; }
            $raw = json_encode(['key'=>$key, 'name'=>$name, 'version'=>wp_generate_uuid4(),
                'actor'=>$actor, 'utc'=>gmdate('Y-m-d H:i:s')]);
            if (!is_string($raw) || strlen($raw) > 4096) { return 'unavailable'; }
            if (get_current_user_id() !== $actor
                || !($kind === 'newsletter' ? NewsletterEditor::allowed() : Campaigns::canPrepare())) { return 'denied'; }
            // The preprepared source query uses only verified identifiers and IDs.
            // Never replace a concurrent insertion or a changed previous value.
            $write = $prior === null
                ? $wpdb->prepare("INSERT INTO %i (option_name,option_value,autoload) SELECT %s,%s,'no'",
                    $wpdb->options, $key, $raw) . ' WHERE EXISTS (' . $source . ')'
                : $wpdb->prepare("UPDATE %i SET option_value=%s WHERE option_name=%s AND BINARY option_value=BINARY %s AND autoload='no'",
                    $wpdb->options, $raw, $key, $prior['raw']) . ' AND EXISTS (' . $source . ')';
            $written = $wpdb->query($write);
            wp_cache_delete($key, 'options');
            wp_cache_delete('notoptions', 'options');
            $saved = self::stored($key);
            if (is_array($saved) && $saved['raw'] === $raw) { return 'saved'; }
            return $written === 0 || (is_array($saved) && $saved['version'] !== $version) ? 'stale' : 'unavailable';
        } finally { $wpdb->suppress_errors($old); }
    }
}
