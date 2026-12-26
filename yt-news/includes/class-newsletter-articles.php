<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/** Resolve WordPress stories only while editing an issue. The email receives normal, static elements. */
final class NewsletterArticles
{
    /** Keep site visibility filters enabled and recheck every match under the newsletter policy. */
    private static function candidates(array $args): array
    {
        $posts = get_posts($args + [
            'post_type'=>'post', 'post_status'=>'publish', 'has_password'=>false,
            'suppress_filters'=>false, 'ignore_sticky_posts'=>true, 'no_found_rows'=>true,
            'posts_per_page'=>30, 'orderby'=>['date'=>'DESC', 'ID'=>'DESC'],
        ]);
        $out = [];
        foreach ($posts as $post) {
            if (!$post instanceof \WP_Post || $post->post_type !== 'post' || $post->post_status !== 'publish'
                || $post->post_password !== '' || !is_post_publicly_viewable($post) || post_password_required($post)
                || !current_user_can('read_post', $post->ID)
                || apply_filters('yt_news_article_public', true, (int)$post->ID) !== true) { continue; }
            $url = get_permalink($post);
            $title = self::plain($post->post_title);
            if ($title === '' || !is_string($url) || !NewsletterContent::url($url)
                || !VisitorContact::same_site_https($url)) { continue; }
            $out[(int)$post->ID] = [$post, $title, $url];
        }
        return $out;
    }

    /** Literal text only. Never invoke the_content, render blocks, expand shortcodes or decode builder data. */
    private static function plain(string $input): string
    {
        if (strlen($input) > 65536) { return ''; }
        $input = preg_replace('~</(?:p|li|h[1-6]|div)>|<br\s*/?>~i', ' ', $input);
        $text = html_entity_decode(wp_strip_all_tags($input), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim((string)preg_replace('/[\p{Z}\s]+/u', ' ', $text));
        if ($text === '' || !NewsletterContent::plain($text) || preg_match('/\{\s*"/u', $text)
            || !preg_match('/[^\s\p{Z}\p{Cf}]/u', $text)) { return ''; }
        return $text;
    }

    private static function excerpt(\WP_Post $post): string
    {
        $raw = trim($post->post_excerpt);
        if ($raw === '') {
            // Use an ordinary opening paragraph only. Never mine a layout or a shortcode for a summary.
            $raw = trim(explode('<!--more', $post->post_content, 2)[0]);
            if (str_starts_with($raw, '<!-- wp:paragraph')) {
                $raw = explode('<!-- /wp:paragraph -->', $raw, 2)[0];
            } elseif (str_starts_with($raw, '<') && !preg_match('/^<p(?:\s|>)/i', $raw)) {
                return '';
            }
            $raw = explode('</p>', $raw, 2)[0];
        }
        $copy = self::plain($raw);
        if (!preg_match('/^(.{239})(.)(.)/us', $copy, $m)) { return $copy; }
        $short = $m[2] === ' ' ? $m[1] : preg_replace('/\s+\S*$/u', '', $m[1]);
        return rtrim($short ?: $m[1]) . '…';
    }

    private static function image(\WP_Post $post, string $title, string $url): ?object
    {
        $id = (int)get_post_thumbnail_id($post);
        if ($id < 1) { return null; }
        $src = wp_get_attachment_url($id);
        if (!is_string($src) || !NewsletterContent::imagePath($src)) { return null; }
        $alt = get_post_meta($id, '_wp_attachment_image_alt', true);
        $alt = is_string($alt) ? self::plain($alt) : '';
        $alt = $alt === '' ? $title : $alt;
        if (strlen($alt) > 1024) { return null; }
        $node = self::element('image', ['image'=>$src, 'image_alt'=>$alt, 'link'=>$url]);
        $asset = NewsletterMedia::inspect($node)['images'][0] ?? null;
        return ($asset['attachment_id'] ?? null) === $id ? $node : null;
    }

    /** @return array<int,string> Safe public suggestions keyed by post ID, newest first. */
    public static function search(string $query): array
    {
        if (!NewsletterEditor::allowed() || strlen($query) > 256) { return []; }
        $query = trim($query);
        $matches = self::candidates($query === '' ? [] : ['s'=>$query, 'search_columns'=>['post_title']]);
        $out = [];
        foreach ($matches as $id=>$item) { $out[$id] = $item[1]; }
        return $out;
    }

    /** A missing handpicked story never gets silently replaced by another story. */
    public static function resolve(array $rule): array|\WP_Error
    {
        if (!NewsletterEditor::allowed()) { return new \WP_Error('permission', __('Permission denied.', 'yt-news')); }
        $invalid = new \WP_Error('articles_invalid', __('Choose one to ten different public articles or check your post filters.', 'yt-news'));
        $mode = $rule['mode'] ?? '';
        if ($mode === 'manual') {
            $ids = $rule['ids'] ?? [];
            if (!is_array($ids) || !array_is_list($ids) || !$ids || count($ids) > 10) { return $invalid; }
            foreach ($ids as $id) { if (!is_int($id) || $id < 1) { return $invalid; } }
            if (count(array_unique($ids)) !== count($ids)) { return $invalid; }
            $matches = self::candidates(['post__in'=>$ids, 'orderby'=>'post__in']);
        } elseif ($mode === 'latest') {
            $count = $rule['count'] ?? 0;
            if (!is_int($count) || $count < 1 || $count > 10) { return $invalid; }
            $filters = [];
            foreach (['category'=>'category__in', 'tag'=>'tag__in'] as $name=>$key) {
                $term = $rule[$name] ?? 0;
                if (!is_int($term) || $term < 0) { return $invalid; }
                if ($term > 0) { $filters[$key] = [$term]; }
            }
            $matches = self::candidates($filters);
            $ids = array_slice(array_keys($matches), 0, $count);
            if (!$ids) {
                return new \WP_Error('articles_empty', __('No public articles match this selection. Change the filters or choose articles yourself.', 'yt-news'));
            }
        } else { return $invalid; }

        $stories = [];
        foreach ($ids as $id) {
            if (!isset($matches[$id])) {
                return new \WP_Error('article_unavailable', __('A selected article is unavailable. Check that it has a title and a public HTTPS link on this site.', 'yt-news'));
            }
            [$post, $title, $url] = $matches[$id];
            $stories[] = [
                'id'=>$id, 'title'=>$title, 'url'=>$url, 'excerpt'=>self::excerpt($post),
                'date'=>self::plain((string)get_the_date('', $post)),
                'image'=>!empty($rule['image']) ? self::image($post, $title, $url) : null,
            ];
        }
        return $stories;
    }

    private static function element(string $type, array $props, array $children = []): object
    {
        $node = (object)['type'=>$type, 'props'=>(object)$props];
        if ($children) { $node->children = $children; }
        return $node;
    }

    /** The caller validates the combined layout and total image budget with the draft validator. */
    public static function section(array $posts, array $rule): object
    {
        $rows = [];
        foreach (array_chunk($posts, ($rule['columns'] ?? 1) === 2 ? 2 : 1) as $group) {
            $pair = count($group) === 2;
            $columns = [];
            foreach ($group as $post) {
                $items = [];
                if (!empty($rule['image']) && $post['image']) { $items[] = $post['image']; }
                $items[] = self::element('headline', [
                    'content'=>esc_html($post['title']), 'title_element'=>'h2', 'link'=>$post['url'],
                ]);
                foreach (['date','excerpt'] as $name) {
                    if (!empty($rule[$name]) && $post[$name] !== '') {
                        $items[] = self::element('text', ['content'=>'<p>' . esc_html($post[$name]) . '</p>']);
                    }
                }
                if (!empty($rule['button'])) {
                    $label = is_string($rule['label'] ?? null) ? trim($rule['label']) : '';
                    $button = self::element('button_item', [
                        'content'=>$label === '' ? __('Read more', 'yt-news') : $label,
                        'link'=>$post['url'], 'button_style'=>'primary',
                    ]);
                    $items[] = self::element('button', [], [$button]);
                }
                $columns[] = self::element('column', $pair ? ['width_medium'=>'1-2'] : [], $items);
            }
            $rows[] = self::element('row', $pair ? ['layout'=>'1-2,1-2'] : [], $columns);
        }
        return self::element('section', [], $rows);
    }
}
