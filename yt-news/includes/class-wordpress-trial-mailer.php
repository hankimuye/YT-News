<?php
declare(strict_types=1);
namespace YTNews;

use PHPMailer\PHPMailer\PHPMailer;

if (!defined('ABSPATH')) { exit; }

/** Loaded after verifying the WordPress libraries. The review instance cannot dispatch. */
final class WordPressTrialMailer extends \WP_PHPMailer
{
    private bool $started = false;
    private bool $prepared = false;
    private bool $used = false;
    private bool $connecting = false;
    public bool $accepted = false;

    public function __construct(private readonly ?WordPressTrial $trial = null)
    {
        parent::__construct(true);
    }

    /** Inspect sender and configuration hooks without a recipient, message, wp_mail() call or connection. */
    public static function inspect(string $sender, string $from, ?string &$reason): ?array
    {
        $reason = 'test_trial_setup';
        $had = array_key_exists('phpmailer', $GLOBALS);
        $previous = $GLOBALS['phpmailer'] ?? null;
        $validator = PHPMailer::$validator;
        try {
            $mailer = new self();
            $GLOBALS['phpmailer'] = $mailer;
            PHPMailer::$validator = static fn($address)=>(bool)is_email($address);
            $parsed = trim(str_replace('"', '', $sender));
            $address = apply_filters('wp_mail_from', $from);
            $name = apply_filters('wp_mail_from_name', $parsed);
            if (!is_string($address) || !is_string($name) || !NewsletterProfile::senderName($name)
                || !NewsletterProfile::previewAddress($address)) { return null; }
            $mailer->setFrom($address, $name, false);
            $mailer->isMail();
            $mailer->CharSet = 'UTF-8';
            $target = $mailer;
            do_action_ref_array('phpmailer_init', [&$target]);
            if ($target !== $mailer || ($GLOBALS['phpmailer'] ?? null) !== $mailer || $mailer->started
                || $mailer->getToAddresses() || $mailer->getCcAddresses() || $mailer->getBccAddresses()
                || $mailer->getReplyToAddresses() || $mailer->getAttachments() || $mailer->getCustomHeaders()
                || $mailer->Body !== '' || $mailer->AltBody !== '' || $mailer->Subject !== ''
                || !NewsletterProfile::senderName($mailer->FromName) || !NewsletterProfile::previewAddress($mailer->From)) {
                return null;
            }
            $reason = 'test_trial_transport';
            if (!$mailer->supported()) { return null; }
            $label = __('WordPress mail', 'yt-news');
            if ($mailer->Mailer === 'smtp') {
                $label .= ' · SMTP · ' . $mailer->Host . ':' . $mailer->Port
                    . ($mailer->SMTPSecure === 'tls' ? ' (STARTTLS)' : ' (TLS)');
            }
            return [
                'from'=>$mailer->From, 'sender'=>$mailer->FromName === $parsed ? $sender : $mailer->FromName,
                'transport'=>WordPressMail::route($mailer, wp_salt('nonce')), 'label'=>$label,
            ];
        } catch (\Throwable) {
            return null;
        } finally {
            PHPMailer::$validator = $validator;
            if ($had) { $GLOBALS['phpmailer'] = $previous; } else { unset($GLOBALS['phpmailer']); }
        }
    }

    private function supported(): bool
    {
        if ($this->SingleTo || $this->SMTPDebug || $this->SMTPKeepAlive || $this->Ical !== ''
            || $this->ConfirmReadingTo !== '' || !in_array($this->Sender, ['', $this->From], true)) { return false; }
        if ($this->Mailer === 'mail') { return function_exists('mail'); }
        $ssl = $this->SMTPOptions['ssl'] ?? [];
        return $this->Mailer === 'smtp' && is_string($this->Host)
            && filter_var($this->Host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false
            && (string)(int)$this->Port === (string)$this->Port && (int)$this->Port > 0 && (int)$this->Port <= 65535
            && in_array($this->SMTPSecure, ['tls','ssl'], true)
            && ($ssl['verify_peer'] ?? true) === true && ($ssl['verify_peer_name'] ?? true) === true
            && !($ssl['allow_self_signed'] ?? false) && ($ssl['peer_name'] ?? $this->Host) === $this->Host;
    }

    private function allowed(): bool
    {
        return $this->trial !== null && !$this->used && $this->supported()
            && WordPressMail::envelope($this, $this->trial)
            && hash_equals($this->trial->transport, WordPressMail::route($this, wp_salt('nonce')));
    }

    public function send()
    {
        if ($this->started) { return false; }
        $this->started = true;
        if (!$this->allowed()) { return false; }
        return parent::send();
    }

    public function preSend()
    {
        if (!$this->started || $this->prepared || !$this->allowed()) { return false; }
        return $this->prepared = parent::preSend();
    }

    public function postSend()
    {
        if (!$this->prepared || !$this->allowed()) { return false; }
        $this->used = true;
        if (!$this->trial->maySubmit()) { return false; }
        $this->connecting = $this->Mailer === 'smtp';
        $this->Timeout = min(10, max(1, (int)$this->Timeout));
        return $this->accepted = parent::postSend();
    }

    public function smtpConnect($options = null)
    {
        if (!$this->connecting) { return false; }
        $this->connecting = false;
        return parent::smtpConnect($options);
    }
}
