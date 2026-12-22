<?php
declare(strict_types=1);
namespace YTNews;

use PHPMailer\PHPMailer\PHPMailer;

if (!defined('ABSPATH')) { exit; }

/** Isolated captures and approved one-recipient messages through WordPress mail. */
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
    public static function route(PHPMailer $mailer, string $key): string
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

    private static function alternatives(PHPMailer $mailer, EmailArtifact|ConfirmationMessage|OptInMail|NewsletterEnvelope $mail, string $id,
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
        $reason = null;
        try {
            if (!function_exists('wp_mail')) { $reason = 'wordpress'; return null; }
            foreach (['all','pre_wp_mail'] as $name) {
                if (has_filter($name)) { $reason = 'hook:' . $name; return null; }
            }
            // A replacement may implement a site-wide mail hold. Never substitute our own transport for it.
            $current = $GLOBALS['phpmailer'] ?? null;
            if ($current !== null && (!is_object($current) || get_class($current) !== \WP_PHPMailer::class)) {
                $reason = 'custommailer';
                return null;
            }
            if (!function_exists('mail') && !has_filter('phpmailer_init')) { $reason = 'php'; return null; }
            $core = ABSPATH . WPINC . '/';
            if ((new \ReflectionFunction('wp_mail'))->getFileName() !== realpath($core . 'pluggable.php')) {
                $reason = 'replaced';
                return null;
            }
            $files = [];
            foreach ([\PHPMailer\PHPMailer\Exception::class=>'PHPMailer/Exception.php',
                PHPMailer::class=>'PHPMailer/PHPMailer.php', \PHPMailer\PHPMailer\SMTP::class=>'PHPMailer/SMTP.php',
                \WP_PHPMailer::class=>'class-wp-phpmailer.php'] as $class=>$file) {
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
            require_once __DIR__ . '/class-wordpress-trial-mailer.php';
            $key = wp_salt('nonce');
            return hash_hmac('sha256', serialize([self::hooks($key), $files, PHP_VERSION,
                ini_get('sendmail_path'), ini_get('sendmail_from'), ini_get('mail.force_extra_parameters'),
                ini_get('SMTP'), ini_get('smtp_port')]), $key);
        } catch (\Throwable) {
            $reason = 'verification';
            return null;
        }
    }

    private static function singleHeaders(EmailArtifact|OptInMail|NewsletterEnvelope $mail): array
    {
        return $mail instanceof EmailArtifact ? [['X-YT-News-Test', 'single-recipient']] : [];
    }

    /** Check the completed two-part message again immediately before transport. */
    public static function envelope(PHPMailer $mailer, WordPressTrial $trial): bool
    {
        $mail = $trial->mail;
        return $mailer->getToAddresses() === [[$trial->to, '']] && !$mailer->getCcAddresses()
            && !$mailer->getBccAddresses() && !$mailer->getAttachments()
            && array_values($mailer->getReplyToAddresses()) === [[$mail->profile['reply'], '']]
            && $mailer->getCustomHeaders() === self::singleHeaders($mail)
            && $mailer->From === $mail->profile['from'] && $mailer->FromName === $mail->profile['sender']
            && $mailer->Subject === $mail->profile['subject'] && $mailer->AltBody === $mail->text
            && $mailer->Body === $mail->html && !$mailer->SingleTo
            && strcasecmp($mailer->CharSet, 'UTF-8') === 0 && $mailer->Encoding === PHPMailer::ENCODING_BASE64
            && in_array($mailer->ContentType, [PHPMailer::CONTENT_TYPE_TEXT_HTML, PHPMailer::CONTENT_TYPE_MULTIPART_ALTERNATIVE], true)
            && $mailer->MessageID === '<' . $trial->request . '@' . explode('@', $mail->profile['from'], 2)[1] . '>'
            && $mailer->Ical === '' && $mailer->ConfirmReadingTo === '';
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
        if (!$plugin && (has_filter('phpmailer_init') || has_filter('wp_mail_from') || has_filter('wp_mail_from_name'))) {
            // Recheck the approved route before wp_mail can expose the test message to an observer.
            $p = $trial->mail->profile;
            $review = WordPressTrialMailer::inspect($p['sender'], $p['from'], $problem);
            if (!$review || self::nativePath() !== $trial->path || !hash_equals($trial->transport, $review['transport'])
                || $review['sender'] !== $p['sender'] || $review['from'] !== $p['from']) { return 'test_failed'; }
        }
        $hadMailer = array_key_exists('phpmailer', $GLOBALS);
        $previous = $GLOBALS['phpmailer'] ?? null;
        $validator = PHPMailer::$validator;
        try {
            $target = $plugin ? SiteSmtp::mailer($trial, $plugin) : new WordPressTrialMailer($trial);
            $GLOBALS['phpmailer'] = $target;
            if (!$plugin) { PHPMailer::$validator = static fn($address)=>(bool)is_email($address); }
            $reply = self::submit($trial->mail, $trial->to, $trial->request, time(), $target,
                \Closure::fromCallable('wp_mail'), null, self::MAX_ATTEMPT_MS, true, $plugin, $trial->transport);
            if ($reply['status'] === 'accepted' && !$target->accepted) { return 'test_uncertain'; }
            return match ($reply['status']) {
                'accepted'=>'test_accepted', 'blocked'=>'test_failed', default=>'test_uncertain',
            };
        } finally {
            PHPMailer::$validator = $validator;
            if ($hadMailer) { $GLOBALS['phpmailer'] = $previous; } else { unset($GLOBALS['phpmailer']); }
        }
    }

    private static function submit(
        EmailArtifact|ConfirmationMessage|OptInMail|NewsletterEnvelope $mail, string $to, string $id, int $issued, PHPMailer $target, \Closure $handoff,
        ?array $expected, int $budgetMs, bool $trial, ?array $plugin = null,
        string $transport = ''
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
        $labels = $trial ? self::singleHeaders($mail) : TestMessage::labels($mail);
        foreach ($labels as [$name, $value]) { $headers[] = $name . ': ' . $value; }

        // Keep private confirmation and unsubscribe links out of the wp_mail arguments seen by loggers and status hooks.
        // The checked mailer receives both real bodies together, immediately before the final envelope check.
        $input = ($mail instanceof OptInMail || $mail instanceof NewsletterEnvelope) ? $p['subject'] : $mail->text;
        // Match our single message after WordPress has applied the site's mail filters.
        $route = null;
        $blocked = false;
        $scope = [...($GLOBALS['wp_current_filter'] ?? []), 'phpmailer_init'];
        $configure = static function (&$mailer) use (
            $target, $scope, $mail, $input, $to, $p, $id, $issued, $key, $deadline, $expected, $labels, $trial, $plugin, $transport, &$route, &$blocked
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
                || ($trial && !$plugin && $current !== $transport)
                || ($trial && ($mailer->Ical !== ''
                    || $mailer->ConfirmReadingTo !== '' || $mailer->SingleTo || $mailer->SMTPDebug))
                || $mailer->getToAddresses() !== [[$to, '']] || $mailer->getCcAddresses() || $mailer->getBccAddresses()
                || array_values($mailer->getReplyToAddresses()) !== ($p['reply'] === '' ? [] : [[$p['reply'], '']])
                || $mailer->getAttachments()
                || $mailer->From !== $p['from']
                || ($mailer->FromName !== trim(str_replace('"', '', $p['sender'])) && $mailer->FromName !== $p['sender'])
                || $mailer->Subject !== $p['subject'] || $mailer->Body !== $input || $mailer->AltBody !== ''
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
        // A logger can observe wp_mail arguments. Stop altered arguments before WordPress parses them.
        $preflight = static function ($result, $args) use ($target, $to, $p, $input, $headers, $scope, &$blocked) {
            if ($result !== null) { return $result; }
            $stack = $scope;
            $stack[count($stack) - 1] = 'pre_wp_mail';
            // A nested notification has no approval to use this mailer. Its outcome is independent.
            if ($GLOBALS['wp_current_filter'] !== $stack) { return false; }
            if (($GLOBALS['phpmailer'] ?? null) !== $target
                || ($args['to'] ?? null) !== [$to] || ($args['subject'] ?? null) !== $p['subject']
                || ($args['message'] ?? null) !== $input || ($args['headers'] ?? null) !== $headers
                || !empty($args['attachments']) || !empty($args['embeds'])) {
                $blocked = true;
                return false;
            }
            return null;
        };
        if ($trial) { add_filter('pre_wp_mail', $preflight, PHP_INT_MAX, 2); }
        add_action('phpmailer_init', $configure, PHP_INT_MAX);
        try {
            if (hrtime(true) >= $deadline) { return self::BLOCKED; }
            // Give WordPress the plain alternative first. Its default HTML filter
            // would replace emoji with external images before our MIME check.
            $ok = $handoff([$to], $p['subject'], $input, $headers);
            if ($blocked) { return $trial && $target->accepted ? self::UNCERTAIN : self::BLOCKED; }
            if (!$route || $ok !== true || hrtime(true) >= $deadline) { return self::UNCERTAIN; }
            return ['status'=>$trial ? 'accepted' : 'captured', 'profile'=>['hooks'=>$hooks, 'mailer'=>$route]];
        } catch (\Throwable) {
            return $blocked && (!$trial || !$target->accepted) ? self::BLOCKED : self::UNCERTAIN;
        } finally {
            remove_action('phpmailer_init', $configure, PHP_INT_MAX);
            if ($trial) { remove_filter('pre_wp_mail', $preflight, PHP_INT_MAX); }
            $phpmailer = $target;
            foreach ($prior as $field=>$value) { $target->$field = $value; }
        }
    }
}
