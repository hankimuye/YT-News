<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/** Convert an already resolved page body. No CSS, custom attributes, queries or raw HTML reach the email. */
final class NewsletterProjection
{
    private int $visited = 0;

    public static function convert(object $body, string $version): object
    {
        try {
            $self = new self();
            if (($body->type ?? '') !== 'layout') { self::unsupported(); }
            $sections = [];
            foreach ($self->children($body) as $section) {
                if ($section->type !== 'section') { self::unsupported(); }
                $props = (array)($section->props ?? []);
                $rows = [];
                $intro = self::intro($section);
                if ($intro) { $rows[] = self::node('row', [], [self::node('column', [], $intro)]); }
                foreach ($self->children($section) as $row) {
                    if ($row->type !== 'row') { self::unsupported(); }
                    array_push($rows, ...$self->rows($row));
                }
                $style = self::background($props);
                if (isset($props['yt_news_articles'])) { $style['yt_news_articles'] = $props['yt_news_articles']; }
                if ($rows) { $sections[] = self::node('section', $style, $rows); }
            }
            if (!$sections) { self::emptyBody(); }
            $layout = (object)['type'=>'layout', 'version'=>$version, 'children'=>$sections];
            $issue = NewsletterLayout::draftIssue($layout, $version);
            if ($issue !== '') { throw new \DomainException($issue); }
            return $layout;
        } catch (\DomainException $error) {
            return new \WP_Error('newsletter_projection', $error->getMessage());
        }
    }

    private static function unsupported(): never
    {
        throw new \DomainException(__('This block needs a web page. Use a public link or replace it with text and a picture for email.', 'yt-news'));
    }

    private static function emptyBody(): never
    {
        throw new \DomainException(__('No visible content was found. Check the element fields and dynamic sources.', 'yt-news'));
    }

    private function children(object $node): iterable
    {
        $children = $node->children ?? [];
        if (!is_array($children) || !array_is_list($children)) { self::unsupported(); }
        foreach ($children as $child) {
            if (++$this->visited > NewsletterLayout::MAX_NODES) {
                throw new \DomainException(__('Limit the number of items returned by your newsletter sources.', 'yt-news'));
            }
            if (!is_object($child) || !is_string($child->type ?? null)) { self::unsupported(); }
            $p = (array)($child->props ?? []);
            if (($p['status'] ?? '') !== 'disabled') { yield $child; }
        }
    }

    private static function node(string $type, array $props = [], array $children = []): object
    {
        $node = (object)['type'=>$type,'props'=>(object)array_filter($props, static fn($v)=>$v !== '' && $v !== null)];
        if ($children) { $node->children = $children; }
        return $node;
    }

    private static function field(array $props, string $name): string
    {
        $value = $props[$name] ?? '';
        if (!is_scalar($value)) { self::unsupported(); }
        return trim((string)$value);
    }

    private static function choice(string $value, array $allowed, string $fallback = ''): string
    {
        return in_array($value, $allowed, true) ? $value : $fallback;
    }

    private static function background(array $p): array
    {
        $name = preg_replace('/^(tile|card)-/', '', self::field($p, 'style'));
        $style = self::choice($name, ['muted','primary','secondary']);
        $hex = self::field($p, 'background_color');
        if ($style !== '') { return ['style'=>$style]; }
        return preg_match('/^#[a-f0-9]{6}$/iD', $hex) ? ['background_color'=>$hex] : [];
    }

    private static function align(array $p): string
    {
        return self::choice(self::field($p, 'text_align') ?: self::field($p, 'block_align'), ['left','center','right']);
    }

    private static function font(array $p): array
    {
        $color = self::field($p, 'title_color') ?: self::field($p, 'text_color');
        $size = self::field($p, 'text_style') ?: self::field($p, 'text_size');
        return [
            'text_align'=>self::align($p),
            'text_size'=>self::choice($size, ['small','default','large','lead','meta']),
            'text_color'=>preg_match('/^#[a-f0-9]{6}$/iD', $color) ? $color :
                self::choice($color, ['muted','primary','secondary','success','warning','danger','emphasis']),
        ];
    }

    /** Preserve supported widths. Project large or irregular rows in reading order. */
    private function rows(object $row): array
    {
        $columns = $widths = [];
        $layout = explode(',', self::field((array)($row->props ?? []), 'layout'));
        foreach ($this->children($row) as $i=>$column) {
            if ($column->type !== 'column') { self::unsupported(); }
            $p = (array)($column->props ?? []);
            $blocks = $this->blocks($column);
            if (!$blocks) { continue; }
            $columns[] = self::node('column', self::background($p), $blocks);
            $widths[] = self::field($p, 'width_medium') ?: ($layout[$i] ?? '');
        }
        $count = count($columns);
        if (!$count) { return []; }
        if ($count === 1) { return [self::node('row', [], $columns)]; }
        if ($count > 6) { return array_map(static fn($column)=>self::node('row', [], [$column]), $columns); }
        if (!in_array(implode(',', $widths), ['1-3,2-3','2-3,1-3'], true)) {
            $widths = array_fill(0, $count, '1-' . $count);
        }
        foreach ($columns as $i=>$column) { $column->props->width_medium = $widths[$i]; }
        return [self::node('row', ['layout'=>implode(',', $widths)], $columns)];
    }

    private function blocks(object $node, int $depth = 0): array
    {
        if ($depth > 16) { self::unsupported(); }
        $blocks = self::intro($node);
        foreach ($this->children($node) as $child) {
            if (in_array($child->type, ['layout','fragment','section','column','row','sublayout'], true)) {
                array_push($blocks, ...$this->blocks($child, $depth + 1));
            } else {
                array_push($blocks, ...$this->element($child));
            }
        }
        return $blocks;
    }

    /** A media-only section or column becomes a block. Omit decorative backgrounds behind text. */
    private static function intro(object $node): array
    {
        if (!in_array($node->type, ['section','column'], true)) { return []; }
        $p = (array)($node->props ?? []);
        $blocks = [];
        $title = $node->type === 'section' ? self::label(self::field($p, 'title')) : '';
        if ($title !== '') { $blocks[] = self::node('headline', ['content'=>$title,'title_element'=>'h2']); }
        if ($blocks || !empty($node->children)) { return $blocks; }
        if (self::field($p, 'image') !== '') {
            $blocks[] = self::node('image', self::picture($p, $title));
        } elseif (self::field($p, 'video') !== '') {
            array_push($blocks, ...self::video($p));
        }
        return $blocks;
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function decode(string $value): string
    {
        return html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private static function label(string $value): string
    {
        if ($value === '') { return ''; }
        $value = preg_replace('~<br\s*/?>|</(?:div|p|li|h[1-6])>~i', ' ', $value);
        return self::escape(trim(self::decode(wp_strip_all_tags($value, true))));
    }

    private static function link(string $url): string
    {
        if ($url === '') { return ''; }
        $url = self::decode($url);
        if (str_starts_with($url, '//')) {
            $url = 'https:' . $url;
        } elseif (!preg_match('/^[a-z][a-z0-9+.-]*:/i', $url) && !str_starts_with($url, '#')) {
            $base = rtrim(home_url('/'), '/');
            if (str_starts_with($url, '/')) { $base = preg_replace('~^(https://[^/]+).*$~i', '$1', $base); }
            $url = $base . '/' . ltrim($url, '/');
        }
        if (!NewsletterContent::url($url)) {
            throw new \DomainException(__('Use an HTTPS destination or a site path. Page anchors alone do not open a website from email.', 'yt-news'));
        }
        return $url;
    }

    // The full media inspection also checks the upload path, attachment and file.
    private static function siteImage(string $image): bool
    {
        if (!NewsletterContent::imagePath($image)) { return false; }
        if (!str_contains($image, ':')) { return true; }
        $site = parse_url(home_url('/'));
        $source = parse_url($image);
        return isset($site['host'], $source['host']) && strcasecmp($site['host'], $source['host']) === 0
            && ($site['port'] ?? 443) === ($source['port'] ?? 443);
    }

    private static function picture(array $p, string $alt = ''): array
    {
        $image = self::decode(self::field($p, 'image'));
        if ($image === '') { return []; }
        if (!self::siteImage($image)) {
            throw new \DomainException(__('Select a public JPEG, PNG or GIF from the site media library.', 'yt-news'));
        }
        return ['image'=>$image, 'image_alt'=>self::label(self::field($p, 'image_alt')) ?: $alt];
    }

    private static function image(array $p): object
    {
        $width = self::field($p, 'image_width');
        $props = self::picture($p) + ['link'=>self::link(self::field($p, 'link')), 'text_align'=>self::align($p)];
        if (preg_match('/^[0-9]{1,4}$/D', $width) && (int)$width >= 16 && (int)$width <= 8192) {
            $props['image_width'] = (int)$width;
        }
        return self::node('image', $props);
    }

    /** Rebuild styled rich text with only the tags understood by both serializers. */
    private static function rich(string $html): string
    {
        if (NewsletterContent::rich($html)) { return $html; }
        $body = self::document($html);
        return trim(self::markup($body));
    }

    private static function document(string $html): \DOMElement
    {
        if (strlen($html) > 65536 || !class_exists(\DOMDocument::class) || !preg_match('//u', $html)) {
            throw new \DomainException(__('Simplify the text formatting in this newsletter.', 'yt-news'));
        }
        // Never load external files or interpret active page widgets as newsletter copy.
        if (preg_match('~<(?:!doctype|html|head|body|script|style|template|object|embed|svg|form|input|textarea|select|canvas|iframe|video|audio)\b~i', $html)) {
            self::unsupported();
        }
        $dom = new \DOMDocument('1.0', 'UTF-8');
        $ok = $dom->loadHTML('<!doctype html><html><head><meta charset="UTF-8"></head><body>' . $html
            . '</body></html>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        if (!$ok || !($body = $dom->getElementsByTagName('body')->item(0))) { self::unsupported(); }
        return $body;
    }

    private static function markup(\DOMNode $node, int $depth = 0): string
    {
        if ($depth > 24) { self::unsupported(); }
        if ($node instanceof \DOMText) { return self::escape($node->textContent); }
        if (!$node instanceof \DOMElement) { return ''; }
        $name = strtolower($node->tagName);
        if ($name === 'img') {
            throw new \DomainException(__('Move the embedded picture into a separate Image element.', 'yt-news'));
        }
        $inside = '';
        foreach ($node->childNodes as $child) { $inside .= self::markup($child, $depth + 1); }
        if ($name === 'a' && $node->hasAttribute('href')) {
            $href = self::link(trim($node->getAttribute('href')));
            if ($href !== '') { return '<a href="' . self::escape($href) . '">' . $inside . '</a>'; }
        }
        return match ($name) {
            'b','i','u','s','strong','em','sub','sup','ol','ul','li','p' => '<' . $name . '>' . $inside . '</' . $name . '>',
            'br','hr' => '<br>',
            'h1','h2','h3','h4','h5','h6' => '<p><strong>' . $inside . '</strong></p>',
            'div','address','section','blockquote','tr','figcaption' => $inside . '<br>',
            'td','th' => $inside . ' ',
            default => $inside,
        };
    }

    /** In text or HTML, lift a nested picture into its own responsive block. */
    private static function text(array $p): array
    {
        $raw = self::field($p, 'content');
        $font = self::font($p);
        if (!preg_match('~<img\b~i', $raw)) {
            return [self::node('text', ['content'=>self::rich($raw)] + $font)];
        }
        $result = [];
        $copy = '';
        $flush = static function () use (&$copy, &$result, $font): void {
            if (trim(strip_tags($copy)) !== '') { $result[] = self::node('text', ['content'=>trim($copy)] + $font); }
            $copy = '';
        };
        $visit = static function (\DOMElement $part, string $url, int $depth) use (&$visit, &$result, &$copy, $flush, $p): void {
            if ($depth > 24) { self::unsupported(); }
            if ($part->tagName === 'a') { $url = self::link($part->getAttribute('href')); }
            if ($part->tagName === 'img') {
                $flush();
                $result[] = self::image(['image'=>$part->getAttribute('src'), 'image_alt'=>$part->getAttribute('alt'),
                    'link'=>$url, 'image_width'=>$part->getAttribute('width'), 'text_align'=>self::align($p)]);
                return;
            }
            foreach ($part->childNodes as $child) {
                if ($child instanceof \DOMElement && ($child->tagName === 'img' || $child->getElementsByTagName('img')->length)) {
                    $visit($child, $url, $depth + 1);
                } else {
                    $html = self::markup($child);
                    $copy .= $url !== '' && trim($html) !== '' ? '<a href="' . self::escape($url) . '">' . $html . '</a>' : $html;
                }
            }
        };
        $visit(self::document($raw), '', 0);
        $flush();
        unset($visit);
        return $result;
    }

    /** A poster links to the video. Automatic off-site thumbnails stay on the website. */
    private static function video(array $p): array
    {
        $link = self::link(self::field($p, 'video'));
        $title = self::label(self::field($p, 'video_title') ?: self::field($p, 'link_aria_label'));
        if ($title === '') { $title = __('Watch video', 'yt-news'); }
        $poster = self::field($p, 'poster');
        $blocks = [];
        if (self::siteImage($poster)) {
            $blocks[] = self::node('image', ['image'=>$poster,'image_alt'=>$title,'link'=>$link,'text_align'=>self::align($p)]);
        }
        $blocks[] = self::node('button', ['text_align'=>self::align($p)], [self::node('button_item', [
            'link'=>$link,'content'=>$title,'button_style'=>'primary',
        ])]);
        return $blocks;
    }

    private static function icon(array $p, string $url): string
    {
        $label = self::label(self::field($p, 'link_aria_label'));
        if ($label !== '') { return $label; }
        $icon = self::field($p, 'icon');
        if (preg_match('/^[a-zA-Z0-9_-]+$/D', $icon)) { return ucfirst(str_replace(['-','_'], ' ', $icon)); }
        return (string)parse_url($url, PHP_URL_HOST);
    }

    private function buttons(object $node, array $p): array
    {
        $items = [];
        foreach ($this->children($node) as $child) {
            if ($child->type !== 'button_item') { self::unsupported(); }
            $v = (array)($child->props ?? []);
            $link = self::link(self::field($v, 'link'));
            if ($link === '') {
                throw new \DomainException(__('Add a public link to each button. Dialogs cannot open inside an email.', 'yt-news'));
            }
            $text = self::label(self::field($v, 'content'));
            $style = self::choice(self::field($v, 'button_style'), ['primary','secondary'], 'default');
            $items[] = self::node('button_item', ['content'=>$text !== '' ? $text : self::icon($v, $link), 'link'=>$link, 'button_style'=>$style]);
        }
        if (!$items) { self::emptyBody(); }
        return array_map(static fn($pair)=>self::node('button', ['text_align'=>self::align($p)], $pair),
            array_chunk($items, 2));
    }

    private static function card(array $v, array $parent): array
    {
        // Table hides columns in its template, after the builder's data transforms.
        foreach (['title','meta','content','link','image','video','hover_image','hover_video'] as $name) {
            $key = 'show_' . $name;
            if (isset($parent[$key]) && !$parent[$key]) { unset($v[$name]); }
        }
        $title = self::label(self::field($v, 'title'));
        $meta = self::label(self::field($v, 'meta'));
        $content = self::rich(self::field($v, 'content'));
        $label = self::label(self::field($v, 'label'));
        if ($label !== '' && $label !== $title) { $title = $title === '' ? $label : $label . ' — ' . $title; }
        $link = self::link(self::field($v, 'link'));
        $link_text = self::label(self::field($v, 'link_text') ?: self::field($parent, 'link_text'));
        if ($link === '') { $link_text = ''; }
        $image = self::picture($v, $title);
        if (!$image && self::field($v, 'hover_image') !== '') {
            $image = self::picture(['image'=>$v['hover_image']], $title);
        }
        if (!$image && self::field($v, 'thumbnail') !== '') {
            $image = self::picture(['image'=>$v['thumbnail']], $title);
        }
        $video = self::field($v, 'video') ?: self::field($v, 'hover_video');
        if ($video !== '') {
            $content .= '<p><a href="' . self::escape(self::link($video)) . '">' . self::escape(__('Watch video', 'yt-news')) . '</a></p>';
        }
        if (!$image && $title === '' && $content === '') {
            if ($meta !== '') { $title = $meta; $meta = ''; }
            elseif ($link !== '' || self::field($v, 'icon') !== '') { $title = self::icon($v, $link); }
        }
        return compact('title','meta','content','link','link_text') + $image;
    }

    /** Keep attached RC5 article references bound to exactly their original generated values. */
    private function posts(object $node, array $p): object
    {
        $type = $node->type;
        $item = $type . '_item';
        $items = [];
        foreach ($this->children($node) as $child) {
            if ($child->type !== $item) { self::unsupported(); }
            $props = [];
            foreach (NewsletterElements::controls($item) as $key) {
                $value = ((array)($child->props ?? []))[$key] ?? null;
                if ($value !== null && $value !== false) { $props[$key] = $value; }
            }
            $items[] = self::node($item, $props);
        }
        $props = ['yt_news_posts'=>$p['yt_news_posts']];
        if ($type === 'grid') { $props['grid_medium'] = '2'; }
        return self::node($type, $props, $items);
    }

    /** All tabs, slides and popup entries stay visible. Table rows keep their column labels. */
    private function collection(object $node, array $p): array
    {
        $type = $node->type;
        $grid = in_array($type, ['grid','gallery','panel-slider','overlay-slider'], true);
        $items = $blocks = [];
        if ($type === 'popover' && self::field($p, 'background_image') !== '') {
            $blocks[] = self::image(['image'=>$p['background_image'], 'image_alt'=>self::field($p, 'background_image_alt')]);
        }
        foreach ($this->children($node) as $child) {
            if ($child->type !== $type . '_item' || !empty($child->children)) { self::unsupported(); }
            $v = (array)($child->props ?? []);
            $card = self::card($v, $p);
            if ($type === 'map') {
                $location = self::label(self::field($v, 'location'));
                if ($location === '') { self::emptyBody(); }
                $card['content'] = '<p>' . $location . '</p>' . $card['content'];
            } elseif ($type === 'table') {
                foreach (['title','meta','content','link'] as $name) {
                    $heading = self::label(self::field($p, 'table_head_' . $name));
                    if ($heading === '' || $card[$name] === '') { continue; }
                    if ($name === 'link') {
                        $card['link_text'] = $heading . ($card['link_text'] !== '' ? ' · ' . $card['link_text'] : '');
                    } elseif ($name === 'content') {
                        $card['content'] = '<p><strong>' . $heading . '</strong></p>' . $card['content'];
                    } else { $card[$name] = $heading . ' · ' . $card[$name]; }
                }
            }
            if ($grid) { $items[] = self::node('grid_item', $card); }
            else { $blocks[] = self::node('panel', $card); }
        }
        if ($items) { $blocks[] = self::node('grid', ['grid_medium'=>'2'], $items); }
        if (!$blocks) { self::emptyBody(); }
        return $blocks;
    }

    private function listing(object $node, array $p): array
    {
        $blocks = $items = [];
        foreach ($this->children($node) as $child) {
            if ($child->type !== $node->type . '_item') { self::unsupported(); }
            $v = (array)($child->props ?? []);
            $link = self::link(self::field($v, 'link'));
            $content = self::rich(self::field($v, 'content'));
            $meta = self::label(self::field($v, 'meta'));
            if ($node->type !== 'social' && (self::field($v, 'image') !== '' || $meta !== ''
                || ($link !== '' && !NewsletterContent::rich(NewsletterElements::inline($content), true, false)))) {
                if ($items) { $blocks[] = self::node('list', [], $items); $items = []; }
                $blocks[] = self::node('panel', self::card($v, $p));
                continue;
            }
            if ($content === '') { $content = self::icon($v, $link); }
            $items[] = self::node('list_item', compact('content','link'));
        }
        if ($items) { $blocks[] = self::node('list', [], $items); }
        if (!$blocks) { self::emptyBody(); }
        return $blocks;
    }

    private function element(object $node): array
    {
        $type = $node->type;
        $p = (array)($node->props ?? []);
        if (isset($p['yt_news_posts']) && in_array($type, ['grid','list'], true)) {
            return [$this->posts($node, $p)];
        }
        if (in_array($type, ['grid','gallery','slideshow','panel-slider','overlay-slider','description_list',
            'map','popover','table','switcher','accordion'], true)) {
            return $this->collection($node, $p);
        }
        if (in_array($type, ['list','nav','subnav','social'], true)) { return $this->listing($node, $p); }
        if ($type === 'button') { return $this->buttons($node, $p); }
        if (!empty($node->children)) { self::unsupported(); }
        switch ($type) {
            case 'text':
            case 'html':
                return self::text($p);
            case 'code':
                $content = str_replace(["\r\n", "\r", "\n"], '<br>', self::escape(self::field($p, 'content')));
                return [self::node('text', compact('content') + self::font($p))];
            case 'countdown':
                $date = self::field($p, 'date');
                $when = \DateTimeImmutable::createFromFormat(DATE_W3C, $date);
                if ($when) { $date = $when->format('Y-m-d H:i:s P'); }
                return [self::node('text', ['content'=>self::escape($date)] + self::font($p))];
            case 'icon':
                $link = self::link(self::field($p, 'link'));
                $content = self::escape(self::decode(self::icon($p, $link)));
                if ($link !== '') { $content = '<a href="' . self::escape($link) . '">' . $content . '</a>'; }
                return [self::node('text', compact('content') + self::font($p))];
            case 'video':
                return self::video($p);
            case 'image':
                return [self::image($p)];
            case 'divider':
                return [self::node('divider', [
                    'divider_style'=>self::choice(self::field($p, 'divider_style'), ['small']),
                    'divider_align'=>self::choice(self::field($p, 'divider_align'), ['center','right','left']),
                ])];
            case 'panel':
            case 'overlay':
                return [self::node('panel', self::card($p, []))];
            case 'headline':
                $result = [];
                if (self::field($p, 'image') !== '') { $result[] = self::image($p); }
                $result[] = self::node('headline', [
                    'content'=>self::rich(self::field($p, 'content')),
                    'title_element'=>self::choice(self::field($p, 'title_element'), ['h1','h2','h3','h4','h5','h6'], 'h2'),
                    'link'=>self::link(self::field($p, 'link')),
                ] + self::font($p));
                return $result;
            case 'quotation':
            case 'alert':
                $props = ['content'=>self::rich(self::field($p, 'content')), 'link'=>self::link(self::field($p, 'link'))];
                foreach ($type === 'alert' ? ['title'] : ['author','footer'] as $key) {
                    $props[$key] = self::label(self::field($p, $key));
                }
                return [self::node($type, $props)];
            case 'totop':
                // Navigation to the top of the original web page has no destination in the email.
                return [];
            default:
                self::unsupported();
        }
    }
}
