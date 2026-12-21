<?php
/** Disposable backend exercise. Replace DNS and the socket opener before loading the installer. */
declare(strict_types=1);

use YTNews\NewsletterRenderer;
use YTNews\SmtpCredentials;
use YTNews\SmtpMail;
use YTNews\WordPressTrial;

if (PHP_SAPI !== 'cli' || defined('ABSPATH') || getenv('YT_NEWS_DISPOSABLE') !== 'yes' || $argc !== 2
    || function_exists('mail') || function_exists('dns_get_record') || function_exists('stream_socket_client')
    || ini_get('sendmail_path') !== '/bin/false' || ini_get('allow_url_fopen')) { exit(126); }

define('ABSPATH', realpath(getenv('YT_NEWS_WP_CORE')) . '/');
define('WPINC', 'wp-includes');
define('YT_NEWS_SMTP_KEY', base64_encode(random_bytes(32)));
const HOST = 'smtp.example.org';
const REQUEST_ID = 'f7657204-8984-4304-bb57-e5ba3b4587df';
function __($s, $domain) { return $s; }
function esc_html__($s, $domain) { return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function wp_mail(...$args) { exit(125); }
function site_url($path) { return 'https://site.example.org/'; }
function get_current_blog_id() { return 1; }
function get_locale() { return 'en_US'; }
function wp_salt($scheme) { return 'offline test only'; }
$wpdb = (object) ['prefix'=>'wp_'];
$opens = $lookups = 0;
$args = json_decode(stream_get_contents(STDIN), true, 16, JSON_THROW_ON_ERROR);
$port = $args['port'];
$case = $args['case'];

// These declarations are conditional so PHP can check the disabled native functions above.
if (!function_exists('dns_get_record')) {
    function dns_get_record($host, $types) {
        global $lookups, $port, $case;
        if (++$lookups !== 1 || $host !== HOST . '.' || $types !== (DNS_A | DNS_AAAA)) { exit(124); }
        $v4 = ['type'=>'A', 'ip'=>'93.184.216.34'];
        $v6 = ['type'=>'AAAA', 'ipv6'=>'2606:2800:0220:0001:0248:1893:25C8:1946'];
        if ($case === 'resolver_error') { return false; }
        if ($case === 'private_answer') { return [$v4, ['type'=>'AAAA', 'ipv6'=>'fd00::1']]; }
        if ($case === 'incomplete_answer') { return [$v6, ['type'=>'A']]; }
        $alias = ['type'=>'CNAME', 'target'=>'relay.example.org'];
        // Verify the certificate against the configured name even through a CNAME.
        return $port === 587 ? [$alias, $v4, $v6] : [$v6, $v4];
    }
}
if (!function_exists('stream_socket_client')) {
    function stream_socket_client($uri, &$code, &$reason, $timeout, $flags, $context) {
        global $opens, $args, $port, $case;
        $expected = $port === 465 ? 'tcp://[2606:2800:220:1:248:1893:25c8:1946]:465' : 'tcp://93.184.216.34:587';
        $options = stream_context_get_options($context);
        if (++$opens !== 1 || $uri !== $expected || $timeout <= 0 || $timeout > 10 || $flags !== STREAM_CLIENT_CONNECT
            || $options['ssl']['peer_name'] !== HOST || !$options['ssl']['verify_peer']
            || !$options['ssl']['verify_peer_name'] || $options['ssl']['allow_self_signed']) { exit(123); }
        if ($case === 'offline') { return false; }
        $local = $args['local'];
        if (!is_int($local) || $local < 1024 || $local > 65535) { exit(122); }
        // Never open the requested URI. Only the ephemeral loopback capture can accept a socket.
        $socket = fsockopen('tcp://127.0.0.1', $local, $code, $reason, $timeout);
        $options['ssl']['cafile'] = $args['ca'];
        if (!$socket || !stream_context_set_options($socket, $options)) { exit(121); }
        return $socket;
    }
}

foreach (['newsletter-content','newsletter-layout','newsletter-media','newsletter-profile','email-html','email-text',
    'newsletter-renderer','test-message','smtp-mail','smtp-credentials','wordpress-trial'] as $name) {
    require_once $argv[1] . '/yt-news/includes/class-' . $name . '.php';
}
require_once ABSPATH . WPINC . '/PHPMailer/PHPMailer.php';
$phpmailer = new PHPMailer\PHPMailer\PHPMailer(true);
$phpmailer->Subject = 'Ordinary WordPress mail';
$siteValidator = static function () { exit(115); };
PHPMailer\PHPMailer\PHPMailer::$validator = $siteValidator;
$before = serialize($phpmailer);
$user = $args['username'];
$password = $args['password'];
$profile = SmtpCredentials::seal($port, $user, $password, HOST);
if (($profile['host'] ?? null) !== HOST || SmtpCredentials::state($profile) !== 'saved') { exit(120); }
$path = SmtpMail::path($profile);
if (!$path || $lookups || $opens) { exit(119); }
if ($case === 'legacy') {
    $profile = SmtpCredentials::seal($port, $user, $password);
    if (SmtpCredentials::state($profile) !== 'saved') { exit(118); }
} elseif ($case === 'host_changed') {
    $profile['host'] = 'another.example.org';
} elseif ($case === 'port_changed') {
    $profile['port'] = $port === 465 ? 587 : 465;
} elseif ($case === 'new_login') {
    $profile = SmtpCredentials::seal($port, $user, 'new login', HOST);
} elseif ($case === 'invalid_host') {
    foreach (['smtp.example.invalid','localhost','127.0.0.1','[::1]','smtp.example.org:587',
        'smtp://smtp.example.org', 'user@smtp.example.org', 'a.example.org;b.example.org', "smtp.example.org\r\n"] as $host) {
        if (SmtpMail::validHost($host)) { exit(117); }
    }
    $profile = [];
}
if (in_array($case, ['legacy','host_changed','port_changed','invalid_host'], true) && SmtpMail::path($profile)) {
    exit(116);
}
$source = $args['source'] ?? 'sample';
if (in_array($source, ['draft', 'campaign'], true)) {
    $record = ['id'=>22, 'revision'=>3, 'theme'=>'5.0.59', 'layout'=>YTNews\NewsletterLayout::starter('5.0.59'),
        'profile'=>YTNews\NewsletterProfile::defaults('Winter reading list')];
    $record['layout']->children[0]->children[0]->children[0]->children[0]->props->content = 'After the snow';
    if ($source === 'campaign') {
        $record['profile'] = YTNews\NewsletterProfile::defaults('Winterpost — editie één', 'nl');
    }
    $preview = NewsletterRenderer::render($record, [])['artifact'];
    if ($source === 'campaign') {
        unset($record);
        $mail = NewsletterRenderer::campaignTrial($preview, 'Renée de Wit', 'garden+news@example.org');
    } else {
        $mail = NewsletterRenderer::draftTrial($record, $preview, 'Renée de Wit', 'garden+news@example.org');
    }
} else {
    $mail = NewsletterRenderer::sample('Renée de Wit', 'garden+news@example.org', true);
}
// Only this CLI transport fixture constructs a reviewed trial. WordPress tests exercise both signed POSTs.
$class = new ReflectionClass(WordPressTrial::class);
$trial = $class->newInstanceWithoutConstructor();
$class->getConstructor()->invoke($trial, $mail, 'reader@example.net', REQUEST_ID, $path,
    $case === 'wrong_route' ? 'wordpress' : 'smtp');
$result = SmtpMail::single($trial, $profile);
echo json_encode(['result'=>$result, 'opens'=>$opens, 'lookups'=>$lookups,
    'unchanged'=>$before === serialize($phpmailer) && PHPMailer\PHPMailer\PHPMailer::$validator === $siteValidator,
    'id'=>REQUEST_ID,
    'html'=>base64_encode($mail->html), 'text'=>base64_encode($mail->text)], JSON_THROW_ON_ERROR);
