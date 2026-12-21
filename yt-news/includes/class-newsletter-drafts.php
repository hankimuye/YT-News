<?php
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/**
 * Private authoring records. The WordPress post is an opaque handle only.
 * One protected metadata row holds a bounded append-only log of JSON revisions.
 * All layout validation and editor intent checks precede these storage calls.
 */
final class NewsletterDrafts
{
    public const TYPE = 'yt_news_draft';
    private const META = '_yt_news_draft_history_v1';
    private const MAX_LAYOUT = 524288;
    private const MAX_HISTORY = 4194304;
    private const MAX_REVISIONS = 100;
    private static ?\WP_Post_Type $registered = null;

    public static function register(): void
    {
        add_action('init', [self::class, 'register_type']);
    }

    public static function register_type(): void
    {
        if (is_multisite() || post_type_exists(self::TYPE)) { return; }
        $type = register_post_type(self::TYPE, [
            'label' => 'YT News',
            'public' => false, 'publicly_queryable' => false, 'exclude_from_search' => true,
            'show_ui' => false, 'show_in_rest' => false, 'show_in_nav_menus' => false,
            'show_in_admin_bar' => false, 'show_in_menu' => false, 'can_export' => false,
            'query_var' => false, 'rewrite' => false, 'has_archive' => false,
            'supports' => false, 'delete_with_user' => false,
            'capability_type' => self::TYPE, 'map_meta_cap' => false,
            // Even a site administrator must use the dedicated newsletter actions.
            'capabilities' => array_fill_keys([
                'edit_post', 'read_post', 'delete_post', 'edit_posts', 'edit_others_posts',
                'delete_posts', 'publish_posts', 'read_private_posts', 'create_posts',
            ], 'do_not_allow'),
        ]);
        if (is_wp_error($type)) { return; }
        if (!register_post_meta(self::TYPE, self::META, [
            'type' => 'string', 'single' => true, 'show_in_rest' => false,
            'auth_callback' => '__return_false',
        ])) { return; }
        self::$registered = $type;
        // Generic metadata readers must not expose the log, including bulk reads.
        add_filter('get_post_metadata', [self::class, 'shield'], 10, 4);
    }

    public static function shield($value, $id, $key, $single)
    {
        if (($key === self::META || $key === '') && get_post_type($id) === self::TYPE) {
            // get_metadata_raw() unwraps index zero on single-value array results.
            if ($key === '') { return $single ? [[]] : []; }
            return $single ? '' : [];
        }
        return $value;
    }

    private static function allowed(bool $campaign = false): bool
    {
        $type = self::$registered;
        return $type && $type === get_post_type_object(self::TYPE)
            && !$type->public && !$type->publicly_queryable && !$type->show_ui
            && !$type->show_in_rest && $type->exclude_from_search && !$type->can_export
            && !is_multisite() && get_current_user_id() > 0
            && ($campaign ? Campaigns::canPrepare() : NewsletterEditor::allowed());
    }

    private static function error(string $code): \WP_Error
    {
        $message = match ($code) {
            'forbidden' => __('Permission denied.', 'yt-news'),
            'title_invalid' => __('Enter a plain newsletter title of 1 to 160 characters.', 'yt-news'),
            'stale_revision' => __('The draft changed. Reopen it before editing again.', 'yt-news'),
            'upgrade_unavailable' => __('This draft cannot be upgraded to the active builder version. Its saved revisions are intact.', 'yt-news'),
            'history_full' => __('This test draft reached its revision limit. Your earlier revisions are intact.', 'yt-news'),
            default => __('The newsletter draft could not be saved.', 'yt-news'),
        };
        return new \WP_Error($code, $message);
    }

    private static function title_valid(string $title): bool
    {
        return strlen($title) <= 640 && preg_match('/\A[^<>\p{Cc}]{1,160}\z/u', $title) === 1
            && preg_match('/\S/u', $title) === 1;
    }

    private static function valid_theme(string $theme): bool
    {
        return preg_match('/\A[0-9][0-9a-zA-Z.+_-]{0,63}\z/', $theme) === 1;
    }

    private static function valid_editor(string $editor): bool
    {
        return $editor === '' || preg_match('/\A[a-f0-9]{64}\z/', $editor) === 1;
    }

    private static function valid_source(object $layout, string $theme, string $editor): bool
    {
        if (get_class($layout) !== \stdClass::class || !self::valid_theme($theme) || !self::valid_editor($editor)) {
            return false;
        }
        $json = json_encode($layout, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE, 48);
        return is_string($json) && strlen($json) <= self::MAX_LAYOUT;
    }

    private static function record(int $id, string $title, int $revision, object $layout, string $theme, string $editor, array $profile): array
    {
        return compact('id', 'title', 'revision', 'layout', 'theme', 'editor') + [
            'profile_version' => NewsletterProfile::VERSION, 'profile' => $profile,
            'author' => get_current_user_id(), 'utc' => gmdate('Y-m-d H:i:s'),
        ];
    }

    public static function create(string $title, object $layout, string $theme): array|\WP_Error
    {
        if (!self::allowed()) { return self::error('forbidden'); }
        $title = trim($title, ' ');
        if (!self::title_valid($title)) { return self::error('title_invalid'); }
        if (!self::valid_source($layout, $theme, '')) { return self::error('layout_invalid'); }

        global $wpdb;
        $old = $wpdb->suppress_errors(true);
        try {
            $id = wp_insert_post([
                'post_type' => self::TYPE, 'post_status' => 'private',
                'post_title' => 'YT News', 'post_name' => 'yt-news-' . wp_generate_uuid4(),
                'post_author' => get_current_user_id(), 'post_content' => '',
                'comment_status' => 'closed', 'ping_status' => 'closed',
            ], true);
            if (is_wp_error($id) || !$id || !self::allowed()) { return self::error('storage_error'); }
            $profile = NewsletterProfile::defaults($title, get_locale());
            $record = self::record($id, $title, 1, $layout, $theme, '', $profile);
            $json = json_encode($record, JSON_PRESERVE_ZERO_FRACTION, 52);
            if (!is_string($json) || strlen($json) > self::MAX_HISTORY) { return self::error('layout_invalid'); }

            // An interrupted create can leave an empty handle, never a partial revision.
            $count = $wpdb->query($wpdb->prepare(
                "INSERT INTO %i (post_id,meta_key,meta_value)
                 SELECT p.ID,%s,%s FROM %i p
                 WHERE p.ID=%d AND p.post_type=%s AND p.post_status='private'
                 AND NOT EXISTS (SELECT 1 FROM %i m WHERE m.post_id=p.ID AND m.meta_key=%s)",
                $wpdb->postmeta, self::META, $json, $wpdb->posts, $id, self::TYPE, $wpdb->postmeta, self::META
            ));
            if ($count !== 1) { return self::error('storage_error'); }
            wp_cache_delete($id, 'post_meta');
            return self::display($record);
        } finally {
            $wpdb->suppress_errors($old);
        }
    }

    /** Reject missing, duplicate, malformed and oversized histories rather than overwriting them. */
    private static function read(int $id, bool $campaign = false, bool $lock = false): ?array
    {
        if ($id < 1 || !self::allowed($campaign)) { return null; }
        global $wpdb;
        $old = $wpdb->suppress_errors(true);
        try {
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT m.meta_id,m.meta_key,IF(OCTET_LENGTH(m.meta_value)<=%d,m.meta_value,NULL) AS history
                 FROM %i p INNER JOIN %i m ON m.post_id=p.ID
                 WHERE p.ID=%d AND p.post_type=%s AND p.post_status='private' AND m.meta_key=%s LIMIT 2" . ($lock ? ' FOR UPDATE' : ''),
                self::MAX_HISTORY, $wpdb->posts, $wpdb->postmeta, $id, self::TYPE, self::META
            ));
            if ($wpdb->last_error !== '' || !is_array($rows) || count($rows) !== 1) { return null; }
        } finally {
            $wpdb->suppress_errors($old);
        }

        $row = $rows[0];
        if ($row->meta_key !== self::META || !is_string($row->history)) { return null; }
        $lines = explode("\n", $row->history, self::MAX_REVISIONS + 1);
        if (count($lines) > self::MAX_REVISIONS) { return null; }
        $title = null;
        $profileStored = false;
        foreach ($lines as $offset => $line) {
            $item = json_decode($line, false, 52);
            if (!is_object($item) || ($item->id ?? null) !== $id || ($item->revision ?? null) !== $offset + 1
                || !is_string($item->title ?? null) || !self::title_valid($item->title)
                || ($title !== null && $item->title !== $title)
                || !is_object($item->layout ?? null) || !is_string($item->theme ?? null)
                || !is_string($item->editor ?? null) || !self::valid_source($item->layout, $item->theme, $item->editor)
                || !is_int($item->author ?? null) || $item->author < 1
                || !is_string($item->utc ?? null) || !preg_match('/\A\d{4}-\d\d-\d\d \d\d:\d\d:\d\d\z/', $item->utc)) {
                return null;
            }
            $title = $item->title;
            if (property_exists($item, 'profile') || property_exists($item, 'profile_version')) {
                if (($item->profile_version ?? null) !== NewsletterProfile::VERSION
                    || !is_object($item->profile ?? null) || NewsletterProfile::issue((array) $item->profile) !== '') {
                    return null;
                }
                $profileStored = true;
            } elseif ($profileStored) {
                // Only an uninterrupted prefix of pre-profile revisions may omit the settings.
                return null;
            }
        }
        // Earlier drafts get stable values without changing a single byte of their original log.
        $item->profile = $profileStored ? (array) $item->profile : NewsletterProfile::defaults($title);
        $item->profile_version = NewsletterProfile::VERSION;
        return ['record' => (array) $item, 'meta' => (int) $row->meta_id, 'history' => $row->history, 'key'=>self::META];
    }

    /** Apply the private name only after reconstructing the original profile.
     * The revision log and open editor sessions do not depend on a rename.
     */
    private static function display(array $record): array
    {
        $label = RecordNames::read('newsletter', (string) $record['id'], $record['title']);
        $record['title'] = $label['name'];
        $record['name_version'] = $label['version'];
        return $record;
    }

    public static function find(int $id): ?array
    {
        $record = self::read($id)['record'] ?? null;
        return $record ? self::display($record) : null;
    }

    /** Read the signed revision while holding its source row until the test receipt commits. */
    public static function captureSource(int $id): ?array
    {
        if (!Access::can(Access::TEST)) { return null; }
        return self::read($id, false, true)['record'] ?? null;
    }

    /** Internal read-only bridge; includes a storage fence, never return this in an HTTP response. */
    public static function campaignSource(int $id): ?array
    {
        $source = self::read($id, true);
        if ($source) { $source['record'] = self::display($source['record']); }
        return $source;
    }

    /** Count private records without reading draft content or the bounded editor listing. */
    public static function count(): ?int
    {
        if (!self::allowed()) { return null; }
        global $wpdb;
        $old = $wpdb->suppress_errors(true);
        try {
            $count = $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM %i p WHERE p.post_type=%s AND p.post_status='private'
                 AND EXISTS (SELECT 1 FROM %i m WHERE m.post_id=p.ID AND m.meta_key=%s)",
                $wpdb->posts, self::TYPE, $wpdb->postmeta, self::META
            ));
            return $wpdb->last_error === '' && ctype_digit((string)$count) ? (int)$count : null;
        } finally {
            $wpdb->suppress_errors($old);
        }
    }

    /** Latest 20 private draft handles, newest creation first. */
    public static function recent(): array
    {
        return self::listRecords(false);
    }

    public static function campaignRecent(): array
    {
        return self::listRecords(true);
    }

    private static function listRecords(bool $campaign): array
    {
        if (!self::allowed($campaign)) { return []; }
        global $wpdb;
        $old = $wpdb->suppress_errors(true);
        try {
            $ids = $wpdb->get_col($wpdb->prepare(
                "SELECT p.ID FROM %i p WHERE p.post_type=%s AND p.post_status='private'
                 AND EXISTS (SELECT 1 FROM %i m WHERE m.post_id=p.ID AND m.meta_key=%s)
                 ORDER BY p.ID DESC LIMIT 20",
                $wpdb->posts, self::TYPE, $wpdb->postmeta, self::META
            ));
            if ($wpdb->last_error !== '') { return []; }
        } finally {
            $wpdb->suppress_errors($old);
        }
        $records = [];
        foreach ($ids as $id) {
            $record = self::read((int) $id, $campaign)['record'] ?? null;
            if ($record) { $records[] = self::display($record); }
        }
        return $records;
    }

    public static function save(int $id, int $revision, object $layout, string $theme, string $editor = ''): array|\WP_Error
    {
        if (!self::allowed()) { return self::error('forbidden'); }
        if (!self::valid_source($layout, $theme, $editor)) { return self::error('layout_invalid'); }
        return self::append($id, $revision, $layout, $theme, $editor, null);
    }

    public static function saveProfile(int $id, int $revision, array $profile): array|\WP_Error
    {
        if (!self::allowed()) { return self::error('forbidden'); }
        $issue = NewsletterProfile::issue($profile);
        if ($issue !== '') { return new \WP_Error('profile_invalid', $issue); }
        // Clearing the editing ticket invalidates every builder launched before this change.
        return self::append($id, $revision, null, null, '', $profile);
    }

    /** The only qualified cross-version transition. Never ask an installed older theme to run. */
    public static function canUpgradeTheme(string $source, string $target): bool
    {
        return $source === '5.0.58' && $target === '5.0.59';
    }

    /** Explicit append-only conversion of the version marker for the previously qualified manifest.
     *  Preserve legacy blank headings for correction, not for rendering or saving as final content.
     */
    public static function upgradeTheme(int $id, int $revision): array|\WP_Error
    {
        if (!self::allowed()) { return self::error('forbidden'); }
        $record = self::find($id);
        if (!$record) { return self::error('draft_unavailable'); }
        if ($record['revision'] !== $revision) { return self::error('stale_revision'); }
        $target = NewsletterEditor::version();
        if (!self::canUpgradeTheme($record['theme'], $target)) { return self::error('upgrade_unavailable'); }
        $layout = $record['layout'];
        $issue = NewsletterLayout::storedIssue($layout, $record['theme']);
        if ($issue !== '') { return new \WP_Error('layout_invalid', $issue); }
        $updated = clone $layout;
        $updated->version = $target;
        $issue = NewsletterLayout::storedIssue($updated, $target) ?: NewsletterMedia::issue($updated);
        if ($issue !== '') { return new \WP_Error('layout_invalid', $issue); }
        // The atomic append checks the exact source revision again and clears old editor tickets.
        return self::append($id, $revision, $updated, $target, '', null);
    }

    /** Both edit paths inherit the untouched fields from the same revision they compare and append. */
    private static function append(int $id, int $revision, ?object $layout, ?string $theme, string $editor, ?array $profile): array|\WP_Error
    {
        $current = self::read($id);
        if (!$current) { return self::error('draft_unavailable'); }
        $base = $current['record'];
        if ($base['revision'] !== $revision) { return self::error('stale_revision'); }

        // Use the stored field order even if the form submitted the settings in a different order.
        $settings = $base['profile'];
        if ($profile !== null) {
            foreach (array_keys($settings) as $key) { $settings[$key] = $profile[$key]; }
        }
        $record = self::record($id, $base['title'], $revision + 1, $layout ?? $base['layout'],
            $theme ?? $base['theme'], $editor, $settings);
        $json = json_encode($record, JSON_PRESERVE_ZERO_FRACTION, 52);
        if (!is_string($json)) { return self::error('layout_invalid'); }
        if ($revision >= self::MAX_REVISIONS || strlen($current['history']) + 1 + strlen($json) > self::MAX_HISTORY) {
            return self::error('history_full');
        }

        global $wpdb;
        $old = $wpdb->suppress_errors(true);
        try {
            if (!self::allowed()) { return self::error('forbidden'); }
            // One statement compares every original byte and appends exactly one revision.
            $count = $wpdb->query($wpdb->prepare(
                "UPDATE %i m INNER JOIN %i p ON p.ID=m.post_id
                 SET m.meta_value=CONCAT(m.meta_value,CHAR(10),%s)
                 WHERE p.ID=%d AND p.post_type=%s AND p.post_status='private'
                 AND m.meta_id=%d AND m.meta_key=%s AND BINARY m.meta_value=BINARY %s",
                $wpdb->postmeta, $wpdb->posts, $json, $id, self::TYPE, $current['meta'], self::META, $current['history']
            ));
            if ($count !== 1) { return self::error($count === 0 ? 'stale_revision' : 'storage_error'); }
            wp_cache_delete($id, 'post_meta');
            return self::display($record);
        } finally {
            $wpdb->suppress_errors($old);
        }
    }
}
