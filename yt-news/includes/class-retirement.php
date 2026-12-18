<?php
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/** Explicit offline synthetic retirement. SQL only; never unlink a private key or delete a WP role. */
final class Retirement
{
    const ROW_ORDER = [
        'yt_news_consent_test','yt_news_local_consent','yt_news_legacy_fixture',
        'yt_news_privacy_requests','yt_news_privacy_audit','yt_news_request_budget',
        'yt_news_memberships','yt_news_subscribers','yt_news_purposes','yt_news_lists',
    ];
    const OPTIONS = [
        'yt_news_foundation_state','yt_news_subscriber_schema','yt_news_purpose_schema',
        'yt_news_consent_test_schema','yt_news_local_consent_schema','yt_news_legacy_fixture_schema',
        'yt_news_request_budget_schema','yt_news_privacy_request_schema','yt_news_privacy_audit_schema',
        'yt_news_suppression_key_v1','yt_news_contact_page','yt_news_expiry_housekeeping_enabled',
        'yt_news_expiry_housekeeping_last','yt_news_retention_hold_v1','yt_news_subject_holds_v1',
        'yt_news_retention_policy_v1',
    ];
    private static function name(string $name): bool {return preg_match('/^[A-Za-z0-9_]{1,64}$/D',$name)===1;}
    private function __construct() {}
    /** Reject triggers, foreign-key cascades, and any non-InnoDB target before writing. */
    public static function safe_table($db,string $name): bool {
        if(!self::name($name)){return false;}
        $e=$db->get_var($db->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$name));
        if($db->last_error!==''||!is_string($e)||strcasecmp($e,'InnoDB')!==0){return false;}
        $t=$db->get_var($db->prepare('SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND EVENT_OBJECT_TABLE=%s',$name));
        if($db->last_error!==''||(string)$t!=='0'){return false;}
        $f=$db->get_var($db->prepare('SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE (TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s AND REFERENCED_TABLE_NAME IS NOT NULL) OR (REFERENCED_TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_NAME=%s)',$name,$name));
        return $db->last_error===''&&(string)$f==='0';
    }
    /** Exact raw inventory, bound to the approved plan. No values are returned to CLI output. */
    public static function inventory($db): ?array {
        if(!self::safe_table($db,$db->options)){return null;}
        $rows=$db->get_results($db->prepare('SELECT option_name,option_value,autoload FROM `'.$db->options.'` WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s ORDER BY option_name LIMIT 32',
            $db->esc_like('yt_news_').'%',
            $db->esc_like('_transient_yt_news_').'%',
            $db->esc_like('_transient_timeout_yt_news_').'%'),ARRAY_A);
        if(!is_array($rows)||$db->last_error!==''||count($rows)>count(self::OPTIONS)){return null;}
        $out=[];
        foreach($rows as $r){
            $name=$r['option_name']??null;
            if(!is_string($name)||!in_array($name,self::OPTIONS,true)||isset($out[$name])||!is_string($r['option_value']??null)||strlen($r['option_value'])>65536||!is_string($r['autoload']??null)){return null;}
            $out[$name]=[$r['option_value'],$r['autoload']];
        }
        ksort($out,SORT_STRING);
        return isset($out[Foundation::STATE])?$out:null;
    }
    /** No state-changing call: bind the exact inventory to the recovery checkpoint. */
    public static function plan($db,array $snapshot,array $inventory): ?array {
        if(!is_string($snapshot['checkpoint']??null)||!preg_match('/^[a-f0-9]{64}$/D',$snapshot['checkpoint'])||($snapshot['fixture_reset_eligible']??false)!==true||!in_array($snapshot['key_status']??'', ['ready','uninitialized'],true)||!isset($inventory[Foundation::STATE])||!isset($snapshot['counts'])||!is_array($snapshot['counts'])||array_diff(array_keys($snapshot['counts']),self::ROW_ORDER)||array_diff(self::ROW_ORDER,array_keys($snapshot['counts']))){return null;}
        if(($snapshot['key_status']==='ready')!==isset($inventory[SuppressionKeys::STATE])){return null;}
        foreach(self::ROW_ORDER as $suffix){
            $n=$snapshot['counts'][$suffix];
            if($n!==null&&(!is_int($n)||$n<0||$n>Recovery::ROW_LIMIT||!self::safe_table($db,$db->prefix.$suffix))){return null;}
        }
        $retained=[Foundation::STATE];
        if(isset($inventory[SuppressionKeys::STATE])){$retained[]=SuppressionKeys::STATE;}
        return ['format'=>'yt-news-retirement-v1','table_rows'=>$snapshot['counts'],
            'remove_options'=>array_values(array_diff(array_keys($inventory),$retained)),
            'retain_options'=>$retained,'private_key'=>$snapshot['key_status']==='ready'?'retain_in_protected_custody':'uninitialized',
            'confirmation'=>hash_hmac('sha256',serialize(['ytnews-retirement-v1',$snapshot['checkpoint'],$inventory]),wp_salt('auth'))];
    }
    /** Called only by Recovery inside its offline gate, marker lock, and SQL transaction. */
    public static function apply($db,array $plan,array $inventory): ?int {
        if(!defined('WP_CLI')||!WP_CLI||!defined('YT_NEWS_ALLOW_TEST_RETIREMENT')||YT_NEWS_ALLOW_TEST_RETIREMENT!==true||is_multisite()||!in_array(wp_get_environment_type(),['local','staging'],true)||!Access::can(Access::SETUP)||!Access::can(Access::PRIVACY)||!Access::can(Access::ACTIVITY)||!ExpiryMaintenance::quiescent()||Foundation::retired()){return null;}
        $current=self::inventory($db);
        if($current!==$inventory||array_diff(array_keys($plan['table_rows']),self::ROW_ORDER)||array_diff(self::ROW_ORDER,array_keys($plan['table_rows']))){return null;}
        $expected_remove=array_values(array_diff(array_keys($inventory),[Foundation::STATE,SuppressionKeys::STATE]));
        if($plan['remove_options']!==$expected_remove){return null;}
        $total=0;
        foreach(self::ROW_ORDER as $suffix){
            $n=$plan['table_rows'][$suffix];
            if($n===null){continue;}
            $table=$db->prefix.$suffix;
            if(!is_int($n)||$n<0||$n>Recovery::ROW_LIMIT||!self::safe_table($db,$table)){return null;}
            if($db->query('DELETE FROM `'.$table.'`')!==$n||$db->last_error!==''){return null;}
            if((string)$db->get_var('SELECT COUNT(*) FROM `'.$table.'`')!=='0'||$db->last_error!==''){return null;}
            $total+=$n;
        }
        foreach($expected_remove as $option){
            if(!in_array($option,self::OPTIONS,true)){return null;}
            $changed=$db->query($db->prepare('DELETE FROM `'.$db->options.'` WHERE option_name=%s AND BINARY option_value=%s AND BINARY autoload=%s',$option,$inventory[$option][0],$inventory[$option][1]));
            if($changed!==1||$db->last_error!==''){return null;}
        }
        $state=['schema'=>Foundation::SCHEMA,'phase'=>'retired','dispatch_inhibited'=>true,'reason'=>'synthetic_retirement'];
        $raw=serialize($state);
        $changed=$db->query($db->prepare('UPDATE `'.$db->options.'` SET option_value=%s,autoload=%s WHERE option_name=%s AND BINARY option_value=%s AND BINARY autoload=%s',$raw,'no',Foundation::STATE,$inventory[Foundation::STATE][0],$inventory[Foundation::STATE][1]));
        if($changed!==1||$db->last_error!==''){return null;}
        $expected=array_intersect_key($inventory,array_flip([Foundation::STATE,SuppressionKeys::STATE]));
        $expected[Foundation::STATE]=[$raw,'no'];
        return self::inventory($db)===$expected?$total:null;
    }
    public static function clear_cache(): void {
        foreach(self::OPTIONS as $option){wp_cache_delete($option,'options');}
        wp_cache_delete('alloptions','options');wp_cache_delete('notoptions','options');
    }
}
