<?php
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/** Newsletter manifest. Only the validated native tree may reach the installed builder. */
final class NewsletterLayout
{
    const TYPES = ['layout', 'section', 'row', 'column', 'headline', 'text', 'image', 'button', 'button_item', 'divider'];
    const MAX_BYTES = 524288;
    const MAX_NODES = 250;

    // Active controls and known inactive defaults of the installed 5.0.58 / 5.0.59 elements.
    // Validate without mutating the source or projecting away properties for a later save.
    private const ALIGN = ['', 'left', 'center', 'right'];
    private const FIELDS = [
        'layout' => [],
        'section' => [
            'style'=>['default'], 'width'=>['default'], 'vertical_align'=>['middle'],
            'title_position'=>['top-left'], 'title_rotation'=>['left'], 'title_breakpoint'=>['xl'],
            'image_position'=>['center-center'],
        ],
        'row' => ['layout'=>['', '1-2,1-2', '1-3,2-3', '2-3,1-3']],
        'column' => [
            'position_sticky_breakpoint'=>['m'], 'image_position'=>['center-center'],
            'width_medium'=>['', '1-2', '1-3', '2-3'],
        ],
        'headline' => [
            'content'=>true, 'link'=>true, 'title_element'=>['h1','h2','h3','h4','h5','h6'],
            'text_align'=>self::ALIGN, 'image_align'=>['left'], 'image_margin'=>['xsmall'],
        ],
        'text' => [
            'content'=>true, 'text_align'=>self::ALIGN,
            'margin_top'=>['default'], 'margin_bottom'=>['default'], 'column_breakpoint'=>['m'],
        ],
        'image' => [
            'image'=>true, 'image_alt'=>true, 'image_width'=>true, 'image_height'=>true,
            'link'=>true, 'text_align'=>self::ALIGN, 'margin_top'=>['default'],
            'margin_bottom'=>['default'], 'image_svg_color'=>['emphasis'],
        ],
        'button' => [
            'text_align'=>self::ALIGN, 'grid_column_gap'=>['small'], 'grid_row_gap'=>['small'],
            'margin_top'=>['default'], 'margin_bottom'=>['default'],
        ],
        'button_item' => [
            'content'=>true, 'link'=>true, 'button_style'=>['default','primary','secondary'],
            'icon'=>[''], 'icon_align'=>['left'], 'dialog_layout'=>['modal'], 'dialog_offcanvas_flip'=>[true],
        ],
        'divider' => ['divider_element'=>['hr'], 'divider_style'=>['','small'], 'divider_align'=>self::ALIGN],
    ];
    private const CHILDREN = [
        'layout'=>['section'], 'section'=>['row'], 'row'=>['column'],
        'column'=>['headline','text','image','button','divider'], 'button'=>['button_item'],
    ];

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

    /** The sample has no dependency on a published page, actual media or subscriber data. */
    public static function sample(string $version): object
    {
        $element = static function (string $type, array $props, array $children = []): object {
            $node = (object) ['type'=>$type, 'props'=>(object) $props];
            if ($children) { $node->children = $children; }
            return $node;
        };
        $heading = static fn(string $copy) => $element('headline', ['content'=>$copy, 'title_element'=>'h2']);
        $text = static fn(string $copy) => $element('text', ['content'=>'<p>' . $copy . '</p>']);
        $intro = $element('column', [], [
            $element('headline', ['content'=>esc_html__('This week in the garden', 'yt-news'), 'title_element'=>'h1']),
            $text(esc_html__('Two small jobs will help your garden through the summer.', 'yt-news')),
            $element('divider', ['divider_element'=>'hr']),
        ]);
        $first = $element('column', ['width_medium'=>'1-2'], [
            $heading(esc_html__('Water early', 'yt-news')),
            $text(esc_html__('Water the roots before the sun gets hot.', 'yt-news')),
        ]);
        $second = $element('column', ['width_medium'=>'1-2'], [
            $heading(esc_html__('Help the bees', 'yt-news')),
            $text(esc_html__('Leave a few herbs to flower for visiting bees.', 'yt-news')),
        ]);
        $action = $element('button_item', [
            'content'=>__('Read the garden guide', 'yt-news'), 'link'=>'https://example.org/', 'button_style'=>'primary',
        ]);
        $section = $element('section', [], [
            $element('row', [], [$intro]),
            $element('row', ['layout'=>'1-2,1-2'], [$first, $second]),
            $element('row', [], [$element('column', [], [$element('button', ['text_align'=>'center'], [$action])])]),
        ]);
        return (object) ['type'=>'layout', 'version'=>$version, 'children'=>[$section]];
    }

    public static function valid($node, string $version): bool
    {
        return self::issue($node, $version) === '';
    }

    /** First error in reading order. Never reflect a submitted value, property name or URL. */
    public static function issue($layout, string $version): string
    {
        return self::validate($layout, $version, false);
    }

    /** Earlier drafts allowed present but blank text. Open these for correction, never save a blank field. */
    public static function storedIssue(object $layout, string $version): string
    {
        return self::validate($layout, $version, true);
    }

    private static function validate($layout, string $version, bool $allowBlank): string
    {
        $json = json_encode($layout, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES, 24);
        if (!is_string($json) || strlen($json) > self::MAX_BYTES) {
            return __('Use a simpler layout of up to 512 KiB with valid text.', 'yt-news');
        }
        if (!$layout instanceof \stdClass || ($layout->type ?? null) !== 'layout'
            || ($layout->version ?? null) !== $version || !preg_match('/\A[0-9]+\.[0-9]+\.[0-9]+\z/', $version)) {
            return __('Reopen this draft with the builder version that saved it.', 'yt-news');
        }
        $count = 0;
        return self::part($layout, '', $count, $allowBlank);
    }

    private static function label(string $type): string
    {
        return match ($type) {
            'section'=>__('Section', 'yt-news'), 'row'=>__('Row', 'yt-news'),
            'column'=>__('Column', 'yt-news'), 'headline'=>__('Headline', 'yt-news'),
            'text'=>__('Text', 'yt-news'), 'image'=>__('Image', 'yt-news'),
            'button'=>__('Button', 'yt-news'), 'button_item'=>__('Button item', 'yt-news'),
            'divider'=>__('Divider', 'yt-news'), default=>__('Item', 'yt-news'),
        };
    }

    private static function part(object $node, string $path, int &$count, bool $allowBlank, string $width = ''): string
    {
        if (++$count > self::MAX_NODES) {
            return __('Keep the layout within 250 items, including sections, rows, columns and individual buttons.', 'yt-news');
        }
        $type = $node->type;
        $prefix = $path === '' ? '' : $path . ' — ';
        $keys = ['type','props','children','name'];
        if ($type === 'layout') { $keys[] = 'version'; }
        $props = property_exists($node, 'props') ? $node->props : [];
        $children = property_exists($node, 'children') ? $node->children : [];
        if (array_diff(array_keys((array) $node), $keys)
            || (property_exists($node,'name') && (!is_string($node->name) || strlen($node->name)>180
                || !NewsletterContent::plain($node->name)))
            || (!$props instanceof \stdClass && $props !== []) || !is_array($children) || !array_is_list($children)) {
            return $prefix . __('Use the built-in newsletter elements without custom data or dynamic sources.', 'yt-news');
        }
        $props = (array) $props;
        $issue = self::properties($type, $props, $allowBlank);
        if ($issue !== '') { return $prefix . $issue; }

        $allowed = self::CHILDREN[$type] ?? [];
        // The native row control writes its comma-separated layout to the medium column widths.
        $widths = $type === 'row' ? explode(',', $props['layout'] ?? '') : [];
        if (($type === 'row' && count($children) !== count($widths))
            || ($type === 'column' && ($props['width_medium'] ?? '') !== $width)) {
            return $prefix . __('Choose a whole row, equal halves or a one-third and two-thirds split.', 'yt-news');
        }
        if ($type === 'button' && (count($children) < 1 || count($children) > 2)) {
            return $prefix . __('Add one or two buttons with a label and a link.', 'yt-news');
        }
        if ($allowed && !$children) {
            return $prefix . __('Add content here or remove this empty part of the layout.', 'yt-news');
        }
        foreach ($children as $index=>$child) {
            $kind = $child instanceof \stdClass ? ($child->type ?? null) : null;
            $known = is_string($kind) && in_array($kind, $allowed, true);
            $location = ($path === '' ? '' : $path . ' → ') . self::label($known ? $kind : '') . ' ' . ($index + 1);
            if (!$known) {
                return $location . ' — ' . __('Remove this unsupported item or move it to a compatible position.', 'yt-news');
            }
            $error = self::part($child, $location, $count, $allowBlank, $widths[$index] ?? '');
            if ($error !== '') { return $error; }
        }
        return '';
    }

    private static function properties(string $type, array $props, bool $allowBlank): string
    {
        foreach ($props as $key=>$value) {
            if ($type === 'section' && $key === 'yt_news_articles') {
                if (!NewsletterArticles::source($value)) {
                    return __('Remove this damaged article section and insert the articles again.', 'yt-news');
                }
                continue;
            }
            if ($key === 'status' && $type !== 'layout' && $value === '') { continue; }
            $rule = self::FIELDS[$type][$key] ?? null;
            if ($rule !== true && (!$rule || !in_array($value, $rule, true))) {
                return __('Undo the unsupported setting or replace this item with a default newsletter element.', 'yt-news');
            }
        }
        $link = array_key_exists('link', $props) ? $props['link'] : '';
        if (($link !== '' || $type === 'button_item') && (!is_string($link) || !NewsletterContent::url($link))) {
            return __('Enter a full HTTPS link, such as https://example.org/.', 'yt-news');
        }
        $content = $props['content'] ?? null;
        if ($type === 'headline' || $type === 'text') {
            if (!is_string($content) || !NewsletterContent::rich($content, false, $link === '')
                || (!$allowBlank && !self::visible(strip_tags($content)))) {
                return __('Enter text with basic formatting. Remove embeds, custom styles and nested links.', 'yt-news');
            }
        }
        if ($type === 'button_item' && !self::label_ok($content)) {
            return __('Enter a short, plain text label for this button.', 'yt-news');
        }
        if ($type === 'image') {
            if (!is_string($props['image'] ?? null) || !NewsletterContent::imagePath($props['image'])) {
                return __('Select a public JPEG, PNG or GIF from the site media library.', 'yt-news');
            }
            if (!self::label_ok($props['image_alt'] ?? null)) {
                return __('Describe the image in the Image Alt field.', 'yt-news');
            }
            foreach (['image_width','image_height'] as $key) {
                if (!array_key_exists($key, $props) || $props[$key] === '') { continue; }
                $size = $props[$key];
                if ((!is_int($size) && !is_string($size)) || !preg_match('/\A[1-9][0-9]{0,3}\z/', (string)$size)
                    || (int)$size < 16 || (int)$size > 8192) {
                    return __('Use whole pixel dimensions from 16 to 8192 or leave them blank.', 'yt-news');
                }
            }
        }
        return '';
    }

    private static function label_ok($value): bool
    {
        return is_string($value) && strlen($value) <= 1024 && NewsletterContent::plain($value)
            && self::visible($value);
    }

    private static function visible(string $value): bool
    {
        return preg_match('/[^\s\p{Z}\p{Cf}]/u', html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8')) === 1;
    }
}
