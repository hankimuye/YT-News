<?php
declare(strict_types=1);
namespace YTNews;

use PHPMailer\PHPMailer\PHPMailer;

if (!defined('ABSPATH')) { exit; }

/** Dedicated mail. The isolated fixture and confirmed one-recipient trial use separate transports. */
final class SmtpMail
{
    public const HOST = 'smtp.example.invalid';
    public const MAX_ATTEMPT_MS = 10_000;

    /** One canonical DNS hostname. IP literals, URI syntax and lists of relays are never accepted. */
    public static function validHost(string $host): bool
    {
        return strlen($host) <= 253 && $host === strtolower($host)
            && filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false
            && preg_match('/\.[a-z]{2,63}\z/', $host) === 1
            && !preg_match('/\.(?:invalid|test|localhost|example|local|internal|onion|arpa)\z/', $host);
    }

    /** Bind the approval to the sealed account and bundled libraries. No DNS or socket here. */
    public static function path(array $profile): ?string
    {
        try {
            if (($profile['version'] ?? null) !== 2 || SmtpCredentials::state($profile) !== 'saved'
                || !function_exists('dns_get_record') || !function_exists('stream_socket_client')
                || !function_exists('stream_socket_enable_crypto') || !function_exists('stream_select')) { return null; }
            $files = [];
            foreach ([\PHPMailer\PHPMailer\Exception::class=>'Exception.php',
                PHPMailer::class=>'PHPMailer.php', \PHPMailer\PHPMailer\SMTP::class=>'SMTP.php'] as $class=>$file) {
                $path = ABSPATH . WPINC . '/PHPMailer/' . $file;
                if (!is_readable($path)) { return null; }
                if (!class_exists($class, false)) { require_once $path; }
                if ((new \ReflectionClass($class))->getFileName() !== realpath($path)) { return null; }
                $digest = @hash_file('sha256', $path);
                if (!$digest) { return null; }
                $files[] = $digest;
            }
            return hash_hmac('sha256', serialize(['smtp', $profile, $files, PHP_VERSION, OPENSSL_VERSION_TEXT,
                ini_get('openssl.cafile'), ini_get('openssl.capath')]), wp_salt('nonce'));
        } catch (\Throwable) {
            return null;
        }
    }

    private static function configure(
        PHPMailer $sender, EmailArtifact|ConfirmationMessage|OptInMail|NewsletterEnvelope $mail, string $host, int $port, string $helo
    ): PHPMailer
    {
        $sender->isSMTP();
        $sender->Host = $host;
        $sender->Port = $port;
        $sender->Helo = $helo;
        $sender->Timeout = 3;
        $sender->SMTPAutoTLS = false;
        $sender->SMTPSecure = $port === 465 ? PHPMailer::ENCRYPTION_SMTPS : PHPMailer::ENCRYPTION_STARTTLS;
        $sender->SMTPOptions = ['ssl'=>[
            'peer_name'=>$host, 'verify_peer'=>true, 'verify_peer_name'=>true, 'allow_self_signed'=>false,
            'crypto_method'=>STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
        ]];
        $sender->SMTPAuth = true;
        $sender->AuthType = 'LOGIN';
        $sender->isHTML(true);
        $sender->Body = $mail->html;
        $sender->AltBody = $mail->text;
        return $sender;
    }

    private static function message(EmailArtifact|ConfirmationMessage $mail, string $to, string $id, int $issued, int $port): PHPMailer
    {
        return self::configure(TestMessage::mailer($mail, $to, $id, $issued), $mail, self::HOST, $port, 'site.example.invalid');
    }

    /** Fresh trial envelope. The dedicated login is never passed to WordPress or a caller-supplied mailer. */
    public static function trialSender(WordPressTrial $trial, array $profile): PHPMailer
    {
        if ($trial->method !== 'smtp' || self::path($profile) !== $trial->path) {
            throw new \RuntimeException('SMTP configuration changed.');
        }
        $mail = $trial->mail;
        $p = $mail->profile;
        $domain = explode('@', $p['from'], 2)[1];
        // Keep site-specific address callbacks and line endings out of this submission.
        $sender = new class(true) extends PHPMailer {
            public static $validator = 'php';
            protected static $LE = self::CRLF;
        };
        $sender->CharSet = PHPMailer::CHARSET_UTF8;
        $sender->Encoding = PHPMailer::ENCODING_BASE64;
        $sender->setFrom($p['from'], $p['sender']);
        $sender->addReplyTo($p['reply']);
        $sender->addAddress($trial->to);
        $sender->Subject = $p['subject'];
        $sender->MessageID = '<' . $trial->request . '@' . $domain . '>';
        if ($mail instanceof EmailArtifact) { $sender->addCustomHeader('X-YT-News-Test', 'single-recipient'); }
        return self::configure($sender, $mail, $profile['host'], $profile['port'], $domain);
    }

    /** Manual test only. A complete final 250 response is evidence of relay acceptance. */
    public static function single(WordPressTrial $trial, array $profile): string
    {
        $reply = SmtpCredentials::submit($trial, $profile);
        return match ($reply['status']) {
            'accepted' => $reply['stage'] === 'final' ? 'test_accepted' : 'test_uncertain',
            'blocked', 'transient', 'permanent' => 'test_failed',
            default => 'test_uncertain',
        };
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
