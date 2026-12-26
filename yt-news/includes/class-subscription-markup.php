<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/** Rebuild the decorative part of a visitor page before inserting any private controls. */
final class SubscriptionMarkup
{
    private const TAGS = [
        'section','div','header','footer','article','aside','nav','address','figure','figcaption',
        'h1','h2','h3','h4','h5','h6','p','span','a','small','strong','em','b','i','s','u','mark',
        'blockquote','cite','q','time','sub','sup','ol','ul','li','dl','dt','dd','pre','code',
        'table','thead','tbody','tfoot','tr','th','td','caption','picture','img','br','hr','wbr',
    ];
    private int $nodes = 0;
    private int $slots = 0;
    private array $rules = [];
    private string $marker;

    public function prepare(string $html, string $marker): ?array
    {
        if ($html === '' || strlen($html) > 512000 || substr_count($html, $marker) !== 1
            || !preg_match('//u', $html) || str_contains($html, "\0")) { return null; }
        $this->marker = $marker;
        $doc = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            // A fixed encoding is necessary for multilingual content in PHP's HTML parser.
            $ok = $doc->loadHTML('<!doctype html><html><head><meta http-equiv="Content-Type" '
                . 'content="text/html; charset=UTF-8"></head><body>' . $html . '</body></html>',
                LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
            $body = $doc->getElementsByTagName('body')->item(0);
            if (!$ok || !$body) { return null; }
            $output = $this->children($body, true, 0);
            return $this->slots === 1 && substr_count($output, $marker) === 1
                ? ['html'=>$output, 'styles'=>implode('', $this->rules)] : null;
        } catch (\Throwable) {
            return null;
        } finally {
            if (!$previous) { libxml_clear_errors(); }
            libxml_use_internal_errors($previous);
        }
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }

    private function children(\DOMNode $parent, bool $open, int $depth): string
    {
        $out = '';
        foreach ($parent->childNodes as $child) {
            if (++$this->nodes > 4000 || $depth > 48) { throw new \UnexpectedValueException(); }
            if ($child instanceof \DOMText) {
                if (str_contains($child->data, $this->marker)) {
                    if (!$open || trim($child->data) !== $this->marker) { throw new \UnexpectedValueException(); }
                    ++$this->slots;
                }
                $out .= self::escape($child->data);
                continue;
            }
            if ($child instanceof \DOMComment) { continue; }
            if (!$child instanceof \DOMElement) { throw new \UnexpectedValueException(); }
            $tag = strtolower($child->tagName);
            // libxml nests consecutive HTML5 source tags, including the final img.
            // Only descend into this chain inside a picture. Never copy srcsets.
            if ($tag === 'source' && in_array($parent->nodeName, ['picture','source'], true)) {
                $out .= $this->children($child, false, $depth + 1);
                continue;
            }
            if (!in_array($tag, self::TAGS, true)) { throw new \UnexpectedValueException(); }
            $classes = [];
            $canPlace = $open && in_array($tag, ['section','div','article','aside','header','footer'], true)
                && !$child->hasAttribute('hidden') && !$child->hasAttribute('inert')
                && $child->getAttribute('aria-hidden') !== 'true';
            foreach (preg_split('/\s+/', trim($child->getAttribute('class'))) as $name) {
                if (preg_match('/^uk-(?:hidden|visible[-@]|invisible|position-absolute|height-max-|cover|overlay|sticky|modal|offcanvas)/', $name)) {
                    $canPlace = false;
                }
                if (preg_match('/\A(?:uk-|tm-)[a-zA-Z0-9_@-]{1,80}\z/', $name)) { $classes[] = $name; }
            }
            $background = $tag === 'div' && $child->hasAttribute('uk-img')
                ? self::background($child->getAttribute('data-src')) : '';
            if ($style = $this->style($child->getAttribute('style'), $background)) { $classes[] = $style; }
            $attrs = $classes ? ' class="' . implode(' ', $classes) . '"' : '';
            if ($tag === 'img' || $tag === 'a') {
                $attr = $tag === 'a' ? 'href' : 'src';
                $url = self::localUrl($child->getAttribute($attr));
                if ($url !== '') {
                    $attrs .= ' ' . $attr . '="' . self::escape($url) . '"';
                } elseif ($tag === 'img') { continue; }
                if ($tag === 'img') {
                    $attrs .= ' alt="' . self::escape($child->getAttribute('alt')) . '"';
                    foreach (['width','height'] as $name) {
                        $n = $child->getAttribute($name);
                        if (preg_match('/\A[1-9][0-9]{0,4}\z/', $n)) { $attrs .= ' ' . $name . '="' . $n . '"'; }
                    }
                }
            }
            $out .= '<' . $tag . $attrs . '>';
            if (!in_array($tag, ['img','br','hr','wbr'], true)) {
                $out .= $this->children($child, $canPlace, $depth + 1) . '</' . $tag . '>';
            }
        }
        return $out;
    }

    private static function localUrl(string $value): string
    {
        $url = trim($value);
        if ($url !== '' && !preg_match('~^(?:[a-z][a-z0-9+.-]*:|//|[?#])~i', $url)) {
            $url = str_starts_with($url, '/')
                ? preg_replace('~^(https://[^/]+).*$~', '$1', home_url('/')) . $url
                : home_url('/' . $url);
        }
        return VisitorContact::same_site_https($url) ? $url : '';
    }

    /** Replace the theme's JavaScript background loader with a static local raster.
     * A thumbnail request may supply the original upload. Never forward its query. */
    private static function background(string $src): string
    {
        if ($src === '' || strlen($src) > 2048 || str_contains($src, '#') || !($url = self::localUrl($src))) { return ''; }
        $path = (string) wp_parse_url($url, PHP_URL_PATH);
        $query = (string) wp_parse_url($url, PHP_URL_QUERY);
        if ($query !== '' && !preg_match('/\A(?:ver|v)=[a-z0-9._-]+\z/i', $query)) {
            $cache = str_contains($path, '/yootheme/cache/');
            $ajax = $path === wp_parse_url(admin_url('admin-ajax.php'), PHP_URL_PATH)
                && preg_match('~(?:^|&)action=yootheme(?:&|$)~', $query)
                && preg_match('~(?:^|&)yootheme=cache(?:/|%2F)~i', $query);
            if ((!$cache && !$ajax) || !preg_match('/(?:^|&)src=([^&]+)/', $query, $match)) { return ''; }
            $original = self::localUrl(urldecode($match[1]));
            if ($original === '' || strpbrk($original, '?#') !== false) { return ''; }
            $path = (string) wp_parse_url($original, PHP_URL_PATH);
        }
        $path = rawurldecode($path);
        if (!preg_match('~\A/(?:[\pL\pN_-][\pL\pN._ -]*/)*[\pL\pN_-][\pL\pN._ -]*\.(?:avif|gif|jpe?g|png|webp)\z~iu', $path)) {
            return '';
        }
        $uploads = wp_get_upload_dir();
        foreach ([$uploads['baseurl'] ?? '', home_url('/images'), get_template_directory_uri()] as $base) {
            if (!is_string($base) || !VisitorContact::same_site_https($base)) { continue; }
            $root = rtrim(rawurldecode((string) wp_parse_url($base, PHP_URL_PATH)), '/');
            if ($root !== '' && str_starts_with($path, $root . '/')) {
                // Emit a root-relative URL consisting only of encoded path segments.
                return implode('/', array_map('rawurlencode', explode('/', $path)));
            }
        }
        return '';
    }

    /** Move safe presentation values into the nonce-bearing stylesheet. Never emit raw style attributes. */
    private function style(string $declarations, string $background): string
    {
        $valid = $background === '' ? [] : ['background-image:url("' . $background . '")'];
        foreach (explode(';', $declarations) as $declaration) {
            [$name,$value] = array_pad(array_map('trim', explode(':', $declaration, 2)), 2, '');
            if (!in_array($name, ['color','background-color','border-color','border-radius','font-weight',
                'font-style','font-size','letter-spacing','text-align','text-transform','max-width'], true)) { continue; }
            if (preg_match('/\A(?:#[a-f0-9]{3,8}|[a-z]+|[0-9.]+(?:px|rem|em|%|vw)?|rgba?\([0-9.,% ]+\))\z/i', $value)) {
                $valid[] = $name . ':' . $value;
            }
        }
        if (!$valid) { return ''; }
        $class = 'ytn-style-' . count($this->rules);
        $this->rules[] = '.yt-news-layout .' . $class . '{' . implode(';', $valid) . '}';
        return $class;
    }
}
