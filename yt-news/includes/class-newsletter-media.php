<?php
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/** Qualify Media Library sources locally before handing an image to the native canvas. */
final class NewsletterMedia
{
    public const MAX_FILE = 10485760;
    public const MAX_TOTAL = 33554432;
    public const TYPES = ['jpg'=>'image/jpeg', 'jpeg'=>'image/jpeg', 'png'=>'image/png', 'gif'=>'image/gif'];

    public static function issue(object $layout): string
    {
        return self::inspect($layout)['issue'];
    }

    /**
     * Only for a submitted editor tree. Fill absent descriptions from the exact
     * verified attachments, then validate the resulting source before preview or save.
     * Stored revisions and frozen messages never read mutable alt metadata.
     */
    public static function editorInspection(mixed $layout, string $theme): array
    {
        $issue = NewsletterLayout::draftIssue($layout, $theme);
        if ($issue !== '') { return ['images'=>[], 'issue'=>$issue]; }
        $inspection = self::inspect($layout);
        if ($inspection['issue'] !== '') { return $inspection; }

        $position = 0;
        foreach (self::images($layout) as $node) {
            $asset = $inspection['images'][$position++];
            if (($node->props->image_alt ?? '') !== '') { continue; }
            $alt = get_post_meta($asset['attachment_id'], '_wp_attachment_image_alt', true);
            if (is_string($alt) && strlen($alt) <= 1024 && trim($alt) !== '' && NewsletterContent::plain($alt)) {
                $node->props->image_alt = trim($alt);
            }
        }
        $issue = NewsletterLayout::issue($layout, $theme);
        return $issue === '' ? $inspection : ['images'=>[], 'issue'=>$issue];
    }

    /** Input has already passed the native layout manifest. Keep file paths out of the result. */
    public static function inspect(object $layout): array
    {
        $images = $seen = [];
        $remaining = self::MAX_TOTAL;
        foreach (self::images($layout) as $node) {
            $number = count($images) + 1;
            $props = $node->props ?? null;
            $source = $props->image ?? null;
            $asset = is_string($source) ? ($seen[$source] ??= self::asset($source, $remaining)) : null;
            if (!$asset || $asset['bytes'] > $remaining) {
                return ['images'=>[], 'issue'=>sprintf(
                    __('Image %d. Choose a public, full-size JPEG, PNG or static GIF from this site’s Media Library. Use up to 10 MiB per file and 32 MiB in total.', 'yt-news'),
                    $number
                )];
            }
            if (!self::dimensions($props, $asset['width'], $asset['height'])) {
                return ['images'=>[], 'issue'=>sprintf(
                    __('Image %d. Clear the display width or choose another image. Both display dimensions must be at least 16 pixels.', 'yt-news'),
                    $number
                )];
            }
            $remaining -= $asset['bytes'];
            $images[] = $asset;
        }
        return ['images'=>$images, 'issue'=>''];
    }

    /** Revalidate frozen assets without loading or rerendering the source draft. */
    public static function unchanged(array $images): bool
    {
        if (!array_is_list($images) || count($images) > 250) { return false; }
        $remaining = self::MAX_TOTAL;
        $seen = [];
        foreach ($images as $expected) {
            if (!is_array($expected) || !is_string($expected['src'] ?? null)) { return false; }
            $source = $expected['src'];
            $current = $seen[$source] ??= self::asset($source, $remaining);
            if (!$current || $current['bytes'] > $remaining) { return false; }
            // The artifact digest sorts manifest keys but preserves value types.
            ksort($expected, SORT_STRING);
            ksort($current, SORT_STRING);
            if ($current !== $expected) { return false; }
            $remaining -= $current['bytes'];
        }
        return true;
    }

    private static function images(object $node): \Generator
    {
        $type = $node->type ?? '';
        if ($type === 'image' || (($node->props->image ?? '') !== ''
            && in_array($type, NewsletterElements::PICTURES, true))) { yield $node; }
        foreach ($node->children ?? [] as $child) { yield from self::images($child); }
    }

    public static function dimensions(object $props, int $width, int $height): ?array
    {
        $w = $props->image_width ?? '';
        $h = $props->image_height ?? '';
        if ($w === '' && $h === '') { return [$width, $height]; }
        if ($w === '') { $w = round((int)$h * $width / $height); }
        if ($h === '') { $h = round((int)$w * $height / $width); }
        $w = (int)$w;
        $h = (int)$h;
        return min($w, $h) >= 16 && max($w, $h) <= 8192
            && abs($w * $height - $h * $width) <= max($width, $height) / 2 ? [$w, $h] : null;
    }

    /** Require the original local upload. No URL probes, derivative guessing or directory creation. */
    private static function asset(string $source, int $remaining): ?array
    {
        if ($remaining < 1 || !NewsletterContent::imagePath($source)) { return null; }
        $uploads = wp_get_upload_dir();
        $base = $uploads['baseurl'] ?? '';
        $content = content_url();
        $home = wp_parse_url(home_url('/'));
        if (($uploads['error'] ?? true) !== false || $base !== $content . '/uploads'
            || ($uploads['basedir'] ?? '') !== WP_CONTENT_DIR . '/uploads'
            || ($home['scheme'] ?? '') !== 'https' || empty($home['host'])) { return null; }

        // YOOtheme resolves relative paths against the parent of the WordPress content URL.
        $origin = 'https://' . $home['host'] . (isset($home['port']) ? ':' . $home['port'] : '');
        if (!str_starts_with($base, $origin . '/')) { return null; }
        $url = str_starts_with($source, 'https://') ? $source
            : (str_starts_with($source, '/') ? $origin . $source : dirname($content) . '/' . $source);
        if (!str_starts_with($url, $base . '/') || !NewsletterContent::imagePath($url)) { return null; }
        $relative = substr($url, strlen($base) + 1);
        if (!preg_match('~\A(?:[0-9]{4}/(?:0[1-9]|1[0-2])/)?[A-Za-z0-9_-][A-Za-z0-9._-]*\.(jpe?g|png|gif)\z~i', $relative, $m)) {
            return null;
        }
        $mime = self::TYPES[strtolower($m[1])];
        $id = attachment_url_to_postid($url);
        if ($id < 1 || !self::public_image($id, $mime)
            || get_post_meta($id, '_wp_attached_file', true) !== $relative
            || wp_get_attachment_url($id) !== $url) { return null; }
        $metadata = wp_get_attachment_metadata($id, true);
        if (!is_array($metadata) || ($metadata['file'] ?? null) !== $relative) { return null; }

        $basePath = realpath(WP_CONTENT_DIR);
        if (!$basePath) { return null; }
        $file = $basePath . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR
            . str_replace('/', DIRECTORY_SEPARATOR, $relative);
        if (realpath($file) !== $file || !is_file($file) || !is_readable($file)) { return null; }
        $limit = min($remaining, self::MAX_FILE);
        $bytes = @filesize($file);
        if (!$bytes || $bytes > $limit) { return null; }
        // Parse and fingerprint the very same bounded byte sequence.
        $data = @file_get_contents($file, false, null, 0, $limit + 1);
        if (!is_string($data) || strlen($data) !== $bytes) { return null; }
        $info = @getimagesizefromstring($data);
        if (!$info || ($info['mime'] ?? '') !== $mime) { return null; }
        [$width, $height] = $info;
        if (min($width, $height) < 16 || max($width, $height) > 8192 || $width * $height > 25000000
            || ($metadata['width'] ?? null) !== $width || ($metadata['height'] ?? null) !== $height
            || !self::static_raster($data, $mime)) { return null; }
        return [
            'attachment_id'=>$id, 'variant'=>'full', 'src'=>$source, 'url'=>$url, 'mime'=>$mime,
            'width'=>$width, 'height'=>$height, 'bytes'=>$bytes, 'sha256'=>hash('sha256', $data),
        ];
    }

    private static function public_image(int $id, string $mime): bool
    {
        $post = get_post($id);
        if (!$post || $post->post_type !== 'attachment' || $post->post_status !== 'inherit'
            || $post->post_mime_type !== $mime || $post->post_password !== '') { return false; }
        if ($post->post_parent) {
            $parent = get_post($post->post_parent);
            if (!$parent || $parent->post_type === 'attachment' || $parent->post_status !== 'publish'
                || $parent->post_password !== '' || !is_post_publicly_viewable($parent)) { return false; }
        }
        return is_post_publicly_viewable($post);
    }

    /** Check file framing and reject animation without decoding large bitmaps. */
    private static function static_raster(string $data, string $mime): bool
    {
        if ($mime === 'image/jpeg') {
            if (!str_starts_with($data, "\xff\xd8") || !str_ends_with($data, "\xff\xd9")) { return false; }
            // Skip length-delimited metadata (which may contain embedded thumbnails).
            for ($i = 2, $n = strlen($data); $i + 4 < $n; $i += $size + 2) {
                if ($data[$i] !== "\xff") { return false; }
                $tag = ord($data[$i + 1]);
                $size = unpack('n', $data, $i + 2)[1];
                if ($size < 2 || $size > $n - $i - 4 || $tag === 0xd9) { return false; }
                if ($tag === 0xda) {
                    $pixels = $i + $size + 2;
                    return $pixels < $n - 2 && strpos($data, "\xff\xd9", $pixels) === $n - 2;
                }
            }
            return false;
        }
        if ($mime === 'image/png') {
            if (!str_starts_with($data, "\x89PNG\r\n\x1a\n\x00\x00\x00\x0dIHDR")) { return false; }
            $pixels = false;
            for ($i = 8, $n = strlen($data); $i + 12 <= $n; $i += $size + 12) {
                $size = unpack('N', $data, $i)[1];
                $type = substr($data, $i + 4, 4);
                if ($size > $n - $i - 12 || in_array($type, ['acTL', 'fcTL', 'fdAT'], true)
                    || substr($data, $i + 8 + $size, 4) !== pack('N', crc32(substr($data, $i + 4, 4 + $size)))) {
                    return false;
                }
                if ($type === 'IDAT' && $size > 0) { $pixels = true; }
                if ($type === 'IEND') { return $pixels && $size === 0 && $i + 12 === $n; }
            }
            return false;
        }

        // Skip color tables and length-prefixed sub-blocks. A second frame, looping
        // extension, partial canvas or missing trailer is outside the static profile.
        $n = strlen($data);
        if ($n < 24 || !in_array(substr($data, 0, 6), ['GIF87a', 'GIF89a'], true)) { return false; }
        $palette = static fn(int $flags): int => ($flags & 128) ? 3 * (2 << ($flags & 7)) : 0;
        $i = 13 + $palette(ord($data[10]));
        $frame = false;
        while ($i < $n) {
            $tag = $data[$i++];
            if ($tag === ';') { return $frame && $i === $n; }
            if ($tag === '!') {
                if ($i >= $n || !in_array(ord($data[$i++]), [0xf9, 0xfe], true)) { return false; }
            } elseif ($tag === ',' && !$frame && $i + 9 < $n) {
                if (substr($data, $i, 8) !== "\0\0\0\0" . substr($data, 6, 4)) { return false; }
                $i += 9 + $palette(ord($data[$i + 8]));
                if ($i >= $n || ord($data[$i]) < 2 || ord($data[$i]) > 8) { return false; }
                ++$i;
                $frame = true;
            } else { return false; }
            if ($i >= $n || $data[$i] === "\0") { return false; }
            do {
                if ($i >= $n) { return false; }
                $length = ord($data[$i++]);
                $i += $length;
            } while ($length !== 0);
        }
        return false;
    }
}
