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
$restore=getenv('RC_RESTORE')==='yes';
if ($restore) {
    if ($wizard || $editorRequest || $core!==$work.'/restore-core') exit(2);
    $table_prefix=str_replace('rcwp_','bkp_',basename($work)).'_';
    if (in_array($phase,['restore_old','restore_mismatch','restore_pair'],true)) define('YT_NEWS_RESTORE_HOLD',true);
}
$journey=str_starts_with($phase,'journey_');
$guest=str_starts_with($phase,'journey_confirm_') || str_starts_with($phase,'journey_withdraw_');
if ($phase==='cleanup_disabled') define('YT_NEWS_ALPHA_CLEANUP',false);
if ($phase==='reset_release') define('YT_NEWS_ALPHA_CLEANUP',true);
$install=$phase==='install';
$auto=str_starts_with($phase,'auto_');
$priorSignup=in_array($phase,['prior_reader','prior_recovery'],true);
$ajax=$editorRequest || $auto || $priorSignup || in_array($phase,['collision','checked','unchecked','replay','suppressed','revoked','mix_unchecked','mix_failed','mix_cached','mix_old','wizard_library','forms_activation'],true);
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
define('WP_HOME','https://rc1.example.org');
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
$_SERVER=array_merge($_SERVER,['HTTP_HOST'=>'rc1.example.org','SERVER_NAME'=>'rc1.example.org',
    'REMOTE_ADDR'=>match (true) {
        str_starts_with($phase,'mix_')=>'192.0.2.11', $priorSignup=>'192.0.2.12', $auto=>'192.0.2.13',
        $phase==='collision'=>'192.0.2.14', default=>'192.0.2.10',
    },'SERVER_PROTOCOL'=>'HTTP/1.1','REQUEST_URI'=>$route,'PHP_SELF'=>$route,
    'HTTPS'=>'on','SERVER_PORT'=>443,'REQUEST_METHOD'=>$editorRequest?$_SERVER['REQUEST_METHOD']:($ajax?'POST':'GET'),
    'DOCUMENT_ROOT'=>$restore?$core:$work,'HTTP_ORIGIN'=>WP_HOME]);
$GLOBALS['rc_mail_attempts']=0;
function rc_check(string $label,bool $ok): void {
    if (!$ok) {
        // Only fixed labels. Keep request, database and PHP output private.
        echo 'FAIL '.$label.PHP_EOL;
        throw new RuntimeException('FAIL '.$label);
    }
    echo 'PASS '.$label.PHP_EOL;
}
function rc_done(): never {
    if ($GLOBALS['rc_mail_attempts']!==0) throw new RuntimeException('mail attempted');
    if (isset($GLOBALS['rc_mail_hooks'])) {
        $expected=isset($GLOBALS['rc_recipient'])?1:0;
        if ($GLOBALS['rc_mail_hooks']!==$expected || $GLOBALS['rc_envelopes']!==($GLOBALS['phase']==='auto_blocked'?0:$expected))
            throw new RuntimeException('Unexpected number of confirmation attempts');
    }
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
if ($restore) {
    require __DIR__.'/restore-hold.php';
    rc_done();
}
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
    $version=$upgrade?'0.1.0-alpha.130':'0.1.0-alpha.131';
    rc_check("News $version with Forms 1.1.0-rc.2",get_file_data(WP_PLUGIN_DIR.'/'.$news,['v'=>'Version'])['v']===$version
        && YTForms\VERSION==='1.1.0-rc.2' && Access::can(Access::SETUP) && Access::can(Access::AUDIENCE));
    if ($upgrade) {
        rc_check('Skip setup before upgrading Alpha 130', (get_option(F::WIZARD,[])['step']??'')==='welcome'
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
$designed=$stub && $guest && !$upgrade;
if ($designed) require __DIR__.'/subscription-theme.php';
elseif ($stub) require __DIR__.'/theme-guard.php';
$list=(int)file_get_contents($work.'/list');
if ($journey) {
    require __DIR__.'/confirmation.php';
    throw new RuntimeException('Unknown confirmation phase');
}
if ($upgrade && in_array($phase,['bind','upgraded','finish'],true)) {
    rc_check('Upgrade preserves skipped setup on '.$phase,(get_option(F::WIZARD,[])['step']??'')==='skipped');
}
if ($phase==='bind') {
    if (!$stub && !$upgrade) require __DIR__.'/subscription-native.php';
    if (!$upgrade) require __DIR__.'/subscription-markup.php';
    $blocked=$s->create('BLOCKED@example.org');
    rc_check(($upgrade?'Before upgrade from alpha.130':'Fresh alpha.131').' preserves audience and suppression',
        get_file_data(WP_PLUGIN_DIR.'/'.$news,['v'=>'Version'])['v']===($upgrade?'0.1.0-alpha.130':'0.1.0-alpha.131')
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
// The primary flow has one pending reader. An upgrade adds one other legacy queue entry.
function rc_expected_counts(bool $submitted, bool $mixed=false): array {
    $old=$GLOBALS['upgrade'];
    $members=($old?2:(int)$submitted)+(int)$mixed;
    $events=($old?4:0)+($submitted?($old?2:4):0)+($mixed?4:0);
    return [1+$members,$members,$events];
}
function rc_signup_rows(string $address): array {
    global $wpdb,$prefix;
    $rows=$wpdb->get_results($wpdb->prepare(
        "SELECT i.id,i.kind,i.state,i.actor_id,i.ref_id,i.list_id,s.id AS subscriber,m.status
         FROM {$prefix}subscribers s JOIN {$prefix}memberships m ON m.subscriber_id=s.id
         JOIN {$prefix}local_consent i ON i.subscriber_id=s.id AND i.list_id=m.list_id
         WHERE s.email=%s AND s.status='unverified' AND i.source='double_opt_in' ORDER BY i.id",$address),ARRAY_A);
    if (!is_array($rows) || $wpdb->last_error!=='') throw new RuntimeException('Unreadable consent history');
    return $rows;
}
function rc_signup_states(string $address,array $expected): bool {
    $rows=rc_signup_rows($address);
    if (!$rows || count($rows)!==count($expected)) return false;
    foreach ($rows as $index=>$row) {
        if ($row['kind'].':'.$row['state']!==$expected[$index] || (int)$row['actor_id']!==0
            || $row['status']!=='pending' || $row['list_id']!==$rows[0]['list_id']
            || $row['subscriber']!==$rows[0]['subscriber']
            || ($index%2===1 && $rows[$index-1]['id']!==$row['ref_id'])) return false;
    }
    return true;
}
$queued=['intent:queued','dispatch:queued'];
$accepted=['intent:handed_off','dispatch:released','intent:pending','dispatch:accepted'];
if ($phase==='upgraded') {
    rc_check('Upgrade to Alpha 131 sends no backlog and preserves both unverified requests',
        $upgrade && get_file_data(WP_PLUGIN_DIR.'/'.$news,['v'=>'Version'])['v']==='0.1.0-alpha.131'
        && rc_counts()===rc_expected_counts(false) && rc_signup_states('reader@example.org',$queued)
        && rc_signup_states('recovery@example.org',$queued)
        && !file_exists($work.'/confirmation.eml'));
    rc_done();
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
    require __DIR__.'/release-controls.php';
    rc_done();
}
if ($ajax) {
    $_FILES=[];
    $address=match (true) {
        $phase==='suppressed'=>'blocked@example.org',
        $phase==='prior_reader'=>'reader@example.org',
        $auto=>str_starts_with($phase,'auto_blocked')?'altered@example.org':'uncertain@example.org',
        $upgrade=>'recovery@example.org',
        default=>'reader@example.org',
    };
    if ($auto) {
        $token=file_get_contents($work.'/activated-token');
        $before=rc_signup_rows($address);
    }
    $_POST=$_REQUEST=['action'=>'ytf_subscription','token'=>$token,'website'=>'',
        'ytf_fields'=>['f1'=>$address]+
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
    if ($auto) {
        $repeat=str_ends_with($phase,'_repeat');
        $blocked=str_starts_with($phase,'auto_blocked');
        $expected=['intent:handed_off','dispatch:released',
            $blocked?'intent:cancelled':'intent:pending',$blocked?'dispatch:blocked':'dispatch:uncertain'];
        rc_check($phase.' returns a private response and never grants consent',
            $json===['success'=>true,'data'=>['code'=>'newsletter','subscription'=>'received','contact'=>'none']]
            && rc_signup_states($address,$expected) && !file_exists($work.'/confirmation.eml'));
        rc_check($phase.' never sends to a substituted mailbox or retries an ambiguous handoff',
            $repeat ? ($before===rc_signup_rows($address) && $GLOBALS['rc_mail_hooks']===0)
            : ($before===[] && $GLOBALS['rc_mail_hooks']===1 && $GLOBALS['rc_envelopes']===($blocked?0:1)));
    } elseif ($priorSignup) {
        rc_check($phase.' records a real Alpha 130 queue entry without an email',
            $upgrade && $json===['success'=>true,'data'=>['code'=>'newsletter','subscription'=>'received','contact'=>'none']]
            && rc_signup_states($address,$queued) && $GLOBALS['rc_mail_hooks']===0);
    } elseif ($phase==='collision') {
        rc_check('Independent connection met active site lock, no partial insert',
            $seen && $json===['success'=>true,'data'=>['code'=>'newsletter','subscription'=>'unavailable','contact'=>'none']]
            && rc_counts()===rc_expected_counts(false)&&$owner===(string)$wpdb->get_var($wpdb->prepare('SELECT IS_USED_LOCK(%s)',$lock)));
        touch($work.'/collided');
    } elseif (in_array($phase,['unchecked','revoked'],true)) {
        rc_check($phase.' rejected without mutation',
            $json===['success'=>false,'data'=>['code'=>$phase==='unchecked'?'invalid':'token']]
            &&rc_counts()===rc_expected_counts($phase==='revoked'));
    } else {
        rc_check($phase.' anonymous signup response and SQL counts',
            ($phase!=='checked'||$synced)
            &&$json===['success'=>true,'data'=>['code'=>'newsletter','subscription'=>'received','contact'=>'none']]
            &&rc_counts()===rc_expected_counts(true));
        if ($phase==='checked') {
            rc_check($upgrade?'A fresh submission of the pending request sends once without draining the queue'
                :'Anonymous signup sends one confirmation without an administrator',
                !is_user_logged_in() && !OptIn::allowed() && rc_signup_states($address,$accepted)
                && $GLOBALS['rc_mail_hooks']===1 && $GLOBALS['rc_envelopes']===1 && is_file($work.'/confirmation.eml')
                && (!$upgrade || rc_signup_states('reader@example.org',$queued)));
        } else {
            rc_check($phase.' produces no new confirmation attempt',
                $GLOBALS['rc_mail_hooks']===0 && !file_exists($work.'/confirmation.eml'));
        }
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
    $address=$upgrade?'recovery@example.org':'reader@example.org';
    $rows=rc_signup_rows($address);
    $id=$rows[0]['subscriber']??'';
    rc_check($phase.' only the linked unverified subscription is awaiting confirmation, no grant',
        Subscribers::valid_id($id) && rc_counts()===rc_expected_counts(true)
        && rc_signup_states($address,$accepted) && ((new OptIn($wpdb))->statuses($id)[$list]??'')==='awaiting'
        && (!$upgrade || rc_signup_states('reader@example.org',$queued)));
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
