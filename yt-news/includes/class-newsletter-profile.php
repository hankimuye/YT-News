<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }
require_once __DIR__ . '/class-newsletter-languages.php';

/** Frozen email metadata and style values for a single private draft revision. */
final class NewsletterProfile
{
    public const VERSION = 1;
    // Allow a 254-byte address, a CRLF and surrounding spaces for each line.
    public const GROUP_LINE_BYTES = 280;

    private const DEFAULTS = [
        'subject' => 'YT News', 'sender' => 'YT News',
        'from' => 'news@example.invalid', 'reply' => 'reply@example.invalid',
        'contact' => 'contact@example.invalid', 'lang' => 'en', 'dir' => 'ltr',
        'width' => 600, 'padding' => 24, 'gap' => 16, 'accent' => '#135E96', 'font' => 'Arial',
    ];

    /** Site locale is an explicit creation input. No current-user or theme settings are read here. */
    public static function defaults(string $title, string $locale = 'en'): array
    {
        $profile = self::DEFAULTS;
        if (self::label($title, 160)) { $profile['subject'] = $title; }
        $profile['lang'] = NewsletterLanguages::fromLocale($locale);
        return $profile;
    }

    /** Single-line, unescaped UTF-8. Never interpret author-supplied encoded header words. */
    private static function label(mixed $value, int $limit): bool
    {
        if (!is_string($value) || strlen($value) > $limit * 4
            || preg_match('/\A.{1,' . $limit . '}\z/us', $value) !== 1) {
            return false;
        }
        // Check for hidden line breaks and blank labels without changing the saved text.
        // HTML5 decoding leaves some control references (including &#13;) literal.
        $decoded = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return preg_match('/[^\p{Z}\p{C}\p{M}]/u', $decoded) === 1
            && preg_match('/[<>\p{Cc}\p{Zl}\p{Zp}\x{202a}-\x{202e}\x{2066}-\x{2069}]|&#|=\?|%0[ad]|\{\{|\$\{|#yt-news-unsubscribe-/iu', $decoded) === 0;
    }

    /** A private preview may include a test domain. No display names or extra recipients. */
    public static function previewAddress(mixed $value): bool
    {
        return is_string($value) && strlen($value) <= 254
            && preg_match('/\A[a-z0-9._+-]{1,64}@[a-z0-9.-]+\.[a-z]{2,63}\z/i', $value) === 1
            && filter_var($value, FILTER_VALIDATE_EMAIL) !== false;
    }

    /** Use the same address rules for saved identities and the one-time test envelope. */
    public static function mailAddress(mixed $value): bool
    {
        return self::previewAddress($value) && !preg_match('/\.(invalid|test|localhost|example|local)\z/i', $value);
    }

    public static function senderName(mixed $value): bool
    {
        return self::label($value, 100);
    }

    /** WCAG relative luminance, with the same contrast for links on white and white CTA labels. */
    private static function readable(mixed $accent): bool
    {
        if (!is_string($accent) || !preg_match('/\A#[0-9a-f]{6}\z/i', $accent)) { return false; }
        $luminance = 0.0;
        foreach ([1 => 0.2126, 3 => 0.7152, 5 => 0.0722] as $offset => $weight) {
            $s = hexdec(substr($accent, $offset, 2)) / 255;
            $linear = $s <= 0.04045 ? $s / 12.92 : (($s + 0.055) / 1.055) ** 2.4;
            $luminance += $linear * $weight;
        }
        return 1.05 / ($luminance + 0.05) >= 4.5;
    }

    /** Validate without coercion. Empty string means every required field is valid. */
    public static function issue(array $p): string
    {
        if (count($p) !== count(self::DEFAULTS) || array_diff_key(self::DEFAULTS, $p)) {
            return __('The email settings are incomplete or contain unknown fields. Reopen the draft.', 'yt-news');
        }
        if (!self::label($p['subject'], 160)) {
            return __('Enter a plain subject of 1 to 160 characters on one line.', 'yt-news');
        }
        if (!self::senderName($p['sender'])) {
            return __('Enter a plain sender name of 1 to 100 characters on one line.', 'yt-news');
        }
        $placeholders = 0;
        foreach (['from', 'reply', 'contact'] as $field) {
            $address = $p[$field];
            if (self::mailAddress($address)) { continue; }
            if (self::previewAddress($address) && str_ends_with(strtolower($address), '.invalid')) {
                ++$placeholders;
                continue;
            }
            return match ($field) {
                'from' => __('Enter one valid sender email address.', 'yt-news'),
                'reply' => __('Enter one valid reply address.', 'yt-news'),
                'contact' => __('Enter one valid footer contact address.', 'yt-news'),
            };
        }
        if ($placeholders !== 0 && $placeholders !== 3) {
            return __('Use your own addresses for sender, replies and footer contact, or use .invalid addresses for all three.', 'yt-news');
        }
        if (!NewsletterLanguages::valid($p['lang']) || !in_array($p['dir'], ['ltr', 'rtl'], true)) {
            return __('Choose a language and a reading direction.', 'yt-news');
        }
        if (!is_int($p['width']) || $p['width'] < 480 || $p['width'] > 640) {
            return __('Set the email width to a whole number from 480 to 640 pixels.', 'yt-news');
        }
        foreach (['padding', 'gap'] as $field) {
            if (!is_int($p[$field]) || $p[$field] < 0 || $p[$field] > 48) {
                return __('Set the padding and column gap to whole numbers from 0 to 48 pixels.', 'yt-news');
            }
        }
        if (!self::readable($p['accent'])) {
            return __('Choose a darker six-digit hex color such as #135E96. It needs at least 4.5 to 1 contrast against white.', 'yt-news');
        }
        if (!in_array($p['font'], ['Arial', 'Georgia', 'Verdana'], true)) {
            return __('Choose Arial, Georgia or Verdana.', 'yt-news');
        }
        return '';
    }

    /** One address per line. Reject case variants of a mailbox within the same group. */
    public static function groupAddresses(#[\SensitiveParameter] mixed $input,int $limit=5): ?array
    {
        $raw=is_string($input)?$input:'';
        if (strlen($raw)>$limit*self::GROUP_LINE_BYTES) { return null; }
        $result=[];
        foreach (preg_split('/\r\n|\r|\n/',$raw) as $line) {
            if (trim($line,' ')==='') { continue; }
            $email=Subscribers::canonical($line);
            if (count($result)>=$limit || !is_string($email) || !NewsletterProfile::mailAddress($email)
                || isset($result[strtolower($email)])) { return null; }
            $result[strtolower($email)]=$email;
        }
        if (count($result)<2) { return null; }
        return array_values($result);
    }
}
