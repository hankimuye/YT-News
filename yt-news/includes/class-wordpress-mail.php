<?php
declare(strict_types=1);
namespace YTNews;

use PHPMailer\PHPMailer\PHPMailer;

if (!defined('ABSPATH')) { exit; }

/** Synthetic WordPress mail adapter. Only the offline fixture supplies a capture. */
final class WordPressMail
{
    private const MAX_ATTEMPT_MS = 10_000;
    private const BLOCKED = ['status'=>'blocked', 'profile'=>null];
    private const UNCERTAIN = ['status'=>'uncertain', 'profile'=>null];

    /** Identify the WordPress mail callbacks in execution order, independent of object IDs. */
    private static function hooks(string $key): string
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

    private static function alternatives(PHPMailer $mailer, EmailArtifact|ConfirmationMessage $mail, string $id, int $issued): void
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

    /** A fresh isolated capture establishes a comparison profile. It never authorizes live mail. */
    public static function test(
        EmailArtifact|ConfirmationMessage $mail, string $to, string $id, int $issued, PHPMailer $target, \Closure $capture,
        ?array $expected = null, int $budgetMs = self::MAX_ATTEMPT_MS
    ): array
    {
        global $phpmailer;
        $deadline = hrtime(true) + $budgetMs * 1_000_000;
        if ($budgetMs < 1 || $budgetMs > self::MAX_ATTEMPT_MS || $phpmailer !== $target
            || !TestMessage::valid($mail, $to, $id, $issued)) { return self::BLOCKED; }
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
        foreach (TestMessage::labels($mail) as [$name, $value]) { $headers[] = $name . ': ' . $value; }

        // Match our single message after WordPress has applied the site's mail filters.
        $route = null;
        $blocked = false;
        $scope = [...($GLOBALS['wp_current_filter'] ?? []), 'phpmailer_init'];
        $configure = static function (&$mailer) use (
            $target, $scope, $mail, $to, $p, $id, $issued, $key, $deadline, $expected, &$route, &$blocked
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
                || $mailer->getCustomHeaders() !== TestMessage::labels($mail)
                || $mailer->getToAddresses() !== [[$to, '']] || $mailer->getCcAddresses() || $mailer->getBccAddresses()
                || array_values($mailer->getReplyToAddresses()) !== ($p['reply'] === '' ? [] : [[$p['reply'], '']])
                || $mailer->getAttachments()
                || $mailer->From !== $p['from'] || $mailer->FromName !== trim(str_replace('"', '', $p['sender']))
                || $mailer->Subject !== $p['subject'] || $mailer->Body !== $mail->text || $mailer->AltBody !== ''
                || $mailer->ContentType !== 'text/plain' || strcasecmp($mailer->CharSet, 'UTF-8') !== 0) {
                $blocked = true;
                // Let WordPress unwind phpmailer_init before stopping this call to send().
                $mailer = new class extends PHPMailer {
                    public function send() { throw new \RuntimeException('WordPress mail test blocked.'); }
                };
                return;
            }
            self::alternatives($mailer, $mail, $id, $issued);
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
            $ok = $capture([$to], $p['subject'], $mail->text, $headers);
            if ($blocked) { return self::BLOCKED; }
            if (!$route || $ok !== true || hrtime(true) >= $deadline) { return self::UNCERTAIN; }
            return ['status'=>'captured', 'profile'=>['hooks'=>$hooks, 'mailer'=>$route]];
        } catch (\Throwable) {
            return $blocked ? self::BLOCKED : self::UNCERTAIN;
        } finally {
            remove_action('phpmailer_init', $configure, PHP_INT_MAX);
            $phpmailer = $target;
            foreach ($prior as $field=>$value) { $target->$field = $value; }
        }
    }
}
