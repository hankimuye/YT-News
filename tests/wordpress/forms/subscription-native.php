<?php
/** Optional private test in an isolated site with the installed YOOtheme theme.
 * Work only on in-memory layouts. Never write the site's templates or send mail. */
declare(strict_types=1);

use YOOtheme\Builder;
use YOOtheme\Builder\BuilderConfig;
use YOOtheme\Builder\Templates\TemplateHelper;
use YTNews\{SubscriptionElement, SubscriptionLayout};
use function YOOtheme\app;

if (PHP_SAPI !== 'cli' || !defined('RC_ISOLATED') || !RC_ISOLATED || !defined('ABSPATH')
    || WP_HOME !== 'https://rc1.example.org' || getenv('YT_NEWS_DISPOSABLE') !== 'yes') { exit(2); }

(static function (): void {
    $labels = SubscriptionElement::labels();
    $builder = app(Builder::class);
    $options = app(BuilderConfig::class)['templateOptions'];
    $news = array_values(array_filter($options, static fn($o) => ($o['label'] ?? '') === 'YT News'));
    $checks = ['Native Page menu contains all five states' =>
        count($news) === 1 && array_column($news[0]['options'], 'value') === array_keys($labels),
        'Native picker resolves the subscription element' =>
        $builder->getType('yt_news_subscription')?->name === 'yt_news_subscription'];
    $helper = app(TemplateHelper::class);
    $previous = $helper->templates;
    $owner = get_current_user_id();
    try {
        wp_set_current_user(0);
        foreach ($labels as $type => $heading) {
            $column = ['type'=>'column', 'children'=>[
                ['type'=>'headline','props'=>['content'=>'Article roundup']],
                ['type'=>'yt_news_subscription','props'=>['button_style'=>'secondary','heading_style'=>'h3']],
                ['type'=>'button','children'=>[['type'=>'button_item','props'=>['link'=>'/articles/','content'=>'Read more']]]],
            ]];
            $row = ['type'=>'row','children'=>[$column]];
            $section = ['type'=>'section','props'=>['style'=>'muted'],'children'=>[$row]];
            $layout = ['type'=>'layout','version'=>'5.0.59','children'=>[$section]];
            $saved = $builder->withParams(['context'=>'save'])->load(wp_json_encode($layout));
            $helper->templates = ['sample'=>['type'=>$type,'layout'=>json_decode(wp_json_encode($saved),true)]];
            ob_start();
            try {
                $rendered = SubscriptionLayout::show($type, $heading,
                    '<h1>'.esc_html($heading).'</h1><button>Decision</button><footer>Help</footer>', 'Example');
                $html = ob_get_contents();
            } finally { ob_end_clean(); }
            $checks['Native save and signed-out render for '.$type] = $rendered
                && str_contains($html, 'Article roundup') && str_contains($html, 'uk-section-muted')
                && str_contains($html, 'uk-button-secondary') && str_contains($html, 'uk-h3')
                && str_contains($html, home_url('/articles/')) && substr_count($html,'Decision') === 1
                && !str_contains($html, 'yt-news-layout-guidance') && !str_contains($html, '<script');
        }
    } finally {
        $helper->templates = $previous;
        wp_set_current_user($owner);
    }
    foreach ($checks as $name=>$ok) { rc_check($name,$ok); }
})();
