<?php
/** Synthetic theme services only. Never include a licensed theme in qualification artifacts. */
namespace YOOtheme {
    if (!defined('RC_ISOLATED') || !RC_ISOLATED || PHP_SAPI!=='cli') { exit(2); }

    final class Event {}
    final class Url {}
    final class Config {
        function get(string $key): string|bool {
            return match ($key) {
                'theme.version'=>'5.0.59', 'theme.template'=>get_template(), 'theme.id'=>'fixture',
                'app.isCustomizer'=>false,
                default=>throw new \RuntimeException('Unexpected theme service'),
            };
        }
    }
    function app(string $class): object {
        return match ($class) {
            Config::class=>new Config(),
            Builder::class=>new Builder(),
            Builder\Templates\TemplateHelper::class=>new Builder\Templates\TemplateHelper(),
            default=>throw new \RuntimeException('Unexpected theme service'),
        };
    }

    final class Builder {
        public function render(string $data, array $params): string {
            if ($_POST || $_GET || $_REQUEST || !empty($GLOBALS['shortcode_tags']) || is_user_logged_in()) {
                throw new \RuntimeException('Private request reached theme');
            }
            $props = json_decode($data,true)['children'][0]['props'];
            $slot = \YTNews\SubscriptionLayout::slot($props);
            return match ($GLOBALS['test_layout'] ?? '') {
                'throw'=>throw new \RuntimeException('Rendering unavailable'),
                'noise'=>(string) print('unwanted template output'),
                'twice'=>$slot . \YTNews\SubscriptionLayout::slot($props),
                'hidden'=>'<div class="uk-visible@m">'.$slot.'</div>',
                'link'=>'<a href="/news/">'.$slot.'</a>',
                'script'=>'<script>blocked()</script>'.$slot,
                'form'=>'<form>'.$slot.'</form>',
                'missing'=>'<div>Empty</div>',
                default=>'<!-- example --><div class="uk-section uk-section-muted"><div class="uk-container">'
                    .'<div style="background-color:#f0f3ff;display:none" onclick="unwanted()" id="token">Édition '
                    .$params['template'].'</div><img src="https://offsite.example.org/pixel">'
                    .'<div class="uk-grid tm-grid-expand"><div class="uk-width-1-1">'.$slot.'</div></div></div></div>',
            };
        }
    }
}
namespace YOOtheme\Builder { final class BuilderConfig {} }
namespace YOOtheme\Theme\Wordpress\Listener { final class LoadCustomizerData {} }
namespace YOOtheme\Html { final class Html {} }
namespace YOOtheme\Builder\Templates {
    final class TemplateHelper {
        public function match(array $view): ?array {
            $mode = $GLOBALS['test_layout'] ?? '';
            if ($mode==='none') return null;
            $node=['type'=>'yt_news_subscription','props'=>['heading_style'=>'h3','button_style'=>'secondary']];
            return ['id'=>'fixture','type'=>$view['type'],'status'=>$mode==='disabled'?'disabled':'',
                'layout'=>['type'=>'layout','children'=>match ($mode) {
                    'zero'=>[], 'double'=>[$node,$node], 'code'=>[$node,['type'=>'html']], default=>[$node],
                }]];
        }
    }
}
