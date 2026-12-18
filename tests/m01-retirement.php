<?php
/** Scripted storage and WP adapters; no actual database or key deletion. */
declare(strict_types=1);
namespace YTNews {
    final class Access {const SETUP='setup',PRIVACY='privacy',ACTIVITY='activity';public static function can($c){return !in_array($c,$GLOBALS['denied']);}}
    final class Foundation {const STATE='yt_news_foundation_state',SCHEMA=1;static function retired(){return $GLOBALS['retired'];}function readiness(){return ['ready'=>true];}}
    final class Subscribers {const STATE='yt_news_subscriber_schema';function readiness(){return ['ready'=>true];}static function canonical($s){return strtolower($s);}}
    final class PurposeImport {const STATE='yt_news_purpose_schema';function readiness(){return ['ready'=>true];}}
    final class ConsentTest {const STATE='yt_news_consent_test_schema';static function privacy_table($d){return 'table';}}
    final class LocalConsent {const STATE='yt_news_local_consent_schema';static function privacy_table($d){return 'table';}}
    final class LegacyEvidence {const STATE='yt_news_legacy_fixture_schema';static function privacy_table($d){return 'table';}}
    final class PrivacyRequests {const STATE='yt_news_privacy_request_schema';static function privacy_table($d){return 'table';}}
    final class RequestBudget {const STATE='yt_news_request_budget_schema';function __construct($d){}function status(){return 'ready';}}
    final class AuditTrail {const STATE='yt_news_privacy_audit_schema';static function status($d){return 'ready';}}
    final class SuppressionKeys {const STATE='yt_news_suppression_key_v1';function __construct(private $db){}function status(){return $GLOBALS['key'];}function acquire(){return !$this->db->busy;}function release(){$this->db->released++;}}
    final class RetentionHold {static function state($d){return ['state'=>$GLOBALS['hold']];}static function subjects($d){return ['state'=>'ready','ids'=>$GLOBALS['subject_hold']];}}
    final class RetentionPolicy {static function read($d){return ['policy'=>1];}}
    final class ExpiryMaintenance {const OPTION='yt_news_expiry_housekeeping_enabled',LAST='yt_news_expiry_housekeeping_last';static function quiescent(){return $GLOBALS['quiet'];}}
    final class VisitorContact {const OPTION='yt_news_contact_page';}
}
namespace {
    use YTNews\{Foundation as F,Retirement as R,Recovery,Subscribers,PurposeImport,SuppressionKeys as K};
    define('ABSPATH',__DIR__);define('DB_NAME','synthetic');define('DB_HOST','localhost');
    function home_url($path){return $GLOBALS['home'].$path;}function get_current_user_id(){return $GLOBALS['actor'];}
    define('ARRAY_A','ARRAY_A');define('WP_CLI',true);define('YT_NEWS_ALLOW_TEST_RETIREMENT',true);
    function __($s,$d=''){return $s;}function is_multisite(){return $GLOBALS['multi'];}
    function get_option($s,$default=null){return $default;}function wp_get_environment_type(){return $GLOBALS['env'];}
    function wp_salt($s){return 'synthetic';}function get_current_blog_id(){return $GLOBALS['site'];}
    function wp_cache_delete($s,$g){$GLOBALS['cache'][]=$s;}
    class WP_Error {function __construct(private $code,private $message=''){}function get_error_code(){return $this->code;}}
    function is_wp_error($v){return $v instanceof WP_Error;}
    require dirname(__DIR__).'/yt-news/includes/class-retirement.php';
    require dirname(__DIR__).'/yt-news/includes/class-recovery.php';
    class DB {
        public $locking=[],$concurrent=false,$prefix='test_',$options='test_options',$last_error='',$busy=false,$released=0,$fail='',$trigger='',$foreign='',$engine='',$unknown=false,$tx=null,$writes=[],$commands=[],$rows=[],$opts=[];
        function __construct(){
            foreach(R::ROW_ORDER as $s){$this->rows[$s]=[['id'=>'id-'.$s,'subscriber_id'=>'1']];}
            $a='test@example.invalid';$this->rows['yt_news_subscribers']=[['id'=>'1','status'=>'unverified','email'=>$a,'canonical_key'=>hash('sha256',$a),'folded_key'=>hash('sha256',$a)]];
            foreach(R::OPTIONS as $k){if($k!==K::STATE){$this->opts[$k]=['old-'.$k,'no'];}}
            $this->opts['unrelated_option']=['preserve','yes'];
        }
        function suppress_errors($v){return false;}function esc_like($s){return $s;}function prepare($s,...$a){return [$s,$a];}
        function get_col($q){return array_merge(array_map(fn($s)=>$this->prefix.$s,array_keys($this->rows)),$this->unknown?['test_yt_news_unknown']:[]);}
        function get_var($q){
            $this->last_error='';if(is_array($q)){[$sql,$a]=$q;
                if(str_contains($sql,'SELECT ENGINE')){return $a[0]===$this->engine?'MyISAM':'InnoDB';}
                if(str_contains($sql,'TRIGGERS')){return $a[0]===$this->trigger?'1':'0';}
                if(str_contains($sql,'KEY_COLUMN_USAGE')){return $a[0]===$this->foreign?'1':'0';}
            }else if(preg_match('/^SELECT COUNT\(\*\) FROM `test_(yt_news_[a-z_]+)`$/D',$q,$m)){return (string)count($this->rows[$m[1]]);}
            if($q==='SELECT DATABASE()'){return $this->fail==='clone'?'other':DB_NAME;}
            if($q==='SELECT CONNECTION_ID()'){return $this->fail==='reconnect'&&$this->tx===null&&$this->writes?'45':'44';}
            throw new \RuntimeException('unexpected scalar');
        }
        function get_results($q,$fmt){
            $this->last_error='';if(is_array($q)){
                $out=[];foreach($this->opts as $k=>$v){if(str_starts_with($k,'yt_news_')||str_starts_with($k,'_transient_yt_news_')||str_starts_with($k,'_transient_timeout_yt_news_')){$out[]=['option_name'=>$k,'option_value'=>$v[0],'autoload'=>$v[1]];}}return $out;
            }
            if(preg_match('/^SELECT \* FROM `test_(yt_news_[a-z_]+)` ORDER BY .+ LIMIT 100 OFFSET (\d+)( FOR UPDATE)?$/D',$q,$m)){
                if(isset($m[3])){
                    $this->locking[]=$m[1];
                    if($this->concurrent&&$m[1]==='yt_news_subscribers'){
                        $this->rows[$m[1]][0]['status']='suppressed';
                        $this->tx[0][$m[1]]=$this->rows[$m[1]];
                    }
                }
                return array_slice($this->rows[$m[1]],(int)$m[2],100);
            }
            throw new \RuntimeException('unexpected rows');
        }
        function query($q){
            $this->last_error='';$this->commands[]=is_array($q)?$q[0]:$q;
            if($q==='SET TRANSACTION ISOLATION LEVEL REPEATABLE READ'){return 0;}
            if(is_string($q)&&str_starts_with($q,'START TRANSACTION')){$this->tx=[$this->rows,$this->opts];return 0;}
            if($q==='ROLLBACK'){if($this->tx){[$this->rows,$this->opts]=$this->tx;$this->tx=null;}return 0;}
            if($q==='COMMIT'){if($this->fail==='commit'){return false;}$this->tx=null;return 0;}
            if(!$this->tx){throw new \RuntimeException('write outside transaction');}
            if(is_string($q)&&preg_match('/^DELETE FROM `test_(yt_news_[a-z_]+)` WHERE CONNECTION_ID\(\)=44 AND BINARY DATABASE\(\)=0x73796e746865746963$/D',$q,$m)){
                $s=$m[1];$this->writes[]=$s;if($this->fail===$s){return false;}$n=count($this->rows[$s]);$this->rows[$s]=[];return $n;
            }
            if(is_array($q)){[$sql,$a]=$q;
                if(str_starts_with($sql,'DELETE FROM `test_options` WHERE option_name=%s AND BINARY option_value=%s AND BINARY autoload=%s')){
                    if($this->fail===$a[0]){return false;}if(($this->opts[$a[0]]??null)!==[$a[1],$a[2]]){return 0;}$this->writes[]=$a[0];unset($this->opts[$a[0]]);return 1;
                }
                if(str_starts_with($sql,'UPDATE `test_options` SET option_value=%s,autoload=%s WHERE option_name=%s')){
                    if($this->fail==='fence'){return false;}if($a[2]!==F::STATE||($this->opts[$a[2]]??null)!==[$a[3],$a[4]]){return 0;}$this->writes[]='fence';$this->opts[$a[2]]=[$a[0],$a[1]];return 1;
                }
            }
            throw new \RuntimeException('unrecognized write');
        }
    }
    $checks=0;$failed=0;
    function eq($name,$actual,$expected){global $checks,$failed;$checks++;if($actual!==$expected){$failed++;echo "FAIL $name: ".var_export($actual,true)."\n";}}
    function code($v){return is_wp_error($v)?$v->get_error_code():$v;}
    function setup(){
        $GLOBALS['denied']=[];$GLOBALS['retired']=false;$GLOBALS['key']='uninitialized';$GLOBALS['hold']='inactive';$GLOBALS['subject_hold']=[];$GLOBALS['quiet']=true;$GLOBALS['multi']=false;$GLOBALS['env']='staging';$GLOBALS['site']=1;$GLOBALS['home']='https://a.invalid';$GLOBALS['actor']=1;$GLOBALS['cache']=[];
        $db=new DB();return [$db,new Recovery($db,new F(),new Subscribers(),new PurposeImport())];
    }
    [$d,$r]=setup();$d->fail='clone';eq('wrong-selected-database',code($r->retirement()),'retirement_storage');
    eq('unsafe-session-denied',R::session_condition('5 OR 1=1'),'0=1');
    [$d,$r]=setup();$p=$r->retirement();$d->fail='reconnect';eq('session-changed-at-commit',code($r->retirement($p['confirmation'],true,true,true)),'retirement_uncertain');
    [$d,$r]=setup();$p=$r->retirement();eq('plan-format',$p['format']??null,'yt-news-retirement-v1');eq('plan-counts',count($p['table_rows']??[]),10);eq('plan-no-writes',$d->writes,[]);eq('plan-no-address',str_contains(json_encode($p),'example.invalid'),false);eq('plan-retain-fence',$p['retain_options'],[F::STATE]);eq('plan-key-uninitialized',$p['private_key'],'uninitialized');eq('plan-releases-lock',$d->released,1);
    $token=$p['confirmation'];eq('no-backup',code($r->retirement($token,false,true,true)),'retirement_confirmation');eq('no-offline',code($r->retirement($token,true,false,true)),'retirement_confirmation');eq('no-key-custody',code($r->retirement($token,true,true,false)),'retirement_confirmation');eq('malformed-token',code($r->retirement('bad',true,true,true)),'retirement_confirmation');eq('wrong-token',code($r->retirement(str_repeat('0',64),true,true,true)),'retirement_changed');eq('no-writes-on-denials',$d->writes,[]);
    $d->opts['yt_news_contact_page']=['changed','no'];eq('option-changed',code($r->retirement($token,true,true,true)),'retirement_changed');$d->opts['yt_news_contact_page']=['old-yt_news_contact_page','no'];
    $d->rows['yt_news_lists'][]=['id'=>'new'];eq('row-changed',code($r->retirement($token,true,true,true)),'retirement_changed');array_pop($d->rows['yt_news_lists']);
    $GLOBALS['site']=2;eq('site-bound',code($r->retirement($token,true,true,true)),'retirement_changed');$GLOBALS['site']=1;
    foreach(['setup','privacy','activity'] as $c){$GLOBALS['denied']=[$c];eq('permission-'.$c,code($r->retirement()),'retirement_unavailable');}$GLOBALS['denied']=[];
    foreach(['production','development'] as $env){$GLOBALS['env']=$env;eq('environment-'.$env,code($r->retirement()),'retirement_unavailable');}$GLOBALS['env']='local';
    $GLOBALS['multi']=true;eq('multisite',code($r->retirement()),'retirement_unavailable');$GLOBALS['multi']=false;
    $GLOBALS['quiet']=false;eq('maintenance',code($r->retirement()),'retirement_unavailable');$GLOBALS['quiet']=true;
    $GLOBALS['retired']=true;eq('already-retired',code($r->retirement()),'retirement_unavailable');$GLOBALS['retired']=false;
    $GLOBALS['hold']='active';eq('site-hold',code($r->retirement()),'retirement_ineligible');$GLOBALS['hold']='inactive';
    $GLOBALS['subject_hold']=['id'];eq('subject-hold',code($r->retirement()),'retirement_ineligible');$GLOBALS['subject_hold']=[];
    $GLOBALS['key']='blocked';eq('blocked-key',code($r->retirement()),'recovery_storage');$GLOBALS['key']='uninitialized';
    $d->busy=true;eq('busy',code($r->retirement()),'retirement_busy');$d->busy=false;
    $d->unknown=true;eq('unknown-table',code($r->retirement()),'recovery_storage');$d->unknown=false;
    foreach(['yt_news_unknown','_transient_yt_news_unknown'] as $k){$d->opts[$k]=['bad','no'];eq('unknown-option-'.$k,code($r->retirement()),'retirement_ineligible');unset($d->opts[$k]);}
    foreach(['trigger','foreign','engine'] as $prop){foreach(['test_options','test_yt_news_lists'] as $table){$d->$prop=$table;eq($prop.'-'.$table,in_array(code($r->retirement()),['retirement_ineligible','recovery_storage'],true),true);$d->$prop='';}}
    foreach(['suppressed','erased'] as $s){$d->rows['yt_news_subscribers'][0]['status']=$s;eq('protected-'.$s,code($r->retirement()),'retirement_ineligible');}$d->rows['yt_news_subscribers'][0]['status']='unverified';
    $old=$d->rows['yt_news_subscribers'][0];$d->rows['yt_news_subscribers'][0]['email']='test@example.com';eq('non-synthetic',code($r->retirement()),'retirement_ineligible');$d->rows['yt_news_subscribers'][0]=$old;
    $d->rows['yt_news_subscribers'][0]['canonical_key']='bad';eq('identity-mismatch',code($r->retirement()),'retirement_ineligible');$d->rows['yt_news_subscribers'][0]=$old;
    eq('all-precondition-failures-no-writes',$d->writes,[]);
    foreach(['yt_news_privacy_requests','yt_news_contact_page','fence','commit'] as $failure){
        [$d,$r]=setup();$p=$r->retirement();$before=[$d->rows,$d->opts];$d->fail=$failure;
        eq('failed-'.$failure,code($r->retirement($p['confirmation'],true,true,true)),$failure==='commit'?'retirement_uncertain':'retirement_storage');
        eq('rollback-'.$failure,[$d->rows,$d->opts],$before);eq('cache-'.$failure,in_array('alloptions',$GLOBALS['cache']),true);
    }
    [$d,$r]=setup();$GLOBALS['key']='ready';$d->opts[K::STATE]=['protected-fingerprint','no'];$p=$r->retirement();
    eq('ready-key-retained-plan',$p['private_key'],'retain_in_protected_custody');eq('key-not-in-output',str_contains(json_encode($p),'protected-fingerprint'),false);
    $result=$r->retirement($p['confirmation'],true,true,true);eq('success',$result,['removed_rows'=>10,'retired'=>true,'private_key'=>'retain_in_protected_custody']);eq('only-known-table-writes',array_slice($d->writes,0,10),R::ROW_ORDER);eq('all-rows-removed',array_sum(array_map('count',$d->rows)),0);eq('unrelated-option-preserved',$d->opts['unrelated_option'],['preserve','yes']);eq('key-metadata-preserved',$d->opts[K::STATE],['protected-fingerprint','no']);eq('fence-phase',unserialize($d->opts[F::STATE][0])['phase'],'retired');eq('fence-dispatch-inhibited',unserialize($d->opts[F::STATE][0])['dispatch_inhibited'],true);eq('only-two-plugin-options',count($d->opts),3);eq('no-drop',count(array_filter($d->commands,fn($s)=>str_contains($s,'DROP'))),0);eq('transaction-closed',$d->tx,null);
    [$d,$r]=setup();$p=$r->retirement();$token=$p['confirmation'];
    eq('no-public-apply',is_callable([R::class,'apply']),false);
    eq('private-mutation',(new ReflectionMethod(Recovery::class,'apply_retirement'))->isPrivate(),true);
    eq('dry-run-nonlocking',$d->locking,[]);
    $GLOBALS['home']='https://b.invalid';eq('different-clone',code($r->retirement($token,true,true,true)),'retirement_changed');$GLOBALS['home']='https://a.invalid';
    $GLOBALS['actor']=2;eq('different-operator',code($r->retirement($token,true,true,true)),'retirement_changed');$GLOBALS['actor']=1;
    $d->concurrent=true;eq('same-count-protected-during-retirement',code($r->retirement($token,true,true,true)),'retirement_ineligible');
    eq('suppression-preserved',$d->rows['yt_news_subscribers'][0]['status'],'suppressed');eq('no-destructive-writes',$d->writes,[]);
    [$d,$r]=setup();$d->rows['yt_news_local_consent'][0]['kind']='hold';eq('historical-block',code($r->retirement()),'retirement_ineligible');
    foreach(['memberships','local_consent','consent_test','legacy_fixture','privacy_requests'] as $s){
        [$d,$r]=setup();$d->rows['yt_news_'.$s][0]['subscriber_id']='missing';eq('orphan-'.$s,code($r->retirement()),'retirement_ineligible');
    }
    [$d,$r]=setup();$d->rows['yt_news_lists']=array_fill(0,100,['id'=>7]);$d->rows['yt_news_legacy_fixture']=[];
    $p=$r->retirement();$result=$r->retirement($p['confirmation'],true,true,true);
    eq('complete-locked-scan',$result['retired']??null,true);eq('empty-range-locked',in_array('yt_news_legacy_fixture',$d->locking,true),true);
    eq('full-batch-tail-locked',array_count_values($d->locking)['yt_news_lists']??null,2);
    echo "RETIREMENT: $checks checks, $failed failed\n";exit($failed?1:0);
}
