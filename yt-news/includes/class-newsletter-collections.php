<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/** A bounded post query in the private editor. Never execute a builder expression or query in a mail worker. */
final class NewsletterCollections
{
    private const FLAGS = ['image','excerpt','date','link'];
    private const NUMBERS = ['count','offset','category','tag'];

    private static function valid(string $type, array $rule): bool
    {
        if (!in_array($type, ['grid','list'], true) || count($rule) !== 9
            || !in_array($rule['order'] ?? '', ['newest','oldest','title'], true)) { return false; }
        foreach (self::FLAGS as $name) { if (!is_bool($rule[$name] ?? null)) { return false; } }
        foreach (self::NUMBERS as $name) {
            if (!is_int($rule[$name] ?? null) || $rule[$name] < 0 || $rule[$name] > 9007199254740991) { return false; }
        }
        return $rule['count'] >= 1 && $rule['count'] <= 10 && $rule['offset'] <= 100
            && ($type === 'grid' || !$rule['image']);
    }

    private static function encode(array $data): string
    {
        return base64_encode(json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    /** Ignore builder UI defaults and property order. Bind every displayed field to the same ordered set of posts. */
    private static function snapshot(array $items): string
    {
        $values = [];
        foreach ($items as $item) {
            $fields = (array)($item->props ?? []);
            unset($fields['status']);
            $fields = array_filter($fields, static fn($value)=>$value !== '');
            ksort($fields);
            $values[] = $fields;
        }
        return hash('sha256', json_encode($values, JSON_THROW_ON_ERROR));
    }

    /** Called during structural validation, after validating the children. Does not read WordPress. */
    public static function source(object $node): ?array
    {
        $encoded = $node->props->yt_news_posts ?? null;
        if (!is_string($encoded) || strlen($encoded) > 32768 || !($raw = base64_decode($encoded, true))) { return null; }
        $data = json_decode($raw, true, 6);
        if (!is_array($data) || array_keys($data) !== ['type','rule','refs','snapshot']
            || $data['type'] !== ($node->type ?? '') || !is_array($data['rule']) || !self::valid($data['type'], $data['rule'])
            || !is_array($data['refs']) || !array_is_list($data['refs']) || !$data['refs']
            || count($data['refs']) > $data['rule']['count'] || !is_array($node->children ?? null)
            || count($node->children) !== count($data['refs']) || self::encode($data) !== $encoded
            || self::snapshot($node->children) !== $data['snapshot']) { return null; }
        $ids = [];
        foreach ($data['refs'] as $i=>$ref) {
            if (!NewsletterArticles::validReference($ref) || isset($ids[$ref['id']])
                || ($node->children[$i]->props->link ?? '') !== ($data['rule']['link'] ? $ref['url'] : '')) { return null; }
            $ids[$ref['id']] = true;
        }
        return $data;
    }

    public static function build(string $type, array $rule): object
    {
        if (!self::valid($type, $rule)) {
            return new \WP_Error('invalid_posts', __('Check the post filters, starting position and quantity.', 'yt-news'));
        }
        $posts = NewsletterArticles::resolve(['mode'=>'latest'] + $rule);
        if (is_wp_error($posts)) { return $posts; }
        $items = $refs = [];
        foreach ($posts as $post) {
            $title = esc_html($post['title']);
            $date = $rule['date'] ? esc_html($post['date']) : '';
            $excerpt = $rule['excerpt'] ? esc_html($post['excerpt']) : '';
            $props = $rule['link'] ? ['link'=>$post['url']] : [];
            if ($type === 'grid') {
                $props['title'] = $title;
                if ($date !== '') { $props['meta'] = $date; }
                if ($excerpt !== '') { $props['content'] = $excerpt; }
                if ($rule['image'] && $post['image']) {
                    $props['image'] = $post['image']->props->image;
                    $props['image_alt'] = $post['image']->props->image_alt;
                }
            } else {
                $props['content'] = $title . ($date !== '' ? ' · ' . $date : '') . ($excerpt !== '' ? ' — ' . $excerpt : '');
            }
            $items[] = (object)['type'=>$type . '_item','props'=>(object)$props];
            $refs[] = ['id'=>$post['id'],'url'=>$post['url']];
        }
        $data = compact('type','rule','refs') + ['snapshot'=>self::snapshot($items)];
        $props = ['yt_news_posts'=>self::encode($data)];
        if ($type === 'grid') { $props['grid_medium'] = '2'; }
        return (object)['type'=>$type,'props'=>(object)$props,'children'=>$items];
    }

    /** Only the signed editor GET route calls this handler. Never pass request parameters to WP_Query. */
    public static function editor(string $theme): never
    {
        if (!isset($_GET['type'])) {
            $options = [];
            foreach (['category'=>'category','tag'=>'post_tag'] as $name=>$taxonomy) {
                $terms = get_terms(['taxonomy'=>$taxonomy,'hide_empty'=>true,'orderby'=>'name','fields'=>'id=>name']);
                if (!is_array($terms)) { wp_send_json(null, 422); }
                $options[$name] = [];
                foreach ($terms as $id=>$title) {
                    $options[$name][] = ['id'=>(int)$id,'title'=>html_entity_decode(wp_strip_all_tags($title), ENT_QUOTES | ENT_HTML5, 'UTF-8')];
                }
            }
            wp_send_json($options);
        }
        $type = $_GET['type'];
        $rule = ['order'=>$_GET['order'] ?? ''];
        foreach (self::NUMBERS as $name) {
            $number = $_GET[$name] ?? null;
            if (!is_string($number) || (string)(int)$number !== $number) { wp_send_json(null, 400); }
            $rule[$name] = (int)$number;
        }
        foreach (self::FLAGS as $name) {
            $flag = $_GET[$name] ?? null;
            if (!in_array($flag, ['0','1'], true)) { wp_send_json(null, 400); }
            $rule[$name] = $flag === '1';
        }
        if (!is_string($type) || !self::valid($type, $rule)) { wp_send_json(null, 400); }
        $element = self::build($type, $rule);
        if (is_wp_error($element)) { wp_send_json(['message'=>$element->get_error_message()], 422); }
        $layout = NewsletterLayout::starter($theme);
        $layout->children[0]->children[0]->children[0]->children = [$element];
        $issue = NewsletterLayout::issue($layout, $theme) ?: NewsletterMedia::issue($layout);
        if ($issue !== '') { wp_send_json(['message'=>$issue], 422); }
        $missingImage = $rule['image'] && array_filter($element->children, static fn($item)=>empty($item->props->image)) !== [];
        wp_send_json(compact('element','missingImage'));
    }
}
