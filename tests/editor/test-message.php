<?php
/** M03g. Offline MIME capture using a real preview and a fixed synthetic nomination. */
declare(strict_types=1);

use YTNews\EmailArtifact;
use YTNews\NewsletterLayout;
use YTNews\NewsletterProfile;
use YTNews\NewsletterRenderer;
use YTNews\TestMessage;

if (PHP_SAPI !== 'cli' || defined('ABSPATH')) { exit(2); }
define('ABSPATH', __DIR__);
function __($s, $domain) { return $s; }
function esc_html__($s, $domain) { return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
foreach (['newsletter-content', 'newsletter-layout', 'newsletter-media', 'newsletter-profile',
    'email-html', 'email-text', 'newsletter-renderer', 'test-message'] as $name) {
    require_once dirname(__DIR__, 2) . '/yt-news/includes/class-' . $name . '.php';
}

$count = 0;
function verify_message(bool $pass, string $name): void
{
    global $count;
    if (!$pass) { throw new RuntimeException('FAIL ' . $name); }
    ++$count;
    echo 'PASS ' . $name . PHP_EOL;
}

function decode_words(string $value): string
{
    $decoded = '';
    foreach (explode("\r\n ", $value) as $word) {
        if (strlen($word) > 75 || !preg_match('/\A=\?UTF-8\?B\?(.+)\?=\z/', $word, $match)
            || ($bytes = base64_decode($match[1], true)) === false || !preg_match('//u', $bytes)) {
            throw new RuntimeException('Malformed or split UTF-8 encoded word');
        }
        $decoded .= $bytes;
    }
    return $decoded;
}

$mailbox = 'garden.test+1@example.invalid';
$request = '23d72b25-5ad8-4cde-8644-d01835ddcb6a';
$time = 1797595200;
$p = NewsletterProfile::defaults(str_repeat('🌺', 160), 'nl');
$p['sender'] = str_repeat('A', 38) . '🐝 Flóra, "De bij" & 박';
$p['from'] = 'flowers@sender.invalid';
$p['reply'] = 'garden@reply.invalid';
$artifact = NewsletterRenderer::render(['id'=>4, 'revision'=>7, 'theme'=>'5.0.59',
    'layout'=>NewsletterLayout::sample('5.0.59'), 'profile'=>$p], [])['artifact'];
verify_message($artifact instanceof EmailArtifact, 'render the Dutch preview with a maximum length subject');
$before = serialize($artifact);
$message = TestMessage::build($artifact, $mailbox, $request, $time);
verify_message($message !== '' && $message === TestMessage::build($artifact, $mailbox, $request, $time)
    && serialize($artifact) === $before, 'reproducible capture leaves the artifact untouched');
verify_message(!preg_match('/[^\x20-\x7e\r\n]|(?<!\r)\n|\r(?!\n)/', $message)
    && max(array_map('strlen', explode("\r\n", $message))) <= 76, 'ASCII wire format with CRLF and bounded lines');
[$headers, $body] = explode("\r\n\r\n", $message, 2);
verify_message(str_contains($headers, "Date: Fri, 18 Dec 2026 12:00:00 +0000\r\n")
    && str_contains($headers, "Message-ID: <$request@example.invalid>\r\n")
    && str_contains($headers, "X-YT-News-Test: capture-only\r\n"), 'UTC capture date, request identity and test label');
verify_message(substr_count($headers, "\r\nTo: ") === 1 && str_contains($headers, "\r\nTo: $mailbox\r\n")
    && !preg_match('/^(?:Cc|Bcc|List-Unsubscribe|Resent-To):/im', $headers), 'exactly one nominated recipient');
verify_message(preg_match('/^Subject: (.+?)\r\n(?! )/ms', $headers, $match) === 1
    && decode_words($match[1]) === $p['subject'], 'subject retains every complete Unicode character');
verify_message(preg_match('/^From: (.+?)\r\n <([^>]+)>\r\n/ms', $headers, $match) === 1
    && decode_words($match[1]) === $p['sender'] && $match[2] === $p['from']
    && str_contains($headers, "\r\nReply-To: " . $p['reply'] . "\r\n"), 'encoded sender and distinct reply address');
verify_message(preg_match('/MIME-Version: 1\.0\r\nContent-Type: multipart\/alternative;\r\n boundary="([^"]{1,70})"\z/',
    $headers, $match) === 1, 'one multipart alternative with a legal boundary length');
$parts = explode('--' . $match[1], $body);
verify_message(count($parts) === 4 && $parts[0] === '' && $parts[3] === "--\r\n", 'two parts and closing boundary');
foreach ([1=>'plain', 2=>'html'] as $i=>$format) {
    [$part, $payload] = explode("\r\n\r\n", $parts[$i], 2);
    verify_message($part === "\r\nContent-Type: text/$format; charset=UTF-8\r\nContent-Transfer-Encoding: base64"
        && base64_decode($payload, true) === ($format === 'plain' ? $artifact->text : $artifact->html),
        "$format bytes match the inert preview exactly");
}
verify_message(TestMessage::validMailbox(str_repeat('z', 64) . '@example.invalid'), '64-byte local part');
foreach (['empty'=>'', 'live domain'=>'a@example.com', 'other domain'=>'a@other.invalid',
    'subdomain'=>'a@sub.example.invalid', 'display name'=>"Name <$mailbox>", 'list'=>"$mailbox,$mailbox",
    'space'=>" $mailbox", 'line break'=>"$mailbox\r\nBcc: $mailbox", 'NUL'=>"$mailbox\0",
    'consecutive dots'=>'a..b@example.invalid', 'long local part'=>str_repeat('z', 65) . '@example.invalid'] as $name=>$bad) {
    verify_message(!TestMessage::validMailbox($bad) && TestMessage::build($artifact, $bad, $request, $time) === '',
        "reject nominee with $name");
}
foreach (['', "$request\r\nX-Fake: 1", str_replace('4cde', '1cde', $request), str_replace('8644', '0644', $request)] as $i=>$bad) {
    verify_message(TestMessage::build($artifact, $mailbox, $bad, $time) === '', "reject invalid request $i");
}
verify_message(TestMessage::build($artifact, $mailbox, $request, 0) === ''
    && TestMessage::build($artifact, $mailbox, $request, PHP_INT_MAX) === '', 'reject invalid capture date');
foreach (['sender', 'subject', 'from', 'reply'] as $name) {
    $changed = array_replace($p, [$name=>$p[$name] . "\r\nBcc: $mailbox"]);
    $bad = new EmailArtifact(4, 7, '5.0.59', $changed, [], $artifact->html, $artifact->text, []);
    verify_message(TestMessage::build($bad, $mailbox, $request, $time) === '', "reject $name header injection");
}
foreach (['html', 'text'] as $name) {
    $bad = new EmailArtifact(4, 7, '5.0.59', $p, [],
        $name === 'html' ? 'missing' : $artifact->html, $name === 'text' ? 'missing' : $artifact->text, []);
    verify_message(TestMessage::build($bad, $mailbox, $request, $time) === '', "reject missing $name markers");
}
echo "TEST MESSAGE: $count passed, 0 failed\n";
