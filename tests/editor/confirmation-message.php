<?php
/** Validate the confirmation capture without loading WordPress or accessing a database. */
declare(strict_types=1);

use YTNews\ConfirmationMessage;
use YTNews\TestMessage;

if (PHP_SAPI !== 'cli' || defined('ABSPATH')) { exit(2); }
define('ABSPATH', __DIR__);
foreach (['subscribers', 'local-consent', 'confirmation-message', 'test-message'] as $file) {
    require_once dirname(__DIR__, 2) . '/yt-news/includes/class-' . $file . '.php';
}

$count = 0;
function check_message(bool $ok, string $name): void
{
    global $count;
    if (!$ok) { throw new RuntimeException('FAIL ' . $name); }
    ++$count;
    echo 'PASS ' . $name . PHP_EOL;
}

$source = [
    'title'=>'Kust & Zee — "Urk" 🐚', 'controller'=>"L'été & De Dijk",
    'email'=>'subscriber+42@city.example.invalid', 'locale'=>'en', 'issued'=>1797595200,
    'expires'=>'2026-12-20 12:00:00', 'notice'=>'Never copy this into the message.',
];
$request = '23d72b25-5ad8-4cde-8644-d01835ddcb6a';
$prefix = 'https://fixture.example.invalid/site/wp-admin/admin-post.php?action=yt_news_fixture_confirmation#';
$url = $prefix . str_repeat('cAb9-_', 36);
foreach (['en'=>['[Test] Review your subscription','Review subscription','No email was sent.'],
          'nl'=>['[Test] Controleer je aanmelding','Aanmelding bekijken','Er is geen e-mail verstuurd.']] as $locale=>$copy) {
    [$subject, $action, $test] = $copy;
    $data = array_replace($source, ['locale'=>$locale]);
    $message = ConfirmationMessage::build($data, $url, $request);
    check_message($message !== '' && $message === ConfirmationMessage::build($data, $url, $request),
        "$locale deterministic capture");
    check_message(!preg_match('/[^\x20-\x7e\r\n]|(?<!\r)\n|\r(?!\n)/', $message)
        && max(array_map('strlen', explode("\r\n", $message))) <= 76, "$locale CRLF and bounded ASCII lines");
    [$headers, $body] = explode("\r\n\r\n", $message, 2);
    check_message(str_contains($headers, "Date: Fri, 18 Dec 2026 12:00:00 +0000\r\n")
        && str_contains($headers, "Message-ID: <$request@example.invalid>\r\n")
        && str_contains($headers, "Subject: $subject\r\n"), "$locale fixed subject, UTC time and request ID");
    check_message(str_contains($headers, "From: YT News <confirmation@example.invalid>\r\n")
        && str_contains($headers, "X-YT-News-Test: capture-only\r\nX-YT-News-Purpose: confirmation\r\n")
        && substr_count($headers, "\r\nTo: ") === 1 && str_contains($headers, "To: " . $source['email'] . "\r\n")
        && !preg_match('/^(?:Cc|Bcc|List-Unsubscribe|Reply-To|Resent-To):/im', $headers)
        && !str_contains($headers, 'https://'), "$locale single nominee, fixed sender and offline confirmation labels");
    check_message(preg_match('/MIME-Version: 1\.0\r\nContent-Type: multipart\/alternative;\r\n boundary="([^"]{1,70})"\z/',
        $headers, $match) === 1, "$locale multipart alternative");
    $parts = explode('--' . $match[1], $body);
    check_message(count($parts) === 4 && $parts[0] === '' && $parts[3] === "--\r\n", "$locale two parts only");
    foreach ([1=>'plain', 2=>'html'] as $i=>$type) {
        [$part, $encoded] = explode("\r\n\r\n", $parts[$i], 2);
        $bytes = base64_decode($encoded, true);
        check_message($part === "\r\nContent-Type: text/$type; charset=UTF-8\r\nContent-Transfer-Encoding: base64"
            && is_string($bytes) && preg_match('//u', $bytes) === 1, "$locale $type base64 UTF-8");
        check_message(substr_count($bytes, $url) === 1 && substr_count($bytes, 'https://') === 1
            && str_contains($bytes, $action) && str_contains($bytes, $test)
            && str_contains($bytes, $source['expires'] . ' UTC')
            && !str_contains($bytes, $source['email']) && !str_contains($bytes, $source['notice']),
            "$locale $type single review link, expiry and test notice with no recipient or hidden content");
        if ($type === 'plain') {
            check_message(str_contains($bytes, $source['title']) && str_contains($bytes, $source['controller'])
                && str_contains($bytes, "\r\n$url\r\n"), "$locale plain text preserves punctuation and complete link");
        } else {
            check_message(str_contains($bytes, '<html lang="' . $locale . '">')
                && str_contains($bytes, 'Kust &amp; Zee — &quot;Urk&quot; 🐚')
                && str_contains($bytes, 'L&apos;été &amp; De Dijk')
                && substr_count($bytes, '<a ') === 1 && str_contains($bytes, 'href="' . $url . '">' . $action . '</a>')
                && !preg_match('/<(?:img|script|iframe|form|link|object)\b|url\(/i', $bytes),
                "$locale HTML escapes labels and has no fetches, scripts or other actions");
        }
    }
}
foreach (array_keys($source) as $key) {
    if ($key === 'notice') { continue; }
    $data = $source;
    unset($data[$key]);
    check_message(ConfirmationMessage::build($data, $url, $request) === '', "reject missing $key");
}
foreach ([
    'email'=>['name@example.org', 'a@b.invalid.org', 'test@EXAMPLE.invalid', 'a@b.invalid,b@b.invalid',
        'a..b@example.invalid', "a@b.invalid\r\nBcc: other@b.invalid", ['a@b.invalid']],
    'locale'=>['fr','NL',null],
    'controller'=>['', '<a>link</a>', "\xc3", "test\r\nBcc: x", 'https://other.invalid', $source['email']],
    'title'=>["\0", " \u{2028} ", "test\u{202e}txt", 'www.example.org', str_repeat('x',192)],
    'issued'=>[0, PHP_INT_MAX, '1797595200'],
    'expires'=>['2026-12-18 12:00:00','2026-12-20 12:00:01','2026-12-19 25:00:00', 'not a time', []],
] as $key=>$values) {
    foreach ($values as $i=>$value) {
        check_message(ConfirmationMessage::build(array_replace($source, [$key=>$value]), $url, $request) === '',
            "reject malformed $key case $i");
    }
}
foreach (['', "$request\r\nBcc: x", str_replace('4cde','1cde',$request), str_replace('8644','0644',$request)] as $i=>$bad) {
    check_message(ConfirmationMessage::build($source, $url, $bad) === '', "reject bad request case $i");
}
foreach ([str_replace('https:', 'http:', $url), str_replace('https://', 'https://me@', $url),
    str_replace('/site/', '/site/../', $url), str_replace('admin-post', 'admin-ajax', $url),
    str_replace('fixture_confirmation', 'fixture_unsubscribe', $url), str_replace('#', '&other=x#', $url),
    str_replace('#', '&token=', $url), $prefix, $prefix . str_repeat('a', 79), $prefix . str_repeat('a', 385),
    $url . '"', $url . "\r\n", $url . '='] as $i=>$bad) {
    check_message(ConfirmationMessage::build($source, $bad, $request) === '', "reject bad review link case $i");
}
// Transport tests have a narrower recipient policy than a local download.
$now = time();
$to = 'subscriber+42@example.invalid';
$prepare = static fn(string $email, int $issued, int $expires) => ConfirmationMessage::prepare(
    array_replace($source, ['email'=>$email, 'issued'=>$issued, 'expires'=>gmdate('Y-m-d H:i:s', $expires)]),
    $url, $request
);
$mail = $prepare($to, $now, $now + 3600);
check_message(TestMessage::valid($mail, $to, $request, $now), 'accept the original confirmation envelope');
check_message(!TestMessage::valid($mail, 'other@example.invalid', $request, $now), 'reject a different recipient');
check_message(!TestMessage::valid($mail, $to, '23d72b25-5ad8-4cde-8644-d01835ddcb6b', $now), 'reject a different request ID');
check_message(!TestMessage::valid($mail, $to, $request, $now - 1), 'reject a changed issue time');
check_message(!TestMessage::valid($prepare($source['email'], $now, $now + 3600), $source['email'], $request, $now),
    'restrict both mail tests to the example.invalid domain');
foreach (['expired link'=>[-60,0], 'closed capture window'=>[-900,3600], 'future request'=>[60,3600]] as $case=>$times) {
    [$start, $end] = $times;
    check_message(!TestMessage::valid($prepare($to, $now + $start, $now + $end), $to, $request, $now + $start),
        'reject ' . $case);
}
echo "CONFIRMATION MESSAGE: $count passed, 0 failed\n";
