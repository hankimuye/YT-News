<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/** Each tab is a real admin page. WordPress still dispatches and authorizes every request. */
final class AdminTabs
{
    private static function versionLabel(): string
    {
        $build = Foundation::build();
        if (preg_match('/-alpha\.([0-9]+)\z/', $build, $match)) {
            /* translators: %s is the alpha build number. */
            return sprintf(__('Alpha %s', 'yt-news'), $match[1]);
        }
        return $build;
    }

    private const GROUPS = [
        'dashboard' => ['yt-news'],
        'newsletters' => ['yt-news-newsletters', 'yt-news-campaigns'],
        'subscribers' => ['yt-news-subscribers', 'yt-news-consent', 'yt-news-privacy'],
        'lists' => ['yt-news-lists'],
        'reports' => ['yt-news-activity'],
        'settings' => ['yt-news-settings'],
        'tools' => ['yt-news-tools', 'yt-news-diagnostics', 'yt-news-consent-test', 'yt-news-local-consent'],
        'help' => ['yt-news-help'],
    ];

    public static function register(): void
    {
        add_action('admin_enqueue_scripts', [self::class, 'prepare']);
        // Core needs the submenu to resolve the parent, capabilities, screen title and page hook.
        // Remove only our rows when WordPress is about to draw the sidebar.
        add_action('admin_head', [self::class, 'sidebar'], PHP_INT_MAX);
    }

    public static function sidebar(): void
    {
        global $submenu;
        if (empty($submenu['yt-news'])) { return; }
        $pages = array_merge(...array_values(self::GROUPS));
        // Preserve the parent destination when another plugin has added a child of its own.
        $extra = array_diff(array_column($submenu['yt-news'], 2), $pages);
        foreach ($pages as $page) {
            if ($page !== 'yt-news' || !$extra) { remove_submenu_page('yt-news', $page); }
        }
    }

    public static function prepare(string $hook): void
    {
        global $plugin_page, $submenu;
        if (!is_string($plugin_page) || !in_array($plugin_page, array_merge(...array_values(self::GROUPS)), true)
            || $hook !== get_plugin_page_hookname($plugin_page, 'yt-news')) { return; }

        // Retain the dashboard when WordPress suppresses a redundant parent submenu entry.
        $available = Access::can(Access::OVERVIEW) ? ['yt-news'] : [];
        foreach ($submenu['yt-news'] ?? [] as $item) {
            if (current_user_can($item[1])) { $available[] = $item[2]; }
        }
        $groups = [];
        $active = '';
        $advanced = InterfaceMode::advanced();
        foreach (self::GROUPS as $group => $pages) {
            $allowed = array_values(array_intersect($pages, $available));
            if (!$allowed) { continue; }
            if ($advanced && $group === 'newsletters' && in_array('yt-news-campaigns', $allowed, true)) {
                if (in_array('yt-news-newsletters', $allowed, true)) { $groups['newsletters'] = ['yt-news-newsletters']; }
                $groups['campaigns'] = ['yt-news-campaigns'];
                if (in_array($plugin_page, $allowed, true)) {
                    $active = $plugin_page === 'yt-news-campaigns' ? 'campaigns' : 'newsletters';
                }
                continue;
            }
            $groups[$group] = $allowed;
            if (in_array($plugin_page, $allowed, true)) { $active = $group; }
        }
        if (!$active) { return; }
        wp_enqueue_style('yt-news-tabs', plugins_url('assets/admin-tabs.css', dirname(__DIR__) . '/yt-news.php'), [], Foundation::build());
        if ($plugin_page === 'yt-news') {
            wp_enqueue_style('yt-news-wizard', plugins_url('assets/setup-wizard.css', dirname(__DIR__) . '/yt-news.php'), [], Foundation::build());
        }
        if ($plugin_page === 'yt-news-help') { HelpAdmin::prepare($available); }
        add_action($hook, static function () use ($groups, $active, $plugin_page): void {
            self::render($groups, $active, $plugin_page);
        }, 1);
    }

    private static function link(string $page, string $label, bool $current): void
    {
        echo '<a href="' . esc_url(admin_url('admin.php?page=' . $page)) . '"'
            . ($current ? ' aria-current="page"' : '') . '>' . esc_html($label) . '</a>';
    }

    private static function render(array $groups, string $active, string $page): void
    {
        $labels = [
            'dashboard' => __('Dashboard', 'yt-news'),
            'newsletters' => __('Newsletters', 'yt-news'),
            'campaigns' => __('Campaigns', 'yt-news'),
            'subscribers' => __('Subscribers', 'yt-news'),
            'lists' => __('Mailing lists', 'yt-news'),
            'reports' => __('Reports', 'yt-news'),
            'settings' => __('Settings', 'yt-news'),
            'tools' => __('Tools', 'yt-news'),
            'help' => __('Help', 'yt-news'),
        ];
        $sections = [
            'yt-news-newsletters' => __('Drafts', 'yt-news'),
            'yt-news-campaigns' => __('Saved mailings', 'yt-news'),
            'yt-news-subscribers' => __('All subscribers', 'yt-news'),
            'yt-news-consent' => __('Consent & Import', 'yt-news'),
            'yt-news-privacy' => __('Privacy requests', 'yt-news'),
            'yt-news-tools' => __('Maintenance', 'yt-news'),
            'yt-news-diagnostics' => __('Diagnostics', 'yt-news'),
            'yt-news-consent-test' => __('Consent Test', 'yt-news'),
            'yt-news-local-consent' => __('Local Consent', 'yt-news'),
        ];
        echo '<div class="ytn-header"><div class="ytn-brand"><span class="dashicons dashicons-email-alt" aria-hidden="true"></span>'
            . esc_html__('YT News', 'yt-news') . '<small>' . esc_html(self::versionLabel()) . '</small>';
        if (InterfaceMode::allowed()) {
            echo '<a class="ytn-mode-link" href="' . esc_url(InterfaceMode::url()) . '"><span class="dashicons dashicons-admin-settings" aria-hidden="true"></span>'
                . (InterfaceMode::advanced() ? esc_html__('Advanced mode', 'yt-news') : esc_html__('Easy mode', 'yt-news')) . '</a>';
        }
        echo '</div>';
        $layout = count($groups) === 9 ? ' ytn-full ytn-nine' : (count($groups) === 8 ? ' ytn-full' : '');
        echo '<nav class="ytn-tabs' . $layout . '" aria-label="' . esc_attr__('YT News', 'yt-news') . '">';
        foreach ($groups as $group => $pages) {
            self::link($pages[0], $labels[$group], $group === $active);
        }
        echo '</nav>';
        $links = array_intersect_key($sections, array_flip($groups[$active]));
        if ($active === 'newsletters' && isset($links['yt-news-newsletters']) && NewsletterAdmin::canCreate()) {
            $links = ['yt-news-newsletters' => $links['yt-news-newsletters'],
                'yt-news-newsletters&new=1' => __('New newsletter', 'yt-news'),
                'yt-news-newsletters&templates=library' => __('My templates','yt-news')] + $links;
            if ($page === 'yt-news-newsletters' && isset($_GET['templates'])) { $page .= '&templates=library'; }
            if ($page === 'yt-news-newsletters' && NewsletterAdmin::creating()) { $page .= '&new=1'; }
        }
        if ($active === 'settings') {
            $links = VisitorContact::sections();
            $page = VisitorContact::section();
        }
        if (count($links) > 1) {
            echo '<nav class="ytn-subtabs" aria-label="' . esc_attr($labels[$active]) . '">';
            foreach ($links as $target => $label) {
                self::link($target, $label, $target === $page);
            }
            echo '</nav>';
        }
        echo '</div>';
    }
}
