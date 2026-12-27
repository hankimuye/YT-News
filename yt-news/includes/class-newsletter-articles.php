<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

require_once __DIR__ . '/class-newsletter-collections.php';

/** Resolve WordPress content during draft editing. Verify public links before approval. The email receives normal, static elements. */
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
            if (!$post instanceof \WP_Post || !in_array($post->post_type, (array)($args['post_type'] ?? 'post'), true) || $post->post_status !== 'publish'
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
            $offset = $rule['offset'] ?? 0;
            $order = $rule['order'] ?? 'newest';
            if (!is_int($offset) || $offset < 0 || $offset > 100 || !in_array($order, ['newest','oldest','title'], true)) {
                return $invalid;
            }
            if ($order !== 'newest') { $filters['orderby'] = [$order === 'oldest' ? 'date' : 'title'=>'ASC','ID'=>'ASC']; }
            // Apply the starting position after checking visibility, so hidden posts never take a slot.
            if ($offset) { $filters['posts_per_page'] = 30 + $offset; }
            $matches = self::candidates($filters);
            $ids = array_slice(array_keys($matches), $offset, $count);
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
        $heading = $rule['heading'] ?? '';
        if ($heading !== '') {
            $headline = self::element('headline', ['content'=>esc_html($heading), 'title_element'=>'h2']);
            array_unshift($rows, self::element('row', [], [self::element('column', [], [$headline])]));
        }

        // A single, inert section property survives the native builder's load, clone and save.
        // Never put this data in either email format or use it as an executable dynamic source.
        $label = trim($rule['label'] ?? '');
        $rule = [
            'mode'=>$rule['mode'], 'count'=>$rule['count'] ?? 1, 'category'=>$rule['category'] ?? 0,
            'tag'=>$rule['tag'] ?? 0, 'columns'=>$rule['columns'] ?? 1, 'heading'=>$heading,
            'label'=>$label === '' ? __('Read more', 'yt-news') : $label,
            'date'=>!empty($rule['date']), 'excerpt'=>!empty($rule['excerpt']),
            'button'=>!empty($rule['button']), 'image'=>!empty($rule['image']),
        ];
        $refs = array_map(static fn($p)=>['id'=>$p['id'], 'url'=>$p['url']], $posts);
        $source = ['rule'=>$rule, 'refs'=>$refs, 'snapshot'=>hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR))];
        $section = self::element('section', ['yt_news_articles'=>self::encode($source)], $rows);
        if ($heading !== '') { $section->name = $heading; }
        return $section;
    }

    private static function encode(array $source): string
    {
        return base64_encode(json_encode($source, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /** Validate untrusted private layout data without running filters or contacting WordPress. */
    public static function source(mixed $value): ?array
    {
        if (!is_string($value) || strlen($value) > 32768 || !($raw = base64_decode($value, true))) { return null; }
        $data = json_decode($raw, true, 6);
        if (!is_array($data) || array_keys($data) !== ['rule','refs','snapshot']
            || !is_string($data['snapshot']) || !preg_match('/\A[a-f0-9]{64}\z/', $data['snapshot'])
            || !is_array($data['refs']) || !$data['refs'] || count($data['refs']) > 10
            || !array_is_list($data['refs']) || !is_array($data['rule']) || self::encode($data) !== $value) {
            return null;
        }
        $r = $data['rule'];
        if (array_keys($r) !== ['mode','count','category','tag','columns','heading','label','date','excerpt','button','image']
            || !in_array($r['mode'], ['manual','latest'], true) || !in_array($r['columns'], [1,2], true)
            || !is_int($r['count']) || $r['count'] < 1 || $r['count'] > 10
            || ($r['mode'] === 'latest' && count($data['refs']) > $r['count'])
            || !is_int($r['category']) || $r['category'] < 0 || !is_int($r['tag']) || $r['tag'] < 0
            || !is_string($r['heading']) || strlen($r['heading']) > 160 || !NewsletterContent::plain($r['heading'])
            || !is_string($r['label']) || strlen($r['label']) > 128 || !NewsletterContent::plain($r['label'])
            || !is_bool($r['date']) || !is_bool($r['excerpt']) || !is_bool($r['button']) || !is_bool($r['image'])) {
            return null;
        }
        $ids = [];
        foreach ($data['refs'] as $ref) {
            if (!self::validReference($ref) || isset($ids[$ref['id']])) { return null; }
            $ids[$ref['id']] = true;
        }
        return $data;
    }

    public static function validReference(mixed $ref): bool
    {
        return is_array($ref) && array_keys($ref) === ['id','url'] && is_int($ref['id']) && $ref['id'] > 0
            && is_string($ref['url']) && NewsletterContent::url($ref['url']);
    }

    /** Private article sections and dynamic blocks may be mixed in the same column or template. */
    public static function sources(object $node): iterable
    {
        if (isset($node->yt_news_body)) {
            $page = NewsletterPage::data($node);
            if (!$page) { yield null; return; }
            if ($page->dynamic) { yield ['refs'=>$page->refs]; }
        }
        if (isset($node->props->yt_news_articles)) { yield self::source($node->props->yt_news_articles); }
        if (isset($node->props->yt_news_posts)) { yield NewsletterCollections::source($node); }
        foreach ($node->children ?? [] as $child) { yield from self::sources($child); }
    }

    public static function hasArticles(object $layout): bool
    {
        foreach (self::sources($layout) as $source) { return true; }
        return false;
    }

    /** Keep one reference per distinct post and URL, in the order shown. Never infer IDs for old layouts. */
    public static function references(object $layout): array
    {
        $items = [];
        foreach (self::sources($layout) as $data) {
            if (!$data) { return [['id'=>0,'url'=>'']]; } // Fail closed even if invoked before layout validation.
            foreach ($data['refs'] as $ref) { $items[$ref['id'] . ':' . $ref['url']] = $ref; }
        }
        return array_values($items);
    }

    /** No editing privilege required for an authorized mailing reviewer. Never use this in a delivery worker. */
    public static function checkReferences(array $refs, bool $checkLinks = true): true|\WP_Error
    {
        if (!$refs) { return true; }
        $bad = new \WP_Error('article_source', __('Reopen the draft and replace the damaged article section.', 'yt-news'));
        if (!array_is_list($refs) || count($refs) > NewsletterLayout::MAX_NODES) { return $bad; }
        foreach ($refs as $ref) { if (!self::validReference($ref)) { return $bad; } }
        $ids = array_values(array_unique(array_column($refs, 'id')));
        $posts = self::candidates(['post_type'=>['post','page'], 'post__in'=>$ids, 'posts_per_page'=>count($ids), 'orderby'=>'post__in']);
        foreach ($refs as $ref) {
            $post = $posts[$ref['id']] ?? null;
            if (!$post) {
                return new \WP_Error('article_unavailable', sprintf(
                    __('Article #%d is no longer available to readers. Remove or replace its section in the draft and prepare a new mailing.', 'yt-news'), $ref['id']
                ));
            }
            if ($checkLinks && $post[2] !== $ref['url']) {
                return new \WP_Error('article_link', sprintf(
                    __('The link for article #%d changed. Choose Refresh articles in the draft preview and prepare a new mailing.', 'yt-news'), $ref['id']
                ));
            }
        }
        return true;
    }

    /** Describe the actual saved elements, including edits that would be replaced. Output is escaped by the view. */
    private static function summary(object $section): string
    {
        $lines = [];
        $visit = static function (object $node) use (&$visit, &$lines): void {
            $p = $node->props ?? null;
            foreach (['title','meta'] as $field) {
                if (isset($p->$field)) { $lines[] = html_entity_decode($p->$field, ENT_QUOTES | ENT_HTML5, 'UTF-8'); }
            }
            if (isset($p->content)) {
                $lines[] = html_entity_decode(wp_strip_all_tags($p->content), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                if (preg_match_all('~<a\s+href=["\x27]([^"\x27]+)~i', $p->content, $matches)) {
                    foreach ($matches[1] as $link) { $lines[] = html_entity_decode($link, ENT_QUOTES | ENT_HTML5, 'UTF-8'); }
                }
            }
            if (isset($p->image)) { $lines[] = ($p->image_alt ?? '') . ' — ' . $p->image; }
            if (!empty($p->link)) { $lines[] = $p->link; }
            foreach ($node->children ?? [] as $child) { $visit($child); }
        };
        $visit($section);
        return implode("\n", $lines);
    }

    /** Resolve only live Grid/List rules when starting a new issue. Keep saved sections and manual siblings intact. */
    public static function refreshCollections(object $node, array &$changes = []): object
    {
        $copy = clone $node;
        if (isset($node->props->yt_news_posts)) {
            $data = NewsletterCollections::source($node);
            if (!$data) { return new \WP_Error('posts_source', __('Reapply the post selection in Grid or List.', 'yt-news')); }
            $new = NewsletterCollections::build($node->type, $data['rule']);
            if (is_wp_error($new)) { return $new; }
            if ($node->props->yt_news_posts !== $new->props->yt_news_posts) {
                $copy->props = clone $node->props;
                $copy->props->yt_news_posts = $new->props->yt_news_posts;
                $copy->children = $new->children;
                $changes[] = ['before'=>self::summary($node), 'after'=>self::summary($copy)];
            }
        } else {
            foreach ($node->children ?? [] as $i=>$child) {
                $replacement = self::refreshCollections($child, $changes);
                if (is_wp_error($replacement)) { return $replacement; }
                $copy->children[$i] = $replacement;
            }
        }
        return $copy;
    }

    /** Keep native styling and mappings when refreshing the article shortcut. Never guess which custom block to overwrite. */
    private static function styledArticle(object $source, object $fresh): ?object
    {
        if ($source->type !== $fresh->type || count($source->children ?? []) !== count($fresh->children ?? [])) {
            return null;
        }
        $copy = clone $source;
        $props = (array)($source->props ?? []);
        foreach (['content','link','image','image_alt','yt_news_articles'] as $name) {
            if (isset($fresh->props->$name)) { $props[$name] = $fresh->props->$name; }
        }
        $copy->props = (object)($props + (array)($fresh->props ?? []));
        foreach ($fresh->children ?? [] as $i=>$child) {
            $item = self::styledArticle($source->children[$i], $child);
            if (!$item) { return null; }
            $copy->children[$i] = $item;
        }
        return $copy;
    }

    /** Build a proposal from a validated draft. Opening, reviewing or cancelling it never saves any data. */
    public static function refresh(object $layout): array|\WP_Error
    {
        if (!NewsletterEditor::allowed()) { return new \WP_Error('permission', __('Permission denied.', 'yt-news')); }
        $theme = NewsletterEditor::version();
        $issue = NewsletterLayout::issue($layout, $theme);
        if ($issue !== '') { return new \WP_Error('layout', $issue); }
        // Never replace a hidden story with a different one. Public URL changes can be reviewed explicitly.
        $check = self::checkReferences(self::references($layout), false);
        if (is_wp_error($check)) { return $check; }
        $page = isset($layout->yt_news_body) ? $layout : null;
        if ($page) {
            if (!NewsletterPage::available()) { return new \WP_Error('access', __('Permission denied.', 'yt-news')); }
            $layout = NewsletterPage::body($layout);
        }
        $proposal = clone $layout;
        $changes = $seen = [];
        foreach ($layout->children as $index=>$section) {
            if (!isset($section->props->yt_news_articles)) { continue; }
            $data = self::source($section->props->yt_news_articles);
            $rule = $data['rule'];
            $rule['ids'] = array_column($data['refs'], 'id');
            $posts = self::resolve($rule);
            if (is_wp_error($posts)) { return $posts; }
            foreach ($posts as $post) {
                if (isset($seen[$post['id']])) {
                    return new \WP_Error('duplicate', sprintf(__('“%s” appears in more than one group. Change a selection to avoid repeating the article.', 'yt-news'), $post['title']));
                }
                $seen[$post['id']] = true;
            }
            $new = self::section($posts, $rule);
            // Builder defaults and manual edits cannot turn an unchanged source into a proposed overwrite.
            if ($section->props->yt_news_articles === $new->props->yt_news_articles) { continue; }
            if ($page) {
                $new = self::styledArticle($section, $new);
                if (!$new) {
                    return new \WP_Error('article_design', __('The article section has a custom structure. Update it in the builder to keep your design.', 'yt-news'));
                }
            }
            $proposal->children[$index] = $new;
            $changes[] = ['before'=>self::summary($section), 'after'=>self::summary($new)];
        }
        $proposal = self::refreshCollections($proposal, $changes);
        if (is_wp_error($proposal)) { return $proposal; }
        if ($page) {
            $proposal = NewsletterPage::prepare($proposal, $theme);
            if (is_wp_error($proposal)) { return $proposal; }
            if ($proposal != $page) {
                $changes = [['before'=>self::summary($page), 'after'=>self::summary($proposal)]];
            }
        }
        $issue = NewsletterLayout::issue($proposal, $theme);
        if ($issue !== '') { return new \WP_Error('layout', $issue); }
        $media = NewsletterMedia::inspect($proposal);
        if ($media['issue'] !== '') { return new \WP_Error('media', $media['issue']); }
        $stamp = hash('sha256', serialize([$proposal, $media['images']]));
        return ['layout'=>$proposal, 'changes'=>$changes, 'stamp'=>$stamp];
    }
}
