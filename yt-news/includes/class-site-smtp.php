<?php
declare(strict_types=1);
namespace YTNews;

use PHPMailer\PHPMailer\PHPMailer;

if (!defined('ABSPATH')) { exit; }

/** WP Mail SMTP owns its connection. YT News only reviews its effective route and invokes wp_mail(). */
final class SiteSmtp
{
    public static function active(): bool
    {
        return function_exists('wp_mail_smtp') || defined('WPMS_PLUGIN_VER');
    }

    /** Other observers may coexist. Only this known pre_wp_mail callback can run before the guard. */
    private static function supportedHooks(object $processor, ?string &$reason): bool
    {
        global $wp_filter;
        if (has_filter('all')) { $reason = 'hook:all'; return false; }
        $mailer = $GLOBALS['phpmailer'] ?? null;
        if (!is_object($mailer) || $mailer::class !== \WPMailSMTP\MailCatcherV6::class) {
            $reason = 'custommailer';
            return false;
        }
        foreach ($wp_filter['pre_wp_mail']->callbacks ?? [] as $priority=>$entries) {
            foreach ($entries as $entry) {
                if ($priority !== PHP_INT_MAX || $entry['function'] !== [$processor, 'restore_mail_catcher']) {
                    $reason = 'extra:pre_wp_mail';
                    return false;
                }
            }
        }
        foreach ([
            ['wp_mail','capture_early_wp_mail_filter_call',-PHP_INT_MAX],
            ['wp_mail','capture_late_wp_mail_filter_call',PHP_INT_MAX],
            ['pre_wp_mail','restore_mail_catcher',PHP_INT_MAX],
            ['wp_mail_from','filter_mail_from_email',PHP_INT_MAX],
            ['wp_mail_from_name','filter_mail_from_name',PHP_INT_MAX],
            ['phpmailer_init','phpmailer_init',10],
        ] as [$hook,$method,$priority]) {
            if (has_filter($hook, [$processor,$method]) !== $priority) { $reason = 'integration'; return false; }
        }
        return true;
    }

    /** Bind the account without copying its credentials into the approval or asking for its password. */
    private static function connection(?string &$reason): ?array
    {
        if (wp_mail_smtp()->is_blocked()) { $reason = 'paused'; return null; }
        if (has_filter('wp_mail_smtp_mail_catcher_send_enqueue_email')) { $reason = 'queue'; return null; }
        $connection = wp_mail_smtp()->get_connections_manager()->get_mail_connection();
        if ($connection->get_mailer_slug() !== 'smtp') { $reason = 'provider'; return null; }
        $options = $connection->get_options();
        $host = (string)$options->get('smtp', 'host');
        $port = (int)$options->get('smtp', 'port');
        $encryption = $options->get('smtp', 'encryption');
        if (!filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) || $port < 1 || $port > 65535
            || !in_array($encryption, ['tls','ssl'], true)) { $reason = 'tls'; return null; }
        $from = (string)$options->get('mail', 'from_email');
        $sender = (string)$options->get('mail', 'from_name');
        $lockFrom = (bool)$options->get('mail', 'from_email_force');
        $lockName = (bool)$options->get('mail', 'from_name_force');
        if (($lockFrom && !NewsletterProfile::previewAddress($from)) || ($lockName && !NewsletterProfile::senderName($sender))) {
            $reason = 'identity';
            return null;
        }
        $auth = (bool)$options->get('smtp', 'auth');
        $account = $auth ? hash_hmac('sha256', (string)$options->get('smtp', 'user'), wp_salt('nonce')) : '';
        return compact('auth','account','host','port','encryption','from','sender','lockFrom','lockName') + [
            'id'=>$connection->get_id(),
            'return'=>(bool)$options->get('mail', 'return_path'),
        ];
    }

    public static function profile(?string &$reason = null): ?array
    {
        $reason = 'integration';
        try {
            if (!defined('WPMS_PLUGIN_VER') || !defined('WPMS_PLUGIN_DIR')
                || !class_exists(\WPMailSMTP\MailCatcherV6::class, false)
                || (new \ReflectionFunction('wp_mail'))->getFileName() !== realpath(ABSPATH . WPINC . '/pluggable.php')
                || !self::supportedHooks(wp_mail_smtp()->get_processor(), $reason)) { return null; }
            $config = self::connection($reason);
            if (!$config) { return null; }
            $files = [];
            foreach ([\WPMailSMTP\MailCatcherV6::class=>WPMS_PLUGIN_DIR . 'src/MailCatcherV6.php',
                \WPMailSMTP\MailCatcherTrait::class=>WPMS_PLUGIN_DIR . 'src/MailCatcherTrait.php',
                PHPMailer::class=>ABSPATH . WPINC . '/PHPMailer/PHPMailer.php',
                \PHPMailer\PHPMailer\SMTP::class=>ABSPATH . WPINC . '/PHPMailer/SMTP.php'] as $class=>$file) {
                if ((new \ReflectionClass($class))->getFileName() !== realpath($file)
                    || !($digest = @hash_file('sha256', $file))) { return null; }
                $files[] = $digest;
            }
            $key = wp_salt('nonce');
            $path = hash_hmac('sha256', serialize(['wp-mail-smtp', WPMS_PLUGIN_VER, $config,
                WordPressMail::hooks($key), $files]), $key);
            $reason = null;
            return $config + ['path'=>$path];
        } catch (\Throwable) { return null; }
    }

    /** Check the transport WP Mail SMTP actually selected, including its configured return path. */
    public static function matches(PHPMailer $mailer, array $config, string $from): bool
    {
        $ssl = $mailer->SMTPOptions['ssl'] ?? [];
        return $mailer->Mailer === 'smtp' && $mailer->Host === $config['host'] && (int)$mailer->Port === $config['port']
            && $mailer->SMTPSecure === $config['encryption'] && (bool)$mailer->SMTPAuth === $config['auth']
            && (!$config['auth'] || hash_equals($config['account'], hash_hmac('sha256', $mailer->Username, wp_salt('nonce'))))
            && $mailer->Sender === ($config['return'] ? $from : '') && !$mailer->SMTPKeepAlive
            && ($ssl['verify_peer'] ?? true) === true && ($ssl['verify_peer_name'] ?? true) === true
            && !($ssl['allow_self_signed'] ?? false) && ($ssl['peer_name'] ?? $mailer->Host) === $mailer->Host;
    }

    public static function current(array $config): bool
    {
        $now = self::connection($reason);
        unset($config['path']);
        return $config === $now;
    }

    /** A fresh plugin mailer keeps the site's hooks, block setting and SMTP implementation in control. */
    public static function mailer(WordPressTrial $trial, array $config): PHPMailer
    {
        return new class($trial, $config) extends \WPMailSMTP\MailCatcherV6 {
            private bool $started = false;
            private bool $prepared = false;
            private bool $used = false;
            public bool $accepted = false;

            public function __construct(private readonly WordPressTrial $trial, private readonly array $config)
            {
                parent::__construct(true);
            }

            private function allowed(): bool
            {
                return !$this->used && SiteSmtp::matches($this, $this->config, $this->trial->mail->profile['from'])
                    && WordPressMail::envelope($this, $this->trial);
            }

            public function send()
            {
                if ($this->started || !$this->allowed() || !SiteSmtp::current($this->config)) { return false; }
                $this->started = true;
                $this->Timeout = 10;
                return parent::send();
            }

            public function preSend()
            {
                if (!$this->started || $this->prepared || !$this->allowed()) { return false; }
                return $this->prepared = parent::preSend();
            }

            public function postSend()
            {
                if (!$this->prepared || !$this->allowed() || !SiteSmtp::current($this->config)) { return false; }
                $this->used = true;
                if (!$this->trial->maySubmit()) { return false; }
                return $this->accepted = parent::postSend();
            }
        };
    }
}
