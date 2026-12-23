<?php
namespace YTNews;
if (!defined('ABSPATH')) { exit; }

/** Administrators attest to identity checks performed outside YT News. No public request endpoint. */
final class PrivacyRequests {
    const STATE='yt_news_privacy_request_schema';
    const WINDOW=86400;
    private string $table;private string $people;
    public function __construct(private $db,private Subscribers $sub){$this->table=$db->prefix.'yt_news_privacy_requests';$this->people=$db->prefix.'yt_news_subscribers';}
    private function error(string $code): \WP_Error {return new \WP_Error($code,__('Privacy request operation not completed.','yt-news'));}
    private static function name_ok(string $name): bool {return strlen($name)<=64&&preg_match('/^[A-Za-z0-9_]+$/D',$name)===1;}
    private static function meta($db,string $t){return $db->get_row($db->prepare('SELECT ENGINE,TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$t),ARRAY_A);}
    private static function schema_ok($db,string $t): bool {
        $m=self::meta($db,$t);if(!is_array($m)||strcasecmp((string)$m['ENGINE'],'InnoDB')!==0||$m['TABLE_COLLATION']!=='utf8mb4_bin'){return false;}
        $big='/^bigint(?:\(\d+\))? unsigned$/';$expected=['id'=>'/^char\(36\)$/','subscriber_id'=>'/^char\(36\)$/','subject_key'=>'/^char\(64\)$/','kind'=>'/^varchar\(16\)$/','status'=>'/^varchar\(16\)$/','owner_id'=>$big,'created_at'=>'/^datetime$/','verified_at'=>'/^datetime$/','expires_at'=>'/^datetime$/','closed_at'=>'/^datetime$/'];
        $cols=$db->get_results('SHOW COLUMNS FROM `'.$t.'`',ARRAY_A);if(!is_array($cols)||count($cols)!==count($expected)){return false;}
        foreach($cols as $c){$f=$c['Field'];if(!isset($expected[$f])||!preg_match($expected[$f],$c['Type'])||$c['Null']!==(in_array($f,['verified_at','closed_at'],true)?'YES':'NO')){return false;}}
        $idx=$db->get_results('SHOW INDEX FROM `'.$t.'`',ARRAY_A);$keys=[];if(!is_array($idx)||$db->last_error!==''){return false;}
        foreach($idx as $i){if($i['Sub_part']===null){$keys[$i['Key_name']][(int)$i['Seq_in_index']]=[$i['Column_name'],(int)$i['Non_unique']];}}foreach($keys as &$key){ksort($key);$key=array_values($key);}unset($key);
        return ($keys['PRIMARY']??[])===[['id',0]]&&($keys['subject_time']??[])===[['subscriber_id',1],['created_at',1]];
    }
    public static function privacy_table($db){
        $t=$db->prefix.'yt_news_privacy_requests';if(!self::name_ok($t)){return false;}$p=$db->suppress_errors(true);
        try{$s=get_option(self::STATE,[]);if($s===[]){return self::meta($db,$t)===null&&$db->last_error===''?null:false;}
            return is_array($s)&&($s['phase']??'')==='ready'&&($s['version']??0)===1&&self::schema_ok($db,$t)?$t:false;
        }finally{$db->suppress_errors($p);}
    }
    private function allowed(): bool {return Access::can(Access::PRIVACY)&&$this->sub->readiness()['ready'];}
    public function status(): string {if(!$this->allowed()){return 'blocked';}$t=self::privacy_table($this->db);return is_string($t)?'ready':($t===null?'uninitialized':'blocked');}
    public function expired_risk_count(){return $this->allowed()?(new RequestBudget($this->db))->expired_risk_count():$this->error('request_storage');}
    private function expiry_allowed(): bool {return $this->allowed()||(ExpiryMaintenance::running()&&$this->sub->readiness()['ready']);}
    public function cleanup_expired_risk(){return $this->expiry_allowed()?(new RequestBudget($this->db))->cleanup_expired_risk():$this->error('request_storage');}
    /** Age-based review candidates only; age is not a deletion decision or evidence of necessity. */
    public function retention_review() {
        if(!$this->allowed()){return $this->error('request_storage');}
        $p=$this->db->suppress_errors(true);
        try{
            $policy=RetentionPolicy::read($this->db);
            if($policy===null){return $this->error('policy_storage');}
            $cut=RetentionPolicy::cutoffs($policy['values']);
            if($cut===null){return $this->error('policy_storage');}
            $out=['windows'=>$policy['values']];
            $queries=[
                'unverified'=>['SELECT COUNT(*) FROM `'.$this->people.'` WHERE status=%s AND LOWER(email) LIKE %s AND created_at<=%s AND updated_at<=%s','unverified','%.invalid',$cut['pending'],$cut['pending']],
                'blocks'=>['SELECT COUNT(*) FROM `'.$this->people.'` WHERE status IN (%s,%s) AND updated_at<=%s','suppressed','erased',$cut['suppression']]
            ];
            $t=self::privacy_table($this->db);
            if(is_string($t)){$queries['requests']=['SELECT COUNT(*) FROM `'.$t.'` WHERE status IN (%s,%s,%s) AND closed_at<=%s','expired','cancelled','consumed',$cut['privacy']];}
            else{$out['requests']=$t===null?0:null;}
            $local=LocalConsent::privacy_table($this->db);
            if(is_string($local)){$queries['ended']=['SELECT COUNT(*) FROM `'.$local.'` WHERE kind IN (%s,%s) AND state=%s AND source IN (%s,%s) AND created_at<=%s','withdraw','withdraw_all','recorded','fixture','double_opt_in',$cut['ended']];}
            else{$out['ended']=$local===null?0:null;}
            foreach($queries as $name=>$query){
                $sql=array_shift($query);$n=$this->db->get_var($this->db->prepare($sql,...$query));
                $out[$name]=$n!==null&&$this->db->last_error===''?(int)$n:null;
            }
            return $out;
        }finally{$this->db->suppress_errors($p);}
    }
    /** Count only expired, still-open requests. Never expose subscriber identifiers. */
    public function expired_count() {
        if($this->status()!=='ready'){return $this->error('request_storage');}
        $p=$this->db->suppress_errors(true);
        try{
            $count=$this->db->get_var($this->db->prepare('SELECT COUNT(*) FROM `'.$this->table.'` WHERE status IN (%s,%s) AND expires_at<=%s','pending','verified',gmdate('Y-m-d H:i:s')));
            return $count!==null&&$this->db->last_error===''?(int)$count:$this->error('request_storage');
        }finally{$this->db->suppress_errors($p);}
    }
    /** Bounded atomic update: expire authorization and clear identity reference; preserve request history. */
    public function close_expired() {
        if(!$this->expiry_allowed()){return $this->error('request_storage');}
        $table=self::privacy_table($this->db);
        if($table===null&&ExpiryMaintenance::running()){return 0;}
        if(!is_string($table)){return $this->error('request_storage');}
        $p=$this->db->suppress_errors(true);
        try{
            $now=gmdate('Y-m-d H:i:s');
            $changed=$this->db->query($this->db->prepare('UPDATE `'.$this->table.'` SET status=%s,closed_at=%s,subject_key=%s WHERE status IN (%s,%s) AND expires_at<=%s ORDER BY expires_at,id LIMIT 100','expired',$now,'','pending','verified',$now));
            return $changed!==false&&$this->db->last_error===''?(int)$changed:$this->error('request_uncertain');
        }finally{$this->db->suppress_errors($p);}
    }
    /** Expired consent authorizations, independent of privacy-request initialization. */
    public function expired_consent_count() {
        if(!$this->allowed()){return $this->error('request_storage');}
        $p=$this->db->suppress_errors(true);
        try{
            $test=ConsentTest::privacy_table($this->db);$local=LocalConsent::privacy_table($this->db);
            if($test===false||$local===false){return $this->error('request_storage');}
            $now=gmdate('Y-m-d H:i:s');$total=0;
            if(is_string($test)){
                $n=$this->db->get_var($this->db->prepare('SELECT COUNT(*) FROM `'.$test.'` WHERE status=%s AND expires_at<=%s','pending',$now));
                if($n===null||$this->db->last_error!==''){return $this->error('request_storage');}$total+=(int)$n;
            }
            if(is_string($local)){
                $n=$this->db->get_var($this->db->prepare(
                    "SELECT COUNT(*) FROM %i WHERE kind='intent' AND expires_at<=%s
                     AND ((source IN ('fixture','double_opt_in') AND state='pending') OR (source='double_opt_in' AND state='queued'))",
                    $local,$now));
                if($n===null||$this->db->last_error!==''){return $this->error('request_storage');}$total+=(int)$n;
            }
            return $total;
        }finally{$this->db->suppress_errors($p);}
    }
    /** Expire both rows together. Keep only the request receipt on the never-sent dispatch. */
    private function expireFormRequests(string $table,string $now,string $session,int $limit): ?int
    {
        if ($limit<1) { return 0; }
        $db=$this->db;
        $ids=$db->get_col($db->prepare(
            "SELECT id FROM %i WHERE kind='intent' AND source='double_opt_in' AND actor_id=0 AND state='queued'
             AND expires_at<=%s ORDER BY expires_at,id LIMIT %d FOR UPDATE",$table,$now,$limit
        ));
        if (!is_array($ids) || $db->last_error!=='' || count($ids)>$limit) { return null; }
        if (!$ids) { return 0; }
        $slots=implode(',',array_fill(0,count($ids),'%d'));
        $changed=$db->query($db->prepare(
            "UPDATE %i SET state='expired',digest=IF(kind='intent','',digest)
             WHERE source='double_opt_in' AND actor_id=0 AND state='queued'
               AND ((kind='intent' AND id IN ($slots)) OR (kind='dispatch' AND ref_id IN ($slots))) AND "
               .Retirement::session_condition($session),[$table,...$ids,...$ids]
        ));
        return $changed===2*count($ids) && $db->last_error==='' ? count($ids) : null;
    }
    /** Invalidate expired token digests, retaining timestamps, history and rate-limit accounting. */
    public function close_expired_consent() {
        if(!$this->expiry_allowed()){return $this->error('request_storage');}
        $p=$this->db->suppress_errors(true);$started=false;$done=false;
        try{
            $test=ConsentTest::privacy_table($this->db);$local=LocalConsent::privacy_table($this->db);
            if($test===false||$local===false){return $this->error('request_storage');}
            $session=(string)$this->db->get_var('SELECT CONNECTION_ID()');
            if(!ctype_digit($session)){return $this->error('request_storage');}
            if($this->db->query('START TRANSACTION')===false){return $this->error('request_storage');}$started=true;
            $now=gmdate('Y-m-d H:i:s');$total=0;
            if(is_string($test)){
                $n=$this->db->query($this->db->prepare('UPDATE `'.$test.'` SET status=%s,token_digest=%s WHERE status=%s AND expires_at<=%s ORDER BY expires_at,subscriber_id,list_id,version LIMIT 100','expired',str_repeat('0',64),'pending',$now));
                if($n===false||$this->db->last_error!==''){return $this->error('request_uncertain');}$total+=(int)$n;
            }
            if(is_string($local)){
                $n=$this->db->query($this->db->prepare('UPDATE `'.$local.'` SET state=%s,digest=%s WHERE kind=%s AND source IN (%s,%s) AND state=%s AND expires_at<=%s ORDER BY expires_at,id LIMIT 100','expired','','intent','fixture','double_opt_in','pending',$now));
                if($n===false||$this->db->last_error!==''){return $this->error('request_uncertain');}$total+=(int)$n;
                $forms=$this->expireFormRequests($local,$now,$session,100-(int)$n);
                if($forms===null){return $this->error('request_uncertain');}
                $total+=$forms;
                // Expired rehearsal work also needs cleanup when automatic rehearsals are off.
                // A notification consumes no additional consent authorization.
                $skipped=$this->db->query($this->db->prepare('UPDATE `'.$local.'` SET state=%s,digest=%s WHERE kind=%s AND source=%s AND state=%s AND expires_at<=%s ORDER BY expires_at,id LIMIT 100','skipped','','notice','fixture','queued',$now));
                if($skipped===false||$this->db->last_error!==''){return $this->error('request_uncertain');}
            }
            $done=(string)$this->db->get_var('SELECT CONNECTION_ID()')===$session && $this->db->query('COMMIT')!==false;
            return $done?$total:$this->error('request_uncertain');
        }finally{if($started&&!$done){$this->db->query('ROLLBACK');}$this->db->suppress_errors($p);}
    }
    private function save(string $phase): bool {$s=['phase'=>$phase,'version'=>$phase==='ready'?1:0];update_option(self::STATE,$s,false);return get_option(self::STATE,[])===$s;}
    public function initialize(){
        if(!Access::can(Access::SETUP)||!$this->allowed()||!self::name_ok($this->table)){return $this->error('request_storage');}
        $p=$this->db->suppress_errors(true);$lock='ytnews_privacy_'.substr(hash('sha256',DB_NAME.':'.$this->table),0,44);$locked=false;
        try{$locked=(string)$this->db->get_var($this->db->prepare('SELECT GET_LOCK(%s,0)',$lock))==='1';if(!$locked){return $this->error('request_storage');}
            $s=self::privacy_table($this->db);if(is_string($s)){return true;}if($s!==null||!$this->save('initializing')){return $this->error('request_storage');}
            $sql='CREATE TABLE `'.$this->table.'` (id char(36) NOT NULL,subscriber_id char(36) NOT NULL,subject_key char(64) NOT NULL,kind varchar(16) NOT NULL,status varchar(16) NOT NULL,owner_id bigint unsigned NOT NULL,created_at datetime NOT NULL,verified_at datetime NULL,expires_at datetime NOT NULL,closed_at datetime NULL,PRIMARY KEY(id),KEY subject_time(subscriber_id,created_at)) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_bin';
            if($this->db->query($sql)===false||!self::schema_ok($this->db,$this->table)||$this->db->query('START TRANSACTION')===false){$this->save('blocked');return $this->error('request_storage');}
            try{$ok=$this->insert(wp_generate_uuid4(),wp_generate_uuid4(),str_repeat('0',64),gmdate('Y-m-d H:i:s'));}finally{$rolled=$this->db->query('ROLLBACK')!==false;}
            if(!$ok||!$rolled||(string)$this->db->get_var('SELECT COUNT(*) FROM `'.$this->table.'`')!=='0'||$this->db->last_error!==''){$this->save('blocked');return $this->error('request_storage');}
            return $this->save('ready')?true:$this->error('request_storage');
        }finally{if($locked){$this->db->get_var($this->db->prepare('SELECT RELEASE_LOCK(%s)',$lock));}$this->db->suppress_errors($p);}
    }
    private function insert(string $id,string $subject,string $key,string $now,string $kind='export'): bool {
        return $this->db->insert($this->table,['id'=>$id,'subscriber_id'=>$subject,'subject_key'=>$key,'kind'=>$kind,'status'=>'pending','owner_id'=>get_current_user_id(),'created_at'=>$now,'verified_at'=>null,'expires_at'=>gmdate('Y-m-d H:i:s',time()+self::WINDOW),'closed_at'=>null],['%s','%s','%s','%s','%s','%d','%s','%s','%s','%s'])===1;
    }
    private function subject(string $id,bool $lock){
        return $this->db->get_row($this->db->prepare('SELECT email,status,canonical_key,folded_key FROM `'.$this->people.'` WHERE id=%s'.($lock?' FOR UPDATE':''),$id),ARRAY_A);
    }
    private function valid_subject($r): bool {
        return is_array($r)&&in_array($r['status'],['unverified','review','suppressed'],true)
            &&Subscribers::canonical($r['email'])===$r['email']
            &&hash_equals(hash('sha256',$r['email']),$r['canonical_key'])
            &&hash_equals(hash('sha256',strtolower($r['email'])),$r['folded_key']);
    }
    public function inspect(string $id){
        if(!$this->allowed()||!Subscribers::valid_id($id)){return $this->error('request_storage');}$p=$this->db->suppress_errors(true);
        try{$r=$this->subject($id,false);if(!$this->valid_subject($r)||$this->db->last_error!==''){return $this->error('request_subject');}
            $s=$this->status();$rows=[];if($s==='ready'){$rows=$this->db->get_results($this->db->prepare('SELECT id,kind,status,owner_id,created_at,verified_at,expires_at,closed_at FROM `'.$this->table.'` WHERE subscriber_id=%s ORDER BY created_at DESC,id DESC LIMIT 100',$id),ARRAY_A);if(!is_array($rows)||$this->db->last_error!==''){return $this->error('request_storage');}}
            return ['email'=>$r['email'],'status'=>$r['status'],'storage'=>$s,'rows'=>$rows];
        }finally{$this->db->suppress_errors($p);}
    }
    /** Lock subscriber first consistently with erasure/export. A request can only be used by its creating administrator. */
    public function action(string $op,string $subject,string $request='',bool $ack=false){
        $kind='export';
        if(in_array($op,['create_rectify','verify_rectify','cancel_rectify'],true)){$kind='rectify';$op=substr($op,0,-8);}
        elseif(in_array($op,['create_erase','verify_erase','cancel_erase'],true)){$kind='erase';$op=substr($op,0,-6);}
        if($this->status()!=='ready'||!Subscribers::valid_id($subject)||!in_array($op,['create','verify','cancel','consume'],true)||($op!=='create'&&!Subscribers::valid_id($request))){return $this->error('request_storage');}
        if($op==='verify'&&!$ack){return $this->error('request_verify');}
        $p=$this->db->suppress_errors(true);$started=false;$done=false;
        try{if($this->db->query('START TRANSACTION')===false){return $this->error('request_storage');}$started=true;
            $r=$this->subject($subject,true);if(!$this->valid_subject($r)||$this->db->last_error!==''){return $this->error('request_subject');}
            if($kind==='rectify'&&$op!=='cancel'&&$r['status']!=='unverified'){return $this->error('rectify_blocked');}
            if($kind==='erase'&&$op!=='cancel'&&$r['status']!=='suppressed'){return $this->error('erase_blocked');}
            $now=gmdate('Y-m-d H:i:s');$uid=get_current_user_id();
            if($op==='create'){
                $old=$this->db->get_row($this->db->prepare('SELECT id FROM `'.$this->table.'` WHERE subscriber_id=%s AND owner_id=%d AND kind=%s AND status IN (%s,%s) AND expires_at>%s ORDER BY created_at DESC LIMIT 1',$subject,$uid,$kind,'pending','verified',$now),ARRAY_A);
                if($this->db->last_error!==''){return $this->error('request_storage');}
                if($old===null){
                    $count=$this->db->get_var($this->db->prepare('SELECT COUNT(*) FROM `'.$this->table.'` WHERE subscriber_id=%s',$subject));
                    if($count===null||$this->db->last_error!==''||(int)$count>=100){return $this->error('request_limit');}
                    if(!$this->insert(wp_generate_uuid4(),$subject,$r['canonical_key'],$now,$kind)){return $this->error('request_storage');}
                }
                $result=['state'=>match($kind){'rectify'=>'rectify_created','erase'=>'erase_created',default=>'request_created'}];
            }else{
                $row=$this->db->get_row($this->db->prepare('SELECT * FROM `'.$this->table.'` WHERE id=%s AND subscriber_id=%s AND owner_id=%d AND kind=%s FOR UPDATE',$request,$subject,$uid,$kind),ARRAY_A);
                // A competing request may hold the row past its deadline.
                $now=gmdate('Y-m-d H:i:s');
                if(!is_array($row)||$this->db->last_error!==''||!hash_equals($r['canonical_key'],$row['subject_key'])||!in_array($row['status'],['pending','verified'],true)||$row['expires_at']<=$now){return $this->error('request_unavailable');}
                if($op==='verify'){
                    if($row['status']==='pending'&&$this->db->update($this->table,['status'=>'verified','verified_at'=>$now,'expires_at'=>gmdate('Y-m-d H:i:s',time()+self::WINDOW)],['id'=>$request,'status'=>'pending'],['%s','%s','%s'],['%s','%s'])!==1){return $this->error('request_storage');}
                    $result=['state'=>match($kind){'rectify'=>'rectify_verified','erase'=>'erase_verified',default=>'request_verified'}];
                }elseif($op==='cancel'){
                    if($this->db->update($this->table,['status'=>'cancelled','closed_at'=>$now,'subject_key'=>''],['id'=>$request,'status'=>$row['status']],['%s','%s','%s'],['%s','%s'])!==1){return $this->error('request_storage');}$result=['state'=>'request_cancelled'];
                }else{
                    if($kind!=='export'||$row['status']!=='verified'||$row['verified_at']===null||$row['verified_at']>$now){return $this->error('request_verify');}
                    if($this->db->update($this->table,['status'=>'consumed','closed_at'=>$now,'subject_key'=>''],['id'=>$request,'status'=>'verified'],['%s','%s','%s'],['%s','%s'])!==1){return $this->error('request_storage');}
                    $result=['state'=>'request_consumed','key'=>$r['canonical_key']];
                }
            }
            $done=$this->db->query('COMMIT')!==false;return $done?$result:$this->error('request_uncertain');
        }finally{if($started&&!$done){$this->db->query('ROLLBACK');}$this->db->suppress_errors($p);}
    }
    /** An address correction cannot turn a rehearsal record into an ordinary subscriber or vice versa. */
    public function rectify(string $subject,string $request,string $input,bool $ack) {
        if($this->status()!=='ready'||!Subscribers::valid_id($subject)||!Subscribers::valid_id($request)||!$ack){return $this->error('request_verify');}
        $email=Subscribers::canonical($input);
        if($email===false){return $this->error('rectify_address');}
        $fold=hash('sha256',strtolower($email));$exact=hash('sha256',$email);
        $p=$this->db->suppress_errors(true);$markers=new SuppressionKeys($this->db);$started=false;$done=false;
        try{
            $session=(string)$this->db->get_var('SELECT CONNECTION_ID()');
            if(!ctype_digit($session)||!$markers->acquire()){return $this->error('rectify_retry');}
            $guard=Retirement::session_condition($session);
            if($this->db->query('START TRANSACTION')===false){return $this->error('request_storage');}$started=true;
            $old=$this->subject($subject,true);
            if(!$this->valid_subject($old)||$this->db->last_error!==''||$old['status']!=='unverified'){return $this->error('rectify_blocked');}
            $test=Subscribers::isTestAddress($old['email']);
            if($test!==Subscribers::isTestAddress($email)){return $this->error('rectify_address');}
            $row=$this->db->get_row($this->db->prepare('SELECT * FROM `'.$this->table.'` WHERE id=%s AND subscriber_id=%s AND owner_id=%d AND kind=%s FOR UPDATE',$request,$subject,get_current_user_id(),'rectify'),ARRAY_A);
            $now=gmdate('Y-m-d H:i:s');
            if(!is_array($row)||$this->db->last_error!==''||!hash_equals($old['canonical_key'],$row['subject_key'])||$row['status']!=='verified'||$row['verified_at']===null||$row['verified_at']>$now||$row['expires_at']<=$now){return $this->error('request_unavailable');}
            $blocked=$markers->match($email);
            if($blocked===null){return $this->error('rectify_retry');}
            if($blocked){return $this->error('rectify_conflict');}
            // Reject duplicates, case variants, the original address, and legacy suppression tombstones.
            $found=$this->db->get_row($this->db->prepare('SELECT id FROM `'.$this->people.'` WHERE folded_key=%s OR canonical_key=%s LIMIT 1 FOR UPDATE',$fold,$exact),ARRAY_A);
            if($this->db->last_error!==''){return $this->error('rectify_retry');}
            if($found!==null){return $this->error('rectify_conflict');}
            // The suppressed original remains a subscriber record after correction.
            $count=$this->sub->subscriber_count();
            if($count===null){return $this->error('rectify_retry');}
            if($count>=Subscribers::MAX_SUBSCRIBERS){return $this->error('subscriber_limit');}
            $now=gmdate('Y-m-d H:i:s');
            if($row['expires_at']<=$now){return $this->error('request_unavailable');}
            $id=wp_generate_uuid4();
            if((string)$this->db->get_var('SELECT CONNECTION_ID()')!==$session
                ||!$markers->insert_unverified($id,$email,$now)
                ||$this->db->query($this->db->prepare('UPDATE %i SET status=%s,updated_at=%s WHERE id=%s AND status=%s AND '.$guard,
                    $this->people,'suppressed',$now,$subject,'unverified'))!==1
                ||$this->db->query($this->db->prepare('UPDATE %i SET status=%s,closed_at=%s,subject_key=%s WHERE id=%s AND status=%s AND '.$guard,
                    $this->table,'consumed',$now,'',$request,'verified'))!==1){return $this->error('rectify_retry');}
            // Cancel other open correction requests on the old identity; export requests remain scoped to old data.
            if($this->db->query($this->db->prepare('UPDATE %i SET status=%s,closed_at=%s,subject_key=%s WHERE subscriber_id=%s AND kind=%s AND status IN (%s,%s) AND '.$guard,
                $this->table,'cancelled',$now,'',$subject,'rectify','pending','verified'))===false){return $this->error('rectify_retry');}
            if(!AuditTrail::record($this->db,$test?'test_correction':'subscriber_correction',1,$session)){return $this->error('audit_unavailable');}
            $done=(string)$this->db->get_var('SELECT CONNECTION_ID()')===$session
                &&$this->db->query('COMMIT')!==false
                &&(string)$this->db->get_var('SELECT CONNECTION_ID()')===$session;
            return $done?['id'=>$id]:$this->error('request_uncertain');
        }finally{if($started&&!$done){$this->db->query('ROLLBACK');}$markers->release();$this->db->suppress_errors($p);}
    }

}
