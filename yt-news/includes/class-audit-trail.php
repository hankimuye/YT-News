<?php
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/** Restricted local test-operation journal. Never stores contact or evidence payloads. */
final class AuditTrail
{
    const STATE='yt_news_privacy_audit_schema';
    const ACTIONS=['test_erasure','test_correction','unused_cleanup'];
    const LIMIT=10000;
    private static function name($db): string {return $db->prefix.'yt_news_privacy_audit';}
    private static function valid_name(string $t): bool {return strlen($t)<=64&&preg_match('/^[A-Za-z0-9_]+$/D',$t)===1;}
    private static function meta($db,string $t) {return $db->get_row($db->prepare('SELECT ENGINE,TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$t),ARRAY_A);}
    private static function schema_ok($db,string $t): bool {
        $m=self::meta($db,$t);
        if(!is_array($m)||strcasecmp((string)$m['ENGINE'],'InnoDB')!==0||$m['TABLE_COLLATION']!=='utf8mb4_bin'){return false;}
        $big='/^bigint(?:\(\d+\))? unsigned$/D';
        $expected=['id'=>$big,'actor_id'=>$big,'action'=>'/^varchar\(32\)$/D','recorded_at'=>'/^datetime$/D','correlation'=>'/^char\(36\)$/D','record_count'=>'/^int(?:\(\d+\))? unsigned$/D'];
        $cols=$db->get_results('SHOW COLUMNS FROM `'.$t.'`',ARRAY_A);
        if(!is_array($cols)||count($cols)!==count($expected)||$db->last_error!==''){return false;}
        foreach($cols as $c){
            if(!isset($expected[$c['Field']])||!preg_match($expected[$c['Field']],$c['Type'])||$c['Null']!=='NO'||($c['Field']==='id'?$c['Extra']!=='auto_increment':$c['Extra']!=='')){return false;}
        }
        $indices=$db->get_results('SHOW INDEX FROM `'.$t.'`',ARRAY_A);
        return is_array($indices)&&count($indices)===1&&$db->last_error===''&&$indices[0]['Key_name']==='PRIMARY'&&(int)$indices[0]['Non_unique']===0&&$indices[0]['Column_name']==='id'&&$indices[0]['Sub_part']===null;
    }
    /** null: new store. false: unsafe or inconsistent. */
    private static function table($db) {
        $t=self::name($db);
        if(is_multisite()||!self::valid_name($t)){return false;}
        $p=$db->suppress_errors(true);
        try{
            $s=get_option(self::STATE,[]);
            if($s===[]){$m=self::meta($db,$t);return $m===null&&$db->last_error===''?null:false;}
            return $s===['phase'=>'ready','version'=>1]&&self::schema_ok($db,$t)?$t:false;
        }finally{$db->suppress_errors($p);}
    }
    public static function status($db): string {
        if(!Access::can(Access::ACTIVITY)&&!Access::can(Access::PRIVACY)){return 'blocked';}
        $t=self::table($db);return $t===null?'uninitialized':(is_string($t)?'ready':'blocked');
    }
    private static function save(string $phase): bool {
        $s=['phase'=>$phase,'version'=>$phase==='ready'?1:0];
        update_option(self::STATE,$s,false);return get_option(self::STATE,[])===$s;
    }
    public static function initialize($db): bool {
        if(!Access::can(Access::SETUP)||!Access::can(Access::ACTIVITY)||!Access::can(Access::PRIVACY)||is_multisite()){return false;}
        $t=self::name($db);if(!self::valid_name($t)){return false;}
        $p=$db->suppress_errors(true);$lock='ytnews_audit_'.substr(hash('sha256',DB_NAME.':'.$t),0,44);$locked=false;
        try{
            $locked=(string)$db->get_var($db->prepare('SELECT GET_LOCK(%s,0)',$lock))==='1';
            if(!$locked){return false;}
            $s=self::table($db);if(is_string($s)){return true;}
            if($s!==null||!self::save('initializing')){return false;}
            $sql='CREATE TABLE `'.$t.'` (id bigint unsigned NOT NULL AUTO_INCREMENT,actor_id bigint unsigned NOT NULL,action varchar(32) NOT NULL,recorded_at datetime NOT NULL,correlation char(36) NOT NULL,record_count int unsigned NOT NULL,PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_bin';
            if($db->query($sql)===false||!self::schema_ok($db,$t)||$db->query('START TRANSACTION')===false){self::save('blocked');return false;}
            try{
                $written=self::insert($db,$t,'probe',1);
            }finally{$rolled=$db->query('ROLLBACK')!==false;}
            if(!$written||!$rolled||(string)$db->get_var('SELECT COUNT(*) FROM `'.$t.'`')!=='0'||$db->last_error!==''){self::save('blocked');return false;}
            return self::save('ready');
        }finally{if($locked){$db->get_var($db->prepare('SELECT RELEASE_LOCK(%s)',$lock));}$db->suppress_errors($p);}
    }
    private static function insert($db,string $t,string $action,int $count): bool {
        $actor=get_current_user_id();
        return $actor>0&&$db->insert($t,['actor_id'=>$actor,'action'=>$action,'recorded_at'=>gmdate('Y-m-d H:i:s'),'correlation'=>wp_generate_uuid4(),'record_count'=>$count],['%d','%s','%s','%s','%d'])===1&&$db->last_error==='';
    }
    /** Called only by owning services inside their marker-serialized write transaction. */
    public static function record($db,string $action,int $count): bool {
        if(!Access::can(Access::PRIVACY)||!in_array($action,self::ACTIONS,true)||$count<1||$count>25||($action!=='unused_cleanup'&&$count!==1)){return false;}
        $t=self::table($db);if(!is_string($t)){return false;}
        $n=$db->get_var('SELECT COUNT(*) FROM `'.$t.'`');
        if($db->last_error!==''||$n===null||!preg_match('/^[0-9]+$/D',(string)$n)||(int)$n>=self::LIMIT){return false;}
        return self::insert($db,$t,$action,$count);
    }
    /** Only the redacted projection is selected for presentation. */
    public static function recent($db) {
        if(!Access::can(Access::ACTIVITY)){return false;}
        $t=self::table($db);if(!is_string($t)){return $t;}
        $p=$db->suppress_errors(true);
        try{
            $rows=$db->get_results('SELECT action,recorded_at,record_count FROM `'.$t.'` ORDER BY id DESC LIMIT 50',ARRAY_A);
            return is_array($rows)&&$db->last_error===''?$rows:false;
        }finally{$db->suppress_errors($p);}
    }
}
