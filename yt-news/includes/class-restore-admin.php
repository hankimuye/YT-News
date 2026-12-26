<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/** Review the site restore hold separately from individual campaign interruptions. */
final class RestoreAdmin
{
    private const ACTION = 'yt_news_restore_guard';

    public static function register(): void
    {
        add_action('admin_post_' . self::ACTION, [self::class, 'handle']);
    }

    private static function url(): string
    {
        return admin_url('admin.php?page=yt-news-tools') . '#yt-news-restore';
    }

    private static function nonce(string $operation, string $revision): string
    {
        return implode('|', [self::ACTION, get_current_blog_id(), get_current_user_id(), $operation, $revision]);
    }

    public static function handle(): never
    {
        NewsletterPreview::headers();
        $operation = $_POST['operation'] ?? null;
        $revision = $_POST['revision'] ?? null;
        $nonce = $_POST['_wpnonce'] ?? null;
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || ($_POST['action'] ?? null) !== self::ACTION
            || !RestoreGuard::canManage() || !in_array($operation, ['hold', 'release'], true)
            || !CampaignAudiencePlan::hex($revision) || !is_string($nonce)
            || !wp_verify_nonce($nonce, self::nonce($operation, $revision))) {
            wp_die(esc_html__('Permission denied.', 'yt-news'), '', ['response'=>403]);
            exit;
        }
        if ($operation === 'release' && (($_POST['evidence'] ?? null) !== 'yes' || ($_POST['privacy'] ?? null) !== 'yes')) {
            wp_die(esc_html__('Complete both checks before releasing the restore hold.', 'yt-news'), '', ['response'=>422, 'back_link'=>true]);
            exit;
        }
        if (!RestoreGuard::change($operation === 'hold', $revision) || !wp_safe_redirect(self::url(), 303)) {
            wp_die(esc_html__('The change could not be confirmed. Check the restore hold in YT News before continuing.', 'yt-news'),
                '', ['response'=>409, 'back_link'=>true]);
        }
        exit;
    }

    /** Delegated operators see the effect of the hold without any recovery details. */
    public static function warning(): bool
    {
        global $wpdb;
        if (RestoreGuard::status($wpdb)['state'] === 'open') { return false; }
        echo '<p role="status">' . esc_html__('Newsletter delivery, rehearsals, queued confirmations and test email downloads are on hold for a restore review.', 'yt-news');
        if (RestoreGuard::canManage()) {
            echo ' <a href="' . esc_url(self::url()) . '">' . esc_html__('Review restore hold', 'yt-news') . '</a>';
        }
        echo '</p>';
        return true;
    }

    public static function panel(): void
    {
        global $wpdb;
        if (!RestoreGuard::canManage()) { return; }
        $status = RestoreGuard::status($wpdb);
        $open = $status['state'] === 'open';
        echo '<details id="yt-news-restore"' . ($open ? '' : ' open')
            . ' style="scroll-margin-top:48px"><summary>'
            . esc_html__('Backup and restore', 'yt-news') . '</summary>';
        if (RestoreGuard::forced()) {
            echo '<div class="notice notice-warning inline"><p>' . esc_html__('The external restore hold is active. Processing and changes to this hold are disabled.', 'yt-news') . '</p><p>'
                . esc_html(RestoreGuard::matchedHold($wpdb)
                    ? __('The private marker matches a held backup. Keep the site isolated for review.', 'yt-news')
                    : __('No matching held backup was found. Keep the external hold in place.', 'yt-news'))
                . '</p></div></details>';
            return;
        }
        if (!in_array($status['state'], ['open', 'held'], true) || !CampaignAudiencePlan::hex($status['revision'])) {
            echo '<div class="notice notice-error inline"><p>'
                . esc_html__('Newsletter delivery and rehearsals are blocked. YT News cannot verify that the database matches this installation. Keep the site isolated and restore the matching data. Preserve the recovery records.', 'yt-news')
                . '</p></div></details>';
            return;
        }
        if ($open && !RestoreGuard::backupAvailable($wpdb)) {
            echo '<p>' . esc_html__('The optional backup hold needs private storage on this host. You can still run manual and automatic rehearsals.', 'yt-news') . '</p></details>';
            return;
        }
        $operation = $open ? 'hold' : 'release';
        if ($open) {
            echo '<p>' . esc_html__('Place a restore hold before making a backup. This turns off automatic processing and pauses newsletter delivery, rehearsals, queued confirmations and test email downloads.', 'yt-news') . '</p>';
        } else {
            echo '<p>' . esc_html__('Preserve the matching private marker separately with this backup. Releasing the hold replaces the marker on this host.', 'yt-news') . '</p>';
            echo '<div class="notice notice-warning inline"><p><strong>' . esc_html__('Restore hold active', 'yt-news') . '</strong> '
                . esc_html__('Check independent records for deliveries, withdrawals, erasures and blocks since the backup. Keep the hold if anything is missing. Releasing it leaves automatic processing off and all other holds in place.', 'yt-news') . '</p></div>';
        }
        echo '<form id="yt-news-restore-' . $operation . '" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        foreach (['action'=>self::ACTION, 'operation'=>$operation, 'revision'=>$status['revision']] as $name=>$value) {
            echo '<input type="hidden" name="' . esc_attr($name) . '" value="' . esc_attr($value) . '">';
        }
        wp_nonce_field(self::nonce($operation, $status['revision']), '_wpnonce', false);
        if (!$open) {
            echo '<p><label><input type="checkbox" name="evidence" value="yes" required> '
                . esc_html__('I verified the complete record of attempts, including those with an uncertain outcome.', 'yt-news') . '</label></p>'
                . '<p><label><input type="checkbox" name="privacy" value="yes" required> '
                . esc_html__('I verified that all withdrawals, erasures and blocks since the backup have been reapplied.', 'yt-news') . '</label></p>';
        }
        echo '<button type="submit" class="button" style="white-space:normal;max-width:100%;height:auto;min-height:44px">'
            . esc_html($open ? __('Place restore hold', 'yt-news') : __('Release restore hold', 'yt-news')) . '</button></form></details>';
    }
}
