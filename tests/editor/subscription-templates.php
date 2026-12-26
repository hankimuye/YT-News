<?php
declare(strict_types=1);

// Run with PHP CLI 8.3+. The theme and WordPress are stand-ins. The registration,
// preview matching, element definition and element renderer belong to the plugin.
namespace {
    if (PHP_SAPI!=='cli' || defined('ABSPATH')) { exit(1); }
    define('ABSPATH',__DIR__.'/');
    const PLUGIN=__DIR__.'/../../yt-news/';

    function check(bool $valid,string $label): void {
        if (!$valid) { throw new RuntimeException($label); }
        echo "PASS $label\n";
    }

    $ssl=$designer=$customizer=true;
    $admin=false;
    $theme=['Name'=>'YOOtheme','Version'=>'5.0.59'];
    function get_template(): string { return 'yootheme'; }
    function wp_get_theme($name): object {
        return new class {
            public function get($key) { return $GLOBALS['theme'][$key]; }
        };
    }
    function is_ssl(): bool { return $GLOBALS['ssl']; }
    function is_multisite(): bool { return false; }
    function is_admin(): bool { return $GLOBALS['admin']; }
    function current_user_can($permission): bool { return $permission==='edit_theme_options' && $GLOBALS['designer']; }
    function home_url($path): string { return 'https://site.example.org'.$path; }
    function add_query_arg(array $args,string $url): string { return $url.'?'.http_build_query($args); }
    function add_action($name,$callback,$priority=10): void { $GLOBALS['hooks'][$name][$priority]=$callback; }
    function add_filter($name,$callback,$priority=10): void { add_action($name,$callback,$priority); }
    function status_header($status): void { $GLOBALS['status']=$status; }
    function nocache_headers(): void { $GLOBALS['uncached']=true; }
    function __($text,$domain): string { return $text; }
    function esc_html($text): string { return htmlspecialchars($text,ENT_QUOTES); }
    function esc_html__($text,$domain): string { return esc_html($text); }
    function esc_attr($text): string { return esc_html($text); }

    final class WP_Query {
        public function __construct(private bool $main=true) {}
        public function is_main_query(): bool { return $this->main; }
    }
}

namespace YOOtheme {
    final class Builder {
        public array $types=[];
        public function addType($name,$file): void { $this->types[$name]=$file; }
    }
    final class Config {
        public array $module=[];
        public string $type='error-404';
        public function load($file): void { $this->module=require $file; }
        public function get($key) {
            return $key==='app.template.type' ? $this->type : ($key==='app.isCustomizer' && $GLOBALS['customizer']);
        }
    }
    function app($id=null): Config {
        static $config;
        return $config??=new Config();
    }
    final class Event {
        public static array $events=[];
        public static function on($event,$fn,$priority=0): void { self::$events[$event]=[$fn,$priority]; }
    }
}

namespace YOOtheme\Builder {
    final class BuilderConfig extends \ArrayObject {
        public function merge(array $config): void {
            $this->exchangeArray(array_replace_recursive($this->getArrayCopy(),$config));
        }
    }
}

namespace YTNews {
    final class SubscriptionLayout {
        public static string $marker='';
        public static function slot(array $props): string { return self::$marker; }
    }
}

namespace {
    use YOOtheme\Builder;
    use YOOtheme\Builder\BuilderConfig;
    use YOOtheme\Event;
    use YTNews\SubscriptionElement;
    use YTNews\SubscriptionLayout;
    use YTNews\SubscriptionTemplates;

    require_once PLUGIN.'includes/class-subscription-element.php';
    require_once PLUGIN.'includes/class-subscription-templates.php';
    SubscriptionTemplates::register();
    $setup=current($hooks['after_setup_theme']);
    $theme['Version']='5.0.58';
    $setup();
    $theme['Version']='5.0.59';
    $ssl=false;
    $setup();
    $ssl=true;
    foreach (['yt_news_editor','yt_news_canvas'] as $private) {
        $_GET=[$private=>'private'];
        $setup();
    }
    check(!Event::$events && !YOOtheme\app()->module,'Old themes, HTTP and newsletter editing skip subscription templates');
    $_GET=[];
    $setup();
    $builder=new Builder();
    (YOOtheme\app()->module['extend'][Builder::class])($builder);
    check(array_keys($builder->types)===['yt_news_subscription'],'Registration adds only the subscription element');
    $definition=require $builder->types['yt_news_subscription'];
    $render=$definition['templates']['render'];
    check($definition['name']==='yt_news_subscription' && $definition['group']==='YT News'
        && is_file($render),'The registered element resolves its render template');

    [$options,$optionsPriority]=Event::$events[BuilderConfig::class];
    [$link]=Event::$events['builder.template.load'];
    [$view,$viewPriority]=Event::$events['builder.template'];
    check($optionsPriority>-20 && $viewPriority<0,'Options precede native menu assembly and the preview follows native matching');
    $native=['error-404'=>['label'=>'Error 404']];
    $config=new BuilderConfig(['templates'=>$native]);
    $designer=false;
    $options($config);
    check($config['templates']===$native,'No template choices for an unauthorized user');
    $designer=true;
    $options($config);
    $types=['yt-news-confirm','yt-news-confirmed','yt-news-unsubscribe','yt-news-unsubscribed','yt-news-invalid'];
    $choices=array_diff_key($config['templates'],$native);
    check(array_keys($choices)===$types && array_intersect_key($config['templates'],$native)===$native,
        'The five YT News pages coexist with the original 404 choice');
    $ordinary=['id'=>'original','type'=>'error-404','url'=>home_url('?p=-1')];
    check($link($ordinary)===$ordinary && $view(new WP_Query())===null,'Ordinary template URLs and page views are unchanged');

    $renderer=new class {
        public function el($tag): self { return $this; }
        public function __invoke($props,$attrs): string { return '<div>'; }
        public function end(): string { return '</div>'; }
        public function show(string $file,array $props): string {
            $attrs=[];
            ob_start();
            require $file;
            return (string)ob_get_clean();
        }
    };
    $samples=[];
    $_POST=['token'=>'private-example-only','review'=>'private-review-example'];
    foreach ($types as $type) {
        $choice=$choices[$type];
        check($choice['group']==='YT News' && $choice['label']===SubscriptionElement::labels()[$type],"$type appears in the YT News group");
        $template=$link(['type'=>$type,'id'=>'sample']);
        parse_str(parse_url($template['url'],PHP_URL_QUERY),$_GET);
        $match=$view(new WP_Query());
        check($_GET===['p'=>'-1','yt_news_template'=>$type] && $match['type']===$type
            && SubscriptionTemplates::preview()===$type && $view(new WP_Query(false))===null,"$type has a dedicated preview on the main query only");
        $html=$renderer->show($render,[]);
        check(str_contains($html,esc_html($choice['label'])) && !str_contains($html,'private-')
            && !preg_match('~<(?:form|input|button|a|script|iframe)\b|\s(?:href|action|onclick)=~i',$html),
            "$type renders an inert sample without form actions or links");
        $samples[]=strip_tags($html);
    }
    check(count(array_unique($samples))===5,'The editor distinguishes all five page states');
    $_GET['yt_news_template']='yt-news-confirm';
    $valid=$_GET;
    $setup();
    $canvas=current($hooks['get_header']);
    $canvas();
    check(!isset($hooks['wp_head']) && !isset($hooks['pre_get_document_title']),
        'The ordinary 404 template keeps its own header and title');
    YOOtheme\app()->type=$valid['yt_news_template'];
    $canvas();
    ob_start();
    current($hooks['wp_head'])();
    $style=ob_get_clean();
    check(str_contains($style,'yt-news-preview') && current($hooks['pre_get_document_title'])()===$choices['yt-news-confirm']['label'],
        'A matched preview uses its own title and shows the template without site navigation');
    $styled=$renderer->show($render,['panel_style'=>'secondary','heading_style'=>'h3','button_style'=>'default']);
    check(str_contains($styled,'uk-card-secondary') && str_contains($styled,'uk-h3')
        && str_contains($styled,'uk-button-default'),'The sample reflects each style control');
    $invalid=array_fill_keys(['panel_style','heading_style','button_style'],'unexpected');
    check($renderer->show($render,$invalid)===$renderer->show($render,$definition['defaults']),
        'Unrecognized style values return to the element defaults');
    foreach ([[false,true,false],[true,false,false],[true,true,true]] as [$designer,$customizer,$admin]) {
        check(SubscriptionTemplates::preview()==='' && $view(new WP_Query())===null,
            'Only an authorized frontend customizer session can use the preview URL');
    }
    $designer=$customizer=true;
    $admin=false;
    foreach ([[],['yt_news_template'=>$types[0]],['p'=>'-1','yt_news_template'=>'error-404'],
              ['p'=>'-1','yt_news_template'=>[$types[0]]]] as $_GET) {
        check(SubscriptionTemplates::preview()==='' && $renderer->show($render,[])==='','Unrelated or malformed requests have no sample');
    }
    $_GET=$valid;
    SubscriptionLayout::$marker='UniqueLiveSlot';
    $live=$renderer->show($render,[]);
    check(trim(strip_tags($live))==='UniqueLiveSlot','A live slot never includes sample copy');
}
