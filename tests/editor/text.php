<?php
/** M02 plain text projection, independent of WordPress and the HTML serializer. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || defined('ABSPATH')) { exit(2); }
define('ABSPATH', __DIR__);
require dirname(__DIR__, 2) . '/yt-news/includes/class-newsletter-content.php';
require dirname(__DIR__, 2) . '/yt-news/includes/class-email-text.php';

use YTNews\EmailText;
use YTNews\NewsletterContent;

$count = 0;
function textCheck(bool $valid, string $test): void
{
    global $count;
    if (!$valid) { throw new RuntimeException($test); }
    ++$count;
    echo 'PASS ' . $test . PHP_EOL;
}
function richBlock(string $source): array
{
    $tokens = NewsletterContent::tokens($source);
    if ($tokens === null) { throw new RuntimeException('Invalid fixture'); }
    return ['type'=>'text', 'align'=>'left', 'tokens'=>$tokens];
}
function textRow(array ...$columns): array
{
    $width = count($columns) === 1 ? '1-1' : '1-2';
    return ['columns'=>array_map(static fn(array $blocks): array => ['width'=>$width, 'blocks'=>$blocks], $columns)];
}

$profile = [
    'subject'=>'Garden notes', 'sender'=>'Groen & Co', 'from'=>'news@example.invalid',
    'reply'=>'reply@example.invalid', 'contact'=>'help@example.invalid', 'lang'=>'nl', 'dir'=>'ltr',
    'width'=>600, 'padding'=>24, 'gap'=>16, 'accent'=>'#135E96', 'font'=>'Arial',
];
$footer = [
    'notice'=>'Alleen een voorbeeld.', 'contact'=>'Contact', 'list'=>'Afmelden voor deze lijst',
    'all'=>'Afmelden voor alle lijsten', 'list_url'=>'#yt-news-unsubscribe-list', 'all_url'=>'#yt-news-unsubscribe-all',
];

$heading = [
    'type'=>'headline', 'align'=>'center', 'level'=>2, 'link'=>'https://example.invalid/garden',
    'tokens'=>NewsletterContent::tokens('<p>Een <em>tuin</em> in bloei</p>'),
];
$body = richBlock('<p>Caf&eacute; &amp; thee, <b>welkom</b>!<br>10&nbsp;uur.</p>'
    . '<p>Bezoek <a href="https://example.invalid/map?x=3&amp;y=4"><i>onze</i> kaart</a>.</p>');
$list = richBlock("<ol>\n<li><p>Appels</p><ul><li>Rood<br>Zoet</li><li>Groen</li></ul>Nog meer</li>\n"
    . '<li>Peren<ol><li>Geel</li></ol></li></ol><p>Tot dan!</p>');
$image = [
    'type'=>'image', 'align'=>'left', 'url'=>'https://example.invalid/tree.png', 'alt'=>'Bloeiende kers',
    'width'=>320, 'height'=>180, 'link'=>'https://example.invalid/tree',
];
$cta = ['type'=>'button', 'align'=>'center', 'items'=>[
    ['label'=>'Lees meer', 'link'=>'https://example.invalid/article', 'style'=>'primary'],
    ['label'=>'Boek nu', 'link'=>'https://example.invalid/tickets', 'style'=>'secondary'],
]];
$sections = [
    ['rows'=>[textRow([$heading, $body], [$list]), textRow([$image])]],
    ['rows'=>[textRow([['type'=>'divider','align'=>'left','small'=>true], $cta])]],
];

$original = serialize([$sections, $profile, $footer]);
$text = EmailText::render($sections, $profile, $footer);
$expected = <<<'TEXT'
Een tuin in bloei (https://example.invalid/garden)

Café & thee, welkom!
10 uur.

Bezoek onze kaart (https://example.invalid/map?x=3&y=4).

1. Appels
   - Rood
     Zoet
   - Groen
   Nog meer
2. Peren
   1. Geel

Tot dan!

Bloeiende kers (https://example.invalid/tree)

------------

Lees meer (https://example.invalid/article)
Boek nu (https://example.invalid/tickets)

--------------------------------

Groen & Co (news@example.invalid)
Contact (help@example.invalid)

Afmelden voor deze lijst (#yt-news-unsubscribe-list)
Afmelden voor alle lijsten (#yt-news-unsubscribe-all)

Alleen een voorbeeld.
TEXT;
textCheck($text === $expected . "\n", 'Exact UTF-8 output in section, row, column and element order');
textCheck($text === EmailText::render($sections, $profile, $footer)
    && $original === serialize([$sections, $profile, $footer]), 'Deterministic and leaves input intact');
textCheck(substr_count($text, $footer['list_url']) === 1 && substr_count($text, $footer['all_url']) === 1,
    'Distinct withdrawal targets exactly once');
textCheck(!str_contains($text, $image['url']) && !str_contains($text, $profile['reply']),
    'No asset paths or reply metadata');

$rich = richBlock("0 <strong> A</strong>\n <em>B</em>.<br><br>"
    . '<a href="https://example.invalid/">https://example.invalid/</a>!'
    . '<p>H<sub>2</sub>O, m<sup>2</sup>, <s>oud</s> nieuw</p>');
$extra = EmailText::render([['rows'=>[textRow([$rich])]]], $profile, $footer);
textCheck(str_starts_with($extra, "0 A B.\n\nhttps://example.invalid/!\n\nH_(2)O, m^(2), ~~oud~~ nieuw\n\n"),
    'Spaces, explicit breaks, exact URL label, subscript, superscript and deletion');

$ten = richBlock('<ol>' . str_repeat('<li>0</li>', 9) . '<li>10<br>regel<ul><li>sub</li></ul></li></ol>');
$extra = EmailText::render([['rows'=>[textRow([$ten])]]], $profile, $footer);
textCheck(str_contains($extra, "9. 0\n10. 10\n    regel\n    - sub\n"), 'Indentation follows double-digit markers');
$profile['dir'] = 'rtl';
$image['alt'] = $image['link'] = '';
$extra = EmailText::render([['rows'=>[textRow([richBlock('أول'), $image], [richBlock('שני')])]]], $profile, $footer);
textCheck(str_starts_with($extra, "أول\n\nשני\n\n---"), 'Logical RTL reading order and empty decorative image');
echo "TEXT: $count passed, 0 failed\n";
