<?php
/** Isolated exercise of the real locked consent path with a scripted database adapter. */
declare(strict_types=1);
namespace YTNews {
    // Let only the fixture clock advance during simulated waits for database locks.
    function gmdate(string $format,?int $timestamp=null): string {
        return \gmdate($format,$timestamp??$GLOBALS['review_utc']);
    }
}
namespace {
if(PHP_SAPI!=='cli'){exit(1);}
$GLOBALS['review_utc']=time();
define('ABSPATH',__DIR__);define('ARRAY_A','ARRAY_A');define('DB_NAME','synthetic');
class WP_Error {public function __construct(public string $code,string $message=''){}}
function is_wp_error($v){return $v instanceof WP_Error;}
function __($s,$d){return $s;}
function esc_html($s){return htmlspecialchars($s,ENT_QUOTES,'UTF-8');}
function esc_attr($s){return esc_html($s);}
function esc_html__($s,$d){return esc_html($s);}
function is_multisite(){return false;}
function get_current_user_id(){return 0;}
function wp_salt($kind){return 'test-'.$kind;}
function get_option($name,$default){return ['phase'=>'ready','version'=>1];}
function home_url($path){return 'https://test.invalid/';}
function wp_json_encode($v){return json_encode($v);}
foreach(['foundation','subscribers','purpose-import','local-consent','confirmation-page','confirmation-token','request-budget','activity-admin','local-consent-admin'] as $name){require dirname(__DIR__).'/yt-news/includes/class-'.$name.'.php';}
use YTNews\{LocalConsent,ConfirmationToken,ConfirmationPage,Subscribers,PurposeImport,Foundation,ActivityAdmin,LocalConsentAdmin};
class ReviewDB {
    public int $intentWait=0,$noticeWait=0,$expires;
    public string $grantTime='';
    public $prefix='test_',$last_error='',$insert_id=0,$version=2,$generation=0,$state='pending',$member='pending',$person='unverified',$title='Test & news',$notice="I agree.\n<script>alert(1)</script>",$controller='Test owner',$locale='en',$digest,$snapshot,$grants=0,$attempts=0,$fail=false,$rollbacks=0;
    function prepare($sql,...$args){return [$sql,$args];}
    function suppress_errors($v){return false;}
    function get_results($sql,$mode){
        if(str_starts_with($sql,'SHOW INDEX')){return [['Key_name'=>'PRIMARY','Non_unique'=>0,'Sub_part'=>null,'Seq_in_index'=>1,'Column_name'=>'bucket']];}
        if(str_starts_with($sql,'SHOW COLUMNS')){return array_map(fn($f,$t)=>['Field'=>$f,'Type'=>$t,'Null'=>'NO'],['bucket','timestamps','expires_at'],['smallint unsigned','text','datetime']);}
        throw new Exception($sql);
    }
    function get_row($q,$mode){
        [$sql,$args]=$q;
        if(str_contains($sql,'SELECT * FROM')){$GLOBALS['review_utc']+=$this->intentWait;}
        if(str_contains($sql,'SELECT l.title')){$GLOBALS['review_utc']+=$this->noticeWait;}
        return match(true){
            str_contains($sql,'information_schema')=>['ENGINE'=>'InnoDB','TABLE_COLLATION'=>'utf8mb4_bin'],
            str_contains($sql,'SELECT timestamps')=>null,
            str_contains($sql,'SELECT email,status')=>['email'=>'a@test.invalid','status'=>$this->person],
            str_contains($sql,'SELECT id,state'),str_contains($sql,'SELECT ref_id')=>null,
            str_contains($sql,'SELECT status,purpose_version')=>['status'=>'active','purpose_version'=>$this->version],
            str_contains($sql,'SELECT status FROM')=>['status'=>$this->member],
            str_contains($sql,'SELECT * FROM')=>['actor_id'=>5,'generation'=>0,'state'=>$this->state,'expires_at'=>gmdate('Y-m-d H:i:s',$this->expires),'digest'=>$this->digest],
            str_contains($sql,'SELECT l.title')=>['title'=>$this->title,'controller'=>$this->controller,'locale'=>$this->locale,'notice'=>$this->notice],
            default=>throw new Exception($sql)
        };
    }
    function get_var($q){
        [$sql]=$q;
        return match(true){
            str_contains($sql,'GET_LOCK'),str_contains($sql,'RELEASE_LOCK'),str_contains($sql,'yt_news_purposes')=>'1',
            str_contains($sql,'MAX(id)')=>$this->generation,
            str_contains($sql,'COUNT(*)')=>$this->grants,
            default=>throw new Exception($sql)
        };
    }
    function query($q){
        if(is_array($q)){
            if(str_starts_with($q[0],'INSERT INTO')){$this->attempts++;return 1;}
            if(str_starts_with($q[0],'DELETE FROM')){return 0;}
            throw new Exception($q[0]);
        }
        if($q==='START TRANSACTION'){$this->snapshot=[$this->state,$this->grants];}
        elseif($q==='ROLLBACK'){[$this->state,$this->grants]=$this->snapshot;$this->rollbacks++;}
        elseif($q!=='COMMIT'){throw new Exception($q);}
        return true;
    }
    function update($t,$data,$where,...$f){if($this->state!==$where['state']){return 0;}$this->state=$data['state'];return 1;}
    function insert($t,$data,$fmt){
        if($this->fail){return false;}
        if($data['kind']!=='grant'||$data['actor_id']!==0||$data['list_id']!==5){throw new Exception('Unexpected mutation');}
        $this->grantTime=$data['created_at'];$this->grants++;$this->insert_id++;return 1;
    }
}
$count=0;
function test_result($b,$label){global $count;if(!$b){throw new Exception($label);}echo "PASS $label\n";$count++;}
$db=new ReviewDB();
$start=$GLOBALS['review_utc'];$db->expires=$start+300;
$sub=new Subscribers($db,new Foundation($db));
$service=new LocalConsent($db,$sub,new PurposeImport($db,$sub));
$id='11111111-2222-4333-8444-555555555555';$raw=str_repeat('a',64);
$db->digest=ConfirmationToken::digest($id,5,2,0,$raw,true);
$method=new ReflectionMethod(LocalConsent::class,'perform_action');
$run=fn($review)=>$method->invoke($service,'confirm',$id,5,2,true,$raw,9,'',true,false,$review);
$view=$run(null);
test_result(is_array($view)&&$view['notice']===$db->notice&&$view['version']===2,'current scope and full notice');
test_result($db->attempts===0&&$db->state==='pending'&&$db->grants===0&&$db->rollbacks===1,'preview has no durable writes');
test_result($run(null)===$view,'repeat preview');
$html=(new ReflectionMethod(ConfirmationPage::class,'review_form'))->invoke(null,$view,'test-token','/confirm');
test_result(!str_contains($html,'<script>')&&str_contains($html,'&lt;script&gt;')&&str_contains($html,'Test &amp; news'),'notice and title escaped');
test_result(str_contains($html,'Test owner')&&str_contains($html,'Confirm test subscription')&&!str_contains($html,'a@test.invalid'),'review contains controller and hides mailbox');
test_result(is_wp_error($service->redeem_confirmation('bad')),'missing review blocked');
foreach(['notice'=>'Changed','controller'=>'Other','locale'=>'nl','title'=>'Renamed','generation'=>1,'version'=>3,'state'=>'revoked','member'=>'removed','person'=>'suppressed'] as $field=>$value){
    $before=$db->$field;$db->$field=$value;
    test_result(is_wp_error($run($view['review']))&&$db->grants===0,'reject changed '.$field);
    $db->$field=$before;
}
test_result(is_wp_error($run(str_repeat('b',64)))&&$db->state==='pending','reject altered review');
foreach(['intentWait','noticeWait'] as $waiting){
    foreach(['preview'=>null,'confirm'=>$view['review']] as $step=>$review){
        $GLOBALS['review_utc']=$db->expires-1;
        $db->$waiting=1;
        $late=$run($review);
        test_result(is_wp_error($late)&&$late->code==='local_expired'&&$db->state==='pending'&&$db->grants===0,"expiry during $waiting blocks $step");
        $db->$waiting=0;
    }
}
$GLOBALS['review_utc']=$start;
$status=new ReflectionMethod(ActivityAdmin::class,'status_label');
$activity=new ActivityAdmin($db,$sub);
test_result($status->invoke($activity,'visitor')==='Visitor link requested','visitor agreement has a recognized activity label');
test_result($status->invoke($activity,'unknown')==='Unrecognized state','unknown state kept redacted');
$now=gmdate('Y-m-d H:i:s',$start);
$later=gmdate('Y-m-d H:i:s',$start+1);
$history=[
    ['kind'=>'intent','state'=>'pending','expires_at'=>$now],
    ['kind'=>'intent','state'=>'pending','expires_at'=>$later],
    ['kind'=>'intent','state'=>'pending','expires_at'=>null],
    ['kind'=>'intent','state'=>'consumed','expires_at'=>$now],
    ['kind'=>'assert','state'=>'visitor','expires_at'=>null],
];
$display=(new ReflectionMethod(LocalConsentAdmin::class,'display_history'))->invoke(null,$history,$now);
test_result(array_column($display,'state')===['expired','pending','expired','consumed','visitor'],'hide expired confirmations while preserving live and completed events');
test_result($history[0]['state']==='pending','expiry display leaves stored history alone');
$db->fail=true;
test_result(is_wp_error($run($view['review']))&&$db->state==='pending'&&$db->grants===0,'grant failure rolls back consumption');
$db->fail=false;
$db->intentWait=1;$db->noticeWait=2;
test_result($run($view['review'])===['state'=>'fixture_granted']&&$db->state==='consumed'&&$db->grants===1,'one successful confirmation');
test_result($db->grantTime===gmdate('Y-m-d H:i:s',$start+3),'grant uses post-lock time');
test_result(is_wp_error($run($view['review']))&&$db->grants===1,'replay denied');
test_result(is_wp_error($run(null)),'consumed link cannot preview');
echo "$count review checks passed\n";
}
