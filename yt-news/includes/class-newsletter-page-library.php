<?php
declare(strict_types=1);
namespace YTNews;

use YOOtheme\Builder;
use YOOtheme\Builder\Source;
use YOOtheme\Storage;
use function YOOtheme\app;

if (!defined('ABSPATH')) { exit; }

/** Signed page-builder requests only. No access to the theme's write or media download controllers. */
final class NewsletterPageLibrary
{
    private const KEY = '_yt_news_builder_presets';
    private const MAX_PRESETS = 100;
    private const MAX_PERSONAL = 1048576;
    private const MAX_SITE = 4194304;

    /** Called after checking the editor ticket, current revision, native editor rights and both nonces. */
    public static function route(string $method, string $endpoint, string $theme): void
    {
        if (!function_exists('YOOtheme\\app') || !class_exists(Builder::class)) { return; }
        if ($method === 'GET') {
            if ($endpoint === 'builder/schema') {
                // Use YOOtheme's fixed introspection operation. Do not execute a submitted GraphQL query.
                try { $result = app(Source::class)->queryIntrospection()->toArray(); }
                catch (\Throwable) { wp_send_json(null, 422); }
                if (!isset($result['data']['__schema'])) { wp_send_json(null, 422); }
                wp_send_json($result['data']['__schema']);
            }
            if ($endpoint === 'wordpress/posts' || $endpoint === 'wordpress/users') {
                wp_send_json(self::choices($endpoint === 'wordpress/users'));
            }
            if ($endpoint === 'builder/library') { wp_send_json(self::library($theme)); }
            return;
        }
        if ($method === 'DELETE' && $endpoint === 'builder/library') {
            self::change($_GET['id'] ?? null, null);
            wp_send_json(['message'=>'success']);
        }
        if ($method !== 'POST') { return; }
        if ($endpoint === 'builder/image') {
            wp_send_json(__('Choose Remove Media Files, then select your own images from the Media Library.', 'yt-news'), 422);
        }
        if ($endpoint !== 'builder/encode' && $endpoint !== 'builder/library') { return; }
        if (!preg_match('~^application/json(?:\s*;|$)~i', $_SERVER['CONTENT_TYPE'] ?? '')) { wp_send_json(null, 400); }
        $limit = NewsletterLayout::MAX_BYTES + 8192;
        $raw = file_get_contents('php://input', false, null, 0, $limit + 1);
        if (!is_string($raw) || strlen($raw) > $limit) { wp_send_json(null, 413); }
        $input = json_decode($raw, false, 64);
        $save = $endpoint === 'builder/library';
        if (!$input instanceof \stdClass || count((array)$input) !== ($save ? 2 : 1)) { wp_send_json(null, 400); }
        $node = $save ? ($input->element ?? null) : ($input->layout ?? null);
        if ($save && (($node->type ?? '') === 'layout' || !self::key($input->id ?? null))) { wp_send_json(null, 403); }
        if ($save && (!is_string($node->name ?? null) || trim($node->name) === '' || strlen($node->name) > 512)) {
            wp_send_json(null, 400);
        }
        $element = self::load($node, true);
        if (!$element) { wp_send_json(null, 422); }
        if ($save) { self::change($input->id, $element); }
        wp_send_json($element);
    }

    /** Source pickers receive identifiers and display labels only. */
    private static function choices(bool $users): array
    {
        $ids = $_GET['ids'] ?? [];
        if (is_string($ids)) { $ids = [$ids]; }
        $search = $_GET['search'] ?? '';
        if (!is_string($search) || strlen($search) > 256 || !is_array($ids) || !array_is_list($ids)
            || count($ids) > 20) { wp_send_json(null, 400); }
        foreach ($ids as $id) {
            if (!is_string($id) || (int)$id < 1 || (string)(int)$id !== $id) { wp_send_json(null, 400); }
        }
        $search = trim(wp_unslash($search));
        $ids = array_map('intval', $ids);
        $choices = [];
        if ($users) {
            if (!current_user_can('list_users')) { wp_send_json(null, 403); }
            foreach (get_users([
                'include'=>$ids, 'search'=>$search === '' ? '' : '*' . $search . '*',
                'search_columns'=>['display_name'], 'number'=>20, 'orderby'=>'display_name',
                'fields'=>['ID','display_name'],
            ]) as $user) {
                $choices[] = ['id'=>(int)$user->ID, 'title'=>$user->display_name];
            }
            return $choices;
        }
        $posts = get_posts([
            'post_type'=>'any', 'post_status'=>'publish', 'has_password'=>false, 'post__in'=>$ids,
            'posts_per_page'=>20, 's'=>$search, 'search_columns'=>['post_title'], 'suppress_filters'=>false,
        ]);
        foreach ($posts as $post) {
            if (!$post instanceof \WP_Post || $post->post_status !== 'publish' || $post->post_password !== ''
                || !is_post_publicly_viewable($post) || !current_user_can('read_post', $post->ID)
                || apply_filters('yt_news_article_public', true, (int)$post->ID) !== true) { continue; }
            $choices[] = ['id'=>(int)$post->ID, 'title'=>$post->post_title];
        }
        return $choices;
    }

    /** Match the installed builder's load and encode transforms without rendering any source or content. */
    private static function load(mixed $node, bool $saving = false): ?object
    {
        try {
            if (!NewsletterPage::node($node, ($node->type ?? '') === 'layout')) { return null; }
            $builder = app(Builder::class);
            if ($saving) { $builder = $builder->withParams(['context'=>'save']); }
            $loaded = $builder->load(json_encode($node, JSON_THROW_ON_ERROR));
            if (!$loaded) { return null; }
            // Normalize PHP associative props back to the exact JSON shapes the browser receives.
            $result = json_decode(json_encode($loaded, JSON_THROW_ON_ERROR), false, 64, JSON_THROW_ON_ERROR);
            return NewsletterPage::node($result, ($result->type ?? '') === 'layout') ? $result : null;
        } catch (\Throwable) { return null; }
    }

    private static function library(string $theme): object
    {
        $library = (array)NewsletterEditorLibrary::layouts($theme);
        [, $entries] = self::personal();
        foreach ($entries as $id=>$item) {
            if (self::key((string)$id) && ($node = self::load($item))) { $library[$id] = $node; }
        }
        try { $site = app(Storage::class)->get('library', []); }
        catch (\Throwable) { return (object)$library; }
        if (!is_array($site)) { return (object)$library; }
        $remaining = self::MAX_SITE;
        foreach ($site as $id=>$item) {
            // The theme stores arrays. Keep those originals intact, even during version upgrades.
            $json = json_encode($item, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES, 64);
            if (!is_string($json) || strlen($json) > min($remaining, NewsletterLayout::MAX_BYTES)) { continue; }
            $node = self::load(json_decode($json, false, 64));
            if (!$node) { continue; }
            $bytes = strlen(wp_json_encode($node));
            if ($bytes > $remaining) { continue; }
            $remaining -= $bytes;
            $library['yt-news-site-' . hash('sha256', (string)$id)] = $node;
        }
        return (object)$library;
    }

    /** YOOtheme generates eight-character Nano IDs. All site and newsletter template keys are read-only. */
    private static function key(mixed $id): bool
    {
        return is_string($id) && $id !== 'toString' && preg_match('/\A[a-zA-Z0-9_-]{8}\z/', $id) === 1;
    }

    private static function personal(): array
    {
        $user = get_current_user_id();
        if (!$user) { wp_send_json(null, 403); }
        $all = get_user_meta($user, self::KEY, false);
        if ($all === []) { return [null, []]; }
        if (!is_array($all) || count($all) !== 1 || !is_string($all[0]) || strlen($all[0]) > self::MAX_PERSONAL) {
            wp_send_json(null, 409);
        }
        $items = json_decode($all[0], false, 64);
        if (!$items instanceof \stdClass) { wp_send_json(null, 409); }
        return [$all[0], (array)$items];
    }

    /** Write the current user's private JSON only. A stale change cannot replace a different stored set. */
    private static function change(mixed $id, ?object $node): void
    {
        if (!self::key($id)) { wp_send_json(null, 403); }
        [$before, $items] = self::personal();
        if (!$node) {
            if (!isset($items[$id])) { wp_send_json(null, 403); }
            unset($items[$id]);
        } else {
            $items[$id] = $node;
        }
        $json = wp_json_encode((object)$items, JSON_UNESCAPED_SLASHES, 64);
        if (!$json || strlen($json) > self::MAX_PERSONAL || count($items) > self::MAX_PRESETS) {
            wp_send_json(null, 413);
        }
        if ($json === $before) { return; }
        $user = get_current_user_id();
        $saved = $before === null ? add_user_meta($user, self::KEY, wp_slash($json), true)
            : update_user_meta($user, self::KEY, wp_slash($json), $before);
        if (!$saved) { wp_send_json(null, 409); }
    }
}
