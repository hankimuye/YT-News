<?php
/** Extra isolated core checks for a combined form and the two independent plugins. */
declare(strict_types=1);

use YTNews\{Foundation,Subscribers};
use function YTForms\{newsletter_options,newsletter_review,newsletter_authorize,newsletter_document,
    newsletter_render,newsletter_resolve,field_schema};

if (!defined('RC_ISOLATED') || !RC_ISOLATED || PHP_SAPI!=='cli' || (function_exists('mail')
    && ($phase!=='mix_failed' || !(new ReflectionFunction('mail'))->isUserDefined()))) exit(2);

function rc_mixed_rows(): bool {
    global $wpdb,$prefix;
    $row=$wpdb->get_row("SELECT s.status AS subscriber,m.status AS membership FROM {$prefix}subscribers s
        JOIN {$prefix}memberships m ON s.id=m.subscriber_id WHERE s.email='mapped@example.org'",ARRAY_A);
    return rc_counts()===rc_expected_counts(true,true)
        && rc_signup_states('mapped@example.org',['intent:handed_off','dispatch:released','intent:pending','dispatch:accepted'])
        && $row===['subscriber'=>'unverified','membership'=>'pending']
        && (int)$wpdb->get_var("SELECT COUNT(*) FROM {$prefix}subscribers
            WHERE email IN ('reply@example.org','offline@example.org','skipped@example.org')")===0;
}

function rc_mixed_reply(string $action,string $token,array $fields): array {
    if (is_user_logged_in() || !wp_doing_ajax()) throw new RuntimeException('Expected anonymous AJAX');
    $_FILES=[];
    $_POST=$_REQUEST=['action'=>$action,'website'=>'','token'=>$token,'ytf_fields'=>$fields];
    add_filter('wp_die_ajax_handler',static fn()=>static function(){throw new RcStop();},PHP_INT_MAX);
    ob_start();
    try {
        do_action('wp_ajax_nopriv_'.$action);
        throw new RuntimeException('No AJAX response');
    } catch (RcStop) {
        return json_decode(ob_get_clean(),true,flags:JSON_THROW_ON_ERROR);
    }
}
class RcStop extends RuntimeException {}

if ($phase==='mix_bind') {
    $options=newsletter_options();
    $key=bin2hex(random_bytes(16));
    $props=['newsletter_key'=>$key,'newsletter_mode'=>'mixed','newsletter_email'=>'f2',
        'newsletter_consent'=>'f3','newsletter_target'=>reset($options),'recipient'=>'owner@example.org',
        'name'=>'Contact and subscribe'];
    $children=[];
    foreach ([['email','Reply to',true],['email','Newsletter email',true],['checkbox','Subscribe',false],
              ['textarea','Contact message',true]] as [$kind,$label,$required]) {
        $children[]=['type'=>'ytf_field','props'=>['field_type'=>$kind,'label'=>$label,'required'=>$required]];
    }
    $layout=['type'=>'layout','children'=>[['type'=>'ytf_subscription','props'=>$props,'children'=>$children]]];
    $page=wp_insert_post(['post_type'=>'page','post_status'=>'publish','post_title'=>'Contact',
        'post_content'=>wp_slash('<!-- '.wp_json_encode($layout).' -->')]);
    $review=newsletter_review($page,$key);
    rc_check('Approve a combined form with distinct reply and subscription addresses',
        isset($review['review'])&&newsletter_authorize($page,$key,$review['review']));
    file_put_contents($work.'/combined',json_encode([$page,$key],JSON_THROW_ON_ERROR));
    $files=get_included_files();
    rc_check('Forms loads before News on the original site',
        in_array(WP_PLUGIN_DIR.'/'.$forms,$files,true) && in_array(WP_PLUGIN_DIR.'/'.$news,$files,true)
        && array_search(WP_PLUGIN_DIR.'/'.$forms,$files,true)<array_search(WP_PLUGIN_DIR.'/'.$news,$files,true));
    update_option('active_plugins',[$news,$forms]);
    rc_done();
}
if ($phase==='mix_render') {
    $files=get_included_files();
    rc_check('News loads before Forms on the reversed site',
        in_array(WP_PLUGIN_DIR.'/'.$forms,$files,true) && in_array(WP_PLUGIN_DIR.'/'.$news,$files,true)
        && array_search(WP_PLUGIN_DIR.'/'.$news,$files,true)<array_search(WP_PLUGIN_DIR.'/'.$forms,$files,true));
    [$page,$key]=json_decode(file_get_contents($work.'/combined'),true,flags:JSON_THROW_ON_ERROR);
    $GLOBALS['wp_query']=new WP_Query(['page_id'=>$page,'post_type'=>'page','post_status'=>'publish']);
    $node=newsletter_document($page)['nodes'][$key];
    $error=null;
    $fields=field_schema($node['children'],$error);
    $live=newsletter_render($node['props'],$fields,false,$error);
    rc_check('Combined form resolves with optional consent in a visitor request',
        !is_user_logged_in() && !empty($live['token']) && $live['mode']==='mixed' && !empty($live['notice']));
    file_put_contents($work.'/combined-token',$live['token']);
    rc_done();
}
$ticket=file_get_contents($work.'/combined-token');
if ($phase==='mix_suspend') {
    deactivate_plugins($news);
    rc_check('Deactivate News alone',!is_plugin_active($news)&&is_plugin_active($forms));
    rc_done();
}
if ($phase==='mix_restart') {
    rc_check('Reactivate News without resubmission',activate_plugin($news)===null&&rc_mixed_rows());
    rc_done();
}
if ($phase==='mix_resume') {
    rc_check('No replay after reactivation and dispatch stays inhibited',
        rc_mixed_rows()&&get_option(Foundation::STATE)['dispatch_inhibited']===true);
    deactivate_plugins($forms);
    rc_check('Deactivate Forms alone',!is_plugin_active($forms)&&is_plugin_active($news));
    rc_done();
}
if ($phase==='mix_solo') {
    $service=new Subscribers($wpdb,new Foundation($wpdb));
    rc_check('News retains its audience without Forms',!defined('YTForms\\VERSION')
        && $service->readiness()['ready']&&rc_mixed_rows()&&!has_action('wp_ajax_nopriv_ytf_subscription'));
    rc_check('Restore Forms 1.1.0 without replay',activate_plugin($forms)===null && rc_mixed_rows());
    rc_done();
}
if ($phase==='mix_old') {
    rc_check('Stable Forms 1.0.0 exposes no newsletter handler',
        YTForms\VERSION==='1.0.0'&&!has_action('wp_ajax_nopriv_ytf_subscription'));
    foreach (['ytf_contact','ytf_form'] as $action) {
        $reply=rc_mixed_reply($action,$ticket,['f1'=>'reply@example.org','f3'=>'1']);
        rc_check('Cached 1.1.0 submission rejected by '.$action.' on 1.0.0',
            $reply===['success'=>false,'data'=>['code'=>'token']] && rc_mixed_rows());
    }
    rc_done();
}
if ($phase==='mix_restored') {
    rc_check('In-place return to 1.1.0 keeps the pending enrollment and sends nothing',
        YTForms\VERSION==='1.1.0'&&has_action('wp_ajax_nopriv_ytf_subscription')
        &&rc_mixed_rows()&&get_option(Foundation::STATE)['dispatch_inhibited']===true);
    rc_done();
}
if (in_array($phase,['mix_unchecked','mix_failed','mix_cached'],true)) {
    $GLOBALS['rc_recorder']=0;
    $mailbox=match ($phase) {
        'mix_unchecked'=>'skipped@example.org','mix_failed'=>'mapped@example.org','mix_cached'=>'offline@example.org'
    };
    $input=['f1'=>'reply@example.org','f2'=>$mailbox,'f4'=>'Synthetic contact message'];
    if ($phase!=='mix_unchecked') $input['f3']='1';
    $reply=rc_mixed_reply('ytf_subscription',$ticket,$input);
    rc_check($phase.' invokes exactly one contact notification at the local recorder',
        $GLOBALS['rc_recorder']===1 && !empty($reply['success']));
    if ($phase==='mix_unchecked') {
        rc_check('Unchecked contact keeps all newsletter tables unchanged',
            $reply['data']['code']==='sent'&&rc_counts()===rc_expected_counts(true));
    } elseif ($phase==='mix_failed') {
        rc_check('Only the mapped address gets a confirmation even if the contact notification fails',
            $reply['data']===['code'=>'newsletter','subscription'=>'received','contact'=>'failed']
            && $GLOBALS['rc_mail_hooks']===1 && $GLOBALS['rc_envelopes']===1 && rc_mixed_rows());
    } else {
        rc_check('Cached contact still works with News disabled and no enrollment',
            !class_exists('YTNews\\FormsSignup',false)
            && $reply['data']===['code'=>'newsletter','subscription'=>'unavailable','contact'=>'sent']&&rc_mixed_rows());
    }
    rc_done();
}
