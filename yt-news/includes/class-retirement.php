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
        'yt_news_foundation_state','yt_news_first_newsletter_v1','yt_news_subscriber_schema','yt_news_purpose_schema',
        'yt_news_consent_test_schema','yt_news_local_consent_schema','yt_news_legacy_fixture_schema',
        'yt_news_request_budget_schema','yt_news_privacy_request_schema','yt_news_privacy_audit_schema',
        'yt_news_suppression_key_v1','yt_news_contact_page','yt_news_expiry_housekeeping_enabled',
        'yt_news_expiry_housekeeping_last','yt_news_retention_hold_v1','yt_news_subject_holds_v1',
        'yt_news_retention_policy_v1','yt_news_marker_review_v1','yt_news_test_receipts_v1',
        'yt_news_delivery_budget_v1','yt_news_newsletter_worker_v1',
    ];
    private static function name(string $name): bool {return preg_match('/^[A-Za-z0-9_]{1,64}$/D',$name)===1;}
    private function __construct() {}
    /** Restrict every offline write, including any wpdb replay, to its original MySQL session. */
    public static function session_condition(string $id): string {
        if(!preg_match('/^[1-9][0-9]{0,19}$/D',$id)||DB_NAME===''){return '0=1';}
        return 'CONNECTION_ID()='.$id.' AND BINARY DATABASE()=0x'.bin2hex(DB_NAME);
    }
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
    public static function inventory($db,bool $lock=false): ?array {
        if(!self::safe_table($db,$db->options)){return null;}
        $rows=$db->get_results($db->prepare('SELECT option_name,option_value,autoload FROM `'.$db->options.'` WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s ORDER BY option_name LIMIT 32'.($lock?' FOR UPDATE':''),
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
            'confirmation'=>hash_hmac('sha256',serialize(['ytnews-retirement-v2',DB_HOST,DB_NAME,home_url('/'),get_current_user_id(),wp_get_environment_type(),$snapshot['checkpoint'],$inventory]),wp_salt('auth'))];
    }
    public static function clear_cache(): void {
        foreach(self::OPTIONS as $option){wp_cache_delete($option,'options');}
        wp_cache_delete('alloptions','options');wp_cache_delete('notoptions','options');
    }
}
