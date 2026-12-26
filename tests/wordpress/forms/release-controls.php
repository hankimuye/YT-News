<?php
/** Disposable admin requests only. Inspect rendered forms without submitting any actions. */
declare(strict_types=1);
use YTNews\{AdminTabs,Foundation,NewsletterReadinessAdmin,RehearsalAdmin,RehearsalQueue,SubscriberAdmin};

if (!defined('RC_ISOLATED') || !RC_ISOLATED || PHP_SAPI!=='cli' || function_exists('mail')
    || getenv('YT_NEWS_DISPOSABLE')!=='yes' || !in_array($phase??'', ['prior_controls','release_default','release_override'],true)
    || WP_HOME!=='https://rc1.example.org' || get_current_user_id()!==1) exit(2);

$alpha=$phase==='prior_controls';
$build=$alpha?'0.1.0-alpha.131':'1.0.0-rc.1';
$override=defined('YT_NEWS_ALPHA_CLEANUP')?YT_NEWS_ALPHA_CLEANUP:null;
rc_check("$build identifies the original package independently of the cleanup override",
    Foundation::build()===$build && Foundation::alpha()===$alpha
    && $override===match($phase){'prior_controls'=>false,'release_override'=>true,default=>null});
rc_check("$build displays the correct version in admin tabs",
    (new ReflectionMethod(AdminTabs::class,'versionLabel'))->invoke(null)===($alpha?'Alpha 131':$build));

foreach (['test_init','sub_export'] as $operation) {
    rc_check("$build limits $operation to alpha administrators",
        (bool)has_action('admin_post_yt_news_'.$operation)===$alpha
        && !has_action('admin_post_nopriv_yt_news_'.$operation));
}
foreach (['rehearsal_queue','rehearsal_worker','privacy_request','local_init'] as $operation) {
    rc_check("$build retains the $operation handler for signed-in users",
        has_action('admin_post_yt_news_'.$operation) && !has_action('admin_post_nopriv_yt_news_'.$operation));
}

ob_start();
(new ReflectionMethod(SubscriberAdmin::class,'privacy_detail'))->invoke(new SubscriberAdmin($s),
    wp_generate_uuid4(),['status'=>'unverified','email'=>'synthetic@example.invalid']);
$privacy=ob_get_clean();
rc_check("$build keeps verified privacy requests and limits the development download to alpha",
    str_contains($privacy,'page=yt-news-privacy') && str_contains($privacy,'yt_news_sub_export')===$alpha
    && str_contains($privacy,'Development tools')===$alpha);

foreach (['init','drill','claim','interrupt'] as $operation) {
    rc_check("$build limits rehearsal $operation to alpha",RehearsalQueue::permitsAction($operation)===$alpha);
}
foreach (['setup-stage','stage','run','pause','resume','stop','recover'] as $operation) {
    rc_check("$build allows rehearsal $operation",RehearsalQueue::permitsAction($operation));
}

// Use one ready recipient to make both the normal batch and interruption controls eligible.
$campaign=wp_generate_uuid4();
$progress=new ReflectionMethod(RehearsalAdmin::class,'progress');
$status=['state'=>'ready','generation'=>1,'due'=>'2026-01-01 00:00:00','available'=>true,
    'drill'=>false,'scheduled'=>false,'stale'=>false,'waiting'=>false,'late'=>false,
    'pending'=>1,'capacity'=>1,'due_count'=>1,'simulated'=>0,'excluded'=>0,'cancelled'=>0,
    'claimed'=>0,'in_progress'=>0,'uncertain'=>0,'attempts'=>0,'next_retry'=>null,'recovery_kind'=>null];
ob_start();
$progress->invoke(null,$campaign,$status,null,false);
$ready=ob_get_clean();
rc_check("$build keeps batch simulation and limits interruption controls to alpha",
    str_contains($ready,'id="yt-news-queue-run"') && str_contains($ready,'id="yt-news-recovery-drill"')===$alpha
    && str_contains($ready,'id="yt-news-queue-claim"')===$alpha && str_contains($ready,'id="yt-news-queue-interrupt"')===$alpha);

// Holds created before upgrading must still be releasable.
$held=['state'=>'held','recovery_kind'=>'claim','claimed'=>1,'pending'=>0,'position'=>1,
    'recovery_at'=>'2026-01-01 00:02:00','recoverable'=>true]+$status;
ob_start();
$progress->invoke(null,$campaign,$held,$campaign,false);
rc_check("$build keeps recovery available for an existing hold",str_contains(ob_get_clean(),'id="yt-news-queue-recover"'));

ob_start();
NewsletterReadinessAdmin::panel(['passed'=>true,
    'checks'=>array_fill_keys(['approval','audience','delivery','messages','queue','automatic','limits'],'pass'),
    'counts'=>['approved'=>1,'messages'=>1,'links'=>1,'simulated'=>1,'available'=>1]],true,static function(): void {});
$readiness=ob_get_clean();
rc_check("$build distinguishes a passed readiness check from permission to send",
    str_contains($readiness,'data-readiness="passed"') && str_contains($readiness,'Delivery requires separate confirmation.')
    && !str_contains($readiness,'Bulk sending is disabled.'));

if (!$alpha) {
    $_GET=['inventory'=>'1'];
    ob_start();
    (new YTNews\DiagnosticsAdmin($wpdb,$f,$s,$p))->page();
    $diagnostics=ob_get_clean();
    $_GET=[];
    ob_start();
    (new YTNews\ActivityAdmin($wpdb,$s))->page();
    $reports=ob_get_clean();
    $data=preg_match('~<textarea id="yt-news-report"[^>]*>(.*?)</textarea>~s',$diagnostics,$m)
        ?json_decode(html_entity_decode($m[1],ENT_QUOTES,'UTF-8'),true):null;
    rc_check('Diagnostic JSON keeps the optional legacy store status and candidate build',
        ($data['checks']['consent_test']??'')===($upgrade?'ready':'not_initialized')
        && ($data['build']??'')===$build);
    rc_check('Only existing alpha test storage is shown in the candidate inventory and reports',
        str_contains($diagnostics,'Double opt-in test storage')===$upgrade
        && str_contains($diagnostics,'Double opt-in test records')===$upgrade
        && str_contains($reports,'<h2 style="margin-top:0">Consent tests</h2>')===$upgrade);
    rc_check('Inventory identifies consent records and withdrawals without labeling real subscribers as tests',
        str_contains($diagnostics,'Consent records and withdrawals (including tests)')
        && !str_contains($diagnostics,'Local consent test events'));
}
