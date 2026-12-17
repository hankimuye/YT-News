<?php
namespace YTNews;
if (!defined('ABSPATH')) { exit; }

/** Separate, synthetic-only evidence store. No record here constitutes actual consent. */
final class LegacyEvidence {
    const STATE='yt_news_legacy_fixture_schema';
    const SOURCES=['newsletter_export','controller_record'];
    private static function error(): \WP_Error {return new \WP_Error('legacy_storage',__('Legacy evidence storage is not ready.','yt-news'));}
    private static function name($db): string {return $db->prefix.'yt_news_legacy_fixture';}
    private static function meta($db,string $t) {return $db->get_row($db->prepare('SELECT ENGINE,TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$t),ARRAY_A);}
    private static function name_ok(string $t): bool {return strlen($t)<=64&&preg_match('/^[A-Za-z0-9_]+$/D',$t)===1;}
    private static function schema_ok($db,string $t): bool {
        $m=self::meta($db,$t);if(!is_array($m)||strcasecmp((string)$m['ENGINE'],'InnoDB')!==0||$m['TABLE_COLLATION']!=='utf8mb4_bin'){return false;}
        $big='/^bigint(?:\(\d+\))? unsigned$/';
        $expected=['id'=>$big,'subscriber_id'=>'/^char\(36\)$/','list_id'=>$big,'version'=>'/^int(?:\(\d+\))? unsigned$/','source'=>'/^varchar\(24\)$/','evidence_ref'=>'/^varchar\(64\)$/','verified_at'=>'/^datetime$/','reviewed_at'=>'/^datetime$/','reviewer_id'=>$big];
        $cols=$db->get_results('SHOW COLUMNS FROM `'.$t.'`',ARRAY_A);
        if(!is_array($cols)||count($cols)!==count($expected)){return false;}
        foreach($cols as $c){$f=$c['Field'];if(!isset($expected[$f])||!preg_match($expected[$f],$c['Type'])||$c['Null']!=='NO'||($f==='id'&&stripos($c['Extra'],'auto_increment')===false)){return false;}}
        $indices=$db->get_results('SHOW INDEX FROM `'.$t.'`',ARRAY_A);$keys=[];
        if(!is_array($indices)||$db->last_error!==''){return false;}
        foreach($indices as $i){if($i['Sub_part']===null&&(int)$i['Non_unique']===0){$keys[$i['Key_name']][(int)$i['Seq_in_index']]=$i['Column_name'];}}
        foreach($keys as &$key){ksort($key);$key=array_values($key);}unset($key);
        return ($keys['PRIMARY']??[])===['id']&&($keys['scope']??[])===['subscriber_id','list_id','version'];
    }
    /** null = never initialized, false = unsafe/inconsistent storage. */
    public static function privacy_table($db) {
        $t=self::name($db);if(!self::name_ok($t)){return false;}$p=$db->suppress_errors(true);
        try{$s=get_option(self::STATE,[]);if($s===[]){$m=self::meta($db,$t);return $m===null&&$db->last_error===''?null:false;}
            return is_array($s)&&($s['phase']??'')==='ready'&&($s['version']??0)===1&&self::schema_ok($db,$t)?$t:false;
        }finally{$db->suppress_errors($p);}
    }
    private static function save(string $phase): bool {$s=['phase'=>$phase,'version'=>$phase==='ready'?1:0];update_option(self::STATE,$s,false);return get_option(self::STATE,[])===$s;}
    public static function initialize($db) {
        if(!current_user_can('manage_options')||!current_user_can(Foundation::CAP)||!is_string(LocalConsent::privacy_table($db))||!self::name_ok(self::name($db))){return self::error();}
        $t=self::name($db);$p=$db->suppress_errors(true);$lock='ytnews_legacy_'.substr(hash('sha256',DB_NAME.':'.$t),0,44);$locked=false;
        try{
            $locked=(string)$db->get_var($db->prepare('SELECT GET_LOCK(%s,0)',$lock))==='1';if(!$locked){return self::error();}
            $s=self::privacy_table($db);if(is_string($s)){return true;}if($s!==null||!self::save('initializing')){return self::error();}
            $sql='CREATE TABLE `'.$t.'` (id bigint unsigned NOT NULL AUTO_INCREMENT,subscriber_id char(36) NOT NULL,list_id bigint unsigned NOT NULL,version int unsigned NOT NULL,source varchar(24) NOT NULL,evidence_ref varchar(64) NOT NULL,verified_at datetime NOT NULL,reviewed_at datetime NOT NULL,reviewer_id bigint unsigned NOT NULL,PRIMARY KEY(id),UNIQUE KEY scope(subscriber_id,list_id,version)) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_bin';
            if($db->query($sql)===false||!self::schema_ok($db,$t)||$db->query('START TRANSACTION')===false){self::save('blocked');return self::error();}
            $now=gmdate('Y-m-d H:i:s');
            try{$a=$db->insert($t,['subscriber_id'=>wp_generate_uuid4(),'list_id'=>0,'version'=>1,'source'=>'controller_record','evidence_ref'=>'TEST-PROBE','verified_at'=>$now,'reviewed_at'=>$now,'reviewer_id'=>get_current_user_id()],['%s','%d','%d','%s','%s','%s','%s','%d']);}finally{$rolled=$db->query('ROLLBACK')!==false;}
            if($a!==1||!$rolled||(string)$db->get_var('SELECT COUNT(*) FROM `'.$t.'`')!=='0'||$db->last_error!==''){self::save('blocked');return self::error();}
            return self::save('ready')?true:self::error();
        }finally{if($locked){$db->get_var($db->prepare('SELECT RELEASE_LOCK(%s)',$lock));}$db->suppress_errors($p);}
    }
    /** Strict synthetic reference; no free-form evidence, URLs, credentials or uploads. */
    public static function valid(string $source,string $ref,string $verified): bool {
        if(!in_array($source,self::SOURCES,true)||!preg_match('/^TEST-[A-Z0-9_-]{1,59}$/D',$ref)||!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D',$verified)){return false;}
        $d=\DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$verified,new \DateTimeZone('UTC'));
        return $d!==false&&$d->format('Y-m-d H:i:s')===$verified&&$verified>='1970-01-01 00:00:00'&&$verified<=gmdate('Y-m-d H:i:s');
    }
}
