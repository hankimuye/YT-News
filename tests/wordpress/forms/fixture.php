<?php
/** Synthetic WordPress requests only. A fresh process and WP bootstrap per phase. */
declare(strict_types=1);
use YTNews\{Foundation as F,Access,Subscribers,PurposeImport,ConsentTest,PrivacyRequests,LocalConsent,
    AuditTrail,VisitorContact,OptIn,FormsSignup,NewsletterEditor};
use function YTForms\{newsletter_options,newsletter_review,newsletter_authorize,newsletter_active_plan,
    newsletter_render,newsletter_document,newsletter_entry,newsletter_revoke,newsletter_resolve,field_schema};
$editorRequest=PHP_SAPI==='cli-server' && defined('RC_EDITOR_LOOPBACK') && RC_EDITOR_LOOPBACK;
if ((!$editorRequest && PHP_SAPI!=='cli')||defined('ABSPATH')||function_exists('mail')||getenv('YT_NEWS_DISPOSABLE')!=='yes') exit(2);
$work=realpath(getenv('YT_NEWS_WP_WORK')?:'missing');
$core=realpath(getenv('YT_NEWS_WP_CORE')?:'missing');
$runtime=realpath(getenv('YT_NEWS_TEST_RUNTIME')?:'missing');
$port=(int)(getenv('YT_NEWS_DB_PORT')?:35078);
if (!$work || $work!==getcwd() || !preg_match('/^rcwp_[a-f0-9]{12}$/D',basename($work))
    || !$core || !is_file($core.'/wp-settings.php') || is_file($core.'/wp-config.php') || is_file(dirname($core).'/wp-config.php')
    || !$runtime || !is_file($runtime.'/test-password') || !is_file($work.'/seed') || $port<1024 || $port>65535) exit(2);
ob_start();
define('RC_ISOLATED',true);
$defer=getenv('RC_WIZARD')==='later';
$wizard=$defer || getenv('RC_WIZARD')==='yes';
$table_prefix=($wizard?str_replace('rcwp_',$defer?'wiz_l_':'wiz_',basename($work)):basename($work)).'_';
$phase=$editorRequest?'wizard_editor_http':($argv[1]??'');
$journey=str_starts_with($phase,'journey_');
$guest=str_starts_with($phase,'journey_confirm_') || str_starts_with($phase,'journey_withdraw_');
if ($phase==='cleanup_disabled') define('YT_NEWS_ALPHA_CLEANUP',false);
if ($phase==='reset_release') define('YT_NEWS_ALPHA_CLEANUP',true);
$install=$phase==='install';
$ajax=$editorRequest || in_array($phase,['collision','checked','unchecked','replay','suppressed','revoked','mix_unchecked','mix_failed','mix_cached','mix_old','wizard_library','forms_activation'],true);
$stub=getenv('RC_THEME_MODE')==='stub';
$upgrade=getenv('RC_UPGRADE')==='yes';
define('ABSPATH',$core.'/');
define('WP_CONTENT_DIR',$work.'/wp-content');
define('DB_NAME','yt_news');
define('DB_HOST','127.0.0.1:'.$port);
define('DB_USER',getenv('YT_NEWS_DB_USER')?:'root');
define('DB_PASSWORD',trim(file_get_contents($runtime.'/test-password')));
define('DB_CHARSET','utf8mb4');
define('DB_COLLATE','');
define('WP_ENVIRONMENT_TYPE','local');
define('WP_HOME','https://rc1.example.invalid');
define('WP_SITEURL',WP_HOME);
define('WP_ADMIN',!in_array($phase,['render','mix_render','forms_activation_render'],true));
define('WP_USE_THEMES',false);
define('WP_INSTALLING',$install);
define('WP_DISABLE_FATAL_ERROR_HANDLER',true);
define('WP_DEBUG',true);
define('DISABLE_WP_CRON',true);
define('WP_HTTP_BLOCK_EXTERNAL',true);
define('AUTOMATIC_UPDATER_DISABLED',true);
define('FS_METHOD','direct');
if ($ajax) define('DOING_AJAX',true);
foreach(['AUTH_KEY','SECURE_AUTH_KEY','LOGGED_IN_KEY','NONCE_KEY','AUTH_SALT','SECURE_AUTH_SALT','LOGGED_IN_SALT','NONCE_SALT'] as $name)
    define($name,hash_hmac('sha256',$name,file_get_contents($work.'/seed')));
$route=$journey?'/wp-admin/admin-post.php':($ajax?'/wp-admin/admin-ajax.php':(WP_ADMIN?'/wp-admin/admin.php':'/index.php'));
$_SERVER=array_merge($_SERVER,['HTTP_HOST'=>'rc1.example.invalid','SERVER_NAME'=>'rc1.example.invalid',
    'REMOTE_ADDR'=>str_starts_with($phase,'mix_')?'192.0.2.11':'192.0.2.10','SERVER_PROTOCOL'=>'HTTP/1.1','REQUEST_URI'=>$route,'PHP_SELF'=>$route,
    'HTTPS'=>'on','SERVER_PORT'=>443,'REQUEST_METHOD'=>$editorRequest?$_SERVER['REQUEST_METHOD']:($ajax?'POST':'GET'),
    'DOCUMENT_ROOT'=>$work,'HTTP_ORIGIN'=>WP_HOME]);
$GLOBALS['rc_mail_attempts']=0;
function rc_check(string $label,bool $ok): void {
    if (!$ok) {
        // Only fixed labels. Keep request, database and PHP output private.
        if ($GLOBALS['journey'] || $GLOBALS['wizard'] || in_array($GLOBALS['phase'],['cleanup','cleanup_disabled','reset','reset_release','setup','forms_activation','forms_activation_render'],true)) echo 'FAIL '.$label.PHP_EOL;
        throw new RuntimeException('FAIL '.$label);
    }
    echo 'PASS '.$label.PHP_EOL;
}
function rc_done(): never {
    if ($GLOBALS['rc_mail_attempts']!==0) throw new RuntimeException('mail attempted');
    echo 'PASS complete '.$GLOBALS['phase'].PHP_EOL;
    exit;
}
if ($install) {
    function wp_new_blog_notification(...$args) {}
    $dbCheck=new mysqli('127.0.0.1',DB_USER,DB_PASSWORD,DB_NAME,$port);
    if ($dbCheck->query("SHOW TABLES LIKE '{$table_prefix}%'")->num_rows) throw new RuntimeException('Prefix collision');
    $dbCheck->close();
}
require ABSPATH.'wp-settings.php';
require_once ABSPATH.'wp-admin/includes/admin.php';
if ($install) {
    require_once ABSPATH.'wp-admin/includes/upgrade.php';
    $site=wp_install('Disposable','fixture_admin','admin@example.invalid',false,'',bin2hex(random_bytes(30)));
    rc_check("Isolated WordPress $wp_version PHP ".PHP_VERSION.' DB '.$wpdb->get_var('SELECT VERSION()'),
        (int)($site['user_id']??0)===1 && version_compare($wp_version,'7.0','>=') && is_ssl());
    rc_done();
}
$news='yt-news/yt-news.php';
$forms='yt-forms/yt-forms.php';
if (!$editorRequest) wp_set_current_user($ajax||$guest||!WP_ADMIN?0:1);
if (str_starts_with($phase,'mix_')) {
    if ($stub) require __DIR__.'/theme-guard.php';
    $prefix=$wpdb->prefix.'yt_news_';
    require __DIR__.'/mixed.php';
    throw new RuntimeException('Unknown combined form phase');
}
if ($phase==='activate'||$phase==='reactivate') {
    if ($wizard && $phase==='activate') $_REQUEST=$_GET=['action'=>$defer?'activate-selected':'activate','plugin'=>$news];
    rc_check($phase.' News on core',activate_plugin($news)===null&&is_plugin_active($news)
        &&get_option(F::STATE)['dispatch_inhibited']===true);
    rc_check($phase.' Forms RC2',activate_plugin($forms)===null&&is_plugin_active($forms));
    rc_done();
}
if (!is_plugin_active($news)||!is_plugin_active($forms)||get_option(F::STATE)['dispatch_inhibited']!==true)
    throw new RuntimeException('Missing plugin or dispatch inhibition');
$f=new F($wpdb);
$s=new Subscribers($wpdb,$f);
$p=new PurposeImport($wpdb,$s);
$consent=new LocalConsent($wpdb,$s,$p);
$prefix=$wpdb->prefix.'yt_news_';
if ($wizard) {
    if ($stub && !$defer && $phase!=='wizard_welcome') require __DIR__.'/theme-guard.php';
    if ($editorRequest) {
        // The real cookies, signed route and nonce must have passed WordPress init.
        if (get_current_user_id()!==1 || !is_ssl() || !wp_doing_ajax()) wp_die('',403);
        do_action('wp_ajax_yt_news_builder');
        wp_die('',500);
    } elseif (in_array($phase,['wizard_editor_prepare','wizard_editor_review','wizard_editor_reopen'],true)) {
        require __DIR__.'/wizard-editor.php';
    } elseif ($phase==='wizard_library') {
        require __DIR__.'/wizard-library.php';
    } elseif ($phase==='wizard_templates') {
        require __DIR__.'/templates.php';
    } else {
        require __DIR__.'/wizard.php';
    }
    rc_done();
}
if ($phase==='setup') {
    $version=$upgrade?'0.1.0-alpha.124':'0.1.0-alpha.125';
    rc_check("News $version with Forms 1.1.0-rc.2",get_file_data(WP_PLUGIN_DIR.'/'.$news,['v'=>'Version'])['v']===$version
        && YTForms\VERSION==='1.1.0-rc.2' && Access::can(Access::SETUP) && Access::can(Access::AUDIENCE));
    if ($upgrade) {
        rc_check('Skip setup before upgrading Alpha 124', (get_option(F::WIZARD,[])['step']??'')==='welcome'
            && update_option(F::WIZARD,['step'=>'skipped','resume'=>'welcome','revision'=>wp_generate_uuid4()],false));
    }
    foreach ([[$f,'initialize'],[$s,'initialize'],[$p,'initialize'],[new ConsentTest($wpdb,$s,$p),'initialize'],
        [$consent,'initialize'],[$consent,'initialize_legacy'],[$consent,'initialize_budget'],[new PrivacyRequests($wpdb,$s),'initialize']] as [$obj,$method]) {
        $ret=$obj->$method();
        rc_check(get_class($obj).' '.$method,$ret===true);
        if ($obj===$f && !$upgrade) {
            rc_check('Seed only a list without a privacy journal or optional stores',
                $f->create_list('Only a test','',wp_generate_uuid4())===true && AuditTrail::status($wpdb)==='uninitialized');
            $minimal=YTNews\AlphaReset::preview();
            rc_check('Lists-only review counts the list before subscriber setup',
                is_array($minimal) && $minimal['counts']['lists']===1 && array_sum($minimal['counts'])===1);
            rc_check('Full reset works on a lists-only site and leaves it ready',
                is_array(YTNews\AlphaReset::apply($minimal['stamp'],true,'RESET YT NEWS'))
                && $f->lists()===[] && AuditTrail::status($wpdb)==='uninitialized');
            require __DIR__.'/list-creation.php';
        }
    }
    rc_check('Real consent storage and audit',AuditTrail::initialize($wpdb)===true&&$s->readiness()['ready']);
    if ($upgrade) rc_check('Create audience',$f->create_list('Één nieuwsbrief','Test',wp_generate_uuid4())===true);
    $list=(int)$wpdb->get_var("SELECT id FROM {$prefix}lists");
    if ($upgrade) rc_check('Publish NL purpose',$list>0&&$p->publish($list,0,'Ik ontvang deze testbrief.','Test','nl')===true);
    rc_check('Seed suppression',$s->create('blocked@example.org')===true
        &&$s->suppress((string)$wpdb->get_var("SELECT id FROM {$prefix}subscribers"))===true);
    $contact=wp_insert_post(['post_title'=>'Contact','post_type'=>'page','post_status'=>'publish','post_content'=>'Contact']);
    rc_check('Public contact page',$contact>0&&update_option(VisitorContact::OPTION,(string)$contact,false)&&VisitorContact::status()==='ready');
    rc_check('Missing theme disables form catalog',newsletter_options()===[]&&NewsletterEditor::version()==='');
    switch_theme($stub?'rc-stub':'yootheme');
    file_put_contents($work.'/list',(string)$list);
    rc_done();
}
if ($stub) require __DIR__.'/theme-guard.php';
$list=(int)file_get_contents($work.'/list');
if ($journey) {
    require __DIR__.'/confirmation.php';
    throw new RuntimeException('Unknown confirmation phase');
}
if ($upgrade && in_array($phase,['bind','finish'],true)) {
    rc_check('Upgrade preserves skipped setup on '.$phase,(get_option(F::WIZARD,[])['step']??'')==='skipped');
}
if ($phase==='bind') {
    $blocked=$s->create('BLOCKED@example.org');
    rc_check(($upgrade?'Upgrade alpha.124 to alpha.125':'Fresh alpha.125').' preserves audience and suppression',
        get_file_data(WP_PLUGIN_DIR.'/'.$news,['v'=>'Version'])['v']==='0.1.0-alpha.125'
        &&is_wp_error($blocked)&&$blocked->get_error_code()==='subscriber_suppressed'&&$f->list_detail($list)['title']==='Één nieuwsbrief');
    rc_check($stub?'Theme version guard STUB only':'Installed theme 5.0.59',YTForms\supports_theme()&&NewsletterEditor::version()==='5.0.59');
    rc_check('Opt-in services ready',(new OptIn($wpdb))->readiness()==='ready');
    $options=newsletter_options();
    rc_check('One current notice',count($options)===1);
    $key=bin2hex(random_bytes(16));
    $props=['newsletter_key'=>$key,'newsletter_mode'=>'subscribe','newsletter_email'=>'f1',
        'newsletter_consent'=>'f2','newsletter_target'=>reset($options),'name'=>'Subscribe'];
    $children=[['type'=>'ytf_field','props'=>['field_type'=>'email','label'=>'Newsletter email','required'=>true]],
        ['type'=>'ytf_field','props'=>['field_type'=>'checkbox','label'=>'Subscribe','required'=>true]]];
    $layout=['type'=>'layout','children'=>[['type'=>'ytf_subscription','props'=>$props,'children'=>$children]]];
    $page=wp_insert_post(['post_type'=>'page','post_status'=>'publish','post_title'=>'Newsletter',
        'post_content'=>wp_slash('<!-- '.wp_json_encode($layout).' -->')]);
    $review=newsletter_review($page,$key);
    rc_check('Published form starts unapproved',isset($review['review'])&&!$review['active']&&!newsletter_active_plan($page,$key));
    rc_check('Authorize once and reject old review',newsletter_authorize($page,$key,$review['review'])
        &&!newsletter_authorize($page,$key,$review['review']));
    file_put_contents($work.'/form',json_encode([$page,$key],JSON_THROW_ON_ERROR));
    rc_done();
}
[$page,$key]=json_decode(file_get_contents($work.'/form'),true,flags:JSON_THROW_ON_ERROR);
if ($phase==='render') {
    $GLOBALS['wp_query']=new WP_Query(['page_id'=>$page,'post_type'=>'page','post_status'=>'publish']);
    $node=newsletter_document($page)['nodes'][$key];
    $error=null;
    $fields=field_schema($node['children'],$error);
    $preview=newsletter_render($node['props'],$fields,true,$error);
    $live=newsletter_render($node['props'],$fields,false,$error);
    rc_check('Anonymous render uses approved notice and preview remains inert',!is_user_logged_in()&&newsletter_options()===[]
        &&($preview['token']??null)===''&&isset($live['token'])&&newsletter_resolve($live['token'])['notice']['list']===$list);
    file_put_contents($work.'/token',$live['token']);
    rc_done();
}
$token=file_get_contents($work.'/token');
function rc_counts(): array {
    global $wpdb,$prefix;
    $counts=[];
    foreach (['subscribers','memberships','local_consent'] as $suffix) {
        $v=$wpdb->get_var("SELECT COUNT(*) FROM {$prefix}{$suffix}");
        if ($v===null||$wpdb->last_error!=='') throw new RuntimeException('Count query failed');
        $counts[]=(int)$v;
    }
    return $counts;
}
if ($phase==='forms_activation_render') {
    require __DIR__.'/forms-activation-render.php';
    rc_done();
}
if ($phase==='forms_activation') {
    require __DIR__.'/forms-activation.php';
    rc_done();
}
if ($phase==='list_setup') {
    require __DIR__.'/list-creation.php';
    rc_done();
}
if ($phase==='reset') {
    require __DIR__.'/reset.php';
    rc_done();
}
if ($phase==='cleanup') {
    require __DIR__.'/cleanup.php';
    rc_done();
}
if ($phase==='cleanup_disabled' || $phase==='reset_release') {
    rc_check('Disabling alpha cleanup removes both admin routes',
        !YTNews\AlphaCleanup::enabled() && !has_action('admin_post_yt_news_alpha_cleanup')
        && !has_action('admin_post_nopriv_yt_news_alpha_cleanup'));
    rc_check('Disabling alpha cleanup removes the full reset service and action',
        !class_exists(YTNews\AlphaReset::class,false) && !class_exists(YTNews\AlphaResetAdmin::class,false)
        && !has_action('admin_post_yt_news_alpha_reset') && !has_action('admin_post_nopriv_yt_news_alpha_reset'));
    $_GET=['page'=>'yt-news-tools','alpha_cleanup'=>'review','alpha_reset'=>'review'];
    ob_start();
    (new YTNews\Admin($f))->tools();
    $html=ob_get_clean();
    rc_check('Disabled cleanup has no maintenance panel or preview even on a saved review URL',
        !str_contains($html,'yt-news-alpha-reset') && !str_contains($html,'id="yt-news-alpha-cleanup"') && !str_contains($html,'yt_news_alpha_cleanup')
        && is_wp_error(YTNews\AlphaCleanup::preview()));
    rc_done();
}
if ($ajax) {
    $_FILES=[];
    $_POST=$_REQUEST=['action'=>'ytf_subscription','token'=>$token,'website'=>'',
        'ytf_fields'=>['f1'=>$phase==='suppressed'?'blocked@example.org':'reader@example.org']+
            ($phase==='unchecked'?[]:['f2'=>'1'])];
    class RcReply extends RuntimeException {}
    add_filter('wp_die_ajax_handler', static fn()=>static function(){throw new RcReply();},PHP_INT_MAX);
    $seen=false;
    $synced=false;
    if ($phase==='checked'||$phase==='collision') {
        $lock='ytnews_marker_'.substr(hash('sha256',DB_NAME.':'.$prefix.'subscribers'),0,44);
        $waitFor=static function (string $path) {
            $end=microtime(true)+20;
            do {
                if (is_file($path)) return;
                usleep(10000);
            } while (microtime(true)<$end);
            throw new RuntimeException('Concurrent phase not reached');
        };
        if ($phase==='collision') {
            $waitFor($work.'/locked');
            $owner=(string)$wpdb->get_var($wpdb->prepare('SELECT IS_USED_LOCK(%s)',$lock));
            $session=(string)$wpdb->get_var('SELECT CONNECTION_ID()');
            if (!ctype_digit($owner)||!ctype_digit($session)||$owner===$session
                ||$owner!==file_get_contents($work.'/locked')) throw new RuntimeException('No overlapping writer');
        }
        add_filter('query',static function(string $sql) use (&$seen,&$synced,$phase,$work,$lock,$waitFor,$wpdb) {
            if (str_contains($sql,"GET_LOCK('$lock',0)")) $seen=true;
            if ($seen && !$synced && $phase==='checked' && trim($sql)==='SELECT CONNECTION_ID()') {
                $synced=true;
                $id=(string)$wpdb->get_var('SELECT CONNECTION_ID() AS fixture_owner');
                if ((string)$wpdb->get_var($wpdb->prepare('SELECT IS_USED_LOCK(%s)',$lock))!==$id||!ctype_digit($id))
                    throw new RuntimeException('Missing lock ownership');
                file_put_contents($work.'/locked.tmp',$id);
                rename($work.'/locked.tmp',$work.'/locked');
                $waitFor($work.'/collided');
            }
            return $sql;
        },PHP_INT_MAX);
    }
    ob_start();
    try {
        do_action('wp_ajax_nopriv_ytf_subscription');
        throw new RuntimeException('No response');
    } catch (RcReply) { $json=json_decode(ob_get_clean(),true,flags:JSON_THROW_ON_ERROR); }
    if ($phase==='collision') {
        rc_check('Independent connection met active site lock, no partial insert',
            $seen && $json===['success'=>true,'data'=>['code'=>'newsletter','subscription'=>'unavailable','contact'=>'none']]
            && rc_counts()===[1,0,0]&&$owner===(string)$wpdb->get_var($wpdb->prepare('SELECT IS_USED_LOCK(%s)',$lock)));
        touch($work.'/collided');
    } elseif (in_array($phase,['unchecked','revoked'],true)) {
        rc_check($phase.' rejected without mutation',
            $json===['success'=>false,'data'=>['code'=>$phase==='unchecked'?'invalid':'token']]
            &&rc_counts()===($phase==='unchecked'?[1,0,0]:[2,1,2]));
    } else {
        rc_check($phase.' anonymous signup response and SQL counts',
            ($phase!=='checked'||$synced)
            &&$json===['success'=>true,'data'=>['code'=>'newsletter','subscription'=>'received','contact'=>'none']]
            &&rc_counts()===[2,1,2]);
    }
    rc_done();
}
if ($phase==='deactivate') {
    deactivate_plugins([$forms,$news]);
    rc_check('Both plugins deactivated, dispatch inhibited',!is_plugin_active($forms)&&!is_plugin_active($news)
        &&get_option(F::STATE)['dispatch_inhibited']===true);
    rc_done();
}
if ($phase==='review'||$phase==='finish') {
    $id=(string)$wpdb->get_var("SELECT id FROM {$prefix}subscribers WHERE email='reader@example.org' AND status='unverified'");
    $row=$wpdb->get_row($wpdb->prepare("SELECT m.status,d.ref_id,i.id,i.actor_id FROM {$prefix}memberships m
        JOIN {$prefix}local_consent i ON i.subscriber_id=m.subscriber_id AND i.list_id=m.list_id
        JOIN {$prefix}local_consent d ON d.subscriber_id=m.subscriber_id AND d.list_id=m.list_id
        WHERE m.subscriber_id=%s AND m.list_id=%d AND i.source='double_opt_in' AND i.source=d.source
        AND i.version=1 AND d.version=1 AND i.kind='intent' AND d.kind='dispatch' AND i.state='queued' AND d.state='queued'",$id,$list),ARRAY_A);
    rc_check($phase.' only pending membership and linked queued pair, no grant',Subscribers::valid_id($id)
        &&rc_counts()===[2,1,2]&&($row['status']??'')==='pending'&&$row['id']===$row['ref_id']&&(int)$row['actor_id']===0
        &&((new OptIn($wpdb))->statuses($id)[$list]??'')==='queued');
    if ($phase==='review') {
        $old=newsletter_entry($key);
        rc_check('Revoking form invalidates cached token',newsletter_revoke($page,$key,$old['revision'])&&newsletter_resolve($token)===null);
    } else {
        rc_check('Revocation persists after reactivation, dispatch inhibited',
            newsletter_resolve($token)===null&&get_option(F::STATE)['dispatch_inhibited']===true);
    }
    rc_done();
}
throw new RuntimeException('Unknown phase');
