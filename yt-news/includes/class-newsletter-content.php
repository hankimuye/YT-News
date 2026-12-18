<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/** Static newsletter input. No WordPress filters, browser repair, DNS or network access. */
final class NewsletterContent
{
    private const MAX_COPY_BYTES = 32768;
    private const MAX_TOKENS = 2048;
    private const MAX_DEPTH = 16;

    /** Only absolute HTTPS with an unambiguous DNS authority. The caller escapes for its output context. */
    public static function url(string $s): bool
    {
        if (strlen($s) > 2048
            || !preg_match('~\Ahttps://([a-z0-9.-]+)(?::([1-9][0-9]{0,4}))?(?=[/?#]|\z)~i', $s, $m)
            || (int)($m[2] ?? 443) > 65535
            || !filter_var($m[1], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            || !preg_match('/\.(?:[a-z]{2,63}|xn--[a-z0-9-]+)\z/i', $m[1])
            || preg_match('/\.(?:localhost|local|internal|arpa)\z/i', $m[1])) {
            return false;
        }
        // Percent-encoded non-ASCII text is allowed, but never a second layer of escapes.
        if (preg_match('~[^a-zA-Z0-9._\x7e!$&()*+,;=:@%/?#-]|%(?![0-9a-fA-F]{2})~', $s)
            || substr_count($s, '#') > 1) {
            return false;
        }
        $decoded = rawurldecode($s);
        return preg_match('/[\p{Cc}\x{202a}-\x{202e}\x{2066}-\x{2069}\x{2028}\x{2029}<>"\x27\\\\%{}\[\]]/u', $decoded) === 0
            && !str_contains($decoded, '&#')
            && html_entity_decode($decoded, ENT_QUOTES | ENT_HTML5, 'UTF-8') === $decoded
            && !preg_match('~/(?:\.{1,2}|wp-admin|wp-login\.php)(?:[/?#]|\z)~i', $decoded);
    }

    /** Syntax only. The site must separately verify origin, public attachment, raster bytes and dimensions. */
    public static function imagePath(string $s): bool
    {
        if ($s === '' || strlen($s) > 2048 || strpbrk($s, '?#%') !== false) { return false; }
        if (str_contains($s, ':')) {
            if (!self::url($s)) { return false; }
            $s = (string)parse_url($s, PHP_URL_PATH);
        }
        if (str_starts_with($s, '/')) { $s = substr($s, 1); }
        if (!str_contains('/' . $s, '/wp-content/uploads/') || !preg_match('/\.(?:jpe?g|png|gif)\z/i', $s)) {
            return false;
        }
        foreach (explode('/', $s) as $segment) {
            if (!preg_match('/\A[a-z0-9_-][a-z0-9_.-]{0,254}\z/i', $segment)
                || str_contains($segment, '..') || str_ends_with($segment, '.')
                || preg_match('/\.(?:php[0-9]*|phtml|phar|html?|svg|js)\./i', $segment)) {
                return false;
            }
        }
        return true;
    }

    /** Decode once for the semantic value and reject hidden templates and ambiguous nested encodings. */
    private static function literal(string $s): ?string
    {
        $value = html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if (preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f-\x{9f}\x{202a}-\x{202e}\x{2066}-\x{2069}\[\]]|\{\{|\$\{|&#|<[\/!?a-z]/iu', $value) !== 0
            || html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8') !== $value) {
            return null;
        }
        return $value;
    }

    public static function plain(string $s): bool
    {
        return strlen($s) <= self::MAX_COPY_BYTES && !str_contains($s, '<') && self::literal($s) !== null;
    }

    public static function rich(string $s, bool $inlineOnly = false, bool $links = true): bool
    {
        return self::tokens($s, $inlineOnly, $links) !== null;
    }

    /**
     * Parse the entire fragment or reject it. Text is decoded, never trusted markup.
     * @return list<array{type:string,tag?:string,value?:string,href?:string}>|null
     */
    public static function tokens(string $s, bool $inlineOnly = false, bool $links = true): ?array
    {
        $length = strlen($s);
        if ($length > self::MAX_COPY_BYTES || !preg_match('//u', $s)) { return null; }
        $tokens = $stack = [];
        $insideLink = $hasLabel = false;
        for ($i = 0; $i < $length;) {
            if (count($tokens) >= self::MAX_TOKENS) { return null; }
            $parent = end($stack);
            $inList = $parent === 'ul' || $parent === 'ol';
            if ($s[$i] !== '<') {
                $next = strpos($s, '<', $i);
                $end = $next === false ? $length : $next;
                $value = self::literal(substr($s, $i, $end - $i));
                if ($value === null || ($inList && trim($value) !== '')) { return null; }
                if ($insideLink && preg_match('/[^\s\p{Z}\p{Cf}]/u', $value)) { $hasLabel = true; }
                $tokens[] = ['type'=>'text', 'value'=>$value];
                $i = $end;
                continue;
            }

            $end = strpos($s, '>', $i);
            if ($end === false) { return null; }
            $raw = substr($s, $i, $end - $i + 1);
            $i = $end + 1;
            if (preg_match('~\A<br[ \t\r\n]*/?>\z~i', $raw)) {
                if ($inList) { return null; }
                $tokens[] = ['type'=>'break'];
                continue;
            }
            if (preg_match('~\A</([a-z]+)>\z~i', $raw, $m)) {
                $name = strtolower($m[1]);
                if (array_pop($stack) !== $name) { return null; }
                if ($name === 'a') {
                    if (!$hasLabel) { return null; }
                    $insideLink = false;
                }
                $tokens[] = ['type'=>'close', 'tag'=>$name];
                continue;
            }
            if (count($stack) >= self::MAX_DEPTH) { return null; }
            if (preg_match('~\A<a[ \t]+href[ \t]*=[ \t]*(["\x27])([^"\x27<>]+)\1[ \t]*>\z~i', $raw, $m)) {
                $href = html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                if (!$links || $inList || $insideLink || !self::url($href)) { return null; }
                $stack[] = 'a';
                $insideLink = true;
                $hasLabel = false;
                $tokens[] = ['type'=>'open', 'tag'=>'a', 'href'=>$href];
                continue;
            }
            if (!preg_match('~\A<(p|em|i|b|strong|u|s|ol|ul|li|sub|sup)>\z~i', $raw, $m)) { return null; }
            $name = strtolower($m[1]);
            if (($name === 'li') !== $inList) { return null; }
            if (in_array($name, ['p','ol','ul'], true)
                && ($inlineOnly || ($parent !== false && $parent !== 'li'))) {
                return null;
            }
            $stack[] = $name;
            $tokens[] = ['type'=>'open', 'tag'=>$name];
        }
        return $stack ? null : $tokens;
    }
}
