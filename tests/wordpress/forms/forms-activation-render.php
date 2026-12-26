<?php
/** Check the actual subscription PHP template on a fresh anonymous WordPress request. */
declare(strict_types=1);
use function YTForms\{newsletter_document,newsletter_resolve};
if (!defined('RC_ISOLATED') || !RC_ISOLATED || PHP_SAPI!=='cli' || function_exists('mail')
    || getenv('YT_NEWS_DISPOSABLE')!=='yes' || $phase!=='forms_activation_render'
    || WP_HOME!=='https://rc1.example.org' || is_admin() || wp_doing_ajax() || is_user_logged_in()) exit(2);

// Supply only the outer tag helper expected by the plugin's template. The form, notice,
// status and token are rendered by the installed Forms plugin.
$view=new class {
    public function el(string $tag,array $options): self { return $this; }
    public function __invoke(array $props,array $attrs): string { return '<div>'; }
    public function end(): string { return '</div>'; }
    public function render(array $node): string {
        $attrs=[];
        $props=$node['props'];
        $children=$node['children'];
        ob_start();
        require WP_PLUGIN_DIR.'/yt-forms/elements/subscription/templates/template.php';
        return ob_get_clean();
    }
};
[[$activeId,$activeKey],[$offId,$offKey]]=json_decode(file_get_contents($work.'/activated-forms'),true,flags:JSON_THROW_ON_ERROR);
unlink($work.'/activated-forms');
$node=newsletter_document($activeId)['nodes'][$activeKey];
$static=static fn()=>'page';
$front=static fn()=>(string)$activeId;
add_filter('pre_option_show_on_front',$static);
add_filter('pre_option_page_on_front',$front);
$GLOBALS['wp_query']=new WP_Query(['page_id'=>$activeId,'post_type'=>'page','post_status'=>'publish']);
$html=$view->render($node);
$tags=new WP_HTML_Tag_Processor($html);
rc_check('A signed-out reader sees the connected subscription on a static homepage',
    is_front_page() && is_page($activeId) && $tags->next_tag('FORM')
    && $tags->get_attribute('data-ytf-contact')==='live' && $tags->get_attribute('data-ytf-subscription')==='subscribe'
    && str_contains($html,'Updated subscription wording.') && !str_contains($html,'temporarily unavailable'));
$token='';
$fields=[];
while ($tags->next_tag('INPUT')) {
    $name=$tags->get_attribute('name');
    if ($name==='token') $token=$tags->get_attribute('value');
    if ($tags->get_attribute('required')!==null && is_string($name)) $fields[$name]=$tags->get_attribute('type');
}
rc_check('The public form has a required email, separate consent and a usable current notice token',
    $fields===['ytf_fields[f1]'=>'email','ytf_fields[f2]'=>'checkbox'] && is_string($token)
    && (newsletter_resolve($token)['notice']['notice']??null)==='Updated subscription wording.');
file_put_contents($work.'/activated-token',$token);
remove_filter('pre_option_show_on_front',$static);
remove_filter('pre_option_page_on_front',$front);
$GLOBALS['wp_query']=new WP_Query(['post_type'=>'post','posts_per_page'=>1]);
rc_check('A posts index cannot borrow the subscription from the static page',
    !is_singular() && !str_contains($view->render($node),'<form '));
$GLOBALS['wp_query']=new WP_Query(['page_id'=>$offId,'post_type'=>'page','post_status'=>'publish']);
$off=$view->render(newsletter_document($offId)['nodes'][$offKey]);
rc_check('A revoked form stays unavailable on its own published page',
    is_page($offId) && !str_contains($off,'<form ') && !str_contains($off,'name="token"'));
