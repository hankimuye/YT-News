<?php
/** M01 isolated source-level tests. No WordPress bootstrap, database, network or mail. */
declare(strict_types=1);
if(PHP_SAPI!=='cli'){exit(1);}
define('ABSPATH',__DIR__);
define('DB_NAME','synthetic_test');
define('ARRAY_A','ARRAY_A');
class WP_Error {
    public function __construct(private string $code,private string $message=''){}
    public function get_error_code():string{return $this->code;}
}
function __(string $s,string $domain=''):string{return $s;}
function is_wp_error($v):bool{return $v instanceof WP_Error;}
$GLOBALS['multi']=false;$GLOBALS['uid']=1;$GLOBALS['caps']=[];
function is_multisite():bool{return $GLOBALS['multi'];}
function get_current_user_id():int{return $GLOBALS['uid'];}
function wp_salt(string $kind):string{return 'synthetic-only-test-salt-'.$kind;}
function user_can(int $uid,string $cap):bool {
    $mapped=YTNews\Access::map([$cap],$cap,$uid,[]);
    foreach($mapped as $primitive){if(!in_array($primitive,$GLOBALS['caps'],true)){return false;}}
    return true;
}
function current_user_can(string $cap):bool{return user_can(get_current_user_id(),$cap);}
function wp_get_environment_type():string{return 'staging';}
function home_url(string $path):string{return 'https://test.example.invalid'.$path;}
function is_ssl():bool{return $GLOBALS['ssl']??true;}
foreach(['foundation','access','subscribers','legacy-evidence','retention-hold','request-budget','purpose-import','audit-trail','visitor-contact','recovery','suppression-keys','local-consent','unsubscribe-token','confirmation-token'] as $name){require dirname(__DIR__).'/yt-news/includes/class-'.$name.'.php';}
use YTNews\{Foundation,Access,Subscribers,LegacyEvidence,RetentionHold,RequestBudget,PurposeImport,AuditTrail,Recovery,SuppressionKeys,LocalConsent,UnsubscribeToken,ConfirmationToken};
final class FakeDB {
    public string $prefix='fixture_';
    public string $options='fixture_options';
    public string $last_error='';
    public bool $fail=false;
    public array $opts=[];
    public ?array $risk=null;
    public int $reads=0;
    private bool $suppressed=false;
    public function suppress_errors(bool $new):bool{$old=$this->suppressed;$this->suppressed=$new;return $old;}
    public function prepare(string $sql,mixed ...$args):array{return [$sql,$args];}
    public function get_row(array $query,mixed $mode):?array{
        $this->reads++;$this->last_error=$this->fail?'synthetic error':'';
        if($this->fail){return null;}
        [$sql,$args]=$query;
        if(str_contains($sql,'option_value')){return array_key_exists($args[0],$this->opts)?['option_value'=>$this->opts[$args[0]]]:null;}
        if(str_contains($sql,'timestamps,expires_at')){return $this->risk;}
        throw new RuntimeException('Unexpected DB call in isolated test');
    }
}
$passed=0;$failed=0;
function check(string $id,mixed $actual,mixed $expected):void{
    global $passed,$failed;
    if($actual===$expected){echo "PASS $id\n";$passed++;}
    else{echo "FAIL $id ".json_encode(['actual'=>$actual,'expected'=>$expected])."\n";$failed++;}
}
function err($v):string{return is_wp_error($v)?$v->get_error_code():'not-error';}
function capset(array $caps):void{$GLOBALS['caps']=$caps;}
$emails=[
 'canonical-domain'=>[' Local@EXAMPLE.INVALID ','Local@example.invalid'],
 'local-case'=>['UPPER@example.invalid','UPPER@example.invalid'],
 'plus'=>['a+b@example.invalid','a+b@example.invalid'],
 'alabel'=>['a@xn--bcher-kva.invalid','a@xn--bcher-kva.invalid'],
 'unicode-domain'=>['a@bücher.invalid',function_exists('idn_to_ascii')?'a@xn--bcher-kva.invalid':false],
 'unicode-domain-case'=>['Local@BÜCHER.INVALID',function_exists('idn_to_ascii')?'Local@xn--bcher-kva.invalid':false],
 'unicode-sharp-s'=>['a@faß.invalid',function_exists('idn_to_ascii')?'a@xn--fa-hia.invalid':false],
 'unicode-nfd'=>["a@bu\u{0308}cher.invalid",function_exists('idn_to_ascii')?'a@xn--bcher-kva.invalid':false],
 'unicode-korean'=>['a@한국.invalid',function_exists('idn_to_ascii')?'a@xn--3e0b707e.invalid':false],
 'unicode-invalid-utf8'=>["a@\xff.invalid",false],
 'unicode-invalid-joiner'=>["a@a\u{200d}b.invalid",false],
 'unicode-bidi'=>['a@aא.invalid',false],
 'unicode-label-overflow'=>['a@'.str_repeat('é',64).'.invalid',false],
 'unicode-domain-trailing-dot'=>['a@bücher.invalid.',false],
 'unicode-domain-leading-hyphen'=>['a@-bücher.invalid',false],
 'unicode-domain-empty-label'=>['a@bücher..invalid',false],
 'unicode-domain-space'=>['a@bü cher.invalid',false],
 'canonical-total-overflow'=>[str_repeat('a',64).'@'.str_repeat('a',63).'.'.str_repeat('b',63).'.'.str_repeat('c',63).'.invalid',false],
 'input-oversize'=>['a@'.str_repeat('é',600).'.invalid',false],
 'unicode-local-unqualified'=>['é@example.invalid',false],
 'leading-dot'=>['.a@example.invalid',false],
 'trailing-dot'=>['a.@example.invalid',false],
 'double-dot'=>['a..b@example.invalid',false],
 'multiple-at'=>['a@b@example.invalid',false],
 'injection'=>["a@example.invalid\r\nBcc: other@example.invalid",false],
 'nul'=>["a\0@example.invalid",false],
 'single-label'=>['a@invalid',false],
 'invalid-label'=>['a@-example.invalid',false],
 'trailing-hyphen'=>['a@example-.invalid',false],
 'empty-label'=>['a@example..invalid',false],
 'oversize-local'=>[str_repeat('a',65).'@example.invalid',false],
 'oversize-label'=>['a@'.str_repeat('a',64).'.invalid',false],
 'empty'=>['',false],
 'domain-literal'=>['a@[127.0.0.1]',false],
 'display-name'=>['Name <a@example.invalid>',false]
];
foreach($emails as $id=>[$input,$expected]){check('A03-'.$id,Subscribers::canonical($input),$expected);}
if(function_exists('idn_to_ascii')){
    $u=Subscribers::canonical('Local@bücher.invalid');$a=Subscribers::canonical('Local@xn--bcher-kva.invalid');
    check('A03-idn-exact-key',hash('sha256',$u),hash('sha256',$a));
    check('A03-idn-folded-key',hash('sha256',strtolower($u)),hash('sha256',strtolower($a)));
}
$id='11111111-2222-4333-8444-555555555555';$id2='aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee';
check('id-canonical',Subscribers::valid_id($id),true);
check('id-uppercase',Subscribers::valid_id(strtoupper($id2)),false);
check('id-injection',Subscribers::valid_id($id."' OR 1=1"),false);
check('case-fold-distinct',Subscribers::canonical('A@example.invalid')===Subscribers::canonical('a@example.invalid'),false);
$db=new FakeDB();$f=new Foundation($db);$sub=new Subscribers($db,$f);$purpose=new PurposeImport($db,$sub);
$list=new ReflectionMethod(Foundation::class,'list_text');
check('list-normalize',$list->invoke($f,' Test '," a\r\nb "),['Test',"a\nb"]);
check('list-empty',err($list->invoke($f,' ','x')),'title_required');
check('list-markup',err($list->invoke($f,'<script>','x')),'invalid_text');
check('list-length',err($list->invoke($f,str_repeat('x',192),'x')),'text_length');
check('list-invalid-utf8',err($list->invoke($f,"\xff",'x')),'invalid_text');
$txt=new ReflectionMethod(PurposeImport::class,'text_ok');
check('notice-text',$txt->invoke($purpose,"line 1\nline 2",100,true),true);
check('notice-markup',$txt->invoke($purpose,'<b>bad</b>',100,true),false);
check('notice-control',$txt->invoke($purpose,"a\0b",100,true),false);
check('notice-too-long',$txt->invoke($purpose,str_repeat('x',101),100,true),false);
check('notice-singleline',$txt->invoke($purpose,"a\nb",100,false),false);
$base=['id'=>1,'title'=>'A','description'=>'B','status'=>'active','purpose_version'=>1,'updated_at'=>'2020-01-01 00:00:00'];
foreach(['title'=>'C','description'=>'D','status'=>'archived','purpose_version'=>2,'updated_at'=>'2020-01-02 00:00:00'] as $field=>$value){$changed=$base;$changed[$field]=$value;check('revision-'.$field,Foundation::list_revision($changed)===Foundation::list_revision($base),false);}
check('evidence-valid',LegacyEvidence::valid('newsletter_export','TEST-RECORD_1','2020-01-01 00:00:00'),true);
check('evidence-bad-source',LegacyEvidence::valid('unknown','TEST-RECORD_1','2020-01-01 00:00:00'),false);
check('evidence-bad-ref',LegacyEvidence::valid('controller_record','https://example.invalid','2020-01-01 00:00:00'),false);
check('evidence-future',LegacyEvidence::valid('controller_record','TEST-FUTURE','9999-12-31 00:00:00'),false);
check('evidence-invalid-calendar',LegacyEvidence::valid('controller_record','TEST-DATE','2020-02-31 00:00:00'),false);
check('evidence-pre-epoch',LegacyEvidence::valid('controller_record','TEST-DATE','1969-12-31 00:00:00'),false);
capset(['read']);foreach([Access::SETUP,Access::AUDIENCE,Access::CONSENT,Access::PRIVACY,Access::ACTIVITY,Access::OVERVIEW,Access::STATUS] as $cap){check('ordinary-denied-'.$cap,Access::can($cap),false);}
capset(['read',Access::ACTIVITY]);check('activity-granted',Access::can(Access::ACTIVITY),true);check('activity-no-privacy',Access::can(Access::PRIVACY),false);check('activity-overview',Access::can(Access::OVERVIEW),true);
capset(['read',Access::AUDIENCE,Access::CONSENT]);check('consent-granted',Access::can(Access::CONSENT),true);check('consent-no-privacy',Access::can(Access::PRIVACY),false);
capset(['read',Access::PRIVACY]);check('privacy-needs-audience',Access::can(Access::PRIVACY),false);
capset(['read',Access::AUDIENCE,Access::PRIVACY]);check('privacy-granted',Access::can(Access::PRIVACY),true);check('privacy-no-setup',Access::can(Access::SETUP),false);
capset(['read','manage_options',Access::AUDIENCE]);check('admin-setup',Access::can(Access::SETUP),true);check('admin-privacy',Access::can(Access::PRIVACY),true);
$GLOBALS['multi']=true;check('multisite-denied',Access::can(Access::PRIVACY),false);$GLOBALS['multi']=false;
$GLOBALS['uid']=0;check('anonymous-denied',Access::can(Access::PRIVACY),false);$GLOBALS['uid']=1;
$rev=str_repeat('a',32);
check('hold-absent',RetentionHold::permits_removal($db),true);
$db->opts[RetentionHold::OPTION]='active:'.$rev;check('hold-active',RetentionHold::permits_removal($db),false);
$db->opts[RetentionHold::OPTION]='inactive:'.$rev;check('hold-inactive',RetentionHold::permits_removal($db),true);
$db->opts[RetentionHold::OPTION]='';check('hold-malformed-empty',RetentionHold::permits_removal($db),false);
$db->fail=true;check('hold-query-failure',RetentionHold::permits_removal($db),false);$db->fail=false;unset($db->opts[RetentionHold::OPTION]);
check('subject-absent',RetentionHold::subject_permits_removal($db,$id),true);
$db->opts[RetentionHold::SUBJECT_OPTION]=$rev.':'.$id;
check('subject-held',RetentionHold::subject_permits_removal($db,$id),false);
check('subject-other',RetentionHold::subject_permits_removal($db,$id2),true);
$db->opts[RetentionHold::SUBJECT_OPTION]=$rev.':'.$id.','.$id;check('subject-duplicate-registry',RetentionHold::subject_permits_removal($db,$id2),false);
$db->opts[RetentionHold::SUBJECT_OPTION]=$rev.':'.$id2.','.$id;check('subject-unsorted-registry',RetentionHold::subject_permits_removal($db,$id2),false);
$db->opts[RetentionHold::SUBJECT_OPTION]=$rev.':invalid';check('subject-malformed',RetentionHold::subject_permits_removal($db,$id2),false);
$db->fail=true;check('subject-query-failure',RetentionHold::subject_permits_removal($db,$id2),false);$db->fail=false;unset($db->opts[RetentionHold::SUBJECT_OPTION]);
$reads=$db->reads;
check('hold-change-unacknowledged',err(RetentionHold::change($db,'active','new',false)),'hold_confirmation');
check('hold-change-invalid-revision',err(RetentionHold::change($db,'active','bad',true)),'hold_confirmation');
check('subject-change-invalid-id',err(RetentionHold::change_subject($db,'bad',true,'new',true)),'hold_confirmation');
check('reset-cli-constant-absent',err((new Recovery($db,$f,$sub,$purpose))->reset(str_repeat('a',64),true,true)),'reset_confirmation');
check('invalid-mutations-no-db',$db->reads,$reads);
$budget=new RequestBudget($db);$read=new ReflectionMethod(RequestBudget::class,'read');$now=10000;
$db->risk=null;check('risk-missing-slot',$read->invoke($budget,1,$now,600),[]);check('risk-missing-site',$read->invoke($budget,0,$now,3600),null);
$db->risk=['timestamps'=>'[9400,9401,9999,10000]','expires_at'=>'x'];check('risk-window',$read->invoke($budget,1,$now,600),[9401,9999,10000]);
$db->risk=['timestamps'=>'[10001]','expires_at'=>'x'];check('risk-future',$read->invoke($budget,1,$now,600),null);
$db->risk=['timestamps'=>'["9999"]','expires_at'=>'x'];check('risk-string',$read->invoke($budget,1,$now,600),null);
$db->risk=['timestamps'=>'{"x":9999}','expires_at'=>'x'];check('risk-object',$read->invoke($budget,1,$now,600),null);
$db->risk=['timestamps'=>json_encode(array_fill(0,11,9999)),'expires_at'=>'x'];check('risk-capacity',$read->invoke($budget,1,$now,600),null);
$slot=new ReflectionMethod(RequestBudget::class,'slot');$_SERVER['REMOTE_ADDR']='192.0.2.1';$_SERVER['HTTP_X_FORWARDED_FOR']='198.51.100.1';$a=$slot->invoke($budget);$_SERVER['HTTP_X_FORWARDED_FOR']='203.0.113.1';check('risk-ignore-forwarded',$slot->invoke($budget),$a);check('risk-slot-range',$a>=1&&$a<=256,true);
check('journal-release-reserve',(AuditTrail::HOLD_LIMIT>=AuditTrail::LIMIT+RetentionHold::SUBJECT_LIMIT+1),true);
check('suppression-sentinel-stable',SuppressionKeys::sentinel($id),hash('sha256',SuppressionKeys::PREFIX.$id));
$local=new LocalConsent($db,$sub,$purpose);
capset([]);$GLOBALS['uid']=0;$reads=$db->reads;
check('A15-anonymous-admin-command',err($local->action('withdraw_all',$id,0,0,true)),'not_ready');
check('A15-anonymous-issue',err($local->issue_unsubscribe($id,1)),'not_ready');
check('A15-invalid-bearer',err($local->redeem_unsubscribe('bogus','all')),'unsubscribe_unavailable');
check('A15-wrong-action',err($local->redeem_unsubscribe('bogus','confirm')),'unsubscribe_unavailable');
$GLOBALS['ssl']=false;check('A15-http-denied',err($local->redeem_unsubscribe('bogus','all')),'unsubscribe_unavailable');$GLOBALS['ssl']=true;
$GLOBALS['multi']=true;check('A15-multisite-denied',err($local->redeem_unsubscribe('bogus','all')),'unsubscribe_unavailable');$GLOBALS['multi']=false;
check('A15-invalid-no-db',$db->reads,$reads);
$key=UnsubscribeToken::key('site-a');$other=UnsubscribeToken::key('site-b');
check('A15-key-site-bound',$key===$other,false);
check('A15-bad-identity',UnsubscribeToken::seal('not-an-id',1,$key),false);
check('A15-invalid-scope',UnsubscribeToken::seal($id,0,$key),false);
check('A15-invalid-key',UnsubscribeToken::seal($id,1,'bad'),false);
if(UnsubscribeToken::available()){
    $t=UnsubscribeToken::seal($id,5,$key);$again=UnsubscribeToken::seal($id,5,$key);
    check('A15-opaque-token',is_string($t)&&!str_contains($t,$id),true);
    check('A15-random-nonce',$t===$again,false);
    check('A15-roundtrip',UnsubscribeToken::open($t,$key),['id'=>$id,'list'=>5]);
    check('A15-repeat',UnsubscribeToken::open($t,$key),['id'=>$id,'list'=>5]);
    check('A15-cross-site',UnsubscribeToken::open($t,$other),false);
    $tampered=substr_replace($t,$t[20]==='a'?'b':'a',20,1);
    check('A15-tamper',UnsubscribeToken::open($tampered,$key),false);
    check('A15-truncate',UnsubscribeToken::open(substr($t,0,-1),$key),false);
    check('A15-invalid-alphabet',UnsubscribeToken::open($t.'!', $key),false);
    check('A15-oversize',UnsubscribeToken::open(str_repeat('A',257),$key),false);
    check('A15-no-padding',UnsubscribeToken::open($t.'=',$key),false);
}else{check('A15-sodium-absent',UnsubscribeToken::seal($id,5,$key),false);}
$reads=$db->reads;
check('A10-visitor-issue-denied',err($local->issue_confirmation($id,5,1,true)),'not_ready');
check('A10-confirm-invalid-bearer',err($local->redeem_confirmation('bogus')),'local_token');
$GLOBALS['ssl']=false;check('A10-confirm-http',err($local->redeem_confirmation('bogus')),'local_token');$GLOBALS['ssl']=true;
$GLOBALS['multi']=true;check('A10-confirm-multisite',err($local->redeem_confirmation('bogus')),'local_token');$GLOBALS['multi']=false;
check('A10-invalid-no-db',$db->reads,$reads);
$ck=ConfirmationToken::key('site-a');$raw=str_repeat('a',64);
check('A10-key-purpose-separated',$ck===$key,false);
check('A10-invalid-raw',ConfirmationToken::seal($id,5,2,7,'bad',$ck),false);
check('A10-invalid-version',ConfirmationToken::seal($id,5,0,7,$raw,$ck),false);
check('A10-invalid-intent',ConfirmationToken::seal($id,5,2,0,$raw,$ck),false);
if(ConfirmationToken::available()){
    $ct=ConfirmationToken::seal($id,5,2,7,$raw,$ck);
    check('A10-confirm-sealed',is_string($ct)&&!str_contains($ct,$raw)&&!str_contains($ct,$id),true);
    check('A10-confirm-roundtrip',ConfirmationToken::open($ct,$ck),['id'=>$id,'list'=>5,'version'=>2,'intent'=>7,'raw'=>$raw]);
    check('A10-confirm-cross-site',ConfirmationToken::open($ct,ConfirmationToken::key('site-b')),false);
    check('A10-confirm-as-unsubscribe',UnsubscribeToken::open($ct,$key),false);
    check('A10-unsubscribe-as-confirm',ConfirmationToken::open($t,$ck),false);
    check('A10-confirm-tamper',ConfirmationToken::open(substr_replace($ct,$ct[20]==='a'?'b':'a',20,1),$ck),false);
    check('A10-confirm-padding',ConfirmationToken::open($ct.'=',$ck),false);
    check('A10-confirm-oversized',ConfirmationToken::open(str_repeat('A',385),$ck),false);
    check('A10-confirm-nonce',$ct===ConfirmationToken::seal($id,5,2,7,$raw,$ck),false);
}else{check('A10-no-sodium',ConfirmationToken::seal($id,5,2,7,$raw,$ck),false);}
$proof=new ReflectionMethod(LocalConsent::class,'pending_proof');
$adminDigest=ConfirmationToken::digest($id,5,2,4,$raw,false);
$visitorDigest=ConfirmationToken::digest($id,5,2,4,$raw,true);
check('A10-old-admin-digest',$adminDigest,hash('sha256',$id.':5:2:4:'.$raw));
check('A10-digest-purpose-separated',$visitorDigest===$adminDigest,false);
$row=['state'=>'pending','generation'=>4,'actor_id'=>12,'digest'=>$visitorDigest,'expires_at'=>'2026-12-19 00:00:00'];
$now='2026-12-18 00:00:00';
$match=static fn(array $r,bool $v=true,int $actor=0,int $gen=4,?string $tok=null,bool $granted=false,?string $time=null)=>$proof->invoke(null,$r,$id,5,2,$gen,$tok??$raw,$v,$actor,$granted,$time??$now);
check('A10-visitor-proof',$match($row),'');
check('A10-visitor-proof-logged-in',$match($row,true,99),'');
check('A10-admin-cannot-use-visitor',$match($row,false,12),'local_token');
$old=array_replace($row,['digest'=>$adminDigest]);
check('A10-admin-proof',$match($old,false,12),'');
check('A10-visitor-cannot-use-admin',$match($old),'local_token');
check('A10-admin-wrong-actor',$match($old,false,13),'local_token');
check('A10-stale-generation',$match($row,true,0,5),'local_token');
check('A10-existing-grant',$match($row,true,0,4,$raw,true),'local_token');
check('A10-wrong-raw',$match($row,true,0,4,str_repeat('b',64)),'local_token');
foreach(['consumed','revoked'] as $state){check('A10-'.$state,$match(array_replace($row,['state'=>$state])),'local_token');}
check('A10-expired-state',$match(array_replace($row,['state'=>'expired'])),'local_expired');
check('A10-expiry-boundary',$match($row,true,0,4,$raw,false,'2026-12-19 00:00:00'),'local_expired');
check('A10-invalid-date',$match(array_replace($row,['expires_at'=>'2026-02-31 00:00:00'])),'local_expired');
check('A10-empty-date',$match(array_replace($row,['expires_at'=>null])),'local_expired');
check('A10-wrong-scope-digest',$proof->invoke(null,$row,$id,6,2,4,$raw,true,0,false,$now),'local_token');
check('A10-wrong-version-digest',$proof->invoke(null,$row,$id,5,3,4,$raw,true,0,false,$now),'local_token');
echo "M01 isolated tests: $passed passed, $failed failed\n";
exit($failed?1:0);
