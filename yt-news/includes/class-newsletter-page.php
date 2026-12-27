<?php
declare(strict_types=1);
namespace YTNews;

use YOOtheme\Builder;
use function YOOtheme\app;

if (!defined('ABSPATH')) { exit; }

/**
 * Keep the editable page body separate from the snapshot that goes to the renderer.
 * Only an authorized editor can run the installed builder. The delivery path reads
 * ordinary, validated newsletter elements and never evaluates the original design.
 */
final class NewsletterPage
{
    public static function available(): bool
    {
        return function_exists('current_user_can') && current_user_can('edit_theme_options')
            && current_user_can('unfiltered_html') && function_exists('YOOtheme\\app')
            && method_exists(Builder::class, 'getTypes') && method_exists(Builder::class, 'addTransform');
    }

    /** Validate the structural envelope independently of the theme being active. */
    public static function node(mixed $node, bool $layout = false): bool
    {
        if (!$node instanceof \stdClass || ($layout && ($node->type ?? '') !== 'layout')) { return false; }
        $json = json_encode($node, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE, 30);
        if (!is_string($json) || strlen($json) > NewsletterLayout::MAX_BYTES) { return false; }
        $count = 0;
        return self::part($node, 0, $count);
    }

    private static function part(mixed $node, int $depth, int &$count): bool
    {
        if (!$node instanceof \stdClass || $depth > 12 || ++$count > NewsletterLayout::MAX_NODES
            || !is_string($node->type ?? null) || !preg_match('/\A[a-zA-Z0-9_-]{1,120}\z/', $node->type)
            || array_diff(array_keys((array)$node), ['type','props','children','name','version','source','modified','images'])
            || (isset($node->name) && !is_string($node->name))
            || (isset($node->props) && !$node->props instanceof \stdClass && $node->props !== [])
            || (isset($node->source) && !$node->source instanceof \stdClass)
            || !is_array($node->children ?? []) || !array_is_list($node->children ?? [])) { return false; }
        foreach ($node->children ?? [] as $child) {
            if (!self::part($child, $depth+1, $count)) { return false; }
        }
        return true;
    }

    public static function data(object $layout): ?object
    {
        $raw = $layout->yt_news_body ?? null;
        if (!is_string($raw) || strlen($raw) > NewsletterLayout::MAX_BYTES) { return null; }
        $json = base64_decode($raw, true);
        if (!$json || base64_encode($json) !== $raw) { return null; }
        $data = json_decode($json, false, 36);
        if (!$data instanceof \stdClass || array_keys((array)$data) !== ['body','refs','issue','dynamic']
            || !self::node($data->body, true) || !is_string($data->issue) || strlen($data->issue) > 2048
            || ($data->body->version ?? null) !== ($layout->version ?? null)
            || !is_bool($data->dynamic) || !is_array($data->refs) || !array_is_list($data->refs)
            || count($data->refs) > NewsletterLayout::MAX_NODES) { return null; }
        foreach ($data->refs as $i=>$item) {
            if (!$item instanceof \stdClass || !NewsletterArticles::validReference((array)$item)) { return null; }
            $data->refs[$i] = (array)$item;
        }
        return $data;
    }

    /** The caller already checked the stored layout and the ticket. Never send this source to a mail client. */
    public static function body(object $layout): object
    {
        if (!isset($layout->yt_news_body)) { return $layout; }
        return self::data($layout)->body;
    }

    /** A single item lookup in the native source can bypass the collection filters. Check it before either render. */
    public static function selections(object $body): bool
    {
        $query = $body->source->query ?? null;
        if (in_array($query->name ?? '', ['posts.customPost','pages.customPage'], true) && !empty($query->arguments->id)) {
            $id = filter_var($query->arguments->id, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
            if (!$id || is_wp_error(NewsletterArticles::checkReferences([['id'=>$id, 'url'=>(string)get_permalink($id)]]))) {
                return false;
            }
        }
        foreach ($body->children ?? [] as $child) { if (!self::selections($child)) { return false; } }
        return true;
    }

    private static function invalid(): \WP_Error
    {
        return new \WP_Error('body', __('Check the newsletter body and reopen the saved version if needed.', 'yt-news'));
    }

    /** Handle simple layouts exactly as before. Preserve native settings even when a block still needs an email equivalent. */
    public static function prepare(mixed $body, string $theme, bool $allowIncomplete = false): object
    {
        if (!$body instanceof \stdClass || property_exists($body, 'yt_news_body')) { return self::invalid(); }
        $strict = NewsletterMedia::editorInspection($body, $theme);
        if ($strict['issue'] === '') { return $body; }
        if (!self::available()) { return new \WP_Error('layout', $strict['issue']); }
        if (!self::node($body, true) || ($body->version ?? null) !== $theme) { return self::invalid(); }

        $refs = [];
        $dynamic = false;
        try {
            $resolved = self::resolve($body, $refs, $dynamic);
            $projection = is_wp_error($resolved) ? $resolved : NewsletterProjection::convert($resolved, $theme);
            $issue = is_wp_error($projection) ? $projection->get_error_message()
                : NewsletterMedia::editorInspection($projection, $theme)['issue'];
        } catch (\Throwable) {
            $issue = __('YOOtheme could not prepare this body for email. Check the elements and their content sources.', 'yt-news');
        }
        if ($issue !== '') {
            if (!$allowIncomplete) { return new \WP_Error('conversion', $issue); }
            // An incomplete draft is editable, but can never fall back to a previously approved email.
            $projection = (object)['type'=>'layout','version'=>$theme,'children'=>[]];
            $refs = [];
        }
        $projection->yt_news_body = base64_encode(json_encode(compact('body','refs','issue','dynamic'),
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $check = NewsletterLayout::storedIssue($projection, $theme);
        return $check === '' ? $projection : new \WP_Error('body', $check);
    }

    /** Give each resolved post an internal ID even when only a headline was mapped. Do not edit the source. */
    private static function mark(object $node, bool &$dynamic): bool
    {
        $name = $node->source->query->name ?? '';
        if (isset($node->source->data) || isset($node->source->children) || isset($node->props->_yt_news_post_id)
            || ($name === '' && (array)($node->source->props ?? []))) { return false; }
        if ($name !== '') {
            $dynamic = true;
            $story = in_array($name, ['posts.customPost','posts.customPosts','pages.customPage','pages.customPages'], true);
            // Visitor, file and account data have no public newsletter context. Never export private metadata.
            if ((!$story && !in_array($name, ['#parent','date','site'], true)) || isset($node->source->query->field)) { return false; }
            foreach ((array)($node->source->props ?? []) as $key=>$field) {
                if (!is_string($field->name ?? null) || $key === '_yt_news_post_id'
                    || !preg_match('/\A(?:title|content|teaser|excerpt|date|modified|featuredImage\.(?:url|alt|caption)|link|commentCount|post_name|id|sticky|categoryString|post_tagString|post_formatString|author\.(?:name|link|url)|name|description|url|#index|#first|#last)\z/', $field->name)) {
                    return false;
                }
            }
            if ($story) {
                $node->source->props = (object)($node->source->props ?? []);
                $node->source->props->_yt_news_post_id = (object)['name'=>'id'];
            }
        }
        foreach ($node->children ?? [] as $child) { if (!self::mark($child, $dynamic)) { return false; } }
        return true;
    }

    /** YOOtheme expands repeated items, parent mappings, conditions and disabled elements before conversion. */
    private static function resolve(object $body, array &$refs, bool &$dynamic): object
    {
        $copy = json_decode(json_encode($body, JSON_THROW_ON_ERROR), false, 36, JSON_THROW_ON_ERROR);
        if (!self::selections($copy) || !self::mark($copy, $dynamic)) {
            return new \WP_Error('source', __('For email, choose public WordPress posts or pages and map public fields such as the title, excerpt, image and link.', 'yt-news'));
        }
        $builder = clone app(Builder::class);
        $limit = 0;
        $builder->addTransform('prerender', static function ($node) use (&$limit): void {
            if (++$limit > 2 * NewsletterLayout::MAX_NODES) { throw new \LengthException(); }
        }, 0);
        // Native preview placeholders are for editing only.
        $empty = '';
        $builder->addTransform('prerender', static function ($node, $params) use (&$empty): void {
            $type = $params['type'];
            // Some system elements disappear outside a normal page request. Never silently omit them.
            if (in_array($node->type, ['newsletter','breadcrumbs','comments','menu','pagination','search','widget','widget-area','widget_area'], true)) {
                $empty = sprintf(__('%s needs a web page. Replace it with a link to the page before sending.', 'yt-news'), $type->title ?? $node->type);
                throw new \UnderflowException();
            }
            $props = $type->placeholder['props'] ?? [];
            $hasValue = false;
            foreach ($props as $key=>$_) { if (isset($node->props[$key])) { $hasValue = true; break; } }
            if ((isset($type->placeholder['children']) && empty($node->children)) || ($props && !$hasValue)) {
                $empty = sprintf(__('Add your own content to %s or remove the empty element before sending.', 'yt-news'), $type->title ?? $node->type);
                throw new \UnderflowException();
            }
        }, 4);
        $source = json_encode($copy, JSON_THROW_ON_ERROR);
        try {
            $resolved = self::visible(static fn()=>$builder->load($source, ['context'=>'render','prefix'=>'page']));
        } catch (\UnderflowException $e) {
            if (!$empty) { throw $e; }
            return new \WP_Error('placeholder', $empty);
        }
        if (!$resolved) { return new \WP_Error('empty', __('Check that the design has visible content and the selected sources return public items.', 'yt-news')); }
        $ids = [];
        self::collect($resolved, $ids);
        foreach (array_keys($ids) as $id) {
            $refs[] = ['id'=>$id, 'url'=>(string)get_permalink($id)];
        }
        $check = NewsletterArticles::checkReferences($refs);
        return is_wp_error($check) ? $check : $resolved;
    }

    private static function collect(object $node, array &$ids): void
    {
        $props = (array)($node->props ?? []);
        if (isset($props['_yt_news_post_id'])) {
            $id = (int)$props['_yt_news_post_id'];
            if ($id < 1) { throw new \UnexpectedValueException(); }
            $ids[$id] = true;
        }
        foreach ($node->children ?? [] as $child) { self::collect($child, $ids); }
    }

    /** Run only for this builder call. Keep restricted stories out of public post collections. */
    public static function visible(callable $render): mixed
    {
        $filter = static function ($items) {
            return array_values(array_filter($items, static function ($post) {
                if (!$post instanceof \WP_Post || !in_array($post->post_type, ['post','page'], true)) { return true; }
                return $post->post_status === 'publish' && $post->post_password === ''
                    && is_post_publicly_viewable($post) && current_user_can('read_post', $post->ID)
                    && apply_filters('yt_news_article_public', true, (int)$post->ID) === true;
            }));
        };
        add_filter('the_posts', $filter, PHP_INT_MAX);
        try { return $render(); }
        finally { remove_filter('the_posts', $filter, PHP_INT_MAX); }
    }
}
