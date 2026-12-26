<?php
declare(strict_types=1);
namespace YTNews;

use YOOtheme\Builder;
use YOOtheme\Builder\Templates\TemplateHelper;
use YOOtheme\Config;
use function YOOtheme\app;

if (!defined('ABSPATH')) { exit; }

/** Render only the surrounding design. The endpoint keeps ownership of the private form. */
final class SubscriptionLayout
{
    private static string $marker = '';
    private static ?array $settings = null;
    private static int $instances = 0;

    // Live pages use the static HTML produced by these elements. Widgets which
    // require a script, another form, or arbitrary embedded code are excluded.
    private const TYPES = [
        'layout','section','row','column','yt_news_subscription','headline','text','image','divider',
        'button','button_item','panel','grid','grid_item','list','list_item','description_list',
        'description_list_item','quotation','alert','subnav','subnav_item','nav','nav_item',
        'table','table_item','overlay','gallery','gallery_item',
    ];

    /** Only the actual element renderer can request this per-render placeholder. */
    public static function slot(array $props): string
    {
        if (self::$marker === '') { return ''; }
        ++self::$instances;
        self::$settings = $props;
        return self::$marker;
    }

    /** One validation path for the native editor and the private visitor page. */
    public static function issue(array $layout): string
    {
        $slots = $size = 0;
        $layout['type'] ??= 'layout';
        if ($layout['type'] !== 'layout') { return 'unsupported'; }
        $issue = self::inspect($layout, $slots, $size);
        return $issue !== '' ? $issue : ($slots === 1 ? '' : 'missing');
    }

    private static function inspect(array $node, int &$slots, int &$size, int $depth = 0, bool $hidden = false): string
    {
        if (++$size > 250 || $depth > 14) { return 'complex'; }
        if (!in_array($node['type'] ?? '', self::TYPES, true)) { return 'unsupported'; }
        $props = $node['props'] ?? [];
        if (!is_array($props)) { return 'unsupported'; }
        if (!empty($props['css']) || !empty($props['video'])) { return 'effects'; }
        $visibility = $props['visibility'] ?? '';
        $hidden = $hidden || ($props['status'] ?? '') === 'disabled'
            || (is_array($visibility) ? (bool) array_filter($visibility) : !empty($visibility));
        if ($node['type'] === 'yt_news_subscription') {
            if (++$slots > 1) { return 'duplicate'; }
            if ($hidden) { return 'hidden'; }
            if (!empty($node['children']) || !empty($node['source']) || !empty($props['source'])) {
                return 'dynamic';
            }
        }
        $children = $node['children'] ?? [];
        if (!is_array($children)) { return 'unsupported'; }
        foreach ($children as $child) {
            if (!is_array($child)) { return 'unsupported'; }
            $issue = self::inspect($child, $slots, $size, $depth + 1, $hidden);
            if ($issue !== '') { return $issue; }
        }
        return '';
    }

    /** Use the installed style, including a site-specific compiled stylesheet when present. */
    private static function stylesheet(Config $config): ?string
    {
        $base = get_template_directory_uri();
        if (!VisitorContact::same_site_https($base)) { return null; }
        $id = (string) $config->get('theme.id');
        $suffixes = preg_match('/\A[a-z0-9_-]+\z/i', $id) ? ['.' . $id, ''] : [''];
        foreach ($suffixes as $suffix) {
            foreach (is_rtl() ? ['.rtl',''] : [''] as $rtl) {
                $path = '/css/theme' . $suffix . $rtl . '.css';
                $file = get_template_directory() . $path;
                if (is_file($file) && is_readable($file)) {
                    return $base . $path . '?v=' . filemtime($file);
                }
            }
        }
        return null;
    }

    /** Never put the visitor's code, response, identity or decision in a layout, source, or preview. */
    private static function design(string $type): ?array
    {
        if (self::$marker !== '' || !class_exists(\DOMDocument::class) || !class_exists(TemplateHelper::class)
            || !isset(SubscriptionElement::labels()[$type]) || NewsletterEditor::version() === '') { return null; }
        $config = app(Config::class);
        if ($config->get('app.isCustomizer')) { return null; }
        $template = app(TemplateHelper::class)->match(['type'=>$type]);
        if (!$template || ($template['type'] ?? '') !== $type || ($template['status'] ?? '') === 'disabled'
            || !is_array($layout = $template['layout'] ?? null)
            || ($layout['type'] ?? 'layout') !== 'layout') { return null; }
        $layout['type'] = 'layout';
        if (self::issue($layout) !== '') { return null; }
        $json = json_encode($layout, JSON_THROW_ON_ERROR, 64);
        if (strlen($json) > 256000 || !($sheet = self::stylesheet($config))) { return null; }

        self::$marker = 'YTN' . bin2hex(random_bytes(24));
        self::$instances = 0;
        $output = ob_get_level();
        ob_start();
        try {
            $html = app(Builder::class)->render($json, [
                'prefix'=>'yt-news-' . sanitize_key((string) $template['id']), 'template'=>$type,
            ]);
            if (!is_string($html) || self::$instances !== 1 || self::$settings === null
                || ob_get_level() !== $output + 1 || ob_get_length() !== 0) { return null; }
            $safe = (new SubscriptionMarkup())->prepare($html, self::$marker);
            if (!$safe) { return null; }
            return $safe + ['sheet'=>$sheet, 'props'=>self::$settings, 'marker'=>self::$marker];
        } finally {
            self::$marker = '';
            self::$settings = null;
            self::$instances = 0;
            while (ob_get_level() > $output) { ob_end_clean(); }
        }
    }

    /** Leave the original standalone response intact on any template failure. */
    public static function show(string $type, string $heading, #[\SensitiveParameter] string $controls,
        #[\SensitiveParameter] string $nonce): bool
    {
        if (!function_exists('YOOtheme\\app') || headers_sent()) { return false; }
        $input = [$_POST, $_GET, $_REQUEST, $_FILES, $GLOBALS['shortcode_tags'] ?? []];
        try {
            $_POST = $_GET = $_REQUEST = $_FILES = $GLOBALS['shortcode_tags'] = [];
            $design = self::design($type);
        } catch (\Throwable) {
            return false;
        } finally {
            [$_POST, $_GET, $_REQUEST, $_FILES, $GLOBALS['shortcode_tags']] = $input;
        }
        if (!$design) { return false; }
        try {
            $content = SubscriptionElement::decorate($controls, $design['props']);
            if ($content === '' || !str_contains($content, '<h1') || !str_contains($content, '</footer>')) {
                return false;
            }
            $body = str_replace($design['marker'], $content, $design['html']);
            $head = '<!doctype html><html lang="' . esc_attr(get_bloginfo('language')) . '" dir="'
                . (is_rtl() ? 'rtl' : 'ltr') . '"><head><meta charset="UTF-8">'
                . '<meta name="viewport" content="width=device-width, initial-scale=1">'
                . '<title>' . esc_html($heading) . '</title><link rel="stylesheet" href="' . esc_url($design['sheet']) . '">'
                . '<style nonce="' . esc_attr($nonce) . '">'
                . 'main{overflow-wrap:anywhere}main :focus-visible{outline:3px solid currentColor;outline-offset:3px}'
                . 'main button.uk-button{white-space:normal;line-height:1.55;min-height:44px;padding-block:.55em}'
                . 'main .uk-input,main .uk-button{max-width:100%;min-height:44px;box-sizing:border-box}main img{max-width:100%;height:auto}'
                . 'main .uk-grid>div{min-width:0}main .uk-grid>div:only-child{flex:1 1 auto}'
                . $design['styles'] . '</style></head>';
        } catch (\Throwable) { return false; }

        // No theme scripts, analytics, remote styles, external fonts or third-party pixels.
        header("Content-Security-Policy: default-src 'none'; script-src 'nonce-$nonce'; style-src 'self' 'nonce-$nonce'; img-src 'self'; font-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
        echo $head . '<body><main class="yt-news-layout">' . $body . '</main></body></html>';
        return true;
    }
}
