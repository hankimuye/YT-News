<?php
namespace YTNews;
if (!defined('ABSPATH')) { exit; }

require_once __DIR__ . '/class-newsletter-languages.php';

/** Local consent domain exercised only with explicitly synthetic records; no delivery authority. */
final class LocalConsent {
    const STATE='yt_news_local_consent_schema';
    const TTL=172800;
    const COOLDOWN=900;
    const DAILY=3;
    const HOLD_REASONS=['objection','complaint','provider_hold','uncertain'];
    private $db; private Subscribers $sub; private PurposeImport $purpose;
    private string $table; private string $people; private string $members; private string $lists; private string $purposes;
    public function __construct($db, Subscribers $sub, PurposeImport $purpose) {
        $this->db=$db;$this->sub=$sub;$this->purpose=$purpose;
        $this->table=$db->prefix.'yt_news_local_consent';$this->people=$db->prefix.'yt_news_subscribers';
        $this->members=$db->prefix.'yt_news_memberships';$this->lists=$db->prefix.'yt_news_lists';$this->purposes=$db->prefix.'yt_news_purposes';
    }
    private function error(string $code): \WP_Error {return new \WP_Error($code,__('Local consent operation not completed.','yt-news'));}
    private static function name_ok(string $name): bool {return strlen($name)<=64&&preg_match('/^[A-Za-z0-9_]+$/D',$name)===1;}
    private static function meta($db,string $t) {return $db->get_row($db->prepare('SELECT ENGINE,TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$t),ARRAY_A);}
    private static function schema_ok($db,string $t): bool {
        if(!self::name_ok($t)){return false;}$m=self::meta($db,$t);
        if(!is_array($m)||strcasecmp((string)$m['ENGINE'],'InnoDB')!==0||$m['TABLE_COLLATION']!=='utf8mb4_bin'){return false;}
        $cols=$db->get_results('SHOW COLUMNS FROM `'.$t.'`',ARRAY_A);
        $big='/^bigint(?:\(\d+\))? unsigned$/';$integer='/^int(?:\(\d+\))? unsigned$/';
        $expected=['id'=>$big,'subscriber_id'=>'/^char\(36\)$/','list_id'=>$big,'version'=>$integer,'kind'=>'/^varchar\(16\)$/','state'=>'/^varchar\(16\)$/','source'=>'/^varchar\(16\)$/','generation'=>$big,'ref_id'=>$big,'actor_id'=>$big,'digest'=>'/^char\(64\)$/','created_at'=>'/^datetime$/','expires_at'=>'/^datetime$/'];
        if(!is_array($cols)||count($cols)!==count($expected)){return false;}
        foreach($cols as $c){$f=$c['Field'];if(!isset($expected[$f])||!preg_match($expected[$f],(string)$c['Type'])||$c['Null']!==($f==='expires_at'?'YES':'NO')||($f==='id'&&stripos((string)$c['Extra'],'auto_increment')===false)){return false;}}
        $idx=$db->get_results('SHOW INDEX FROM `'.$t.'`',ARRAY_A);$keys=[];
        if(!is_array($idx)){return false;}
        foreach($idx as $i){if($i['Sub_part']===null){$keys[$i['Key_name']][(int)$i['Seq_in_index']]=[$i['Column_name'],(int)$i['Non_unique']];}}
        foreach($keys as &$key){ksort($key);$key=array_values($key);}unset($key);
        return ($keys['PRIMARY']??[])===[['id',0]]&&($keys['subscriber_scope']??[])===[['subscriber_id',1],['list_id',1],['id',1]]&&($keys['subscriber_time']??[])===[['subscriber_id',1],['created_at',1]];
    }
    /** null: never initialized; false: unexpected storage, privacy fails closed. */
    public static function privacy_table($db) {
        $t=$db->prefix.'yt_news_local_consent';if(!self::name_ok($t)){return false;}$p=$db->suppress_errors(true);
        try{$s=get_option(self::STATE,[]);if($s===[]){$m=self::meta($db,$t);return $m===null&&$db->last_error===''?null:false;}return is_array($s)&&($s['phase']??'')==='ready'&&($s['version']??0)===1&&self::schema_ok($db,$t)?$t:false;}
        finally{$db->suppress_errors($p);}
    }
    private function admin(): bool {return Access::can(Access::CONSENT);}
    public function readiness(): array {
        if(!$this->purpose->readiness()['ready']){return ['ready'=>false,'reason'=>'purpose_not_ready'];}
        $t=self::privacy_table($this->db);return ['ready'=>is_string($t),'reason'=>is_string($t)?'':($t===null?'uninitialized':'local_schema')];
    }
    private function allowed(): bool {return $this->admin()&&$this->readiness()['ready'];}
    private function save(string $phase): bool {$s=['phase'=>$phase,'version'=>$phase==='ready'?1:0];update_option(self::STATE,$s,false);return get_option(self::STATE,[])===$s;}
    public function initialize() {
        if(!Access::can(Access::SETUP)||!$this->admin()||!$this->purpose->readiness()['ready']||!self::name_ok($this->table)){return $this->error('not_ready');}
        $p=$this->db->suppress_errors(true);$lock='ytnews_local_'.substr(hash('sha256',DB_NAME.':'.$this->table),0,44);$locked=false;
        try{
            $locked=(string)$this->db->get_var($this->db->prepare('SELECT GET_LOCK(%s,0)',$lock))==='1';if(!$locked){return $this->error('local_lock');}
            $state=self::privacy_table($this->db);if(is_string($state)){return true;}
            if($state!==null||!$this->save('initializing')){return $this->error('local_schema');}
            $sql='CREATE TABLE `'.$this->table.'` (id bigint unsigned NOT NULL AUTO_INCREMENT,subscriber_id char(36) NOT NULL,list_id bigint unsigned NOT NULL,version int unsigned NOT NULL,kind varchar(16) NOT NULL,state varchar(16) NOT NULL,source varchar(16) NOT NULL,generation bigint unsigned NOT NULL,ref_id bigint unsigned NOT NULL,actor_id bigint unsigned NOT NULL,digest char(64) NOT NULL,created_at datetime NOT NULL,expires_at datetime NULL,PRIMARY KEY(id),KEY subscriber_scope(subscriber_id,list_id,id),KEY subscriber_time(subscriber_id,created_at)) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_bin';
            if($this->db->query($sql)===false||!self::schema_ok($this->db,$this->table)||$this->db->query('START TRANSACTION')===false){$this->save('blocked');return $this->error('local_schema');}
            try{$w=$this->append(wp_generate_uuid4(),0,0,'probe','recorded',0,0,'',gmdate('Y-m-d H:i:s'),null);}
            finally{$rolled=$this->db->query('ROLLBACK')!==false;}
            if($w<1||!$rolled||(string)$this->db->get_var('SELECT COUNT(*) FROM `'.$this->table.'`')!=='0'||$this->db->last_error!==''){$this->save('blocked');return $this->error('local_schema');}
            return $this->save('ready')?true:$this->error('local_schema');
        }finally{if($locked){$this->db->get_var($this->db->prepare('SELECT RELEASE_LOCK(%s)',$lock));}$this->db->suppress_errors($p);}
    }
    private function synthetic($r): bool {return is_array($r)&&str_ends_with(strtolower($r['email']),'.invalid')&&Subscribers::canonical($r['email'])===$r['email'];}
    private function append(string $id,int $list,int $version,string $kind,string $state,int $generation,int $ref,string $digest,string $at,?string $expires,?int $actor=null,?string $session=null): int {
        // A reconnected client must not replay part of a queued request in autocommit.
        if($session!==null){
            $sql='INSERT INTO %i (subscriber_id,list_id,version,kind,state,source,generation,ref_id,actor_id,digest,created_at,expires_at)
                  SELECT %s,%d,%d,%s,%s,%s,%d,%d,%d,%s,%s,'.($expires===null?'NULL':'%s').' WHERE '.Retirement::session_condition($session);
            $args=[$this->table,$id,$list,$version,$kind,$state,'fixture',$generation,$ref,$actor??get_current_user_id(),$digest,$at];
            if($expires!==null){$args[]=$expires;}
            return $this->db->query($this->db->prepare($sql,...$args))===1?(int)$this->db->insert_id:0;
        }
        $r=$this->db->insert($this->table,['subscriber_id'=>$id,'list_id'=>$list,'version'=>$version,'kind'=>$kind,'state'=>$state,'source'=>'fixture','generation'=>$generation,'ref_id'=>$ref,'actor_id'=>$actor??get_current_user_id(),'digest'=>$digest,'created_at'=>$at,'expires_at'=>$expires],['%s','%d','%d','%s','%s','%s','%d','%d','%d','%s','%s','%s']);
        return $r===1?(int)$this->db->insert_id:0;
    }
    private function max_event(string $id,int $list,string $kind): ?int {
        $r=$this->db->get_var($this->db->prepare('SELECT COALESCE(MAX(id),0) FROM `'.$this->table.'` WHERE subscriber_id=%s AND list_id=%d AND kind=%s AND source=%s',$id,$list,$kind,'fixture'));
        return $r===null||$this->db->last_error!==''?null:(int)$r;
    }
    private function generation(string $id,int $list): ?int {
        $a=$this->max_event($id,0,'withdraw_all');$b=$this->max_event($id,$list,'withdraw');$h=$this->max_event($id,0,'hold');
        return $a===null||$b===null||$h===null?null:max($a,$b,$h);
    }
    /** A hard fixture hold is permanent in this increment, even if a stale scope has a grant. */
    private function hold_record(string $id) {
        $r=$this->db->get_row($this->db->prepare('SELECT id,state FROM `'.$this->table.'` WHERE subscriber_id=%s AND list_id=0 AND kind=%s AND source=%s ORDER BY id DESC LIMIT 1',$id,'hold','fixture'),ARRAY_A);
        if($this->db->last_error!==''||($r!==null&&(!is_array($r)||!in_array($r['state'],self::HOLD_REASONS,true)))){return $this->error('local_read');}
        return $r;
    }
    private function scope(string $id,int $list,int $version): bool {
        $l=$this->db->get_row($this->db->prepare('SELECT status,purpose_version FROM `'.$this->lists.'` WHERE id=%d FOR UPDATE',$list),ARRAY_A);
        if(!is_array($l)||$l['status']!=='active'||(int)$l['purpose_version']!==$version||$this->db->last_error!==''){return false;}
        $m=$this->db->get_row($this->db->prepare('SELECT status FROM `'.$this->members.'` WHERE subscriber_id=%s AND list_id=%d FOR UPDATE',$id,$list),ARRAY_A);
        if(!is_array($m)||$m['status']!=='pending'||$this->db->last_error!==''){return false;}
        return (string)$this->db->get_var($this->db->prepare('SELECT COUNT(*) FROM `'.$this->purposes.'` WHERE list_id=%d AND version=%d',$list,$version))==='1'&&$this->db->last_error==='';
    }
    private function grant(string $id,int $list,int $version,int $generation): ?bool {
        $n=$this->db->get_var($this->db->prepare('SELECT COUNT(*) FROM `'.$this->table.'` WHERE subscriber_id=%s AND list_id=%d AND version=%d AND kind=%s AND state=%s AND generation=%d AND source=%s',$id,$list,$version,'grant','recorded',$generation,'fixture'));
        if($n===null||$this->db->last_error!==''){return null;}
        if((int)$n>0){return true;}
        $legacy=$this->db->get_row($this->db->prepare('SELECT ref_id FROM `'.$this->table.'` WHERE subscriber_id=%s AND list_id=%d AND version=%d AND kind=%s AND state=%s AND generation=%d AND source=%s ORDER BY id DESC LIMIT 1',$id,$list,$version,'legacy_grant','reviewed',$generation,'fixture'),ARRAY_A);
        if($this->db->last_error!==''){return null;}if($legacy===null){return false;}
        $t=LegacyEvidence::privacy_table($this->db);if(!is_string($t)){return null;}
        $n=$this->db->get_var($this->db->prepare('SELECT COUNT(*) FROM `'.$t.'` WHERE id=%d AND subscriber_id=%s AND list_id=%d AND version=%d',(int)$legacy['ref_id'],$id,$list,$version));
        return $n===null||$this->db->last_error!==''||(int)$n!==1?null:true;
    }
    /**
     * Create a reader for just one audience sweep inside its repeatable-read
     * transaction. Only the verified table name is reused. Authorization,
     * each event history and the linked evidence row are always read afresh.
     */
    public function campaignFixtureReader(string $campaign,?RehearsalWorker $worker=null): \Closure {
        $legacyTable=null;
        return function(string $id,int $list,int $version)use($campaign,$worker,&$legacyTable): ?array {
            if(!is_ssl()||!Subscribers::valid_id($id)||$list<1||$version<1){return null;}
            $authorized=$worker===null ? Access::can(Access::PREPARE)
                : Campaigns::validId($campaign)&&$worker->permits($campaign);
            if(!$authorized){return null;}
            // Include all relevant event identity/state changes in the fence, even
            // if a withdrawal leaves the final eligible count unchanged.
            // Use the verified subscriber index even while statistics lag a bulk import.
            $rows=$this->db->get_results($this->db->prepare(
                'SELECT id,list_id,version,kind,state,source,generation,ref_id,actor_id,digest,created_at,expires_at FROM %i FORCE INDEX (subscriber_scope) WHERE subscriber_id=%s AND list_id IN (0,%d) AND BINARY kind<>\'notice\' ORDER BY id LIMIT 201',
                $this->table,$id,$list),ARRAY_A);
            if(!is_array($rows)||$this->db->last_error!==''){return null;}
            $readLegacy=function(int $ref)use($id,$list,$version,&$legacyTable): ?array {
                $legacyTable ??= LegacyEvidence::privacy_table($this->db);
                if(!is_string($legacyTable)||$legacyTable!==$this->db->prefix.'yt_news_legacy_fixture'){return null;}
                $e=$this->db->get_row($this->db->prepare('SELECT id,source,evidence_ref,verified_at,reviewed_at,reviewer_id FROM %i WHERE id=%d AND subscriber_id=%s AND list_id=%d AND version=%d',
                    $legacyTable,$ref,$id,$list,$version),ARRAY_A);
                return is_array($e)&&$this->db->last_error===''?$e:null;
            };
            return self::campaignProof($id,$list,$version,$rows,$readLegacy,gmdate('Y-m-d H:i:s'));
        };
    }
    public function campaignFixtureEvidence(string $id,int $list,int $version,string $campaign='',?RehearsalWorker $worker=null): ?array {
        return ($this->campaignFixtureReader($campaign,$worker))($id,$list,$version);
    }
    /** wpdb normally returns integers as decimal strings. Never truncate an ID or coerce a corrupt value. */
    private static function campaignNumber($n): ?int {
        if((!is_int($n)&&!is_string($n))||(string)(int)$n!==(string)$n||(int)$n<0){return null;}
        return (int)$n;
    }
    /** Derive both eligibility and its proof from the same strictly compared rows. */
    private static function campaignProof(string $id,int $list,int $version,array $rows,callable $readLegacy,string $now): ?array {
        if(count($rows)>200){return null;}
        $events=[];$lastId=0;$lastTime='1970-01-01 00:00:00';
        foreach($rows as $r){
            if(!is_array($r)||($r['source']??null)!=='fixture'||!is_string($r['kind']??null)||!is_string($r['state']??null)
                ||!is_string($r['digest']??null)||!array_key_exists('expires_at',$r)){return null;}
            foreach(['id','list_id','version','generation','ref_id','actor_id'] as $key){
                $r[$key]=self::campaignNumber($r[$key]??null);if($r[$key]===null){return null;}
            }
            $at=$r['created_at']??null;
            if($r['id']<=$lastId||!is_string($at)||$at<$lastTime||$at>$now
                ||!self::intent_unexpired($at,'1969-12-31 23:59:59')){return null;}
            if($r['kind']!=='intent'&&($r['digest']!==''||$r['expires_at']!==null)){return null;}
            $events[]=$r;$lastId=$r['id'];$lastTime=$at;
        }
        $global=0;$g=0;$held=false;$purpose=0;$grant=null;$legacy=[];
        foreach($events as $i=>$r){
            $kind=$r['kind'];$state=$r['state'];$scope=$r['list_id'];$v=$r['version'];
            // Global actions were recorded against global history only.
            if($r['generation']!==($scope===0?$global:$g)){return null;}
            if($kind==='withdraw'||$kind==='withdraw_all'||$kind==='hold'){
                if($scope!==($kind==='withdraw'?$list:0)||$v!==0||$r['ref_id']!==0){return null;}
                if($kind==='hold'){
                    if($held||$r['actor_id']===0||!in_array($state,self::HOLD_REASONS,true)){return null;}
                    $held=true;
                }elseif($state!=='recorded'){return null;}
                $g=$r['id'];if($scope===0){$global=$g;}
                $grant=null;continue;
            }
            if($held||$scope!==$list||$v<1||$v<$purpose||$v>$version||($grant!==null&&$grant['version']===$v)){return null;}
            $purpose=$v;
            // Writers serialize on the subscriber. An assertion and its intent are
            // adjacent here. Any intervening request or withdrawal revokes a pending intent.
            $prev=$events[$i-1]??null;$next=$events[$i+1]??null;
            if($kind==='assert'){
                if(!in_array($state,['recorded','visitor'],true)||$r['actor_id']===0||$r['ref_id']!==0||($next['kind']??null)!=='intent'){return null;}
            }elseif($kind==='intent'){
                if(($prev['kind']??null)!=='assert'||$r['ref_id']!==$prev['id']||$v!==$prev['version']||$r['actor_id']!==$prev['actor_id']
                    ||$r['created_at']!==$prev['created_at']||!self::intent_unexpired($r['expires_at'],$r['created_at'])){return null;}
                if($state==='pending'){
                    if($next!==null||!preg_match('/^[a-f0-9]{64}$/D',$r['digest'])){return null;}
                }elseif($r['digest']!==''||!in_array($state,['consumed','revoked','expired'],true)
                    ||($state==='expired'&&$r['expires_at']>$now)||($state==='consumed'&&($next['kind']??null)!=='grant')){return null;}
            }elseif($kind==='grant'){
                if($state!=='recorded'||($prev['kind']??null)!=='intent'||$prev['state']!=='consumed'||$r['ref_id']!==$prev['id']
                    ||$v!==$prev['version']||$r['created_at']>=$prev['expires_at']
                    ||$r['actor_id']!==($events[$i-2]['state']==='visitor'?0:$prev['actor_id'])){return null;}
                $grant=$r;
            }elseif($kind==='legacy_grant'){
                if($g!==0||$state!=='reviewed'||$r['ref_id']===0||$r['actor_id']===0){return null;}
                $grant=$r;
            }else{return null;}
        }
        $eligible=!$held&&$grant!==null&&$grant['version']===$version;
        if($eligible&&$grant['kind']==='legacy_grant'){
            $e=$readLegacy($grant['ref_id']);
            if(!is_array($e)||self::campaignNumber($e['id']??null)!==$grant['ref_id']||self::campaignNumber($e['reviewer_id']??null)!==$grant['actor_id']
                ||($e['reviewed_at']??null)!==$grant['created_at']||!is_string($e['source']??null)||!is_string($e['evidence_ref']??null)
                ||!is_string($e['verified_at']??null)||$e['verified_at']>$e['reviewed_at']
                ||!LegacyEvidence::valid($e['source'],$e['evidence_ref'],$e['verified_at'])){return null;}
            $legacy[]=$e;
        }
        // Keep proof contents private and bind the versioned event history.
        try{$proof=hash('sha256',json_encode([$id,$list,$version,$g,$rows,$legacy],JSON_THROW_ON_ERROR));}catch(\Throwable $e){return null;}
        return ['eligible'=>$eligible,'generation'=>$g,'proof'=>$proof];
    }
    public function initialize_legacy() {
        return $this->allowed()?LegacyEvidence::initialize($this->db):$this->error('not_ready');
    }
    public function initialize_budget() {
        return $this->allowed()?(new RequestBudget($this->db))->initialize():$this->error('not_ready');
    }
    /** Reviewed historical verification fixture; an import may NEVER lift a withdrawal. */
    public function admit_legacy(string $id,int $list,int $version,string $source,string $ref,string $verified,bool $attested) {
        if(!$this->allowed()||!Subscribers::valid_id($id)||$list<1||$version<1){return $this->error('not_ready');}
        if(!$attested||!LegacyEvidence::valid($source,$ref,$verified)){return $this->error('legacy_invalid');}
        $t=LegacyEvidence::privacy_table($this->db);if(!is_string($t)){return $this->error('legacy_storage');}
        $p=$this->db->suppress_errors(true);$started=false;$done=false;
        try{
            if($this->db->query('START TRANSACTION')===false){return $this->error('local_write');}$started=true;
            $person=$this->db->get_row($this->db->prepare('SELECT email,status FROM `'.$this->people.'` WHERE id=%s FOR UPDATE',$id),ARRAY_A);
            if(!$this->synthetic($person)||$this->db->last_error!==''||$person['status']!=='unverified'||!$this->scope($id,$list,$version)){return $this->error('local_scope');}
            $g=$this->generation($id,$list);if($g===null){return $this->error('local_read');}
            if($g!==0){return $this->error('legacy_withdrawn');}
            $existing=$this->db->get_row($this->db->prepare('SELECT id,source,evidence_ref,verified_at FROM `'.$t.'` WHERE subscriber_id=%s AND list_id=%d AND version=%d FOR UPDATE',$id,$list,$version),ARRAY_A);
            if($this->db->last_error!==''){return $this->error('local_read');}
            if(is_array($existing)){
                if($existing['source']!==$source||$existing['evidence_ref']!==$ref||$existing['verified_at']!==$verified){return $this->error('legacy_conflict');}
                $n=$this->db->get_var($this->db->prepare('SELECT COUNT(*) FROM `'.$this->table.'` WHERE subscriber_id=%s AND list_id=%d AND version=%d AND kind=%s AND state=%s AND source=%s AND generation=0 AND ref_id=%d',$id,$list,$version,'legacy_grant','reviewed','fixture',(int)$existing['id']));
                if((string)$n!=='1'||$this->db->last_error!==''){return $this->error('local_read');}
            }else{
                $granted=$this->grant($id,$list,$version,0);if($granted===null){return $this->error('local_read');}if($granted){return $this->error('legacy_conflict');}
                $now=gmdate('Y-m-d H:i:s');
                if($this->db->insert($t,['subscriber_id'=>$id,'list_id'=>$list,'version'=>$version,'source'=>$source,'evidence_ref'=>$ref,'verified_at'=>$verified,'reviewed_at'=>$now,'reviewer_id'=>get_current_user_id()],['%s','%d','%d','%s','%s','%s','%s','%d'])!==1){return $this->error('local_write');}
                $ref_id=(int)$this->db->insert_id;
                if($ref_id<1||$this->append($id,$list,$version,'legacy_grant','reviewed',0,$ref_id,'',$now,null)<1||!$this->revoke($id,$list)){return $this->error('local_write');}
            }
            $done=$this->db->query('COMMIT')!==false;return $done?['state'=>'legacy_reviewed']:$this->error('local_uncertain');
        }finally{if($started&&!$done){$this->db->query('ROLLBACK');}$this->db->suppress_errors($p);}
    }
    public function inspect(string $id) {
        if(!$this->allowed()||!Subscribers::valid_id($id)){return $this->error('not_ready');}
        $p=$this->db->suppress_errors(true);
        try{
            $person=$this->db->get_row($this->db->prepare('SELECT email,status FROM `'.$this->people.'` WHERE id=%s',$id),ARRAY_A);
            if(!$this->synthetic($person)||$this->db->last_error!==''){return $this->error('local_ineligible');}
            $options=$this->db->get_results($this->db->prepare('SELECT l.id,l.title,l.purpose_version,p.notice,l.status AS list_status,m.status AS association FROM `'.$this->members.'` m JOIN `'.$this->lists.'` l ON l.id=m.list_id LEFT JOIN `'.$this->purposes.'` p ON p.list_id=l.id AND p.version=l.purpose_version WHERE m.subscriber_id=%s ORDER BY l.id DESC LIMIT 100',$id),ARRAY_A);
            if(!is_array($options)||$this->db->last_error!==''){return $this->error('local_read');}
            $global=$this->max_event($id,0,'withdraw_all');if($global===null){return $this->error('local_read');}
            $hold=$this->hold_record($id);if(is_wp_error($hold)){return $hold;}
            foreach($options as &$l){
                $g=$this->generation($id,(int)$l['id']);if($g===null){return $this->error('local_read');}
                $grant=$this->grant($id,(int)$l['id'],(int)$l['purpose_version'],$g);if($grant===null){return $this->error('local_read');}
                $l['generation']=$g;$l['available']=$hold===null&&$person['status']==='unverified'&&$l['list_status']==='active'&&$l['association']==='pending'&&$l['notice']!==null&&(int)$l['purpose_version']>0;
                $l['fixture_granted']=$grant&&$l['available'];
            }unset($l);
            $history=$this->db->get_results($this->db->prepare('SELECT id,list_id,version,kind,state,source,generation,ref_id,created_at,expires_at FROM `'.$this->table.'` WHERE subscriber_id=%s ORDER BY id DESC LIMIT 100',$id),ARRAY_A);
            if(!is_array($history)||$this->db->last_error!==''){return $this->error('local_read');}
            $legacy_table=LegacyEvidence::privacy_table($this->db);$legacy_records=[];
            if(is_string($legacy_table)){
                $legacy_records=$this->db->get_results($this->db->prepare('SELECT list_id,version,source,evidence_ref,verified_at,reviewed_at FROM `'.$legacy_table.'` WHERE subscriber_id=%s ORDER BY id DESC LIMIT 100',$id),ARRAY_A);
                if(!is_array($legacy_records)||$this->db->last_error!==''){return $this->error('local_read');}
            }
            return ['email'=>$person['email'],'status'=>$person['status'],'choices'=>$options,'history'=>$history,'global'=>$global,'hold'=>$hold,'legacy_ready'=>is_string($legacy_table)?'ready':($legacy_table===null?'uninitialized':'blocked'),'legacy_records'=>$legacy_records,'budget_status'=>(new RequestBudget($this->db))->status()];
        }finally{$this->db->suppress_errors($p);}
    }
    private function revoke(string $id,int $list,?string $session=null): bool {
        $sql='UPDATE `'.$this->table.'` SET state=%s,digest=%s WHERE subscriber_id=%s AND kind=%s AND state=%s AND source=%s';
        $args=['revoked','',$id,'intent','pending','fixture'];
        if($list>0){$sql.=' AND list_id=%d';$args[]=$list;}
        if($session!==null){$sql.=' AND '.Retirement::session_condition($session);}
        return $this->db->query($this->db->prepare($sql,...$args))!==false;
    }
    private function unsubscribe_key(): string {
        return UnsubscribeToken::key(DB_NAME.':'.$this->db->prefix.':'.home_url('/'));
    }
    /** Only an authorized administrator can issue a test link for a known synthetic association. */
    public function issue_unsubscribe(string $id,int $list) {
        if(!Access::can(Access::SETUP)||!$this->allowed()||!Subscribers::valid_id($id)||$list<1||is_multisite()||!is_ssl()||wp_parse_url(admin_url(),PHP_URL_SCHEME)!=='https'){return $this->error('not_ready');}
        $data=$this->inspect($id);
        if(is_wp_error($data)){return $data;}
        foreach($data['choices'] as $choice){
            if((int)$choice['id']!==$list){continue;}
            $token=UnsubscribeToken::seal($id,$list,$this->unsubscribe_key());
            return is_string($token)?['state'=>'unsubscribe_link','unsubscribe_token'=>$token]:$this->error('unsubscribe_unavailable');
        }
        return $this->error('local_scope');
    }
    /** Bearer authorization is limited to withdrawals of its synthetic subject. No admin bypass for any other action. */
    public function redeem_unsubscribe(string $token,string $scope) {
        if(is_multisite()||!is_ssl()||!in_array($scope,['list','all'],true)){return $this->error('unsubscribe_unavailable');}
        $claim=UnsubscribeToken::open($token,$this->unsubscribe_key());
        if($claim===false||!$this->readiness()['ready']){return $this->error('unsubscribe_unavailable');}
        return $this->perform_action($scope==='all'?'withdraw_all':'withdraw',$claim['id'],$scope==='all'?0:$claim['list'],0,true,'',0,'',true);
    }
    private function confirmation_key(): string {
        return ConfirmationToken::key(DB_NAME.':'.$this->db->prefix.':'.home_url('/'));
    }
    /** Explicit operator capture of a synthetic visitor intent. No automatic delivery. */
    public function issue_confirmation(string $id,int $list,int $version,bool $ack,bool $queue=false) {
        if(!Access::can(Access::SETUP)||!$this->allowed()||!$ack||is_multisite()||!is_ssl()||wp_parse_url(admin_url(),PHP_URL_SCHEME)!=='https'||!ConfirmationToken::available()){return $this->error('not_ready');}
        if($queue&&(!Access::can(Access::TEST)||Foundation::retired()||!RestoreGuard::open($this->db))){return $this->error('not_ready');}
        return $this->perform_action('request',$id,$list,$version,true,'',0,'',false,true,null,$queue);
    }

    /** A notification is operational history. Only the original intent can confer consent. */
    private function noticeBinding(string $id,int $list,int $version,int $generation,int $intent,int $actor,
        string $email,string $created,string $expires,string $review): string {
        return hash_hmac('sha256',serialize(['confirmation-rehearsal-v1',$id,$list,$version,$generation,
            $intent,$actor,$email,$created,$expires,$review,admin_url('admin-post.php?action=yt_news_fixture_confirmation')]),
            $this->confirmation_key());
    }

    /** Both the immediate download and queued simulation require the matching visitor assertion. */
    private function visitorIntent(string $id,int $list,int $version,int $intent,int $actor): ?array {
        $db=$this->db;
        return $db->get_row($db->prepare(
            "SELECT i.* FROM %i i INNER JOIN %i a ON a.id=i.ref_id AND a.subscriber_id=i.subscriber_id
             AND a.list_id=i.list_id AND a.version=i.version AND a.generation=i.generation AND a.actor_id=i.actor_id
             AND a.created_at=i.created_at AND a.source='fixture' AND a.kind='assert' AND a.state='visitor'
             WHERE i.id=%d AND i.subscriber_id=%s AND i.list_id=%d AND i.version=%d AND i.kind='intent'
             AND i.source='fixture' AND i.actor_id=%d AND i.ref_id<i.id FOR UPDATE",
            $this->table,$this->table,$intent,$id,$list,$version,$actor),ARRAY_A);
    }

    /** The caller locks the subscriber and job before this check. Null indicates a failed read. */
    public function noticeEligible(array $job,array $person): ?bool {
        $id=$job['subscriber_id'];$list=(int)$job['list_id'];$version=(int)$job['version'];
        $intent=(int)$job['ref_id'];$actor=(int)$job['actor_id'];$db=$this->db;
        if(!$this->synthetic($person)||$person['status']!=='unverified'
            ||$person['canonical_key']!==hash('sha256',$person['email'])
            ||$person['folded_key']!==hash('sha256',strtolower($person['email']))
            ||!self::intent_unexpired($job['expires_at'],gmdate('Y-m-d H:i:s'))){return false;}
        $generation=$this->generation($id,$list);
        $hold=$this->hold_record($id);
        if($generation===null||is_wp_error($hold)){return null;}
        if($hold!==null||$generation!==(int)$job['generation']){return false;}
        if(!$this->scope($id,$list,$version)){return $db->last_error===''?false:null;}
        $grant=$this->grant($id,$list,$version,$generation);
        if($grant!==false){return $grant===null?null:false;}
        $row=$this->visitorIntent($id,$list,$version,$intent,$actor);
        if($db->last_error!==''){return null;}
        if(!$row||$row['state']!=='pending'||(int)$row['generation']!==$generation
            ||$row['created_at']!==$job['created_at']||$row['expires_at']!==$job['expires_at']
            ||!CampaignAudiencePlan::hex($row['digest'])){return false;}
        $notice=$this->review_notice($list,$version,$intent,$row['digest']);
        if(is_wp_error($notice)){return $db->last_error===''?false:null;}
        return hash_equals($this->noticeBinding($id,$list,$version,$generation,$intent,$actor,
            $person['email'],$row['created_at'],$row['expires_at'],$notice['review']),$job['digest']);
    }
    /** Only a keyed commitment to the original mailbox and reviewed notice leaves the issuer. */
    private function captureBinding(string $email,string $token,string $issued,string $expires,array $notice): string {
        return hash_hmac('sha256',serialize(['yt-news-confirmation-capture-v1',get_current_user_id(),$email,
            hash('sha256',$token),$issued,$expires,$notice['review'],admin_url('admin-post.php?action=yt_news_fixture_confirmation')]),
            $this->confirmation_key());
    }

    /**
     * Read a pending visitor intent without redeeming it. The capture handler owns the site lock
     * and transaction through the budget commit. The public preview opens its own transaction,
     * so it cannot be used here.
     */
    public function captureSource(string $token,int $issued,string $binding): ?array {
        if(!is_ssl()||is_multisite()||!Access::can(Access::SETUP)||!Access::can(Access::TEST)
            ||!$this->allowed()||(new RequestBudget($this->db))->status()!=='ready'){return null;}
        $claim=ConfirmationToken::open($token,$this->confirmation_key());
        if(!$claim){return null;}
        ['id'=>$id,'list'=>$list,'version'=>$version,'intent'=>$intent,'raw'=>$raw]=$claim;
        $db=$this->db;
        $person=$db->get_row($db->prepare('SELECT email,status,canonical_key,folded_key FROM %i WHERE id=%s FOR UPDATE',
            $this->people,$id),ARRAY_A);
        if($db->last_error!==''||!$this->synthetic($person)||$person['status']!=='unverified'
            ||$person['canonical_key']!==hash('sha256',$person['email'])
            ||$person['folded_key']!==hash('sha256',strtolower($person['email']))){return null;}
        $generation=$this->generation($id,$list);
        if($generation===null||$this->hold_record($id)!==null||!$this->scope($id,$list,$version)
            ||$this->grant($id,$list,$version,$generation)!==false){return null;}

        $row=$this->visitorIntent($id,$list,$version,$intent,get_current_user_id());
        if($db->last_error!==''||!$row||$row['created_at']!==gmdate('Y-m-d H:i:s',$issued)
            ||self::pending_proof($row,$id,$list,$version,$generation,$raw,true,get_current_user_id(),false,gmdate('Y-m-d H:i:s'))!==''){return null;}
        $notice=$this->review_notice($list,$version,$intent,$row['digest']);
        if(is_wp_error($notice)||!self::intent_unexpired($row['expires_at'],gmdate('Y-m-d H:i:s'))
            ||!hash_equals($this->captureBinding($person['email'],$token,$row['created_at'],$row['expires_at'],$notice),$binding)){return null;}
        return ['email'=>$person['email'],'title'=>$notice['title'],'controller'=>$notice['controller'],
            'locale'=>$notice['locale'],'issued'=>$issued,'expires'=>$row['expires_at']];
    }
    /** Authentication of fixture-specific bearer, then the same locked confirmation path. */
    public function preview_confirmation(string $token) {
        return $this->visitor_confirmation($token,null);
    }
    public function redeem_confirmation(string $token,string $review='') {
        if(!preg_match('/^[a-f0-9]{64}$/D',$review)){return $this->error('local_token');}
        return $this->visitor_confirmation($token,$review);
    }
    private function visitor_confirmation(string $token,?string $review) {
        if(is_multisite()||!is_ssl()){return $this->error('local_token');}
        $claim=ConfirmationToken::open($token,$this->confirmation_key());
        if($claim===false||!$this->readiness()['ready']){return $this->error('local_token');}
        return $this->perform_action('confirm',$claim['id'],$claim['list'],$claim['version'],true,$claim['raw'],$claim['intent'],'',true,false,$review);
    }
    /** Called with the subscriber, list, membership and pending intent already locked. */
    private function review_notice(int $list,int $version,int $intent,string $digest) {
        $sql='SELECT l.title,p.controller,p.notice,p.locale FROM `'.$this->lists.'` l JOIN `'.$this->purposes.'` p ON p.list_id=l.id AND p.version=l.purpose_version WHERE l.id=%d AND l.purpose_version=%d AND l.status=%s FOR UPDATE';
        $row=$this->db->get_row($this->db->prepare($sql,$list,$version,'active'),ARRAY_A);
        if(!is_array($row)||$this->db->last_error!==''||!NewsletterLanguages::valid($row['locale']??null)){return $this->error('local_scope');}
        foreach(['title','controller','notice'] as $field){
            if(!is_string($row[$field]??null)||trim($row[$field])===''||preg_match('//u',$row[$field])!==1){return $this->error('local_scope');}
        }
        $view=['title'=>$row['title'],'controller'=>$row['controller'],'notice'=>$row['notice'],'locale'=>$row['locale'],'version'=>$version];
        $payload=json_encode(['review-v1',$list,$intent,$digest,$view]);
        if(!is_string($payload)){return $this->error('local_scope');}
        $view['review']=hash_hmac('sha256',$payload,$this->confirmation_key());
        return $view;
    }
    public function action(string $op,string $id,int $list,int $version,bool $ack=false,string $token='',int $intent=0,string $reason='') {
        if(!$this->allowed()){return $this->error('not_ready');}
        return $this->perform_action($op,$id,$list,$version,$ack,$token,$intent,$reason);
    }
    /** A pending request stops being usable at the UTC expiry boundary, even before housekeeping. */
    public static function intent_unexpired(mixed $expires,string $now): bool {
        $date=is_string($expires)&&preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D',$expires)?\DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$expires,new \DateTimeZone('UTC')):false;
        return $date!==false&&$date->format('Y-m-d H:i:s')===$expires&&$expires>$now;
    }
    /** Evaluate locked intent proof; SQL scope lookup and current generation are separate required guards. */
    private static function pending_proof($row,string $id,int $list,int $version,int $generation,string $raw,bool $visitor,int $actor,bool $granted,string $now): string {
        if(!is_array($row)||(!$visitor&&(int)($row['actor_id']??-1)!==$actor)||(int)($row['generation']??-1)!==$generation||$granted){return 'local_token';}
        if(($row['state']??'')==='expired'){return 'local_expired';}
        if(($row['state']??'')!=='pending'||!preg_match('/^[a-f0-9]{64}$/D',$raw)||!is_string($row['digest']??null)||!hash_equals($row['digest'],ConfirmationToken::digest($id,$list,$version,$generation,$raw,$visitor))){return 'local_token';}
        if(!self::intent_unexpired($row['expires_at']??null,$now)){return 'local_expired';}
        return '';
    }
    private function perform_action(string $op,string $id,int $list,int $version,bool $ack=false,string $token='',int $intent=0,string $reason='',bool $visitor=false,bool $visitor_request=false,?string $review=null,bool $queue=false) {
        if(!Subscribers::valid_id($id)||!in_array($op,['request','confirm','withdraw','withdraw_all','hold'],true)||(in_array($op,['withdraw_all','hold'],true)?$list!==0||$version!==0:$list<1)){return $this->error('not_ready');}
        if($op==='hold'&&(!$ack||!in_array($reason,self::HOLD_REASONS,true))){return $this->error('local_hold_reason');}
        $p=$this->db->suppress_errors(true);$started=false;$done=false;$budget=null;$session=null;
        $guard=$queue?new SuppressionKeys($this->db):null;
        try{
            // Keep a newly queued intent on one side of the backup checkpoint.
            if($guard&&!$guard->acquire()){return $this->error('local_write');}
            $preview=$visitor&&$op==='confirm'&&$review===null;
            if(!$preview&&in_array($op,['request','confirm'],true)){
                $budget=new RequestBudget($this->db);$admission=$budget->begin($visitor&&$op==='confirm');
                if(is_wp_error($admission)){return $admission;}
            }
            if($queue){
                $session=(string)$this->db->get_var('SELECT CONNECTION_ID()');
                if(!ctype_digit($session)||!Retirement::safe_table($this->db,$this->table)){return $this->error('local_write');}
            }
            if($this->db->query('START TRANSACTION')===false){return $this->error('local_write');}$started=true;
            // All local events and membership commands serialize on the same subscriber row.
            $person=$this->db->get_row($this->db->prepare('SELECT email,status FROM `'.$this->people.'` WHERE id=%s FOR UPDATE',$id),ARRAY_A);
            if(!$this->synthetic($person)||$this->db->last_error!==''){return $this->error('local_ineligible');}
            $now=gmdate('Y-m-d H:i:s');
            $g=$this->generation($id,$list);if($g===null){return $this->error('local_read');}
            $hold=$this->hold_record($id);if(is_wp_error($hold)){return $hold;}
            if($op==='hold'){
                if($hold!==null){
                    // Repeated identical commands are safe; never silently replace the recorded reason.
                    if($hold['state']!==$reason||$person['status']!=='suppressed'){return $this->error('local_hold_conflict');}
                }else{
                    // Do not retrospectively assign a reason to a pre-existing, unclassified block.
                    if(!in_array($person['status'],['unverified','review'],true)){return $this->error('local_hold_conflict');}
                    $test=ConsentTest::privacy_table($this->db);
                    if($test===false){return $this->error('local_write');}
                    if($this->db->update($this->people,['status'=>'suppressed','updated_at'=>$now],['id'=>$id,'status'=>$person['status']],['%s','%s'],['%s','%s'])!==1
                        ||$this->append($id,0,0,'hold',$reason,$g,0,'',$now,null)<1||!$this->revoke($id,0)){return $this->error('local_write');}
                    if(is_string($test)&&$this->db->query($this->db->prepare('UPDATE `'.$test.'` SET status=%s,token_digest=%s WHERE subscriber_id=%s AND status=%s','revoked',str_repeat('0',64),$id,'pending'))===false){return $this->error('local_write');}
                }
                $result=['state'=>'fixture_held'];
            }elseif($op==='withdraw'||$op==='withdraw_all'){
                if($list>0){
                    $m=$this->db->get_row($this->db->prepare('SELECT status FROM `'.$this->members.'` WHERE subscriber_id=%s AND list_id=%d FOR UPDATE',$id,$list),ARRAY_A);
                    if(!is_array($m)||$this->db->last_error!==''){return $this->error('local_scope');}
                }
                // A repeat with no newer intent/grant is idempotent.
                $last=$this->max_event($id,$list,$op);if($last===null){return $this->error('local_read');}
                $q='SELECT COUNT(*) FROM `'.$this->table.'` WHERE subscriber_id=%s AND id>%d AND kind IN (%s,%s,%s) AND source=%s';
                $a=[$id,$last,'intent','grant','legacy_grant','fixture'];if($list>0){$q.=' AND list_id=%d';$a[]=$list;}
                $n=$this->db->get_var($this->db->prepare($q,...$a));if($n===null||$this->db->last_error!==''){return $this->error('local_read');}
                if($last===0||(int)$n>0){if($this->append($id,$list,0,$op,'recorded',$g,0,'',$now,null,$visitor?0:null)<1||!$this->revoke($id,$list)){return $this->error('local_write');}}
                $result=['state'=>'withdrawn'];
            }else{
                if($hold!==null||$person['status']!=='unverified'||$version<1||!$this->scope($id,$list,$version)){return $this->error('local_scope');}
                $granted=$this->grant($id,$list,$version,$g);if($granted===null){return $this->error('local_read');}
                if($op==='request'){
                    if($granted){$result=['state'=>'already_granted'];}
                    else{
                        if(!$ack){return $this->error('local_agree');}
                        $global=$this->max_event($id,0,'withdraw_all');if($global===null){return $this->error('local_read');}
                        $cut=gmdate('Y-m-d H:i:s',time()-self::COOLDOWN);$day=gmdate('Y-m-d H:i:s',time()-86400);
                        $recent=$this->db->get_var($this->db->prepare('SELECT COUNT(*) FROM `'.$this->table.'` WHERE subscriber_id=%s AND list_id=%d AND kind=%s AND source=%s AND created_at>%s',$id,$list,'intent','fixture',$cut));
                        if($recent===null||$this->db->last_error!==''){return $this->error('local_read');}
                        $daily=$this->db->get_var($this->db->prepare('SELECT COUNT(*) FROM `'.$this->table.'` WHERE subscriber_id=%s AND kind=%s AND source=%s AND created_at>%s',$id,'intent','fixture',$day));
                        if($daily===null||$this->db->last_error!==''){return $this->error('local_read');}
                        if((int)$recent>0||(int)$daily>=self::DAILY){return $this->error('local_rate');}
                        $reservation=$budget->reserve($session);if(is_wp_error($reservation)){return $reservation;}
                        try{$raw=bin2hex(random_bytes(32));}catch(\Exception $e){return $this->error('local_write');}
                        // One UTC instant for the assertion, intent and its 48-hour lifetime.
                        $issued=time();$now=gmdate('Y-m-d H:i:s',$issued);
                        $assert=$this->append($id,$list,$version,'assert',$visitor_request?'visitor':'recorded',$g,0,'',$now,null,null,$session);
                        if($assert<1||!$this->revoke($id,$list,$session)){return $this->error('local_write');}
                        $expires=gmdate('Y-m-d H:i:s',$issued+self::TTL);
                        $digest=ConfirmationToken::digest($id,$list,$version,$g,$raw,$visitor_request);
                        $iid=$this->append($id,$list,$version,'intent','pending',$g,$assert,$digest,$now,$expires,null,$session);
                        if($iid<1){return $this->error('local_write');}
                        if($visitor_request){
                            $link=ConfirmationToken::seal($id,$list,$version,$iid,$raw,$this->confirmation_key());
                            if(!is_string($link)){return $this->error('local_write');}
                            $notice=$this->review_notice($list,$version,$iid,$digest);
                            if(is_wp_error($notice)){return $notice;}
                            if($queue){
                                // Validate the actual message once. Store neither message bytes nor a recoverable link.
                                $url=admin_url('admin-post.php?action=yt_news_fixture_confirmation').'#'.$link;
                                $source=$notice+['email'=>$person['email'],'issued'=>$issued,'expires'=>$expires];
                                if(ConfirmationMessage::build($source,$url,wp_generate_uuid4())===''){return $this->error('local_scope');}
                                $proof=$this->noticeBinding($id,$list,$version,$g,$iid,get_current_user_id(),
                                    $person['email'],$now,$expires,$notice['review']);
                                if($this->append($id,$list,$version,'notice','queued',$g,$iid,$proof,$now,$expires,null,$session)<1
                                    ||(string)$this->db->get_var('SELECT CONNECTION_ID()')!==$session){return $this->error('local_write');}
                            }
                            $result=['state'=>'confirmation_link','confirmation_token'=>$link,'intent'=>$iid,'expires'=>$expires,
                                'labels'=>['title'=>$notice['title'],'controller'=>$notice['controller']],
                                'issued'=>$issued,'binding'=>$this->captureBinding($person['email'],$link,$now,$expires,$notice)];
                            if($queue){$result['queued']=true;}
                        }else{$result=['state'=>'pending','token'=>$raw,'intent'=>$iid,'expires'=>$expires];}
                    }
                }else{
                    $row=$this->db->get_row($this->db->prepare('SELECT * FROM `'.$this->table.'` WHERE id=%d AND subscriber_id=%s AND list_id=%d AND version=%d AND kind=%s AND source=%s FOR UPDATE',$intent,$id,$list,$version,'intent','fixture'),ARRAY_A);
                    // Scope or intent locks can take the request past its expiry.
                    $now=gmdate('Y-m-d H:i:s');
                    $proof=self::pending_proof($this->db->last_error===''?$row:null,$id,$list,$version,$g,$token,$visitor,get_current_user_id(),$granted,$now);
                    if($proof!==''){return $this->error($proof);}
                    if($visitor){
                        $notice=$this->review_notice($list,$version,$intent,$row['digest']);
                        if(is_wp_error($notice)){return $notice;}
                        // The final notice lock can also wait. Use its completion time for the grant.
                        $now=gmdate('Y-m-d H:i:s');
                        if($row['expires_at']<=$now){return $this->error('local_expired');}
                        // Preview exits through finally, releasing locks without consuming the request.
                        if($preview){return $notice;}
                        if(!hash_equals($notice['review'],$review)){return $this->error('local_scope');}
                    }
                    if($this->db->update($this->table,['state'=>'consumed','digest'=>''],['id'=>$intent,'state'=>'pending'],['%s','%s'],['%d','%s'])!==1||$this->append($id,$list,$version,'grant','recorded',$g,$intent,'',$now,null,$visitor?0:null)<1){return $this->error('local_write');}
                    $result=['state'=>'fixture_granted'];
                }
            }
            if($queue&&(!RestoreGuard::open($this->db)||(string)$this->db->get_var('SELECT CONNECTION_ID()')!==$session)){return $this->error('local_write');}
            $done=$this->db->query('COMMIT')!==false;
            if($queue&&(string)$this->db->get_var('SELECT CONNECTION_ID()')!==$session){return $this->error('local_uncertain');}
            return $done?$result:$this->error('local_uncertain');
        }finally{if($started&&!$done){$this->db->query('ROLLBACK');}if($budget!==null){$budget->release();}$guard?->release();$this->db->suppress_errors($p);}
    }
}
