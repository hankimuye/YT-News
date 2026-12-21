<?php
declare(strict_types=1);
namespace YTNews;

use PHPMailer\PHPMailer\PHPMailer;

if (!defined('ABSPATH')) { exit; }

/** Synthetic WordPress mail adapter. Only the offline fixture supplies a capture. */
final class WordPressMail
{
    private static function alternatives(PHPMailer $mailer, EmailArtifact $mail, string $id, int $issued): void
    {
        // WordPress removes quotes when it parses the From header.
        $mailer->FromName = $mail->profile['sender'];
        $mailer->AltBody = $mail->text;
        $mailer->isHTML(true);
        $mailer->Body = $mail->html;
        $mailer->Encoding = PHPMailer::ENCODING_BASE64;
        $mailer->MessageID = '<' . $id . '@example.invalid>';
        $mailer->MessageDate = gmdate('D, d M Y H:i:s +0000', $issued);
    }

    /** Exercise message preparation without invoking site mail hooks or dispatch. */
    public static function local(EmailArtifact $mail, string $to, string $id, int $issued): string
    {
        $mailer = TestMessage::mailer($mail, $to, $id, $issued);
        $mailer->isMail();
        self::alternatives($mailer, $mail, $id, $issued);
        return $mailer->preSend() ? $mailer->getSentMIMEMessage() : '';
    }

    /** No transport is registered with the site, the test download or the queue. */
    public static function test(
        EmailArtifact $mail, string $to, string $id, int $issued, PHPMailer $target, \Closure $capture
    ): string
    {
        if (!TestMessage::valid($mail, $to, $id, $issued)) { return 'blocked'; }

        $p = $mail->profile;
        $headers = [
            'From: ' . $p['sender'] . ' <' . $p['from'] . '>',
            'Reply-To: ' . $p['reply'],
            'Content-Type: text/plain; charset=UTF-8',
            'X-YT-News-Test: capture-only',
        ];

        // Match our single message after WordPress has applied the site's mail filters.
        $prepared = false;
        $blocked = false;
        $scope = [...($GLOBALS['wp_current_filter'] ?? []), 'phpmailer_init'];
        $configure = static function (PHPMailer $mailer) use (
            $target, $scope, $mail, $to, $p, $id, $issued, &$prepared, &$blocked
        ): void {
            // A nested wp_mail() can reuse the same object from a different hook.
            if ($mailer !== $target || $GLOBALS['wp_current_filter'] !== $scope) { return; }
            if ($prepared || $mailer->getCustomHeaders() !== [['X-YT-News-Test', 'capture-only']]
                || $mailer->getToAddresses() !== [[$to, '']] || $mailer->getCcAddresses() || $mailer->getBccAddresses()
                || array_values($mailer->getReplyToAddresses()) !== [[$p['reply'], '']]
                || $mailer->getAttachments()
                || $mailer->From !== $p['from'] || $mailer->FromName !== trim(str_replace('"', '', $p['sender']))
                || $mailer->Subject !== $p['subject'] || $mailer->Body !== $mail->text || $mailer->AltBody !== ''
                || $mailer->ContentType !== 'text/plain' || strcasecmp($mailer->CharSet, 'UTF-8') !== 0) {
                $blocked = true;
                throw new \RuntimeException('WordPress changed the test message.');
            }
            self::alternatives($mailer, $mail, $id, $issued);
            $prepared = true;
        };

        $prior = [];
        foreach (['FromName','Body','ContentType','AltBody','Encoding','MessageID','MessageDate'] as $field) {
            $prior[$field] = $target->$field;
        }
        add_action('phpmailer_init', $configure, PHP_INT_MAX);
        try {
            // Give WordPress the plain alternative first. Its default HTML filter
            // would replace emoji with external images before our MIME check.
            $ok = $capture([$to], $p['subject'], $mail->text, $headers);
            return $prepared && $ok === true ? 'captured' : 'uncertain';
        } catch (\Throwable) {
            return $blocked ? 'blocked' : 'uncertain';
        } finally {
            remove_action('phpmailer_init', $configure, PHP_INT_MAX);
            foreach ($prior as $field=>$value) { $target->$field = $value; }
        }
    }
}
