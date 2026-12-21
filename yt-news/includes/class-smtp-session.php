<?php
declare(strict_types=1);
namespace YTNews;

use PHPMailer\PHPMailer\SMTP;

if (!defined('ABSPATH')) { exit; }

/** PHPMailer handles the protocol. Retain only the outcome before QUIT replaces its reply. */
final class SmtpSession extends SMTP
{
    private string $stage = 'configuration';
    private string $status = 'blocked';

    public function __construct(
        private readonly \Closure $resolve,
        private readonly \Closure $connect,
        private readonly float $deadline,
        private readonly string $host = SmtpMail::HOST
    ) {}

    /** Use one DNS answer set. The socket receives only a validated numeric address. */
    public static function submission(string $host, float $deadline): self
    {
        if (!SmtpMail::validHost($host)) { throw new \InvalidArgumentException('Invalid SMTP hostname.'); }
        return new self(
            static function (string $name): array {
                // An absolute name prevents resolver search domains from changing the target.
                $records = @dns_get_record($name . '.', DNS_A | DNS_AAAA);
                if (!$records) { return []; }
                $addresses = [];
                foreach ($records as $record) {
                    if (($record['type'] ?? '') === 'CNAME') { continue; }
                    $addresses[] = match ($record['type'] ?? '') {
                        'A' => $record['ip'] ?? null,
                        'AAAA' => $record['ipv6'] ?? null,
                        default => null,
                    };
                }
                return $addresses;
            },
            static function (string $uri, float $timeout, array $options) {
                return @stream_socket_client($uri, $code, $reason, $timeout,
                    STREAM_CLIENT_CONNECT, stream_context_create($options));
            },
            $deadline, $host
        );
    }

    /** No new wait, partial reply or QUIT can renew the overall attempt. */
    private function limit(): float
    {
        return min($this->deadline, hrtime(true) / 1e9 + $this->Timeout);
    }

    private static function remaining(float $limit): float
    {
        $left = $limit - hrtime(true) / 1e9;
        if ($left <= 0) { throw new \RuntimeException('SMTP deadline reached.'); }
        return $left;
    }

    private function wait(float $limit, bool $writing = false): void
    {
        $read = $writing ? [] : [$this->smtp_conn];
        $write = $writing ? [$this->smtp_conn] : [];
        $except = [];
        $us = (int) (self::remaining($limit) * 1_000_000);
        if (feof($this->smtp_conn) || @stream_select($read, $write, $except, intdiv($us, 1_000_000), $us % 1_000_000) !== 1) {
            throw new \RuntimeException('SMTP stream unavailable.');
        }
    }

    /** Reject the entire answer if any address is unsuitable for public SMTP. */
    private static function destination(array $answers): ?string
    {
        if (!$answers || !array_is_list($answers)) { return null; }
        foreach ($answers as $address) {
            if (!is_string($address) || !filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE)) {
                return null;
            }
            // The PHP global-range filter can admit multicast and translated addresses.
            $bytes = inet_pton($address);
            if (strlen($bytes) === 4) {
                if (ord($bytes[0]) >= 224 || str_starts_with($address, '192.88.99.')) { return null; }
            } else {
                // Native IPv6 global unicast (2000::/3), excluding 3fff::/20 documentation addresses.
                if ((ord($bytes[0]) & 0xe0) !== 0x20
                    || (str_starts_with($bytes, "\x3f\xff") && ord($bytes[2]) < 0x10)) { return null; }
            }
        }
        $ip = inet_ntop(inet_pton($answers[0]));
        return str_contains($ip, ':') ? '[' . $ip . ']' : $ip;
    }

    protected function getSMTPConnection($host, $port = null, $timeout = 30, $options = [])
    {
        $name = $this->host;
        if (!in_array([$host, $port], [[$name, 587], ['ssl://' . $name, 465]], true)
            || ($options['ssl']['peer_name'] ?? '') !== $name
            || ($options['ssl']['verify_peer'] ?? null) !== true
            || ($options['ssl']['verify_peer_name'] ?? null) !== true
            || ($options['ssl']['allow_self_signed'] ?? null) !== false) { return false; }

        $this->stage = 'resolution';
        $limit = $this->limit();
        $address = self::destination(($this->resolve)($name, self::remaining($limit)));
        if ($address === null) { return false; }
        self::remaining($limit);

        // The socket receives only a checked numeric address. TLS still verifies the original name.
        $this->stage = $port === 465 ? 'tls' : 'connect';
        $this->smtp_conn = ($this->connect)("tcp://$address:$port", min($timeout, self::remaining($this->deadline)), $options);
        if (!is_resource($this->smtp_conn)) { return false; }
        if (!stream_set_blocking($this->smtp_conn, false)) { throw new \RuntimeException('SMTP socket unavailable.'); }
        // Implicit TLS starts before the server greeting. STARTTLS waits for the server's 220.
        if ($port === 465) { $this->encrypt(); }
        return $this->smtp_conn;
    }

    public function startTLS()
    {
        $this->stage = 'tls';
        if (!$this->sendCommand('STARTTLS', 'STARTTLS', 220)) { return false; }
        $this->encrypt();
        return true;
    }

    private function encrypt(): void
    {
        $limit = $this->limit();
        $methods = STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;
        do {
            self::remaining($limit);
            $ok = @stream_socket_enable_crypto($this->smtp_conn, true, $methods);
            if ($ok === false) { throw new \RuntimeException('SMTP TLS unavailable.'); }
            if ($ok === 0) { $this->wait($limit); }
        } while ($ok === 0);
    }

    /** PHPMailer may ignore a short write during DATA. Finish the line or abort the attempt. */
    public function client_send(#[\SensitiveParameter] $data, $command = '')
    {
        $limit = $this->limit();
        $length = strlen($data);
        $offset = 0;
        while ($offset < $length) {
            self::remaining($limit);
            $bytes = @fwrite($this->smtp_conn, substr($data, $offset));
            if ($bytes === false) { throw new \RuntimeException('SMTP write failed.'); }
            if ($bytes === 0) { $this->wait($limit, true); }
            $offset += $bytes;
        }
        return $length;
    }

    /** Read buffered TLS data first. A partial "250" is never evidence of acceptance. */
    protected function get_lines()
    {
        $limit = $this->limit();
        $reply = $line = '';
        while (true) {
            self::remaining($limit);
            $part = @fgets($this->smtp_conn, self::MAX_REPLY_LENGTH + 1);
            if ($part === false || $part === '') {
                $this->wait($limit);
                continue;
            }
            $line .= $part;
            if (strlen($line) > self::MAX_REPLY_LENGTH || strlen($reply) > 65536) {
                throw new \RuntimeException('SMTP reply too long.');
            }
            if (!str_ends_with($line, "\n")) { continue; }
            if (!preg_match('/\A(\d{3})(?:([ -])[^\r\n]*)?\r\n\z/', $line, $match)
                || ($reply !== '' && !str_starts_with($reply, $match[1]))) {
                throw new \RuntimeException('Incomplete SMTP reply.');
            }
            $reply .= $line;
            if (($match[2] ?? '') !== '-') {
                self::remaining($limit);
                return $reply;
            }
            $line = '';
        }
    }

    public function authenticate($username, #[\SensitiveParameter] $password, $authtype = null, $OAuth = null)
    {
        $this->stage = 'tls';
        $info = stream_get_meta_data($this->smtp_conn);
        if (!in_array($info['crypto']['protocol'] ?? '', ['TLSv1.2','TLSv1.3'], true)) { return false; }
        $this->stage = 'authentication';
        $methods = $this->getServerExt('AUTH');
        return is_array($methods) && in_array($authtype, $methods, true)
            && parent::authenticate($username, $password, $authtype, $OAuth);
    }

    protected function sendCommand($command, #[\SensitiveParameter] $commandstring, $expect)
    {
        $stage = match ($command) {
            'MAIL FROM'=>'sender', 'RCPT TO'=>'recipient', 'DATA'=>'data', 'DATA END'=>'final',
            default=>null,
        };
        if ($stage === null) { return parent::sendCommand($command, $commandstring, $expect); }
        $this->stage = $stage;
        // A missing final reply can mean that the server already accepted the message.
        $this->status = $stage === 'final' ? 'uncertain' : 'blocked';
        $ok = parent::sendCommand($command, $commandstring, $expect);
        if (preg_match('/\A([245][0-9]{2})(?: [^\r\n]*)?\r\n\z/', $this->getLastReply(), $reply)) {
            $code = (int)$reply[1];
            if ($stage === 'final' && $ok && $code === 250) {
                $this->status = 'accepted';
            } elseif (!$ok && $code >= 400) {
                $this->status = $code < 500 ? 'transient' : 'permanent';
            }
        }
        return $ok;
    }

    public function result(): array
    {
        return ['status'=>$this->status, 'stage'=>$this->stage];
    }
}
