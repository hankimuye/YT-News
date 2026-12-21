<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/** Check the saved method in memory. No draft, SMTP socket or site mail hook is required. */
final class DeliveryTest
{
    public const ACTION = 'yt_news_delivery_test';

    private static function nonce(string $revision, string $request, int $issued): string
    {
        return implode('|', [self::ACTION, get_current_blog_id(), get_current_user_id(), $revision, $request, $issued]);
    }

    public static function form(array $settings, string $loginState): void
    {
        $route = $settings['route'];
        if (!Access::can(Access::TEST) || !$route || ($route === 'smtp' && $loginState !== 'saved')) { return; }
        $revision = $settings['revision'];
        $request = wp_generate_uuid4();
        $issued = time();
        $method = $route === 'wordpress' ? __('WordPress mail', 'yt-news') : __('Dedicated SMTP', 'yt-news');
        echo '<hr><h3>' . sprintf(esc_html__('Test the saved method (%s)', 'yt-news'), esc_html($method)) . '</h3>'
            . '<p>' . esc_html__('Check a sample newsletter in HTML and plain text. This local test sends nothing and does not contact a mail server.', 'yt-news') . '</p>'
            . '<form id="yt-news-delivery-test" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        foreach (['action'=>self::ACTION, 'revision'=>$revision, 'request'=>$request, 'issued'=>$issued] as $key=>$value) {
            echo '<input type="hidden" name="' . $key . '" value="' . esc_attr((string)$value) . '">';
        }
        wp_nonce_field(self::nonce($revision, $request, $issued), '_wpnonce', false);
        echo '<label for="yt-news-delivery-mailbox">' . esc_html__('Test recipient', 'yt-news') . '</label><br>'
            . '<input type="email" name="mailbox" id="yt-news-delivery-mailbox" value="preview@example.invalid"'
            . ' maxlength="80" required autocomplete="off" autocapitalize="none" spellcheck="false" class="regular-text"'
            . ' style="max-width:100%" aria-describedby="yt-news-delivery-help">'
            . '<p class="description" id="yt-news-delivery-help">'
            . esc_html__('Use one fictional address ending in @example.invalid. The site allows 5 tests per minute and 50 per hour.', 'yt-news')
            . '</p><p><button class="button" type="submit">' . esc_html__('Run local test', 'yt-news') . '</button></p></form>';
    }

    public static function run(array $settings): string
    {
        $request = $_POST['request'] ?? null;
        $issued = $_POST['issued'] ?? null;
        $revision = $_POST['revision'] ?? null;
        $nonce = $_POST['_wpnonce'] ?? null;
        $mailbox = $_POST['mailbox'] ?? null;
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || ($_POST['action'] ?? null) !== self::ACTION
            || !Access::can(Access::TEST) || !is_string($request) || !Campaigns::validId($request)
            || !is_string($issued) || !ctype_digit($issued) || (string)(int)$issued !== $issued
            || !CampaignAudiencePlan::hex($revision) || !is_string($nonce)
            || !wp_verify_nonce($nonce, self::nonce($revision, $request, (int)$issued))
            || array_diff(array_keys($_POST), ['action','revision','request','issued','_wpnonce','mailbox'])) {
            wp_die(esc_html__('Permission denied.', 'yt-news'), '', ['response'=>403]);
            exit;
        }
        if (!is_string($mailbox) || !TestMessage::validMailbox($mailbox)) { return 'test_address'; }
        $age = time() - (int)$issued;
        if ($age < 0 || $age >= 900 || !hash_equals($settings['revision'], $revision)) { return 'test_stale'; }

        global $wpdb;
        if (!RestoreGuard::open($wpdb)) { return 'test_failed'; }
        try {
            $sample = NewsletterRenderer::render([
                'id'=>1, 'revision'=>1, 'theme'=>'5.0.59', 'layout'=>NewsletterLayout::sample('5.0.59'),
                'profile'=>NewsletterProfile::defaults(__('This week in the garden', 'yt-news'), get_locale()),
            ], [])['artifact'];
            if (!$sample) { return 'test_failed'; }
            $wire = match ($settings['route']) {
                'wordpress'=>WordPressMail::local($sample, $mailbox, $request, (int)$issued),
                'smtp'=>SmtpMail::local($sample, $mailbox, $request, (int)$issued, $settings['smtp']),
                default=>'',
            };
            // Compare both encoded bodies, ignoring the mailer's random MIME boundary.
            if (!str_contains($wire, 'multipart/alternative') || !str_contains($wire, 'To: ' . $mailbox . "\r\n")
                || !str_contains($wire, chunk_split(base64_encode($sample->text)))
                || !str_contains($wire, chunk_split(base64_encode($sample->html)))) { return 'test_failed'; }
            $binding = hash_hmac('sha256', implode('|', [self::ACTION, get_current_user_id(),
                $revision, $issued, $mailbox, $sample->digest]), wp_salt('nonce'));
            return match (self::reserve($request, $binding)) {
                200=>'test_' . $settings['route'], 409=>'test_stale', 429=>'test_limit', default=>'test_failed',
            };
        } catch (\Throwable) {
            return 'test_failed';
        }
    }

    /** Use the same receipt and lock as a downloaded test, including on a fresh site. */
    private static function reserve(string $request, string $binding): int
    {
        global $wpdb;
        $lock = new SuppressionKeys($wpdb);
        if (!$lock->acquire()) { return 503; }
        $started = false;
        try {
            $session = (string)$wpdb->get_var('SELECT CONNECTION_ID()');
            if (!Retirement::safe_table($wpdb, $wpdb->options) || $wpdb->query('START TRANSACTION') === false) { return 503; }
            $started = true;
            $result = RehearsalBudget::reserveTest($wpdb, time(), $session, $request, $binding);
            if ($result !== 200) { return $result; }
            if ((string)$wpdb->get_var('SELECT CONNECTION_ID()') !== $session
                || !RestoreGuard::open($wpdb) || $wpdb->query('COMMIT') === false) { return 503; }
            $started = false;
            RehearsalBudget::invalidate();
            return 200;
        } finally {
            if ($started) { $wpdb->query('ROLLBACK'); }
            $lock->release();
        }
    }
}
