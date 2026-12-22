<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/** A display preference for the signed-in user. Capabilities still control each operation. */
final class InterfaceMode
{
    private const KEY = 'yt_news_interface_mode';
    private const SAVE = 'yt_news_save_interface';
    public const PAGE = 'yt-news-settings&section=interface';

    public static function allowed(): bool
    {
        return !is_multisite() && get_current_user_id() > 0
            && (Access::can(Access::SETUP) || Access::can(Access::PREPARE) || Access::can(Access::NEWSLETTERS));
    }

    public static function advanced(): bool
    {
        return self::allowed() && get_user_meta(get_current_user_id(), self::KEY, true) === 'advanced';
    }

    public static function url(): string
    {
        return admin_url('admin.php?page=' . self::PAGE);
    }

    public static function register(): void
    {
        add_action('admin_post_' . self::SAVE, [self::class, 'save']);
    }

    public static function save(): never
    {
        $mode = $_POST['mode'] ?? null;
        $nonce = $_POST['_wpnonce'] ?? null;
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !self::allowed()
            || ($_POST['action'] ?? null) !== self::SAVE
            || array_diff(array_keys($_POST), ['action', 'mode', '_wpnonce'])
            || !in_array($mode, ['easy', 'advanced'], true)
            || !is_string($nonce) || !wp_verify_nonce(wp_unslash($nonce), self::SAVE)) {
            wp_die(esc_html__('Permission denied.', 'yt-news'), '', ['response' => 403]);
        }
        $user = get_current_user_id();
        // WordPress returns false for an unchanged preference as well as a failed write.
        update_user_meta($user, self::KEY, $mode);
        $saved = get_user_meta($user, self::KEY, true) === $mode;
        wp_safe_redirect(add_query_arg('mode_saved', $saved ? '1' : '0', self::url()), 303);
        exit;
    }

    public static function panel(): void
    {
        if (!self::allowed()) { wp_die(esc_html__('Permission denied.', 'yt-news'), '', ['response' => 403]); }
        $advanced = self::advanced();
        $result = $_GET['mode_saved'] ?? null;
        if ($result === '1') {
            echo '<div class="notice notice-success inline" role="status"><p>'
                . ($advanced ? esc_html__('Advanced mode is on.', 'yt-news') : esc_html__('Easy mode is on.', 'yt-news'))
                . '</p></div>';
        } elseif ($result === '0') {
            echo '<div class="notice notice-error inline" role="alert"><p>'
                . esc_html__('Your preference could not be saved. Please try again.', 'yt-news') . '</p></div>';
        }
        echo '<form id="yt-news-interface-mode" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">'
            . '<input type="hidden" name="action" value="' . self::SAVE . '">';
        wp_nonce_field(self::SAVE, '_wpnonce', false);
        echo '<fieldset aria-describedby="ytn-mode-note"><legend>' . esc_html__('Interface mode', 'yt-news') . '</legend>'
            . '<p id="ytn-mode-note">' . esc_html__('Choose how YT News looks for your account. You can switch back at any time.', 'yt-news') . '</p>'
            . '<div class="ytn-mode-choices">';
        $campaigns = Access::can(Access::PREPARE);
        $options = [
            'easy' => [__('Easy', 'yt-news'), $campaigns
                ? __('Follow the newsletter steps. Find previous copies under Newsletters → Saved mailings.', 'yt-news')
                : __('Keep the draft list simple while writing and previewing newsletters.', 'yt-news')],
            'advanced' => [__('Advanced', 'yt-news'), $campaigns
                ? __('Use the Campaigns tab to choose a draft and delivery method. Manual checks open automatically.', 'yt-news')
                : __('See the YOOtheme Pro version for each draft. Campaigns require separate permission.', 'yt-news')],
        ];
        foreach ($options as $value => [$label, $note]) {
            echo '<label class="ytn-mode-choice"><input type="radio" name="mode" value="' . esc_attr($value) . '"'
                . checked($advanced, $value === 'advanced', false) . ' aria-labelledby="ytn-mode-' . $value
                . '" aria-describedby="ytn-note-' . $value . '" required><span><strong id="ytn-mode-' . $value . '">'
                . esc_html($label) . '</strong><span id="ytn-note-' . $value . '">' . esc_html($note) . '</span></span></label>';
        }
        echo '</div></fieldset><p class="description">' . esc_html__('Both modes use the same newsletters, subscribers and mail settings. Your permissions and sending limits stay the same.', 'yt-news') . '</p>'
            . '<button type="submit" class="button button-primary">' . esc_html__('Save changes', 'yt-news') . '</button></form>';
    }
}
