<?php
/** Render private page decorations in the disposable WordPress site. No files or networks needed. */
declare(strict_types=1);

use YTNews\SubscriptionMarkup;
use YTNews\SubscriptionLayout;

if (PHP_SAPI !== 'cli' || !defined('RC_ISOLATED') || !RC_ISOLATED || !defined('ABSPATH')) { exit(2); }

(static function (): void {
    $slot = ['type'=>'yt_news_subscription'];
    $column = static fn(array $props): array => ['type'=>'column','props'=>$props,'children'=>[$slot]];
    $check = static fn(array $items): string => SubscriptionLayout::issue(['type'=>'layout','children'=>$items]);
    rc_check('An empty template needs the protected element and duplicate controls are refused',
        $check([]) === 'missing' && $check([$slot,$slot]) === 'duplicate');
    rc_check('A disabled or breakpoint-only ancestor triggers the visibility warning',
        $check([$column(['visibility'=>'m'])]) === 'hidden' && $check([$column(['status'=>'disabled'])]) === 'hidden'
        && $check([$column(['visibility'=>['','']])]) === '');
    rc_check('A public article grid can be separate from the protected controls',
        $check([['type'=>'grid','source'=>['query'=>'example']],$slot]) === ''
        && $check([$slot+['source'=>['query'=>'example']]]) === 'dynamic');
    rc_check('Unsafe and oversized layouts receive specific guidance',
        $check([['type'=>'html'],$slot]) === 'unsupported'
        && $check([$column(['css'=>'body {}'])]) === 'effects'
        && $check(array_fill(0,251,['type'=>'text'])) === 'complex');
    $render = static fn(string $html): ?array => (new SubscriptionMarkup())->prepare($html, 'SAMPLEMARKER');
    $marker = '<div>SAMPLEMARKER</div>';
    $picture = '<picture><source type="image/avif" srcset="/a.avif">'
        . '<source type="image/webp" srcset="https://offsite.example.org/b.webp">'
        . '<img src="/wp-content/uploads/photo.jpg" width="640" alt="Été"></picture>';
    $result = $render($picture . $marker);
    rc_check('Consecutive AVIF and WebP sources retain only the same-site fallback image',
        $result && substr_count($result['html'], '<img ') === 1
        && str_contains($result['html'], 'src="' . home_url('/wp-content/uploads/photo.jpg') . '"')
        && str_contains($result['html'], 'alt="Été"') && !str_contains($result['html'], 'source')
        && !str_contains($result['html'], 'offsite') && str_contains($result['html'], $marker));
    rc_check('Responsive image alternatives cannot hold the subscription controls',
        $render('<picture><source><source>' . $marker . '</picture>') === null
        && $render('<source>' . $marker) === null);

    $section = static fn(string $url): ?array => $render(
        '<div class="uk-section uk-background-cover uk-background-center-center" uk-img data-src="'
        . esc_attr($url) . '" data-sources="ignored" style="background-color:#223344">'
        . $marker . '</div>');
    $image = '/wp-content/uploads/2026/12/winter.jpg';
    $result = $section(home_url($image));
    rc_check('A local section background uses one stylesheet rule and keeps the optional fallback colour',
        $result && str_contains($result['html'], 'uk-background-cover uk-background-center-center ytn-style-0')
        && !str_contains($result['html'], 'data-') && !str_contains($result['html'], 'uk-img')
        && !str_contains($result['html'], 'style=') && str_contains($result['html'], $marker)
        && str_contains($result['styles'], 'background-image:url("' . $image . '")')
        && str_contains($result['styles'], 'background-color:#223344'));
    $name = 'images/%C3%89t%C3%A9%20bleu.webp';
    rc_check('Encoded spaces and international image names survive path normalization',
        str_contains($section($name . '?ver=1.2')['styles'], 'url("/' . $name . '")'));
    $query = 'src=' . rawurlencode(ltrim($image, '/')) . '&thumbnail=1280,720&hash=example';
    $ajax = admin_url('admin-ajax.php') . '?action=yootheme&yootheme=cache%2F12%2Fwinter.jpg&' . $query;
    $pretty = '/wp-content/uploads/yootheme/cache/12/winter.jpg?' . $query;
    rc_check('Local thumbnail routes resolve to the original upload without passing on query fields',
        $section($ajax) === $result && $section($pretty) === $result);
    $empty = $section('');
    foreach ([
        'https://offsite.example.org' . $image, '//offsite.example.org' . $image,
        'https://user@rc1.example.org' . $image, $image . '?arbitrary=1', '/wp-admin/photo.jpg',
        '/images/%2e%2e/wp-admin/other.jpg', '/images/%252e%252e/other.jpg',
        '/images/file.svg', '/images/file.php', '/images/unsafe%22%29%3B.jpg',
        '/images/%3C%2Fstyle%3E.png', 'data:image/png;base64,abc',
        '/wp-content/uploads/yootheme/cache/12/winter.jpg?src=https%3A%2F%2Foffsite.example.org%2Fimg.png',
    ] as $unsafe) {
        if ($section($unsafe) !== $empty) { throw new RuntimeException('Unexpected background asset'); }
    }
    $raw = $render('<div data-src="' . $image . '" style="background-image:url(' . $image . ')">' . $marker . '</div>');
    rc_check('Remote, executable, malformed and raw custom style URLs stay out of the private stylesheet',
        $empty && !str_contains($empty['styles'], 'url(') && $raw && $raw['styles'] === '');
})();
