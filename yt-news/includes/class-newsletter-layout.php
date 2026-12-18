<?php
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/** M02 first editor check. No email rendering or dynamic content. */
final class NewsletterLayout
{
    const TYPES = ['layout', 'section', 'row', 'column', 'headline', 'text'];
    const MAX_BYTES = 131072;

    public static function starter(string $version): object
    {
        $headline = (object) ['type'=>'headline', 'props'=>(object) [
            'content'=>__('Your first headline', 'yt-news'),
        ]];
        $text = (object) ['type'=>'text', 'props'=>(object) [
            'content'=>'<p>' . esc_html__('Replace this paragraph with your own text.', 'yt-news') . '</p>',
        ]];
        $node = (object) ['type'=>'column', 'children'=>[$headline, $text]];
        foreach (['row', 'section', 'layout'] as $type) {
            $node = (object) ['type'=>$type, 'children'=>[$node]];
        }
        $node->version = $version;
        return $node;
    }

    /** Validate before the native builder sees anything. No attributes, embeds or shortcodes. */
    private static function copy_ok($value): bool
    {
        if (!is_string($value) || strlen($value) > 32768 || !preg_match('//u', $value)) {
            return false;
        }
        // Exclude encoded shortcodes as well as literal delimiters, and executable markup.
        $plain = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if (preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f\[\]]|\{\{|\$\{/', $plain)) {
            return false;
        }
        $rest = preg_replace('~</?(?:p|em|i|b|strong|u|s|ol|ul|li|sub|sup)>|<br\s*/?>~i', '', $value);
        return is_string($rest) && !str_contains($rest, '<');
    }

    /** A deliberately small editable profile. Refuse changes outside it without rewriting the draft. */
    public static function valid($node, string $version): bool
    {
        $json = json_encode($node, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES, 24);
        if (!is_string($json) || strlen($json) > self::MAX_BYTES || !is_object($node)
            || ($node->version ?? null) !== $version) {
            return false;
        }
        return self::part($node, 'layout');
    }

    private static function part($node, string $type): bool
    {
        if (!is_object($node) || ($node->type ?? null) !== $type) { return false; }
        $keys = ['type','props','children','name'];
        if ($type === 'layout') { $keys[] = 'version'; }
        if (array_diff(array_keys((array) $node), $keys)) { return false; }
        if (isset($node->name) && (!is_string($node->name) || strlen($node->name)>180
            || preg_match('/[<>\[\]{}\x00-\x1f]/', $node->name))) { return false; }
        $props = $node->props ?? [];
        if (!is_object($props) && $props !== []) { return false; }
        $leaf = $type === 'headline' || $type === 'text';
        if ($leaf && !array_key_exists('content', (array)$props)) { return false; }
        $safe = match ($type) {
            'section' => ['style'=>'default','width'=>'default','vertical_align'=>'middle',
                'title_position'=>'top-left','title_rotation'=>'left','title_breakpoint'=>'xl','image_position'=>'center-center'],
            'row' => ['layout'=>''],
            'column' => ['position_sticky_breakpoint'=>'m','image_position'=>'center-center','width_medium'=>''],
            'headline' => ['title_element'=>'h1','image_align'=>'left','image_margin'=>'xsmall'],
            'text' => ['margin_top'=>'default','margin_bottom'=>'default','column_breakpoint'=>'m'],
            default => [],
        };
        foreach ((array) $props as $key=>$value) {
            if ($key === 'content' && $leaf) {
                if (!self::copy_ok($value)) { return false; }
            } elseif (!array_key_exists($key, $safe) || $safe[$key] !== $value) {
                return false;
            }
        }
        $children = $node->children ?? [];
        $expected = match ($type) {
            'layout'=>['section'], 'section'=>['row'], 'row'=>['column'],
            'column'=>['headline','text'], default=>[],
        };
        if (!is_array($children) || !array_is_list($children) || count($expected) !== count($children)) {
            return false;
        }
        foreach ($expected as $i=>$child) {
            if (!self::part($children[$i], $child)) { return false; }
        }
        return true;
    }
}
