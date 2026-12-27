<?php
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

require_once __DIR__ . '/class-newsletter-elements.php';
require_once __DIR__ . '/class-newsletter-page.php';

/** Newsletter manifest. Only the validated native tree may reach the installed builder. */
final class NewsletterLayout
{
    const CORE = ['layout', 'section', 'row', 'column', 'headline', 'text', 'image', 'button', 'button_item', 'divider'];
    const TYPES = [...self::CORE, ...NewsletterElements::BLOCKS, 'grid_item','gallery_item','list_item','description_list_item','accordion_item'];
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
        'row' => ['layout'=>['', '1-2,1-2', '1-3,2-3', '2-3,1-3','1-3,1-3,1-3','1-4,1-4,1-4,1-4',
            '1-5,1-5,1-5,1-5,1-5','1-6,1-6,1-6,1-6,1-6,1-6']],
        'column' => [
            'position_sticky_breakpoint'=>['m'], 'image_position'=>['center-center'],
            'width_medium'=>['', '1-2', '1-3', '2-3','1-4','1-5','1-6'],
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
        'column'=>['headline','text','image','button','divider',...NewsletterElements::BLOCKS], 'button'=>['button_item'],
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

    /** Editor precheck only. The Media Library can supply a missing description before strict validation. */
    public static function draftIssue($layout, string $version): string
    {
        return self::validate($layout, $version, false, true);
    }

    /** Earlier drafts allowed present but blank text. Open these for correction, never save a blank field. */
    public static function storedIssue(object $layout, string $version): string
    {
        return self::validate($layout, $version, true);
    }

    private static function validate($layout, string $version, bool $allowBlank, bool $fillAlt = false): string
    {
        $json = json_encode($layout, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES, 24);
        if (!is_string($json) || strlen($json) > self::MAX_BYTES) {
            return __('Use a simpler layout of up to 512 KiB with valid text.', 'yt-news');
        }
        if (!$layout instanceof \stdClass || ($layout->type ?? null) !== 'layout'
            || ($layout->version ?? null) !== $version || !preg_match('/\A[0-9]+\.[0-9]+\.[0-9]+\z/', $version)) {
            return __('Reopen this draft with the builder version that saved it.', 'yt-news');
        }
        if (property_exists($layout, 'yt_news_body')) {
            $page = NewsletterPage::data($layout);
            if (!$page) { return __('The editable page body is damaged. Restore a saved copy.', 'yt-news'); }
            if ($page->issue !== '') {
                if ($allowBlank && ($layout->children ?? null) === []) { return ''; }
                return $page->issue;
            }
        }
        $count = 0;
        return self::part($layout, '', $count, $allowBlank, $fillAlt);
    }

    private static function label(string $type): string
    {
        return match ($type) {
            'section'=>__('Section', 'yt-news'), 'row'=>__('Row', 'yt-news'),
            'column'=>__('Column', 'yt-news'), 'headline'=>__('Headline', 'yt-news'),
            'text'=>__('Text', 'yt-news'), 'image'=>__('Image', 'yt-news'),
            'button'=>__('Button', 'yt-news'), 'button_item'=>__('Button item', 'yt-news'),
            'divider'=>__('Divider', 'yt-news'), 'panel'=>__('Panel', 'yt-news'),
            'grid'=>__('Grid', 'yt-news'), 'gallery'=>__('Gallery', 'yt-news'),
            'description_list'=>__('Description List', 'yt-news'), 'list'=>__('List', 'yt-news'),
            'quotation'=>__('Quotation', 'yt-news'), 'alert'=>__('Alert', 'yt-news'),
            'accordion'=>__('Accordion', 'yt-news'), default=>__('Item', 'yt-news'),
        };
    }

    private static function part(object $node, string $path, int &$count, bool $allowBlank, bool $fillAlt, string $width = ''): string
    {
        if (++$count > self::MAX_NODES) {
            return __('Keep the layout within 250 items, including sections, rows, columns and individual buttons.', 'yt-news');
        }
        $type = $node->type;
        $prefix = $path === '' ? '' : $path . ' — ';
        $keys = ['type','props','children','name'];
        if ($type === 'layout') { $keys[] = 'version'; $keys[] = 'yt_news_body'; }
        $props = property_exists($node, 'props') ? $node->props : [];
        $children = property_exists($node, 'children') ? $node->children : [];
        if (array_diff(array_keys((array) $node), $keys)
            || (property_exists($node,'name') && (!is_string($node->name) || strlen($node->name)>180
                || !NewsletterContent::plain($node->name)))
            || (!$props instanceof \stdClass && $props !== []) || !is_array($children) || !array_is_list($children)) {
            return $prefix . __('Use the newsletter controls for dynamic posts and remove custom data or other sources.', 'yt-news');
        }
        $props = (array) $props;
        $issue = self::properties($type, $props, $allowBlank, $fillAlt);
        if ($issue !== '') { return $prefix . $issue; }

        $allowed = isset(NewsletterElements::ITEMS[$type])
            ? [NewsletterElements::ITEMS[$type]] : (self::CHILDREN[$type] ?? []);
        // The native row control writes its comma-separated layout to the medium column widths.
        $widths = $type === 'row' ? explode(',', $props['layout'] ?? '') : [];
        if (($type === 'row' && count($children) !== count($widths))
            || ($type === 'column' && ($props['width_medium'] ?? '') !== $width)) {
            return $prefix . __('Choose a full row, up to six equal columns or a one-third and two-thirds split.', 'yt-news');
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
            $error = self::part($child, $location, $count, $allowBlank, $fillAlt, $widths[$index] ?? '');
            if ($error !== '') { return $error; }
        }
        if (array_key_exists('yt_news_posts', $props) && !NewsletterCollections::source($node)) {
            return $prefix . __('Reapply the post selection in Grid or List.', 'yt-news');
        }
        return '';
    }

    private static function properties(string $type, array $props, bool $allowBlank, bool $fillAlt): string
    {
        $extra = NewsletterElements::controls($type) !== null;
        foreach ($props as $key=>$value) {
            if (in_array($type, ['section','column'], true)) {
                if ($key === 'style' && in_array($value, ['default','muted','primary','secondary'], true)) { continue; }
                if ($key === 'background_color' && is_string($value) && preg_match('/\A#[0-9A-Fa-f]{6}\z/', $value)) { continue; }
            }
            if (in_array($type, ['text','headline'], true)) {
                if ($key === 'text_color' && is_string($value)
                    && (in_array($value, ['muted','primary','secondary','success','warning','danger','emphasis'], true)
                        || preg_match('/\A#[0-9A-Fa-f]{6}\z/', $value))) { continue; }
                if ($key === 'text_size' && in_array($value, ['small','default','large','lead','meta'], true)) { continue; }
            }
            if (($type === 'grid' || $type === 'list') && $key === 'yt_news_posts') { continue; }
            if ($type === 'section' && $key === 'yt_news_articles') {
                if (!NewsletterArticles::source($value)) {
                    return __('Remove this damaged article section and insert the articles again.', 'yt-news');
                }
                continue;
            }
            if ($key === 'status' && $type !== 'layout' && $value === '') { continue; }
            if ($extra && NewsletterElements::accepts($type, (string)$key, $value)) { continue; }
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
        if ($extra && !isset(NewsletterElements::ITEMS[$type])) {
            foreach (['title','meta','author','footer','link_text'] as $field) {
                if (($props[$field] ?? '') !== '' && !self::label_ok($props[$field])) {
                    return __('Keep titles, captions and link labels short and use plain text.', 'yt-news');
                }
            }
            $copy = $content ?? '';
            $inlineLink = $type === 'list_item' && $link !== '';
            if ($copy !== '' && (!NewsletterContent::rich($copy, false, !$inlineLink) || !self::visible(strip_tags($copy)))) {
                return __('Enter text with basic formatting. Remove embeds, custom styles and nested links.', 'yt-news');
            }
            if ($inlineLink && !NewsletterContent::rich(NewsletterElements::inline($copy), true, false)) {
                return __('Use basic formatting and a single paragraph for a linked list item.', 'yt-news');
            }
            $title = ($props['title'] ?? '') !== '';
            $picture = ($props['image'] ?? '') !== '';
            if (!$picture && ($props['image_alt'] ?? '') !== '' && !self::label_ok($props['image_alt'])) {
                return __('Enter a description in Image Alt or add alt text to this image in the WordPress Media Library.', 'yt-news');
            }
            if ($type === 'gallery_item' && !$picture) {
                return __('Choose a Media Library image for this gallery item.', 'yt-news');
            }
            if ($type === 'quotation' && $link !== '' && ($props['author'] ?? '') === '') {
                return __('Add an author for the quotation link or remove the link.', 'yt-news');
            }
            if (($type === 'description_list_item' || $type === 'accordion_item') && !$title) {
                return __('Give this item a title.', 'yt-news');
            }
            if ($type === 'accordion_item' && !$picture && $copy === '' && $link === '') {
                return __('Add an answer, an image or a link to this accordion item.', 'yt-news');
            }
            if ((!$title && !$picture && $copy === '') || ($type === 'quotation' && $copy === '0')) {
                return __('Add content here or remove this empty part of the layout.', 'yt-news');
            }
            if ($picture) {
                return self::properties('image', array_intersect_key($props, ['image'=>1,'image_alt'=>1]), false, $fillAlt);
            }
        }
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
            $missing = !array_key_exists('image_alt', $props) || $props['image_alt'] === '';
            if (!($fillAlt && $missing) && !self::label_ok($props['image_alt'] ?? null)) {
                return __('Enter a description in Image Alt or add alt text to this image in the WordPress Media Library.', 'yt-news');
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
