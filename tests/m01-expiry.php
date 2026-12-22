<?php
/** Isolated scheduler + real expiry-service query-path checks; scripted WP/SQL adapters, no live database. */
declare(strict_types=1);
namespace YTNews {
    final class Access {const SETUP='setup';const PRIVACY='privacy';const CONSENT='consent';public static function can(string $c):bool{return in_array($c,$GLOBALS['caps'],true);}}
    final class Foundation {public function __construct($db){}}
    final class Subscribers {public function __construct($db,$f){}public function readiness():array{return ['ready'=>$GLOBALS['ready']];}}
    final class ConsentTest {public static function privacy_table($db){return $GLOBALS['test_table'];}}
    final class LocalConsent {public static function privacy_table($db){return $GLOBALS['local_table'];}}
}
namespace {
    use YTNews\{ExpiryMaintenance as M,PrivacyRequests as P,RequestBudget as B,Foundation,Subscribers};
    define('ABSPATH',__DIR__);define('DB_NAME','synthetic');define('ARRAY_A','ARRAY_A');
    final class WP_Error {public function __construct(private string $code,private string $message=''){}public function get_error_code():string{return $this->code;}}
    function __(string $s,string $d=''):string{return $s;}
    function is_wp_error($v):bool{return $v instanceof WP_Error;}
    function is_multisite():bool{return $GLOBALS['multi'];}
    function wp_doing_cron():bool{return $GLOBALS['cron'];}
    function doing_action(string $h):bool{return $GLOBALS['action']===$h;}
    function get_option(string $s,mixed $default=null):mixed{return $GLOBALS['options'][$s]??$default;}
    function update_option(string $s,mixed $v,bool $a):bool{if($GLOBALS['fail_option']===$s){return false;}$GLOBALS['options'][$s]=$v;return true;}
    function wp_next_scheduled(string $h):int|false {return $GLOBALS['next'];}
    function wp_get_schedule(string $h):string|false{return $GLOBALS['next']===false?false:$GLOBALS['schedule'];}
    function wp_schedule_event(int $at,string $schedule,string $h,array $args,bool $errors):bool|WP_Error{if($GLOBALS['fail_schedule']){return new WP_Error('schedule');}$GLOBALS['next']=$at;$GLOBALS['schedule']=$schedule;$GLOBALS['scheduled_count']++;return true;}
    function wp_clear_scheduled_hook(string $h,array $args,bool $errors):int|WP_Error{if($GLOBALS['fail_clear']){return new WP_Error('clear');}$count=$GLOBALS['next']===false?0:1;$GLOBALS['next']=false;return $count;}
    function add_action(string $name,array $fn):void{$GLOBALS['registered'][$name]=$fn;}
    function esc_html__(string $s,string $d=''):string{return $s;}
    function wp_die(string $s,string $t,array $a):void{throw new \RuntimeException('forbidden');}
    function check_admin_referer(string $s):void{if(!$GLOBALS['nonce']){throw new \RuntimeException('nonce');}}
    function wp_unslash(string $s):string{return stripslashes($s);}
    function admin_url(string $s):string{return 'https://test.invalid/wp-admin/'.$s;}
    function add_query_arg(string $k,string $v,string $u):string{return $u.'&'.$k.'='.$v;}
    function wp_safe_redirect(string $s):void{throw new \RuntimeException(substr($s,strrpos($s,'=')+1));}
    foreach(['privacy-requests','request-budget','expiry-maintenance'] as $name){require dirname(__DIR__).'/yt-news/includes/class-'.$name.'.php';}
    final class ScriptDB {
        public string $prefix='test_'; public string $last_error='';public bool $busy=false;public bool $suppressed=false;public array $writes=[];public array $tx=[];public array $locks=[];public string $fail='';public array $risk_rows=['1','3'];public array $risk_times=[];public bool $running_seen=false;
        public function suppress_errors(bool $next):bool{$old=$this->suppressed;$this->suppressed=$next;return $old;}
        public function prepare(string $sql,mixed ...$args):array{return [$sql,$args];}
        public function get_var(array $q):mixed {[$sql,$a]=$q;$this->last_error='';if(str_contains($sql,'GET_LOCK')){if($this->busy){return '0';}$this->locks[]=$a[0];return '1';}if(str_contains($sql,'RELEASE_LOCK')){if(array_pop($this->locks)!==$a[0]){throw new \RuntimeException('lock order');}return '1';}throw new \RuntimeException('unexpected scalar');}
        public function get_row(array $q,mixed $format):?array{[$sql,$a]=$q;$this->last_error='';if(str_contains($sql,'information_schema.TABLES')){return $GLOBALS['schema_meta']?['ENGINE'=>'InnoDB','TABLE_COLLATION'=>'utf8mb4_bin']:null;}if(str_contains($sql,'timestamps,expires_at')){return ['timestamps'=>json_encode($this->risk_times),'expires_at'=>'2020-01-01 00:00:00'];}throw new \RuntimeException('unexpected row');}
        public function get_col(array $q):array{[$sql,$a]=$q;$this->last_error='';if(!str_contains($sql,'bucket BETWEEN 1 AND %d AND expires_at<=%s ORDER BY bucket LIMIT 64 FOR UPDATE')||$a[0]!==256){throw new \RuntimeException('risk scope');}return $this->risk_rows;}
        public function get_results(string $sql,mixed $format):array{$this->last_error='';$privacy=str_contains($sql,'yt_news_privacy_requests');
            if(str_starts_with($sql,'SHOW COLUMNS')){
                $fields=$privacy?['id'=>'char(36)','subscriber_id'=>'char(36)','subject_key'=>'char(64)','kind'=>'varchar(16)','status'=>'varchar(16)','owner_id'=>'bigint unsigned','created_at'=>'datetime','verified_at'=>'datetime','expires_at'=>'datetime','closed_at'=>'datetime']:['bucket'=>'smallint unsigned','timestamps'=>'text','expires_at'=>'datetime'];
                $out=[];foreach($fields as $f=>$t){$out[]=['Field'=>$f,'Type'=>$t,'Null'=>in_array($f,['verified_at','closed_at'],true)?'YES':'NO'];}return $out;
            }
            if(str_starts_with($sql,'SHOW INDEX')){return $privacy?[['Key_name'=>'PRIMARY','Column_name'=>'id','Seq_in_index'=>1,'Non_unique'=>0,'Sub_part'=>null],['Key_name'=>'subject_time','Column_name'=>'subscriber_id','Seq_in_index'=>1,'Non_unique'=>1,'Sub_part'=>null],['Key_name'=>'subject_time','Column_name'=>'created_at','Seq_in_index'=>2,'Non_unique'=>1,'Sub_part'=>null]]:[['Key_name'=>'PRIMARY','Column_name'=>'bucket','Seq_in_index'=>1,'Non_unique'=>0,'Sub_part'=>null]];}
            throw new \RuntimeException('unexpected schema query');
        }
        public function query(string|array $q):int|false{$this->last_error='';if(is_string($q)){if(!in_array($q,['START TRANSACTION','COMMIT','ROLLBACK'],true)){throw new \RuntimeException('unexpected raw query');}$this->tx[]=$q;return 0;}
            [$sql,$a]=$q;$this->running_seen=$this->running_seen||M::running();$this->writes[]=[$sql,$a];
            if(str_contains($sql,'yt_news_privacy_requests')){if(!str_contains($sql,'SET status=%s,closed_at=%s,subject_key=%s WHERE status IN (%s,%s) AND expires_at<=%s')||!str_ends_with($sql,'LIMIT 100')||$a[0]!=='expired'||$a[2]!==''||$a[3]!=='pending'||$a[4]!=='verified'){throw new \RuntimeException('privacy scope');}if($this->fail==='privacy'){$this->last_error='private test error';return false;}return 4;}
            if(str_contains($sql,'yt_news_consent_test')){if(!str_contains($sql,'SET status=%s,token_digest=%s WHERE status=%s AND expires_at<=%s')||!str_ends_with($sql,'LIMIT 100')||$a[0]!=='expired'||$a[1]!==str_repeat('0',64)||$a[2]!=='pending'){throw new \RuntimeException('test scope');}return 2;}
            if(str_contains($sql,'yt_news_local_consent')){
                $source=$a[2]==='intent'?'source IN (%s,%s)':'source=%s';
                if(!str_contains($sql,'SET state=%s,digest=%s WHERE kind=%s AND '.$source.' AND state=%s AND expires_at<=%s')
                    ||!str_ends_with($sql,'ORDER BY expires_at,id LIMIT 100')){throw new \RuntimeException('local scope');}
                $action=match(array_slice($a,0,-1)){
                    ['expired','','intent','fixture','double_opt_in','pending']=>'consent',
                    ['skipped','','notice','fixture','queued']=>'notice',
                    default=>throw new \RuntimeException('local operation')
                };
                if($this->fail===$action){$this->last_error='private test error';return false;}
                return $action==='consent'?5:100;
            }
            if(str_starts_with($sql,'DELETE FROM `test_yt_news_request_budget` WHERE bucket=%d AND expires_at<=%s')){if(!in_array($a[0],[1,3],true)){throw new \RuntimeException('risk bucket');}return 1;}
            throw new \RuntimeException('unexpected mutation');
        }
    }
    $count=0;$failed=0;
    function eq(string $id,mixed $a,mixed $b):void{global $count,$failed;$count++;if($a===$b){echo "PASS $id\n";}else{$failed++;echo "FAIL $id ".json_encode([$a,$b])."\n";}}
    function reset_fixture():void{$GLOBALS['caps']=['setup','privacy','consent'];$GLOBALS['ready']=true;$GLOBALS['multi']=false;$GLOBALS['cron']=false;$GLOBALS['action']='';$GLOBALS['next']=false;$GLOBALS['schedule']='hourly';$GLOBALS['fail_schedule']=false;$GLOBALS['fail_clear']=false;$GLOBALS['fail_option']='';$GLOBALS['scheduled_count']=0;$GLOBALS['nonce']=true;$GLOBALS['schema_meta']=true;$GLOBALS['test_table']='test_yt_news_consent_test';$GLOBALS['local_table']='test_yt_news_local_consent';$GLOBALS['options']=[P::STATE=>['phase'=>'ready','version'=>1],B::STATE=>['phase'=>'ready','version'=>1]];$GLOBALS['wpdb']=new ScriptDB;}
    function code($v):mixed{return is_wp_error($v)?$v->get_error_code():$v;}
    function run():void{$GLOBALS['cron']=true;$GLOBALS['action']=M::HOOK;M::run();$GLOBALS['cron']=false;$GLOBALS['action']='';}
    function enable():void{M::configure($GLOBALS['wpdb'],true);$GLOBALS['caps']=[];}
    function post(string $method,mixed $input):string{$_SERVER['REQUEST_METHOD']=$method;$_POST=['expiry'=>$input];try{M::post();}catch(\RuntimeException $e){return $e->getMessage();}return 'unexpected';}
    reset_fixture();M::register();eq('registered-hook',$GLOBALS['registered'][M::HOOK],[M::class,'run']);eq('registered-post',$GLOBALS['registered']['admin_post_yt_news_expiry_setting'],[M::class,'post']);eq('off-default',M::report()['state'],'disabled');eq('quiescent-default',M::quiescent(),true);eq('no-schedule-on-register',$GLOBALS['next'],false);run();eq('disabled-no-writes',count($wpdb->writes),0);
    eq('GET-denied',post('GET','enable'),'forbidden');$GLOBALS['nonce']=false;eq('nonce-denied',post('POST','enable'),'nonce');$GLOBALS['nonce']=true;eq('invalid-post',post('POST',[]),'invalid');$GLOBALS['caps']=['setup'];eq('privacy-cap-required',code(M::configure($wpdb,true)),'forbidden');$GLOBALS['caps']=['privacy'];eq('setup-cap-required',code(M::configure($wpdb,true)),'forbidden');$GLOBALS['caps']=['setup','privacy'];$GLOBALS['ready']=false;eq('not-ready',code(M::configure($wpdb,true)),'not_ready');$GLOBALS['ready']=true;$GLOBALS['multi']=true;eq('multisite-config-denied',code(M::configure($wpdb,true)),'forbidden');$GLOBALS['multi']=false;$wpdb->busy=true;eq('busy-config',code(M::configure($wpdb,true)),'busy');$wpdb->busy=false;eq('failure-keeps-disabled',M::enabled(),false);
    $GLOBALS['fail_schedule']=true;eq('schedule-fail',code(M::configure($wpdb,true)),'schedule');eq('schedule-fail-off',M::enabled(),false);$GLOBALS['fail_schedule']=false;$GLOBALS['fail_option']=M::OPTION;eq('setting-fail',code(M::configure($wpdb,true)),'setting');eq('setting-fail-unscheduled',$GLOBALS['next'],false);$GLOBALS['fail_option']='';eq('enable-success',post('POST','enable'),'enabled');eq('enabled',M::enabled(),true);eq('not-quiescent',M::quiescent(),false);eq('waiting',M::report()['state'],'waiting');$scheduled=$GLOBALS['scheduled_count'];eq('idempotent-enable',code(M::configure($wpdb,true)),true);eq('no-duplicate',$GLOBALS['scheduled_count'],$scheduled);
    $GLOBALS['caps']=[];M::run();eq('non-cron-denied',count($wpdb->writes),0);$GLOBALS['cron']=true;M::run();eq('wrong-hook-denied',count($wpdb->writes),0);$GLOBALS['cron']=false;
    $GLOBALS['cron']=true;$GLOBALS['action']=M::HOOK;$service=new P($wpdb,new Subscribers($wpdb,new Foundation($wpdb)));eq('cannot-call-expiry-outside-callback',code($service->close_expired()),'request_storage');eq('cannot-call-risk-direct',code((new B($wpdb))->cleanup_expired_risk()),'budget_storage');$GLOBALS['cron']=false;$GLOBALS['action']='';
    run();$r=M::report();eq('run-state',$r['state'],'ready');eq('run-privacy',$r['last']['privacy'],4);eq('run-consent',$r['last']['consent'],7);eq('run-risk',$r['last']['risk'],2);eq('only-six-writes',count($wpdb->writes),6);eq('internal-privilege-during-callback',$wpdb->running_seen,true);eq('internal-privilege-released',M::running(),false);eq('transaction-boundaries',$wpdb->tx,['START TRANSACTION','COMMIT','START TRANSACTION','COMMIT']);eq('locks-released',$wpdb->locks,[]);eq('error-suppression-restored',$wpdb->suppressed,false);
    eq('notice-expiry-shares-cutoff',$wpdb->writes[3][1],['skipped','','notice','fixture','queued',$wpdb->writes[2][1][6]]);
    reset_fixture();enable();$wpdb->fail='notice';run();
    eq('notice-failure-stops',count($wpdb->writes),4);
    eq('notice-failure-rolls-back-intents',$wpdb->tx,['START TRANSACTION','ROLLBACK']);
    eq('no-consent-count-on-notice-error',M::report()['last']['consent'],null);
    eq('no-risk-after-notice-error',M::report()['last']['risk'],null);
    eq('notice-failure-attention',M::report()['state'],'attention');
    reset_fixture();enable();$wpdb->fail='privacy';run();eq('privacy-failure-stops',count($wpdb->writes),1);eq('privacy-failure-no-count',M::report()['last']['privacy'],null);eq('privacy-failure-attention',M::report()['state'],'attention');eq('no-error-payload',str_contains(json_encode(M::report()),'private test error'),false);
    reset_fixture();enable();$wpdb->fail='consent';run();eq('consent-failure-stops',count($wpdb->writes),3);eq('privacy-committed',M::report()['last']['privacy'],4);eq('consent-rollback-count',M::report()['last']['consent'],null);eq('consent-rollback',$wpdb->tx,['START TRANSACTION','ROLLBACK']);eq('no-risk-after-consent-error',M::report()['last']['risk'],null);
    reset_fixture();enable();$wpdb->risk_times=[time()];run();eq('live-risk-not-deleted',count($wpdb->writes),4);eq('risk-rollback',$wpdb->tx,['START TRANSACTION','COMMIT','START TRANSACTION','ROLLBACK']);eq('risk-attention',M::report()['state'],'attention');
    reset_fixture();enable();$GLOBALS['options'][P::STATE]=[];$GLOBALS['options'][B::STATE]=[];$GLOBALS['schema_meta']=false;$GLOBALS['test_table']=null;$GLOBALS['local_table']=null;run();eq('optional-empty-stores',M::report()['last']['privacy'],0);eq('optional-empty-consent',M::report()['last']['consent'],0);eq('optional-empty-risk',M::report()['last']['risk'],0);eq('no-uninitialized-data-writes',count($wpdb->writes),0);
    reset_fixture();enable();$GLOBALS['ready']=false;run();eq('readiness-fail-no-writes',count($wpdb->writes),0);eq('readiness-fail-attention',M::report()['state'],'attention');
    reset_fixture();enable();$wpdb->busy=true;run();eq('concurrent-no-writes',count($wpdb->writes),0);eq('concurrent-no-result',M::report()['last'],null);
    reset_fixture();enable();$GLOBALS['next']=false;eq('missing-schedule-attention',M::report()['state'],'attention');$GLOBALS['caps']=['setup','privacy'];eq('restore-schedule',code(M::configure($wpdb,true)),true);$GLOBALS['fail_clear']=true;eq('clear-failure',code(M::configure($wpdb,false)),'unschedule');eq('disarmed-even-if-unschedule-fails',M::enabled(),false);eq('orphan-schedule-attention',M::report()['state'],'attention');eq('orphan-not-quiescent',M::quiescent(),false);run();eq('orphan-no-writes',count($wpdb->writes),0);$GLOBALS['fail_clear']=false;eq('retry-disable',code(M::configure($wpdb,false)),true);eq('quiescent',M::quiescent(),true);
    reset_fixture();enable();run();$GLOBALS['options'][M::LAST]['utc']='2020-01-01 00:00:00';eq('stale-attention',M::report()['state'],'attention');$GLOBALS['options'][M::LAST]['privacy']=999;eq('bad-report-not-exposed',M::report()['last'],null);M::deactivate();eq('deactivated-disarmed',M::enabled(),false);eq('deactivated-unscheduled',$GLOBALS['next'],false);eq('deactivated-no-data-writes',count($wpdb->writes),6);
    echo "EXPIRY: $count checks, $failed failed\n";exit($failed?1:0);
}
