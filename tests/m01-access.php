<?php
/** M01 S01–S05. Real access map and admin handlers with an isolated WordPress request adapter.
 * Nonce verification is simulated and stops before a successful mutation. SQL replay tests
 * belong to m01-database.php. No database, site, filesystem upload or email is needed.
 */
declare(strict_types=1);
namespace YTNews {
    // These three inline forms need ready storage before checking the submitted nonce.
    // No action methods exist here. An accidental call through any gate fails the test.
    trait ReadyScreen { public function readiness(): array {return ['ready'=>true];} }
    final class PurposeImport { use ReadyScreen; }
    final class ConsentTest { use ReadyScreen; }
    final class LocalConsent { use ReadyScreen; }
}
namespace {
use YTNews\{Access,Admin,Foundation,Subscribers,SubscriberAdmin,PrivacyRequests,PrivacyAdmin,
    ConsentTest,ConsentTestAdmin,LocalConsent,LocalConsentAdmin,PurposeImport,PurposeImportAdmin,
    ActivityAdmin,DiagnosticsAdmin,VisitorContact,ExpiryMaintenance,RetentionPolicy};
if(PHP_SAPI!=='cli'||defined('ABSPATH')){exit(2);}
define('ABSPATH',__DIR__);
foreach(['foundation','access','subscribers','privacy-requests','admin','subscriber-admin','privacy-admin',
    'consent-test-admin','local-consent-admin','purpose-import-admin','activity-admin','diagnostics-admin',
    'visitor-contact','expiry-maintenance','retention-policy','marker-review'] as $name){
    require dirname(__DIR__).'/yt-news/includes/class-'.$name.'.php';
}
$wpdb=new class {
    public string $prefix='private_test_';
    public function __call($method,$args){throw new RuntimeException("Unexpected database access via $method");}
};
$hooks=[];$options=[];$roles=[];$actor=1;$multisite=false;$checks=0;$failures=0;
$grants=[1=>['read','manage_options'],2=>['read'],3=>['read',Access::AUDIENCE],
    4=>['read',Access::ACTIVITY],5=>['read',Access::AUDIENCE,Access::PRIVACY],
    6=>['read',Access::AUDIENCE,Access::CONSENT],7=>['read',Access::STATUS]];
function get_option($key,$default=null){return $GLOBALS['options'][$key]??$default;}
function add_option($key,$value,...$rest){$GLOBALS['options'][$key]??=$value;}
function get_role($role){
    $GLOBALS['roles'][]=$role;
    return new class {function add_cap($cap){$GLOBALS['grants'][1][]=$cap;}};
}
function add_action($name,$callback,...$unused){$GLOBALS['hooks'][$name]=$callback;}
function add_filter($name,$callback,...$unused){$GLOBALS['hooks'][$name]=$callback;}
function is_multisite(){return $GLOBALS['multisite'];}
function user_can($id,$cap){
    $required=$GLOBALS['hooks']['map_meta_cap']([$cap],$cap,$id,[]);
    return !array_diff($required,$GLOBALS['grants'][$id]??[]);
}
function current_user_can($cap){return user_can($GLOBALS['actor'],$cap);}
function __($s,$domain=''){return $s;}
function esc_html__($s,$domain=''){return htmlspecialchars($s,ENT_QUOTES);}
function wp_unslash($s){return stripslashes($s);}
function sanitize_key($s){return preg_replace('/[^a-z0-9_-]/','',strtolower($s));}
class Rejection extends RuntimeException {}
function wp_die($message,$title='',$args=[]){throw new Rejection('http-'.($args['response']??500));}
function nonce($scope,$actor){return hash('sha256',$scope.'|'.$actor);}
function check_admin_referer($scope){
    $value=$_REQUEST['_wpnonce']??null;
    if(!is_string($value)||!hash_equals(nonce($scope,$GLOBALS['actor']),$value)){throw new Rejection('invalid-nonce');}
    if($GLOBALS['stop']){throw new Rejection('authorized-boundary');}
}
function check($name,$actual,$expected){
    global $checks,$failures;
    $checks++;
    if($actual!==$expected){$failures++;echo "FAIL $name\n";}
}
function attempt(callable $fn,int $user,array $post=[],?string $proof=null,string $method='POST',bool $stop=true):string{
    $GLOBALS['actor']=$user;$GLOBALS['stop']=$stop;
    $_SERVER['REQUEST_METHOD']=$method;
    $_GET=['subscriber'=>$GLOBALS['id']];$_POST=$post;
    if($proof!==null){$_POST['_wpnonce']=$proof;}
    $_REQUEST=$_POST+$_GET;
    ob_start();
    try{$fn();return 'unexpected-return';}
    catch(Rejection $e){return $e->getMessage();}
    finally{ob_end_clean();}
}
Access::register();
Foundation::activate();
check('S01 only administrator role touched',$roles,['administrator']);
check('S01 only audience primitive added',$grants[1],['read','manage_options',Access::AUDIENCE]);
check('S01 dispatch inhibited',$options[Foundation::STATE]['dispatch_inhibited'],true);
check('S01 other capability untouched',user_can(2,'read'),true);
$foundation=new Foundation($wpdb);$sub=new Subscribers($wpdb,$foundation);$purpose=new PurposeImport();
$admin=new Admin($foundation);$subscriber=new SubscriberAdmin($sub);$privacy=new PrivacyAdmin(new PrivacyRequests($wpdb,$sub),$sub);
$consent=new ConsentTestAdmin(new ConsentTest());$local=new LocalConsentAdmin(new LocalConsent());$csv=new PurposeImportAdmin($purpose);
$activity=new ActivityAdmin($wpdb,$sub);$diagnostics=new DiagnosticsAdmin($wpdb,$foundation,$sub,$purpose);
foreach([$admin,$subscriber,$privacy,$consent,$local,$csv,$activity,$diagnostics] as $screen){$screen->register();}
VisitorContact::register();ExpiryMaintenance::register();RetentionPolicy::register();YTNews\MarkerReview::register();
$id='00000000-0000-4000-8000-000000000001';$other='00000000-0000-4000-8000-000000000002';
$request='00000000-0000-4000-8000-000000000003';
$subject=['yt_news_subscriber'=>$id];
$member=$subject+['yt_news_list'=>'7','yt_news_member_action'=>'remove'];
$erase=['op'=>'apply_erase','subscriber'=>$id,'request'=>$request,'ack'=>'yes'];
$targets=[
    'initialize'=>['initialize',[]],'create_list'=>['create_list',[]],
    'edit_list'=>['edit_list_7',['list_id'=>'7']],'archive_list'=>['archive_list_7',['list_id'=>'7']],
    'sub_init'=>['sub_init',[]],'sub_create'=>['sub_create_v2',[]],
    'sub_membership'=>["member_{$id}_remove_7",$member],
    'sub_suppress'=>["suppress_$id",$subject],'sub_export'=>["export_$id",$subject],
    'marker_init'=>["marker_init_$id",$subject],'test_init'=>['test_init',[]],
    'local_init'=>['local_init',[]],'purpose_init'=>['purpose_init',[]],
    'publish_purpose'=>['publish_purpose_7',['list_id'=>'7','version'=>'1']],
    'audit_init'=>['audit_init',[]],'audit_cleanup'=>['audit_cleanup',[]],
    'privacy_request'=>["privacy_apply_erase_{$id}_{$request}",$erase],
    'retention_policy'=>['retention_policy',[]],'expiry_setting'=>['expiry_setting',[]],
    'save_contact'=>['save_contact',[]],'marker_review'=>['marker_review',['operation'=>'review']]
];
$registered=array_filter(array_keys($hooks),fn($key)=>str_starts_with($key,'admin_post_'));
$expected=array_map(fn($name)=>'admin_post_yt_news_'.$name,array_keys($targets));
sort($registered);sort($expected);check('S02 complete privileged route inventory',$registered,$expected);
foreach($targets as $name=>[$scope,$fields]){
    $fn=$hooks['admin_post_yt_news_'.$name];$scope='yt_news_'.$scope;
    check("S01 ordinary role with valid token $name",attempt($fn,2,$fields,nonce($scope,2)),'http-403');
    check("S04 GET $name",attempt($fn,1,$fields,nonce($scope,1),'GET'),str_starts_with($name,'audit_')?'http-405':'http-403');
    check("S04 missing nonce $name",attempt($fn,1,$fields),'invalid-nonce');
    check("S04 wrong action $name",attempt($fn,1,$fields,nonce('different',1)),'invalid-nonce');
    check("S04 valid scope $name",attempt($fn,1,$fields,nonce($scope,1)),'authorized-boundary');
}
foreach([[$admin,'overview'],[$admin,'list_page'],[$subscriber,'page'],[$privacy,'page'],
    [$consent,'page'],[$local,'page'],[$csv,'page'],[$activity,'page'],[$diagnostics,'page'],[VisitorContact::class,'settings']] as $fn){
    $label=(is_object($fn[0])?get_class($fn[0]):$fn[0]).'.'.$fn[1];
    check("S02 direct page $label",attempt($fn,2,[],null,'GET'),'http-403');
}
foreach([[$privacy,3],[$privacy,6],[$local,5],[$csv,4],[$subscriber,7],[$diagnostics,4],[$activity,6]] as [$screen,$user]){
    check('S02 delegated denial '.get_class($screen),attempt([$screen,'page'],$user,[],null,'GET'),'http-403');
}
foreach(['sub_export','marker_init'] as $name){
    [$scope,$fields]=$targets[$name];
    check("S02 privacy delegation excludes setup-only $name",attempt($hooks['admin_post_yt_news_'.$name],5,$fields,nonce('yt_news_'.$scope,5),'POST',false),'http-403');
}
foreach(['cleanup_unused','hold_release','subject_hold_release'] as $op){
    $s=$op==='subject_hold_release'?$id:'';
    check("S02 setup required for $op",attempt([$privacy,'post'],5,['op'=>$op,'subscriber'=>$s],nonce("yt_news_privacy_{$op}_{$s}_",5)),'http-403');
}
$archive=[$admin,'archive_list'];$fields=['list_id'=>'7'];$proof=nonce('yt_news_archive_list_7',3);
check('S03 granted',attempt($archive,3,$fields,$proof),'authorized-boundary');
$grants[3]=['read'];
check('S03 revoked despite same token',attempt($archive,3,$fields,$proof),'http-403');
$grants[3][]=Access::AUDIENCE;
check('S03 actor substitution',attempt($archive,1,$fields,$proof),'invalid-nonce');
check('S03 object substitution',attempt($archive,3,['list_id'=>'8'],$proof),'invalid-nonce');
check('S03 operation substitution',attempt([$admin,'edit_list'],3,$fields,$proof),'invalid-nonce');
foreach([['yt_news_list'=>'8'],['yt_news_member_action'=>'add'],['yt_news_subscriber'=>$other]] as $change){
    check('S03 membership '.key($change),attempt([$subscriber,'membership'],3,$change+$member,nonce("yt_news_member_{$id}_remove_7",3)),'invalid-nonce');
}
foreach([['subscriber'=>$other],['request'=>$other],['op'=>'apply_rectify']] as $change){
    check('S03 privacy '.key($change),attempt([$privacy,'post'],5,$change+$erase,nonce("yt_news_privacy_apply_erase_{$id}_{$request}",5)),'invalid-nonce');
}
foreach(['0','07','7e1','7 OR 1=1',str_repeat('9',20),['7'],"7\n"] as $bad){
    check('S05 list ID',attempt($archive,1,['list_id'=>$bad]),'http-400');
}
foreach([$id."\r\nX: value",'../../wp-config.php','<script>',[$id],str_repeat('0',2048)] as $bad){
    check('S05 subscriber ID',attempt([$subscriber,'export'],1,['yt_news_subscriber'=>$bad]),'http-400');
}
check('S05 suppress needs confirmation',attempt([$subscriber,'suppress'],1,$subject,nonce("yt_news_suppress_$id",1),'POST',false),'http-400');
check('S05 storage confirmation',attempt([$subscriber,'initialize_markers'],1,$subject,nonce("yt_news_marker_init_$id",1),'POST',false),'http-400');
$_FILES=['yt_news_csv'=>['tmp_name'=>'php://memory','error'=>UPLOAD_ERR_OK]];
foreach(['preview','commit'] as $op){
    $fields=['yt_news_operation'=>$op,'list_id'=>'7','version'=>'1'];
    check("S02 unauthorized CSV $op",attempt([$csv,'page'],4,$fields,nonce('yt_news_import_'.$op,4)),'http-403');
    check("S04 CSV $op",attempt([$csv,'page'],3,$fields),'invalid-nonce');
    check("S03 reversed CSV $op",attempt([$csv,'page'],3,$fields,nonce('yt_news_import_'.($op==='preview'?'commit':'preview'),3)),'invalid-nonce');
}
foreach([[$consent,'yt_news_test_op','issue','test'],[$local,'op','request','local']] as [$handler,$key,$op,$prefix]){
    $fields=[$key=>$op,'list_id'=>'7','version'=>'1'];
    $proof=nonce("yt_news_{$prefix}_{$op}_{$id}_7_1",6);
    check("S04 $prefix consent token",attempt([$handler,'page'],6,$fields,$proof),'authorized-boundary');
    check("S03 $prefix changed notice",attempt([$handler,'page'],6,['version'=>'2']+$fields,$proof),'invalid-nonce');
    check("S03 $prefix changed list",attempt([$handler,'page'],6,['list_id'=>'8']+$fields,$proof),'invalid-nonce');
}
$multisite=true;
check('S02 multisite rejects setup',attempt([$admin,'initialize'],1,[],nonce('yt_news_initialize',1)),'http-403');
check('S04 all requests stopped before persistence',array_keys($options),[Foundation::STATE]);
echo "ACCESS: $checks checks, $failures failed\n";
exit($failures?1:0);
}
