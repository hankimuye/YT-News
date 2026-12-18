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
    /** Only these two plugin-owned plain-string options participate in the transaction.
     * Require transactional core options storage; never invoke option hooks before commit.
     */
    private static function options_transactional($db): bool {
        if(!is_string($db->options)||!preg_match('/^[A-Za-z0-9_]{1,64}$/D',$db->options)){return false;}
        $engine=$db->get_var($db->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$db->options));
        return is_string($engine)&&strcasecmp($engine,'InnoDB')===0&&$db->last_error==='';
    }
    private static function store($db,string $key,string $before,string $after): bool {
        if(!in_array($key,[self::OPTION,self::SUBJECT_OPTION],true)){return false;}
        if($before===''){
            $written=$db->insert($db->options,['option_name'=>$key,'option_value'=>$after,'autoload'=>'no'],['%s','%s','%s']);
        }else{
            $written=$db->query($db->prepare('UPDATE `'.$db->options.'` SET option_value=%s,autoload=%s WHERE option_name=%s AND BINARY option_value=%s',$after,'no',$key,$before));
        }
        return $written===1&&$db->last_error==='';
    }
    private static function clear_cache(string $key): void {
        wp_cache_delete($key,'options');wp_cache_delete('notoptions','options');wp_cache_delete('alloptions','options');
    }
    /** Must be read while the existing site marker lock is held, before destructive writes. */
    public static function permits_removal($db): bool {return self::state($db)['state']==='inactive';}
    public static function change($db,string $next,string $revision,bool $ack) {
        if(!Access::can(Access::SETUP)||!Access::can(Access::PRIVACY)||!$ack||!in_array($next,['active','inactive'],true)||!preg_match('/^(new|[a-f0-9]{32})$/D',$revision)){return new \WP_Error('hold_confirmation');}
        $p=$db->suppress_errors(true);$markers=new SuppressionKeys($db);$started=false;$done=false;
        try{
            if(!$markers->acquire()){return new \WP_Error('hold_busy');}
            $old=self::state($db);
            if($old['state']==='blocked'){return new \WP_Error('hold_storage');}
            if(!hash_equals($old['revision'],$revision)||$old['state']===$next){return new \WP_Error('hold_changed');}
            try{$rev=bin2hex(random_bytes(16));}catch(\Exception $e){return new \WP_Error('hold_storage');}
            $subjects=self::subjects($db);
            if($subjects['state']!=='ready'||!self::options_transactional($db)||AuditTrail::status($db)!=='ready'){return new \WP_Error('hold_audit_unavailable');}
            if($db->query('START TRANSACTION')===false){return new \WP_Error('hold_storage');}$started=true;
            $before=$old['revision']==='new'?'':$old['state'].':'.$old['revision'];
            if(!self::store($db,self::OPTION,$before,$next.':'.$rev)||self::state($db)!==['state'=>$next,'revision'=>$rev]){return new \WP_Error('hold_storage');}
            $active=count($subjects['ids'])+($next==='active'?1:0);
            if(!AuditTrail::record_hold($db,$next==='active'?'site_hold_enabled':'site_hold_released',$active)){return new \WP_Error('hold_audit_unavailable');}
            $done=$db->query('COMMIT')!==false;
            return $done?true:new \WP_Error('hold_uncertain');
        }finally{
            if($started&&!$done){$db->query('ROLLBACK');}
            if($started){self::clear_cache(self::OPTION);}
            $markers->release();$db->suppress_errors($p);
        }
    }

    const SUBJECT_OPTION='yt_news_subject_holds_v1';
    const SUBJECT_LIMIT=1000;
    /** Bounded set of opaque record IDs only; no addresses or reason payloads. */
    public static function subjects($db): array {
        $blocked=['state'=>'blocked','revision'=>'','ids'=>[]];
        if(is_multisite()||!is_string($db->options)||!preg_match('/^[A-Za-z0-9_]{1,64}$/D',$db->options)){return $blocked;}
        $p=$db->suppress_errors(true);
        try{
            $row=$db->get_row($db->prepare('SELECT option_value FROM `'.$db->options.'` WHERE option_name=%s',self::SUBJECT_OPTION),ARRAY_A);
            if($db->last_error!==''){return $blocked;}
            if($row===null){return ['state'=>'ready','revision'=>'new','ids'=>[]];}
            $raw=is_array($row)?($row['option_value']??null):null;
            if(!is_string($raw)||strlen($raw)>33+37*self::SUBJECT_LIMIT||!preg_match('/^([a-f0-9]{32}):([a-f0-9,-]*)$/D',$raw,$m)){return $blocked;}
            $ids=$m[2]===''?[]:explode(',',$m[2]);
            if(count($ids)>self::SUBJECT_LIMIT||count(array_unique($ids))!==count($ids)){return $blocked;}
            foreach($ids as $id){if(!Subscribers::valid_id($id)){return $blocked;}}
            $sorted=$ids;sort($sorted,SORT_STRING);if($sorted!==$ids){return $blocked;}
            return ['state'=>'ready','revision'=>$m[1],'ids'=>$ids];
        }finally{$db->suppress_errors($p);}
    }
    public static function subject_permits_removal($db,string $id): bool {
        $s=self::subjects($db);
        return Subscribers::valid_id($id)&&$s['state']==='ready'&&!in_array($id,$s['ids'],true);
    }
    public static function change_subject($db,string $id,bool $enable,string $revision,bool $ack) {
        if(!Access::can(Access::SETUP)||!Access::can(Access::PRIVACY)||!$ack||!Subscribers::valid_id($id)||!preg_match('/^(new|[a-f0-9]{32})$/D',$revision)){return new \WP_Error('hold_confirmation');}
        $p=$db->suppress_errors(true);$markers=new SuppressionKeys($db);$started=false;$done=false;
        try{
            if(!$markers->acquire()){return new \WP_Error('hold_busy');}
            $old=self::subjects($db);
            if($old['state']!=='ready'){return new \WP_Error('hold_storage');}
            if(!hash_equals($old['revision'],$revision)||in_array($id,$old['ids'],true)===$enable){return new \WP_Error('hold_changed');}
            // Check the existing synthetic record under the same lock as deletion.
            $table=$db->prefix.'yt_news_subscribers';
            if(!preg_match('/^[A-Za-z0-9_]{1,64}$/D',$table)){return new \WP_Error('hold_storage');}
            $row=$db->get_row($db->prepare('SELECT email,status,canonical_key FROM `'.$table.'` WHERE id=%s',$id),ARRAY_A);
            if(!is_array($row)||$db->last_error!==''||!in_array($row['status'],['unverified','review','suppressed'],true)||!str_ends_with(strtolower($row['email']),'.invalid')||Subscribers::canonical($row['email'])!==$row['email']||!hash_equals(hash('sha256',$row['email']),$row['canonical_key'])){return new \WP_Error('request_subject');}
            $ids=$old['ids'];
            if($enable){
                if(count($ids)>=self::SUBJECT_LIMIT){return new \WP_Error('subject_hold_limit');}
                $ids[]=$id;
            }else{$ids=array_values(array_diff($ids,[$id]));}
            sort($ids,SORT_STRING);
            try{$rev=bin2hex(random_bytes(16));}catch(\Exception $e){return new \WP_Error('hold_storage');}
            $site=self::state($db);
            if($site['state']==='blocked'||!self::options_transactional($db)||AuditTrail::status($db)!=='ready'){return new \WP_Error('hold_audit_unavailable');}
            if($db->query('START TRANSACTION')===false){return new \WP_Error('hold_storage');}$started=true;
            $before=$old['revision']==='new'?'':$old['revision'].':'.implode(',',$old['ids']);
            if(!self::store($db,self::SUBJECT_OPTION,$before,$rev.':'.implode(',',$ids))||self::subjects($db)!==['state'=>'ready','revision'=>$rev,'ids'=>$ids]){return new \WP_Error('hold_storage');}
            $active=count($ids)+($site['state']==='active'?1:0);
            if(!AuditTrail::record_hold($db,$enable?'subject_hold_enabled':'subject_hold_released',$active)){return new \WP_Error('hold_audit_unavailable');}
            $done=$db->query('COMMIT')!==false;
            return $done?true:new \WP_Error('hold_uncertain');
        }finally{
            if($started&&!$done){$db->query('ROLLBACK');}
            if($started){self::clear_cache(self::SUBJECT_OPTION);}
            $markers->release();$db->suppress_errors($p);
        }
    }
}
