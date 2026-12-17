<?php
namespace YTNews;
if (!defined('ABSPATH')) { exit; }

/** Synthetic-only consent exercise; never changes actual subscriber or association status. */
final class ConsentTest {
    const STATE='yt_news_consent_test_schema';
    const TTL=900;
    private $db; private Subscribers $sub; private PurposeImport $purpose;
    private string $table; private string $people; private string $members; private string $lists; private string $purposes;
    public function __construct($db, Subscribers $sub, PurposeImport $purpose) {
        $this->db=$db; $this->sub=$sub; $this->purpose=$purpose;
        $this->table=$db->prefix.'yt_news_consent_test'; $this->people=$db->prefix.'yt_news_subscribers';
        $this->members=$db->prefix.'yt_news_memberships'; $this->lists=$db->prefix.'yt_news_lists'; $this->purposes=$db->prefix.'yt_news_purposes';
    }
    private function error(string $code): \WP_Error { return new \WP_Error($code,__('Consent test not completed.','yt-news')); }
    private static function name_ok(string $name): bool { return strlen($name)<=64&&preg_match('/^[A-Za-z0-9_]+$/D',$name)===1; }
    private static function meta($db,string $table) {
        return $db->get_row($db->prepare('SELECT ENGINE,TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$table),ARRAY_A);
    }
    private static function schema_ok($db,string $table): bool {
        if(!self::name_ok($table)){return false;}
        $m=self::meta($db,$table);
        if(!is_array($m)||strcasecmp((string)$m['ENGINE'],'InnoDB')!==0||$m['TABLE_COLLATION']!=='utf8mb4_bin'){return false;}
        $cols=$db->get_results('SHOW COLUMNS FROM `'.$table.'`',ARRAY_A);
        $expected=['subscriber_id'=>'/^char\(36\)$/','list_id'=>'/^bigint(?:\(\d+\))? unsigned$/','version'=>'/^int(?:\(\d+\))? unsigned$/','user_id'=>'/^bigint(?:\(\d+\))? unsigned$/','token_digest'=>'/^char\(64\)$/','status'=>'/^varchar\(16\)$/','issued_at'=>'/^datetime$/','expires_at'=>'/^datetime$/','confirmed_at'=>'/^datetime$/'];
        if(!is_array($cols)||count($cols)!==count($expected)){return false;}
        foreach($cols as $c){$field=$c['Field'];if(!isset($expected[$field])||!preg_match($expected[$field],(string)$c['Type'])||$c['Null']!==($field==='confirmed_at'?'YES':'NO')){return false;}}
        $idx=$db->get_results('SHOW INDEX FROM `'.$table.'`',ARRAY_A);$pk=[];
        if(!is_array($idx)){return false;}
        foreach($idx as $i){if($i['Key_name']==='PRIMARY'&&(int)$i['Non_unique']===0&&$i['Sub_part']===null){$pk[(int)$i['Seq_in_index']]=$i['Column_name'];}}
        ksort($pk);return array_values($pk)===['subscriber_id','list_id','version'];
    }
    /** null means never initialized; false means unexpected storage, fail privacy operations closed. */
    public static function privacy_table($db) {
        $table=$db->prefix.'yt_news_consent_test';if(!self::name_ok($table)){return false;}
        $p=$db->suppress_errors(true);
        try {
            $s=get_option(self::STATE,[]);
            if($s===[]){$m=self::meta($db,$table);return $m===null&&$db->last_error===''?null:false;}
            return is_array($s)&&($s['phase']??'')==='ready'&&($s['version']??0)===1&&self::schema_ok($db,$table)?$table:false;
        } finally {$db->suppress_errors($p);}
    }
    public function readiness(): array {
        if(!$this->purpose->readiness()['ready']){return ['ready'=>false,'reason'=>'purpose_not_ready'];}
        $table=self::privacy_table($this->db);
        return ['ready'=>is_string($table),'reason'=>is_string($table)?'':($table===null?'uninitialized':'test_schema')];
    }
    private function admin(): bool {return current_user_can('manage_options')&&current_user_can(Foundation::CAP);}
    private function allowed(): bool {return $this->admin()&&$this->readiness()['ready'];}
    private function save(string $phase): bool {$s=['phase'=>$phase,'version'=>$phase==='ready'?1:0];update_option(self::STATE,$s,false);return get_option(self::STATE,[])===$s;}
    public function initialize() {
        if(!$this->admin()||!$this->purpose->readiness()['ready']||!self::name_ok($this->table)){return $this->error('not_ready');}
        $p=$this->db->suppress_errors(true);$lock='ytnews_test_'.substr(hash('sha256',DB_NAME.':'.$this->table),0,44);$locked=false;
        try {
            $locked=(string)$this->db->get_var($this->db->prepare('SELECT GET_LOCK(%s,0)',$lock))==='1';
            if(!$locked){return $this->error('test_lock');}
            $state=self::privacy_table($this->db);
            if(is_string($state)){return true;}
            if($state!==null||!$this->save('initializing')){return $this->error('test_schema');}
            $sql='CREATE TABLE `'.$this->table.'` (subscriber_id char(36) NOT NULL,list_id bigint unsigned NOT NULL,version int unsigned NOT NULL,user_id bigint unsigned NOT NULL,token_digest char(64) NOT NULL,status varchar(16) NOT NULL,issued_at datetime NOT NULL,expires_at datetime NOT NULL,confirmed_at datetime NULL,PRIMARY KEY(subscriber_id,list_id,version)) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_bin';
            if($this->db->query($sql)===false||!self::schema_ok($this->db,$this->table)||$this->db->query('START TRANSACTION')===false){$this->save('blocked');return $this->error('test_schema');}
            try {
                $now=gmdate('Y-m-d H:i:s');
                $written=$this->db->insert($this->table,['subscriber_id'=>wp_generate_uuid4(),'list_id'=>0,'version'=>1,'user_id'=>0,'token_digest'=>str_repeat('0',64),'status'=>'probe','issued_at'=>$now,'expires_at'=>$now,'confirmed_at'=>null],['%s','%d','%d','%d','%s','%s','%s','%s','%s']);
            } finally {$rolled=$this->db->query('ROLLBACK')!==false;}
            if($written!==1||!$rolled||(string)$this->db->get_var('SELECT COUNT(*) FROM `'.$this->table.'`')!=='0'){$this->save('blocked');return $this->error('test_schema');}
            return $this->save('ready')?true:$this->error('test_schema');
        } finally {if($locked){$this->db->get_var($this->db->prepare('SELECT RELEASE_LOCK(%s)',$lock));}$this->db->suppress_errors($p);}
    }
    private function synthetic($row): bool {return is_array($row)&&$row['status']==='unverified'&&str_ends_with(strtolower($row['email']),'.invalid')&&Subscribers::canonical($row['email'])===$row['email'];}
    public function inspect(string $id) {
        if(!$this->allowed()||!Subscribers::valid_id($id)){return $this->error('not_ready');}
        $p=$this->db->suppress_errors(true);
        try {
            $person=$this->db->get_row($this->db->prepare('SELECT email,status FROM `'.$this->people.'` WHERE id=%s',$id),ARRAY_A);
            if(!$this->synthetic($person)||$this->db->last_error!==''){return $this->error('test_ineligible');}
            $options=$this->db->get_results($this->db->prepare('SELECT l.id,l.title,l.purpose_version,p.notice,p.controller,p.locale FROM `'.$this->members.'` m JOIN `'.$this->lists.'` l ON l.id=m.list_id JOIN `'.$this->purposes.'` p ON p.list_id=l.id AND p.version=l.purpose_version WHERE m.subscriber_id=%s AND m.status=%s AND l.status=%s ORDER BY l.id DESC LIMIT 100',$id,'pending','active'),ARRAY_A);
            if(!is_array($options)||$this->db->last_error!==''){return $this->error('test_read');}
            $history=$this->db->get_results($this->db->prepare('SELECT list_id,version,status,issued_at,expires_at,confirmed_at FROM `'.$this->table.'` WHERE subscriber_id=%s ORDER BY issued_at DESC LIMIT 100',$id),ARRAY_A);
            if(!is_array($history)||$this->db->last_error!==''){return $this->error('test_read');}
            return ['email'=>$person['email'],'choices'=>$options,'history'=>$history];
        } finally {$this->db->suppress_errors($p);}
    }
    /** Caller holds a transaction. Lock person, list and membership in the same order as membership operations. */
    private function scope(string $id,int $list,int $version): bool {
        $person=$this->db->get_row($this->db->prepare('SELECT email,status FROM `'.$this->people.'` WHERE id=%s FOR UPDATE',$id),ARRAY_A);
        if(!$this->synthetic($person)||$this->db->last_error!==''){return false;}
        $l=$this->db->get_row($this->db->prepare('SELECT status,purpose_version FROM `'.$this->lists.'` WHERE id=%d FOR UPDATE',$list),ARRAY_A);
        if(!is_array($l)||$l['status']!=='active'||(int)$l['purpose_version']!==$version||$this->db->last_error!==''){return false;}
        $m=$this->db->get_row($this->db->prepare('SELECT status FROM `'.$this->members.'` WHERE subscriber_id=%s AND list_id=%d FOR UPDATE',$id,$list),ARRAY_A);
        if(!is_array($m)||$m['status']!=='pending'||$this->db->last_error!==''){return false;}
        return (string)$this->db->get_var($this->db->prepare('SELECT COUNT(*) FROM `'.$this->purposes.'` WHERE list_id=%d AND version=%d',$list,$version))==='1'&&$this->db->last_error==='';
    }
    private function execute(string $id,int $list,int $version,?string $token) {
        if(!$this->allowed()||!Subscribers::valid_id($id)||$list<1||$version<1){return $this->error('not_ready');}
        $p=$this->db->suppress_errors(true);$started=false;$done=false;
        try {
            if($this->db->query('START TRANSACTION')===false){return $this->error('test_write');}$started=true;
            if(!$this->scope($id,$list,$version)){return $this->error('test_scope_changed');}
            $key=['subscriber_id'=>$id,'list_id'=>$list,'version'=>$version];
            $row=$this->db->get_row($this->db->prepare('SELECT user_id,token_digest,status,expires_at FROM `'.$this->table.'` WHERE subscriber_id=%s AND list_id=%d AND version=%d FOR UPDATE',$id,$list,$version),ARRAY_A);
            if($this->db->last_error!==''){return $this->error('test_read');}
            if(is_array($row)&&$row['status']==='confirmed'){return $this->error('test_used');}
            if(is_array($row)&&$row['status']==='expired'&&$token!==null){return $this->error('test_expired');}
            if(is_array($row)&&!in_array($row['status'],['pending','expired'],true)){return $this->error('test_write');}
            $now=gmdate('Y-m-d H:i:s');$uid=get_current_user_id();
            if($token===null){
                try {$raw=bin2hex(random_bytes(32));} catch (\Exception $e) {return $this->error('test_write');}
                $data=['user_id'=>$uid,'token_digest'=>hash('sha256',$raw),'status'=>'pending','issued_at'=>$now,'expires_at'=>gmdate('Y-m-d H:i:s',time()+self::TTL),'confirmed_at'=>null];
                $formats=['%d','%s','%s','%s','%s','%s'];
                $written=is_array($row)?$this->db->update($this->table,$data,$key,$formats,['%s','%d','%d']):$this->db->insert($this->table,array_merge($key,$data),array_merge(['%s','%d','%d'],$formats));
                if($written!==1){return $this->error('test_write');}$result=['token'=>$raw,'expires_at'=>$data['expires_at']];
            } else {
                if(!is_array($row)||(int)$row['user_id']!==$uid||!preg_match('/^[a-f0-9]{64}$/D',$token)||!hash_equals($row['token_digest'],hash('sha256',$token))){return $this->error('test_invalid_token');}
                if($row['expires_at']<=$now){return $this->error('test_expired');}
                // Erase the digest on consumption. Only the simulated timestamps and scope remain.
                if($this->db->update($this->table,['status'=>'confirmed','token_digest'=>str_repeat('0',64),'confirmed_at'=>$now],$key,['%s','%s','%s'],['%s','%d','%d'])!==1){return $this->error('test_write');}
                $result=true;
            }
            $done=$this->db->query('COMMIT')!==false;return $done?$result:$this->error('test_uncertain');
        } finally {if($started&&!$done){$this->db->query('ROLLBACK');}$this->db->suppress_errors($p);}
    }
    public function issue(string $id,int $list,int $version) {return $this->execute($id,$list,$version,null);}
    public function confirm(string $id,int $list,int $version,string $token) {return $this->execute($id,$list,$version,$token);}
}
