<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/** Read-only guides. Links are fixed admin destinations, never copied from a user's current URL. */
final class HelpAdmin
{
    private static array $pages = [];

    /** Capture WordPress's permitted pages before the plugin simplifies its sidebar. */
    public static function prepare(array $available): void
    {
        self::$pages = $available;
        $url = plugins_url('assets/', dirname(__DIR__) . '/yt-news.php');
        wp_enqueue_style('yt-news-help', $url . 'help.css', ['yt-news-tabs'], Foundation::build());
        wp_enqueue_script('yt-news-help', $url . 'help.js', [], Foundation::build(), true);
    }

    private static function destinations(): array
    {
        $routes = [
            'yt-news' => __('Dashboard', 'yt-news'),
            'yt-news-newsletters' => __('Newsletters', 'yt-news'),
            'yt-news-campaigns' => CampaignAdmin::historyLabel(),
            'yt-news-lists' => __('Mailing lists', 'yt-news'),
            'yt-news-subscribers' => __('Subscribers', 'yt-news'),
            'yt-news-consent' => __('Consent & Import', 'yt-news'),
            'yt-news-privacy' => __('Privacy requests', 'yt-news'),
            'yt-news-activity' => __('Reports', 'yt-news'),
            'yt-news-tools' => __('Maintenance', 'yt-news'),
            'yt-news-diagnostics' => __('Diagnostics', 'yt-news'),
            'yt-news-consent-test' => __('Consent Test', 'yt-news'),
            'yt-news-local-consent' => __('Local Consent', 'yt-news'),
        ];
        $routes = array_intersect_key($routes, array_flip(self::$pages));
        if (isset($routes['yt-news-newsletters']) && NewsletterAdmin::canCreate()) {
            $routes['yt-news-newsletters&new=1'] = __('New newsletter', 'yt-news');
        }
        if (in_array('yt-news-settings', self::$pages, true)) { $routes += VisitorContact::sections(); }
        return $routes;
    }

    private static function permitted(string $id): bool
    {
        return match ($id) {
            'newsletter-eml', 'campaign-eml', 'offline' => Access::can(Access::TEST),
            'send-draft', 'send-campaign' => DeliverySettings::allowed() && Access::can(Access::TEST)
                && in_array('administrator', wp_get_current_user()->roles, true),
            'send-sample', 'mail-problems' => Access::can(Access::TEST)
                && in_array('administrator', wp_get_current_user()->roles, true),
            'approve-campaign' => Access::can(Access::CONTROL),
            // Explain setup before installation. Only the receipt actions need a ready database.
            'delivery-queue' => Access::can(Access::PREPARE) && Access::can(Access::CONTROL)
                && Access::can(Access::AUDIENCE) && Access::can(Access::CONSENT),
            'delivery-readiness' => Access::can(Access::PREPARE) && Access::can(Access::CONTROL)
                && Access::can(Access::AUDIENCE) && Access::can(Access::CONSENT) && Access::can(Access::OPERATE),
            'single-delivery', 'check-group', 'group-delivery' => NewsletterSingle::allowed(),
            'run-rehearsal' => Access::can(Access::OPERATE),
            'automatic' => RehearsalWorker::canManage(),
            'request-confirmation' => OptIn::allowed(),
            'confirm-subscription' => Access::can(Access::CONSENT) && Access::can(Access::SETUP),
            'queue-confirmation' => Access::can(Access::CONSENT) && Access::can(Access::SETUP) && Access::can(Access::TEST),
            'unsubscribe-or-block' => Access::can(Access::CONSENT),
            'export-or-correct', 'erase-subscriber' => Access::can(Access::PRIVACY),
            'journal' => Access::can(Access::SETUP) && Access::can(Access::PRIVACY),
            'restore' => RestoreGuard::canManage(),
            default => true,
        };
    }

    public static function screen(): void
    {
        if (!Access::can(Access::OVERVIEW)) {
            wp_die(esc_html__('Permission denied.', 'yt-news'), '', ['response' => 403]);
        }
        require_once __DIR__ . '/class-help-topics.php';
        $headings = [
            'start' => __('Getting started', 'yt-news'),
            'newsletters' => __('Newsletters', 'yt-news'),
            'delivery' => __('Email delivery', 'yt-news'),
            'lists' => __('Mailing lists', 'yt-news'),
            'subscribers' => __('Subscribers', 'yt-news'),
            'campaigns' => CampaignAdmin::historyLabel(),
            'reports' => __('Reports', 'yt-news'),
            'settings' => __('Settings', 'yt-news'),
            'tools' => __('Tools', 'yt-news'),
        ];
        $routes = self::destinations();
        $sections = [];
        $drafts = isset($routes['yt-news-newsletters']);
        $mailings = isset($routes['yt-news-campaigns']);
        foreach (HelpTopics::all($drafts, $mailings) as $id => $topic) {
            if (!self::permitted($id)) { continue; }
            $page = $topic['page'];
            if ($page === 'yt-news-newsletters&new=1' && !isset($routes[$page])) {
                $page = 'yt-news-newsletters';
            }
            if (!isset($routes[$page])) { continue; }
            // The first step starts at the draft preview unless the account can only prepare mailings.
            if ($id === 'prepare-campaign' && $drafts && !InterfaceMode::advanced()) { $page = 'yt-news-newsletters'; }
            $topic['page'] = $page;
            $sections[$topic['group']][$id] = $topic;
        }
        $headings = array_intersect_key($headings, $sections);
        echo '<div class="wrap ytn-help"><h1 id="ytn-help-top" tabindex="-1">' . esc_html__('Help', 'yt-news') . '</h1>'
            . '<p class="ytn-help-intro">' . esc_html__('Choose a question for step-by-step instructions. One-time tests never send to a mailing list.', 'yt-news') . '</p>';
        self::search();
        echo '<div class="ytn-help-content"><nav class="ytn-help-index" aria-label="' . esc_attr__('Help topics', 'yt-news') . '">';
        foreach ($headings as $group => $heading) {
            echo '<a href="#ytn-topic-' . esc_attr($group) . '">' . esc_html($heading) . '</a>';
        }
        echo '</nav><div class="ytn-help-guides">';
        foreach ($headings as $group => $heading) {
            echo '<section class="ytn-help-section" aria-labelledby="ytn-topic-' . esc_attr($group) . '">'
                . '<h2 tabindex="-1" id="ytn-topic-' . esc_attr($group) . '">' . esc_html($heading) . '</h2>';
            foreach ($sections[$group] as $id => $topic) {
                echo '<details class="ytn-article" id="ytn-guide-' . esc_attr($id) . '"><summary>'
                    . esc_html($topic['title']) . '</summary><ol>';
                foreach ($topic['steps'] as $step) { echo '<li>' . esc_html($step) . '</li>'; }
                $page = $topic['page'];
                echo '</ol><a class="ytn-help-go" href="' . esc_url(admin_url('admin.php?page=' . $page)) . '">'
                    /* translators: %s is the name of a YT News tab or section. */
                    . esc_html(sprintf(__('Open %s', 'yt-news'), $routes[$page]))
                    . ' <span class="dashicons dashicons-arrow-' . (is_rtl() ? 'left' : 'right') . '-alt2" aria-hidden="true"></span></a></details>';
            }
            echo '<a class="ytn-help-back" href="#ytn-help-top">' . esc_html__('Back to topics', 'yt-news') . '</a></section>';
        }
        echo '</div></div></div>';
    }

    private static function search(): void
    {
        echo '<div class="ytn-help-filter" role="search" hidden>'
            . '<label class="screen-reader-text" for="ytn-help-search">' . esc_html__('Search help', 'yt-news') . '</label>'
            . '<span class="dashicons dashicons-search" aria-hidden="true"></span>'
            . '<input id="ytn-help-search" type="search" autocomplete="off" maxlength="120" spellcheck="false" placeholder="'
            . esc_attr__('Search help', 'yt-news') . '">'
            . '<button type="button" class="button" id="ytn-help-reset" hidden>' . esc_html__('Clear search', 'yt-news') . '</button></div>'
            . '<div role="status" aria-live="polite" aria-atomic="true">'
            . '<p id="ytn-help-results" hidden data-one="' . esc_attr__('One matching question', 'yt-news')
            /* translators: %d is the number of matching help questions. */
            . '" data-many="' . esc_attr__('%d matching questions', 'yt-news') . '"></p>'
            . '<p id="ytn-help-empty" hidden>' . esc_html__('No questions found. Try fewer words or clear the search to browse all topics.', 'yt-news')
            . '</p></div>';
    }
}
