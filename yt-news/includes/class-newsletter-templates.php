<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/** Private reusable designs. Issued newsletters do not depend on these records. */
final class NewsletterTemplates
{
    public const PREFIX = 'yt_news_template_v1_';
    public const LIMIT = 32;
    public const MAX_RULES = 6;
    private const MAX_RECORD = NewsletterLayout::MAX_BYTES + 32768;
    private const JSON = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

    private static function key(string $id): bool
    {
        return preg_match('/\A[a-f0-9]{32}\z/', $id) === 1;
    }

    private static function validName(string $name): bool
    {
        return strlen($name) <= 640 && preg_match('/\A[^<>\p{Cc}\p{Zl}\p{Zp}]{1,160}\z/u', $name) === 1
            && preg_match('/[^\p{Z}\p{C}]/u', $name) === 1;
    }

    /** Rules insert sections before an existing section or at the end, in the order saved. */
    private static function validRules(array $rules, int $sections): bool
    {
        if (!array_is_list($rules) || count($rules) > self::MAX_RULES) { return false; }
        foreach ($rules as $rule) {
            if (!is_array($rule) || !is_int($rule['position'] ?? null)
                || $rule['position'] < 0 || $rule['position'] > $sections) { return false; }
            foreach ($rule as $field=>$value) {
                if (!is_string($field)) { return false; }
                if (is_int($value) || is_bool($value) || is_string($value)) { continue; }
                if (!is_array($value) || !array_is_list($value)) { return false; }
                foreach ($value as $id) { if (!is_int($id) || $id < 1) { return false; } }
            }
        }
        return true;
    }

    /** Read raw JSON, never unserialize option data or authorize a write from a cached revision. */
    private static function rows(string $id): array
    {
        global $wpdb;
        $where = $id === '' ? 'option_name LIKE %s' : 'option_name=%s';
        $pattern = $id === '' ? $wpdb->esc_like(self::PREFIX) . '%' : self::PREFIX . $id;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT option_name,autoload,IF(OCTET_LENGTH(option_value)<=%d,option_value,NULL) AS raw
             FROM %i WHERE $where ORDER BY option_id DESC LIMIT %d",
            self::MAX_RECORD, $wpdb->options, $pattern, $id === '' ? self::LIMIT : 1
        ), ARRAY_A);
        return is_array($rows) && $wpdb->last_error === '' ? $rows : [];
    }

    private static function decode(array $row): ?array
    {
        if (($row['autoload'] ?? '') !== 'no' || !is_string($row['raw'] ?? null)) { return null; }
        $data = json_decode($row['raw'], false, 32);
        if (!$data instanceof \stdClass || array_keys((array)$data) !== ['id','revision','name','layout','theme','rules']
            || !is_string($data->id) || !self::key($data->id) || self::PREFIX . $data->id !== $row['option_name']
            || !is_string($data->revision) || !self::key($data->revision)
            || !is_string($data->name) || !self::validName($data->name) || !is_string($data->theme)
            || !NewsletterLayout::valid($data->layout, $data->theme) || !is_array($data->rules)) { return null; }
        foreach ($data->rules as $index=>$rule) { $data->rules[$index] = (array)$rule; }
        if (!self::validRules($data->rules, count($data->layout->children))
            || json_encode($data, self::JSON, 32) !== $row['raw']) { return null; }
        return (array)$data;
    }

    public static function find(string $id): ?array
    {
        if (!self::key($id) || !NewsletterEditor::allowed()) { return null; }
        $row = self::rows($id)[0] ?? [];
        return ($row['option_name'] ?? null) === self::PREFIX . $id ? self::decode($row) : null;
    }

    public static function all(): array
    {
        if (!NewsletterEditor::allowed()) { return []; }
        $templates = [];
        foreach (self::rows('') as $row) {
            $record = self::decode($row);
            if ($record) { $templates[] = $record; }
        }
        return $templates;
    }

    public static function save(string $name, object $layout, string $theme, array $rules,
        string $id = '', string $revision = '', bool $requireNewName = false): array|\WP_Error
    {
        if (!NewsletterEditor::allowed() || $theme === '' || $theme !== NewsletterEditor::version()) {
            return new \WP_Error('template_denied', __('Permission denied.', 'yt-news'));
        }
        $name = trim($name, ' ');
        if (!self::validName($name)) {
            return new \WP_Error('template_name', __('Enter a plain template name of 1 to 160 characters.', 'yt-news'));
        }
        // The private builder submits a new layout directly. Resolve its image
        // descriptions before storing the same layout that My Layouts will show.
        $issue = $requireNewName
            ? NewsletterMedia::editorInspection($layout, $theme)['issue']
            : (NewsletterLayout::issue($layout, $theme) ?: NewsletterMedia::issue($layout));
        if ($issue !== '') { return new \WP_Error('template_layout', $issue); }
        if (!self::validRules($rules, count($layout->children))) {
            return new \WP_Error('template_rules', __('Check the article sections in this template.', 'yt-news'));
        }
        $record = ['id'=>$id === '' ? bin2hex(random_bytes(16)) : $id, 'revision'=>bin2hex(random_bytes(16)),
            'name'=>$name, 'layout'=>$layout, 'theme'=>$theme, 'rules'=>$rules];
        $raw = json_encode($record, self::JSON, 32);
        if (!is_string($raw) || strlen($raw) > self::MAX_RECORD) { return self::failure(); }
        $result = self::write($id, $revision, $record['id'], $raw, $requireNewName ? $name : null);
        return $result === true ? $record : $result;
    }

    public static function remove(string $id, string $revision): bool
    {
        return self::key($id) && self::write($id, $revision, $id, null) === true;
    }

    private static function failure(): \WP_Error
    {
        return new \WP_Error('template_write', __('The template change could not be confirmed. Reload your templates before trying again.', 'yt-news'));
    }

    /** Serialize the site limit. The row check also protects against a reset or a changed revision. */
    private static function write(string $id, string $revision, string $target, ?string $raw,
        ?string $newName = null): true|\WP_Error
    {
        global $wpdb;
        if (($newName !== null && $id !== '')
            || ($id === '' ? ($revision !== '' || $raw === null) : (!self::key($id) || !self::key($revision)))
            || !NewsletterEditor::allowed() || !RestoreGuard::open($wpdb)) { return self::failure(); }
        $lock = 'ytnews_templates_' . substr(hash('sha256', DB_NAME . ':' . $wpdb->options), 0, 40);
        $old = $wpdb->suppress_errors(true);
        $locked = false;
        try {
            $locked = (string)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)', $lock)) === '1';
            if (!$locked) { return self::failure(); }
            $key = self::PREFIX . $target;
            if ($id === '') {
                $count = $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE option_name LIKE %s',
                    $wpdb->options, $wpdb->esc_like(self::PREFIX) . '%'));
                if ($wpdb->last_error !== '' || !ctype_digit((string)$count)) { return self::failure(); }
                if ((int)$count >= self::LIMIT) {
                    return new \WP_Error('template_limit', __('You have 32 templates. Remove an unused template before adding another.', 'yt-news'));
                }
                // A retried builder request must never overwrite a design or create a second copy.
                // Check the complete collection under the same lock as the insert.
                if ($newName !== null) {
                    $rows = self::rows('');
                    if (count($rows) !== (int)$count || $wpdb->last_error !== '') { return self::failure(); }
                    foreach ($rows as $row) {
                        $existing = json_decode($row['raw'] ?? '', false, 32);
                        if (!is_string($existing->name ?? null)) { return self::failure(); }
                        if (strcasecmp($existing->name, $newName) === 0) {
                            return new \WP_Error('template_exists', __('A newsletter template already has that name. Choose a different name to save a new copy.', 'yt-news'));
                        }
                    }
                }
                $sql = $wpdb->prepare("INSERT INTO %i (option_name,option_value,autoload)
                    SELECT %s,%s,'no' WHERE IS_USED_LOCK(%s)=CONNECTION_ID()", $wpdb->options, $key, $raw, $lock);
            } else {
                $row = self::rows($id)[0] ?? [];
                if (($row['option_name'] ?? null) !== $key || (self::decode($row)['revision'] ?? '') !== $revision) {
                    return new \WP_Error('template_stale', __('This template has changed. Reopen it before editing again.', 'yt-news'));
                }
                $sql = $raw === null ? $wpdb->prepare('DELETE FROM %i', $wpdb->options)
                    : $wpdb->prepare('UPDATE %i SET option_value=%s', $wpdb->options, $raw);
                $sql .= $wpdb->prepare(" WHERE option_name=%s AND BINARY option_value=%s AND autoload='no'
                    AND IS_USED_LOCK(%s)=CONNECTION_ID()", $key, $row['raw'], $lock);
            }
            $changed = $wpdb->query($sql);
            wp_cache_delete($key, 'options');
            wp_cache_delete('notoptions', 'options');
            if ($changed !== 1 || $wpdb->last_error !== '') { return self::failure(); }
            return true;
        } finally {
            if ($locked) { $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock)); }
            $wpdb->suppress_errors($old);
        }
    }
}
