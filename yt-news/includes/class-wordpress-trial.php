<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/** One manual WordPress sample. No account, list, campaign or general sending permission is created. */
final readonly class WordPressTrial
{
    public const ACTION = 'yt_news_wordpress_trial';
    private const LIFETIME = 900;

    private function __construct(
        public EmailArtifact $mail, public string $to, public string $request, public string $path
    ) {}

    private static function signature(array $fields, string $step, string $binding = ''): string
    {
        return implode('|', [self::ACTION, get_current_blog_id(), get_current_user_id(), $step,
            $fields['request'], $fields['revision'], $fields['issued'], $binding]);
    }

    private static function start(array $fields, string $step, string $binding = ''): void
    {
        $id = $step === 'review' ? 'yt-news-wordpress-trial' : 'yt-news-wordpress-confirm';
        echo '<form method="post" autocomplete="off" id="' . $id . '" action="' . esc_url(admin_url('admin-post.php')) . '">';
        foreach (['action'=>self::ACTION, 'step'=>$step] + $fields as $key=>$value) {
            echo '<input type="hidden" name="' . esc_attr($key) . '" value="' . esc_attr((string)$value) . '">';
        }
        wp_nonce_field(self::signature($fields, $step, $binding), '_wpnonce', false);
    }

    public static function form(string $revision): void
    {
        if (!Access::can(Access::TEST) || !in_array('administrator', wp_get_current_user()->roles, true)) { return; }
        echo '<hr><details id="yt-news-wordpress-trial-panel"><summary style="cursor:pointer"><strong>'
            . esc_html__('One-time WordPress email test', 'yt-news') . '</strong></summary>';
        if (WordPressMail::nativePath() === null) {
            echo '<p>' . esc_html__('This test needs standard WordPress mail. The current mail setup is unavailable or has been customized. You can still download a preview.', 'yt-news') . '</p></details>';
            return;
        }
        echo '<p id="yt-news-trial-help">' . esc_html__('Use an authorized sender and one mailbox you control. Review the details before sending. This test does not subscribe anyone or enable campaign delivery.', 'yt-news') . '</p>';
        self::start(['revision'=>$revision, 'request'=>wp_generate_uuid4(), 'issued'=>time()], 'review');
        foreach (['sender'=>__('Sender name', 'yt-news'), 'from'=>__('Sender email', 'yt-news'),
            'mailbox'=>__('Test recipient', 'yt-news')] as $key=>$label) {
            $id = 'yt-news-trial-' . $key;
            echo '<p><label for="' . $id . '">' . esc_html($label) . '</label><br>'
                . '<input class="regular-text" style="max-width:100%" required id="' . $id . '" name="' . $key . '"'
                . ($key === 'sender' ? ' type="text" maxlength="100" value="YT News"'
                                    : ' type="email" maxlength="254" autocapitalize="none"')
                . ' autocomplete="off" spellcheck="false" aria-describedby="yt-news-trial-help"></p>';
        }
        echo '<p><button class="button" type="submit">' . esc_html__('Review test email', 'yt-news') . '</button></p></form></details>';
    }

    private static function review(array $fields, EmailArtifact $mail, string $binding): never
    {
        header('Content-Type: text/html; charset=UTF-8');
        header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; frame-ancestors 'none'; base-uri 'none'; form-action 'self'");
        header('X-Frame-Options: DENY');
        $title = esc_html__('Review test email', 'yt-news');
        echo '<!doctype html><html ' . get_language_attributes() . '><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1"><title>' . $title . ' · YT News</title>'
            . '<style>body{margin:0;background:#f0f0f1;color:#1d2327;font:16px/1.5 system-ui,sans-serif}'
            . 'main{max-width:38rem;margin:4vh auto;background:white;border:1px solid #c3c4c7;padding:clamp(16px,5vw,36px);overflow-wrap:anywhere}'
            . 'h1{font-size:1.55rem;margin:0}dt{font-weight:600;margin-top:.7em}dd{margin:0}button,a{color:#135e96}'
            . 'button{background:#135e96;color:white;border:0;border-radius:4px;padding:.7em 1em;font:inherit;cursor:pointer}'
            . 'details{margin:1em 0;white-space:pre-wrap}summary{cursor:pointer}label{display:block;margin:1.3em 0}input{width:18px;height:18px;vertical-align:middle}'
            . 'footer{display:flex;align-items:center;gap:1em;flex-wrap:wrap}</style></head><body><main><h1>' . $title . '</h1>'
            . '<p>' . esc_html__('This will send one real email through WordPress. The sender also receives replies.', 'yt-news') . '</p><dl>';
        foreach ([
            [__('Site', 'yt-news'), site_url('/')],
            [__('Sender name', 'yt-news'), $fields['sender']],
            [__('Sender email', 'yt-news'), $fields['from']],
            [__('Test recipient', 'yt-news'), $fields['mailbox']],
            [__('Subject', 'yt-news'), $mail->profile['subject']],
            [__('Confirm before', 'yt-news'), gmdate('Y-m-d H:i:s', (int)$fields['issued'] + self::LIFETIME) . ' UTC'],
        ] as [$label, $value]) {
            echo '<dt>' . esc_html($label) . '</dt><dd><bdi>' . esc_html($value) . '</bdi></dd>';
        }
        echo '</dl><details><summary>' . esc_html__('Read the plain text', 'yt-news') . '</summary>' . esc_html($mail->text) . '</details>';
        self::start($fields, 'confirm', $binding);
        echo '<label><input type="checkbox" required name="approve" value="1"> '
            . esc_html__('I am authorized to use this sender and recipient. I approve one test email now.', 'yt-news') . '</label>'
            . '<footer><button type="submit">' . esc_html__('Send one test email', 'yt-news') . '</button>'
            . '<a href="' . esc_url(admin_url('admin.php?page=yt-news-settings#yt-news-delivery-settings')) . '">'
            . esc_html__('Cancel', 'yt-news') . '</a></footer></form></main></body></html>';
        exit;
    }

    private static function denied(): never
    {
        wp_die(esc_html__('Permission denied.', 'yt-news'), '', ['response'=>403]);
        exit;
    }

    private static function address(string $address): bool
    {
        return NewsletterProfile::previewAddress($address)
            && !preg_match('/\.(invalid|test|localhost|example|local)\z/i', $address);
    }

    /** The second POST must reproduce the identity, content and native mail path that were reviewed. */
    public static function handle(array $settings): string
    {
        global $wpdb;
        $step = $_POST['step'] ?? '';
        $confirm = $step === 'confirm';
        $keys = ['action','step','request','issued','revision','_wpnonce','sender','from','mailbox'];
        if ($confirm) { $keys[] = 'approve'; }
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || ($_POST['action'] ?? '') !== self::ACTION
            || !in_array($step, ['review','confirm'], true) || !Access::can(Access::TEST)
            || !in_array('administrator', wp_get_current_user()->roles, true)
            || count($_POST) !== count($keys) || array_diff(array_keys($_POST), $keys)
            || count(array_filter($_POST, 'is_string')) !== count($keys)
            || ($confirm && $_POST['approve'] !== '1')) { self::denied(); }
        $fields = wp_unslash($_POST);
        $nonce = $fields['_wpnonce'];
        unset($fields['action'], $fields['step'], $fields['_wpnonce'], $fields['approve']);
        $issued = (int)$fields['issued'];
        if (!Campaigns::validId($fields['request']) || !CampaignAudiencePlan::hex($fields['revision'])
            || (string)$issued !== $fields['issued']
            || (!$confirm && !wp_verify_nonce($nonce, self::signature($fields, $step)))) { self::denied(); }
        if ($settings['route'] !== 'wordpress' || $settings['revision'] !== $fields['revision']
            || $issued > time() || $issued + self::LIFETIME <= time()) { return 'test_stale'; }
        if (!RestoreGuard::open($wpdb)) { return 'test_trial_blocked'; }
        if (!NewsletterProfile::senderName($fields['sender']) || !self::address($fields['from'])
            || !self::address($fields['mailbox'])) { return 'test_trial_address'; }
        $path = WordPressMail::nativePath();
        if (!$path) { return 'test_trial_blocked'; }
        $mail = NewsletterRenderer::sample($fields['sender'], $fields['from'], true);
        if (!$mail) { return 'test_trial_blocked'; }
        $binding = hash_hmac('sha256', serialize([self::ACTION, get_current_blog_id(), get_current_user_id(),
            site_url('/'), 'wordpress', $fields['revision'], $fields['request'], $issued, $mail->digest,
            $fields['mailbox'], $path]), wp_salt('nonce'));
        if (!$confirm) { self::review($fields, $mail, $binding); }
        if (!wp_verify_nonce($nonce, self::signature($fields, $step, $binding))) { self::denied(); }

        $trial = new self($mail, $fields['mailbox'], $fields['request'], $path);
        $result = DeliveryTest::once($trial->request, $binding, static function () use ($trial, $issued, $settings, $wpdb) {
            if ($issued + self::LIFETIME <= time() || !RestoreGuard::open($wpdb)
                || !DeliverySettings::trialCurrent($settings['revision'])) { return 'test_failed'; }
            return WordPressMail::single($trial);
        });
        return $result === 'test_failed' ? 'test_trial_blocked' : $result;
    }
}
