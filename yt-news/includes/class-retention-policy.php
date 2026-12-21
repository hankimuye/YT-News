<?php
namespace YTNews;
if (!defined('ABSPATH')) { exit; }

/** Review periods, not legal determinations or authorization to release a suppression marker. */
final class RetentionPolicy {
    const OPTION='yt_news_retention_policy_v1';
    const DEFAULTS=['pending_days'=>30,'ended_months'=>24,'suppression_months'=>12,'privacy_months'=>12];
    const BOUNDS=['pending_days'=>[7,30],'ended_months'=>[1,24],'suppression_months'=>[1,12],'privacy_months'=>[1,12]];
    private static function allowed(): bool {return !is_multisite()&&Access::can(Access::SETUP)&&Access::can(Access::PRIVACY);}
    private static function error(string $code): \WP_Error {return new \WP_Error($code,__('Retention policy could not be saved.','yt-news'));}
    private static function name_ok($db): bool {return is_string($db->options)&&preg_match('/^[A-Za-z0-9_]{1,64}$/D',$db->options)===1;}
    public static function valid(array $values): bool {
        if(array_keys($values)!==array_keys(self::DEFAULTS)){return false;}
        foreach(self::BOUNDS as $name=>[$min,$max]){if(!is_int($values[$name])||$values[$name]<$min||$values[$name]>$max){return false;}}
        return true;
    }
    public static function input(array $form): ?array {
        $values=[];
        foreach(self::BOUNDS as $name=>[$min,$max]){
            $raw=$form[$name]??null;
            if(!is_string($raw)||!preg_match('/^[1-9][0-9]?$/D',$raw)){return null;}
            $values[$name]=(int)$raw;
        }
        return self::valid($values)?$values:null;
    }
    private static function raw($db): ?array {
        if(is_multisite()||!self::name_ok($db)){return null;}
        $p=$db->suppress_errors(true);
        try{
            $r=$db->get_row($db->prepare('SELECT option_value FROM `'.$db->options.'` WHERE option_name=%s',self::OPTION),ARRAY_A);
            if($db->last_error!==''){return null;}
            if($r===null){return ['raw'=>null,'values'=>self::DEFAULTS,'revision'=>hash('sha256','yt-news-retention-default-v1')];}
            $raw=is_array($r)?($r['option_value']??null):null;
            if(!is_string($raw)||strlen($raw)>512){return null;}
            $decoded=json_decode($raw,true);
            if(!is_array($decoded)||array_keys($decoded)!==['version','revision','values']||$decoded['version']!==1||!is_string($decoded['revision'])||!preg_match('/^[a-f0-9]{32}$/D',$decoded['revision'])||!is_array($decoded['values'])||!self::valid($decoded['values'])){return null;}
            return ['raw'=>$raw,'values'=>$decoded['values'],'revision'=>hash('sha256','yt-news-retention-v1:'.$raw)];
        }finally{$db->suppress_errors($p);}
    }
    /** Direct DB read: policy used by reviewed removal must not be a cached stale option. */
    public static function read($db): ?array {
        $s=self::raw($db);return $s===null?null:['values'=>$s['values'],'revision'=>$s['revision']];
    }
    private static function months(\DateTimeImmutable $now,int $months): string {
        // Clamp the date at end-of-month instead of rolling into the following month.
        $base=$now->setDate((int)$now->format('Y'),(int)$now->format('n'),1)->modify('-'.$months.' months');
        return $base->setDate((int)$base->format('Y'),(int)$base->format('n'),min((int)$now->format('j'),(int)$base->format('t')))->format('Y-m-d H:i:s');
    }
    public static function cutoffs(array $values,?\DateTimeImmutable $now=null): ?array {
        if(!self::valid($values)){return null;}
        $utc=new \DateTimeZone('UTC');$now=($now??new \DateTimeImmutable('now',$utc))->setTimezone($utc);
        return ['pending'=>$now->modify('-'.$values['pending_days'].' days')->format('Y-m-d H:i:s'),'ended'=>self::months($now,$values['ended_months']),'suppression'=>self::months($now,$values['suppression_months']),'privacy'=>self::months($now,$values['privacy_months'])];
    }
    public static function change($db,array $values,string $revision,bool $ack) {
        if(!self::allowed()||!$ack||!self::valid($values)||!preg_match('/^[a-f0-9]{64}$/D',$revision)){return self::error('policy_confirmation');}
        $p=$db->suppress_errors(true);$markers=new SuppressionKeys($db);$started=false;$done=false;
        try{
            if(!$markers->acquire()){return self::error('policy_busy');}
            $old=self::raw($db);if($old===null){return self::error('policy_storage');}
            if(!hash_equals($old['revision'],$revision)){return self::error('policy_changed');}
            if($old['values']===$values){return true;}
            $engine=$db->get_var($db->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$db->options));
            if($db->last_error!==''||!is_string($engine)||strcasecmp($engine,'InnoDB')!==0||AuditTrail::status($db)!=='ready'){return self::error('policy_audit');}
            try{$new=json_encode(['version'=>1,'revision'=>bin2hex(random_bytes(16)),'values'=>$values],JSON_THROW_ON_ERROR);}catch(\Throwable $e){return self::error('policy_storage');}
            if($db->query('START TRANSACTION')===false){return self::error('policy_storage');}$started=true;
            if($old['raw']===null){$written=$db->insert($db->options,['option_name'=>self::OPTION,'option_value'=>$new,'autoload'=>'no'],['%s','%s','%s']);}
            else{$written=$db->query($db->prepare('UPDATE `'.$db->options.'` SET option_value=%s,autoload=%s WHERE option_name=%s AND BINARY option_value=%s',$new,'no',self::OPTION,$old['raw']));}
            if($written!==1||$db->last_error!==''||(self::raw($db)['raw']??null)!==$new){return self::error('policy_storage');}
            if(!AuditTrail::record($db,'retention_policy_changed',1)){return self::error('policy_audit');}
            $done=$db->query('COMMIT')!==false;
            return $done?true:self::error('policy_uncertain');
        }finally{
            if($started&&!$done){$db->query('ROLLBACK');}
            if($started){wp_cache_delete(self::OPTION,'options');wp_cache_delete('alloptions','options');wp_cache_delete('notoptions','options');}
            $markers->release();$db->suppress_errors($p);
        }
    }
    public static function register(): void {add_action('admin_post_yt_news_retention_policy',[self::class,'post']);}
    public static function post(): void {
        if(($_SERVER['REQUEST_METHOD']??'')!=='POST'||!self::allowed()){wp_die(esc_html__('Permission denied.','yt-news'),'', ['response'=>403]);}
        check_admin_referer('yt_news_retention_policy');
        $values=self::input(wp_unslash($_POST));$rev=isset($_POST['revision'])&&is_string($_POST['revision'])?wp_unslash($_POST['revision']):'';
        global $wpdb;
        $r=$values===null?self::error('policy_confirmation'):self::change($wpdb,$values,$rev,isset($_POST['ack'])&&$_POST['ack']==='yes');
        wp_safe_redirect(add_query_arg('policy_result',is_wp_error($r)?$r->get_error_code():'saved',admin_url('admin.php?page=yt-news-settings&section=retention')));exit;
    }
    public static function settings($db): void {
        if(!self::allowed()){return;}
        $s=self::read($db);$result=isset($_GET['policy_result'])&&is_string($_GET['policy_result'])?sanitize_key(wp_unslash($_GET['policy_result'])):'';
        echo '<section style="max-width:760px;background:#fff;border:1px solid #dcdcde;border-radius:6px;padding:20px;margin-top:16px"><h2 style="margin-top:0">'.esc_html__('Retention review periods','yt-news').'</h2>';
        if($result==='saved'){echo '<div class="notice notice-success inline"><p>'.esc_html__('Review periods saved. No records removed.','yt-news').'</p></div>';}
        elseif($result!==''){
            $message=match($result){'policy_changed'=>__('The policy changed. Review the current values before saving again.','yt-news'),'policy_audit'=>__('Changes require an available privacy journal. Open Reports to enable it or review its capacity.','yt-news'),'policy_busy'=>__('Another privacy operation is in progress. Try again later.','yt-news'),default=>__('The settings could not be confirmed. Review the periods and storage before trying again.','yt-news')};
            echo '<div class="notice notice-warning inline"><p>'.esc_html($message).'</p></div>';}
        echo '<p>'.esc_html__('These periods flag old test records for review. Only the unused-test-address preview uses its shorter age threshold for separately confirmed removal. Nothing is deleted by saving this form, and suppression is never automatically released.','yt-news').'</p>';
        if($s===null){echo '<p><strong>'.esc_html__('Policy unreadable. Review and unused-address removal are blocked; contact the site administrator.','yt-news').'</strong></p></section>';return;}
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="yt_news_retention_policy"><input type="hidden" name="revision" value="'.esc_attr($s['revision']).'">';wp_nonce_field('yt_news_retention_policy');
        $labels=['pending_days'=>__('Unconfirmed test profiles (days)','yt-news'),'ended_months'=>__('Recorded withdrawals (months)','yt-news'),'suppression_months'=>__('Suppression records (months)','yt-news'),'privacy_months'=>__('Closed privacy requests (months)','yt-news')];
        echo '<table class="form-table">';foreach(self::BOUNDS as $k=>[$min,$max]){printf('<tr><th scope="row"><label for="yt-news-%s">%s</label></th><td><input type="number" id="yt-news-%s" name="%s" required min="%d" max="%d" step="1" value="%d"> <span class="description">%s</span></td></tr>',esc_attr($k),esc_html($labels[$k]),esc_attr($k),esc_attr($k),$min,$max,$s['values'][$k],esc_html(sprintf(__('%1$d–%2$d; default %3$d','yt-news'),$min,$max,self::DEFAULTS[$k])));}
        echo '</table><p><label><input type="checkbox" name="ack" value="yes" required> '.esc_html__('I confirm these review periods. No hold or suppression is released.','yt-news').'</label></p>';
        submit_button(__('Save review periods','yt-news'));echo '</form><p><a href="'.esc_url(admin_url('admin.php?page=yt-news-privacy')).'">'.esc_html__('Review old records','yt-news').'</a></p></section>';
    }
}
