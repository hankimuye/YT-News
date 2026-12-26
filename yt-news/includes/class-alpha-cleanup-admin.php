<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/** Temporary alpha control. Both the review and the write require the service gate. */
final class AlphaCleanupAdmin
{
    private const ACTION = 'yt_news_alpha_cleanup';
    private const ANCHOR = '#yt-news-alpha-cleanup';

    public static function register(): void
    {
        add_action('admin_post_' . self::ACTION, [self::class, 'handle']);
    }

    private static function url(array $args = []): string
    {
        return add_query_arg(['page'=>'yt-news-tools'] + $args, admin_url('admin.php')) . self::ANCHOR;
    }

    private static function message(string $code): string
    {
        return match ($code) {
            'cleanup_busy' => __('YT News is busy. Wait until other operations finish, then review the data again.', 'yt-news'),
            'cleanup_blocked' => __('Cleanup is unavailable. Check storage and any active holds under Tools.', 'yt-news'),
            'cleanup_confirmation' => __('Review your selection and confirm permanent removal before continuing.', 'yt-news'),
            'cleanup_stale' => __('The data changed after your review. Check the updated selection before continuing.', 'yt-news'),
            'cleanup_dependency' => __('Some choices require related items. Review the notes beside your selections.', 'yt-news'),
            'cleanup_empty' => __('Select at least one item to remove.', 'yt-news'),
            'cleanup_uncertain' => __('The cleanup result could not be confirmed. Check the remaining records before trying again.', 'yt-news'),
            default => __('Cleanup could not be completed. Review the remaining data before trying again.', 'yt-news'),
        };
    }

    /** Reject malformed or duplicate choices instead of silently shortening a destructive request. */
    private static function choices(string $group): ?array
    {
        if (!array_key_exists($group, $_POST)) { return []; }
        $input = $_POST[$group];
        if (!is_array($input) || !array_is_list($input)) { return null; }
        $ids = [];
        foreach ($input as $id) {
            if (!is_string($id) || isset($ids[$id])) { return null; }
            if ($group === 'campaigns') {
                if (!Campaigns::validId($id)) { return null; }
            } elseif ($group === 'inboxes') {
                if (!Subscribers::valid_id($id)) { return null; }
            } else {
                if ((int)$id < 1 || (string)(int)$id !== $id) { return null; }
                $id = (int)$id;
            }
            $ids[$id] = $id;
        }
        return array_values($ids);
    }

    private static function redirect(string $code): never
    {
        wp_safe_redirect(self::url(['yt_news_result'=>$code]), 303);
        exit;
    }

    public static function handle(): never
    {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || ($_POST['action'] ?? null) !== self::ACTION
            || !AlphaCleanup::allowed() || !is_string($_POST['_wpnonce'] ?? null)
            || ($_REQUEST['_wpnonce'] ?? null) !== $_POST['_wpnonce']) {
            wp_die(esc_html__('Permission denied.', 'yt-news'), '', ['response'=>403]);
            exit;
        }
        check_admin_referer(self::ACTION);
        $stamp = $_POST['stamp'] ?? null;
        $tests = array_key_exists('tests', $_POST);
        $lists = self::choices('lists');
        $campaigns = self::choices('campaigns');
        $drafts = self::choices('drafts');
        $inboxes = self::choices('inboxes');
        if (!CampaignAudiencePlan::hex($stamp) || ($_POST['ack'] ?? null) !== 'yes'
            || ($tests && $_POST['tests'] !== 'yes') || $lists === null || $campaigns === null
            || $drafts === null || $inboxes === null) {
            self::redirect('cleanup_confirmation');
        }
        $result = AlphaCleanup::apply($stamp, $tests, $lists, $campaigns, $drafts, true, $inboxes);
        if (!is_wp_error($result)) { self::redirect('alpha_cleaned'); }
        $code = $result->get_error_code();
        self::redirect(in_array($code, ['cleanup_busy','cleanup_blocked','cleanup_confirmation','cleanup_stale',
            'cleanup_dependency','cleanup_empty','cleanup_failed','cleanup_uncertain'], true) ? $code : 'cleanup_failed');
    }

    private static function requires(array $labels): void
    {
        if ($labels) {
            echo '<span class="description" style="display:block;margin-inline-start:2em">'
                . esc_html(sprintf(__('Also select %s.', 'yt-news'), implode(', ', $labels))) . '</span>';
        }
    }

    private static function group(array $plan, string $group, string $label): void
    {
        $items = $plan[$group];
        if (!$items) { return; }
        echo '<details><summary>' . esc_html($label) . ' (' . esc_html(number_format_i18n(count($items))) . ')</summary>';
        if ($group === 'inboxes') {
            echo '<p>' . esc_html__('These real addresses have no recorded consent events. Select only your own test records. Verify the ID under Subscribers if you are unsure.', 'yt-news') . '</p>';
        }
        foreach ($items as $id=>$title) {
            if ($group === 'inboxes') {
                [$mailbox, $domain] = array_pad(explode('@', $title, 2), 2, '');
                $title = substr($mailbox, 0, 2) . '…@' . substr($domain, 0, 2) . '…';
            }
            echo '<label style="display:block;padding:12px 0"><input type="checkbox" name="' . esc_attr($group)
                . '[]" value="' . esc_attr((string)$id) . '"> ' . esc_html($title)
                . ' <small>#' . esc_html((string)$id) . '</small>';
            self::requires($plan['dependencies'][$group][$id] ?? []);
            echo '</label>';
        }
        echo '</details>';
    }

    public static function panel(): void
    {
        if (!AlphaCleanup::allowed()) { return; }
        echo '<section id="yt-news-alpha-cleanup" aria-labelledby="yt-news-cleanup-heading" style="scroll-margin-top:48px;overflow-wrap:anywhere;padding:0 16px 12px;background:#fff;border:1px solid #dcdcde;border-radius:5px;margin:14px 0">';
        echo '<h2 id="yt-news-cleanup-heading">' . esc_html__('Clean up test data', 'yt-news') . '</h2>';
        $code = $_GET['yt_news_result'] ?? '';
        if ($code === 'alpha_cleaned') {
            echo '<div class="notice notice-success inline" role="status"><p>' . esc_html__('Selected test data removed.', 'yt-news') . '</p></div>';
        } elseif (is_string($code) && str_starts_with($code, 'cleanup_')) {
            echo '<div class="notice notice-error inline" role="alert"><p>' . esc_html(self::message($code)) . '</p></div>';
        }
        if (($_GET['alpha_cleanup'] ?? '') === 'review') {
            global $wpdb;
            if (AuditTrail::status($wpdb)==='uninitialized') {
                echo '<p><a href="'.esc_url(admin_url('admin.php?page=yt-news-activity')).'">'
                    .esc_html__('Enable the privacy journal in Reports before cleanup so YT News can record the removal.', 'yt-news').'</a></p>';
            } else {
                $plan = AlphaCleanup::preview();
                if (is_wp_error($plan)) {
                    echo '<p role="alert">' . esc_html(self::message((string)$plan->get_error_code())) . '</p>';
                } else {
                    self::review($plan);
                }
            }
            echo '<p><a href="' . esc_url(self::url()) . '">' . esc_html__('Back to maintenance', 'yt-news') . '</a></p>';
        } else {
            echo '<p>' . esc_html__('This temporary alpha tool lets you review test records before deleting them. To remove an unused active list, archive it first.', 'yt-news') . '</p>';
            echo '<a class="button button-primary" href="' . esc_url(self::url(['alpha_cleanup'=>'review'])) . '">'
                . esc_html__('Review test data', 'yt-news') . '</a>';
        }
        echo '</section>';
    }

    private static function review(array $plan): void
    {
        echo '<p>' . esc_html__('Active lists, protected subscribers, real consent history, delivery records and settings are kept.', 'yt-news')
            . ' ' . esc_html__('Protected records', 'yt-news') . ' (' . esc_html(number_format_i18n($plan['protected'])) . ')</p>';
        if (!$plan['tests'] && !$plan['campaigns'] && !$plan['drafts'] && !$plan['lists'] && !$plan['inboxes']) {
            echo '<p>' . esc_html__('No test data is eligible for cleanup.', 'yt-news') . '</p>';
            return;
        }
        echo '<p>' . esc_html__('Only choose items you created for testing. Removing them also deletes their associated test records.', 'yt-news') . '</p>';
        echo '<form method="post" autocomplete="off" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">';
        wp_nonce_field(self::ACTION, '_wpnonce', false);
        echo '<input type="hidden" name="stamp" value="' . esc_attr($plan['stamp']) . '">';
        if ($plan['tests']) {
            echo '<label style="display:block;padding:12px 0"><input type="checkbox" name="tests" value="yes" checked> '
                . esc_html__('Test subscribers ending in .invalid', 'yt-news') . ' (' . esc_html(number_format_i18n($plan['tests'])) . ')';
            self::requires($plan['dependencies']['tests'] ?? []);
            echo '</label>';
        }
        self::group($plan, 'campaigns', __('Saved mailings', 'yt-news'));
        self::group($plan, 'drafts', __('Newsletter drafts', 'yt-news'));
        self::group($plan, 'lists', __('Archived mailing lists', 'yt-news'));
        self::group($plan, 'inboxes', __('Unverified real addresses', 'yt-news'));
        echo '<p><strong>' . esc_html__('Back up the database first. This action cannot be undone.', 'yt-news') . '</strong></p>';
        // Keep confirmation last so a truncated submission cannot remove a partial selection.
        echo '<p><label><input type="checkbox" name="ack" value="yes" required> '
            . esc_html__('I confirm that every selected item, including any real email address, is test data I want to delete permanently.', 'yt-news') . '</label></p>';
        echo '<button type="submit" class="button button-secondary" style="color:#b32d2e;border-color:#b32d2e;white-space:normal;height:auto;min-height:44px">'
            . esc_html__('Delete selected test data', 'yt-news') . '</button></form>';
    }
}
