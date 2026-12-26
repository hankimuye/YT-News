<?php
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/** Bounded, redacted checkpoint and explicitly offline synthetic fixture reset. */
final class Recovery
{
    const ROW_LIMIT=12000;
    const BATCH=100;
    public function __construct(private $db,private Foundation $foundation,private Subscribers $sub,private PurposeImport $purpose){}
    private function allowed(): bool {return Access::can(Access::SETUP)&&Access::can(Access::PRIVACY)&&Access::can(Access::ACTIVITY)&&!is_multisite();}
    private function error(string $code): \WP_Error {return new \WP_Error($code,__('Recovery or reset operation not confirmed.','yt-news'));}
    private function table_name(string $suffix): string {return $this->db->prefix.$suffix;}
    private function exists(string $table): ?bool {
        if(!preg_match('/^[A-Za-z0-9_]{1,64}$/D',$table)){return null;}
        $r=$this->db->get_var($this->db->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$table));
        if($this->db->last_error!==''){return null;}
        return $r===null?false:(strcasecmp((string)$r,'InnoDB')===0?true:null);
    }
    /** Fixed table and ordering allowlist. Reject partial initialization or unknown schema. */
    private function tables() {
        if(!$this->foundation->readiness()['ready']||!$this->sub->readiness()['ready']){return false;}
        $p=$this->purpose->readiness();
        $tables=[
            'yt_news_lists'=>['id',true],
            'yt_news_subscribers'=>['id',true],
            'yt_news_memberships'=>['subscriber_id,list_id',true],
            'yt_news_purposes'=>['list_id,version',$p['ready']?true:(get_option(PurposeImport::STATE,[])===[]?null:false)],
            'yt_news_consent_test'=>['subscriber_id,list_id,version',$this->optional(ConsentTest::privacy_table($this->db))],
            'yt_news_local_consent'=>['id',$this->optional(LocalConsent::privacy_table($this->db))],
            'yt_news_legacy_fixture'=>['id',$this->optional(LegacyEvidence::privacy_table($this->db))],
            'yt_news_request_budget'=>['bucket',$this->state((new RequestBudget($this->db))->status())],
            'yt_news_privacy_requests'=>['id',$this->optional(PrivacyRequests::privacy_table($this->db))],
            'yt_news_privacy_audit'=>['id',$this->state(AuditTrail::status($this->db))]
        ];
        $known=array_map(fn(string $suffix):string=>$this->table_name($suffix),array_keys($tables));
        $actual=$this->db->get_col($this->db->prepare('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME LIKE %s',$this->db->esc_like($this->db->prefix.'yt_news_').'%'));
        if(!is_array($actual)||$this->db->last_error!==''||array_diff($actual,$known)){return false;}
        foreach($tables as $suffix=>[$order,$ready]){
            $present=$this->exists($this->table_name($suffix));
            if($present===null||$ready===false||($ready===true&&!$present)||($ready===null&&$present)){return false;}
        }
        return $tables;
    }
    private function optional($table): ?bool {return $table===null?null:is_string($table);}
    private function state(string $status): ?bool {return $status==='ready'?true:($status==='uninitialized'?null:false);}
    /** Hash rows on the server in bounded batches; never return record payloads or individual digests. */
    private function snapshot(bool $lock=false) {
        $tables=$this->tables();if($tables===false){return $this->error('recovery_storage');}
        $site=RetentionHold::state($this->db);$subjects=RetentionHold::subjects($this->db);$markers=new SuppressionKeys($this->db);
        $key=$markers->status();$policy=RetentionPolicy::read($this->db);
        if($policy===null||$site['state']==='blocked'||$subjects['state']!=='ready'||$key==='blocked'){return $this->error('recovery_storage');}
        $h=hash_init('sha256',HASH_HMAC,wp_salt('auth'));
        // Bind to this site, schema options, hold state and private-key fingerprint metadata.
        hash_update($h,serialize(['ytnews-recovery-v1',get_current_blog_id(),$this->db->prefix,$site,$subjects,$key,$policy]));
        foreach([Foundation::STATE,Subscribers::STATE,PurposeImport::STATE,ConsentTest::STATE,LocalConsent::STATE,LegacyEvidence::STATE,RequestBudget::STATE,PrivacyRequests::STATE,AuditTrail::STATE,SuppressionKeys::STATE,VisitorContact::OPTION,ExpiryMaintenance::OPTION,ExpiryMaintenance::LAST,'yt_news_marker_review_v1'] as $option){
            hash_update($h,serialize([$option,get_option($option,[])]));
        }
        $counts=[];$fixture_only=true;$subjects_seen=[];
        foreach($tables as $suffix=>[$order,$ready]){
            hash_update($h,serialize([$suffix,$ready]));
            if($ready===null){$counts[$suffix]=null;continue;}
            $table=$this->table_name($suffix);
            $n=$this->db->get_var('SELECT COUNT(*) FROM `'.$table.'`');
            if($this->db->last_error!==''||$n===null||!preg_match('/^[0-9]+$/D',(string)$n)||(int)$n>self::ROW_LIMIT){return $this->error('recovery_limit');}
            $counts[$suffix]=(int)$n;
            // Include the final gap, even in an empty table or an exact multiple of the batch size.
            // Locking reads see a suppression committed after the consistent snapshot began.
            for($offset=0;$offset<(int)$n||($lock&&$offset===(int)$n);$offset+=self::BATCH){
                // Order comes only from the fixed definitions above. No request-derived identifier.
                $rows=$this->db->get_results('SELECT * FROM `'.$table.'` ORDER BY '.$order.' LIMIT '.self::BATCH.' OFFSET '.$offset.($lock?' FOR UPDATE':''),ARRAY_A);
                if(!is_array($rows)||$this->db->last_error!==''||count($rows)!==min(self::BATCH,(int)$n-$offset)){return $this->error('recovery_storage');}
                foreach($rows as $row){
                    if($suffix==='yt_news_subscribers'&&($row['status']!=='unverified'||!str_ends_with(strtolower($row['email']),'.invalid')||Subscribers::canonical($row['email'])!==$row['email']||!hash_equals(hash('sha256',$row['email']),$row['canonical_key'])||!hash_equals(hash('sha256',strtolower($row['email'])),$row['folded_key']))){$fixture_only=false;}
                    if($suffix==='yt_news_subscribers'){$subjects_seen[$row['id']]=true;}
                    if(in_array($suffix,['yt_news_memberships','yt_news_consent_test','yt_news_local_consent','yt_news_legacy_fixture','yt_news_privacy_requests'],true)
                        &&!isset($subjects_seen[$row['subscriber_id']??''])){$fixture_only=false;}
                    if($suffix==='yt_news_local_consent'&&($row['kind']??'')==='hold'){$fixture_only=false;}
                    hash_update($h,serialize($row));
                }
            }
        }
        return ['format'=>'yt-news-recovery-v1','counts'=>$counts,'key_status'=>$key,'site_hold'=>$site['state'],'individual_holds'=>count($subjects['ids']),'fixture_reset_eligible'=>$fixture_only&&ExpiryMaintenance::quiescent()&&$site['state']==='inactive'&&!$subjects['ids']&&$tables['yt_news_privacy_audit'][1]===true,'checkpoint'=>hash_final($h)];
    }
    public function checkpoint() {
        if(!$this->allowed()){return $this->error('recovery_permission');}
        if(!ExpiryMaintenance::quiescent()){return $this->error('recovery_maintenance');}
        $p=$this->db->suppress_errors(true);$markers=new SuppressionKeys($this->db);$started=false;
        try{
            if(!$markers->acquire()){return $this->error('recovery_busy');}
            if($this->db->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ')===false||$this->db->query('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY')===false){return $this->error('recovery_storage');}$started=true;
            return $this->snapshot();
        }finally{if($started){$this->db->query('ROLLBACK');}$markers->release();$this->db->suppress_errors($p);}
    }
    /** wpdb may retry a query on a new connection. Never let a retry mutate outside our transaction. */
    private function session_id(): ?string {
        if($this->db->get_var('SELECT DATABASE()')!==DB_NAME||$this->db->last_error!==''){return null;}
        $id=(string)$this->db->get_var('SELECT CONNECTION_ID()');
        return $this->db->last_error===''&&preg_match('/^[1-9][0-9]{0,19}$/D',$id)?$id:null;
    }
    private function commit_session(string $id): bool {
        return $this->session_id()===$id&&$this->db->query('COMMIT')!==false&&$this->session_id()===$id;
    }
    /** CLI-only, explicit offline fixture reset. Never drop tables, forget suppression, or touch other plugins. */
    public function reset(string $checkpoint,bool $backup,bool $offline) {
        if(!Foundation::alpha()||!defined('WP_CLI')||!WP_CLI||!defined('YT_NEWS_ALLOW_TEST_RESET')||YT_NEWS_ALLOW_TEST_RESET!==true||!in_array(wp_get_environment_type(),['local','staging'],true)||!$this->allowed()||!$backup||!$offline||!preg_match('/^[a-f0-9]{64}$/D',$checkpoint)){return $this->error('reset_confirmation');}
        $p=$this->db->suppress_errors(true);$markers=new SuppressionKeys($this->db);$started=false;$done=false;
        try{
            $session=$this->session_id();
            if($session===null){return $this->error('recovery_storage');}
            if(!$markers->acquire()){return $this->error('recovery_busy');}
            if($this->db->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ')===false||$this->db->query('START TRANSACTION WITH CONSISTENT SNAPSHOT')===false){return $this->error('recovery_storage');}$started=true;
            $guard=Retirement::session_condition($session);
            $s=$this->snapshot(true);
            if(is_wp_error($s)){return $s;}
            if(!$s['fixture_reset_eligible']||!hash_equals($s['checkpoint'],$checkpoint)){return $this->error('reset_ineligible');}
            // Delete only these initialized fixture stores, dependent records first.
            // Retain audit, rate protection, schema options, hold options and external key.
            $remove=['yt_news_consent_test','yt_news_local_consent','yt_news_legacy_fixture','yt_news_privacy_requests','yt_news_memberships','yt_news_subscribers','yt_news_purposes','yt_news_lists'];
            $total=0;
            foreach($remove as $suffix){
                $n=$s['counts'][$suffix];
                if($n===null){continue;}
                $table=$this->table_name($suffix);
                // Do not execute against unexpected triggers or foreign-key cascades.
                $triggers=$this->db->get_var($this->db->prepare('SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND EVENT_OBJECT_TABLE=%s',$table));
                if($this->db->last_error!==''||(string)$triggers!=='0'){return $this->error('reset_ineligible');}
                $refs=$this->db->get_var($this->db->prepare('SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE (TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s AND REFERENCED_TABLE_NAME IS NOT NULL) OR (REFERENCED_TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_NAME=%s)',$table,$table));
                if($this->db->last_error!==''||(string)$refs!=='0'){return $this->error('reset_ineligible');}
                $changed=$this->db->query('DELETE FROM `'.$table.'` WHERE '.$guard);
                if($changed!==$n||$this->db->last_error!==''){return $this->error('reset_changed');}
                $remaining=$this->db->get_var('SELECT COUNT(*) FROM `'.$table.'`');
                if($this->db->last_error!==''||(string)$remaining!=='0'){return $this->error('reset_changed');}
                $total+=$changed;
            }
            if($total>0&&!AuditTrail::record_reset($this->db,$total,$session)){return $this->error('audit_unavailable');}
            $done=$this->commit_session($session);
            return $done?$total:$this->error('reset_uncertain');
        }finally{if($started&&!$done){$this->db->query('ROLLBACK');}$markers->release();$this->db->suppress_errors($p);}
    }
    /** Called only by Recovery inside its offline gate, marker lock, and SQL transaction. */
    private function apply_retirement(array $plan,array $inventory,string $session): ?int {
        $guard=Retirement::session_condition($session);
        $db=$this->db;
        if(!Foundation::alpha()||!defined('WP_CLI')||!WP_CLI||!defined('YT_NEWS_ALLOW_TEST_RETIREMENT')||YT_NEWS_ALLOW_TEST_RETIREMENT!==true||is_multisite()||!in_array(wp_get_environment_type(),['local','staging'],true)||!Access::can(Access::SETUP)||!Access::can(Access::PRIVACY)||!Access::can(Access::ACTIVITY)||!ExpiryMaintenance::quiescent()||Foundation::retired()){return null;}
        $current=Retirement::inventory($db,true);
        if($current!==$inventory||array_diff(array_keys($plan['table_rows']),Retirement::ROW_ORDER)||array_diff(Retirement::ROW_ORDER,array_keys($plan['table_rows']))){return null;}
        $expected_remove=array_values(array_diff(array_keys($inventory),[Foundation::STATE,SuppressionKeys::STATE]));
        if($plan['remove_options']!==$expected_remove){return null;}
        $total=0;
        foreach(Retirement::ROW_ORDER as $suffix){
            $n=$plan['table_rows'][$suffix];
            if($n===null){continue;}
            $table=$db->prefix.$suffix;
            if(!is_int($n)||$n<0||$n>Recovery::ROW_LIMIT||!Retirement::safe_table($db,$table)){return null;}
            if($db->query('DELETE FROM `'.$table.'` WHERE '.$guard)!==$n||$db->last_error!==''){return null;}
            if((string)$db->get_var('SELECT COUNT(*) FROM `'.$table.'`')!=='0'||$db->last_error!==''){return null;}
            $total+=$n;
        }
        foreach($expected_remove as $option){
            if(!in_array($option,Retirement::OPTIONS,true)){return null;}
            $changed=$db->query($db->prepare('DELETE FROM `'.$db->options.'` WHERE option_name=%s AND BINARY option_value=%s AND BINARY autoload=%s AND '.$guard,$option,$inventory[$option][0],$inventory[$option][1]));
            if($changed!==1||$db->last_error!==''){return null;}
        }
        $state=['schema'=>Foundation::SCHEMA,'phase'=>'retired','dispatch_inhibited'=>true,'reason'=>'synthetic_retirement'];
        $raw=serialize($state);
        $changed=$db->query($db->prepare('UPDATE `'.$db->options.'` SET option_value=%s,autoload=%s WHERE option_name=%s AND BINARY option_value=%s AND BINARY autoload=%s AND '.$guard,$raw,'no',Foundation::STATE,$inventory[Foundation::STATE][0],$inventory[Foundation::STATE][1]));
        if($changed!==1||$db->last_error!==''){return null;}
        $expected=array_intersect_key($inventory,array_flip([Foundation::STATE,SuppressionKeys::STATE]));
        $expected[Foundation::STATE]=[$raw,'no'];
        return Retirement::inventory($db,true)===$expected?$total:null;
    }
    /** Read-only plan or separately confirmed execution, available only to an offline CLI operator. */
    public function retirement(?string $confirmation=null,bool $backup=false,bool $offline=false,bool $retain_key=false) {
        if(!Foundation::alpha()||!defined('WP_CLI')||!WP_CLI||!in_array(wp_get_environment_type(),['local','staging'],true)||!$this->allowed()||Foundation::retired()||!ExpiryMaintenance::quiescent()){
            return $this->error('retirement_unavailable');
        }
        $execute=$confirmation!==null;
        if($execute&&(!defined('YT_NEWS_ALLOW_TEST_RETIREMENT')||YT_NEWS_ALLOW_TEST_RETIREMENT!==true||!$backup||!$offline||!$retain_key||!preg_match('/^[a-f0-9]{64}$/D',$confirmation))){
            return $this->error('retirement_confirmation');
        }
        $p=$this->db->suppress_errors(true);$markers=new SuppressionKeys($this->db);$started=false;$done=false;
        try{
            $session=$this->session_id();
            if($session===null){return $this->error('retirement_storage');}
            if(!$markers->acquire()){return $this->error('retirement_busy');}
            if($this->db->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ')===false||$this->db->query('START TRANSACTION WITH CONSISTENT SNAPSHOT'.($execute?'':', READ ONLY'))===false){return $this->error('retirement_storage');}
            $started=true;
            $inventory=Retirement::inventory($this->db,$execute);
            if($inventory===null){return $this->error('retirement_ineligible');}
            $s=$this->snapshot($execute);if(is_wp_error($s)){return $s;}
            $plan=Retirement::plan($this->db,$s,$inventory);
            if($plan===null){return $this->error('retirement_ineligible');}
            if($this->session_id()!==$session){return $this->error('retirement_storage');}
            if(!$execute){return $plan;}
            if(!hash_equals($plan['confirmation'],$confirmation)){return $this->error('retirement_changed');}
            $total=$this->apply_retirement($plan,$inventory,$session);
            if($total===null){return $this->error('retirement_storage');}
            $done=$this->commit_session($session);
            return $done?['removed_rows'=>$total,'retired'=>true,'private_key'=>$plan['private_key']]:$this->error('retirement_uncertain');
        }finally{
            if($started&&!$done){$this->db->query('ROLLBACK');}
            if($started&&$execute){Retirement::clear_cache();}
            $markers->release();$this->db->suppress_errors($p);
        }
    }
    public function register_cli(): void {
        if(!defined('WP_CLI')||!WP_CLI){return;}
        \WP_CLI::add_command('yt-news checkpoint',function ():void{
            $r=$this->checkpoint();if(is_wp_error($r)){\WP_CLI::error($r->get_error_code());}
            \WP_CLI::line(wp_json_encode($r,JSON_PRETTY_PRINT));
        });
        if(!Foundation::alpha()){return;}
        \WP_CLI::add_command('yt-news retirement-plan',function ():void{
            $r=$this->retirement();if(is_wp_error($r)){\WP_CLI::error($r->get_error_code());}
            \WP_CLI::line(wp_json_encode($r,JSON_PRETTY_PRINT));
        });
        \WP_CLI::add_command('yt-news retire-fixtures',function(array $args,array $assoc):void{
            if($args||!is_string($assoc['confirmation']??null)||($assoc['backup-confirmed']??'')!=='yes'||($assoc['offline-confirmed']??'')!=='yes'||($assoc['retain-key-confirmed']??'')!=='yes'){\WP_CLI::error('Separate retirement approval, plan, verified backup, offline isolation and protected key retention required.');}
            $r=$this->retirement($assoc['confirmation'],true,true,true);
            if(is_wp_error($r)){\WP_CLI::error($r->get_error_code());}
            \WP_CLI::line(wp_json_encode($r,JSON_PRETTY_PRINT));
        },['synopsis'=>'--confirmation=<hex> --backup-confirmed=<yes> --offline-confirmed=<yes> --retain-key-confirmed=<yes>']);
        \WP_CLI::add_command('yt-news reset-fixtures',function(array $args,array $assoc):void{
            if($args||!is_string($assoc['checkpoint']??null)||($assoc['backup-confirmed']??'')!=='yes'||($assoc['offline-confirmed']??'')!=='yes'){\WP_CLI::error('Explicit checkpoint, backup and offline confirmations required.');}
            $r=$this->reset($assoc['checkpoint'],true,true);
            if(is_wp_error($r)){\WP_CLI::error($r->get_error_code());}
            \WP_CLI::success('Fixture rows removed: '.$r);
        },['synopsis'=>'--checkpoint=<hex> --backup-confirmed=<yes> --offline-confirmed=<yes>']);
    }
}
