<?php
/** M02. Cross-format checks using the editor's native examples. No WordPress bootstrap, network or mail. */
declare(strict_types=1);

use YTNews\EmailArtifact;
use YTNews\NewsletterLayout;
use YTNews\NewsletterProfile;
use YTNews\NewsletterRenderer;

if (PHP_SAPI !== 'cli' || defined('ABSPATH')) { exit(2); }
define('ABSPATH', __DIR__);
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $severity)) { return false; }
    throw new ErrorException($message, 0, $severity, $file, $line);
});
function __($s, $domain) { return $s; }
function esc_html__($s, $domain) { return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
foreach (['newsletter-content', 'newsletter-layout', 'newsletter-media', 'newsletter-profile',
    'newsletter-drafts', 'email-html', 'email-text', 'newsletter-renderer'] as $name) {
    require_once dirname(__DIR__, 2) . '/yt-news/includes/class-' . $name . '.php';
}

$count = 0;
function verify_render(bool $pass, string $name): void
{
    global $count;
    if (!$pass) { throw new RuntimeException('FAIL ' . $name); }
    ++$count;
    echo 'PASS ' . $name . PHP_EOL;
}

function draft_fixture(object $layout): array
{
    return ['id'=>71, 'revision'=>3, 'author'=>8, 'utc'=>'2026-12-18 10:00:00',
        'layout'=>$layout, 'title'=>'Garden notes', 'theme'=>$layout->version,
        'editor'=>hash('sha256', 'editor fixture'), 'profile'=>NewsletterProfile::defaults('Garden notes', 'en')];
}

function render_fixture(array $record, array $images = []): EmailArtifact
{
    $result = NewsletterRenderer::render($record, $images);
    if ($result['issue'] !== '' || !($result['artifact'] instanceof EmailArtifact)) {
        throw new RuntimeException('Unexpected render failure. ' . $result['issue']);
    }
    return $result['artifact'];
}

function blocked(array $record, array $images, string $label): void
{
    $result = NewsletterRenderer::render($record, $images);
    verify_render($result['artifact'] === null && is_string($result['issue']) && trim($result['issue']) !== ''
        && !str_contains($result['issue'], 'UNTRUSTED'), $label);
}

function html_tree(EmailArtifact $mail): DOMDocument
{
    $dom = new DOMDocument();
    if (!$dom->loadHTML('<?xml encoding="UTF-8">' . $mail->html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
        throw new RuntimeException('Cannot parse email HTML.');
    }
    return $dom;
}

function ordered(string $content, array $parts): bool
{
    $content = preg_replace('/\s+/u', ' ', $content);
    $offset = 0;
    foreach ($parts as $part) {
        $at = strpos($content, $part, $offset);
        if ($at === false) { return false; }
        $offset = $at + strlen($part);
    }
    return true;
}

foreach (['5.0.58', '5.0.59'] as $v) {
    $record = draft_fixture(NewsletterLayout::starter($v));
    $starter = render_fixture($record);
    $intro = ['Your first headline', 'Replace this paragraph with your own text.'];
    verify_render(ordered(html_tree($starter)->textContent, $intro) && ordered($starter->text, $intro),
        "R05 $v starter appears in both formats");
    $record = draft_fixture(NewsletterLayout::sample($v));
    $sample = render_fixture($record);
    $doc = html_tree($sample);
    $garden = ['This week in the garden', 'Two small jobs', 'Water early', 'Water the roots',
        'Help the bees', 'Leave a few herbs', 'Read the garden guide'];
    verify_render(ordered($doc->textContent, $garden) && ordered($sample->text, $garden),
        "R06 $v native sample preserves both columns and the final button in reading order");
    verify_render($doc->getElementsByTagName('h1')->length === 1 && $doc->getElementsByTagName('h2')->length === 2
        && $doc->getElementsByTagName('table')->length > 0 && str_contains($sample->html, '@media'),
        "R05 R06 $v semantic headings, table layout and responsive styles");
    verify_render(str_contains($sample->text, 'https://example.org/')
        && (new DOMXPath($doc))->query('//a[@href="https://example.org/"]')->length === 1,
        "R15 $v garden call to action keeps destination");
}

$base = $record['profile'];
foreach (['sender', 'from', 'contact'] as $name) {
    verify_render(str_contains($doc->textContent, $base[$name]) && str_contains($sample->text, $base[$name]),
        "R16 $name appears in both footers");
}
foreach (['list', 'all'] as $scope) {
    $marker = '#yt-news-unsubscribe-' . $scope;
    $links = (new DOMXPath($doc))->query('//a[@href="' . $marker . '"]');
    verify_render(substr_count($sample->html, $marker) === 1 && substr_count($sample->text, $marker) === 1
        && $links->length === 1 && str_contains($sample->text, trim($links->item(0)->textContent)),
        "R16 protected $scope action has a single destination and a matching visible label");
}
foreach (['1-3,2-3', '2-3,1-3'] as $ratio) {
    $rtl = draft_fixture(NewsletterLayout::sample($v));
    $rtl['profile'] = array_replace($base, ['lang'=>'nl', 'dir'=>'rtl', 'width'=>540, 'padding'=>27,
        'gap'=>20, 'accent'=>'#243A67', 'font'=>'Georgia']);
    $row = $rtl['layout']->children[0]->children[1];
    $row->props->layout = $ratio;
    foreach (explode(',', $ratio) as $i=>$width) { $row->children[$i]->props->width_medium = $width; }
    $row->children[0]->children[0]->props->content = 'أزهار';
    $mail = render_fixture($rtl);
    $dom = html_tree($mail);
    verify_render($dom->documentElement->getAttribute('dir') === 'rtl'
        && $dom->documentElement->getAttribute('lang') === 'nl'
        && ordered($dom->textContent, ['أزهار', 'Help the bees', 'Read the garden guide'])
        && ordered($mail->text, ['أزهار', 'Help the bees', 'Read the garden guide']),
        "R06 $ratio RTL mixed-script content preserves authored order");
    verify_render(str_contains(strtolower($mail->html), '#243a67') && str_contains($mail->html, 'Georgia')
        && str_contains($mail->html, '540px') && str_contains($mail->html, '27px'),
        "R09 $ratio style overrides reach HTML");
    verify_render(!str_contains($mail->text, 'Unsubscribe') && !str_contains($mail->html, 'Unsubscribe')
        && str_contains(strtolower($mail->text), 'afmeld') && str_contains(strtolower($dom->textContent), 'afmeld'),
        "R16 $ratio Dutch actions and untranslated authored text");
    $layouts[$ratio] = $mail;
}
verify_render($layouts['1-3,2-3']->html !== $layouts['2-3,1-3']->html
    && $layouts['1-3,2-3']->text === $layouts['2-3,1-3']->text, 'R06 ratio affects layout only');

// Compose all five supported elements in one native column with synthetic inspected media.
$asset = ['attachment_id'=>167, 'variant'=>'full', 'src'=>'wp-content/uploads/2026/12/demo.jpg',
    'url'=>'https://fixture.example.invalid/wp-content/uploads/2026/12/demo.jpg',
    'mime'=>'image/jpeg', 'width'=>1200, 'height'=>800, 'bytes'=>98531, 'sha256'=>hash('sha256', 'image v1')];
$section = $record['layout']->children[0];
$column = $section->children[0]->children[0];
$button = $section->children[2]->children[0]->children[0];
$section->children = [$section->children[0]];
[$heading, $text, $divider] = $column->children;
$heading->props->content = '<p>Bloei &amp; <strong>bijen</strong></p>';
$heading->props->link = 'https://example.org/bloei';
$text->props->content = '<p>Café 🌱<br>In de tuin</p><ol><li>Zaai</li><li>'
    . '<a href="https://example.org/tips?a=1&amp;b=2">Lees meer</a></li></ol>';
$image = (object) ['type'=>'image', 'props'=>(object) ['image'=>$asset['src'], 'image_alt'=>'Bees & herbs',
    'image_width'=>'360', 'image_height'=>240, 'link'=>'https://example.org/herbs']];
$button->children[] = (object) ['type'=>'button_item', 'props'=>(object) [
    'content'=>'Plant & grow', 'link'=>'https://example.org/plants', 'button_style'=>'secondary']];
$column->children = [$heading, $text, $image, $button, $divider];
$mail = render_fixture($record, [$asset]);
$doc = html_tree($mail);
$img = $doc->getElementsByTagName('img')->item(0);
verify_render($doc->getElementsByTagName('img')->length === 1 && $img->getAttribute('src') === $asset['url']
    && $img->getAttribute('alt') === 'Bees & herbs' && $img->getAttribute('width') === '360'
    && $img->getAttribute('height') === '240', 'R13 asset, alt and requested dimensions map to one image');
verify_render(ordered($doc->textContent, ['Bloei & bijen', 'Café 🌱', 'Zaai', 'Lees meer', 'Read the garden guide', 'Plant & grow'])
    && $doc->getElementsByTagName('li')->length === 2, 'R05 HTML retains semantic list and both buttons');
verify_render(ordered($mail->text, ['Bloei & bijen', $heading->props->link, 'Café 🌱', 'In de tuin', '1. Zaai',
    '2. Lees meer', 'https://example.org/tips?a=1&b=2', 'Bees & herbs', $image->props->link,
    'Read the garden guide', 'https://example.org/', 'Plant & grow', 'https://example.org/plants', '---'])
    && !preg_match('/<[^>]*>|&amp;/', $mail->text), 'R05 R15 readable text retains links, list, image alt and separator');
$links = [];
foreach ($doc->getElementsByTagName('a') as $link) { $links[] = $link->getAttribute('href'); }
verify_render(!array_diff([$heading->props->link, 'https://example.org/tips?a=1&b=2', $image->props->link,
    'https://example.org/', 'https://example.org/plants'], $links), 'R15 HTML link destinations agree with plain text');
verify_render(!preg_match('/<(?:script|iframe|form|input|svg|object|embed|link)\b|\son[a-z]+\s*=|javascript:|@import/i',
    $mail->html), 'R11 HTML has no script, handlers, forms or external styles');

$again = render_fixture($record, [$asset]);
verify_render($again->html === $mail->html && $again->text === $mail->text && $again->digest === $mail->digest
    && preg_match('/\A[a-f0-9]{64}\z/', $mail->digest) === 1 && $mail->bytes === strlen($mail->html),
    'R10 byte-identical repeat render and SHA-256 identity');
verify_render($mail->images === [$asset] && $mail->profile === $base && $mail->draft === 71 && $mail->revision === 3,
    'R10 records the revision, metadata and media fingerprint');
$frozen = serialize($mail);
$reordered = array_reverse($record, true);
$reordered['profile'] = array_reverse($base, true);
$same = render_fixture($reordered, [array_reverse($asset, true)]);
verify_render($same->digest === $mail->digest && $same->html === $mail->html && $same->text === $mail->text,
    'R10 key order in the record, profile and image metadata does not change artifact identity');
$changed = array_replace($record, ['author'=>31, 'utc'=>'2026-12-19 11:15:00', 'editor'=>hash('sha256', 'other editor')]);
verify_render(render_fixture($changed, [$asset])->digest === $mail->digest,
    'R10 editor, author and save timestamp are outside the digest');
$changed = $record;
$changed['profile']['reply'] = 'another-reply@example.invalid';
$reply = render_fixture($changed, [$asset]);
verify_render($reply->digest !== $mail->digest && $reply->html === $mail->html && $reply->text === $mail->text,
    'R10 reply-to changes artifact identity even when both bodies are identical');
$changed = $record;
$changed['profile']['subject'] = 'New subject';
verify_render(render_fixture($changed, [$asset])->digest !== $mail->digest, 'R10 subject participates in digest');
$changed = $record;
++$changed['revision'];
verify_render(render_fixture($changed, [$asset])->digest !== $mail->digest, 'R10 revision participates in digest');
$changed = $record;
$changed['profile']['padding'] = 12;
verify_render(render_fixture($changed, [$asset])->digest !== $mail->digest, 'R10 style participates in digest');
$replacement = array_replace($asset, ['sha256'=>hash('sha256', 'image v2')]);
verify_render(render_fixture($record, [$replacement])->digest !== $mail->digest, 'R10 asset fingerprint participates in digest');
$button->children[1]->name = 'Private operator note';
$button->children[1]->props->dialog_layout = 'modal';
$before = serialize($record);
$inert = render_fixture($record, [$asset]);
verify_render($inert->html === $mail->html && $inert->text === $mail->text && serialize($record) === $before,
    'R08 inactive settings stay in draft only');
verify_render($inert->digest === $mail->digest, 'R10 inactive editor metadata does not change the digest');
$text->source = (object) ['type'=>'UNTRUSTED'];
blocked($record, [$asset], 'R11 dynamic source rejected before projection');
unset($text->source);
$column->children[] = (object) ['type'=>'newsletter'];
blocked($record, [$asset], 'R07 unsupported newsletter signup blocks both formats');
array_pop($column->children);

blocked($record, [], 'R13 missing inspection result');
blocked($record, [$asset, $asset], 'R13 extra inspection result');
$mismatch = array_replace($asset, ['url'=>str_replace('demo.jpg', 'other.jpg', $asset['url'])]);
blocked($record, [$mismatch], 'R13 public image URL cannot point to another path');
$image->props->image = $asset['url'];
$absolute = array_replace($asset, ['src'=>$asset['url']]);
verify_render(render_fixture($record, [$absolute])->html === $mail->html, 'R13 equivalent absolute image source');
$absolute['url'] = str_replace('fixture.', 'different.', $asset['url']);
blocked($record, [$absolute], 'R13 absolute image source binds the public host');
$image->props->image = $asset['src'];
foreach (['src'=>'wp-content/uploads/2026/12/other.jpg', 'url'=>'javascript:UNTRUSTED',
    'width'=>0, 'height'=>-1, 'mime'=>'image/svg+xml', 'sha256'=>'invalid', 'attachment_id'=>0] as $key=>$value) {
    blocked($record, [array_replace($asset, [$key=>$value])], "R13 invalid image $key");
}
foreach (['subject'=>"Hello\r\nBcc: UNTRUSTED", 'sender'=>'<b>UNTRUSTED</b>', 'contact'=>'', 'reply'=>'bad',
    'from'=>'', 'dir'=>'invalid', 'width'=>999, 'accent'=>'red;background:url(UNTRUSTED)',
    'font'=>'Verdana;display:none', 'lang'=>'unknown'] as $key=>$value) {
    $changed = $record;
    $changed['profile'][$key] = $value;
    blocked($changed, [$asset], "R09 R11 R16 invalid $key");
}
$changed = $record;
unset($changed['profile']['sender']);
blocked($changed, [$asset], 'R16 missing footer value');
foreach (['javascript:UNTRUSTED', '//example.org/', 'https://UNTRUSTED@example.org/',
    'https://example.org/%0aUNTRUSTED'] as $unsafe) {
    $heading->props->link = $unsafe;
    blocked($record, [$asset], 'R12 invalid headline destination');
}
$heading->props->link = 'https://example.org/bloei';
$heading->props->content = '<ul><li>Broken heading</li></ul>';
blocked($record, [$asset], 'R11 list in heading');
$heading->props->content = 'Restored heading';
foreach (['<script>UNTRUSTED()</script>', '<p onclick="UNTRUSTED()">x</p>',
    '<p style="display:none">UNTRUSTED</p>', '[UNTRUSTED]', '{{UNTRUSTED}}'] as $input) {
    $text->props->content = $input;
    blocked($record, [$asset], 'R11 hostile body rejected with safe diagnostic');
}
foreach (['#yt-news-unsubscribe-list', 'See #yt-news-unsubscribe-all', '&#35;yt-news-unsubscribe-list'] as $copy) {
    $text->props->content = $copy;
    blocked($record, [$asset], 'R16 literal or entity-decoded marker collision');
}
$text->props->content = 'New body';
verify_render(render_fixture($record, [$asset])->digest !== $mail->digest && serialize($mail) === $frozen,
    'R20 subsequent source changes leave original artifact intact');
$readonly = false;
try { $mail->profile['subject'] = 'Replacement'; } catch (Error $e) { $readonly = true; }
verify_render($readonly && serialize($mail) === $frozen, 'R20 artifact rejects nested profile writes');
$readonly = false;
try { $mail->html .= 'changed'; } catch (Error $e) { $readonly = true; }
verify_render($readonly && serialize($mail) === $frozen, 'R20 artifact rejects HTML mutation');

// Exercise the final HTML budget independently of the layout and per-field quotas.
$large = draft_fixture(NewsletterLayout::starter($v));
$column = $large['layout']->children[0]->children[0]->children[0];
$body = $column->children[1];
$body->props->content = str_repeat('Garden notes. ', 2000);
$column->children = [$body, $body, $body];
$warning = render_fixture($large);
verify_render($warning->warnings !== [] && substr_count($warning->html, 'Garden notes.') === 6000
    && substr_count($warning->text, 'Garden notes.') === 6000, 'R19 large email warns without truncating copy');
$column->children[] = $body;
verify_render(NewsletterLayout::valid($large['layout'], $v), 'R19 oversize email still fits native layout quotas');
blocked($large, [], 'R19 excessive HTML blocks both formats');

// Measure only the fixed markup. Keep these boundary checks independent of serializer whitespace.
$column->children = [];
for ($i = 0; $i < 4; ++$i) {
    $column->children[] = (object) ['type'=>'text', 'props'=>(object) ['content'=>'x']];
}
$overhead = render_fixture($large)->bytes - 4;
foreach (EmailArtifact::MARKERS as $marker) { $overhead += EmailArtifact::URL_BYTES - strlen($marker); }
foreach ([80*1024-1, 80*1024, 100*1024, 100*1024+1] as $budget) {
    $chars = $budget - $overhead;
    foreach ($column->children as $i=>$piece) {
        $piece->props->content = str_repeat('x', intdiv($chars, 4) + (int)($i < $chars % 4));
    }
    if ($budget > 100*1024) {
        blocked($large, [], 'R19 one byte over limit including both reserved URLs');
    } else {
        $result = render_fixture($large);
        verify_render(($result->warnings !== []) === ($budget >= 80*1024)
            && $result->bytes < $budget, "R19 exact budget of $budget bytes including both reserved URLs");
        if ($budget === 100*1024) {
            verify_render(NewsletterRenderer::campaignTrial($result, str_repeat('Q', 100), 'mail@example.org') === null,
                'Campaign test checks the final size again after adding the sender and test notice');
        }
    }
}
$body->props->content = 'Text';
$column->children = array_fill(0, 251, $body);
blocked($large, [], 'R19 excessive nodes');
$column->children = array_fill(0, 20, $body);
$body->props->content = str_repeat('X', 30000);
blocked($large, [], 'R19 excessive input size');
foreach (['en', 'nl'] as $lang) {
    $record = draft_fixture(NewsletterLayout::starter($v));
    $record['profile']['lang'] = $lang;
    $record['profile']['subject'] = str_repeat('X', 159) . 'é';
    $literal = 'YT News news@example.invalid Preview only. Unsubscribe links are inactive. Do not send this template.';
    $record['layout']->children[0]->children[0]->children[0]->children[1]->props->content = '<p>' . $literal . '</p>';
    $saved = render_fixture($record);
    $before = serialize($saved);
    $test = NewsletterRenderer::campaignTrial($saved, 'Test & team', 'mail@example.org');
    $baseline = NewsletterRenderer::draftTrial($record, $saved, 'Test & team', 'mail@example.org');
    verify_render($test && $baseline && $test->digest === $baseline->digest
        && $test->profile['subject'] === '[YT News test] ' . $record['profile']['subject'],
        "Campaign test matches both formats of the original $lang newsletter with a full-length subject");
    verify_render(serialize($saved) === $before && str_contains($test->html, $literal) && str_contains($test->text, $literal),
        "Changing the $lang footer and sender leaves the saved campaign and matching words in the article alone");
    foreach (['html', 'text'] as $broken) {
        $damaged = new EmailArtifact($saved->draft, $saved->revision, $saved->theme, $saved->profile,
            $saved->images, $saved->html . ($broken === 'html' ? '!' : ''),
            $saved->text . ($broken === 'text' ? '!' : ''), $saved->warnings);
        verify_render(NewsletterRenderer::campaignTrial($damaged, 'Test', 'mail@example.org') === null,
            "Campaign test refuses an unrecognized $lang $broken footer");
    }
}
restore_error_handler();
echo "RENDER: $count passed, 0 failed\n";
