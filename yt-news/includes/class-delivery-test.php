<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/** Prepare a built-in sample or an immutable campaign locally, without a mail connection. */
final class DeliveryTest
{
    public const ACTION = 'yt_news_delivery_test';
    public const CAMPAIGN = 'yt_news_campaign_test';

    private static function nonce(string $revision, string $request, int $issued, string $campaign): string
    {
        $action = $campaign === '' ? self::ACTION : self::CAMPAIGN . '|' . $campaign;
        return implode('|', [$action, get_current_blog_id(), get_current_user_id(), $revision, $request, $issued]);
    }

    public static function form(array $settings, string $loginState): void
    {
        $route = $settings['route'];
        if (!Access::can(Access::TEST) || !$route || ($route === 'smtp' && $loginState !== 'saved')) { return; }
        $method = $route === 'wordpress' ? __('WordPress mail', 'yt-news') : __('Dedicated SMTP', 'yt-news');
        echo '<hr><h3>' . sprintf(esc_html__('Test the saved method (%s)', 'yt-news'), esc_html($method)) . '</h3>'
            . '<p>' . esc_html__('Check a sample newsletter in HTML and plain text. This local test sends nothing and does not contact a mail server.', 'yt-news') . '</p>';
        self::fields($settings);
    }

    public static function campaignForm(array $campaign): void
    {
        global $wpdb;
        if (!Access::can(Access::TEST) || !RestoreGuard::open($wpdb)) { return; }
        $settings = DeliverySettings::forCampaign($campaign);
        if (!$settings) { return; }
        if ($settings['route'] === 'smtp' && SmtpCredentials::state($settings['smtp']) !== 'saved') {
            echo '<p>' . esc_html__('This test needs a saved SMTP login.', 'yt-news')
                . ' <a href="' . esc_url(admin_url('admin.php?page=yt-news-settings#yt-news-delivery-settings')) . '">'
                . esc_html__('Email delivery', 'yt-news') . '</a></p>';
            return;
        }
        echo '<details id="yt-news-campaign-test-panel" style="max-width:760px;margin:0 0 16px">'
            . '<summary style="cursor:pointer"><strong>' . esc_html__('Test this campaign', 'yt-news') . '</strong></summary>'
            . '<p>' . esc_html__('Open the saved campaign in a mail app. This test uses the campaign’s delivery method without sending email or contacting a mail server.', 'yt-news') . '</p>'
            . '<p>' . esc_html__('Unsubscribe links are inactive. Your mail app may load images, and article links can open websites. Keep the file private.', 'yt-news') . '</p>';
        self::fields($settings);
        echo '</details>';
    }

    private static function fields(array $settings): void
    {
        $campaign = $settings['campaign'] ?? '';
        $revision = $settings['revision'];
        $request = wp_generate_uuid4();
        $issued = time();
        $fields = ['action'=>self::ACTION, 'revision'=>$revision, 'request'=>$request, 'issued'=>$issued];
        if ($campaign !== '') {
            $fields['action'] = self::CAMPAIGN;
            $fields['campaign'] = $campaign;
        }
        $id = $campaign === '' ? 'yt-news-delivery-test' : 'yt-news-campaign-test';
        echo '<form id="' . $id . '" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        foreach ($fields as $key=>$value) {
            echo '<input type="hidden" name="' . $key . '" value="' . esc_attr((string)$value) . '">';
        }
        wp_nonce_field(self::nonce($revision, $request, $issued, $campaign), '_wpnonce', false);
        echo '<label for="yt-news-delivery-mailbox">' . esc_html__('Test recipient', 'yt-news') . '</label><br>'
            . '<input type="email" name="mailbox" id="yt-news-delivery-mailbox" value="preview@example.invalid"'
            . ' maxlength="80" required autocomplete="off" autocapitalize="none" spellcheck="false" class="regular-text"'
            . ' style="max-width:100%" aria-describedby="yt-news-delivery-help">'
            . '<p class="description" id="yt-news-delivery-help">'
            . esc_html__('Use one fictional address ending in @example.invalid. The site allows 5 tests per minute and 50 per hour.', 'yt-news')
            . '</p><p><button class="button" type="submit">'
            . ($campaign === '' ? esc_html__('Run local test', 'yt-news') : esc_html__('Download test email (.eml)', 'yt-news'))
            . '</button></p></form>';
    }

    public static function run(array $settings): string
    {
        $result = self::capture($settings);
        if (is_string($result)) { return 'test_' . $settings['route']; }
        return match ($result) {
            409=>'test_stale', 422=>'test_address', 429=>'test_limit', default=>'test_failed',
        };
    }

    /** Return the captured message only after the shared test reservation succeeds. */
    public static function capture(array $settings, ?EmailArtifact $mail = null): string|int
    {
        $campaign = $settings['campaign'] ?? '';
        $action = $mail ? self::CAMPAIGN : self::ACTION;
        $fields = ['action','revision','request','issued','_wpnonce','mailbox'];
        if ($mail) { $fields[] = 'campaign'; }
        $request = $_POST['request'] ?? null;
        $issued = $_POST['issued'] ?? null;
        $revision = $_POST['revision'] ?? null;
        $nonce = $_POST['_wpnonce'] ?? null;
        $mailbox = $_POST['mailbox'] ?? null;
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || ($_POST['action'] ?? null) !== $action
            || ($mail && ($_POST['campaign'] ?? null) !== $campaign)
            || !Access::can(Access::TEST) || !is_string($request) || !Campaigns::validId($request)
            || !is_string($issued) || !ctype_digit($issued) || (string)(int)$issued !== $issued
            || !CampaignAudiencePlan::hex($revision) || !is_string($nonce)
            || !wp_verify_nonce($nonce, self::nonce($revision, $request, (int)$issued, $campaign))
            || array_diff(array_keys($_POST), $fields)) {
            wp_die(esc_html__('Permission denied.', 'yt-news'), '', ['response'=>403]);
            exit;
        }
        if (!is_string($mailbox) || !TestMessage::validMailbox($mailbox)) { return 422; }
        $age = time() - (int)$issued;
        if ($age < 0 || $age >= 900 || !hash_equals($settings['revision'], $revision)) { return 409; }

        global $wpdb;
        if (!RestoreGuard::open($wpdb)) { return 503; }
        try {
            $mail ??= NewsletterRenderer::render([
                'id'=>1, 'revision'=>1, 'theme'=>'5.0.59', 'layout'=>NewsletterLayout::sample('5.0.59'),
                'profile'=>NewsletterProfile::defaults(__('This week in the garden', 'yt-news'), get_locale()),
            ], [])['artifact'];
            if (!$mail) { return 503; }
            $wire = match ($settings['route']) {
                'wordpress'=>WordPressMail::local($mail, $mailbox, $request, (int)$issued),
                'smtp'=>SmtpMail::local($mail, $mailbox, $request, (int)$issued, $settings['smtp']),
                default=>'',
            };
            // Compare both encoded bodies, ignoring the mailer's random MIME boundary.
            if (!str_contains($wire, 'multipart/alternative') || !str_contains($wire, 'To: ' . $mailbox . "\r\n")
                || !str_contains($wire, chunk_split(base64_encode($mail->text)))
                || !str_contains($wire, chunk_split(base64_encode($mail->html)))) { return 503; }
            $binding = hash_hmac('sha256', implode('|', [$action, get_current_user_id(),
                $revision, $issued, $mailbox, $mail->digest]), wp_salt('nonce'));
            $status = self::reserve($request, $binding);
            return $status === 200 ? $wire : $status;
        } catch (\Throwable) {
            return 503;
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
