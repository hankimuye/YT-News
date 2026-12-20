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

    public function __construct(private readonly \Closure $connect)
    {
        $this->Timelimit = 3;
    }

    protected function getSMTPConnection($host, $port = null, $timeout = 30, $options = [])
    {
        $this->stage = $port === 465 ? 'tls' : 'connect';
        return ($this->connect)($host, $port, $timeout, $options);
    }

    public function startTLS()
    {
        $this->stage = 'tls';
        return parent::startTLS();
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
