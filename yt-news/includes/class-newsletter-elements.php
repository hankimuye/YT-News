<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }
require_once __DIR__ . '/class-newsletter-languages.php';

/** Native authoring controls. Each supported component has a static email equivalent. */
final class NewsletterElements
{
    public const BLOCKS = ['panel','grid','gallery','quotation','list','description_list','alert','accordion'];
    public const ITEMS = [
        'grid'=>'grid_item', 'gallery'=>'gallery_item', 'list'=>'list_item',
        'description_list'=>'description_list_item', 'accordion'=>'accordion_item',
    ];
    public const PICTURES = ['panel','grid_item','gallery_item','accordion_item'];
    private const CARD = ['title','meta','content','image','image_alt','link','link_text'];
    private const FIELDS = [
        'panel'=>self::CARD, 'grid_item'=>self::CARD, 'gallery_item'=>self::CARD,
        'accordion_item'=>['title','content','image','image_alt','link','link_text'],
        'quotation'=>['content','author','link','footer'],
        'alert'=>['title','content','link'],
        'list_item'=>['content','link'],
        'description_list_item'=>['title','meta','content','link'],
    ];

    public static function controls(string $type): ?array
    {
        return isset(self::ITEMS[$type]) ? ['content'] : (self::FIELDS[$type] ?? null);
    }

    // The native save pass writes defaults back even for controls omitted from this editor.
    // Only these known, inactive settings may survive the round trip.
    private const IMAGE = [
        'image_align'=>'top','image_grid_width'=>'1-2','image_grid_breakpoint'=>'m','image_svg_color'=>'emphasis',
        'content_column_breakpoint'=>'m',
    ];
    private const TITLE = [
        'title_element'=>'h3','title_hover_style'=>'reset','meta_style'=>'text-meta',
        'meta_align'=>'below-title','meta_element'=>'div','link_style'=>'default',
        'margin_top'=>'default','margin_bottom'=>'default',
    ];
    private const PANEL = [
        ...self::IMAGE,...self::TITLE,'title_align'=>'top','title_grid_width'=>'1-2','title_grid_breakpoint'=>'m',
    ];
    private const SHOW = ['show_title'=>true,'show_meta'=>true,'show_content'=>true,'show_link'=>true];
    private const GRID = [
        ...self::SHOW,'show_hover_image'=>true,'show_hover_video'=>true,
        'grid_default'=>'1','grid_medium'=>'3','filter_style'=>'tab','filter_all'=>true,'filter_position'=>'top',
        'filter_align'=>'left','filter_grid_width'=>'auto','filter_grid_breakpoint'=>'m','lightbox_bg_close'=>true,
        'link_text'=>'Read more','item_animation'=>true,
    ];
    private const FIXED = [
        'alert'=>['title_element'=>'h3'],
        'panel'=>self::PANEL,
        'grid'=>[...self::GRID,...self::PANEL,'show_image'=>true,'show_video'=>true],
        'gallery'=>[...self::GRID,...self::TITLE,'overlay_mode'=>'cover','overlay_hover'=>true,
            'overlay_style'=>'overlay-primary','overlay_position'=>'center','text_color'=>'light',
            'overlay_transition'=>'fade','text_align'=>'center'],
        'accordion'=>[...self::IMAGE,'show_image'=>true,'show_link'=>true,'collapsible'=>true,
            'link_text'=>'Read more','link_style'=>'default'],
        'list'=>['show_image'=>true,'show_link'=>true,'list_type'=>'vertical','list_element'=>'ul',
            'list_horizontal_separator'=>', ','column_breakpoint'=>'m','image_svg_color'=>'emphasis',
            'image_align'=>'left','image_vertical_align'=>true],
        'description_list'=>[...self::SHOW,'list_element'=>'ul','column_breakpoint'=>'m','layout'=>'grid-2',
            'title_grid_width'=>'auto','title_grid_column_gap'=>'small','title_grid_row_gap'=>'small',
            'title_element'=>'div','meta_style'=>'text-meta','meta_align'=>'below-content'],
    ];

    public static function accepts(string $type, string $key, mixed $value): bool
    {
        if (isset(self::FIXED[$type][$key]) && self::FIXED[$type][$key] === $value) { return true; }
        // Use two across on the canvas. Older native defaults use three.
        if (($type === 'grid' || $type === 'gallery') && $key === 'grid_medium' && $value === '2') { return true; }
        if (isset(self::ITEMS[$type]) || !is_string($value)) { return false; }
        return in_array($key, self::FIELDS[$type] ?? [], true);
    }

    /** The native rich editor sometimes wraps a single line in a paragraph. */
    public static function inline(string $content): string
    {
        $copy = trim($content);
        return str_starts_with($copy, '<p>') && str_ends_with($copy, '</p>') ? substr($copy, 3, -4) : $copy;
    }

    /** Split full-width grids into ordinary responsive email rows, without changing the saved tree. */
    public static function rows(object $row): iterable
    {
        if (count($row->children) !== 1) { yield $row; return; }
        $pending = [];
        $column = static fn(array $children, string $width = ''): object =>
            (object)['children'=>$children, 'props'=>(object)['width_medium'=>$width]];
        foreach ($row->children[0]->children as $index=>$node) {
            if (!in_array($node->type, ['grid','gallery'], true)) {
                $pending[$index] = $node;
                continue;
            }
            if ($pending) { yield (object)['children'=>[$column($pending)]]; $pending = []; }
            foreach (array_chunk($node->children, 2) as $pair) {
                $width = count($pair) === 2 ? '1-2' : '';
                $columns = [];
                foreach ($pair as $item) { $columns[] = $column([$index=>$item], $width); }
                yield (object)['children'=>$columns];
            }
        }
        if ($pending) { yield (object)['children'=>[$column($pending)]]; }
    }

    private static function node(string $type, array $props): object
    {
        return (object)['type'=>$type,'props'=>(object)$props];
    }

    private static function linked(string $label, string $link): string
    {
        if ($link === '') { return $label; }
        return '<a href="' . htmlspecialchars($link, ENT_QUOTES | ENT_HTML5, 'UTF-8') . '">' . $label . '</a>';
    }

    /** Parse each authored field independently. Count the generated structure in the newsletter token budget. */
    public static function listTokens(object $node, int $remaining): ?array
    {
        $tokens = [['type'=>'open','tag'=>'ul']];
        foreach ($node->children as $child) {
            $p = $child->props;
            $link = $p->link ?? '';
            $item = $link === '' ? NewsletterContent::tokens($p->content)
                : NewsletterContent::tokens(self::inline($p->content), true, false);
            if (!$item) { return null; }
            $tokens[] = ['type'=>'open','tag'=>'li'];
            if ($link !== '') { $tokens[] = ['type'=>'open','tag'=>'a','href'=>$link]; }
            array_push($tokens, ...$item);
            if ($link !== '') { $tokens[] = ['type'=>'close','tag'=>'a']; }
            $tokens[] = ['type'=>'close','tag'=>'li'];
            if (count($tokens) >= $remaining) { return null; } // Reserve the closing ul.
        }
        $tokens[] = ['type'=>'close','tag'=>'ul'];
        return $tokens;
    }

    public static function alertTokens(object $p): ?array
    {
        $body = NewsletterContent::tokens($p->content ?? '');
        $link = $p->link ?? '';
        $title = $p->title ?? '';
        if ($body === null || ($title === '' && $link === '')) { return $body; }
        $extra = NewsletterContent::tokens($title === '' ? '<p>' . self::linked($link, $link) . '</p>'
            : '<p><strong>' . self::linked($title, $link) . '</strong></p>');
        if ($extra === null) { return null; }
        return $title === '' ? [...$body, ...$extra] : [...$extra, ...$body];
    }

    /** Only called after full tree validation. Lists and alerts retain separate fields until projection. */
    public static function expand(object $node, string $language): iterable
    {
        $type = $node->type;
        if (self::controls($type) === null || $type === 'list' || $type === 'alert') { yield $node; return; }
        if (isset(self::ITEMS[$type])) {
            foreach ($node->children as $item) { yield from self::expand($item, $language); }
            return;
        }
        $p = $node->props;
        $link = $p->link ?? '';
        $title = $p->title ?? '';
        $copy = $p->content ?? '';
        if ($type === 'quotation') {
            yield self::node('quotation', ['content'=>$copy]);
            $author = self::linked($p->author ?? '', $link);
            $credit = implode(' · ', array_filter([$author, $p->footer ?? ''], static fn($s)=>$s !== ''));
            if ($credit !== '') { yield self::node('text', ['content'=>'— ' . $credit]); }
            return;
        }
        $button = $p->link_text ?? '';
        $default = NewsletterLanguages::text($language, 'Read more');
        if ($link !== '' && $button === '' && in_array($type, ['grid_item','gallery_item','accordion_item'], true)) {
            $button = $default;
        }
        $picture = ($p->image ?? '') !== '';
        if ($picture) {
            yield self::node('image', ['image'=>$p->image,'image_alt'=>$p->image_alt,'link'=>$link]);
        }
        if ($title !== '') {
            yield self::node('headline', ['content'=>$title, 'title_element'=>'h3', 'link'=>$button === '' ? $link : '']);
        }
        if (($p->meta ?? '') !== '') {
            yield self::node('text', ['content'=>'<em>' . $p->meta . '</em>']);
        }
        if ($copy !== '') { yield self::node('text', ['content'=>$copy]); }
        if ($link !== '' && ($button !== '' || (!$picture && $title === ''))) {
            $label = $button !== '' ? $button : $default;
            yield (object)['type'=>'button','children'=>[self::node('button_item',['content'=>$label,'link'=>$link])]];
        }
    }
}
