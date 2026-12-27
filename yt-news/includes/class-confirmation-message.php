<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

require_once __DIR__ . '/class-newsletter-languages.php';

/** Offline confirmation for one existing test intent. The caller verifies the sealed link and its site. */
final readonly class ConfirmationMessage
{
    private function __construct(
        private string $mailbox, private string $request, private int $issued, private string $expires,
        public array $profile, public string $text, public string $html
    ) {}

    public static function fresh(int $issued): bool
    {
        $now = time();
        return $issued > 0 && $issued <= $now && $now - $issued < 900;
    }

    /** A private review link must stay with its original recipient and capture request. */
    public function matches(string $to, string $id, int $issued): bool
    {
        return $this->mailbox === $to && $this->request === $id && $this->issued === $issued
            && self::fresh($issued) && LocalConsent::intent_unexpired($this->expires, gmdate('Y-m-d H:i:s'));
    }

    public static function reviewUrl(string $url): bool
    {
        if (strlen($url) > 2048 || !filter_var($url, FILTER_VALIDATE_URL)) { return false; }
        $parts = parse_url($url);
        return ($parts['scheme'] ?? '') === 'https' && !empty($parts['host'])
            && !isset($parts['user']) && !isset($parts['pass'])
            && preg_match('~\A/(?:[a-zA-Z0-9._-]+/)*wp-admin/admin-post\.php\z~', $parts['path'] ?? '') === 1
            && !str_contains($url, '/../') && !str_contains($url, '/./')
            && ($parts['query'] ?? '') === 'action=yt_news_fixture_confirmation'
            && preg_match('/\A[a-zA-Z0-9_-]{80,384}\z/', $parts['fragment'] ?? '') === 1;
    }

    private static function label(mixed $value, string $recipient): bool
    {
        return is_string($value) && strlen($value) <= 191
            && preg_match('/[^\p{Z}\p{C}\p{M}]/u', $value) === 1
            && !preg_match('/[<>\p{Cc}\p{Zl}\p{Zp}\x{202a}-\x{202e}\x{2066}-\x{2069}]|:\/\/|mailto:|www\./iu', $value)
            && stripos($value, $recipient) === false;
    }

    public static function labelsAllowed(array $source, string $email): bool
    {
        return self::label($source['title'] ?? null, $email) && self::label($source['controller'] ?? null, $email);
    }

    public static function prepare(array $source, string $url, string $request): ?self
    {
        $email = $source['email'] ?? null;
        $locale = $source['locale'] ?? null;
        $issued = $source['issued'] ?? null;
        $expires = $source['expires'] ?? null;
        if (!is_string($email) || !str_ends_with($email, '.invalid') || Subscribers::canonical($email) !== $email
            || !self::labelsAllowed($source, $email)
            || !NewsletterLanguages::valid($locale) || !is_int($issued) || $issued < 1 || $issued > 253402300799
            || !LocalConsent::intent_unexpired($expires, gmdate('Y-m-d H:i:s', $issued))
            || strtotime($expires . ' UTC') > $issued + LocalConsent::TTL || !self::reviewUrl($url)
            || !preg_match('/\A[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}\z/', $request)) {
            return null;
        }

        // The notice determines the language, regardless of the current administrator's locale.
        $subject = NewsletterLanguages::text($locale, '[Test] Review your subscription');
        $intro = NewsletterLanguages::text($locale, 'This is a test. No email was sent.');
        $list = NewsletterLanguages::text($locale, 'Newsletter');
        $owner = NewsletterLanguages::text($locale, 'Organization');
        $action = NewsletterLanguages::text($locale, 'Review subscription');
        $review = NewsletterLanguages::text($locale, 'You decide whether to confirm the test subscription on the next page.');
        $expiry = sprintf(NewsletterLanguages::text($locale, 'This private link expires on %s UTC.'), $expires);
        $ignore = NewsletterLanguages::text($locale, 'If you did not request this test, you can ignore this message.');
        $text = implode("\r\n", [
            $intro, '', $list . ' — ' . $source['title'], $owner . ' — ' . $source['controller'],
            '', $review, '', $action, $url, '', $expiry, $ignore, '',
        ]);
        $esc = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $html = '<!doctype html><html lang="' . NewsletterLanguages::tag($locale) . '"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width,initial-scale=1"><title>' . $esc($subject) . '</title></head>'
            . '<body style="margin:0;color:#1d2327;background:#fff;font:16px/1.5 Arial,sans-serif">'
            . '<div style="max-width:540px;margin:0 auto;padding:24px;overflow-wrap:anywhere">'
            . '<p style="color:#50575e">' . $esc($intro) . '</p><h1 style="font-size:22px">' . $esc($source['title']) . '</h1>'
            . '<p>' . $esc($owner) . ' — ' . $esc($source['controller']) . '</p><p>' . $esc($review) . '</p>'
            . '<p><a style="background:#135e96;color:#fff;display:inline-block;padding:12px 18px;border-radius:4px"'
            . ' href="' . $esc($url) . '">' . $esc($action) . '</a></p><p>' . $esc($expiry) . '</p>'
            . '<p style="color:#50575e">' . $esc($ignore) . '</p></div></body></html>';

        return new self($email, $request, $issued, $expires, [
            'sender'=>'YT News', 'from'=>'confirmation@example.invalid', 'reply'=>'', 'subject'=>$subject,
        ], $text, $html);
    }

    public static function build(array $source, string $url, string $request): string
    {
        $mail = self::prepare($source, $url, $request);
        if (!$mail) { return ''; }
        $p = $mail->profile;
        $boundary = '=_yt_news_confirmation_' . $request;
        $subject = $p['subject'];
        if (preg_match('/[^\x20-\x7e]/', $subject)) {
            $subject = '=?UTF-8?B?' . base64_encode($subject) . '?=';
        }
        $message = implode("\r\n", [
            'Date: ' . gmdate('D, d M Y H:i:s +0000', $mail->issued),
            'Message-ID: <' . $request . '@example.invalid>',
            'From: ' . $p['sender'] . ' <' . $p['from'] . '>',
            'To: ' . $mail->mailbox,
            'Subject: ' . $subject,
            'X-YT-News-Test: capture-only',
            'X-YT-News-Purpose: confirmation',
            'MIME-Version: 1.0',
            'Content-Type: multipart/alternative;',
            ' boundary="' . $boundary . '"',
        ]) . "\r\n\r\n";
        foreach (['plain'=>$mail->text, 'html'=>$mail->html] as $type=>$body) {
            $message .= "--$boundary\r\nContent-Type: text/$type; charset=UTF-8\r\n"
                . "Content-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($body), 76, "\r\n");
        }
        return $message . "--$boundary--\r\n";
    }
}
