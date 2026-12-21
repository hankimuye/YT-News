<?php
/** Disposable PHP process. Only the test server on loopback can accept this socket. */
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || defined('ABSPATH') || getenv('YT_NEWS_DISPOSABLE') !== 'yes'
    || function_exists('mail') || $argc !== 2) { exit(126); }
define('ABSPATH', realpath(getenv('YT_NEWS_WP_CORE')) . '/');
define('WPINC', 'wp-includes');
function __($s, $domain) { return $s; }
function esc_html__($s, $domain) { return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function wp_mail(...$args) { ++$GLOBALS['wp_calls']; throw new RuntimeException('Unexpected fallback'); }
foreach (['newsletter-content','newsletter-layout','newsletter-media','newsletter-profile',
    'email-html','email-text','newsletter-renderer','test-message','smtp-mail'] as $name) {
    require_once $argv[1] . '/yt-news/includes/class-' . $name . '.php';
}
require_once ABSPATH . WPINC . '/PHPMailer/PHPMailer.php';
$phpmailer = new PHPMailer\PHPMailer\PHPMailer(true);
$phpmailer->Subject = 'Ordinary WordPress mail';
$before = serialize($phpmailer);
$wp_calls = $opens = 0;
$args = json_decode(stream_get_contents(STDIN), true, 16, JSON_THROW_ON_ERROR);
$p = YTNews\NewsletterProfile::defaults('Tulpen aan zee — vóór de zomer 🌷', 'nl');
$p['sender'] = 'Tuinclub "De bij" • Édith';
$artifact = YTNews\NewsletterRenderer::render(['id'=>4, 'revision'=>7, 'theme'=>'5.0.59',
    'layout'=>YTNews\NewsletterLayout::sample('5.0.59'), 'profile'=>$p], [])['artifact'];
$id = 'f7657204-8984-4304-bb57-e5ba3b4587df';
$local = $args['local'];
$ca = $args['ca'];
$connect = static function ($host, $port, $timeout, $options) use (&$opens, $local, $ca) {
    ++$opens;
    if (!is_int($local) || $local < 1024 || $local > 65535
        || !in_array([$host,$port], [['smtp.example.invalid',587],['ssl://smtp.example.invalid',465]], true)
        || $options['ssl']['peer_name'] !== 'smtp.example.invalid' || !$options['ssl']['verify_peer']
        || !$options['ssl']['verify_peer_name'] || $options['ssl']['allow_self_signed']) {
        throw new RuntimeException('Unexpected connection');
    }
    $options['ssl']['cafile'] = $ca;
    // The adapter negotiates TLS under its deadline, including before the implicit greeting.
    $uri = 'tcp://127.0.0.1:' . $local;
    return @stream_socket_client($uri, $code, $reason, $timeout, STREAM_CLIENT_CONNECT, stream_context_create($options));
};
$budget = isset($args['budget_ms']) ? [$args['budget_ms']] : [];
$start = hrtime(true);
$result = YTNews\SmtpMail::test($artifact, $args['to'], $id, 1797595200, $args['host'], $args['port'],
    $args['username'], $args['password'], $connect, ...$budget);
$elapsed = (hrtime(true) - $start) / 1_000_000;
echo json_encode(['result'=>$result, 'elapsed_ms'=>$elapsed, 'opens'=>$opens, 'unchanged'=>$wp_calls === 0 && $before === serialize($phpmailer),
    'html'=>base64_encode($artifact->html), 'text'=>base64_encode($artifact->text), 'id'=>$id, 'to'=>$args['to']]
    + array_intersect_key($p, array_flip(['subject','sender','from','reply'])), JSON_THROW_ON_ERROR);
