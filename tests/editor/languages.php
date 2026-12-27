<?php
/** Offline language and confirmation regression tests. No WordPress, database or transport. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || defined('ABSPATH')) { exit(2); }
define('ABSPATH', __DIR__);
use YTNews\ConfirmationMessage;
use YTNews\NewsletterLanguages as Languages;
use YTNews\OptInMail;
use YTNews\PurposeImport;

$plugin = dirname(__DIR__, 2) . '/yt-news';
foreach (['newsletter-languages', 'subscribers', 'local-consent', 'purpose-import', 'confirmation-message', 'opt-in-mail'] as $name) {
    require_once "$plugin/includes/class-$name.php";
}

$count = 0;
function checkLanguage(bool $ok, string $test): void
{
    global $count;
    if (!$ok) { throw new RuntimeException("FAIL $test"); }
    ++$count;
    echo "PASS $test\n";
}

// A site locale can be regional; only canonical codes may enter a saved notice.
foreach ([
    'en_GB'=>'en', 'NL-be'=>'nl', 'de_DE_formal'=>'de', 'de-AT'=>'de', 'fr_CA'=>'fr',
    'es_MX'=>'es', 'pt_PT'=>'pt', 'pt-AO'=>'pt', 'pt_BR'=>'pt_BR', 'PT-br'=>'pt_BR',
    'it_IT'=>'en', 'ptx'=>'en', ''=>'en',
] as $locale=>$code) {
    checkLanguage(Languages::fromLocale($locale) === $code, "creation locale $locale");
}
$catalogs = "$plugin/languages";
foreach (['de_AT'=>'de_DE', 'fr_CA'=>'fr_FR', 'es_AR'=>'es_ES', 'pt_AO'=>'pt_PT', 'nl_BE'=>'nl_NL'] as $region=>$base) {
    $file = "$catalogs/yt-news-$region.mo";
    $target = is_file($file) || is_file("$catalogs/yt-news-$region.l10n.php") ? $file : "$catalogs/yt-news-$base.mo";
    checkLanguage(Languages::catalog($file, 'yt-news') === $target, "bundled fallback $region");
    checkLanguage(Languages::catalog($file, 'other') === $file, "other domain $region");
}
foreach (["$catalogs/yt-news-pt_BR.mo", "$catalogs/yt-news-it_IT.mo", "$catalogs/yt-news-fr_CA.po",
    "$plugin/yt-news-fr_CA.mo", "$catalogs/other-fr_CA.mo"] as $file) {
    checkLanguage(Languages::catalog($file, 'yt-news') === $file, "preserve $file");
}

$subjects = [
    'en'=>'Confirm your newsletter subscription',
    'nl'=>'Bevestig je aanmelding voor de nieuwsbrief',
    'de'=>'Bestätigen Sie Ihre Anmeldung zum Newsletter',
    'fr'=>'Confirmez votre inscription à la newsletter',
    'es'=>'Confirma tu suscripción al boletín',
    'pt'=>'Confirme a sua subscrição da newsletter',
    'pt_BR'=>'Confirme sua inscrição na newsletter',
];
$options = Languages::options();
checkLanguage(array_diff_key($options, $subjects) === [] && array_diff_key($subjects, $options) === [], 'supported languages');
checkLanguage(count(array_unique($options)) === count($subjects), 'distinct language labels');
checkLanguage(Languages::text('fr', 'Author text') === 'Author text', 'preserve unknown text');
checkLanguage(Languages::text('it', 'Read more') === 'Read more' && Languages::tag('it') === 'en', 'unknown language');

$source = [
    'email'=>'reader@example.invalid', 'title'=>'Flore & Faune', 'controller'=>'Éditions',
    'issued'=>1767225600, 'expires'=>'2026-01-02 00:00:00',
];
$request = 'a0a0a0a0-2222-4444-8888-111111111111';
$review = 'https://example.invalid/wp-admin/admin-post.php?action=yt_news_fixture_confirmation#' . str_repeat('a', 80);
$confirm = 'https://example.invalid/confirm#test';
$leave = 'https://example.invalid/leave#test';
$plan = ['revision'=>'test', 'route'=>['sender'=>'Publisher', 'from'=>'news@example.invalid']];
// Exercise only the pure validation and formatting steps, never the consent or send operations.
$import = (new ReflectionClass(PurposeImport::class))->newInstanceWithoutConstructor();
$validate = new ReflectionMethod(PurposeImport::class, 'notice_fields');
$compose = new ReflectionMethod(OptInMail::class, 'message');
foreach (['', 'pt-BR', 'pt_br', 'FR', 'de_DE', 'xx', 'en ', null, false, 1, []] as $bad) {
    checkLanguage(!Languages::valid($bad), 'reject noncanonical code');
    checkLanguage(ConfirmationMessage::prepare(['locale'=>$bad] + $source, $review, $request) === null, 'reject invalid fixture locale');
    if (is_string($bad)) {
        checkLanguage($validate->invoke($import, 'Custom notice', 'Publisher', $bad) === null, 'reject invalid notice locale');
    }
}

$copy = (new ReflectionClass(Languages::class))->getConstant('COPY');
foreach ($subjects as $code=>$subject) {
    $tag = $code === 'pt_BR' ? 'pt-BR' : $code;
    checkLanguage(Languages::valid($code) && Languages::tag($code) === $tag, "$code language tag");
    foreach ($copy as $english=>$translations) {
        $translated = Languages::text($code, $english);
        checkLanguage($translated === ($code === 'en' ? $english : ($translations[$code] ?? null))
            && trim($translated) !== '' && preg_match('//u', $translated) === 1
            && substr_count($translated, '%s') === substr_count($english, '%s'), "$code explicit copy: $english");
    }
    $template = 'I agree to receive %s by email. I can unsubscribe at any time using the link in each newsletter.';
    $local = Languages::text($code, $template);
    $notice = sprintf($local, $source['title']);
    checkLanguage(($code === 'en' || $local !== $template) && str_contains($notice, $source['title'])
        && $validate->invoke($import, $notice, $source['controller'], $code) === [$notice, $source['controller'], $code],
        "$code preserve notice wording and language");
    $record = ['locale'=>$code, 'notice'=>$notice] + $source;
    $test = ConfirmationMessage::prepare($record, $review, $request);
    checkLanguage($test !== null && $test->profile['subject'] === Languages::text($code, '[Test] Review your subscription')
        && str_contains($test->text, $source['expires']) && str_contains($test->html, $review), "$code fixture confirmation");
    $mail = $compose->invoke(null, $plan, $source['email'], $record, $confirm, $request, $leave);
    checkLanguage($mail->profile['subject'] === $subject && str_contains($mail->text, '48')
        && str_contains($mail->text, $confirm) && str_contains($mail->html, $confirm), "$code subscription confirmation");
    $unsubscribe = Languages::text($code, 'Unsubscribe from this list or all newsletters');
    checkLanguage(str_contains($mail->text, $unsubscribe . "\r\n" . $leave)
        && str_contains($mail->html, 'href="' . $leave . '">' . $unsubscribe . '</a>'), "$code unsubscribe action");
    $action = Languages::text($code, 'Review subscription');
    foreach ([$test, $mail] as $message) {
        checkLanguage(str_contains($message->text, $action) && str_contains($message->html, $action)
            && str_contains($message->html, '<html lang="' . $tag . '">')
            && str_contains($message->text, 'Flore & Faune') && str_contains($message->html, 'Flore &amp; Faune'),
            "$code confirmation language and escaped title");
    }
}
echo "Language checks passed: $count\n";
