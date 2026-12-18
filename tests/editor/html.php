<?php
/** Standalone rendering checks. All URLs are inert fixtures. Parse only the in-memory document. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || defined('ABSPATH')) { exit(2); }
define('ABSPATH', __DIR__);
require dirname(__DIR__, 2) . '/yt-news/includes/class-newsletter-content.php';
require dirname(__DIR__, 2) . '/yt-news/includes/class-email-html.php';

use YTNews\EmailHtml;
use YTNews\NewsletterContent;

$count = 0;
function check_html(bool $ok, string $test): void
{
    global $count;
    if (!$ok) { throw new RuntimeException("FAIL $test"); }
    echo "PASS $test\n";
    ++$count;
}
function read_html(string $html): DOMXPath
{
    $doc = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    libxml_clear_errors();
    $ok = $doc->loadHTML($html, LIBXML_NONET);
    $errors = libxml_get_errors();
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    if (!$ok || $errors) { throw new RuntimeException($errors[0]->message ?? 'Invalid document'); }
    return new DOMXPath($doc);
}
function reject_html(callable $render, string $reason): void
{
    try { $render(); } catch (InvalidArgumentException $e) { check_html($e->getMessage() === $reason, "reject $reason"); return; }
    throw new RuntimeException("Unexpected acceptance of $reason");
}

$p = ['subject'=>'A <note> for "you" & me', 'sender'=>'Meadow & Co', 'from'=>'news@example.invalid',
    'reply'=>'reply@example.invalid', 'contact'=>'help@example.invalid', 'lang'=>'en', 'dir'=>'ltr',
    'width'=>600, 'padding'=>24, 'gap'=>16, 'accent'=>'#135E96', 'font'=>'Arial'];
$f = ['notice'=>'Preview only. Do not send this template.', 'contact'=>'Contact',
    'list'=>'Unsubscribe from this list', 'all'=>'Unsubscribe from all lists',
    'list_url'=>'#yt-news-unsubscribe-list', 'all_url'=>'#yt-news-unsubscribe-all'];
$target = 'https://example.invalid/guide?a=1&b=2#spring';
$heading = ['type'=>'headline', 'level'=>1, 'align'=>'center', 'link'=>$target,
    'tokens'=>NewsletterContent::tokens('  <p>Les fleurs &amp; les abeilles</p> <p><em>au jardin</em></p>  ')];
$copy = ['type'=>'text', 'align'=>'left', 'tokens'=>NewsletterContent::tokens(
    '<p><strong>Today</strong><br>Plant <a href="https://example.invalid/seeds">seeds</a>.</p>'
    . '<ul><li>Rain <ol><li>H<sub>2</sub>O</li></ol></li><li>سقي</li></ul><p>6 &lt; 10</p>'
)];
$photo = ['type'=>'image', 'align'=>'right', 'alt'=>'Large "flower" & bee 🌷', 'link'=>$target,
    'url'=>'https://example.invalid/wp-content/uploads/bee.jpg', 'width'=>1000, 'height'=>500];
$divider = ['type'=>'divider', 'align'=>'center', 'small'=>true];
$button = ['type'=>'button', 'align'=>'center', 'items'=>[
    ['style'=>'primary', 'label'=>'Read & learn', 'link'=>$target],
    ['style'=>'default', 'label'=>'Explore', 'link'=>'https://example.invalid/explore'],
]];
$full = static fn(array $blocks) => ['columns'=>[['width'=>'1-1','blocks'=>$blocks]]];
$pair = static fn(string $a, string $b) => ['columns'=>[
    ['width'=>$a,'blocks'=>[$copy]], ['width'=>$b,'blocks'=>[$photo]],
]];
$data = [['rows'=>[$full([$heading, $divider]), $pair('1-2','1-2')]], ['rows'=>[$full([$button])]]];
$html = EmailHtml::render($data, $p, $f);
$dom = read_html($html);
check_html($html === EmailHtml::render($data, $p, $f) && strlen($html) < 12000, 'repeatable compact output');
check_html($dom->evaluate('string(/html/head/title)') === $p['subject'] && !$dom->query('//note')->length, 'escaped title');
check_html($dom->evaluate('string(/html/@dir)') === 'ltr' && $dom->evaluate('string(/html/@lang)') === 'en', 'language and direction');
check_html(!$dom->query('//table[not(@role="presentation")]')->length, 'layout tables marked presentational');
check_html(!$dom->query('//script|//form|//link|//iframe|//svg|//object|//embed|//@*[starts-with(name(),"on")]')->length
    && !preg_match('/@import|url\(|display:\s*(?:flex|grid)/i', $html), 'no active content or remote CSS');
check_html($dom->query('//h1/a/br')->length === 1 && !$dom->query('//h1//p')->length
    && $dom->evaluate('string(//h1/a/em)') === 'au jardin', 'headline paragraphs as phrasing content');
check_html($dom->evaluate('string(//h1/a/@href)') === $target && substr_count($html, 'a=1&amp;b=2#spring') === 3,
    'exact destinations, escaped once');
check_html($dom->query('//p/strong|//p[strong]/br|//ul/li/ol/li/sub|//p/a[.="seeds"]')->length === 4
    && $dom->evaluate('string(//ul/li[2])') === 'سقي', 'rich copy and nested lists');
check_html($dom->evaluate('string(//img/@alt)') === $photo['alt'] && $dom->evaluate('string(//img/../@href)') === $target
    && $dom->query('//img[@width="268" and @height="134" and contains(@style,"height:auto")]')->length === 1,
    'responsive linked image, descriptive alt and aspect ratio');
check_html($dom->query('//a[.="Read & learn" and contains(@style,"background-color:#135E96")]|//a[.="Explore" and contains(@style,"background-color:#FFFFFF")]')->length === 2,
    'primary and outline CTAs');
check_html($dom->query('//hr[contains(@style,"width:56px")]')->length === 1, 'short divider');
$readable = $dom->evaluate('string(//body)');
$last = -1;
foreach (['Les fleurs','Today','Read & learn','Explore',$p['sender'],$p['from'],$p['contact'],$f['list'],$f['all'],$f['notice']] as $s) {
    $pos = strpos($readable, $s);
    if ($pos === false || $pos <= $last) { throw new RuntimeException("Missing or out-of-order $s"); }
    $last = $pos;
}
check_html(substr_count($html, $f['list_url']) === 1 && substr_count($html, $f['all_url']) === 1, 'reading order and unique withdrawal links');
check_html(str_contains($html, '@media only screen and (max-width:599px)') && str_contains($html, 'display:inline-block')
    && substr_count($html, 'width:100%;max-width:276px') === 2, 'fluid columns and optional mobile stacking');
$mso = read_html(str_replace(['<!--[if mso]>', '<![endif]-->'], '', $html));
check_html($mso->query('//td[@width="276"]')->length === 2 && $mso->evaluate('string(//body)') === $readable, 'Outlook fallback tree');

foreach ([['1-3','2-3',112,225],['2-3','1-3',225,112],['1-2','1-2',168,169]] as [$a,$b,$first,$second]) {
    $rtl = array_replace($p, ['width'=>480,'padding'=>48,'gap'=>47,'dir'=>'rtl','font'=>'Georgia','lang'=>'nl']);
    $out = EmailHtml::render([['rows'=>[$pair($a,$b)]]], $rtl, array_replace($f,['all'=>'Alles opzeggen']));
    $tree = read_html($out);
    check_html(str_contains($out, '<html lang="nl" dir="rtl">') && str_contains($out, 'font-family:Georgia,serif')
        && str_contains($out, 'Alles opzeggen') && str_contains($out, 'padding-left:23px') && str_contains($out, 'padding-right:24px')
        && str_contains($out, 'width:100%;max-width:' . ($first + 23) . 'px')
        && (int)$tree->evaluate('string(//img/@width)') === $second, "RTL $a + $b with an odd gap");
}
$second = ['type'=>'button','align'=>'right','items'=>[array_replace($button['items'][0],['style'=>'secondary'])]];
$other = read_html(EmailHtml::render([['rows'=>[$full([array_replace($photo,['width'=>80,'height'=>40,'link'=>'']),
    array_replace($divider,['small'=>false]),$second])]]], $p, $f));
check_html($other->query('//img[@width="80" and not(parent::a)]|//hr[contains(@style,"width:100%")]|//a[contains(@style,"background-color:#17263A")]')->length === 3,
    'small unlinked image, full divider and secondary action');
$literal = ['type'=>'text','align'=>'left','tokens'=>[['type'=>'text','value'=>'<script> & "quotes"']]];
$single = static fn(array $block) => EmailHtml::render([['rows'=>[$full([$block])]]], $p, $f);
check_html(str_contains($single($literal), '&lt;script&gt; &amp; &quot;quotes&quot;'), 'literal token text always escaped');
$levels = [];
foreach (range(1,6) as $level) { $levels[] = array_replace($heading,['level'=>$level,'link'=>'']); }
$tree = read_html(EmailHtml::render([['rows'=>[$full($levels)]]], $p, $f));
check_html($tree->query('//h1|//h2|//h3|//h4|//h5|//h6')->length === 6 && !$tree->query('//h1/a')->length,
    'unlinked titles retain all six semantic levels');
reject_html(fn() => $single(array_replace($photo, ['url'=>'javascript:void(0)'])), 'url');
reject_html(fn() => $single(array_replace($photo, ['width'=>0])), 'dimensions');
reject_html(fn() => $single(array_replace($literal, ['tokens'=>[['type'=>'open','tag'=>'script']]])), 'tag');
reject_html(fn() => EmailHtml::render($data, array_replace($p,['accent'=>'#FFFF00;background:red']), $f), 'accent');
reject_html(fn() => EmailHtml::render($data, $p, array_replace($f,['all_url'=>'https://example.invalid/'])), 'footer');
echo "Email HTML: $count checks passed.\n";
