<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/** Site-local defaults for new drafts. Saving never starts a connection or changes a campaign. */
final class DeliverySettings
{
    private const OPTION = 'yt_news_delivery_v1';
    private const ACTION = 'yt_news_save_delivery';

    public static function register(): void
    {
        add_action('admin_post_' . self::ACTION, [self::class, 'save']);
        add_action('admin_post_' . DeliveryTest::ACTION, [self::class, 'test'], 10, 0);
        add_action('admin_post_' . DeliveryTest::PREVIEW, [self::class, 'preview']);
        add_action('admin_post_' . WordPressTrial::ACTION, [self::class, 'trial']);
    }

    public static function allowed(): bool
    {
        return is_ssl() && !Foundation::retired() && Access::can(Access::SETUP) && Access::can(Access::SECRETS);
    }

    public static function campaignDefault(): string
    {
        $route = get_option(self::OPTION, ['route'=>'wordpress'])['route'] ?? '';
        return in_array($route, ['wordpress','smtp'], true) ? $route : '';
    }

    private static function current(): array
    {
        $value = get_option(self::OPTION, []);
        return [
            'route'=>self::campaignDefault(),
            'smtp'=>is_array($value['smtp'] ?? null) ? $value['smtp'] : [],
            'revision'=>hash('sha256', serialize($value)),
        ];
    }

    /** A manual review needs the administrator's rights. A fresh form admission
     * carries a private, request-scoped permit for one transactional message. */
    public static function forConfirmation(?FormsSignup $signup = null): ?array
    {
        global $wpdb;
        if ($signup !== null) {
            if (!is_ssl() || is_multisite() || Foundation::retired() || !$signup->current()) { return null; }
        } elseif (!self::allowed() || !Access::can(Access::CONSENT) || !Access::can(Access::TEST)
            || !in_array('administrator', wp_get_current_user()->roles, true)) { return null; }
        $settings = self::current();
        return self::committed($settings['revision']) && RestoreGuard::open($wpdb) ? $settings : null;
    }

    /** A campaign keeps its own route. Only an SMTP campaign depends on the saved login. */
    public static function forCampaign(array $campaign,NewsletterWorker|NewsletterDispatch|null $worker=null): ?array
    {
        $route = $campaign['route_intent'];
        $profile = [];
        if ($worker!==null && (!Campaigns::validId($campaign['id']) || !$worker->permits($campaign['id']))) { return null; }
        if ($route === 'smtp') {
            // Cron can inspect only the bound mailing for an operator who still manages this login.
            if ($worker!==null) {
                if (!user_can($worker->operator(),Access::SETUP) || !user_can($worker->operator(),Access::SECRETS)) { return null; }
            } elseif (!self::allowed()) { return null; }
            $profile = self::current()['smtp'];
        }
        return [
            'route'=>$route, 'smtp'=>$profile, 'campaign'=>$campaign['id'],
            'revision'=>hash('sha256', serialize([$campaign['id'], $campaign['artifact_hash'], $route, $profile])),
        ];
    }

    /** Keep the reviewed dedicated SMTP account stable while recording an approval.
     * An unrelated change to the default route for new newsletters is harmless.
     */
    public static function approvalMatches(array $campaign,string $revision,bool $lock,NewsletterWorker|NewsletterDispatch|null $worker=null): bool
    {
        global $wpdb;
        if ($campaign['route_intent']==='wordpress') { return true; }
        $settings=self::forCampaign($campaign,$worker);
        if (!$settings || $settings['route']!=='smtp' || !hash_equals($revision,$settings['revision'])) { return false; }
        $raw=$wpdb->get_var($wpdb->prepare('SELECT option_value FROM %i WHERE option_name=%s'.($lock?' FOR UPDATE':''),
            $wpdb->options,self::OPTION));
        return is_string($raw) && $wpdb->last_error==='' && hash_equals(self::current()['revision'],hash('sha256',$raw));
    }

    private static function nonce(string $operation, string $revision): string
    {
        return implode('|', [self::ACTION, get_current_blog_id(), get_current_user_id(), $operation, $revision]);
    }

    private static function finish(string $result): never
    {
        $url = admin_url('admin.php?page=yt-news-settings');
        wp_safe_redirect(add_query_arg('delivery_result', $result, $url) . '#yt-news-delivery-settings', 303);
        exit;
    }

    private static function noticeKey(): string
    {
        return 'yt_news_delivery_test_' . get_current_user_id();
    }

    public static function test(?\Closure $capture = null): never
    {
        NewsletterPreview::headers();
        if (!self::allowed()) {
            wp_die(esc_html__('Permission denied.', 'yt-news'), '', ['response'=>403]);
            exit;
        }
        $settings = self::current();
        $result = DeliveryTest::run($settings, $capture);
        // A bookmarked result URL cannot establish a successful test.
        set_transient(self::noticeKey(), [$result, $settings['revision']], 60);
        self::finish($result);
    }

    /** Recheck the committed option without a possibly stale WordPress object cache. */
    public static function trialCurrent(array $settings): bool
    {
        if (!self::allowed() || !Access::can(Access::TEST)) { return false; }
        $revision = $settings['revision'];
        if (isset($settings['campaign'])) {
            // A campaign never follows the default for new campaigns. WordPress checks its own path.
            if (!Campaigns::canPrepare()) { return false; }
            if ($settings['route'] === 'wordpress') { return true; }
            $current = self::current();
            if ($settings['route'] !== 'smtp' || $current['smtp'] !== $settings['smtp']) { return false; }
            $revision = $current['revision'];
        }
        return self::committed($revision);
    }

    private static function committed(string $revision): bool
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare('SELECT option_value FROM %i WHERE option_name=%s',
            $wpdb->options, self::OPTION), ARRAY_A);
        return $wpdb->last_error === '' && hash_equals($revision, hash('sha256', $row['option_value'] ?? serialize([])));
    }

    public static function trial(): never
    {
        NewsletterPreview::headers();
        if (!self::allowed()) {
            wp_die(esc_html__('Permission denied.', 'yt-news'), '', ['response'=>403]);
            exit;
        }
        if (array_key_exists('campaign', $_POST)) {
            self::submitCampaign();
        }
        $settings = self::current();
        $result = WordPressTrial::handle($settings);
        if (isset($_POST['draft'])) {
            // The handler validates a positive ID. Never copy addresses or form values into a return URL.
            $id = (int)$_POST['draft'];
            $missing = $result === 'test_stale' && !NewsletterDrafts::find($id);
            set_transient(self::noticeKey(), [$result, $settings['revision'], $missing ? 'missing' : $id], 60);
            $url = add_query_arg('delivery_result', $result, $missing ? NewsletterAdmin::url() : NewsletterPreview::url($id));
            wp_safe_redirect($url . '#yt-news-delivery-result', 303);
            exit;
        }
        set_transient(self::noticeKey(), [$result, $settings['revision']], 60);
        self::finish($result);
    }

    private static function submitCampaign(): never
    {
        global $wpdb;
        $id = $_POST['campaign'];
        $cursor = CampaignAdmin::cursor($_POST);
        if (!is_string($id) || !Campaigns::validId($id) || $cursor === false || !Campaigns::canPrepare()
            || !Access::can(Access::TEST) || !in_array('administrator', wp_get_current_user()->roles, true)) {
            wp_die(esc_html__('Permission denied.', 'yt-news'), '', ['response'=>403]);
            exit;
        }
        $campaign = (new Campaigns($wpdb, new Foundation($wpdb)))->find($id);
        if (!$campaign || !($settings = self::forCampaign($campaign))) {
            wp_die(esc_html__('Mailing unavailable.', 'yt-news'), '', ['response'=>403, 'back_link'=>true]);
            exit;
        }
        $result = WordPressTrial::handle($settings, $campaign);
        set_transient(self::noticeKey(), [$result, $settings['revision'], $id], 60);
        $url = add_query_arg('delivery_result', $result, CampaignAdmin::reviewUrl($id, $cursor));
        wp_safe_redirect($url . '#yt-news-delivery-result', 303);
        exit;
    }

    public static function preview(): never
    {
        NewsletterPreview::headers();
        if (!self::allowed()) {
            wp_die(esc_html__('Permission denied.', 'yt-news'), '', ['response'=>403]);
            exit;
        }
        $result = DeliveryTest::preview(self::current());
        if (is_int($result)) {
            if (!in_array($result, [409, 422], true)) { TestCapture::stop($result); }
            $message = $result === 409
                ? __('Reload Settings to start a new WordPress email preview.', 'yt-news')
                : __('Enter a plain sender name, one sender email and one recipient email. Use a single address in each email field.', 'yt-news');
            wp_die(esc_html($message), '', ['response'=>$result, 'back_link'=>true]);
            exit;
        }
        header('Content-Type: message/rfc822');
        header('Content-Disposition: attachment; filename="yt-news-wordpress-preview.eml"');
        header("Content-Security-Policy: sandbox; default-src 'none'; base-uri 'none'; form-action 'none'");
        echo $result;
        exit;
    }

    public static function save(): never
    {
        global $wpdb;
        NewsletterPreview::headers();
        $operation = $_POST['operation'] ?? null;
        $revision = $_POST['revision'] ?? null;
        $nonce = $_POST['_wpnonce'] ?? null;
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || ($_POST['action'] ?? null) !== self::ACTION
            || !self::allowed() || !in_array($operation, ['save','remove','rotate'], true)
            || !CampaignAudiencePlan::hex($revision) || !is_string($nonce)
            || !wp_verify_nonce($nonce, self::nonce($operation, $revision))) {
            wp_die(esc_html__('Permission denied.', 'yt-news'), '', ['response'=>403]);
            exit;
        }
        $fields = ['action','operation','revision','_wpnonce'];
        if ($operation === 'save') { $fields = array_merge($fields, ['route','host','port','username','password']); }
        if (array_diff(array_keys($_POST), $fields) || count(array_filter($_POST, 'is_string')) !== count($_POST)) {
            self::finish('invalid');
        }
        if (!RestoreGuard::open($wpdb)) { self::finish('unavailable'); }
        $current = self::current();
        if (!hash_equals($current['revision'], $revision)) { self::finish('stale'); }

        $profile = $current['smtp'];
        $route = $current['route'];
        if ($operation === 'remove') {
            if (!$profile) { self::finish('stale'); }
            $profile = [];
            $route = 'wordpress';
            $result = 'removed';
        } elseif ($operation === 'rotate') {
            $profile = SmtpCredentials::rotate($profile);
            if (!$profile) { self::finish('unavailable'); }
            $result = 'rotated';
        } else {
            $route = $_POST['route'] ?? '';
            $port = $_POST['port'] ?? '';
            $host = strtolower(trim(wp_unslash($_POST['host'] ?? ''), " \t"));
            $username = wp_unslash($_POST['username'] ?? '');
            $password = wp_unslash($_POST['password'] ?? '');
            // Hostless logins from the offline build can never be reused against a real server.
            if (!in_array($route, ['wordpress','smtp'], true) || !in_array($port, ['587','465'], true)
                || ($host !== '' && !SmtpMail::validHost($host))
                || ($host === '' && (array_key_exists('host', $profile) || ($profile['version'] ?? 1) !== 1))) {
                self::finish('invalid');
            }
            if ($username !== '' || $password !== '') {
                if (!SmtpCredentials::available()) { self::finish('unavailable'); }
                $profile = SmtpCredentials::seal((int)$port, $username, $password, $host === '' ? SmtpMail::HOST : $host);
                if (!$profile) { self::finish('invalid'); }
            } elseif ($host !== ($profile['host'] ?? '') || ($profile && (int)$port !== ($profile['port'] ?? null))) {
                self::finish('invalid');
            }
            if ($route === 'smtp' && SmtpCredentials::state($profile) !== 'saved') {
                self::finish($profile ? 'unavailable' : 'invalid');
            }
            $result = 'saved';
        }

        // A single option write replaces the selection and encrypted login together.
        $next = ['route'=>$route, 'smtp'=>$profile, 'revision'=>wp_generate_uuid4()];
        if (!update_option(self::OPTION, $next, false) || get_option(self::OPTION) !== $next) {
            self::finish('unavailable');
        }
        self::finish($result);
    }

    private static function form(string $operation, string $revision): void
    {
        $suffix = $operation === 'save' ? '' : '-' . $operation;
        echo '<form method="post" id="yt-news-delivery' . $suffix . '" action="' . esc_url(admin_url('admin-post.php')) . '">';
        foreach (['action'=>self::ACTION,'operation'=>$operation,'revision'=>$revision] as $name=>$value) {
            echo '<input type="hidden" name="' . $name . '" value="' . esc_attr($value) . '">';
        }
        wp_nonce_field(self::nonce($operation, $revision), '_wpnonce', false);
    }

    public static function missingDraftNotice(): void
    {
        if (($_GET['delivery_result'] ?? '') !== 'test_stale' || !self::allowed() || !Access::can(Access::TEST)
            || get_transient(self::noticeKey()) !== ['test_stale', self::current()['revision'], 'missing']) { return; }
        delete_transient(self::noticeKey());
        echo '<div id="yt-news-delivery-result" class="notice notice-warning inline"><p>'
            . esc_html__('The draft is no longer available. Choose a saved newsletter to start a new review.', 'yt-news')
            . '</p></div>';
    }

    public static function draftTrial(int $id, ?EmailArtifact $mail): void
    {
        global $wpdb;
        if (!self::allowed() || !Access::can(Access::TEST) || !in_array('administrator', wp_get_current_user()->roles, true)
            || !RestoreGuard::open($wpdb)) { return; }
        $current = self::current();
        self::notice($current, $id);
        if ($mail) { WordPressTrial::form($current, $mail); }
    }

    public static function campaignTrial(array $campaign, array $cursor): void
    {
        global $wpdb;
        if (!self::allowed() || !Access::can(Access::TEST) || !in_array('administrator', wp_get_current_user()->roles, true)
            || !RestoreGuard::open($wpdb)) { return; }
        $current = self::forCampaign($campaign);
        if (!$current) { return; }
        self::notice($current, $campaign['id']);
        WordPressTrial::form($current, $campaign['artifact'], $cursor);
    }

    /** A refusal creates no handoff. Recalculate the next opening when the notice is displayed. */
    public static function deliveryNotice(string $code): string
    {
        global $wpdb;
        if ($code === 'delivery_limit' || $code === 'test_delivery_limit') {
            $wait = DeliveryBudget::status($wpdb)['wait'] ?? null;
            if ($wait === 0) {
                return __('YT News reached the sending limit for this site. No email was sent. You can review the email again now.', 'yt-news');
            }
            if ($wait !== null) {
                /* translators: %s is the earliest retry time in the WordPress site time zone. */
                return sprintf(__('YT News reached the sending limit for this site. No email was sent. Try again at %s or later.', 'yt-news'),
                    wp_date('j M Y, H:i:s \U\T\CP', time() + $wait, wp_timezone()));
            }
        }
        return __('YT News could not verify the sending limit for this site. No email was sent. Check the site configuration and database before trying again.', 'yt-news');
    }

    private static function notice(array $current, int|string $source = 0): void
    {
        $result = $_GET['delivery_result'] ?? '';
        if (!is_string($result) || $result === '' || ($source && !str_starts_with($result, 'test_'))) { return; }
        $notices = [
            'test_accepted'=>__('The selected mail service accepted one test email. Check the recipient’s inbox and spam folder to confirm delivery.', 'yt-news'),
            'test_trial_address'=>__('Enter a sender name and two valid email addresses. The preview placeholders cannot receive email.', 'yt-news'),
            'test_trial_setup'=>__('A mail plugin changed the review message or replaced the mailer. YT News could not verify a single recipient. No test email was sent.', 'yt-news'),
            'test_trial_transport'=>__('This test needs standard WordPress mail or a single SMTP server with verified TLS. Check the active mail plugin. No test email was sent.', 'yt-news'),
            'test_trial_blocked'=>$current['route'] === 'wordpress'
                ? __('YT News could not verify the WordPress mail setup, recipient or message. Check the one-time test panel and review the details again. No other method was used.', 'yt-news')
                : __('The test could not be completed. Check the selected delivery method and its settings. YT News did not try another method.', 'yt-news'),
            'test_wordpress'=>__('WordPress mail prepared the HTML and plain text locally. No email was sent.', 'yt-news'),
            'test_smtp'=>__('SMTP login unlocked and both message formats prepared locally. No email was sent. The server login was not tested.', 'yt-news'),
            'test_limit'=>__('The shared test limit has been reached. Wait before trying again.', 'yt-news'),
            'test_campaign_media'=>__('A mailing image changed or is missing. Restore the original image or save a new copy. No test email was sent.', 'yt-news'),
            'test_stale'=>match (true) {
                is_string($source) => __('This test expired or the mailing or its settings changed. Review the saved mailing again.', 'yt-news'),
                $source > 0 => __('This test expired or the draft, images or mail settings changed. Check the latest preview and start a new review.', 'yt-news'),
                default => __('This test form expired or the saved settings changed. Check the settings and run a new test.', 'yt-news'),
            },
            'test_failed'=>__('The local test could not finish. Check the saved method and test storage.', 'yt-news'),
            'test_uncertain'=>__('The test result is uncertain. YT News will not repeat this request.', 'yt-news'),
            'test_address'=>__('Enter one fictional email address ending in @example.invalid.', 'yt-news'),
            'saved'=>__('Delivery settings saved. Saving these settings sends no email.', 'yt-news'),
            'removed'=>__('SMTP login removed. New mailings use WordPress mail by default.', 'yt-news'),
            'rotated'=>__('SMTP login protected with the new key.', 'yt-news'),
            'invalid'=>__('Check the delivery method and SMTP server name. Enter both login fields when setting up SMTP or changing the server or port.', 'yt-news'),
            'stale'=>__('Settings changed in another window. Review the current values and try again.', 'yt-news'),
            'unavailable'=>__('Settings could not be saved. Check the SMTP key and site storage.', 'yt-news'),
        ];
        if (str_starts_with($result, 'test_')) {
            $expected = [$result, $current['revision']];
            if ($source) { $expected[] = $source; }
            if (get_transient(self::noticeKey()) === $expected && Access::can(Access::TEST)) {
                delete_transient(self::noticeKey());
            } else {
                $result = '';
            }
        }
        if (in_array($result, ['test_delivery_limit', 'test_delivery_unavailable'], true)) {
            $notices[$result] = self::deliveryNotice($result);
        }
        if (isset($notices[$result])) {
            $type = in_array($result, ['saved','removed','rotated','test_wordpress','test_smtp','test_accepted'], true) ? 'success' : 'error';
            echo '<div id="yt-news-delivery-result" class="notice notice-' . $type . ' inline"><p>' . esc_html($notices[$result]);
            if ($source && in_array($result, ['test_accepted', 'test_uncertain', 'test_trial_blocked', 'test_limit'], true)) {
                echo ' ';
                EmailTestReports::link();
            }
            echo '</p></div>';
        }
    }

    public static function panel(): void
    {
        global $wpdb;
        if (!self::allowed()) { return; }
        echo '<section id="yt-news-delivery-settings" style="max-width:760px;background:#fff;border:1px solid #dcdcde;border-radius:6px;padding:20px;margin-top:16px">'
            . '<div class="ytn-results-heading"><h2 style="margin:0">' . esc_html__('Email delivery', 'yt-news') . '</h2>';
        if (!RestoreGuard::open($wpdb)) {
            echo '</div><p>' . esc_html__('Delivery settings are locked during a restore hold.', 'yt-news') . '</p></section>';
            return;
        }
        EmailTestReports::link();
        echo '</div>';
        $current = self::current();
        self::notice($current);
        WordPressTrial::form($current);
        $profile = $current['smtp'];
        $state = SmtpCredentials::state($profile);
        $available = SmtpCredentials::available();
        $port = $profile['port'] ?? 587;
        $host = is_string($profile['host'] ?? null) ? $profile['host'] : '';
        self::form('save', $current['revision']);
        echo '<p><label for="yt-news-route"><strong>' . esc_html__('Default delivery method', 'yt-news') . '</strong></label> '
            . '<select id="yt-news-route" name="route"><option value="wordpress"' . selected($current['route'],'wordpress',false) . '>'
            . esc_html__('WordPress mail', 'yt-news') . '</option><option value="smtp"' . selected($current['route'],'smtp',false)
            . '>' . esc_html__('Dedicated SMTP', 'yt-news') . '</option></select></p>'
            . '<p>' . esc_html__('If a compatible plugin already handles your email, choose WordPress mail and leave the separate login fields blank.', 'yt-news') . '</p>'
            . '<p>' . esc_html__('Save changes before testing. Saved mailings keep their original method.', 'yt-news') . '</p>';
        echo '<details' . ($current['route'] === 'smtp' || $profile ? ' open' : '') . '><summary style="cursor:pointer">'
            . esc_html__('SMTP test settings', 'yt-news') . '</summary><p>'
            . esc_html__('Dedicated SMTP uses a separate login and encryption key for YT News.', 'yt-news') . '</p>'
            . '<p><label for="yt-news-smtp-host">' . esc_html__('SMTP server', 'yt-news') . '</label><br>'
            . '<input type="text" class="regular-text" style="max-width:100%" id="yt-news-smtp-host" name="host"'
            . ' value="' . esc_attr($host) . '" maxlength="253" autocapitalize="none" spellcheck="false" autocomplete="off"'
            . ' aria-describedby="yt-news-smtp-host-help"></p>'
            . '<p class="description" id="yt-news-smtp-host-help">'
            . esc_html__('Enter the public hostname without a port. Leave it blank only for local tests with fictional credentials.', 'yt-news') . '</p>'
            . '<p><label for="yt-news-smtp-port">' . esc_html__('Connection', 'yt-news') . '</label> <select id="yt-news-smtp-port" name="port">'
            . '<option value="587"' . selected($port,587,false) . '>STARTTLS (587)</option>'
            . '<option value="465"' . selected($port,465,false) . '>TLS (465)</option></select></p>';
        if (!$available) {
            echo '<p>' . esc_html__('SMTP requires OpenSSL and a separate YT_NEWS_SMTP_KEY in the server configuration. WordPress mail needs no SMTP key.', 'yt-news') . '</p>';
        } else {
            echo '<p><label for="yt-news-smtp-user">' . esc_html__('SMTP username', 'yt-news') . '</label><br>'
                . '<input type="text" class="regular-text" style="max-width:100%" id="yt-news-smtp-user" name="username" maxlength="254" autocomplete="off"></p>'
                . '<p><label for="yt-news-smtp-password">' . esc_html__('SMTP password', 'yt-news') . '</label><br>'
                . '<input type="password" class="regular-text" style="max-width:100%" id="yt-news-smtp-password" name="password" maxlength="1024" autocomplete="new-password"></p>';
        }
        if ($profile) {
            if (($profile['version'] ?? null) === 1 && $host === '') {
                echo '<p><strong>' . esc_html__('This login is for local tests only. To send a test email, enter the SMTP server and both login fields, then save.', 'yt-news') . '</strong></p>';
            }
            $hint = match ($state) {
                'saved'=>__('Leave the username and password blank to keep the saved login. Enter both again if you change the server or port.', 'yt-news'),
                'rotate'=>__('The saved login still uses the previous key. Update its protection below.', 'yt-news'),
                default=>__('The saved login cannot be opened. Restore its key, replace the login or remove it.', 'yt-news'),
            };
            echo '<p class="description">' . esc_html($hint) . '</p>';
        }
        echo '</details>';
        echo '<p><button class="button button-primary">' . esc_html__('Save delivery settings', 'yt-news') . '</button></p>';
        echo '</form>';
        if ($state === 'rotate') {
            self::form('rotate', $current['revision']);
            echo '<p><button class="button">' . esc_html__('Protect login with new key', 'yt-news') . '</button></p>';
            echo '</form>';
        }
        if ($profile) {
            self::form('remove', $current['revision']);
            echo '<button type="submit" class="button-link-delete">'
                . esc_html__('Remove SMTP login and use WordPress mail', 'yt-news') . '</button></form>';
        }
        DeliveryTest::form($current, $state);
        echo '</section>';
    }
}
