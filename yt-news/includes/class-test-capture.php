<?php
declare(strict_types=1);
namespace YTNews;
if (!defined('ABSPATH')) { exit; }

/** A separate, explicitly requested local test. Never enqueue or hand the capture to a mailer. */
final class TestCapture
{
    private const ACTION = 'yt_news_test_capture';
    private const LIFETIME = 900;

    public static function register(): void
    {
        add_action('admin_post_' . self::ACTION, [self::class, 'download']);
    }

    private static function nonce(int $id, int $revision, string $digest, string $request, int $issued): string
    {
        return implode('|', [self::ACTION, get_current_blog_id(), get_current_user_id(),
            $id, $revision, $digest, $request, $issued]);
    }

    public static function panel(EmailArtifact $mail): void
    {
        if (!Access::can(Access::TEST) || RestoreAdmin::warning()) { return; }
        $request = wp_generate_uuid4();
        $issued = time();
        echo '<details class="yt-paper" id="yt-news-test-panel"><summary>'
            . esc_html__('Test in a mail app (.eml)', 'yt-news') . '</summary>'
            . '<p>' . esc_html__('Open the downloaded file in a mail app to check the saved subject, sender and both versions of the message. No email is sent.', 'yt-news') . '</p>'
            . '<p>' . esc_html__('Unsubscribe links are inactive. Your mail app may load images, and article links can open websites. Keep the file private.', 'yt-news') . '</p>'
            . '<form id="yt-news-test-capture" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        foreach (['action'=>self::ACTION, 'draft'=>$mail->draft, 'revision'=>$mail->revision,
            'digest'=>$mail->digest, 'request'=>$request, 'issued'=>$issued] as $key=>$value) {
            echo '<input type="hidden" name="' . $key . '" value="' . esc_attr((string)$value) . '">';
        }
        wp_nonce_field(self::nonce($mail->draft, $mail->revision, $mail->digest, $request, $issued), '_wpnonce', false);
        echo '<div class="yt-grid"><label>' . esc_html__('Test recipient', 'yt-news')
            . '<input type="email" name="mailbox" required value="preview@example.invalid" maxlength="80"'
            . ' autocomplete="off" autocapitalize="none" spellcheck="false" aria-describedby="yt-test-help"'
            . ' pattern="[a-zA-Z0-9_+\-]+(\.[a-zA-Z0-9_+\-]+)*@[Ee][Xx][Aa][Mm][Pp][Ll][Ee]\.[Ii][Nn][Vv][Aa][Ll][Ii][Dd]"></label></div>'
            . '<p class="description" id="yt-test-help">'
            . esc_html__('Use one fictional address ending in @example.invalid. To change it after downloading, reopen the preview.', 'yt-news')
            . '</p><p><button class="button" type="submit">' . esc_html__('Download test email (.eml)', 'yt-news')
            . '</button></p></form><p class="description">'
            . esc_html__('The test form is valid for 15 minutes. Each new test uses one rehearsal slot. The site allows up to 5 tests per minute and 50 per hour.', 'yt-news')
            . '</p></details>';
    }

    private static function number(string $key): int
    {
        $value = $_POST[$key] ?? null;
        if (!is_string($value) || (string)(int)$value !== $value || (int)$value < 1) { NewsletterEditor::deny(); }
        return (int)$value;
    }

    public static function download(): never
    {
        NewsletterPreview::headers();
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || ($_POST['action'] ?? null) !== self::ACTION
            || !Access::can(Access::TEST) || !NewsletterEditor::allowed()) { NewsletterEditor::deny(); }
        $id = self::number('draft');
        $revision = self::number('revision');
        $issued = self::number('issued');
        $request = $_POST['request'] ?? null;
        $digest = $_POST['digest'] ?? null;
        if (!is_string($request) || !Campaigns::validId($request) || !CampaignAudiencePlan::hex($digest)
            || !is_string($_POST['_wpnonce'] ?? null)
            || !wp_verify_nonce($_POST['_wpnonce'], self::nonce($id, $revision, $digest, $request, $issued))) {
            NewsletterEditor::deny();
        }
        $mailbox = $_POST['mailbox'] ?? null;
        if (!is_string($mailbox) || !TestMessage::validMailbox($mailbox)) { self::stop(422); }
        if (array_diff(array_keys($_POST), ['action','draft','revision','issued','request','digest','_wpnonce','mailbox'])) {
            NewsletterEditor::deny();
        }
        $result = self::capture($id, $revision, $digest, $request, $issued, $mailbox);
        if (is_int($result)) { self::stop($result); }
        self::attachment($result, $id, $revision);
    }

    public static function attachment(string $result, int $id, int $revision): never
    {
        header('Content-Type: message/rfc822');
        header('Content-Disposition: attachment; filename="yt-news-test-' . $id . '-r' . $revision . '.eml"');
        header("Content-Security-Policy: sandbox; default-src 'none'; base-uri 'none'; form-action 'none'");
        echo $result;
        exit;
    }

    /** Never emit output or terminate the request inside a transaction. */
    private static function capture(int $id, int $revision, string $digest, string $request, int $issued, string $mailbox): string|int
    {
        global $wpdb;
        $db = $wpdb;
        $actor = get_current_user_id();
        $salt = wp_salt('nonce');
        $lock = new SuppressionKeys($db);
        $started = false;
        $old = $db->suppress_errors(true);
        try {
            $session = (string)$db->get_var('SELECT CONNECTION_ID()');
            if (!preg_match('/\A[1-9][0-9]{0,19}\z/', $session) || !$lock->acquire()
                || !Retirement::safe_table($db, $db->options)
                || !Retirement::safe_table($db, $db->posts) || !Retirement::safe_table($db, $db->postmeta)
                || (string)$db->get_var('SELECT CONNECTION_ID()') !== $session
                || $db->query('START TRANSACTION') === false) { return 503; }
            $started = true;
            $source = NewsletterDrafts::captureSource($id);
            if (!$source || $source['revision'] !== $revision) { return 409; }
            $render = NewsletterPreview::current($source);
            $mail = $render['artifact'];
            if (!$mail || !hash_equals($mail->digest, $digest)) { return 409; }
            $bytes = TestMessage::build($mail, $mailbox, $request, $issued);
            if ($bytes === '') { return 503; }
            $now = time();
            if ($issued > $now || $now - $issued >= self::LIFETIME) { return 409; }
            $binding = hash_hmac('sha256', implode('|', [self::ACTION, $actor, $digest, hash('sha256', $bytes)]), $salt);
            $status = RehearsalBudget::reserveTest($db, $now, $session, $request, $binding);
            if ($status !== 200) { return $status; }
            if ($actor !== get_current_user_id() || !Access::can(Access::TEST) || !NewsletterEditor::allowed()
                || (string)$db->get_var('SELECT CONNECTION_ID()') !== $session
                || !RestoreGuard::open($db) || $db->query('COMMIT') === false) { return 503; }
            $started = false;
            RehearsalBudget::invalidate();
            if ((string)$db->get_var('SELECT CONNECTION_ID()') !== $session) { return 503; }
            return $bytes;
        } finally {
            if ($started) { $db->query('ROLLBACK'); }
            $lock->release();
            $db->suppress_errors($old);
        }
    }

    public static function stop(int $code, bool $campaign = false): never
    {
        $message = match ($code) {
            409 => $campaign
                ? __('Reopen the campaign to test the current settings or change the test address.', 'yt-news')
                : __('This test preview has expired or changed. Reopen Preview email and check the saved version and test address.', 'yt-news'),
            422 => __('Enter one fictional email address ending in @example.invalid.', 'yt-news'),
            429 => __('The test or rehearsal limit has been reached. Wait before starting another test.', 'yt-news'),
            default => __('The test file is unavailable. Retry later or ask an administrator to check rehearsal storage.', 'yt-news'),
        };
        wp_die(esc_html($message), '', ['response'=>$code, 'back_link'=>true]);
        exit;
    }
}
