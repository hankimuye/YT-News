<?php
/** Private editor input tests. No WordPress, network calls or saved fixtures. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || defined('ABSPATH')) { exit(2); }
define('ABSPATH', __DIR__);
require dirname(__DIR__, 2) . '/yt-news/includes/class-newsletter-content.php';
use YTNews\NewsletterContent as C;

$count = 0;
function check_content(bool $ok, string $test): void
{
    global $count;
    if (!$ok) { throw new RuntimeException("FAIL $test"); }
    echo "PASS $test\n";
    ++$count;
}
function cases(string $method, bool $expected, string $name, array $fixtures): void
{
    foreach ($fixtures as $i=>$value) {
        check_content(C::$method($value) === $expected, "$name case " . ($i + 1));
    }
}

cases('rich', true, 'R11 static copy', [
    'Blauw &amp; groen&nbsp;— 日本語 ☘️', "D\u{0065}\u{0301}cembre", 'العربية עִבְרִית',
    '<p><strong>One</strong><br><em>Two</em></p><p><u>Safe</u> <i>words</i></p>',
    '<p>6 &lt; 10 <b>plus</b> <s>old</s> H<sub>2</sub>O, x<sup>2</sup></p>',
    "<ul>\n<li>One</li>\n<li><p>Two</p><ol><li>Three</li></ol></li>\n</ul>",
    '<P><EM>A</EM><BR />B<br/></P>', '<a href="https://example.org/">Link</a>',
    "<a href='https://example.org/#intro'><strong>Open</strong></a>",
    str_repeat('ä', 16384),
]);
cases('rich', false, 'R11 rejected markup and hidden instructions', [
    '<b>missing end', '</p>', 'a<b>oops</i>', '<strong><em>bad</strong></em>',
    '<p><ul><li>one</li></ul></p>', '<li>orphan</li>', '<ul>loose text</ul>',
    '<ol><br></ol>', '<ul><b>wrong child</b></ul>', '<li/><p></p>', '<p><p>nested</p></p>',
    '<a href="https://example.org/"><a href="https://example.org/">two</a></a>',
    '<a href="https://example.org/"><br>&nbsp;</a>', '<a href="https://example.org/"></a>',
    '<a href="https://example.org/" target="_blank">Open</a>',
    '<a href="https://example.org/" onclick="x()">go</a>',
    '<a href="https://example.org/" href="javascript:x()">test</a>',
    '<a href=https://example.org/>Unquoted</a>', '<a href="java&#115;cript:x()">test</a>',
    '<a href="https://example.org/&#10;x">split</a>',
    '<a href="https://example.org/&#10x">ambiguous numeric reference</a>',
    '<a href="https://example.org/&quot; onload=x">bad</a>',
    '<p style="color:red">text</p>', '<br onfocus=x>',
    '<!-- conditional -->','<script>alert(1)</script>', '<img src=x>', '<svg/onload=x>',
    '<iframe>', '<style>', '<form>', '<?php', '<', 'bad <em', '&lt;script&gt;',
    '[gallery]', '&#91;gallery&#93;', '&lbrack;gallery&rbrack;', '&amp;#91;gallery&amp;#93;',
    '&#x5b', '{{source}}', '&#36;&#123;dynamic}', "\0", "\xC2\x89", "\xFF", "\xC0\xAF",
    "\u{202e}reversed", str_repeat('a',32769), str_repeat('<b>',17) . str_repeat('</b>',17),
    str_repeat('<br>',2049),
]);
check_content(C::rich('New <b>text</b>', true) && !C::rich('<p>text</p>', true), 'R11 inline element contract');
check_content(!C::rich('<a href="https://example.org/">inner</a>', false, false), 'R11 wrapper controls links');
check_content(C::plain('Label 🎉') && !C::plain('<p>label</p>') && !C::plain('[shortcode]'), 'R11 plain labels');
check_content(C::tokens('<p>A &amp; B<br><a href="https://example.org/?a=1&amp;b=2">Details</a></p>') === [
    ['type'=>'open','tag'=>'p'], ['type'=>'text','value'=>'A & B'], ['type'=>'break'],
    ['type'=>'open','tag'=>'a','href'=>'https://example.org/?a=1&b=2'], ['type'=>'text','value'=>'Details'],
    ['type'=>'close','tag'=>'a'], ['type'=>'close','tag'=>'p'],
], 'R11 complete typed output with decoded text and link');

cases('url', true, 'R12 public HTTPS syntax', [
    'https://example.org', 'HTTPS://example.org/', 'https://sub.example.org:8443/path',
    'https://example.org/?a=1&b=2#intro', 'https://example.org/%E2%9C%93%20news',
    'https://xn--bcher-kva.example/news',
]);
cases('url', false, 'R12 unsafe or ambiguous destination', [
    '', 'example.org', 'http://example.org/', '/path', '//example.org/x', 'mailto:test@example.invalid',
    'javascript:alert(0)', 'data:text/plain,abc', 'file:///path', 'https://', 'https://local',
    'https://dev.localhost/', 'https://127.0.0.1/', 'https://[::1]/', 'https://127.1',
    'https://name:password@example.org/', 'https://name@example.org/', 'https://example.org@bad.example/',
    'https://ex%40ample.org/', 'https://.example.org/', 'https://-bad.example/', 'https://example..org/',
    'https://example.org:', 'https://example.org:0', 'https://example.org:65536/',
    'https://example.org/<tag>', 'https://example.org/%3cscript%3e', 'https://example.org/?val=%22',
    "https://example.org/\x00", "https://example.org/\n", 'https://example.org/%0D%0a',
    'https://example.org/%250a', 'https://example.org/%ab', 'https://example.org/%zz',
    'https://example.org/%5c', 'https://example.org/a\b', 'https://example.org/%5Bshortcode%5D',
    'https://example.org/../a', 'https://example.org/%2E%2E/a', 'https://example.org/wp-admin/',
    'https://example.org/wp-login.php', 'https://example.org/#x#y', 'https://example.org/' . str_repeat('x',2048),
]);

$uploads = 'wp-content/uploads/';
cases('imagePath', true, 'R12 eligible raster path syntax', [
    $uploads . 'cover.png', '/' . $uploads . '2026/12/cover-320x240.JPG',
    'https://fixture.example.invalid/' . $uploads . '2026/12/example.jpeg',
    '/site/' . $uploads . 'test_02.gif',
]);
cases('imagePath', false, 'R12 invalid or unqualified raster path', [
    '', 'https://example.org/', 'http://example.org/' . $uploads . 'bad.jpg',
    '//example.org/' . $uploads . 'bad.jpg', 'wp-content/private/a.png', 'images/a.png', 'file:///a.jpg',
    $uploads . 'x.png?signature=temporary', $uploads . 'x.jpg#tracker', $uploads . '../x.png',
    $uploads . 'x%2F..%2Fy.jpg', $uploads . 'x/./x.png', $uploads . 'x//x.png', $uploads . '.x.png',
    $uploads . 'photo.JPG.php', $uploads . 'photo.php.jpg', $uploads . 'script.svg', $uploads . 'image.webp',
    $uploads . 'poster.avif', $uploads . 'x y.png', $uploads . 'x\y.png', $uploads . "cover.png\n",
]);
echo "CONTENT: $count passed, 0 failed\n";
