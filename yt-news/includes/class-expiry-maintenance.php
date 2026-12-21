<?php
namespace YTNews;
if (!defined('ABSPATH')) { exit; }

/** Optional, bounded WP-Cron housekeeping. Never deletes profiles or activates delivery. */
final class ExpiryMaintenance {
    const HOOK='yt_news_expiry_housekeeping';
    const OPTION='yt_news_expiry_housekeeping_enabled';
    const LAST='yt_news_expiry_housekeeping_last';
    private static bool $running=false;

    public static function enabled(): bool {return !is_multisite()&&get_option(self::OPTION,'disabled')==='enabled';}
    public static function quiescent(): bool {return !is_multisite()&&get_option(self::OPTION,'disabled')==='disabled'&&wp_next_scheduled(self::HOOK)===false;}
    /** Only the actual scheduled callback may use the internal expiry-only privilege. */
    public static function running(): bool {return self::$running&&self::enabled()&&wp_doing_cron()&&doing_action(self::HOOK);}
    private static function allowed(): bool {return Access::can(Access::SETUP)&&Access::can(Access::PRIVACY)&&!is_multisite();}
    private static function error(string $code): \WP_Error {return new \WP_Error($code,__('Expiry housekeeping could not be completed.','yt-news'));}
    private static function lock($db): string {return 'ytnews_expiry_'.substr(hash('sha256',DB_NAME.':'.$db->prefix),0,44);}
    private static function acquire($db): bool {return (string)$db->get_var($db->prepare('SELECT GET_LOCK(%s,0)',self::lock($db)))==='1'&&$db->last_error==='';}
    private static function release($db): void {$db->get_var($db->prepare('SELECT RELEASE_LOCK(%s)',self::lock($db)));}
    private static function persist(string $next): bool {update_option(self::OPTION,$next,false);return get_option(self::OPTION,'disabled')===$next;}

    public static function register(): void {
        add_action(self::HOOK,[self::class,'run']);
        add_action('admin_post_yt_news_expiry_setting',[self::class,'post']);
    }
    public static function configure($db,bool $enable) {
        if(!self::allowed()){return self::error('forbidden');}
        $previous=$db->suppress_errors(true);$locked=false;
        try{
            $locked=self::acquire($db);if(!$locked){return self::error('busy');}
            if(!$enable){
                // Disable the callback first, even if removing its scheduled event fails.
                if(!self::persist('disabled')){return self::error('setting');}
                $cleared=wp_clear_scheduled_hook(self::HOOK,[],true);
                return is_int($cleared)&&$cleared>=0?true:self::error('unschedule');
            }
            // Deliberate opt-in only after the actual local foundation is ready.
            $foundation=new Foundation($db);$sub=new Subscribers($db,$foundation);
            if(!$sub->readiness()['ready']){return self::error('not_ready');}
            $created=false;
            if(wp_next_scheduled(self::HOOK)===false){
                if(wp_schedule_event(time()+300,'hourly',self::HOOK,[],true)!==true){return self::error('schedule');}
                $created=true;
            }
            if(wp_get_schedule(self::HOOK)!=='hourly'){
                if($created){wp_clear_scheduled_hook(self::HOOK,[],true);}
                return self::error('schedule');
            }
            if(!self::persist('enabled')){
                if($created){wp_clear_scheduled_hook(self::HOOK,[],true);}
                return self::error('setting');
            }
            return true;
        }finally{if($locked){self::release($db);}$db->suppress_errors($previous);}
    }
    public static function post(): void {
        if(($_SERVER['REQUEST_METHOD']??'')!=='POST'||!self::allowed()){wp_die(esc_html__('Permission denied.','yt-news'),'', ['response'=>403]);}
        check_admin_referer('yt_news_expiry_setting');
        $next=isset($_POST['expiry'])&&is_string($_POST['expiry'])?wp_unslash($_POST['expiry']):'';
        global $wpdb;
        $result=in_array($next,['enable','disable'],true)?self::configure($wpdb,$next==='enable'):self::error('invalid');
        wp_safe_redirect(add_query_arg('expiry_result',is_wp_error($result)?$result->get_error_code():$next.'d',admin_url('admin.php?page=yt-news-settings&section=retention')));exit;
    }
    /** No authorization changes outside the three fixed expiry operations and no email. */
    public static function run(): void {
        if(self::$running||!self::enabled()||!wp_doing_cron()||!doing_action(self::HOOK)){return;}
        global $wpdb;
        $previous=$wpdb->suppress_errors(true);$locked=false;
        try{
            $locked=self::acquire($wpdb);if(!$locked||!self::enabled()){return;}
            self::$running=true;
            $out=['utc'=>gmdate('Y-m-d H:i:s'),'state'=>'attention','privacy'=>null,'consent'=>null,'risk'=>null];
            try{
                $f=new Foundation($wpdb);$sub=new Subscribers($wpdb,$f);
                if($sub->readiness()['ready']){
                    $requests=new PrivacyRequests($wpdb,$sub);
                    // Each successful bounded operation commits independently. Unknown/failed storage stops the remainder.
                    foreach(['privacy'=>'close_expired','consent'=>'close_expired_consent','risk'=>'cleanup_expired_risk'] as $key=>$method){
                        if(!self::running()){break;}
                        $n=$requests->$method();
                        if(!is_int($n)||$n<0||$n>['privacy'=>100,'consent'=>200,'risk'=>64][$key]){break;}
                        $out[$key]=$n;
                    }
                    if($out['privacy']!==null&&$out['consent']!==null&&$out['risk']!==null){$out['state']='complete';}
                }
            }catch(\Throwable $e){/* Fixed redacted status only; never record exception or SQL text. */}
            finally{self::$running=false;}
            update_option(self::LAST,$out,false);
        }finally{self::$running=false;if($locked){self::release($wpdb);}$wpdb->suppress_errors($previous);}
    }
    /** Deactivation disarms the callback and removes only its own event. Re-enable explicitly. */
    public static function deactivate(): void {self::persist('disabled');wp_clear_scheduled_hook(self::HOOK,[],true);}
    public static function report(): array {
        $raw=get_option(self::OPTION,'disabled');$next=wp_next_scheduled(self::HOOK);$enabled=self::enabled();
        $last=get_option(self::LAST,[]);$valid=is_array($last)&&array_keys($last)===['utc','state','privacy','consent','risk']&&is_string($last['utc'])&&in_array($last['state'],['complete','attention'],true);
        if($valid){
            $date=\DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$last['utc'],new \DateTimeZone('UTC'));
            $valid=$date!==false&&$date->format('Y-m-d H:i:s')===$last['utc']&&$date->getTimestamp()<=time()+60;
            foreach(['privacy'=>100,'consent'=>200,'risk'=>64] as $k=>$max){$v=$last[$k];if($v===null){if($last['state']==='complete'){$valid=false;}}elseif(!is_int($v)||$v<0||$v>$max){$valid=false;}}
        }
        $state='disabled';
        if(!in_array($raw,['enabled','disabled'],true)||is_multisite()||(!$enabled&&$next!==false)||($enabled&&($next===false||wp_get_schedule(self::HOOK)!=='hourly'))||($last!==[]&&!$valid)){$state='attention';}
        elseif($enabled){$state=($valid&&($last['state']!=='complete'||$date->getTimestamp()<time()-10800))||$next<time()-3600?'attention':($valid?'ready':'waiting');}
        return ['state'=>$state,'enabled'=>$enabled,'scheduled'=>$next!==false,'next'=>is_int($next)&&$next>0?$next:null,'last'=>$valid?$last:null];
    }
    public static function settings(): void {
        if(!self::allowed()){return;}
        $r=self::report();$code=isset($_GET['expiry_result'])&&is_string($_GET['expiry_result'])?sanitize_key(wp_unslash($_GET['expiry_result'])):'';
        echo '<section style="max-width:760px;background:#fff;border:1px solid #dcdcde;border-radius:6px;padding:20px;margin-top:16px"><h2 style="margin-top:0">'.esc_html__('Automatic expiry housekeeping','yt-news').'</h2>';
        if(in_array($code,['enabled','disabled'],true)){echo '<div class="notice notice-success inline"><p>'.esc_html($code==='enabled'?__('Hourly expiry housekeeping enabled.','yt-news'):__('Automatic expiry housekeeping disabled.','yt-news')).'</p></div>';}
        elseif($code!==''){echo '<div class="notice notice-warning inline"><p>'.esc_html__('The setting or schedule could not be fully confirmed. Review its current status before trying again.','yt-news').'</p></div>';}
        echo '<p>'.esc_html__('Once enabled, WordPress periodically clears expired test confirmation codes, temporary references in expired privacy requests and expired request-protection slots. Subscriber profiles, consent history, active request limits, retention holds and suppression records are not removed. No email is sent.','yt-news').'</p>';
        $labels=['disabled'=>__('Disabled','yt-news'),'waiting'=>__('Enabled — waiting for first run','yt-news'),'ready'=>__('Enabled — last run completed','yt-news'),'attention'=>__('Needs attention — check schedule or last result','yt-news')];
        echo '<p><strong>'.esc_html($labels[$r['state']]).'</strong></p>';
        if($r['next']!==null){echo '<p>'.esc_html__('Next scheduled time (UTC):','yt-news').' '.esc_html(gmdate('Y-m-d H:i:s',$r['next'])).'</p>';}
        if($r['last']!==null){$l=$r['last'];echo '<p>'.esc_html__('Last recorded run (UTC):','yt-news').' '.esc_html($l['utc']).' — '.esc_html($l['state']==='complete'?__('Completed','yt-news'):__('Not fully confirmed','yt-news')).'</p><ul>';
            foreach(['privacy'=>__('Expired privacy requests closed','yt-news'),'consent'=>__('Expired consent requests closed','yt-news'),'risk'=>__('Expired protection slots removed','yt-news')] as $k=>$label){echo '<li>'.esc_html($label).': '.esc_html($l[$k]===null?__('Not confirmed','yt-news'):(string)$l[$k]).'</li>';}
            echo '</ul>';}
        echo '<p class="description">'.esc_html__('Off by default. WordPress scheduling depends on site traffic or the host scheduler; the displayed time is not a guarantee of execution. Disable before a recovery checkpoint or offline backup.','yt-news').'</p>';
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="yt_news_expiry_setting">';wp_nonce_field('yt_news_expiry_setting');
        if(!$r['enabled']||$r['state']==='attention'){echo '<button class="button button-primary" type="submit" name="expiry" value="enable">'.esc_html($r['enabled']?__('Check or restore hourly schedule','yt-news'):__('Enable hourly housekeeping','yt-news')).'</button> ';}
        if($r['enabled']||$r['scheduled']){echo '<button class="button" type="submit" name="expiry" value="disable">'.esc_html__('Disable housekeeping','yt-news').'</button>';}
        echo '</form></section>';
    }
}
