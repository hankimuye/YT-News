<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

require_once __DIR__ . '/class-newsletter-languages.php';

/** Adapt the exact personalised copy to the existing mailers without creating a test artifact. */
final readonly class NewsletterEnvelope implements \JsonSerializable
{
    public array $profile;
    public string $html;
    public string $text;

    public function __construct(#[\SensitiveParameter] NewsletterMessage $message)
    {
        $this->profile = ['sender'=>$message->sender, 'from'=>$message->from,
            'reply'=>$message->reply, 'subject'=>$message->subject];
        $this->html = $message->html;
        $this->text = $message->text;
    }

    public function __debugInfo(): array { return []; }
    public function jsonSerialize(): mixed { return null; }
    public function __serialize(): array { throw new \LogicException('Private newsletters cannot be stored.'); }
}

/** One reviewed envelope. Tests, subscription confirmations and newsletters have separate approvals. */
final readonly class WordPressTrial
{
    public const ACTION = 'yt_news_wordpress_trial';
    private const LIFETIME = 900;

    private function __construct(
        public EmailArtifact|OptInMail|NewsletterEnvelope $mail, public string $to, public string $request,
        public string $path, public string $method,
        public string $transport = '', private ?\Closure $confirm = null
    ) {}

    /** Recheck a newsletter or automatic form permit after the mailer's last setup hook. */
    public function maySubmit(): bool
    {
        return $this->confirm ? ($this->confirm)() : !($this->mail instanceof NewsletterEnvelope);
    }

    private static function trialSource(array $fields): array
    {
        if (isset($fields['campaign'])) {
            return ['campaign', $fields['campaign'], $fields['campaign_digest'], http_build_query(CampaignAdmin::cursor($fields))];
        }
        return isset($fields['draft'])
            ? ['draft', $fields['draft'], $fields['draft_revision'], $fields['draft_digest']] : ['sample'];
    }

    private static function signature(array $fields, string $step, string $binding = ''): string
    {
        return implode('|', [self::ACTION, get_current_blog_id(), get_current_user_id(), $step,
            $fields['request'], $fields['revision'], $fields['issued'], $binding,
            ...self::trialSource($fields)]);
    }

    private static function start(array $fields, string $step, string $binding = ''): void
    {
        $id = match ($step) {
            'review'=>'yt-news-wordpress-trial', 'download'=>'yt-news-review-download', 'confirm'=>'yt-news-wordpress-confirm',
        };
        echo '<form method="post" autocomplete="off" id="' . $id . '" action="' . esc_url(admin_url('admin-post.php')) . '">';
        foreach (['action'=>self::ACTION, 'step'=>$step] + $fields as $key=>$value) {
            echo '<input type="hidden" name="' . esc_attr($key) . '" value="' . NewsletterPreview::literal((string)$value) . '">';
        }
        // The two forms on the review page have distinct signatures and no shared DOM id.
        echo '<input type="hidden" name="_wpnonce" value="'
            . esc_attr(wp_create_nonce(self::signature($fields, $step, $binding))) . '">';
    }

    /** Identify the source of a registered callback without running it or autoloading a class. */
    private static function source(mixed $callback): string
    {
        try {
            if (is_string($callback) && str_contains($callback, '::')) {
                $callback = explode('::', $callback, 2);
            }
            if (is_object($callback) && !($callback instanceof \Closure)) {
                $callback = [$callback, '__invoke'];
            }
            if (is_array($callback)) {
                [$target, $method] = $callback;
                if (!is_object($target) && !(is_string($target) && class_exists($target, false))) { return ''; }
                $reflection = new \ReflectionMethod($target, $method);
            } else {
                $reflection = new \ReflectionFunction($callback);
            }
            $path = str_replace('\\', '/', (string)$reflection->getFileName());
            foreach ([WP_PLUGIN_DIR=>__('Plugin', 'yt-news'), WPMU_PLUGIN_DIR=>__('Must-use plugin', 'yt-news'),
                WP_CONTENT_DIR . '/themes'=>__('Theme', 'yt-news')] as $dir=>$label) {
                $base = rtrim(str_replace('\\', '/', $dir), '/') . '/';
                if (!str_starts_with($path, $base)) { continue; }
                $slug = explode('/', substr($path, strlen($base)), 2)[0];
                return preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9._-]{0,63}\z/', $slug) ? $label . ' ' . $slug : '';
            }
            if (str_starts_with($path, str_replace('\\', '/', ABSPATH) . WPINC . '/')) {
                return __('WordPress core', 'yt-news');
            }
        } catch (\Throwable) {
            // Report the hook alone if its source cannot be identified.
        }
        return '';
    }

    private static function mailCheck(string $reason): string
    {
        global $wp_filter;
        [$type, $detail] = array_pad(explode(':', $reason, 2), 2, '');
        if ($type === 'hook') {
            $message = $detail === 'pre_wp_mail'
                ? __('A plugin can take over delivery before YT News verifies the recipient (pre_wp_mail). Only the preview is available.', 'yt-news')
                : sprintf(__('YT News pauses this test when the %s hook is in use.', 'yt-news'), $detail);
            foreach ($wp_filter[$detail]->callbacks ?? [] as $group) {
                foreach ($group as $entry) {
                    $callback = $entry['function'] ?? null;
                    if ($detail === 'wp_mail' && $callback === 'wp_staticize_emoji_for_email') { continue; }
                    $source = self::source($callback);
                    return $message . ($source === '' ? '' : ' (' . $source . ')');
                }
            }
            return $message;
        }
        if ($type === 'replaced') {
            $source = self::source('wp_mail');
            return __('A custom function replaces WordPress wp_mail().', 'yt-news') . ($source === '' ? '' : ' (' . $source . ')');
        }
        return match ($type) {
            'custommailer' => __('A plugin has replaced the WordPress mailer. YT News cannot verify delivery or override a mail hold.', 'yt-news'),
            'paused' => __('WP Mail SMTP has paused outgoing email. YT News respects that setting.', 'yt-news'),
            'queue' => __('WP Mail SMTP queues messages. This one-time test requires immediate sending.', 'yt-news'),
            'provider' => __('This test supports the Other SMTP mailer in WP Mail SMTP. The selected mailer is unsupported.', 'yt-news'),
            'tls' => __('This test requires a single SMTP host and TLS or SSL in WP Mail SMTP.', 'yt-news'),
            'identity' => __('Check the sender details enforced by WP Mail SMTP.', 'yt-news'),
            'integration' => __('YT News could not verify the WP Mail SMTP integration.', 'yt-news'),
            'extra' => sprintf(__('An additional callback on %s prevented the WP Mail SMTP test.', 'yt-news'), $detail),
            'dedicated' => __('Save the dedicated SMTP server and login first. An offline test login cannot send email.', 'yt-news'),
            'server' => __('Check the SMTP key, WordPress mail libraries, DNS and secure socket support on this server.', 'yt-news'),
            'php' => __('PHP mail() is unavailable on this server.', 'yt-news'),
            'wordpress' => __('WordPress wp_mail() is unavailable.', 'yt-news'),
            'unreadable' => sprintf(__('WordPress cannot read %s.', 'yt-news'), $detail),
            'class' => sprintf(__('A different copy of the mail class in %s is loaded.', 'yt-news'), $detail),
            'digest' => sprintf(__('YT News could not verify %s.', 'yt-news'), $detail),
            default => __('YT News could not verify the WordPress mail configuration.', 'yt-news'),
        };
    }

    /** Resolve the saved method on every request. No client-supplied transport or credentials. */
    private static function route(array $settings, ?string &$reason = null): ?array
    {
        if ($settings['route'] === 'smtp') {
            $profile = $settings['smtp'];
            $reason = empty($profile['host']) ? 'dedicated' : 'server';
            $path = SmtpMail::path($profile);
            if (!$path) { return null; }
            return ['method'=>'smtp', 'path'=>$path, 'label'=>__('Dedicated SMTP', 'yt-news')
                . ' · ' . $profile['host'] . ':' . $profile['port']];
        }
        if ($settings['route'] !== 'wordpress') { return null; }
        if (SiteSmtp::active()) {
            $profile = SiteSmtp::profile($reason);
            if (!$profile) { return null; }
            return ['method'=>'plugin', 'label'=>'WP Mail SMTP · ' . $profile['host'] . ':' . $profile['port']] + $profile;
        }
        $path = WordPressMail::nativePath($reason);
        return $path ? ['method'=>'wordpress', 'path'=>$path, 'label'=>__('WordPress mail', 'yt-news')] : null;
    }

    /** Resolve the forced identity before displaying a confirmation offer. No mailbox or link reaches mail hooks. */
    public static function confirmationRoute(array $settings, string $sender, string $from): ?array
    {
        $route = self::route($settings);
        if (!$route) { return null; }
        $method = $route['method'];
        $path = $transport = $route['path'];
        $label = $route['label'];
        if (!empty($route['lockName'])) { $sender = $route['sender']; }
        if (!empty($route['lockFrom'])) { $from = $route['from']; }
        if ($method === 'wordpress') {
            $effective = WordPressTrialMailer::inspect($sender, $from, $problem);
            if (!$effective) { return null; }
            $sender = $effective['sender'];
            $from = $effective['from'];
            $label = $effective['label'];
            $transport = $effective['transport'];
        }
        if (!NewsletterProfile::senderName($sender) || !NewsletterProfile::mailAddress($from)) { return null; }
        return compact('method', 'path', 'transport', 'label', 'sender', 'from');
    }

    /** Only the immutable message can supply its recipient, identifier and reviewed transport. */
    public static function sendConfirmation(#[\SensitiveParameter] OptInMail $mail, ?FormsSignup $signup = null,
        array $notice = []): string
    {
        if ($signup !== null && !$signup->permits($mail->to, $notice)) { return 'blocked'; }
        $settings = DeliverySettings::forConfirmation($signup);
        if (!$settings || $settings['revision'] !== $mail->revision) { return 'blocked'; }
        $route = $mail->route;
        $confirm = $signup === null ? null : static fn(): bool => $signup->permits($mail->to, $notice)
            && (DeliverySettings::forConfirmation($signup)['revision'] ?? null) === $mail->revision;
        $trial = new self($mail, $mail->to, $mail->request, $route['path'], $route['method'], $route['transport'], $confirm);
        return self::handoff($trial, $settings);
    }

    /** Each confirmed recipient requires an individual recorded intent and a one-use handoff. */
    public static function sendNewsletter(#[\SensitiveParameter] NewsletterMessage $message, array $route, string $request,
        ?NewsletterDispatch $dispatch = null): string
    {
        global $wpdb;
        try {
            $id = $route['campaign'] ?? null;
            $revision = $route['settings_revision'] ?? null;
            if (!is_string($id) || !Campaigns::validId($id)
                || !($dispatch ? $dispatch->permits($id) : NewsletterSingle::allowed())
                || !Campaigns::validId($request) || !CampaignAudiencePlan::hex($revision)) { return 'blocked'; }

            // The mailing's saved method is authoritative even if the default for new mailings has changed.
            $campaign = (new Campaigns($wpdb, new Foundation($wpdb)))->find($id, $dispatch);
            $settings = $campaign ? DeliverySettings::forCampaign($campaign, $dispatch) : null;
            if (!$settings || !hash_equals($revision, $settings['revision'])
                || !DeliverySettings::approvalMatches($campaign, $revision, false, $dispatch)) { return 'blocked'; }
            $profile = $campaign['artifact']->profile;
            $current = self::confirmationRoute($settings, $profile['sender'], $profile['from']);
            if (!$current || $message->sender !== $current['sender'] || $message->from !== $current['from']
                || $message->subject !== $profile['subject'] || $message->reply !== $profile['reply']
                || !NewsletterProfile::mailAddress($message->to) || Subscribers::canonical($message->to) !== $message->to) {
                return 'blocked';
            }
            foreach (['method', 'path', 'transport', 'sender', 'from'] as $field) {
                if (($route[$field] ?? null) !== $current[$field]) { return 'blocked'; }
            }
            $confirm = NewsletterSingle::authorization($message, $route, $request);
            if (!$confirm) { return 'blocked'; }
            $trial = new self(new NewsletterEnvelope($message), $message->to, $request,
                $current['path'], $current['method'], $current['transport'], $confirm);
        } catch (\Throwable) {
            return 'blocked';
        }
        try {
            return self::handoff($trial, $settings, $dispatch !== null);
        } catch (\Throwable) {
            return 'uncertain';
        }
    }

    private static function handoff(#[\SensitiveParameter] self $trial, #[\SensitiveParameter] array $settings,
        bool $scheduled = false): string
    {
        if ($trial->method === 'smtp') {
            if (!$trial->maySubmit()) { return 'blocked'; }
            $reply = SmtpCredentials::submit($trial, $settings['smtp']);
            return match ($reply['status']) {
                'accepted' => $reply['stage'] === 'final' ? 'accepted' : 'uncertain',
                'blocked' => 'blocked',
                // Only a complete negative SMTP reply proves that the relay did not accept this copy.
                'transient' => !$scheduled ? 'rejected'
                    : (in_array($reply['stage'] ?? null, ['sender','recipient','data','final'], true)
                        ? 'transient' : 'uncertain'),
                'permanent' => 'rejected',
                default => 'uncertain',
            };
        }
        return match (WordPressMail::single($trial)) {
            'test_accepted' => 'accepted', 'test_failed' => 'blocked', default => 'uncertain',
        };
    }

    /** Summarize what can be reviewed without exposing an account or probing a server. */
    private static function statusHint(string $method, ?array $route, string $reason, array $smtp): string
    {
        if (!$route) {
            if ($method === 'wordpress') { return self::mailCheck($reason); }
            if (!$smtp) {
                return SmtpCredentials::available()
                    ? __('No separate login saved. You can leave this empty if WordPress handles your email.', 'yt-news')
                    : __('A separate login requires a server key. WordPress mail works without this key.', 'yt-news');
            }
            return match (SmtpCredentials::state($smtp)) {
                'rotate' => __('Choose Protect login with new key before testing this account.', 'yt-news'),
                'locked' => __('The saved login cannot be opened. Restore its key, replace the login or remove it.', 'yt-news'),
                default => self::mailCheck($reason),
            };
        }
        if ($method === 'smtp') {
            return __('The test uses the separate login saved in YT News.', 'yt-news');
        }
        if ($route['method'] === 'plugin') {
            return match (true) {
                $route['lockName'] && $route['lockFrom'] => __('WP Mail SMTP sets the sender name and address.', 'yt-news'),
                $route['lockName'] => __('WP Mail SMTP sets the sender name.', 'yt-news'),
                $route['lockFrom'] => __('WP Mail SMTP sets the sender address.', 'yt-news'),
                default => __('WP Mail SMTP lets you choose the sender name and address.', 'yt-news'),
            };
        }
        return has_filter('phpmailer_init') || has_filter('wp_mail_from') || has_filter('wp_mail_from_name')
            ? __('Mail plugins can change the sender or method. Check both during review.', 'yt-news')
            : __('The test uses your site’s WordPress mail settings.', 'yt-news');
    }

    private static function statusRow(string $method, bool $selected, bool $available, string $hint): void
    {
        $name = $method === 'wordpress' ? __('WordPress mail', 'yt-news') : __('Dedicated SMTP', 'yt-news');
        echo '<div class="ytn-mail-method" data-method="' . esc_attr($method) . '" data-default="' . ($selected ? 'yes' : 'no')
            . '" data-status="' . ($available ? 'available' : 'blocked') . '">';
        if ($selected) { echo '<small>' . esc_html__('Saved default', 'yt-news') . '</small>'; }
        echo '<div class="ytn-mail-heading"><strong>' . esc_html($name) . '</strong><span>'
            . esc_html($available ? __('Test form available', 'yt-news') : __('Test unavailable', 'yt-news')) . '</span></div>'
            . '<p' . ($selected && !$available ? ' id="yt-news-mail-check"' : '') . '>' . esc_html($hint) . '</p></div>';
    }

    /** The alternative is informational only. Only the original saved route can create the form. */
    private static function mailStatus(array $settings, ?array $route, string $reason): void
    {
        $method = $settings['route'];
        if (!in_array($method, ['wordpress', 'smtp'], true)) {
            echo '<p id="yt-news-mail-check">' . esc_html__('Save a default delivery method before testing.', 'yt-news') . '</p>';
            return;
        }
        $other = $method === 'wordpress' ? 'smtp' : 'wordpress';
        $alternate = self::route(['route'=>$other, 'smtp'=>$settings['smtp']], $otherReason);
        echo '<div id="yt-news-mail-status">';
        self::statusRow($method, true, $route !== null, self::statusHint($method, $route, $reason, $settings['smtp']));
        echo '<details id="yt-news-other-method"><summary>'
            . esc_html($other === 'smtp' ? __('Dedicated SMTP status', 'yt-news') : __('WordPress mail status', 'yt-news'))
            . '</summary>';
        self::statusRow($other, false, $alternate !== null, self::statusHint($other, $alternate, $otherReason ?? '', $settings['smtp']));
        echo '</details><p class="description">'
            . esc_html__('This check makes no connection and sends no email.', 'yt-news') . '</p></div>';
    }

    public static function form(array $settings, ?EmailArtifact $preview = null, array $cursor = []): void
    {
        if (!Access::can(Access::TEST) || !in_array('administrator', wp_get_current_user()->roles, true)) { return; }
        $smtp = $settings['route'] === 'smtp';
        $route = self::route($settings, $reason);
        $title = $smtp ? __('One-time SMTP email test', 'yt-news') : __('One-time WordPress email test', 'yt-news');
        if (!$smtp && SiteSmtp::active()) { $title .= ' · WP Mail SMTP'; }
        $savedSender = $preview && NewsletterProfile::mailAddress($preview->profile['from']);
        $source = [];
        if (isset($settings['campaign'])) {
            if (!$preview || !Campaigns::canPrepare()) { return; }
            $source = ['campaign'=>$settings['campaign'], 'campaign_digest'=>$preview->digest] + $cursor;
            echo '<details id="yt-news-wordpress-trial-panel" style="max-width:760px;margin:12px 0;overflow-wrap:anywhere">'
                . '<summary style="cursor:pointer"><strong>' . esc_html__('Send a test of this mailing', 'yt-news') . '</strong></summary>'
                . '<p id="yt-news-trial-help">' . esc_html__('Use one inbox you control. The test uses the saved copy and its mail method. Later edits, recipient selections and the queue are unaffected.', 'yt-news') . '</p>';
        } elseif ($preview) {
            $source = ['draft'=>$preview->draft, 'draft_revision'=>$preview->revision, 'draft_digest'=>$preview->digest];
            echo '<details class="yt-paper" id="yt-news-wordpress-trial-panel"><summary>'
                . esc_html__('Send a test of this draft', 'yt-news') . '</summary><p id="yt-news-trial-help">'
                . esc_html__('Use one inbox you control. Your draft stays unchanged.', 'yt-news') . '</p>';
        } else {
            self::mailStatus($settings, $route, $reason ?? '');
            if (!$route) { return; }
            echo '<details id="yt-news-wordpress-trial-panel"><summary style="cursor:pointer"><strong>'
                . esc_html($title) . '</strong></summary><p>'
                . esc_html__('This test uses the garden sample. To test your own newsletter, open Preview email in Drafts.', 'yt-news') . '</p>';
        }
        if ($preview) {
            echo '<p>' . ($savedSender
                ? esc_html__('The test keeps the saved reply address and footer contact even if the sender changes.', 'yt-news')
                : esc_html__('For this test, the sender also receives replies and replaces the .invalid footer contact.', 'yt-news')) . '</p>';
            echo '<p>' . ($route ? '<strong>' . esc_html($route['label']) . '</strong> · ' : '')
                . '<a href="' . esc_url(admin_url('admin.php?page=yt-news-settings#yt-news-delivery-settings')) . '">'
                . esc_html__('Email delivery settings', 'yt-news') . '</a></p>';
        }
        if (!$route) {
            echo '<p id="yt-news-mail-check" style="overflow-wrap:anywhere"><strong>' . esc_html__('Mail check', 'yt-news')
                . '</strong><br>' . esc_html(self::mailCheck($reason ?? '')) . '</p>';
            if (!$smtp) {
                echo '<p>' . esc_html__('You can still download a preview. Leave your mail settings unchanged while troubleshooting.', 'yt-news') . '</p>';
            }
            echo '</details>';
            return;
        }
        if (!$preview) {
            echo '<p style="overflow-wrap:anywhere"><strong>' . esc_html($route['label']) . '</strong></p>';
        }
        if ($route['method'] === 'plugin') {
            echo '<p>' . esc_html__('WP Mail SMTP uses its saved connection. Sender fields enforced by that plugin are read-only here.', 'yt-news') . '</p>';
        }
        if ($route['method'] === 'wordpress' && (has_filter('phpmailer_init') || has_filter('wp_mail_from') || has_filter('wp_mail_from_name'))) {
            echo '<p>' . esc_html__('Review shows the delivery method and sender your mail plugins select. Check both before you approve.', 'yt-news') . '</p>';
        }
        if (!$smtp) {
            echo '<p class="description">' . esc_html__('Mail logging plugins may store the recipient and a copy of the test message.', 'yt-news') . '</p>';
        }
        if (!$preview) {
            echo '<p id="yt-news-trial-help">' . esc_html__('Use an authorized sender and one inbox you control. Review the details before sending. No one is subscribed and delivery to lists stays disabled.', 'yt-news') . '</p>';
        }
        self::start($source + ['revision'=>$settings['revision'], 'request'=>wp_generate_uuid4(), 'issued'=>time()], 'review');
        $sender = ($route['sender'] ?? '') ?: 'YT News';
        if ($preview && empty($route['lockName'])) { $sender = $preview->profile['sender']; }
        $from = $savedSender && empty($route['lockFrom']) ? $preview->profile['from'] : ($route['from'] ?? '');
        foreach ([
            'sender'=>[__('Sender name', 'yt-news'), $sender, $route['lockName'] ?? false],
            'from'=>[__('Sender email', 'yt-news'), $from, $route['lockFrom'] ?? false],
            'mailbox'=>[__('Test recipient', 'yt-news'), '', false],
        ] as $key=>[$label,$value,$locked]) {
            $id = 'yt-news-trial-' . $key;
            echo '<p><label for="' . $id . '">' . esc_html($label) . '</label><br>'
                . '<input class="regular-text" style="max-width:100%" required id="' . $id . '" name="' . $key . '"'
                . ($key === 'sender' ? ' type="text" maxlength="100"' : ' type="email" maxlength="254" autocapitalize="none"')
                . ' value="' . NewsletterPreview::literal($value) . '"' . ($locked ? ' readonly' : '')
                . ' autocomplete="off" spellcheck="false" aria-describedby="yt-news-trial-help"></p>';
        }
        echo '<p><button class="button" type="submit">' . esc_html__('Review test email', 'yt-news') . '</button></p></form>';
        if ($preview) {
            echo '<p class="description">' . esc_html__('The test form is valid for 15 minutes. Each new test uses one rehearsal slot. The site allows up to 5 tests per minute and 50 per hour.', 'yt-news') . '</p>';
        }
        echo '</details>';
    }

    /** The review is a private standalone POST response, outside the WordPress admin shell. */
    private static function reviewStyles(): void
    {
        echo <<<'CSS'
<style>
*{box-sizing:border-box}
body{margin:0;background:#f0f0f1;color:#1d2327;font:16px/1.5 system-ui,sans-serif}
main{max-width:740px;margin:3vh auto;background:white;border:1px solid #c3c4c7;border-radius:6px;padding:clamp(16px,4vw,32px);overflow-wrap:anywhere}
h1{font-size:1.55rem;line-height:1.25;margin:0}
p{margin:.65rem 0}
.source,.hint,dt{color:#50575e;font-size:.9rem}
.warning{padding:10px 14px;background:#fcf9e8;border-inline-start:4px solid #dba617}
dl{display:grid;grid-template-columns:minmax(8rem,29%) minmax(0,1fr);gap:.35rem 1rem;margin:1rem 0;padding:1rem 0;border-block:1px solid #dcdcde}
dt{align-self:baseline}
dd{margin:0;align-self:baseline}
dd:first-of-type,dd:nth-of-type(2){font-weight:600}
fieldset{position:relative;min-inline-size:0;margin:0;padding:0;border:0}
fieldset input,legend{position:absolute;width:1px;height:1px;opacity:0;margin:0;padding:0;inset-inline-start:0}
fieldset label{display:inline-block;cursor:pointer;border-bottom:3px solid transparent;padding:10px 16px;color:#135e96;font-weight:600}
fieldset input:checked+label{border-color:#2271b1;color:#1d2327}
fieldset input:focus-visible+label,:is(a,button,iframe,div[tabindex],form input):focus-visible{outline:2px solid #2271b1;outline-offset:2px}
iframe,#yt-news-review-text{width:100%;height:clamp(280px,54vh,560px);border:1px solid #c3c4c7;border-radius:3px;display:block}
#yt-news-review-text{white-space:pre-wrap;overflow:auto;padding:16px}
#yt-news-review-format-html:checked~#yt-news-review-text,#yt-news-review-format-text:checked~iframe{display:none}
form{margin-top:1.1rem;border-top:1px solid #dcdcde;padding-top:1rem}
form label{display:flex;align-items:flex-start;gap:.7rem;cursor:pointer}
form input{flex:none;margin:3px 0 0;width:19px;height:19px}
footer{display:flex;align-items:center;gap:1rem;flex-wrap:wrap;margin-top:1rem}
button,a{font:inherit;cursor:pointer;min-height:44px;padding:.65rem .85rem;color:#135e96}
button{background:#2271b1;color:white;border:0;border-radius:4px}
button:hover{background:#135e96}
#yt-news-review-download{margin-top:.8rem;border:0;padding:0}
#yt-news-review-download button{color:#135e96;background:white;border:1px solid #2271b1;font-size:.95rem;max-width:100%;overflow-wrap:anywhere}
#yt-news-review-download button:hover{background:#f0f6fc}
#yt-news-review-download p{margin:.5rem 0}
@media(max-width:760px){main{margin:0 auto;border:none;border-radius:0}dl{gap:.35rem .7rem;font-size:.95rem}footer{gap:.35rem}}
@media(max-width:370px){dl{display:block}dt:not(:first-child){margin-top:.5rem}fieldset label{padding-inline:10px}footer a{padding-inline:.4rem}}
@media(forced-colors:active){fieldset input:checked+label{border-color:Highlight}button{border:1px solid ButtonText}}
</style>
CSS;
    }

    /** Show the same temporary copy used in the approval, with no active links or image requests. */
    private static function formats(EmailArtifact $mail): void
    {
        echo '<fieldset><legend>' . esc_html__('Preview format', 'yt-news') . '</legend>';
        foreach (['html'=>__('HTML', 'yt-news'), 'text'=>__('Plain text', 'yt-news')] as $format=>$name) {
            $id = 'yt-news-review-format-' . $format;
            echo '<input type="radio" name="review_format" id="' . $id . '" value="' . $format . '"'
                . ' aria-controls="yt-news-review-' . $format . '"' . ($format === 'html' ? ' checked' : '') . '>'
                . '<label for="' . $id . '">' . esc_html($name) . '</label>';
        }
        echo '<p class="hint">' . ($mail->images
            ? esc_html__('Links are inactive in this preview. Images are shown as descriptions.', 'yt-news')
            : esc_html__('Links are inactive in this preview.', 'yt-news')) . '</p>'
            . '<iframe id="yt-news-review-html" sandbox="" referrerpolicy="no-referrer" title="'
            . esc_attr__('HTML email preview', 'yt-news') . '" srcdoc="'
            . NewsletterPreview::literal(NewsletterPreview::sandbox($mail, false)) . '"></iframe>'
            . '<div id="yt-news-review-text" role="region" aria-labelledby="yt-news-review-format-text" tabindex="0" lang="'
            . esc_attr(NewsletterLanguages::tag($mail->profile['lang'])) . '" dir="' . esc_attr($mail->profile['dir']) . '">'
            . NewsletterPreview::literal($mail->text) . '</div></fieldset>';
    }

    private static function review(array $fields, EmailArtifact $mail, string $binding, string $label, bool $adjusted): never
    {
        header('Content-Type: text/html; charset=UTF-8');
        header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; frame-ancestors 'none'; base-uri 'none'; form-action 'self'");
        header('X-Frame-Options: DENY');
        $title = esc_html__('Review test email', 'yt-news');
        echo '<!doctype html><html ' . get_language_attributes() . '><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1"><title>' . $title . ' · YT News</title>';
        self::reviewStyles();
        echo '</head><body><main><h1>' . $title . '</h1>';
        $cancel = admin_url('admin.php?page=yt-news-settings#yt-news-delivery-settings');
        if (isset($fields['draft']) || isset($fields['campaign'])) {
            if (isset($fields['campaign'])) {
                $cancel = CampaignAdmin::reviewUrl($fields['campaign'], CampaignAdmin::cursor($fields));
                $source = __('Saved mailing', 'yt-news') . ' #' . substr($fields['campaign'], 0, 8);
            } else {
                $cancel = NewsletterPreview::url($mail->draft);
                $source = __('Saved newsletter', 'yt-news');
            }
            $cancel .= '#yt-news-wordpress-trial-panel';
            echo '<p class="source">' . esc_html($source) . ' · '
                . sprintf(esc_html__('Revision %d', 'yt-news'), $mail->revision) . '</p>';
        }
        $distinct = $mail->profile['reply'] !== $fields['from'] || $mail->profile['contact'] !== $fields['from'];
        echo '<p>' . ($distinct
            ? esc_html__('This test goes to one address. Check the sender, reply address and footer contact before approving.', 'yt-news')
            : esc_html__('This test goes to one address. Replies go to the sender shown in the footer.', 'yt-news')) . '</p>';
        if ($adjusted) {
            echo '<p class="warning"><strong>' . esc_html__('Your WordPress mail settings changed the sender. Check the name and address below before approving.', 'yt-news') . '</strong></p>';
        }
        echo '<dl>';
        foreach ([
            [__('Subject', 'yt-news'), $mail->profile['subject']],
            [__('Test recipient', 'yt-news'), $fields['mailbox']],
            [__('Sender name', 'yt-news'), $fields['sender']],
            [__('Sender email', 'yt-news'), $fields['from']],
            ...($distinct ? [
                [__('Reply to', 'yt-news'), $mail->profile['reply']],
                [__('Footer contact', 'yt-news'), $mail->profile['contact']],
            ] : []),
            [__('Delivery method', 'yt-news'), $label],
            [__('Site', 'yt-news'), site_url('/')],
            [__('Confirm before', 'yt-news'), wp_date('j M Y, H:i:s \U\T\CP', (int)$fields['issued'] + self::LIFETIME, wp_timezone())],
        ] as [$name, $value]) {
            echo '<dt>' . esc_html($name) . '</dt><dd><bdi>' . NewsletterPreview::literal($value) . '</bdi></dd>';
        }
        echo '</dl>';
        foreach ($mail->warnings as $warning) {
            echo '<p class="warning">' . esc_html($warning) . '</p>';
        }
        self::formats($mail);
        echo '<p class="hint">' . esc_html__('In the file and the test email, article links work and your mail app may load images. Unsubscribe links stay inactive.', 'yt-news') . '</p>';
        self::start($fields, 'download', $binding);
        echo '<button type="submit" aria-describedby="yt-news-file-help">'
            . esc_html__('Download test email (.eml)', 'yt-news') . '</button>'
            . '<p class="hint" id="yt-news-file-help">'
            . esc_html__('Downloading sends nothing. Keep the file private because it contains email addresses. The first download uses one test slot. Sending uses another.', 'yt-news')
            . '</p></form>';
        self::start($fields, 'confirm', $binding);
        echo '<label><input type="checkbox" required name="approve" value="1"> '
            . esc_html__('I am authorized to use this sender and recipient. I approve one test email now.', 'yt-news') . '</label>'
            . '<footer><button type="submit">' . esc_html__('Send one test email', 'yt-news') . '</button>'
            . '<a href="' . esc_url($cancel) . '">'
            . esc_html__('Cancel', 'yt-news') . '</a></footer></form></main></body></html>';
        exit;
    }

    private static function denied(): never
    {
        wp_die(esc_html__('Permission denied.', 'yt-news'), '', ['response'=>403]);
        exit;
    }

    /** Include both the original preview and the temporary test copy in the authorization. */
    private static function binding(array $fields, string $method, string $digest): string
    {
        return hash_hmac('sha256', serialize([self::ACTION, get_current_blog_id(), get_current_user_id(),
            site_url('/'), $method, $fields['revision'], $fields['request'], (int)$fields['issued'], self::trialSource($fields), $digest,
            $fields['sender'], $fields['from'], $fields['mailbox'], $fields['mail_path'], $fields['transport']]), wp_salt('nonce'));
    }

    /** Validate the source, effective identity and method for the requested operation. */
    private static function prepare(array $settings, ?array $campaign, string $step): array|string
    {
        global $wpdb;
        $reviewed = $step !== 'review';
        $keys = ['action','step','request','issued','revision','_wpnonce','sender','from','mailbox'];
        if ($reviewed) { array_push($keys, 'mail_path', 'transport'); }
        if ($step === 'confirm') { $keys[] = 'approve'; }
        $draft = array_key_exists('draft', $_POST);
        if ($campaign !== null) {
            $cursor = CampaignAdmin::cursor($_POST);
            if ($draft || $cursor === false || !Campaigns::canPrepare()) { self::denied(); }
            array_push($keys, 'campaign', 'campaign_digest', ...array_keys($cursor));
        } elseif ($draft) {
            array_push($keys, 'draft', 'draft_revision', 'draft_digest');
        }
        $saved = $draft || $campaign !== null;
        if ($saved && $reviewed) { $keys[] = 'trial_digest'; }
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || ($_POST['action'] ?? '') !== self::ACTION
            || !Access::can(Access::TEST)
            || !in_array('administrator', wp_get_current_user()->roles, true)
            || count($_POST) !== count($keys) || array_diff(array_keys($_POST), $keys)
            || count(array_filter($_POST, 'is_string')) !== count($keys)
            || ($step === 'confirm' && $_POST['approve'] !== '1')) { self::denied(); }
        $fields = wp_unslash($_POST);
        $nonce = $fields['_wpnonce'];
        unset($fields['action'], $fields['step'], $fields['_wpnonce'], $fields['approve']);
        if ($draft) {
            foreach (['draft','draft_revision'] as $name) {
                if ((int)$fields[$name] < 1 || (string)(int)$fields[$name] !== $fields[$name]) { self::denied(); }
            }
            if (!NewsletterEditor::allowed() || !CampaignAudiencePlan::hex($fields['draft_digest'])) { self::denied(); }
        }
        if ($campaign !== null && ($fields['campaign'] !== $campaign['id']
            || !CampaignAudiencePlan::hex($fields['campaign_digest']))) { self::denied(); }
        if ($saved && $reviewed && !CampaignAudiencePlan::hex($fields['trial_digest'])) { self::denied(); }
        $issued = (int)$fields['issued'];
        if (!Campaigns::validId($fields['request']) || !CampaignAudiencePlan::hex($fields['revision'])
            || (string)$issued !== $fields['issued']
            || ($reviewed && (!CampaignAudiencePlan::hex($fields['mail_path']) || !CampaignAudiencePlan::hex($fields['transport'])))
            || (!$reviewed && !wp_verify_nonce($nonce, self::signature($fields, $step)))) { self::denied(); }
        if ($settings['revision'] !== $fields['revision']
            || $issued > time() || $issued + self::LIFETIME <= time()) { return 'test_stale'; }
        if (!RestoreGuard::open($wpdb)) { return 'test_trial_blocked'; }
        if (!NewsletterProfile::senderName($fields['sender']) || !NewsletterProfile::mailAddress($fields['from'])
            || !NewsletterProfile::mailAddress($fields['mailbox'])) { return 'test_trial_address'; }
        $route = self::route($settings);
        if (!$route) { return 'test_trial_blocked'; }
        if ((($route['lockName'] ?? false) && $fields['sender'] !== $route['sender'])
            || (($route['lockFrom'] ?? false) && $fields['from'] !== $route['from'])) { return 'test_stale'; }
        if ($saved && $reviewed && !wp_verify_nonce($nonce, self::signature($fields, $step,
            self::binding($fields, $route['method'], $fields['trial_digest'])))) { self::denied(); }
        $preview = null;
        if ($campaign !== null) {
            $preview = $campaign['artifact'];
            if (!hash_equals($fields['campaign_digest'], $preview->digest)) { return 'test_stale'; }
            if (!NewsletterMedia::unchanged($preview->images)) { return 'test_campaign_media'; }
        } elseif ($draft) {
            $record = NewsletterDrafts::find((int)$fields['draft']);
            if (!$record || $record['revision'] !== (int)$fields['draft_revision']) { return 'test_stale'; }
            $preview = NewsletterPreview::current($record)['artifact'];
            if (!$preview || !hash_equals($fields['draft_digest'], $preview->digest)) { return 'test_stale'; }
        }
        $path = $route['path'];
        $adjusted = false;
        if (!$reviewed) {
            $fields['mail_path'] = $fields['transport'] = $path;
            if ($route['method'] === 'wordpress') {
                $configured = WordPressTrialMailer::inspect($fields['sender'], $fields['from'], $problem);
                if (!$configured) { return $problem; }
                if (!NewsletterProfile::mailAddress($configured['from'])) { return 'test_trial_address'; }
                $adjusted = $fields['sender'] !== $configured['sender'] || $fields['from'] !== $configured['from'];
                $fields['sender'] = $configured['sender'];
                $fields['from'] = $configured['from'];
                $fields['transport'] = $configured['transport'];
                $route['label'] = $configured['label'];
            }
        }
        $mail = match (true) {
            $campaign !== null => NewsletterRenderer::campaignTrial($preview, $fields['sender'], $fields['from']),
            $draft => NewsletterRenderer::draftTrial($record, $preview, $fields['sender'], $fields['from']),
            default => NewsletterRenderer::sample($fields['sender'], $fields['from'], true),
        };
        if (!$mail) { return 'test_trial_blocked'; }
        if ($saved) {
            if ($reviewed && !hash_equals($fields['trial_digest'], $mail->digest)) { return 'test_stale'; }
            $fields['trial_digest'] = $mail->digest;
        }
        $binding = self::binding($fields, $route['method'], $mail->digest);
        if (!$reviewed) { self::review($fields, $mail, $binding, $route['label'], $adjusted); }
        if (!$saved && !wp_verify_nonce($nonce, self::signature($fields, $step, $binding))) { self::denied(); }

        if (!hash_equals($fields['mail_path'], $path)) { return 'test_trial_blocked'; }
        $trial = new self($mail, $fields['mailbox'], $fields['request'], $path, $route['method'], $fields['transport']);
        return [$trial, $binding, $issued, $preview];
    }

    private static function expiredFile(): never
    {
        wp_die(esc_html__('This copy is no longer available. Reopen the test form and review the email again to download a new copy.', 'yt-news'),
            '', ['response'=>409, 'back_link'=>true]);
        exit;
    }

    /** Release the attachment only after the receipt transaction has finished. */
    private static function download(WordPressTrial $trial, string $binding, int $issued,
        ?EmailArtifact $preview, ?array $campaign, array $settings): never
    {
        if (!DeliverySettings::trialCurrent($settings)) { self::expiredFile(); }
        $file = DeliveryTest::reviewedFile($trial, $binding, $issued, $preview, $campaign);
        if ($file === 409) { self::expiredFile(); }
        if (is_int($file)) { TestCapture::stop($file); }
        header('Content-Type: message/rfc822');
        header('Content-Disposition: attachment; filename="yt-news-test-preview.eml"');
        header("Content-Security-Policy: sandbox; default-src 'none'; base-uri 'none'; form-action 'none'");
        echo $file;
        exit;
    }

    public static function handle(array $settings, ?array $campaign = null): string
    {
        global $wpdb;
        $step = $_POST['step'] ?? '';
        if (!in_array($step, ['review','download','confirm'], true)) { self::denied(); }
        $prepared = self::prepare($settings, $campaign, $step);
        if (is_string($prepared)) {
            if ($step === 'download') { self::expiredFile(); }
            return $prepared;
        }
        [$trial, $binding, $issued, $preview] = $prepared;
        if ($step === 'download') { self::download($trial, $binding, $issued, $preview, $campaign, $settings); }
        if ($step !== 'confirm') { self::denied(); }
        $draft = $preview !== null && $campaign === null;
        $result = DeliveryTest::once($trial->request, $binding, static function () use ($trial, $issued, $settings, $wpdb, $preview, $draft) {
            if ($draft && !NewsletterEditor::allowed()) { return 'test_failed'; }
            if ($preview && !NewsletterMedia::unchanged($preview->images)) { return 'test_failed'; }
            if ($issued + self::LIFETIME <= time() || !RestoreGuard::open($wpdb)
                || !DeliverySettings::trialCurrent($settings)) { return 'test_failed'; }
            return $trial->method === 'smtp' ? SmtpMail::single($trial, $settings['smtp']) : WordPressMail::single($trial);
        }, $preview, $campaign);
        return $result === 'test_failed' ? 'test_trial_blocked' : $result;
    }
}
