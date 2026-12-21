<?php
declare(strict_types=1);
namespace YTNews;

use PHPMailer\PHPMailer\PHPMailer;

if (!defined('ABSPATH')) { exit; }

/** Isolated captures and an explicitly confirmed one-recipient test of core WordPress mail. */
final class WordPressMail
{
    private const MAX_ATTEMPT_MS = 10_000;
    private const BLOCKED = ['status'=>'blocked', 'profile'=>null];
    private const UNCERTAIN = ['status'=>'uncertain', 'profile'=>null];

    /** Identify the WordPress mail callbacks in execution order, independent of object IDs. */
    public static function hooks(string $key): string
    {
        global $wp_filter, $wp_version;
        $parts = [get_current_blog_id(), $wp_version, PHPMailer::VERSION];
        $files = [];
        $describe = static function (callable $callback) use (&$files): array {
            $fn = new \ReflectionFunction(\Closure::fromCallable($callback));
            $file = $fn->getFileName();
            if ($file && !isset($files[$file])) {
                if (!stream_is_local($file) || !is_file($file) || !($files[$file] = @hash_file('sha256', $file))) {
                    throw new \RuntimeException('Unknown mail callback.');
                }
            }
            return [$fn->getClosureScopeClass()?->getName(), $fn->getName(), $file, $fn->getStartLine()];
        };
        $parts[] = $describe('wp_mail');
        foreach (['wp_mail','pre_wp_mail','wp_mail_from','wp_mail_from_name','wp_mail_content_type',
                  'wp_mail_charset','wp_mail_embed_args','phpmailer_init','wp_mail_failed','wp_mail_succeeded'] as $name) {
            foreach ($wp_filter[$name]->callbacks ?? [] as $priority=>$callbacks) {
                foreach ($callbacks as $callback) {
                    $parts[] = [$name, $priority, $callback['accepted_args'], $describe($callback['function'])];
                }
            }
        }
        return hash_hmac('sha256', serialize([$parts, $files]), $key);
    }

    /** Compare the effective route after plugins run. Never read a site mail password or signing key. */
    private static function route(PHPMailer $mailer, string $key): string
    {
        $tls = array_intersect_key($mailer->SMTPOptions['ssl'] ?? [], array_flip([
            'peer_name', 'verify_peer', 'verify_peer_name', 'allow_self_signed', 'crypto_method',
            'cafile', 'capath', 'peer_fingerprint', 'SNI_enabled',
        ]));
        return hash_hmac('sha256', serialize([
            $mailer::class, $mailer->Mailer, $mailer->From, $mailer->Sender, $mailer->Hostname,
            $mailer->Host, $mailer->Port, $mailer->Helo, $mailer->SMTPSecure, $mailer->SMTPAutoTLS,
            $mailer->SMTPAuth, $mailer->AuthType, $mailer->Username, $tls, $mailer->Timeout,
            $mailer->SMTPKeepAlive, $mailer->Sendmail, $mailer->UseSendmailOptions,
            $mailer->DKIM_domain, $mailer->DKIM_selector, $mailer->DKIM_identity,
            ini_get('sendmail_path'), ini_get('SMTP'), ini_get('smtp_port'),
        ]), $key);
    }

    private static function alternatives(PHPMailer $mailer, EmailArtifact|ConfirmationMessage $mail, string $id,
        int $issued, bool $trial = false): void
    {
        // WordPress removes quotes when it parses the From header.
        $mailer->FromName = $mail->profile['sender'];
        $mailer->AltBody = $mail->text;
        $mailer->isHTML(true);
        $mailer->Body = $mail->html;
        $mailer->Encoding = PHPMailer::ENCODING_BASE64;
        $domain = $trial ? explode('@', $mail->profile['from'], 2)[1] : 'example.invalid';
        $mailer->MessageID = '<' . $id . '@' . $domain . '>';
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

    /** A fresh isolated capture establishes a comparison profile. It never authorizes live mail. */
    public static function test(
        EmailArtifact|ConfirmationMessage $mail, string $to, string $id, int $issued, PHPMailer $target, \Closure $capture,
        ?array $expected = null, int $budgetMs = self::MAX_ATTEMPT_MS
    ): array
    {
        global $phpmailer;
        if ($budgetMs < 1 || $budgetMs > self::MAX_ATTEMPT_MS || $phpmailer !== $target
            || !TestMessage::valid($mail, $to, $id, $issued)) { return self::BLOCKED; }
        return self::submit($mail, $to, $id, $issued, $target, $capture, $expected, $budgetMs, false);
    }

    /** A preempting plugin could deliver before phpmailer_init. Never probe an unknown path with a real message. */
    public static function nativePath(?string &$reason = null): ?string
    {
        global $wp_filter;
        $reason = null;
        try {
            if (!function_exists('mail')) { $reason = 'php'; return null; }
            if (!function_exists('wp_mail')) { $reason = 'wordpress'; return null; }
            foreach (['all','pre_wp_mail','wp_mail_from','wp_mail_from_name','wp_mail_content_type',
                'wp_mail_charset','wp_mail_embed_args','phpmailer_init','wp_mail_failed','wp_mail_succeeded'] as $name) {
                if (has_filter($name)) { $reason = 'hook:' . $name; return null; }
            }
            foreach ($wp_filter['wp_mail']->callbacks ?? [] as $callbacks) {
                foreach ($callbacks as $callback) {
                    if ($callback['function'] !== 'wp_staticize_emoji_for_email') { $reason = 'hook:wp_mail'; return null; }
                }
            }
            $core = ABSPATH . WPINC . '/';
            if ((new \ReflectionFunction('wp_mail'))->getFileName() !== realpath($core . 'pluggable.php')) {
                $reason = 'replaced';
                return null;
            }
            $files = [];
            foreach ([\PHPMailer\PHPMailer\Exception::class=>'PHPMailer/Exception.php',
                PHPMailer::class=>'PHPMailer/PHPMailer.php', \WP_PHPMailer::class=>'class-wp-phpmailer.php'] as $class=>$file) {
                if (!is_readable($core . $file)) { $reason = 'unreadable:' . basename($file); return null; }
                if (!class_exists($class, false)) { require_once $core . $file; }
                if ((new \ReflectionClass($class))->getFileName() !== realpath($core . $file)) {
                    $reason = 'class:' . basename($file);
                    return null;
                }
                $digest = @hash_file('sha256', $core . $file);
                if (!$digest) { $reason = 'digest:' . basename($file); return null; }
                $files[] = $digest;
            }
            $key = wp_salt('nonce');
            return hash_hmac('sha256', serialize([self::hooks($key), $files, PHP_VERSION,
                ini_get('sendmail_path'), ini_get('sendmail_from'), ini_get('mail.force_extra_parameters'),
                ini_get('SMTP'), ini_get('smtp_port')]), $key);
        } catch (\Throwable) {
            $reason = 'verification';
            return null;
        }
    }

    /** Check the completed two-part message again immediately before transport. */
    public static function envelope(PHPMailer $mailer, WordPressTrial $trial): bool
    {
        $mail = $trial->mail;
        return $mailer->getToAddresses() === [[$trial->to, '']] && !$mailer->getCcAddresses()
            && !$mailer->getBccAddresses() && !$mailer->getAttachments()
            && array_values($mailer->getReplyToAddresses()) === [[$mail->profile['from'], '']]
            && $mailer->getCustomHeaders() === [['X-YT-News-Test', 'single-recipient']]
            && $mailer->From === $mail->profile['from'] && $mailer->FromName === $mail->profile['sender']
            && $mailer->Subject === $mail->profile['subject'] && $mailer->AltBody === $mail->text
            && $mailer->Body === $mail->html && !$mailer->SingleTo
            && $mailer->Ical === '' && $mailer->ConfirmReadingTo === '';
    }

    private static function nativeMailer(WordPressTrial $trial): PHPMailer
    {
        return new class($trial) extends \WP_PHPMailer {
            private bool $used = false;
            public function __construct(private readonly WordPressTrial $trial) { parent::__construct(true); }

            public function postSend()
            {
                if ($this->used || $this->Mailer !== 'mail' || $this->Sender !== ''
                    || !WordPressMail::envelope($this, $this->trial)) { return false; }
                $this->used = true;
                return parent::postSend();
            }
        };
    }

    /** Recheck the approved path. Never fall back to another transport or reuse the site's mailer. */
    public static function single(WordPressTrial $trial): string
    {
        $plugin = null;
        if ($trial->method === 'plugin') {
            $plugin = SiteSmtp::profile();
            if (!$plugin || $plugin['path'] !== $trial->path) { return 'test_failed'; }
        } elseif ($trial->method !== 'wordpress' || SiteSmtp::active() || self::nativePath() !== $trial->path) {
            return 'test_failed';
        }
        $hadMailer = array_key_exists('phpmailer', $GLOBALS);
        $previous = $GLOBALS['phpmailer'] ?? null;
        $validator = PHPMailer::$validator;
        try {
            $target = $plugin ? SiteSmtp::mailer($trial, $plugin) : self::nativeMailer($trial);
            $GLOBALS['phpmailer'] = $target;
            if (!$plugin) { PHPMailer::$validator = static fn($address)=>(bool)is_email($address); }
            $reply = self::submit($trial->mail, $trial->to, $trial->request, time(), $target,
                \Closure::fromCallable('wp_mail'), null, self::MAX_ATTEMPT_MS, true, $plugin);
            if ($plugin && $reply['status'] === 'accepted' && !$target->accepted) { return 'test_uncertain'; }
            return match ($reply['status']) {
                'accepted'=>'test_accepted', 'blocked'=>'test_failed', default=>'test_uncertain',
            };
        } finally {
            PHPMailer::$validator = $validator;
            if ($hadMailer) { $GLOBALS['phpmailer'] = $previous; } else { unset($GLOBALS['phpmailer']); }
        }
    }

    private static function submit(
        EmailArtifact|ConfirmationMessage $mail, string $to, string $id, int $issued, PHPMailer $target, \Closure $handoff,
        ?array $expected, int $budgetMs, bool $trial, ?array $plugin = null
    ): array
    {
        global $phpmailer;
        $deadline = hrtime(true) + $budgetMs * 1_000_000;
        try {
            $key = wp_salt('nonce');
            $hooks = self::hooks($key);
        } catch (\Throwable) {
            return self::BLOCKED;
        }
        if ($expected !== null && (($expected['hooks'] ?? null) !== $hooks
            || !CampaignAudiencePlan::hex($expected['mailer'] ?? null))) { return self::BLOCKED; }

        $p = $mail->profile;
        $headers = [
            'From: ' . $p['sender'] . ' <' . $p['from'] . '>',
            'Content-Type: text/plain; charset=UTF-8',
        ];
        if ($p['reply'] !== '') { $headers[] = 'Reply-To: ' . $p['reply']; }
        $labels = $trial ? [['X-YT-News-Test', 'single-recipient']] : TestMessage::labels($mail);
        foreach ($labels as [$name, $value]) { $headers[] = $name . ': ' . $value; }

        // Match our single message after WordPress has applied the site's mail filters.
        $route = null;
        $blocked = false;
        $scope = [...($GLOBALS['wp_current_filter'] ?? []), 'phpmailer_init'];
        $configure = static function (&$mailer) use (
            $target, $scope, $mail, $to, $p, $id, $issued, $key, $deadline, $expected, $labels, $trial, $plugin, &$route, &$blocked
        ): void {
            // A nested wp_mail() can reuse the same object from a different hook.
            if ($GLOBALS['wp_current_filter'] !== $scope) { return; }
            try {
                $current = $mailer === $target ? self::route($mailer, $key) : null;
            } catch (\Throwable) {
                $current = null;
            }
            if ($route !== null || $current === null || hrtime(true) >= $deadline
                || ($expected !== null && $expected['mailer'] !== $current)
                || $mailer->getCustomHeaders() !== $labels
                || ($plugin && !SiteSmtp::matches($mailer, $plugin, $p['from']))
                || ($trial && ((!$plugin && ($mailer->Mailer !== 'mail' || $mailer->Sender !== '')) || $mailer->Ical !== ''
                    || $mailer->ConfirmReadingTo !== '' || $mailer->SingleTo || $mailer->SMTPDebug))
                || $mailer->getToAddresses() !== [[$to, '']] || $mailer->getCcAddresses() || $mailer->getBccAddresses()
                || array_values($mailer->getReplyToAddresses()) !== ($p['reply'] === '' ? [] : [[$p['reply'], '']])
                || $mailer->getAttachments()
                || $mailer->From !== $p['from']
                || $mailer->FromName !== (($plugin['lockName'] ?? false) ? $p['sender'] : trim(str_replace('"', '', $p['sender'])))
                || $mailer->Subject !== $p['subject'] || $mailer->Body !== $mail->text || $mailer->AltBody !== ''
                || $mailer->ContentType !== 'text/plain' || strcasecmp($mailer->CharSet, 'UTF-8') !== 0) {
                $blocked = true;
                // Let WordPress unwind phpmailer_init before stopping this call to send().
                $mailer = new class extends PHPMailer {
                    public function send() { throw new \RuntimeException('WordPress mail test blocked.'); }
                };
                return;
            }
            self::alternatives($mailer, $mail, $id, $issued, $trial);
            $route = $current;
        };

        $prior = [];
        foreach (['FromName','Body','ContentType','AltBody','Encoding','MessageID','MessageDate'] as $field) {
            $prior[$field] = $target->$field;
        }
        add_action('phpmailer_init', $configure, PHP_INT_MAX);
        try {
            if (hrtime(true) >= $deadline) { return self::BLOCKED; }
            // Give WordPress the plain alternative first. Its default HTML filter
            // would replace emoji with external images before our MIME check.
            $ok = $handoff([$to], $p['subject'], $mail->text, $headers);
            if ($blocked) { return self::BLOCKED; }
            if (!$route || $ok !== true || hrtime(true) >= $deadline) { return self::UNCERTAIN; }
            return ['status'=>$trial ? 'accepted' : 'captured', 'profile'=>['hooks'=>$hooks, 'mailer'=>$route]];
        } catch (\Throwable) {
            return $blocked ? self::BLOCKED : self::UNCERTAIN;
        } finally {
            remove_action('phpmailer_init', $configure, PHP_INT_MAX);
            $phpmailer = $target;
            foreach ($prior as $field=>$value) { $target->$field = $value; }
        }
    }
}
