<?php
namespace YTNews;
if (!defined('ABSPATH')) { exit; }

/** Bounded site-wide admission and short-lived keyed risk-slot budget. */
final class RequestBudget {
    const STATE='yt_news_request_budget_schema';
    const MINUTE=30;
    const HOUR=300;
    const RISK=10;
    const SLOTS=256;
    private string $table;
    private string $lock;
    private bool $locked=false;
    public function __construct(private $db){
        $this->table=$db->prefix.'yt_news_request_budget';
        $this->lock='ytnews_budget_'.substr(hash('sha256',DB_NAME.':'.$this->table),0,44);
    }
    private function error(string $code): \WP_Error {return new \WP_Error($code,__('Request protection could not admit this operation.','yt-news'));}
    private function authorized(): bool {return Access::can(Access::CONSENT);}
    private function name_ok(): bool {return strlen($this->table)<=64&&preg_match('/^[A-Za-z0-9_]+$/D',$this->table)===1;}
    private function meta(){return $this->db->get_row($this->db->prepare('SELECT ENGINE,TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$this->table),ARRAY_A);}
    private function schema_ok(): bool {
        $m=$this->meta();if(!is_array($m)||strcasecmp((string)$m['ENGINE'],'InnoDB')!==0||$m['TABLE_COLLATION']!=='utf8mb4_bin'){return false;}
        $expected=['bucket'=>'/^smallint(?:\(\d+\))? unsigned$/','timestamps'=>'/^text$/','expires_at'=>'/^datetime$/'];
        $cols=$this->db->get_results('SHOW COLUMNS FROM `'.$this->table.'`',ARRAY_A);
        if(!is_array($cols)||count($cols)!==count($expected)){return false;}
        foreach($cols as $c){if(!isset($expected[$c['Field']])||!preg_match($expected[$c['Field']],$c['Type'])||$c['Null']!=='NO'){return false;}}
        $idx=$this->db->get_results('SHOW INDEX FROM `'.$this->table.'`',ARRAY_A);$pk=[];
        if(!is_array($idx)||$this->db->last_error!==''){return false;}
        foreach($idx as $i){if($i['Key_name']==='PRIMARY'&&(int)$i['Non_unique']===0&&$i['Sub_part']===null){$pk[(int)$i['Seq_in_index']]=$i['Column_name'];}}ksort($pk);
        return array_values($pk)===['bucket'];
    }
    public function status(): string {
        if(!$this->name_ok()){return 'blocked';}$p=$this->db->suppress_errors(true);
        try{$s=get_option(self::STATE,[]);if($s===[]){return $this->meta()===null&&$this->db->last_error===''?'uninitialized':'blocked';}
            return is_array($s)&&($s['phase']??'')==='ready'&&($s['version']??0)===1&&$this->schema_ok()?'ready':'blocked';
        }finally{$this->db->suppress_errors($p);}
    }
    /** Privacy maintenance never touches the site admission bucket or live risk attempts. */
    public function expired_risk_count() {
        if(!Access::can(Access::PRIVACY)||!$this->authorized()){return $this->error('budget_storage');}
        $status=$this->status();if($status==='uninitialized'){return 0;}if($status!=='ready'){return $this->error('budget_storage');}
        $p=$this->db->suppress_errors(true);
        try{
            $n=$this->db->get_var($this->db->prepare('SELECT COUNT(*) FROM `'.$this->table.'` WHERE bucket BETWEEN 1 AND %d AND expires_at<=%s',self::SLOTS,gmdate('Y-m-d H:i:s')));
            return $n!==null&&$this->db->last_error===''?(int)$n:$this->error('budget_storage');
        }finally{$this->db->suppress_errors($p);}
    }
    public function cleanup_expired_risk() {
        if((!Access::can(Access::PRIVACY)||!$this->authorized())&&!ExpiryMaintenance::running()){return $this->error('budget_storage');}
        $p=$this->db->suppress_errors(true);$started=false;$done=false;
        try{
            if(!$this->acquire()){return $this->error('budget_busy');}
            $status=$this->status();if($status==='uninitialized'){return 0;}if($status!=='ready'){return $this->error('budget_storage');}
            if($this->db->query('START TRANSACTION')===false){return $this->error('budget_storage');}$started=true;
            $now=time();$cutoff=gmdate('Y-m-d H:i:s',$now);
            $rows=$this->db->get_col($this->db->prepare('SELECT bucket FROM `'.$this->table.'` WHERE bucket BETWEEN 1 AND %d AND expires_at<=%s ORDER BY bucket LIMIT 64 FOR UPDATE',self::SLOTS,$cutoff));
            if(!is_array($rows)||$this->db->last_error!==''){return $this->error('budget_storage');}
            foreach($rows as $raw){
                $bucket=(int)$raw;
                if($bucket<1||$bucket>self::SLOTS||$this->read($bucket,$now,600)!==[]){return $this->error('budget_storage');}
            }
            $deleted=0;
            foreach($rows as $raw){
                $n=$this->db->query($this->db->prepare('DELETE FROM `'.$this->table.'` WHERE bucket=%d AND expires_at<=%s',(int)$raw,$cutoff));
                if($n!==1||$this->db->last_error!==''){return $this->error('budget_storage');}$deleted++;
            }
            $done=$this->db->query('COMMIT')!==false;
            return $done?$deleted:$this->error('budget_uncertain');
        }finally{if($started&&!$done){$this->db->query('ROLLBACK');}$this->release();$this->db->suppress_errors($p);}
    }
    private function save(string $phase): bool {$s=['phase'=>$phase,'version'=>$phase==='ready'?1:0];update_option(self::STATE,$s,false);return get_option(self::STATE,[])===$s;}
    private function acquire(): bool {
        $this->locked=(string)$this->db->get_var($this->db->prepare('SELECT GET_LOCK(%s,0)',$this->lock))==='1';return $this->locked;
    }
    public function release(): void {if($this->locked){$this->db->get_var($this->db->prepare('SELECT RELEASE_LOCK(%s)',$this->lock));$this->locked=false;}}
    private function write(int $bucket,array $times,int $expiry,?string $session=null): bool {
        if(!$this->locked||$bucket<0||$bucket>self::SLOTS||count($times)>($bucket===0?self::HOUR:self::RISK)){return false;}
        $json=wp_json_encode(array_values($times));if(!is_string($json)){return false;}
        if($session!==null){
            $until=gmdate('Y-m-d H:i:s',$expiry);
            $sql='INSERT INTO %i (bucket,timestamps,expires_at) SELECT %d,%s,%s WHERE IS_USED_LOCK(%s)=CONNECTION_ID() AND '
                .Retirement::session_condition($session).' ON DUPLICATE KEY UPDATE timestamps=%s,expires_at=%s';
            return in_array($this->db->query($this->db->prepare($sql,$this->table,$bucket,$json,$until,$this->lock,$json,$until)),[1,2],true);
        }
        return $this->db->query($this->db->prepare('INSERT INTO `'.$this->table.'` (bucket,timestamps,expires_at) VALUES (%d,%s,%s) ON DUPLICATE KEY UPDATE timestamps=%s,expires_at=%s',$bucket,$json,gmdate('Y-m-d H:i:s',$expiry),$json,gmdate('Y-m-d H:i:s',$expiry)))!==false;
    }
    public function initialize() {
        $local=LocalConsent::privacy_table($this->db);
        if(!Access::can(Access::SETUP)||!$this->authorized()||!is_string($local)||!$this->name_ok()){return $this->error('budget_storage');}
        $p=$this->db->suppress_errors(true);
        try{
            if(!$this->acquire()){return $this->error('budget_busy');}$s=$this->status();if($s==='ready'){return true;}
            if($s!=='uninitialized'||!$this->save('initializing')){return $this->error('budget_storage');}
            $sql='CREATE TABLE `'.$this->table.'` (bucket smallint unsigned NOT NULL,timestamps text NOT NULL,expires_at datetime NOT NULL,PRIMARY KEY(bucket)) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_bin';
            if($this->db->query($sql)===false||!$this->schema_ok()||$this->db->query('START TRANSACTION')===false){$this->save('blocked');return $this->error('budget_storage');}
            $now=time();
            try{$probe=$this->write(1,[$now],$now+600);}finally{$rolled=$this->db->query('ROLLBACK')!==false;}
            if(!$probe||!$rolled||(string)$this->db->get_var('SELECT COUNT(*) FROM `'.$this->table.'`')!=='0'||$this->db->last_error!==''){$this->save('blocked');return $this->error('budget_storage');}
            // Preserve recent admitted requests from the pre-budget build; only the newest 300 can affect future admission.
            $rows=$this->db->get_col($this->db->prepare('SELECT created_at FROM `'.$local.'` WHERE kind=%s AND source=%s AND created_at>%s ORDER BY created_at DESC,id DESC LIMIT 300','intent','fixture',gmdate('Y-m-d H:i:s',$now-3600)));
            if(!is_array($rows)||$this->db->last_error!==''){$this->save('blocked');return $this->error('budget_storage');}
            $times=[];foreach($rows as $r){$d=\DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$r,new \DateTimeZone('UTC'));if($d===false||$d->format('Y-m-d H:i:s')!==$r||$d->getTimestamp()>$now){$this->save('blocked');return $this->error('budget_storage');}$times[]=$d->getTimestamp();}
            if(!$this->write(0,array_reverse($times),$now+3600)||!$this->save('ready')){return $this->error('budget_storage');}return true;
        }finally{$this->release();$this->db->suppress_errors($p);}
    }
    private function read(int $bucket,int $now,int $window) {
        $r=$this->db->get_row($this->db->prepare('SELECT timestamps,expires_at FROM `'.$this->table.'` WHERE bucket=%d',$bucket),ARRAY_A);
        if($this->db->last_error!==''){return null;}if($r===null){return $bucket===0?null:[];}
        $limit=$bucket===0?self::HOUR:self::RISK;if(strlen($r['timestamps'])>4096){return null;}
        $v=json_decode($r['timestamps'],true);if(!is_array($v)||!array_is_list($v)||count($v)>$limit){return null;}
        $kept=[];foreach($v as $t){if(!is_int($t)||$t<0||$t>$now){return null;}if($t>$now-$window){$kept[]=$t;}}
        return $kept;
    }
    /** Direct peer only; forwarded headers are never trusted. Fixed slots deliberately allow conservative collisions. */
    private function slot(): int {
        $raw=$_SERVER['REMOTE_ADDR']??'';$packed=is_string($raw)&&strlen($raw)<=45?@inet_pton($raw):false;
        $material=$packed===false?'unknown':$packed;
        return 1+hexdec(substr(hash_hmac('sha256',$material,wp_salt('nonce')),0,2));
    }
    /** Called before the subscriber transaction. Rejected/failed attempts still consume only bounded risk budget. */
    public function begin(bool $verified_visitor=false) {
        // Only LocalConsent's validated bearer path supplies the internal visitor flag.
        if((!$verified_visitor&&!$this->authorized())||is_multisite()||$this->status()!=='ready'){return $this->error('budget_storage');}
        if(!$this->acquire()){return $this->error('budget_busy');}
        $now=time();
        if($this->db->query($this->db->prepare('DELETE FROM `'.$this->table.'` WHERE bucket>0 AND expires_at<=%s ORDER BY bucket LIMIT 64',gmdate('Y-m-d H:i:s',$now)))===false){return $this->error('budget_storage');}
        $slot=$this->slot();$times=$this->read($slot,$now,600);
        if($times===null){return $this->error('budget_storage');}if(count($times)>=self::RISK){return $this->error('budget_risk');}
        $times[]=$now;
        return $this->write($slot,$times,$now+600)?true:$this->error('budget_storage');
    }
    /** Called inside admission transaction. Failed intent write also rolls back the site reservation. */
    public function reserve(?string $session=null) {
        if(!$this->locked){return $this->error('budget_storage');}$now=time();$times=$this->read(0,$now,3600);
        if($times===null){return $this->error('budget_storage');}
        $minute=count(array_filter($times,static fn(int $t):bool=>$t>$now-60));
        if(count($times)>=self::HOUR||$minute>=self::MINUTE){return $this->error('budget_site');}
        $times[]=$now;return $this->write(0,$times,$now+3600,$session)?true:$this->error('budget_storage');
    }
}
