<?php
namespace YTNews;
if (!defined('ABSPATH')) { exit; }

/** Dedicated v1 key in a private host file; marker encoded in the existing unique folded-key slot. */
final class SuppressionKeys {
    const STATE='yt_news_suppression_key_v1';
    const PREFIX='ytnews-keyed-erased-v1:';
    private string $people;private string $lock;private bool $locked=false;
    public function __construct(private $db){$this->people=$db->prefix.'yt_news_subscribers';$this->lock='ytnews_marker_'.substr(hash('sha256',DB_NAME.':'.$this->people),0,44);}
    private function name_ok(): bool {return strlen($this->people)<=64&&preg_match('/^[A-Za-z0-9_]+$/D',$this->people)===1;}
    public function acquire(): bool {$this->locked=(string)$this->db->get_var($this->db->prepare('SELECT GET_LOCK(%s,0)',$this->lock))==='1';return $this->locked;}
    /** Include the original connection and site lock in a guarded query. */
    public function lockCondition(string $session): string {
        return $this->locked ? $this->sessionLockCondition($session) : '0=1';
    }
    /** Also used by shared reservations within the owning caller's transaction. */
    public function sessionLockCondition(string $session): string {
        return $this->db->prepare('IS_USED_LOCK(%s)=CONNECTION_ID() AND '.Retirement::session_condition($session),$this->lock);
    }
    public function ownsLock(string $session): bool {
        return (string)$this->db->get_var('SELECT '.$this->lockCondition($session))==='1' && $this->db->last_error==='';
    }
    public function release(): void {if($this->locked){$this->db->get_var($this->db->prepare('SELECT RELEASE_LOCK(%s)',$this->lock));$this->locked=false;}}
    /** All subscriber writers share the marker lock. A reconnect cannot replay this insert without it. */
    public function insert_unverified(string $id,string $email,string $now): bool {
        if(!$this->locked||!$this->name_ok()||!current_user_can(Foundation::CAP)||!Subscribers::valid_id($id)
            ||Subscribers::canonical($email)!==$email||$this->match($email)!==false){return false;}
        return $this->db->query($this->db->prepare(
            'INSERT INTO %i (id,email,canonical_key,folded_key,status,created_at,updated_at)
             SELECT %s,%s,%s,%s,%s,%s,%s FROM (SELECT COUNT(*) AS used_slots FROM %i WHERE status<>%s) AS capacity
             WHERE capacity.used_slots<%d AND IS_USED_LOCK(%s)=CONNECTION_ID()',
            $this->people,$id,$email,hash('sha256',$email),hash('sha256',strtolower($email)),'unverified',$now,$now,
            $this->people,'erased',Subscribers::MAX_SUBSCRIBERS,$this->lock
        ))===1;
    }
    /** Deterministic path outside the reported web root. No web-root fallback or secret in DB. */
    private function paths(): ?array {
        $raw=$_SERVER['DOCUMENT_ROOT']??'';if(!is_string($raw)||$raw===''){return null;}
        $root=@realpath($raw);$wp=@realpath(ABSPATH);if($root===false||$wp===false||$root==='/'||($wp!==$root&&!str_starts_with($wp,$root.DIRECTORY_SEPARATOR))){return null;}
        $parent=dirname($root);if($parent===$root||!@is_dir($parent)){return null;}
        $dir=$parent.DIRECTORY_SEPARATOR.'.ytnews-private-'.substr(hash('sha256',DB_NAME.':'.$this->people),0,20);
        return [$dir,$dir.DIRECTORY_SEPARATOR.'suppression-v1.key'];
    }
    public function privateDirectory(): ?string {return $this->paths()[0]??null;}
    public static function secureDirectory(string $dir): bool {clearstatcache(true,$dir);$mode=@fileperms($dir);return !@is_link($dir)&&@is_dir($dir)&&@realpath($dir)===$dir&&$mode!==false&&($mode&0777)===0700;}
    private function key(): ?string {
        $p=$this->paths();if($p===null){return null;}[$dir,$file]=$p;
        clearstatcache(true,$file);$mode=@fileperms($file);$size=@filesize($file);
        if(!self::secureDirectory($dir)||@is_link($file)||!@is_file($file)||@realpath($file)!==$file||$mode===false||($mode&0777)!==0600||$size!==64){return null;}
        $raw=@file_get_contents($file,false,null,0,65);return is_string($raw)&&preg_match('/^[a-f0-9]{64}$/D',$raw)?$raw:null;
    }
    private function fingerprint(string $key): string {return hash('sha256',hex2bin($key));}
    public static function sentinel(string $id): string {return hash('sha256',self::PREFIX.$id);}
    /** Check marker presence if state is absent, so a partially restored option cannot silently permit re-import. */
    private function any_keyed(): ?bool {
        if(!$this->name_ok()){return null;}
        $n=$this->db->get_var($this->db->prepare('SELECT COUNT(*) FROM `'.$this->people.'` WHERE status=%s AND canonical_key=SHA2(CONCAT(%s,id),256)','erased',self::PREFIX));
        return $n===null||$this->db->last_error!==''?null:(int)$n>0;
    }
    private function get_state_key(): array {
        $s=get_option(self::STATE,[]);
        if($s===[]){$p=$this->paths();$found=$this->any_keyed();
            if($found!==false||($p!==null&&(@file_exists($p[1])||@is_link($p[1])))){return ['blocked',null];}return ['uninitialized',null];}
        $key=$this->key();if(!is_array($s)||($s['version']??0)!==1||!is_string($s['fingerprint']??null)||$key===null||!hash_equals($s['fingerprint'],$this->fingerprint($key))){return ['blocked',null];}
        return ['ready',$key];
    }
    public function status(): string {$p=$this->db->suppress_errors(true);try{return $this->get_state_key()[0];}finally{$this->db->suppress_errors($p);}}
    public function backup_location(): string {$p=$this->paths();return $p!==null?basename($p[0]).'/suppression-v1.key':'';}
    public function initialize(){
        if(!Access::can(Access::SETUP)||!Access::can(Access::PRIVACY)||!$this->name_ok()){return new \WP_Error('marker_storage');}
        $p=$this->db->suppress_errors(true);try{
            if(!$this->acquire()){return new \WP_Error('marker_busy');}$s=$this->get_state_key()[0];if($s==='ready'){return true;}if($s!=='uninitialized'){return new \WP_Error('marker_storage');}
            $paths=$this->paths();if($paths===null){return new \WP_Error('marker_path');}[$dir,$file]=$paths;
            if(!is_dir($dir)&&!@mkdir($dir,0700)){return new \WP_Error('marker_path');}if(!self::secureDirectory($dir)){return new \WP_Error('marker_path');}
            try{$key=bin2hex(random_bytes(32));}catch(\Exception $e){return new \WP_Error('marker_storage');}
            $mask=umask(0077);try{$f=@fopen($file,'xb');}finally{umask($mask);}if(!is_resource($f)){return new \WP_Error('marker_path');}
            try{$w=@fwrite($f,$key);$flushed=@fflush($f);}finally{fclose($f);}
            if($w!==64||!$flushed||!@chmod($file,0600)||$this->key()!==$key){return new \WP_Error('marker_storage');}
            $state=['version'=>1,'fingerprint'=>$this->fingerprint($key)];update_option(self::STATE,$state,false);
            return get_option(self::STATE,[])===$state?true:new \WP_Error('marker_storage');
        }finally{$this->release();$this->db->suppress_errors($p);}
    }
    private function digest(string $key,string $email): string {return hash_hmac('sha256',"yt-news:suppression:v1:site-wide:case-folded\0".strtolower($email),hex2bin($key));}
    /** null means cannot safely determine a match. Only a locked caller may create or erase. */
    public function match(string $email): ?bool {
        [$status,$key]=$this->get_state_key();if($status==='uninitialized'){return false;}if($status!=='ready'){return null;}
        $d=$this->digest($key,$email);$r=$this->db->get_row($this->db->prepare('SELECT id,status,canonical_key FROM `'.$this->people.'` WHERE folded_key=%s',$d),ARRAY_A);
        if($this->db->last_error!==''){return null;}if($r===null){return false;}
        return $r['status']==='erased'&&hash_equals(self::sentinel($r['id']),$r['canonical_key'])?true:null;
    }
    /** Check one review page under the same marker lock, without a file read and a query per address. */
    public function blockedBatch(array $emails): ?array {
        if (!$this->locked || count($emails)>500) { return null; }
        [$status,$key]=$this->get_state_key();
        if ($status==='uninitialized' || !$emails) { return []; }
        if ($status!=='ready') { return null; }
        $subjects=[];
        foreach ($emails as $id=>$email) {
            $hash=$this->digest($key,$email);
            if (isset($subjects[$hash])) { return null; }
            $subjects[$hash]=$id;
        }
        $slots=implode(',',array_fill(0,count($subjects),'%s'));
        $rows=$this->db->get_results($this->db->prepare(
            "SELECT id,status,canonical_key,folded_key FROM %i WHERE folded_key IN ($slots)",
            $this->people,...array_keys($subjects)),ARRAY_A);
        if (!is_array($rows) || $this->db->last_error!=='') { return null; }
        $blocked=[];
        foreach ($rows as $row) {
            if ($row['status']!=='erased' || !hash_equals(self::sentinel($row['id']),$row['canonical_key'])
                || !isset($subjects[$row['folded_key']])) { return null; }
            $blocked[$subjects[$row['folded_key']]]=true;
        }
        return $blocked;
    }

    public function marker(string $email): ?string {if(!$this->locked){return null;}[$s,$k]=$this->get_state_key();return $s==='ready'?$this->digest($k,$email):null;}
}
