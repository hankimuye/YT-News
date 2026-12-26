<?php
/** CLI-only fallback. These names satisfy the theme version check, never the builder. */
namespace YOOtheme {
    if (!defined('RC_ISOLATED') || !RC_ISOLATED || (PHP_SAPI!=='cli'
        && !(PHP_SAPI==='cli-server' && defined('RC_EDITOR_LOOPBACK') && RC_EDITOR_LOOPBACK))) { exit(2); }
    final class Event {}
    final class Builder {}
    final class Url {
        public static function route(string $name,array $args): string {
            if (getenv('RC_WIZARD')!=='yes' || $name!=='customizer' || ($args['section']??'')!=='builder')
                throw new \RuntimeException('Unexpected editor route');
            return \add_query_arg($args,\admin_url('customize.php'));
        }
    }
    final class Config {
        function get(string $key): string|bool {
            return match ($key) {
                'theme.version'=>'5.0.59', 'theme.template'=>get_template(),
                'app.isCustomizer'=>false,
                default=>throw new \RuntimeException('Unexpected theme service'),
            };
        }
    }
    function app(string $class): Config {
        if ($class!==Config::class) throw new \RuntimeException('Unexpected theme service');
        return new Config();
    }
}
namespace YOOtheme\Builder { final class BuilderConfig {} }
namespace YOOtheme\Theme\Wordpress\Listener { final class LoadCustomizerData {} }
namespace YOOtheme\Html { final class Html {} }
