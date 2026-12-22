<?php
declare(strict_types=1);
namespace YTNews;

use PHPMailer\PHPMailer\PHPMailer;

if (!defined('ABSPATH')) { exit; }

/** Envelope checks for isolated captures and .eml downloads of newsletter previews. */
final class TestMessage
{
    public static function validMailbox(string $mailbox): bool
    {
        return preg_match('/\A[a-z0-9._+-]{1,64}@example\.invalid\z/i', $mailbox) === 1
            && filter_var($mailbox, FILTER_VALIDATE_EMAIL) !== false;
    }

    public static function labels(EmailArtifact|ConfirmationMessage $mail): array
    {
        $headers = [['X-YT-News-Test', 'capture-only']];
        if ($mail instanceof ConfirmationMessage) { $headers[] = ['X-YT-News-Purpose', 'confirmation']; }
        return $headers;
    }

    /** Build the envelope for a captured message. No connection or global mailer. */
    public static function mailer(EmailArtifact|ConfirmationMessage $mail, string $to, string $id, int $issued): PHPMailer
    {
        if (!self::valid($mail, $to, $id, $issued)) { throw new \InvalidArgumentException('Invalid test message'); }
        require_once ABSPATH . WPINC . '/PHPMailer/Exception.php';
        require_once ABSPATH . WPINC . '/PHPMailer/PHPMailer.php';
        $sender = new PHPMailer(true);
        $p = $mail->profile;
        $sender->CharSet = PHPMailer::CHARSET_UTF8;
        $sender->Encoding = PHPMailer::ENCODING_BASE64;
        $sender->setFrom($p['from'], $p['sender']);
        if ($p['reply'] !== '') { $sender->addReplyTo($p['reply']); }
        $sender->addAddress($to);
        $sender->Subject = $p['subject'];
        $sender->MessageID = '<' . $id . '@example.invalid>';
        $sender->MessageDate = gmdate('D, d M Y H:i:s +0000', $issued);
        foreach (self::labels($mail) as [$key, $value]) { $sender->addCustomHeader($key, $value); }
        return $sender;
    }

    /** Fold RFC 2047 words between complete UTF-8 characters, including on hosts without mbstring. */
    private static function words(string $value): string
    {
        $words = [];
        do {
            // 39 bytes encode to at most 64 characters including delimiters, leaving room for "Subject: ".
            $length = min(39, strlen($value));
            while (isset($value[$length]) && (ord($value[$length]) & 0xc0) === 0x80) {
                --$length;
            }
            $words[] = '=?UTF-8?B?' . base64_encode(substr($value, 0, $length)) . '?=';
            $value = substr($value, $length);
        } while ($value !== '');
        return implode("\r\n ", $words);
    }

    public static function valid(EmailArtifact|ConfirmationMessage $artifact, string $mailbox, string $request, int $timestamp): bool
    {
        if (!self::validMailbox($mailbox)) { return false; }
        if ($artifact instanceof ConfirmationMessage) {
            return $artifact->matches($mailbox, $request, $timestamp);
        }
        $p = $artifact->profile;
        if (!self::validRequest($request, $timestamp) || NewsletterProfile::issue($p) !== '') {
            return false;
        }
        foreach (EmailArtifact::MARKERS as $marker) {
            if (substr_count($artifact->html, 'href="' . $marker . '"') !== 1
                || substr_count($artifact->text, '(' . $marker . ')') !== 1) {
                return false;
            }
        }

        return true;
    }

    private static function validRequest(string $request, int $timestamp): bool
    {
        return $timestamp >= 1 && $timestamp <= 253402300799
            && preg_match('/\A[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}\z/', $request) === 1;
    }

    /** Serialize the built-in sample for a private download without contacting a mail adapter. */
    public static function wordpressPreview(string $sender, string $from, string $to, string $id, int $issued): string
    {
        if (!self::validRequest($id, $issued) || !NewsletterProfile::previewAddress($to)) { return ''; }
        $sample = NewsletterRenderer::sample($sender, $from);
        return $sample ? self::encode($sample, $to, $id, $issued) : '';
    }

    /** Only the reviewed, server-rendered copy can include a real sender and recipient here. */
    public static function reviewed(WordPressTrial $trial, string $request, int $issued): string
    {
        if (!self::validRequest($request, $issued) || !NewsletterProfile::previewAddress($trial->to)) { return ''; }
        return self::encode($trial->mail, $trial->to, $request, $issued);
    }

    public static function build(EmailArtifact $artifact, string $mailbox, string $request, int $timestamp): string
    {
        if (!self::valid($artifact, $mailbox, $request, $timestamp)) { return ''; }
        return self::encode($artifact, $mailbox, $request, $timestamp);
    }

    private static function encode(EmailArtifact $artifact, string $mailbox, string $request, int $timestamp): string
    {
        $p = $artifact->profile;
        // The separator contains characters outside the base64 alphabet of both bodies.
        $boundary = '=_yt_news_' . $request;
        $message = implode("\r\n", [
            'Date: ' . gmdate('D, d M Y H:i:s +0000', $timestamp),
            'Message-ID: <' . $request . '@example.invalid>',
            'From: ' . self::words($p['sender']),
            ' <' . $p['from'] . '>',
            'Reply-To: ' . $p['reply'],
            'To: ' . $mailbox,
            'Subject: ' . self::words($p['subject']),
            'X-YT-News-Test: capture-only',
            'MIME-Version: 1.0',
            'Content-Type: multipart/alternative;',
            ' boundary="' . $boundary . '"',
        ]) . "\r\n\r\n";
        foreach (['plain'=>$artifact->text, 'html'=>$artifact->html] as $type=>$body) {
            $message .= "--$boundary\r\nContent-Type: text/$type; charset=UTF-8\r\n"
                . "Content-Transfer-Encoding: base64\r\n\r\n"
                . chunk_split(base64_encode($body), 76, "\r\n");
        }
        return $message . "--$boundary--\r\n";
    }
}
