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
function site_url($path) { return $GLOBALS['args']['site'] ?? 'https://test.invalid/'; }
function get_current_blog_id() { return $GLOBALS['args']['blog'] ?? 1; }
foreach (['newsletter-content','newsletter-layout','newsletter-media','newsletter-profile',
    'email-html','email-text','newsletter-renderer','test-message','smtp-mail','smtp-credentials'] as $name) {
    require_once $argv[1] . '/yt-news/includes/class-' . $name . '.php';
}
require_once ABSPATH . WPINC . '/PHPMailer/PHPMailer.php';
$phpmailer = new PHPMailer\PHPMailer\PHPMailer(true);
$phpmailer->Subject = 'Ordinary WordPress mail';
$before = serialize($phpmailer);
$wp_calls = $opens = $lookups = 0;
$args = json_decode(stream_get_contents(STDIN), true, 16, JSON_THROW_ON_ERROR);
$wpdb = (object) ['prefix'=>$args['prefix'] ?? 'wp_'];
if (array_key_exists('profile', $args)) {
    define('YT_NEWS_SMTP_KEY', $args['key'] ?? '');
    $profile = $args['profile'];
} else {
    define('YT_NEWS_SMTP_KEY', base64_encode(random_bytes(32)));
    $profile = YTNews\SmtpCredentials::seal($args['port'], $args['username'], $args['password']) ?? [];
}
unset($args['username'], $args['password'], $args['key'], $args['profile']);
if (isset($args['sample'])) {
    // The Settings handler already rendered the sample. Preserve its exact revision and bytes.
    $sample = $args['sample'];
    $artifact = new YTNews\EmailArtifact($sample['draft'], $sample['revision'], $sample['theme'],
        $sample['profile'], $sample['images'], $sample['html'], $sample['text'], $sample['warnings']);
    if (!hash_equals($sample['digest'], $artifact->digest)) { throw new RuntimeException('Sample changed'); }
    $id = $args['id'];
    $issued = $args['issued'];
    unset($args['sample']);
    $preview = [];
} elseif (isset($args['confirmation'])) {
    foreach (['subscribers','local-consent','confirmation-message'] as $name) {
        require_once $argv[1] . '/yt-news/includes/class-' . $name . '.php';
    }
    // Only the isolated runner provides the source already checked by WordPress.
    $id = $args['id'];
    $issued = $args['confirmation']['issued'];
    $artifact = YTNews\ConfirmationMessage::prepare($args['confirmation'], $args['url'], $id);
    unset($args['confirmation'], $args['url']);
    $preview = [];
} else {
    $p = YTNews\NewsletterProfile::defaults('Tulpen aan zee — vóór de zomer 🌷', 'nl');
    $p['sender'] = 'Tuinclub "De bij" • Édith';
    $artifact = YTNews\NewsletterRenderer::render(['id'=>4, 'revision'=>7, 'theme'=>'5.0.59',
        'layout'=>YTNews\NewsletterLayout::sample('5.0.59'), 'profile'=>$p], [])['artifact'];
    $id = 'f7657204-8984-4304-bb57-e5ba3b4587df';
    $issued = 1797595200;
    $preview = ['html'=>base64_encode($artifact->html), 'text'=>base64_encode($artifact->text),
        'id'=>$id, 'to'=>$args['to']] + array_intersect_key($p, array_flip(['subject','sender','from','reply']));
}
$local = $args['local'];
$ca = $args['ca'];
// Synthetic answers only. A second lookup would switch to a private destination.
$resolve = static function ($host, $timeout) use (&$lookups, $args) {
    if (++$lookups !== 1) { return ['127.0.0.1']; }
    if ($host !== 'smtp.example.invalid' || $timeout <= 0 || $timeout > ($args['budget_ms'] ?? 10000) / 1000) {
        throw new RuntimeException('Unexpected lookup');
    }
    if (!empty($args['lookup_error'])) { throw new RuntimeException('Private resolver diagnostic'); }
    if (!empty($args['lookup_late'])) { usleep(200000); }
    return $args['answers'] ?? ['93.184.216.34'];
};
$expected = $args['port'] === 465 ? 'tcp://[2606:2800:220:1:248:1893:25c8:1946]:465' : 'tcp://93.184.216.34:587';
$connect = static function ($uri, $timeout, $options) use (&$opens, $local, $ca, $expected) {
    ++$opens;
    if (!is_int($local) || $local < 1024 || $local > 65535
        || $uri !== $expected || $timeout <= 0
        || $options['ssl']['peer_name'] !== 'smtp.example.invalid' || !$options['ssl']['verify_peer']
        || !$options['ssl']['verify_peer_name'] || $options['ssl']['allow_self_signed']) {
        throw new RuntimeException('Unexpected connection');
    }
    $options['ssl']['cafile'] = $ca;
    // Never open the synthetic URI. Only the disposable loopback capture can receive mail.
    return @stream_socket_client('tcp://127.0.0.1:' . $local, $code, $reason, $timeout,
        STREAM_CLIENT_CONNECT, stream_context_create($options));
};
$budget = isset($args['budget_ms']) ? [$args['budget_ms']] : [];
$start = hrtime(true);
$result = YTNews\SmtpCredentials::test($profile, $artifact, $args['to'], $id, $issued,
    $args['host'], $args['port'], $resolve, $connect, ...$budget);
$elapsed = (hrtime(true) - $start) / 1_000_000;
echo json_encode(['result'=>$result, 'elapsed_ms'=>$elapsed, 'opens'=>$opens, 'lookups'=>$lookups,
    'unchanged'=>$wp_calls === 0 && $before === serialize($phpmailer)] + $preview, JSON_THROW_ON_ERROR);
