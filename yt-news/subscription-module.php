<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

return [
    'extend' => [
        \YOOtheme\Builder::class => static function (\YOOtheme\Builder $builder): void {
            $builder->addType('yt_news_subscription', __DIR__ . '/elements/subscription/element.php');
        },
    ],
];
