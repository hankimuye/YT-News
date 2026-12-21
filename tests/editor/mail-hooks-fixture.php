<?php
// Loaded after the disposable wordpress-trial-fixture.php recorder by mail-hooks-trial.py.
if (PHP_SAPI !== 'cli' || !defined('H_ROOT') || !defined('H_PHASE') || getenv('YT_NEWS_DISPOSABLE') !== 'yes'
    || !defined('HOOK_CASE') || !defined('TRIAL_CASE') || function_exists('stream_socket_client')
    || function_exists('fsockopen') || function_exists('socket_connect') || ini_get('sendmail_path') !== '/bin/false'
    || ini_get('allow_url_fopen') || !(new ReflectionFunction('mail'))->isUserDefined()) { exit(126); }

function yt_news_record_event(string $event): void
{
    if (H_PHASE !== 'post' || is_link(H_ROOT . '/hook-events')
        || !file_put_contents(H_ROOT . '/hook-events', $event . "\n", FILE_APPEND | LOCK_EX)) { exit(125); }
}

if (HOOK_CASE === 'preempt') {
    add_filter('pre_wp_mail', static function () { exit(124); });
}
add_filter('wp_mail', static function ($args) {
    yt_news_record_event('wp_mail');
    switch (HOOK_CASE) {
        case 'redirect': $args['to'] = ['different@example.net']; break;
        case 'copy': $args['headers'][] = 'Cc: extra@example.net'; break;
        case 'remove': $args['to'] = []; break;
        case 'body': $args['message'] .= ' Unapproved addition.'; break;
    }
    return $args;
}, 50);

add_filter('wp_mail_from', static function ($from) {
    yt_news_record_event('from');
    return HOOK_CASE === 'forced' ? 'fixed@example.org' : $from;
});
add_filter('wp_mail_from_name', static function ($name) {
    yt_news_record_event('name');
    return HOOK_CASE === 'forced' ? 'Fixed Sender' : $name;
});
foreach (['wp_mail_content_type', 'wp_mail_charset'] as $name) {
    add_filter($name, static function ($value) {
        yt_news_record_event(current_filter());
        return $value;
    });
}
foreach (['wp_mail_succeeded', 'wp_mail_failed'] as $name) {
    add_action($name, static function () { yt_news_record_event(current_filter()); });
}

if (HOOK_CASE === 'nested') {
    add_action('wp_mail_succeeded', static function ($args) {
        if ($args['subject'] !== 'Nested') { wp_mail('notice@example.org', 'Nested', 'Routine alert'); }
    });
}
add_action('phpmailer_init', static function ($mailer) {
    $dispatch = (bool)$mailer->getToAddresses();
    if (($_POST['step'] ?? '') === 'review' && ($dispatch || $mailer->getCcAddresses() || $mailer->getBccAddresses()
        || $mailer->Body !== '' || $mailer->AltBody !== '')) { exit(123); }
    yt_news_record_event($dispatch ? 'dispatch' : 'prepare');
    if ($dispatch && HOOK_CASE === 'bcc') { $mailer->addBCC('extra@example.net'); }
    if ($dispatch && HOOK_CASE === 'sender') { $mailer->From = 'other@example.org'; }
    if (!str_starts_with(HOOK_CASE, 'smtp-')) { return; }
    if ($dispatch && HOOK_CASE === 'smtp-fallback') { return; }
    $mailer->isSMTP();
    $mailer->Host = $dispatch && HOOK_CASE === 'smtp-host' ? 'other.example.org' : 'smtp.example.org';
    $mailer->Port = 587;
    $mailer->SMTPSecure = $dispatch && HOOK_CASE === 'smtp-encryption' ? '' : 'tls';
    $mailer->SMTPAuth = true;
    $mailer->Username = $dispatch && HOOK_CASE === 'smtp-account' ? 'changed-user' : 'hook-user';
    $mailer->Password = 'hook-password';
    require_once ABSPATH . WPINC . '/PHPMailer/SMTP.php';
    $mailer->setSMTPInstance(new class extends \PHPMailer\PHPMailer\SMTP {
        public function connect($host, $port = null, $timeout = 30, $options = [])
        {
            // Any SMTP attempt in these cases violates the approved transport.
            exit(122);
        }
    });
});
