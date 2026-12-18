<?php
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

final class NewsletterAdmin
{
    const SLUG = 'yt-news-newsletters';

    public static function register(): void
    {
        add_action('admin_menu', static function (): void {
            $title = __('Newsletters', 'yt-news');
            add_submenu_page('yt-news', $title, $title, Access::NEWSLETTERS, self::SLUG, [self::class,'screen'], 1);
        }, 12);
        add_action('admin_post_yt_news_start_draft', [self::class,'start']);
    }

    public static function url(): string
    {
        return admin_url('admin.php?page=' . self::SLUG);
    }

    private static function form(int $id = 0): void
    {
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="yt_news_start_draft"><input type="hidden" name="draft" value="' . (int)$id . '">';
        wp_nonce_field('yt_news_start_draft_' . $id, '_wpnonce', false);
        if (!$id) {
            echo '<label for="yt-news-title"><strong>' . esc_html__('Draft title', 'yt-news') . '</strong></label>';
            echo '<p><input id="yt-news-title" name="title" type="text" required maxlength="160" class="regular-text" value="'
                . esc_attr__('My first newsletter', 'yt-news') . '"></p>';
        }
        echo '<button class="button button-primary">' . ($id ? esc_html__('Edit with YOOtheme', 'yt-news')
            : esc_html__('Create and open draft', 'yt-news')) . '</button></form>';
    }

    public static function screen(): void
    {
        if (!self::permitted()) { NewsletterEditor::deny(); }
        $version = NewsletterEditor::version();
        $available = $version !== '' && NewsletterEditor::allowed();
        echo '<div class="wrap"><h1>' . esc_html__('Newsletters', 'yt-news') . '</h1>';
        echo '<p>' . esc_html__('Private drafts only. Nothing here is published or emailed.', 'yt-news') . '</p>';
        if (!$available) {
            echo '<div class="notice notice-warning inline"><p>'
                . esc_html__('Editing requires an initialized YT News installation with delivery locked, HTTPS and the active YOOtheme Pro builder (5.0.58 or later). Existing drafts are preserved.', 'yt-news')
                . '</p></div></div>';
            return;
        }
        echo '<div class="card" style="max-width:680px;margin-bottom:24px;padding:18px 22px 22px">';
        echo '<h2 style="margin-top:0">' . esc_html__('New newsletter', 'yt-news') . '</h2>';
        echo '<p>' . esc_html__('Start with a Headline and a Text element. For this first test, edit just their wording in YOOtheme, then select Save.', 'yt-news') . '</p>';
        self::form();
        echo '</div><h2>' . esc_html__('Private drafts', 'yt-news') . '</h2>';
        $rows = NewsletterDrafts::recent();
        if (!$rows) {
            echo '<p>' . esc_html__('Your drafts will appear here after you create one.', 'yt-news') . '</p></div>';
            return;
        }
        echo '<p>' . esc_html__('The 20 newest drafts appear here. Reopen a draft to check your saved changes.', 'yt-news') . '</p>';
        echo '<table class="widefat striped"><thead><tr>';
        foreach ([__('Title','yt-news'),__('Revision','yt-news'),__('Saved (UTC)','yt-news'),__('Action','yt-news')] as $label) {
            echo '<th scope="col">' . esc_html($label) . '</th>';
        }
        echo '</tr></thead><tbody>';
        foreach ($rows as $record) {
            echo '<tr><th scope="row"><strong>' . esc_html($record['title']) . '</strong></th><td>'
                . (int)$record['revision'] . '</td><td>' . esc_html($record['utc']) . '</td><td>';
            if ($record['theme'] === $version) { self::form($record['id']); }
            else { echo esc_html__('Saved with another builder version. This draft is preserved for compatibility review.', 'yt-news'); }
            echo '</td></tr>';
        }
        echo '</tbody></table></div>';
    }

    private static function permitted(): bool
    {
        return Access::can(Access::NEWSLETTERS) && !is_multisite();
    }

    public static function start(): void
    {
        $raw = $_POST['draft'] ?? null;
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !self::permitted()
            || !is_string($raw) || (string)(int)$raw !== $raw || (int)$raw < 0
            || !is_string($_POST['_wpnonce'] ?? null) || !wp_verify_nonce($_POST['_wpnonce'], 'yt_news_start_draft_' . $raw)) {
            NewsletterEditor::deny();
        }
        $version = NewsletterEditor::version();
        if ($version === '' || !NewsletterEditor::allowed()) { NewsletterEditor::deny(); }
        $title = is_string($_POST['title'] ?? null) ? wp_unslash($_POST['title']) : '';
        $record = (int)$raw ? NewsletterDrafts::find((int)$raw)
            : NewsletterDrafts::create($title, NewsletterLayout::starter($version), $version);
        if (is_wp_error($record)) {
            wp_die(esc_html($record->get_error_message()), '', ['response'=>400, 'back_link'=>true]);
        }
        if (!$record || $version !== $record['theme']) { NewsletterEditor::deny(); }
        $location = NewsletterEditor::url($record);
        if (!$location || !wp_safe_redirect($location, 303)) { NewsletterEditor::deny(); }
        exit;
    }
}
