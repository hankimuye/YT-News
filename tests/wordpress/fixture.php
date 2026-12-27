<?php
/** M01 local-only qualification with real WordPress bootstrap. See run-wp.py. */
declare(strict_types=1);
use YTNews\{Foundation as F,Access,Subscribers,PurposeImport,ConsentTest,PrivacyRequests,LocalConsent,AuditTrail,ExpiryMaintenance as Expiry};
if (PHP_SAPI!=='cli'||defined('ABSPATH')||function_exists('mail')||getenv('YT_NEWS_DISPOSABLE')!=='yes'){exit(2);}
$isolated=realpath(getenv('YT_NEWS_WP_WORK')?:'missing');$core=realpath(getenv('YT_NEWS_WP_CORE')?:'missing');$runtime=realpath(getenv('YT_NEWS_TEST_RUNTIME')?:'missing');
if(!$core||!$runtime||!$isolated||!preg_match('/^ytcore_[0-9a-f]{12}$/D',basename($isolated))||!is_file($isolated.'/seed')||!is_file($runtime.'/test-password')){exit(2);}
ob_start();
$table_prefix=basename($isolated).'_';
$phase=$argv[1]??''; $newsite=$phase==='install';
if($phase==='cron'){define('DOING_CRON',true);}
define('ABSPATH',$core.'/'); define('WP_CONTENT_DIR',$isolated.'/wp-content');
define('DB_NAME','yt_news');define('DB_HOST','127.0.0.1:35078');define('DB_USER','root');define('DB_PASSWORD',trim(file_get_contents($runtime.'/test-password')));
define('DB_CHARSET','utf8mb4');define('DB_COLLATE','');define('WP_ENVIRONMENT_TYPE','local');
define('WP_HOME','https://fixture.example.invalid');define('WP_SITEURL',WP_HOME);
define('WP_ADMIN',true);define('WP_USE_THEMES',false);define('WP_DEBUG',true);define('WP_DEBUG_DISPLAY',true);
define('WP_DISABLE_FATAL_ERROR_HANDLER',true); define('DISABLE_WP_CRON',true);define('WP_HTTP_BLOCK_EXTERNAL',true);define('AUTOMATIC_UPDATER_DISABLED',true);
define('FS_METHOD','direct');define('WP_INSTALLING',$newsite);
foreach(['AUTH_KEY','SECURE_AUTH_KEY','LOGGED_IN_KEY','NONCE_KEY','AUTH_SALT','SECURE_AUTH_SALT','LOGGED_IN_SALT','NONCE_SALT'] as $name){define($name,hash_hmac('sha256',$name,file_get_contents($isolated.'/seed')));}
$_SERVER=array_merge($_SERVER,['HTTP_HOST'=>'fixture.example.invalid','SERVER_NAME'=>'fixture.example.invalid','REMOTE_ADDR'=>'192.0.2.20','SERVER_PROTOCOL'=>'HTTP/1.1','REQUEST_URI'=>'/wp-admin/admin.php','PHP_SELF'=>'/wp-admin/admin.php','HTTPS'=>'on','SERVER_PORT'=>443,'REQUEST_METHOD'=>'GET','DOCUMENT_ROOT'=>$isolated]);
if($newsite){
    function wp_new_blog_notification(...$args){/* Suppress core's installation notice. */}
    $conn=new mysqli('127.0.0.1',DB_USER,DB_PASSWORD,DB_NAME,35078);
    if($conn->query("SHOW TABLES LIKE '{$table_prefix}%'")->num_rows){throw new RuntimeException('fixture collision');}
    $conn->close();
}
function verify_m01(string $id,bool $ok):void{if(!$ok){throw new RuntimeException('FAIL '.$id);}echo 'PASS '.$id.PHP_EOL;}
/** Check real registrations after a complete bootstrap, including after reinstall. */
function m01_build_controls(bool $prior): bool {
    global $wpdb;
    $expected=$prior?'1.0.0-rc.6':'1.0.0-rc.7';
    $header=get_file_data(WP_PLUGIN_DIR.'/yt-news/yt-news.php',['version'=>'Version']);
    if ($header['version']!==$expected || F::build()!==$expected || F::alpha() || ConsentTest::privacy_table($wpdb)!==null) return false;
    foreach (['alpha_cleanup','alpha_reset','test_init','sub_export'] as $action) {
        if (has_action('admin_post_yt_news_'.$action)
            || has_action('admin_post_nopriv_yt_news_'.$action)) return false;
    }
    return has_action('admin_post_yt_news_local_init') && has_action('admin_post_yt_news_privacy_request');
}
require ABSPATH.'wp-settings.php';
require_once ABSPATH.'wp-admin/includes/admin.php';
if($newsite){
    require_once ABSPATH.'wp-admin/includes/upgrade.php';
    $created=wp_install('Test','fixture_admin','admin@example.invalid',false,'',bin2hex(random_bytes(26)));
    verify_m01('P04 WordPress '.$wp_version.' core installed with disposable prefix',($created['user_id']??null)===1);
    exit;
}
$slug='yt-news/yt-news.php';
wp_set_current_user(1);
if($phase==='activate'||$phase==='reactivate'){
    $result=activate_plugin($slug);
    verify_m01('P04 '.$phase.' on WordPress without a theme or other normal plugins',$result===null&&get_option('active_plugins')===[$slug]);
    verify_m01('P04 inhibited after '.$phase,get_option(F::STATE)['dispatch_inhibited']===true);
    exit;
}
if(!is_plugin_active($slug)||!class_exists(F::class)||get_option(F::STATE)['dispatch_inhibited']!==true){throw new RuntimeException('plugin not active or fail-open');}
$f=new F($wpdb); $s=new Subscribers($wpdb,$f); $p=new PurposeImport($wpdb,$s); $consent=new LocalConsent($wpdb,$s,$p);
if($phase==='setup'){
    verify_m01('S01 WordPress administrator receives audience grant and mapped setup',get_role('administrator')->has_cap(F::CAP)&&Access::can(Access::SETUP)&&Access::can(Access::AUDIENCE));
    verify_m01('P04 no initial plugin schedule',!wp_next_scheduled(Expiry::HOOK));
    foreach([[$f,'initialize'],[$s,'initialize'],[$p,'initialize'],[$consent,'initialize'],[$consent,'initialize_legacy'],[$consent,'initialize_budget'],[new PrivacyRequests($wpdb,$s),'initialize']] as [$obj,$method]){
        $ret=$obj->$method();if($ret!==true){throw new RuntimeException(get_class($obj).' '.$method.' '.(is_wp_error($ret)?$ret->get_error_code():'failed'));}
    }
    verify_m01('P04 initialize storage and journal with real core options',AuditTrail::initialize($wpdb)===true&&$s->readiness()['ready']);
    add_option('other_plugin_keep','preserve');
    foreach(['editor','author','contributor','subscriber'] as $role){
        $testid=wp_insert_user(['user_login'=>'test_'.$role,'user_pass'=>bin2hex(random_bytes(26)),'user_email'=>$role.'@example.invalid','role'=>$role]);
        if(!is_int($testid)){throw new RuntimeException('create test account');}
        wp_set_current_user($testid);
        $grants=array_filter([Access::SETUP,Access::AUDIENCE,Access::CONSENT,Access::PRIVACY,Access::ACTIVITY,Access::STATUS,Access::OVERVIEW],[Access::class,'can']);
        verify_m01('S01 WordPress '.$role.' lacks all News privileges',!$grants&&is_wp_error($s->search())&&!get_role($role)->has_cap(F::CAP));
        wp_set_current_user(1);
    }
    $user=wp_set_current_user($testid);
    $user->add_cap(Access::ACTIVITY);
    verify_m01('S02 activity delegation excludes privacy and audience',Access::can(Access::ACTIVITY)&&Access::can(Access::OVERVIEW)&&!Access::can(Access::PRIVACY)&&!Access::can(Access::AUDIENCE)&&is_wp_error($s->search()));
    $user->remove_cap(Access::ACTIVITY);$user->add_cap(Access::AUDIENCE);
    verify_m01('S02 audience delegation excludes privacy and consent review',Access::can(Access::AUDIENCE)&&!Access::can(Access::PRIVACY)&&!Access::can(Access::CONSENT));
    $nonce=wp_create_nonce('yt_news_create_list');$user->remove_cap(Access::AUDIENCE);
    verify_m01('S03 delegation revoked while nonce remains valid',!Access::can(Access::AUDIENCE)&&wp_verify_nonce($nonce,'yt_news_create_list')!==false);
    class RejectedNewsRequest extends RuntimeException {}
    add_filter('wp_die_handler',static fn()=>static function($message,$title,$opts){throw new RejectedNewsRequest('rejected',(int)($opts['response']??0));});
    $deny=static function(string $how,string $method,?string $proof)use($wpdb){
        $_SERVER['REQUEST_METHOD']=$method;
        $_POST=$_REQUEST=['yt_news_request_key'=>wp_generate_uuid4(),'yt_news_title'=>'Test List','yt_news_description'=>'Fixture'];
        if($proof!==null){$_POST['_wpnonce']=$_REQUEST['_wpnonce']=$proof;}
        $status=0;
        try{do_action('admin_post_yt_news_create_list');}catch(RejectedNewsRequest $e){$status=$e->getCode();}
        verify_m01($how,$status===403&&(int)$wpdb->get_var("SELECT COUNT(*) FROM `{$wpdb->prefix}yt_news_lists`")===0);
    };
    $deny('S03 revoked writer denied despite own valid nonce','POST',$nonce);
    wp_set_current_user(1);
    $deny('S04 GET denied with valid nonce','GET',wp_create_nonce('yt_news_create_list'));
    $deny('S04 POST denied without nonce','POST',null);
    $deny('S04 POST denied with malformed nonce','POST','bad');
    $deny('S04 POST denied with valid nonce for other action','POST',wp_create_nonce('yt_news_archive_list_1'));
    $deny('S04 POST denied with nonce issued to different user','POST',$nonce);
    $_SERVER['REQUEST_METHOD']='GET'; $_POST=$_REQUEST=[];
    $test=$f->create_list('<script>window.x=1</script>','Test',wp_generate_uuid4());
    verify_m01('S05 markup rejected on list write',is_wp_error($test));
    $listkey=wp_generate_uuid4();
    if($f->create_list('Één nieuwsbrief','Test',$listkey)!==true){throw new RuntimeException('list creation');}
    $lid=(int)$wpdb->get_var($wpdb->prepare("SELECT id FROM `{$wpdb->prefix}yt_news_lists` WHERE request_key=%s",$listkey));
    if($p->publish($lid,0,'Ik ontvang deze testbrief.','Test','nl')!==true||$s->create('test@example.invalid')!==true){throw new RuntimeException('subscriber setup');}
    $who=(string)$wpdb->get_var("SELECT id FROM `{$wpdb->prefix}yt_news_subscribers` LIMIT 1");
    verify_m01('P05 A05 WordPress stores Unicode list and association',$s->membership($who,$lid,false)===true&&$f->list_detail($lid)['title']==='Één nieuwsbrief');
    $confirm=$consent->issue_confirmation($who,$lid,1,true); $unsub=$consent->issue_unsubscribe($who,$lid);
    verify_m01('A08 A15 synthetic tokens issued without mail',isset($confirm['confirmation_token'],$unsub['unsubscribe_token']));
    file_put_contents($isolated.'/state',json_encode([$who,$lid,$confirm['confirmation_token'],$unsub['unsubscribe_token']],JSON_THROW_ON_ERROR));
    exit;
}
[$who,$list,$token,$withdraw]=json_decode(file_get_contents($isolated.'/state'),true,512,JSON_THROW_ON_ERROR);
if($phase==='before_upgrade' || $phase==='after_upgrade'){
    $prior=$phase==='before_upgrade';
    verify_m01('P10 verified '.($prior?'RC6 source':'RC7 replacement').', development controls and dispatch gate',
        m01_build_controls($prior)&&get_option(F::STATE)['dispatch_inhibited']===true);
    if($prior){
        $s->create('blocked@example.invalid');
        $blocked=$wpdb->get_var($wpdb->prepare("SELECT id FROM `{$wpdb->prefix}yt_news_subscribers` WHERE email=%s",'blocked@example.invalid'));
        verify_m01('P10 blocked record and pending membership seeded on RC6',$blocked&&$s->suppress($blocked)===true&&count($s->detail($who)['members'])===1);
    }else{
        $replay=$s->create('BLOCKED@example.invalid');
        verify_m01('P10 pending association, notice and suppression survive upgrade',
            is_wp_error($replay)&&$replay->get_error_code()==='subscriber_suppressed'&&count($s->detail($who)['members'])===1&&$f->list_detail($list)['title']==='Één nieuwsbrief'&&get_option('other_plugin_keep')==='preserve');
    }
    exit;
}
if($phase==='nl'){
    $screen=new YTNews\DiagnosticsAdmin($wpdb,$f,$s,$p);
    ob_start(); $screen->page(); $html=ob_get_clean();
    verify_m01('S25 Dutch News strings load via WordPress gettext',get_locale()==='nl_NL'&&str_contains($html,'<h1>Diagnose</h1>')&&__('Subscribers','yt-news')==='Abonnees');
    $report=preg_match('~<textarea id="yt-news-report"[^>]*>(.*?)</textarea>~s',$html,$parts)
        ? json_decode(html_entity_decode($parts[1],ENT_QUOTES,'UTF-8'),true,512,JSON_THROW_ON_ERROR) : [];
    verify_m01('P15 S20 RC7 diagnostic report excludes test subjects, links and secrets',
        m01_build_controls(false)&&($report['format']??null)==='yt-news-diagnostics-v1'&&($report['build']??null)==='1.0.0-rc.7'
        &&($report['checks']['consent_test']??null)==='not_initialized'
        &&!str_contains($html,'test@example.invalid')&&!str_contains($html,$token)&&!str_contains($html,$who)
        &&!str_contains($html,$withdraw)&&!str_contains($html,AUTH_SALT));
    if(!file_exists(__DIR__.'/diagnostics.html')&&!is_link(__DIR__.'/diagnostics.html')&&getenv('YT_NEWS_CAPTURE_PAGE')==='yes'&&!preg_match('/_wpnonce|name="token|name="password|nonce=|[0-9a-f]{48,}/i',$html)){file_put_contents(__DIR__.'/diagnostics.html',$html);}
    exit;
}
if($phase==='screens'){
    $admin=new YTNews\Admin($f);
    $audience=new YTNews\SubscriberAdmin($s);
    $privacy=new YTNews\PrivacyAdmin(new PrivacyRequests($wpdb,$s),$s);
    $screens=[
        'overview'=>[[$admin,'overview'],[]],
        'lists'=>[[$admin,'list_page'],[]],
        'subscribers'=>[[$audience,'page'],[]],
        'membership'=>[[$audience,'page'],['subscriber'=>$who]],
        'import'=>[[new YTNews\PurposeImportAdmin($p),'page'],['list_id'=>(string)$list]],
        'consent'=>[[new YTNews\LocalConsentAdmin($consent),'page'],['subscriber'=>$who]],
        'privacy'=>[[$privacy,'page'],[]],
        'request'=>[[$privacy,'page'],['subscriber'=>$who]],
        'activity'=>[[new YTNews\ActivityAdmin($wpdb,$s),'page'],[]],
        'settings'=>[[YTNews\VisitorContact::class,'settings'],[]],
    ];
    $recovery=new YTNews\Recovery($wpdb,$f,$s,$p);
    $start=$recovery->checkpoint();
    foreach($screens as $key=>[$fn,$args]){
        $_REQUEST=$_GET=$args;
        ob_start();$fn();$html=ob_get_clean();
        $ok=str_contains($html,'<h1')&&!str_contains($html,$token)&&!str_contains($html,$withdraw)&&!str_contains($html,AUTH_SALT);
        if($key==='membership'){$ok=$ok&&str_contains($html,wp_create_nonce('yt_news_member_'.$who.'_remove_'.$list));}
        if($key==='activity'){$ok=$ok&&!str_contains($html,'test@example.invalid')&&!str_contains($html,$who);}
        verify_m01('P15 S20 WordPress GET renders without disclosing test secrets on '.$key,$ok);
    }
    verify_m01('S04 all ten admin reads leave stored audience unchanged',is_array($start)&&$start===$recovery->checkpoint());
    exit;
}
if(str_starts_with($phase,'visit_')){
    remove_action('shutdown','wp_ob_end_flush_all',1);
    wp_set_current_user(0);
    $unsub=str_contains($phase,'unsub');
    $get=str_ends_with($phase,'get');
    $_SERVER['REQUEST_METHOD']=$get?'GET':'POST';
    $_GET=$get?['token'=>'FAKE_QUERY_VALUE']:[];
    $_POST=match ($phase) {
        'visit_preview'=>['token'=>$token,'step'=>'preview'],
        'visit_confirm','visit_replay'=>['token'=>$token,'step'=>'confirm','review'=>file_get_contents($isolated.'/review'),'confirm'=>'yes'],
        'visit_unsub_post','visit_unsub_repeat'=>['token'=>$withdraw,'scope'=>'list'],
        default=>[]
    };
    $_REQUEST=$_GET+$_POST;
    ob_start();
    register_shutdown_function(static function()use($phase,$token,$withdraw,$isolated){
        $body=ob_get_clean();
        $ok=match ($phase){
            'visit_get','visit_unsub_get'=>str_contains($body,'method="post"')&&!str_contains($body,'FAKE_QUERY_VALUE')&&!str_contains($body,$token)&&!str_contains($body,$withdraw),
            'visit_preview'=>str_contains($body,'Ik ontvang deze testbrief.')&&preg_match('/name="review" value="([a-f0-9]{64})"/D',$body,$matches)===1&&file_put_contents($isolated.'/review',$matches[1])===64,
            'visit_confirm'=>str_contains($body,'Your test subscription has been confirmed.'),
            'visit_replay'=>str_contains($body,'Unable to confirm.'),
            'visit_unsub_post','visit_unsub_repeat'=>str_contains($body,'Your test unsubscribe request has been recorded.'),
            default=>false
        };
        verify_m01('S07 S08 anonymous WordPress hook '.$phase,$ok&&!str_contains($body,'test@example.invalid'));
    });
    do_action('admin_post_nopriv_yt_news_fixture_'.($unsub?'unsubscribe':'confirmation'));exit;
}
if($phase==='check_pending'||$phase==='check_grant'||$phase==='check_withdraw'){
    $data=$consent->inspect($who);
    $kinds=array_column($data['history'],'kind');
    $grants=count(array_keys($kinds,'grant',true));$withdrawals=count(array_keys($kinds,'withdraw',true));
    verify_m01('A09 A10 A13 persist state after visitor actions '.$phase,
        $data['choices'][0]['fixture_granted']===($phase==='check_grant')&&$grants===($phase==='check_pending'?0:1)&&$withdrawals===($phase==='check_withdraw'?1:0)&&$s->detail($who)['row']['status']==='unverified');
    exit;
}
if($phase==='cron'){
    verify_m01('A24 enable expiry twice with WordPress scheduler',Expiry::configure($wpdb,true)===true&&Expiry::configure($wpdb,true)===true&&wp_get_schedule(Expiry::HOOK)==='hourly');
    $events=0;foreach(_get_cron_array() as $row){$events+=count($row[Expiry::HOOK]??[]);}
    verify_m01('A24 single expiry schedule',$events===1);
    wp_set_current_user(0);
    do_action(Expiry::HOOK);
    verify_m01('A24 anonymous expiry callback completed with cron context',Expiry::report()['state']==='ready');
    exit;
}
if($phase==='remove'){
    verify_m01('P11 schedule present before deactivation',wp_next_scheduled(Expiry::HOOK)!==false);
    deactivate_plugins($slug);
    verify_m01('P11 deactivation stops schedule and preserves association',!is_plugin_active($slug)&&Expiry::quiescent()&&get_option(F::STATE)['dispatch_inhibited']===true&&count($s->detail($who)['members'])===1);
    if(realpath(WP_PLUGIN_DIR)!==$isolated.'/wp-content/plugins'||is_link(WP_PLUGIN_DIR.'/yt-news')||realpath(WP_PLUGIN_DIR.'/yt-news')!==WP_PLUGIN_DIR.'/yt-news'){throw new RuntimeException('plugin path guard');}
    $removed=delete_plugins([$slug]);
    verify_m01('P12 core uninstallation deletes only disposable plugin files',$removed===true&&!file_exists(WP_PLUGIN_DIR.'/yt-news')&&is_file(WPMU_PLUGIN_DIR.'/guard.php'));
    verify_m01('P12 data and unrelated option survive removal',get_option('other_plugin_keep')==='preserve'&&count($s->detail($who)['members'])===1);
    exit;
}
if($phase==='finish'){
    verify_m01('S24 reinstall preserves associations and unrelated option',get_option('other_plugin_keep')==='preserve'&&count($s->detail($who)['members'])===1&&in_array('withdraw',array_column($consent->inspect($who)['history'],'kind'),true));
    verify_m01('S24 reinstall stays inhibited with no plugin schedule or development controls',
        m01_build_controls(false)&&get_option(F::STATE)['dispatch_inhibited']===true&&Expiry::quiescent());
    exit;
}
exit(2);
