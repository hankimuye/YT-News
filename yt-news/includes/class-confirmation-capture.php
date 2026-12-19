<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/** A local attachment for one already issued synthetic visitor request. No grant or delivery. */
final class ConfirmationCapture
{
    private const ACTION = 'yt_news_confirmation_capture';
    private const LIFETIME = 900;

    public function __construct(private LocalConsent $consent) {}

    public function register(): void
    {
        add_action('admin_post_' . self::ACTION, [$this,'download']);
    }

    private static function allowed(): bool
    {
        return is_ssl() && !is_multisite() && !Foundation::retired()
            && Access::can(Access::SETUP) && Access::can(Access::CONSENT) && Access::can(Access::TEST)
            && wp_parse_url(admin_url(), PHP_URL_SCHEME) === 'https';
    }

    // Keep one opaque, UUID-shaped receipt even if the same form is rendered twice.
    private static function request(string $binding): string
    {
        $id = hash_hmac('sha256', self::ACTION . '|' . $binding, wp_salt('nonce'));
        return substr($id,0,8) . '-' . substr($id,8,4) . '-4' . substr($id,13,3)
            . '-8' . substr($id,17,3) . '-' . substr($id,20,12);
    }

    private static function nonce(string $token, int $issued, string $binding, string $request): string
    {
        return implode('|', [self::ACTION, get_current_blog_id(), get_current_user_id(),
            hash('sha256', $token), $issued, $binding, $request]);
    }

    /** Only the original administrative POST has the sealed visitor link. */
    public static function panel(string $token, int $issued, string $binding, array $labels, string $email): void
    {
        if (!self::allowed() || !self::fresh($issued) || RestoreAdmin::warning()) { return; }
        if (!ConfirmationMessage::labelsAllowed($labels, $email)) {
            echo '<p>' . esc_html__('The confirmation email needs plain text for the list and organization names, without links or the subscriber address. You can still use the test link above.', 'yt-news') . '</p>';
            return;
        }
        if (!ConfirmationMessage::reviewUrl(admin_url('admin-post.php?action=yt_news_fixture_confirmation') . '#' . $token)) {
            echo '<p>' . esc_html__('The site address is incompatible with the confirmation email. Use the test link above.', 'yt-news') . '</p>';
            return;
        }
        $request = self::request($binding);
        echo '<form id="yt-news-confirmation-capture" method="post" autocomplete="off" action="'
            . esc_url(admin_url('admin-post.php')) . '" style="max-width:44em;margin:12px 0 20px">'
            . '<p>' . esc_html__('Keep this test email private. It contains the same single-use link shown above. Opening the file leaves the test subscription pending.', 'yt-news') . '</p>';
        foreach (['action'=>self::ACTION, 'token'=>$token, 'issued'=>$issued, 'binding'=>$binding, 'request'=>$request] as $name=>$value) {
            echo '<input type="hidden" name="' . $name . '" value="' . esc_attr((string)$value) . '">';
        }
        wp_nonce_field(self::nonce($token, $issued, $binding, $request), '_wpnonce', false);
        echo '<p><button type="submit" class="button" style="max-width:100%;white-space:normal;min-height:44px">'
            . esc_html__('Download confirmation email (.eml)', 'yt-news') . '</button></p>'
            . '<p class="description">' . esc_html__('Available here for 15 minutes. A new download uses one test slot. Downloading the same file again uses no extra slot.', 'yt-news') . '</p></form>';
    }

    private static function fresh(int $issued): bool
    {
        $now = time();
        return $issued > 0 && $issued <= $now && $now - $issued < self::LIFETIME;
    }

    private static function stop(int $code): never
    {
        $message = match ($code) {
            403 => __('Permission denied.', 'yt-news'),
            409 => __('This confirmation download is no longer available. Check the current request under Local Consent.', 'yt-news'),
            429 => __('The test or rehearsal limit has been reached. Wait before starting another test.', 'yt-news'),
            default => __('The test file is unavailable. Retry later or ask an administrator to check rehearsal storage.', 'yt-news'),
        };
        wp_die(esc_html($message), '', ['response'=>$code]);
        exit;
    }

    public function download(): never
    {
        NewsletterPreview::headers();
        $fields = ['action','token','issued','binding','request','_wpnonce'];
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !self::allowed()
            || array_diff(array_keys($_POST), $fields)) { self::stop(403); }
        foreach ($fields as $name) {
            if (!is_string($_POST[$name] ?? null) || strlen($_POST[$name]) > 384) { self::stop(403); }
        }
        $token = $_POST['token'];
        $issued = (int) $_POST['issued'];
        $binding = $_POST['binding'];
        $request = $_POST['request'];
        if ($_POST['action'] !== self::ACTION || (string)$issued !== $_POST['issued']
            || !CampaignAudiencePlan::hex($binding) || !hash_equals(self::request($binding), $request)
            || !wp_verify_nonce($_POST['_wpnonce'], self::nonce($token, $issued, $binding, $request))) {
            self::stop(403);
        }
        if (!self::fresh($issued)) { self::stop(409); }
        $result = $this->capture($token, $issued, $binding, $request);
        if (is_int($result)) { self::stop($result); }
        header('Content-Type: message/rfc822');
        header('Content-Disposition: attachment; filename="yt-news-confirmation.eml"');
        header("Content-Security-Policy: sandbox; default-src 'none'; base-uri 'none'; form-action 'none'");
        echo $result;
        exit;
    }

    /** Revalidate even a duplicate. No attachment bytes leave before a verified commit. */
    private function capture(string $token, int $issued, string $binding, string $request): string|int
    {
        global $wpdb;
        $db = $wpdb;
        $actor = get_current_user_id();
        $keys = new SuppressionKeys($db);
        $old = $db->suppress_errors(true);
        $started = false;
        try {
            $session = (string)$db->get_var('SELECT CONNECTION_ID()');
            if (!preg_match('/\A[1-9][0-9]{0,19}\z/', $session) || !$keys->acquire()
                || !Retirement::safe_table($db, $db->options)
                || (string)$db->get_var('SELECT CONNECTION_ID()') !== $session
                || $db->query('START TRANSACTION') === false) { return 503; }
            $started = true;
            $source = $this->consent->captureSource($token, $issued, $binding);
            if (!$source || $keys->match($source['email']) !== false) { return 409; }
            $link = admin_url('admin-post.php?action=yt_news_fixture_confirmation') . '#' . $token;
            $message = ConfirmationMessage::build($source, $link, $request);
            if ($message === '') { return 503; }
            $receipt = hash_hmac('sha256', self::ACTION . '|' . $binding . '|' . hash('sha256', $message), wp_salt('nonce'));
            $status = RehearsalBudget::reserveTest($db, time(), $session, $request, $receipt);
            if ($status !== 200) { return $status; }
            if ($actor !== get_current_user_id() || !self::allowed()
                || (string)$db->get_var('SELECT CONNECTION_ID()') !== $session) { return 503; }
            if (!self::fresh($issued) || !LocalConsent::intent_unexpired($source['expires'], gmdate('Y-m-d H:i:s'))) { return 409; }
            if (!RestoreGuard::open($db) || $db->query('COMMIT') === false) { return 503; }
            $started = false;
            RehearsalBudget::invalidate();
            if ((string)$db->get_var('SELECT CONNECTION_ID()') !== $session) { return 503; }
            return $message;
        } finally {
            if ($started) { $db->query('ROLLBACK'); }
            $keys->release();
            $db->suppress_errors($old);
        }
    }
}
