<?php
declare(strict_types=1);
namespace YTNews;

use YOOtheme\Builder;
use YOOtheme\Builder\BuilderConfig;
use YOOtheme\Config;
use YOOtheme\Event;
use function YOOtheme\app;

if (!defined('ABSPATH')) { exit; }

/** Template assignments belong to YOOtheme. The editor previews examples only. */
final class SubscriptionTemplates
{
    private const PARAM = 'yt_news_template';

    public static function register(): void
    {
        add_action('after_setup_theme', [self::class, 'setup'], 20);
    }

    private static function newsletterEditor(): bool
    {
        return isset($_GET['yt_news_editor']) || isset($_GET['yt_news_canvas']);
    }

    public static function setup(): void
    {
        if (self::newsletterEditor() || !is_ssl() || is_multisite()
            || !function_exists('YOOtheme\\app') || !is_callable([Event::class, 'on'])
            || !method_exists(Builder::class, 'addType')) { return; }
        try {
            $theme = wp_get_theme(get_template());
            if ($theme->get('Name') !== 'YOOtheme'
                || version_compare((string)$theme->get('Version'), '5.0.59', '<')) { return; }

            app()->load(dirname(__DIR__) . '/subscription-module.php');
            // Native types load at 10 and the options list is assembled at -20.
            Event::on(BuilderConfig::class, [self::class, 'options'], 0);
            Event::on('builder.template.load', [self::class, 'link'], -50);
            // The final non-null result wins over the ordinary WordPress view.
            Event::on('builder.template', [self::class, 'view'], -50);
            if (isset($_GET[self::PARAM])) {
                add_action('get_header', [self::class, 'canvas'], 5);
            }
        } catch (\Throwable) {
            // The built-in subscriber pages also work without a compatible theme.
        }
    }

    public static function options($config): void
    {
        if (self::newsletterEditor() || !current_user_can('edit_theme_options')) { return; }
        $types = [];
        foreach (SubscriptionElement::labels() as $type => $label) {
            $types[$type] = ['group' => 'YT News', 'label' => $label];
        }
        $config->merge(['templates' => $types]);
    }

    public static function link(array $template): array
    {
        $type = $template['type'] ?? null;
        if (is_string($type) && isset(SubscriptionElement::labels()[$type])
            && !self::newsletterEditor() && current_user_can('edit_theme_options')) {
            // Use an empty WordPress view as the editor canvas, just as the 404
            // template does. A real home page may already own the builder section.
            $template['url'] = add_query_arg(['p' => -1, self::PARAM => $type], home_url('/'));
        }
        return $template;
    }

    /** A public URL alone cannot activate a preview. YOOtheme validates its
     * session before marking the frontend request as a customizer request. */
    public static function preview(): string
    {
        $type = $_GET[self::PARAM] ?? null;
        if (($_GET['p'] ?? '') !== '-1' || !is_string($type) || !isset(SubscriptionElement::labels()[$type])
            || self::newsletterEditor() || is_admin() || !current_user_can('edit_theme_options')) {
            return '';
        }
        try {
            return app(Config::class)->get('app.isCustomizer') === true ? $type : '';
        } catch (\Throwable) {
            return '';
        }
    }

    public static function view($query): ?array
    {
        $type = self::preview();
        return $type !== '' && $query->is_main_query() ? ['type' => $type] : null;
    }

    /** The editor still needs the native theme scripts and customizer metadata.
     * Hide the site header, footer and widget positions absent from the private page. */
    public static function canvas(): void
    {
        $type = self::preview();
        if ($type === '' || app(Config::class)->get('app.template.type') !== $type) { return; }
        if (!headers_sent()) {
            status_header(200);
            nocache_headers();
        }
        add_filter('pre_get_document_title', static fn() => SubscriptionElement::labels()[$type]);
        add_action('wp_head', static function (): void {
            echo '<style id="yt-news-preview">'
                . '.tm-page:has(>#tm-main)>:not(#tm-main),'
                . '.tm-page-container:has(>.tm-page>#tm-main)>:not(.tm-page){display:none!important}'
                . '.tm-page-container:has(>.tm-page>#tm-main){max-width:none!important;margin:0!important}'
                . '</style>';
        }, 99);
    }
}
