<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/** Prepare a built-in sample or an immutable campaign locally, without a mail connection. */
final class DeliveryTest
{
    public const ACTION = 'yt_news_delivery_test';
    public const CAMPAIGN = 'yt_news_campaign_test';
    public const PREVIEW = 'yt_news_wordpress_preview';

    private static function nonce(string $action, string $revision, string $request, int $issued, string $campaign): string
    {
        if ($campaign !== '') { $action .= '|' . $campaign; }
        return implode('|', [$action, get_current_blog_id(), get_current_user_id(), $revision, $request, $issued]);
    }

    public static function form(array $settings, string $loginState): void
    {
        $route = $settings['route'];
        if (!Access::can(Access::TEST) || !$route || ($route === 'smtp' && $loginState !== 'saved')) { return; }
        $method = $route === 'wordpress' ? __('WordPress mail', 'yt-news') : __('Dedicated SMTP', 'yt-news');
        echo '<hr><details id="yt-news-offline-checks"><summary>' . esc_html__('Offline checks and sample downloads', 'yt-news') . '</summary><h3>' . sprintf(esc_html__('Test the saved method (%s)', 'yt-news'), esc_html($method)) . '</h3>'
            . '<p>' . esc_html__('Check a sample newsletter in HTML and plain text. This local test sends nothing and does not contact a mail server.', 'yt-news') . '</p>';
        self::fields($settings);
        if ($route === 'wordpress') { self::previewForm($settings); }
        echo '</details>';
    }

    private static function previewForm(array $settings): void
    {
        echo '<hr><h3>' . esc_html__('Preview a WordPress email', 'yt-news') . '</h3>'
            . '<p id="yt-news-preview-help">' . esc_html__('Open a sample in your mail app. You can use your own addresses here. The sender email is also the reply address. Nothing is sent or added to your settings or subscriber lists.', 'yt-news') . '</p>';
        self::openForm($settings, self::PREVIEW, 'yt-news-wordpress-preview');
        foreach ([
            'sender'=>[__('Sender name', 'yt-news'), 'YT News'],
            'from'=>[__('Sender email', 'yt-news'), 'news@example.invalid'],
            'mailbox'=>[__('Test recipient', 'yt-news'), 'preview@example.invalid'],
        ] as $field=>[$label, $value]) {
            $id = 'yt-news-preview-' . $field;
            echo '<p><label for="' . $id . '">' . esc_html($label) . '</label><br>'
                . '<input id="' . $id . '" name="' . $field . '" value="' . esc_attr($value) . '"'
                . ($field === 'sender' ? ' type="text" maxlength="100"' : ' type="email" maxlength="254" autocapitalize="none"')
                . ' required class="regular-text" style="max-width:100%" autocomplete="off" spellcheck="false" aria-describedby="yt-news-preview-help"></p>';
        }
        echo '<p><button class="button" type="submit">' . esc_html__('Download preview (.eml)', 'yt-news') . '</button></p>'
            . '<p class="description">' . esc_html__('Keep the file private. Reload Settings to change the sender or recipient after downloading.', 'yt-news') . '</p>'
            . '<p class="description">' . esc_html__('The test form is valid for 15 minutes. Each new test uses one rehearsal slot. The site allows up to 5 tests per minute and 50 per hour.', 'yt-news') . '</p></form>';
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
            . '<summary style="cursor:pointer"><strong>' . esc_html__('Download preview (.eml)', 'yt-news') . '</strong></summary>'
            . '<p>' . esc_html__('Open the saved newsletter in a mail app. The preview uses the saved method without sending email or contacting a mail server.', 'yt-news') . '</p>'
            . '<p>' . esc_html__('Unsubscribe links are inactive. Your mail app may load images, and article links can open websites. Keep the file private.', 'yt-news') . '</p>';
        self::fields($settings);
        echo '</details>';
    }

    private static function openForm(array $settings, string $action, string $id): void
    {
        $campaign = $settings['campaign'] ?? '';
        $revision = $settings['revision'];
        $request = wp_generate_uuid4();
        $issued = time();
        $fields = ['action'=>$action, 'revision'=>$revision, 'request'=>$request, 'issued'=>$issued];
        if ($campaign !== '') { $fields['campaign'] = $campaign; }
        echo '<form id="' . $id . '" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        foreach ($fields as $key=>$value) {
            echo '<input type="hidden" name="' . $key . '" value="' . esc_attr((string)$value) . '">';
        }
        wp_nonce_field(self::nonce($action, $revision, $request, $issued, $campaign), '_wpnonce', false);
    }

    private static function fields(array $settings): void
    {
        $campaign = $settings['campaign'] ?? '';
        self::openForm($settings, $campaign === '' ? self::ACTION : self::CAMPAIGN,
            $campaign === '' ? 'yt-news-delivery-test' : 'yt-news-campaign-test');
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

    /** A web request only prepares the sample. The isolated CLI runner supplies the capture. */
    public static function run(array $settings, ?\Closure $capture = null): string
    {
        if ($capture && (PHP_SAPI !== 'cli' || getenv('YT_NEWS_DISPOSABLE') !== 'yes')) { return 'test_failed'; }
        $sample = self::prepare($settings, null);
        if (is_int($sample)) { return self::failure($sample); }
        ['request'=>$request, 'binding'=>$binding, 'mail'=>$mail, 'mailbox'=>$to, 'issued'=>$issued] = $sample;
        $route = $settings['route'];
        $binding = hash('sha256', $binding . '|' . $route . ($capture ? '|capture' : '|local'));
        $success = 'test_' . $route;
        if (!$capture) {
            $claim = self::transaction(static fn($db, $session) =>
                RehearsalBudget::reserveTest($db, time(), $session, $request, $binding, $success));
            return is_string($claim) ? $claim : ($claim === 200 ? $success : self::failure($claim));
        }
        return self::once($request, $binding, static function () use (
            $capture, $settings, $mail, $to, $request, $issued, $route, $success
        ): string {
            $reply = $capture($settings, $mail, $to, $request, $issued);
            $status = $reply['status'] ?? '';
            if (($route === 'wordpress' && $status === 'captured')
                || ($route === 'smtp' && $status === 'accepted' && ($reply['stage'] ?? '') === 'final')) {
                return $success;
            }
            return in_array($status, ['blocked','transient','permanent'], true) ? 'test_failed' : 'test_uncertain';
        });
    }

    /** Recheck the same saved source under lock for both file and send reservations. */
    private static function reserveReview(string $request, string $binding, ?EmailArtifact $preview,
        ?array $campaign, ?string $initial): int|string
    {
        return self::transaction(static function ($db, $session) use ($request, $binding, $preview, $campaign, $initial) {
            if ($campaign !== null) {
                $store = new Campaigns($db, new Foundation($db));
                if (!$store->lockForTest($campaign)) { return 409; }
            } elseif ($preview) {
                // Fence edits until the receipt commits. File bytes are checked outside this lock.
                if (!Retirement::safe_table($db, $db->posts) || !Retirement::safe_table($db, $db->postmeta)) { return 503; }
                $source = NewsletterDrafts::captureSource($preview->draft);
                if (!$source || $source['revision'] !== $preview->revision) { return 409; }
                $locked = NewsletterRenderer::render($source, $preview->images)['artifact'];
                if (!$locked || !hash_equals($preview->digest, $locked->digest)) { return 409; }
            }
            $receipt = RehearsalBudget::reserveTest($db, time(), $session, $request, $binding, $initial);
            // Files and replayed results never start a mailer call. A refused
            // handoff rolls back the provisional test receipt in this transaction.
            if ($initial === null || $receipt !== 200) { return $receipt; }
            return match (DeliveryBudget::reserve($db, $session)) {
                0 => 200,
                null => 'test_delivery_unavailable',
                default => 'test_delivery_limit',
            };
        });
    }

    /** Download receipts are repeatable and can neither grant nor consume the one-time send. */
    public static function reviewedFile(WordPressTrial $trial, string $binding, int $issued,
        ?EmailArtifact $preview, ?array $campaign): string|int
    {
        // Derive a stable, separate ID for the file. The send request stays out of the attachment.
        $id = hash_hmac('sha256', 'review-file-v1|' . $trial->request, wp_salt('nonce'));
        $request = substr($id, 0, 8) . '-' . substr($id, 8, 4) . '-4' . substr($id, 13, 3)
            . '-8' . substr($id, 17, 3) . '-' . substr($id, 20, 12);
        $wire = TestMessage::reviewed($trial, $request, $issued);
        if ($wire === '') { return 503; }
        $file = hash('sha256', $binding . '|' . hash('sha256', $wire));
        $status = self::reserveReview($request, $file, $preview, $campaign, null);
        return $status === 200 ? $wire : (is_int($status) ? $status : 409);
    }

    /** Commit before calling any mailer. A lost result leaves an irreversible uncertain receipt. */
    public static function once(string $request, string $binding, \Closure $attempt,
        ?EmailArtifact $preview = null, ?array $campaign = null): string
    {
        $claim = self::reserveReview($request, $binding, $preview, $campaign, 'test_uncertain');
        if (is_string($claim)) { return $claim; }
        if ($claim !== 200) { return self::failure($claim); }
        try {
            $result = $attempt();
            if ($result === 'test_uncertain') { return $result; }
            $saved = self::transaction(static fn($db, $session) =>
                RehearsalBudget::finishTest($db, time(), $session, $request, $binding, $result));
            return $saved === 200 ? $result : 'test_uncertain';
        } catch (\Throwable) {
            return 'test_uncertain';
        }
    }

    private static function failure(int $result): string
    {
        return match ($result) {
            409=>'test_stale', 422=>'test_address', 429=>'test_limit', default=>'test_failed',
        };
    }

    /** Return the captured message only after the shared test reservation succeeds. */
    public static function capture(array $settings, EmailArtifact $mail): string|int
    {
        $sample = self::prepare($settings, $mail);
        if (is_int($sample)) { return $sample; }
        $status = self::transaction(static fn($db, $session) =>
            RehearsalBudget::reserveTest($db, time(), $session, $sample['request'], $sample['binding']));
        return $status === 200 ? $sample['wire'] : $status;
    }

    /** A download is repeatable only for the same signed form and exact message bytes. */
    public static function preview(array $settings): string|int
    {
        $input = self::verify($settings, self::PREVIEW);
        if (is_int($input)) { return $input; }
        if ($settings['route'] !== 'wordpress') { return 409; }
        $sender = $_POST['sender'] ?? null;
        $from = $_POST['from'] ?? null;
        if (!is_string($sender) || !NewsletterProfile::previewAddress($from)) { return 422; }
        $sender = wp_unslash($sender);
        if (!NewsletterProfile::senderName($sender)) { return 422; }
        [$request, $issued, $revision, $to] = $input;
        try {
            $wire = TestMessage::wordpressPreview($sender, $from, $to, $request, $issued);
            if ($wire === '') { return 503; }
            $binding = hash_hmac('sha256', implode('|', [self::PREVIEW, get_current_blog_id(),
                get_current_user_id(), $revision, hash('sha256', $wire)]), wp_salt('nonce'));
            $status = self::transaction(static fn($db, $session) =>
                RehearsalBudget::reserveTest($db, time(), $session, $request, $binding));
            return $status === 200 ? $wire : $status;
        } catch (\Throwable) {
            return 503;
        }
    }

    private static function verify(array $settings, string $action): array|int
    {
        $campaign = $settings['campaign'] ?? '';
        $fields = ['action','revision','request','issued','_wpnonce','mailbox'];
        if ($action === self::CAMPAIGN) { $fields[] = 'campaign'; }
        if ($action === self::PREVIEW) { $fields[] = 'sender'; $fields[] = 'from'; }
        $request = $_POST['request'] ?? null;
        $issued = $_POST['issued'] ?? null;
        $revision = $_POST['revision'] ?? null;
        $nonce = $_POST['_wpnonce'] ?? null;
        $mailbox = $_POST['mailbox'] ?? null;
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || ($_POST['action'] ?? null) !== $action
            || ($action === self::CAMPAIGN && ($_POST['campaign'] ?? null) !== $campaign)
            || !Access::can(Access::TEST) || !is_string($request) || !Campaigns::validId($request)
            || !is_string($issued) || !ctype_digit($issued) || (string)(int)$issued !== $issued
            || !CampaignAudiencePlan::hex($revision) || !is_string($nonce)
            || !wp_verify_nonce($nonce, self::nonce($action, $revision, $request, (int)$issued, $campaign))
            || array_diff(array_keys($_POST), $fields)) {
            wp_die(esc_html__('Permission denied.', 'yt-news'), '', ['response'=>403]);
            exit;
        }
        if (!is_string($mailbox) || !($action === self::PREVIEW
            ? NewsletterProfile::previewAddress($mailbox) : TestMessage::validMailbox($mailbox))) { return 422; }
        $age = time() - (int)$issued;
        if ($age < 0 || $age >= 900 || !hash_equals($settings['revision'], $revision)) { return 409; }

        global $wpdb;
        if (!RestoreGuard::open($wpdb)) { return 503; }
        return [$request, (int)$issued, $revision, $mailbox];
    }

    private static function prepare(array $settings, ?EmailArtifact $mail): array|int
    {
        $action = $mail ? self::CAMPAIGN : self::ACTION;
        $input = self::verify($settings, $action);
        if (is_int($input)) { return $input; }
        [$request, $issued, $revision, $mailbox] = $input;
        try {
            $mail ??= NewsletterRenderer::sample();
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
            return ['request'=>$request, 'binding'=>$binding, 'issued'=>(int)$issued,
                'mailbox'=>$mailbox, 'mail'=>$mail, 'wire'=>$wire];
        } catch (\Throwable) {
            return 503;
        }
    }

    /** Keep the site lock only for the receipt transaction, never for a mailer call. */
    private static function transaction(\Closure $write): int|string
    {
        global $wpdb;
        $lock = new SuppressionKeys($wpdb);
        if (!$lock->acquire()) { return 503; }
        $started = false;
        try {
            $session = (string)$wpdb->get_var('SELECT CONNECTION_ID()');
            if (!Retirement::safe_table($wpdb, $wpdb->options) || $wpdb->query('START TRANSACTION') === false) { return 503; }
            $started = true;
            $result = $write($wpdb, $session);
            if ($result !== 200) { return $result; }
            if (!RestoreGuard::open($wpdb) || !$lock->ownsLock($session)
                || $wpdb->query('COMMIT') === false) { return 503; }
            $started = false;
            RehearsalBudget::invalidate();
            return (string)$wpdb->get_var('SELECT CONNECTION_ID()') === $session ? 200 : 503;
        } catch (\Throwable) {
            return 503;
        } finally {
            if ($started) { $wpdb->query('ROLLBACK'); }
            $lock->release();
        }
    }
}
