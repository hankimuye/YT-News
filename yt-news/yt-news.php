<?php
/**
 * Plugin Name: YT News
 * Description: Newsletter administration for WordPress and YOOtheme. M01b development build; sending disabled.
 * Version: 0.1.0-alpha.3
 * Requires at least: 7.0
 * Requires PHP: 8.3
 * License: GPL-3.0-only
 * Text Domain: yt-news
 * Domain Path: /languages
 */
namespace YTNews;

if (!defined('ABSPATH')) {
    exit;
}
require_once __DIR__ . '/includes/class-foundation.php';
require_once __DIR__ . '/includes/class-admin.php';
require_once __DIR__ . '/includes/class-subscribers.php';
require_once __DIR__ . '/includes/class-subscriber-admin.php';

register_activation_hook(__FILE__, [Foundation::class, 'activate']);
register_deactivation_hook(__FILE__, [Foundation::class, 'deactivate']);

add_action('plugins_loaded', static function (): void {
    load_plugin_textdomain('yt-news', false, dirname(plugin_basename(__FILE__)) . '/languages');
    if (is_admin()) {
        global $wpdb;
        $foundation = new Foundation($wpdb);
        (new Admin($foundation))->register();
        (new SubscriberAdmin(new Subscribers($wpdb, $foundation)))->register();
    }
});

