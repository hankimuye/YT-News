<?php
/** Private email profile rules. Isolated CLI tests with a text-domain guard. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || defined('ABSPATH')) { exit(2); }
define('ABSPATH', __DIR__);
require dirname(__DIR__, 2) . '/yt-news/includes/class-newsletter-profile.php';
use YTNews\NewsletterProfile as P;

$count = 0;
function __(string $message, string $domain): string
{
    if ($domain !== 'yt-news') { throw new RuntimeException('Unexpected text domain'); }
    return $message;
}
function verifyProfile(bool $ok, string $test): void
{
    global $count;
    if (!$ok) { throw new RuntimeException("FAIL $test"); }
    echo "PASS $test\n";
    ++$count;
}

$base = P::defaults('Garden notes');
verifyProfile(P::VERSION === 1 && $base === [
    'subject'=>'Garden notes', 'sender'=>'YT News',
    'from'=>'news@example.invalid', 'reply'=>'reply@example.invalid',
    'contact'=>'contact@example.invalid', 'lang'=>'en', 'dir'=>'ltr',
    'width'=>600, 'padding'=>24, 'gap'=>16, 'accent'=>'#135E96', 'font'=>'Arial',
] && P::issue($base) === '', 'R09 stable profile defaults');
foreach ([
    'en_US'=>'en','nl'=>'nl','nl_NL'=>'nl','NL-be'=>'nl','nl_NL_formal'=>'nl',
    'fr_FR'=>'fr','de_DE'=>'de','es_ES'=>'es','pt_PT'=>'pt','pt_BR'=>'pt_BR',
    'nlx'=>'en','it_IT'=>'en',''=>'en',
] as $locale=>$lang) {
    $profile = P::defaults('Een brief 💌', $locale);
    verifyProfile($profile['lang'] === $lang && $profile['subject'] === 'Een brief 💌'
        && P::issue($profile) === '', 'R09 creation locale ' . $locale);
}
foreach (["A\u{2028}B", "\u{202e}", ' ', "unsafe\r\nCc: test", '<hr>', "\xFF", str_repeat('☘', 161)] as $i=>$value) {
    $safe = P::defaults($value, 'nl_NL');
    verifyProfile($safe['subject'] === 'YT News' && P::issue($safe) === '', 'R09 legacy subject fallback ' . $i);
}
foreach (array_keys($base) as $key) {
    $missing = $base;
    unset($missing[$key]);
    verifyProfile(P::issue($missing) !== '', 'R09 missing ' . $key);
    verifyProfile(P::issue([$key=>[]] + $base) !== '', 'R09 wrong type for ' . $key);
}
verifyProfile(P::issue($base + ['custom_css'=>'a {color:red}']) !== '', 'R09 no extra settings');
verifyProfile(P::issue(array_reverse($base, true)) === '', 'R09 key order independent');

$valid = [
    'subject'=>["L’été & l’automne", 'Nieuws 50% korting! 🐝', str_repeat('💌',160)],
    'sender'=>['A & B', 'علي', 'A', str_repeat('ø',100)],
    'from'=>['news+test@studio.example.invalid'], 'reply'=>['REPLY@EXAMPLE.INVALID'],
    'contact'=>['info123@news-room.invalid'], 'lang'=>['en','nl','de','fr','es','pt','pt_BR'], 'dir'=>['ltr', 'rtl'],
    'width'=>[480,640], 'padding'=>[0,48], 'gap'=>[0,48],
    'accent'=>['#000000','#767676','#1a2B3c','#0000FF'], 'font'=>['Arial','Georgia','Verdana'],
];
foreach ($valid as $key=>$cases) {
    foreach ($cases as $i=>$value) {
        verifyProfile(P::issue([$key=>$value] + $base) === '', "R09 accepted $key $i");
    }
}
$unsafe = [
    '', ' ', "\u{00a0}", "\u{200b}", "\xFF", "\0", "Hi\r\nBcc: extra@example.invalid",
    "Hi\n", "Word\tTab", "Line\u{2028}split", "Line\u{2029}split", "Swap\u{202e}order",
    '<br>', '&lt;script&gt;', '&NewLine;Cc', 'abc%0D%0A', '=?UTF-8?B?DQo=?=',
    '{{source}}', '#yt-news-unsubscribe-list', '&nbsp;', 'x&#13;Bcc', 'x&#x0D;Cc', 'x&amp;#10;Cc',
];
$badAddresses = [
    '', 'name', '.a@x.invalid', 'x..y@x.invalid', 'a@invalid', 'a@-test.invalid',
    'a@example.org', 'a@example.invalid.com', 'a@example..invalid', 'a@example.invalid.',
    'a@example.invalid, b@test.invalid', 'Display <mail@test.invalid>', "a@x.invalid\r\nCc: other@x.invalid",
    "a\0@x.invalid", 'a%0d@x.invalid', 'a@'.str_repeat('a',64).'.invalid',
    str_repeat('a',65).'@x.invalid', str_repeat('a',64).'@'.str_repeat('testdomain.',18).'invalid',
];
$invalid = [
    'subject'=>[...$unsafe, str_repeat('ü',161)], 'sender'=>[...$unsafe, str_repeat('ü',101)],
    'from'=>$badAddresses, 'reply'=>$badAddresses, 'contact'=>$badAddresses,
    'lang'=>['NL', 'it', 'nl_NL', 'fr_FR', 'pt_PT', 'pt-BR', 'pt_br'], 'dir'=>['LR', 'auto', 'rtl" onclick="'],
    'width'=>[479,641,600.0,'600',true], 'padding'=>[-1,49,0.0,'24',null], 'gap'=>[-1,49,16.0,'16',false],
    'accent'=>['#777777', '#ff0000', '#FFFFFF', 'black', '#000', '#000000ff', '#000000;', "#000000\n"],
    'font'=>['arial','Times New Roman','Arial;color:red','url(https://example.invalid)'],
];
foreach ($invalid as $key=>$cases) {
    foreach ($cases as $i=>$value) {
        verifyProfile(P::issue([$key=>$value] + $base) !== '', "R09 rejected $key $i");
    }
}
echo "Profile checks passed: $count\n";
