<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/** The database holds only an authenticated envelope. There is no password getter. */
final class SmtpCredentials
{
    private const METHOD = 'aes-256-gcm';

    private static function key(string $name = 'YT_NEWS_SMTP_KEY'): ?string
    {
        if (!function_exists('openssl_encrypt') || !function_exists('openssl_decrypt')
            || !in_array(self::METHOD, openssl_get_cipher_methods(), true)) { return null; }
        $encoded = defined($name) ? constant($name) : getenv($name);
        if (!is_string($encoded) || strlen($encoded) !== 44) { return null; }
        $key = base64_decode($encoded, true);
        return is_string($key) && strlen($key) === 32 && base64_encode($key) === $encoded ? $key : null;
    }

    public static function available(): bool
    {
        return self::key() !== null;
    }

    private static function context(int $port, string $keyId, string $host): string
    {
        global $wpdb;
        return implode("\0", ['yt_news_delivery_v1', site_url('/'), (string)get_current_blog_id(),
            $wpdb->prefix, $host, (string)$port, $keyId]);
    }

    public static function seal(
        int $port, #[\SensitiveParameter] string $username, #[\SensitiveParameter] string $password,
        string $host = SmtpMail::HOST
    ): ?array {
        $key = self::key();
        if ($key === null || !in_array($port, [465,587], true) || trim($username) === '' || $password === ''
            || ($host !== SmtpMail::HOST && !SmtpMail::validHost($host))
            || strlen($username) > 254 || strlen($password) > 1024 || preg_match('/[\x00\r\n]/', $username . $password)) {
            return null;
        }
        $keyId = substr(hash('sha256', $key), 0, 16);
        $nonce = random_bytes(12);
        $plain = $username . "\0" . $password;
        $ciphertext = openssl_encrypt($plain, self::METHOD, $key, OPENSSL_RAW_DATA, $nonce, $tag,
            self::context($port, $keyId, $host), 16);
        if (!is_string($ciphertext)) { return null; }
        $record = ['version'=>1, 'port'=>$port, 'key'=>$keyId, 'nonce'=>base64_encode($nonce),
            'tag'=>base64_encode($tag), 'ciphertext'=>base64_encode($ciphertext)];
        if ($host !== SmtpMail::HOST) {
            $record['version'] = 2;
            $record['host'] = $host;
        }
        return self::open($record, $key) === $plain ? $record : null;
    }

    private static function open(array $record, #[\SensitiveParameter] ?string $key): ?string
    {
        if ($key === null || !in_array($record['port'] ?? null, [465,587], true)
            || ($record['key'] ?? null) !== substr(hash('sha256', $key), 0, 16)) { return null; }
        // Hostless version 1 records remain usable only for the isolated fixture.
        if (($record['version'] ?? null) === 1 && !array_key_exists('host', $record)) {
            $host = SmtpMail::HOST;
        } elseif (($record['version'] ?? null) === 2 && is_string($record['host'] ?? null)
            && SmtpMail::validHost($record['host'])) {
            $host = $record['host'];
        } else {
            return null;
        }
        $bytes = [];
        foreach (['nonce','tag','ciphertext'] as $name) {
            $value = $record[$name] ?? null;
            if (!is_string($value) || strlen($value) > 1712) { return null; }
            $raw = base64_decode($value, true);
            if ($raw === false || base64_encode($raw) !== $value) { return null; }
            $bytes[$name] = $raw;
        }
        if (strlen($bytes['tag']) !== 16 || strlen($bytes['nonce']) !== 12) { return null; }
        $plain = openssl_decrypt($bytes['ciphertext'], self::METHOD, $key, OPENSSL_RAW_DATA, $bytes['nonce'],
            $bytes['tag'], self::context($record['port'], $record['key'], $host));
        return is_string($plain) && substr_count($plain, "\0") === 1 ? $plain : null;
    }

    public static function state(array $record): string
    {
        if (!$record) { return 'empty'; }
        $current = self::key();
        if ($current === null) { return 'locked'; }
        if (self::open($record, $current) !== null) { return 'saved'; }
        return self::open($record, self::key('YT_NEWS_SMTP_PREVIOUS_KEY')) !== null ? 'rotate' : 'locked';
    }

    /** Use the protected login only with its original site, server and port in the isolated test. */
    public static function test(
        array $record, EmailArtifact|ConfirmationMessage $mail, string $to, string $id, int $issued, string $host, int $port,
        \Closure $resolve, \Closure $connect, int $budgetMs = SmtpMail::MAX_ATTEMPT_MS
    ): array {
        $blocked = ['status'=>'blocked', 'stage'=>'configuration'];
        if (($record['version'] ?? null) !== 1 || $host !== SmtpMail::HOST || ($record['port'] ?? null) !== $port) { return $blocked; }
        $login = self::open($record, self::key());
        if ($login === null) { return $blocked; }
        [$username, $password] = explode("\0", $login, 2);
        return SmtpMail::test($mail, $to, $id, $issued, $host, $port, $username, $password,
            $resolve, $connect, $budgetMs);
    }

    /** A signed trial is the only route from a real credential to a new, private SMTP session. */
    public static function submit(WordPressTrial $trial, array $record): array
    {
        $deadline = hrtime(true) / 1e9 + SmtpMail::MAX_ATTEMPT_MS / 1000;
        $blocked = ['status'=>'blocked', 'stage'=>'configuration'];
        try {
            $sender = SmtpMail::trialSender($trial, $record);
            require_once __DIR__ . '/class-smtp-session.php';
            $session = SmtpSession::submission($record['host'], $deadline);
            $sender->setSMTPInstance($session);
            $login = self::open($record, self::key());
            if ($login === null) { return $blocked; }
            [$sender->Username, $sender->Password] = explode("\0", $login, 2);
            unset($login);
            $sender->send();
        } catch (\Throwable) {
            // Never disclose a server reply, login, address or exception. Preserve final DATA evidence.
        } finally {
            if (isset($sender)) { $sender->Username = $sender->Password = ''; }
            if (isset($session)) { $session->close(); }
        }
        return isset($session) ? $session->result() : $blocked;
    }

    /** Rewrap only after an administrator explicitly requests it. No intermediate database write. */
    public static function rotate(array $record): ?array
    {
        $plain = self::open($record, self::key('YT_NEWS_SMTP_PREVIOUS_KEY'));
        if ($plain === null || self::state($record) !== 'rotate') { return null; }
        [$username, $password] = explode("\0", $plain, 2);
        return self::seal($record['port'], $username, $password, $record['host'] ?? SmtpMail::HOST);
    }
}
