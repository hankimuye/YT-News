<?php
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/** Site-local staging preservation switch. Not a complete legal hold system. */
final class RetentionHold
{
    const OPTION='yt_news_retention_hold_v1';
    /** Direct read avoids an option-cache snapshot taken before the marker lock.
     * Absent option means the feature has never been enabled. Any other unexpected state blocks removal.
     */
    public static function state($db): array {
        if(is_multisite()||!is_string($db->options)||!preg_match('/^[A-Za-z0-9_]{1,64}$/D',$db->options)){return ['state'=>'blocked','revision'=>''];}
        $p=$db->suppress_errors(true);
        try{
            $row=$db->get_row($db->prepare('SELECT option_value FROM `'.$db->options.'` WHERE option_name=%s',self::OPTION),ARRAY_A);
            if($db->last_error!==''){return ['state'=>'blocked','revision'=>''];}
            if($row===null){return ['state'=>'inactive','revision'=>'new'];}
            $raw=is_array($row)?($row['option_value']??null):null;
            if(!is_string($raw)||!preg_match('/^(active|inactive):([a-f0-9]{32})$/D',$raw,$m)){return ['state'=>'blocked','revision'=>''];}
            return ['state'=>$m[1],'revision'=>$m[2]];
        }finally{$db->suppress_errors($p);}
    }
    /** Must be read while the existing site marker lock is held, before destructive writes. */
    public static function permits_removal($db): bool {return self::state($db)['state']==='inactive';}
    public static function change($db,string $next,string $revision,bool $ack) {
        if(!Access::can(Access::SETUP)||!Access::can(Access::PRIVACY)||!$ack||!in_array($next,['active','inactive'],true)||!preg_match('/^(new|[a-f0-9]{32})$/D',$revision)){return new \WP_Error('hold_confirmation');}
        $p=$db->suppress_errors(true);$markers=new SuppressionKeys($db);
        try{
            if(!$markers->acquire()){return new \WP_Error('hold_busy');}
            $old=self::state($db);
            if($old['state']==='blocked'){return new \WP_Error('hold_storage');}
            if(!hash_equals($old['revision'],$revision)||$old['state']===$next){return new \WP_Error('hold_changed');}
            try{$rev=bin2hex(random_bytes(16));}catch(\Exception $e){return new \WP_Error('hold_storage');}
            // Only our dedicated option changes. No change to subscriber or journal rows.
            update_option(self::OPTION,$next.':'.$rev,false);
            $after=self::state($db);
            return $after===['state'=>$next,'revision'=>$rev]?true:new \WP_Error('hold_storage');
        }finally{$markers->release();$db->suppress_errors($p);}
    }
}
