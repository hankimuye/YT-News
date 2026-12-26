<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/** Separate from selective cleanup. Only a signed, explicitly confirmed POST can reset the site. */
final class AlphaResetAdmin
{
    private const ACTION = 'yt_news_alpha_reset';
    private const PHRASE = 'RESET YT NEWS';

    public static function register(): void
    {
        if (AlphaCleanup::enabled()) { add_action('admin_post_'.self::ACTION, [self::class,'handle']); }
    }

    private static function url(array $args = []): string
    {
        return add_query_arg(['page'=>'yt-news-tools'] + $args, admin_url('admin.php')).'#yt-news-alpha-reset';
    }

    private static function message(string $code): string
    {
        return match ($code) {
            'reset_busy' => __('YT News is busy. Wait until other operations finish, then review the data again.', 'yt-news'),
            'reset_running' => __('Pause background checks, cancel scheduled deliveries and wait for confirmation emails to finish sending.', 'yt-news'),
            'reset_recent' => __('Wait one hour after the last rehearsal before resetting YT News.', 'yt-news'),
            'reset_hold' => __('A retention hold prevents the reset. Release test holds first.', 'yt-news'),
            'reset_blocked' => __('Reset is unavailable. Check storage and recovery status under Tools.', 'yt-news'),
            'reset_changed' => __('The data changed after your review. Review it again before resetting YT News.', 'yt-news'),
            'reset_confirmation' => __('Confirm the backup and enter the exact reset phrase.', 'yt-news'),
            'reset_empty' => __('There is no YT News data to reset.', 'yt-news'),
            'reset_uncertain' => __('YT News could not verify the reset. Check the remaining records before trying again.', 'yt-news'),
            default => __('Reset failed. Check the remaining records before trying again.', 'yt-news'),
        };
    }

    private static function redirect(string $code): never
    {
        wp_safe_redirect(self::url(['yt_news_result'=>$code]),303);
        exit;
    }

    public static function handle(): never
    {
        $stamp = $_POST['stamp'] ?? null;
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || ($_POST['action'] ?? null) !== self::ACTION
            || !AlphaCleanup::allowed() || !CampaignAudiencePlan::hex($stamp)
            || !is_string($_POST['_wpnonce'] ?? null) || ($_REQUEST['_wpnonce'] ?? null) !== $_POST['_wpnonce']) {
            wp_die(esc_html__('Permission denied.', 'yt-news'), '', ['response'=>403]);
            exit;
        }
        check_admin_referer(self::ACTION.'|'.$stamp);
        if (($_POST['ack'] ?? null) !== 'yes' || ($_POST['phrase'] ?? null) !== self::PHRASE) {
            self::redirect('reset_confirmation');
        }
        $result = AlphaReset::apply($stamp,true,self::PHRASE);
        if (!is_wp_error($result)) { self::redirect('alpha_reset_done'); }
        $code = $result->get_error_code();
        self::redirect(in_array($code,['reset_busy','reset_running','reset_recent','reset_hold','reset_blocked','reset_changed',
            'reset_confirmation','reset_empty','reset_uncertain'],true) ? $code : 'reset_failed');
    }

    public static function panel(): void
    {
        if (!AlphaCleanup::allowed()) { return; }
        echo '<section id="yt-news-alpha-reset" aria-labelledby="yt-news-reset-heading" style="scroll-margin-top:48px;overflow-wrap:anywhere;padding:0 16px 16px;background:#fff;border:1px solid #dcdcde;border-inline-start:4px solid #b32d2e;border-radius:5px;margin:14px 0">';
        echo '<h2 id="yt-news-reset-heading">' . esc_html__('Full reset for test sites', 'yt-news') . '</h2>';
        $code = $_GET['yt_news_result'] ?? '';
        if ($code === 'alpha_reset_done') {
            echo '<div class="notice notice-success inline" role="status"><p>'
                . esc_html__('YT News test data removed. Create a new mailing list and reconnect any subscription forms.', 'yt-news')
                . '</p></div>';
        } elseif (is_string($code) && str_starts_with($code,'reset_')) {
            echo '<div class="notice notice-error inline" role="alert"><p>' . esc_html(self::message($code)) . '</p></div>';
        }
        echo '<p>' . esc_html__('This permanently deletes all active and archived lists, subscribers, newsletter drafts, newsletter templates, saved mailings and history on this site.', 'yt-news') . '</p>';
        if (($_GET['alpha_reset'] ?? '') === 'review') {
            $plan = AlphaReset::preview();
            if (is_wp_error($plan)) {
                echo '<p role="alert">' . esc_html(self::message((string)$plan->get_error_code())) . '</p>';
            } elseif (!array_sum($plan['counts'])) {
                echo '<p role="status">' . esc_html(self::message('reset_empty')) . '</p>';
            } else {
                self::review($plan);
            }
            echo '<p><a href="' . esc_url(self::url()) . '">' . esc_html__('Back to maintenance', 'yt-news') . '</a></p>';
        } else {
            echo '<p>' . esc_html__('You can review the counts before confirming. YT News settings and mail credentials stay in place.', 'yt-news') . '</p>';
            echo '<a class="button button-secondary" style="color:#b32d2e;border-color:#b32d2e;white-space:normal;height:auto;min-height:44px;padding-block:6px" href="'
                . esc_url(self::url(['alpha_reset'=>'review'])) . '">' . esc_html__('Start with a clean slate', 'yt-news') . '</a>';
        }
        echo '</section>';
    }

    private static function review(array $plan): void
    {
        echo '<ul style="max-width:36em">';
        foreach ([
            'lists'=>__('Mailing lists', 'yt-news'), 'subscribers'=>__('Subscribers', 'yt-news'),
            'campaigns'=>__('Saved mailings', 'yt-news'), 'drafts'=>__('Newsletter drafts', 'yt-news'),
            'templates'=>__('Newsletter templates', 'yt-news'),
            'history'=>__('Other records and history', 'yt-news'),
        ] as $key=>$label) {
            echo '<li style="display:flex;justify-content:space-between;gap:12px;padding:5px 0;border-bottom:1px solid #dcdcde"><span>'
                . esc_html($label) . '</span><strong>' . esc_html(number_format_i18n($plan['counts'][$key])) . '</strong></li>';
        }
        echo '</ul><p><strong>' . esc_html__('This also deletes consent records, unsubscribes, suppressions and prior audit entries. Never use this on a site with real subscribers.', 'yt-news') . '</strong></p>';
        echo '<p>' . esc_html__('YT News settings, mail credentials, WordPress content and YT Forms stay in place. Reconnect subscription forms to your new lists after the reset.', 'yt-news') . '</p>';
        echo '<p><strong>' . esc_html__('Back up the database first. This action cannot be undone.', 'yt-news') . '</strong></p>';
        echo '<form method="post" id="yt-news-alpha-reset-form" autocomplete="off" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">';
        echo '<input type="hidden" name="stamp" value="' . esc_attr($plan['stamp']) . '">';
        wp_nonce_field(self::ACTION.'|'.$plan['stamp'],'_wpnonce',false);
        echo '<p><label><input type="checkbox" name="ack" value="yes" required> '
            . esc_html__('I have a database backup and confirm that all YT News records on this site are test data.', 'yt-news') . '</label></p>';
        echo '<p><label for="yt-news-reset-phrase">'
            . esc_html(sprintf(__('Type %s to confirm permanent deletion.', 'yt-news'),self::PHRASE)) . '</label><br>'
            . '<input type="text" name="phrase" id="yt-news-reset-phrase" required pattern="' . esc_attr(self::PHRASE)
            . '" autocomplete="off" autocapitalize="characters" autocorrect="off" spellcheck="false" style="max-width:100%;margin-top:5px"></p>';
        echo '<button type="submit" class="button" style="background:#b32d2e;color:#fff;border-color:#b32d2e;white-space:normal;height:auto;min-height:44px">'
            . esc_html__('Delete all YT News test data', 'yt-news') . '</button></form>';
    }
}
