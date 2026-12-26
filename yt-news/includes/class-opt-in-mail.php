<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/** A fixed transactional message for one approved request. The consent service owns the attempt and token. */
final readonly class OptInMail
{
    private function __construct(
        public string $to, public string $request, public string $revision, public array $route,
        public array $profile, public string $text, public string $html
    ) {}

    private static function endpoint(string $action): ?string
    {
        $base = admin_url('admin-post.php?action=' . $action);
        if (!VisitorContact::same_site_https($base) || !filter_var($base, FILTER_VALIDATE_URL)
            || wp_parse_url($base, PHP_URL_QUERY) !== 'action=' . $action
            || wp_parse_url($base, PHP_URL_FRAGMENT) !== null
            || !str_ends_with((string)wp_parse_url($base, PHP_URL_PATH), '/wp-admin/admin-post.php')) { return null; }
        return $base;
    }

    /** Use a public site identity. The selected mailer may still enforce its configured sender. */
    public static function siteSender(): ?array
    {
        $host = wp_parse_url(site_url('/'), PHP_URL_HOST);
        if (!is_string($host) || $host === '') { return null; }
        $host = strtolower($host);
        $from = 'wordpress@' . (str_starts_with($host, 'www.') ? substr($host, 4) : $host);
        $sender = trim(wp_strip_all_tags(html_entity_decode((string)get_bloginfo('name'), ENT_QUOTES, 'UTF-8')));
        if ($sender === '') { $sender = 'WordPress'; }
        return NewsletterProfile::senderName($sender) && NewsletterProfile::mailAddress($from)
            ? compact('sender', 'from') : null;
    }

    private static function prepare(string $email, string $sender, string $from, array $notice, ?FormsSignup $signup): ?array
    {
        if ($signup !== null && (!$signup->permits($email, $notice) || self::siteSender() !== compact('sender', 'from'))) {
            return null;
        }
        if (Subscribers::canonical($email) !== $email || Subscribers::isTestAddress($email)
            || !filter_var($email, FILTER_VALIDATE_EMAIL) || !NewsletterProfile::senderName($sender)
            || !NewsletterProfile::mailAddress($from) || !ConfirmationMessage::labelsAllowed($notice, $email)
            || !in_array($notice['locale'] ?? null, ['en', 'nl'], true)
            || !is_string($notice['notice'] ?? null) || trim($notice['notice']) === ''
            || !is_int($notice['list'] ?? null) || $notice['list'] < 1
            || !is_int($notice['version'] ?? null) || $notice['version'] < 1) { return null; }

        $base = self::endpoint('yt_news_confirm_subscription');
        $leave = self::endpoint('yt_news_unsubscribe');
        if (!$base || !$leave) { return null; }

        $settings = DeliverySettings::forConfirmation($signup);
        if (!$settings) { return null; }
        $route = WordPressTrial::confirmationRoute($settings, $sender, $from);
        if (!$route) { return null; }
        $revision = $settings['revision'];
        $binding = hash_hmac('sha256', serialize([
            $signup ? 'yt-news-form-opt-in-v1' : 'yt-news-opt-in-v2',
            get_current_blog_id(), get_current_user_id(), $base, $leave, $revision, $route,
            $email, $sender, $from, $notice['list'], $notice['version'], $notice['locale'],
            $notice['title'], $notice['controller'], $notice['notice'],
        ]), wp_salt('nonce'));
        return compact('base', 'leave', 'revision', 'route', 'binding');
    }

    /** Return the effective identity and method only. A review has no token and cannot send. */
    public static function review(string $email, string $sender, string $from, array $notice, ?FormsSignup $signup = null): ?array
    {
        try {
            $plan = self::prepare($email, $sender, $from, $notice, $signup);
            if (!$plan) { return null; }
            $route = $plan['route'];
            return ['binding'=>$plan['binding'], 'method'=>$route['label'],
                'sender'=>$route['sender'], 'from'=>$route['from']];
        } catch (\Throwable) {
            return null;
        }
    }

    /** Recheck the approved route and recipient. Never retry a handoff or expose a provider exception. */
    public static function send(string $email, string $sender, string $from, array $notice, string $binding,
        #[\SensitiveParameter] string $url, string $request, #[\SensitiveParameter] string $unsubscribe,
        ?FormsSignup $signup = null): string
    {
        try {
            if (!Campaigns::validId($request) || strlen($url) > 2048 || strlen($unsubscribe) > 2048) { return 'blocked'; }
            $plan = self::prepare($email, $sender, $from, $notice, $signup);
            if (!$plan || !hash_equals($plan['binding'], $binding) || !str_starts_with($url, $plan['base'] . '#')
                || !str_starts_with($unsubscribe, $plan['leave'] . '#')) { return 'blocked'; }
            $proof = substr($url, strlen($plan['base']) + 1);
            $withdrawal = substr($unsubscribe, strlen($plan['leave']) + 1);
            if (!preg_match('/\A[a-zA-Z0-9_-]{80,384}\z/', $proof)
                || !preg_match('/\A[a-zA-Z0-9_-]{80,256}\z/', $withdrawal) || $proof === $withdrawal) {
                return 'blocked';
            }
            $mail = self::message($plan, $email, $notice, $url, $request, $unsubscribe);
        } catch (\Throwable) {
            return 'blocked';
        }
        try {
            return WordPressTrial::sendConfirmation($mail, $signup, $notice);
        } catch (\Throwable) {
            return 'uncertain';
        }
    }

    /** The notice sets the language independently of the administrator and installed WordPress language packs. */
    private static function message(array $plan, string $email, array $notice,
        #[\SensitiveParameter] string $url, string $request, #[\SensitiveParameter] string $unsubscribe): self
    {
        $lang = $notice['locale'];
        if ($lang === 'nl') {
            $subject = 'Bevestig je aanmelding voor de nieuwsbrief';
            $intro = 'Iemand heeft dit e-mailadres opgegeven voor de volgende nieuwsbrief.';
            $action = 'Aanmelding bekijken';
            $instruction = 'Lees de informatie op de volgende pagina en kies daar of je je wilt aanmelden.';
            $expiry = 'De bevestigingslink is 48 uur geldig.';
            $ignore = 'Heb je dit niet aangevraagd? Negeer dan deze e-mail. Je wordt niet aangemeld.';
            $leave = 'Afmelden voor deze of alle nieuwsbrieven';
        } else {
            $subject = 'Confirm your newsletter subscription';
            $intro = 'Someone requested a subscription to this newsletter.';
            $action = 'Review subscription';
            $instruction = 'Read the details on the next page and choose whether to subscribe.';
            $expiry = 'The confirmation link is valid for 48 hours.';
            $ignore = 'If you did not request this, ignore this email. You will not be subscribed.';
            $leave = 'Unsubscribe from this list or all newsletters';
        }
        $title = $notice['title'];
        $owner = $notice['controller'];
        $text = implode("\r\n", [$intro, '', $title, $owner, '', $instruction, '', $action, $url, '', $expiry, $ignore,
            '', $leave, $unsubscribe, '']);
        $esc = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $html = '<!doctype html><html lang="' . $lang . '"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width,initial-scale=1"><title>' . $subject . '</title></head>'
            . '<body style="margin:0;color:#1d2327;background:#fff;font:16px/1.5 Arial,sans-serif">'
            . '<div style="max-width:540px;margin:0 auto;padding:24px;overflow-wrap:anywhere">'
            . '<p>' . $intro . '</p><h1 style="font-size:22px;margin-bottom:0">' . $esc($title) . '</h1>'
            . '<p style="color:#50575e;margin-top:4px">' . $esc($owner) . '</p><p>' . $instruction . '</p>'
            . '<p><a style="background:#135e96;color:white;display:inline-block;padding:12px 18px;border-radius:4px"'
            . ' href="' . $esc($url) . '">' . $action . '</a></p><p>' . $expiry . '</p>'
            . '<p style="color:#50575e">' . $ignore . '</p>'
            . '<p style="border-top:1px solid #dcdcde;margin-top:24px;padding-top:16px;font-size:15px">'
            . '<a style="color:#135e96;text-decoration:underline" href="' . $esc($unsubscribe) . '">' . $leave
            . '</a></p></div></body></html>';
        $route = $plan['route'];
        return new self($email, $request, $plan['revision'], $route, [
            'sender'=>$route['sender'], 'from'=>$route['from'], 'reply'=>$route['from'], 'subject'=>$subject,
        ], $text, $html);
    }
}
