<?php
// Only the disposable CLI site can inject a capture into the signed Settings request.
if (PHP_SAPI !== 'cli' || !defined('H_ROOT') || getenv('YT_NEWS_DISPOSABLE') !== 'yes'
    || function_exists('mail') || function_exists('stream_socket_client') || function_exists('fsockopen')) {
    exit(126);
}
require_once ABSPATH . WPINC . '/PHPMailer/PHPMailer.php';
require_once ABSPATH . WPINC . '/PHPMailer/Exception.php';
require_once ABSPATH . WPINC . '/class-wp-phpmailer.php';

final class NewsCaptureMailer extends WP_PHPMailer
{
    public array $messages = [];

    public function postSend()
    {
        $this->messages[] = $this->getSentMIMEMessage();
        if (CAPTURE_CASE === 'lost') { throw new RuntimeException('Lost reply'); }
        return true;
    }
}

add_action('admin_post_yt_news_delivery_test', static function () {
    $report = ['calls'=>0, 'captures'=>0];
    register_shutdown_function(static function () use (&$report) {
        echo json_encode($report, JSON_THROW_ON_ERROR);
    });
    // Drop either the first reservation or the outcome update after postSend.
    add_filter('query', static function ($sql) use (&$report) {
        if (str_contains($sql, "'yt_news_test_receipts_v1'") && (
            (CAPTURE_CASE === 'reserve' && str_starts_with($sql, 'INSERT INTO '))
            || (CAPTURE_CASE === 'write' && $report['captures'] && str_starts_with($sql, 'UPDATE '))
        )) {
            $report['write_failed'] = true;
            return $sql . ' AND 0=1';
        }
        return $sql;
    });
    \YTNews\DeliverySettings::test(static function ($settings, $mail, $to, $id, $issued) use (&$report) {
        global $phpmailer;
        ++$report['calls'];
        if ($settings['route'] !== 'wordpress') { throw new RuntimeException('Wrong route'); }
        if (CAPTURE_CASE === 'overlap') {
            // Repeat the same POST while the first request still has no result.
            $report['overlap'] = \YTNews\DeliveryTest::run($settings, static function () use (&$report) {
                ++$report['calls'];
                return ['status'=>'captured'];
            });
        }
        if (CAPTURE_CASE === 'changed') {
            add_filter('wp_mail', static fn($fields)=>array_replace($fields, ['subject'=>'Changed']));
        }
        $original = $phpmailer;
        $phpmailer = $target = new NewsCaptureMailer(true);
        try {
            $result = \YTNews\WordPressMail::test($mail, $to, $id, $issued, $target, \Closure::fromCallable('wp_mail'));
        } finally {
            $phpmailer = $original;
        }
        $report['status'] = $result['status'];
        $report['captures'] = count($target->messages);
        if (CAPTURE_CASE === 'overlap' && $target->messages) {
            $report['envelope'] = array_keys($target->getAllRecipientAddresses());
            $report['wire'] = base64_encode($target->messages[0]);
            $report['sample'] = $mail->profile + ['to'=>$to, 'id'=>$id,
                'html'=>base64_encode($mail->html), 'text'=>base64_encode($mail->text)];
        }
        return $result;
    });
}, 9);
