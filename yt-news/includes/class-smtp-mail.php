<?php
declare(strict_types=1);
namespace YTNews;

use PHPMailer\PHPMailer\PHPMailer;

if (!defined('ABSPATH')) { exit; }

/** One isolated test submission. No site action supplies a connection or credentials. */
final class SmtpMail
{
    public const HOST = 'smtp.example.invalid';
    public const MAX_ATTEMPT_MS = 10_000;

    private static function message(EmailArtifact|ConfirmationMessage $mail, string $to, string $id, int $issued, int $port): PHPMailer
    {
        $sender = TestMessage::mailer($mail, $to, $id, $issued);
        $sender->isSMTP();
        $sender->Host = self::HOST;
        $sender->Port = $port;
        $sender->Helo = 'site.example.invalid';
        $sender->Timeout = 3;
        $sender->SMTPAutoTLS = false;
        $sender->SMTPSecure = $port === 465 ? PHPMailer::ENCRYPTION_SMTPS : PHPMailer::ENCRYPTION_STARTTLS;
        $sender->SMTPOptions = ['ssl'=>[
            'peer_name'=>self::HOST, 'verify_peer'=>true, 'verify_peer_name'=>true, 'allow_self_signed'=>false,
            'crypto_method'=>STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
        ]];
        $sender->SMTPAuth = true;
        $sender->AuthType = 'LOGIN';
        $sender->isHTML(true);
        $sender->Body = $mail->html;
        $sender->AltBody = $mail->text;
        return $sender;
    }

    /** Check the stored login locally. No socket or password is passed to PHPMailer. */
    public static function local(EmailArtifact $mail, string $to, string $id, int $issued, array $profile): string
    {
        if (SmtpCredentials::state($profile) !== 'saved') { return ''; }
        $sender = self::message($mail, $to, $id, $issued, $profile['port']);
        return $sender->preSend() ? $sender->getSentMIMEMessage() : '';
    }

    /** The isolated fixture supplies both the DNS answers and the TCP connection. */
    public static function test(
        EmailArtifact|ConfirmationMessage $mail, string $to, string $id, int $issued, string $host, int $port,
        #[\SensitiveParameter] string $username, #[\SensitiveParameter] string $password, \Closure $resolve, \Closure $connect,
        int $budgetMs = self::MAX_ATTEMPT_MS
    ): array {
        $deadline = hrtime(true) / 1e9 + $budgetMs / 1000;
        $blocked = ['status'=>'blocked', 'stage'=>'configuration'];
        if ($budgetMs < 1 || $budgetMs > self::MAX_ATTEMPT_MS
            || $host !== self::HOST || !in_array($port, [465, 587], true)
            || $username === '' || $password === '' || preg_match('/[\r\n\x00]/', $username . $password)
            || !extension_loaded('openssl') || !TestMessage::valid($mail, $to, $id, $issued)) {
            return $blocked;
        }

        // Load the WordPress libraries only on an explicit test. Leave wp_mail() alone.
        require_once ABSPATH . WPINC . '/PHPMailer/Exception.php';
        require_once ABSPATH . WPINC . '/PHPMailer/PHPMailer.php';
        require_once ABSPATH . WPINC . '/PHPMailer/SMTP.php';
        require_once __DIR__ . '/class-smtp-session.php';

        $session = new SmtpSession($resolve, $connect, $deadline);
        try {
            $sender = self::message($mail, $to, $id, $issued, $port);
            $sender->setSMTPInstance($session);
            $sender->Username = $username;
            $sender->Password = $password;
            $sender->send();
        } catch (\Throwable) {
            // A library exception may contain a mailbox or a server transcript.
            // Only the recorded protocol outcome can establish acceptance.
        } finally {
            if (isset($sender)) { $sender->Username = $sender->Password = ''; }
            $session->close();
        }
        return $session->result();
    }
}
