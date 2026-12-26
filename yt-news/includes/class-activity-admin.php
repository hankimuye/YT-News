<?php
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/** Redacted workflow history and restricted privacy journal setup. */
final class ActivityAdmin
{
    const LIMIT=50;
    public function __construct(private $db,private Subscribers $sub){}
    private function allowed(): bool { return Access::can(Access::ACTIVITY); }
    public function register(): void {
        add_action('admin_menu',[$this,'menu'],60);
        add_action('admin_post_yt_news_audit_init',[$this,'initialize']);
        add_action('admin_post_yt_news_audit_cleanup',[$this,'cleanup']);
    }
    public function initialize(): void {
        if(!$this->allowed()||!Access::can(Access::SETUP)||!Access::can(Access::PRIVACY)){wp_die(esc_html__('Permission denied.','yt-news'),'', ['response'=>403]);}
        if(($_SERVER['REQUEST_METHOD']??'')!=='POST'){wp_die(esc_html__('Invalid request.','yt-news'),'', ['response'=>405]);}
        check_admin_referer('yt_news_audit_init');
        $ok=$this->sub->readiness()['ready']&&AuditTrail::initialize($this->db);
        wp_safe_redirect(add_query_arg(['page'=>'yt-news-activity','journal'=>$ok?'ready':'blocked'],admin_url('admin.php')));exit;
    }
    public function cleanup(): void {
        if(!$this->allowed()||!Access::can(Access::SETUP)||!Access::can(Access::PRIVACY)){wp_die(esc_html__('Permission denied.','yt-news'),'', ['response'=>403]);}
        if(($_SERVER['REQUEST_METHOD']??'')!=='POST'){wp_die(esc_html__('Invalid request.','yt-news'),'', ['response'=>405]);}
        check_admin_referer('yt_news_audit_cleanup');
        $r=$this->sub->readiness()['ready']?AuditTrail::cleanup($this->db,isset($_POST['ack'])&&$_POST['ack']==='yes'):new \WP_Error('journal_storage');
        $result=is_wp_error($r)?$r->get_error_code():($r===0?'journal_empty':'journal_cleaned');
        wp_safe_redirect(add_query_arg(['page'=>'yt-news-activity','journal'=>$result],admin_url('admin.php')));exit;
    }
    private function retention(): void {
        if(!Access::can(Access::SETUP)||!Access::can(Access::PRIVACY)){return;}
        $summary=AuditTrail::retention_summary($this->db);
        if($summary===false){echo '<p>'.esc_html__('Journal retention counts unavailable.','yt-news').'</p>';return;}
        echo '<h3>'.esc_html__('Journal retention','yt-news').'</h3>';
        printf('<p>%s</p>',esc_html(sprintf(__('%1$s of %2$s journal entries are at least 90 days old.','yt-news'),number_format_i18n($summary['eligible']),number_format_i18n($summary['total']))));
        if($summary['total']>=AuditTrail::LIMIT){echo '<p><strong>'.esc_html__('Ordinary journal capacity reached. Erasure, correction and unused-profile removal are blocked until space is available. Hold releases have reserved capacity.','yt-news').'</strong></p>';}
        if(!RetentionHold::permits_removal($this->db)){
            echo '<p><strong>'.esc_html__('Removal paused by retention hold or unavailable hold status.','yt-news').'</strong> <a href="'.esc_url(admin_url('admin.php?page=yt-news-privacy')).'">'.esc_html__('Open Privacy','yt-news').'</a></p>';return;
        }
        if(!$summary['eligible']){echo '<p>'.esc_html__('No old entries to remove.','yt-news').'</p>';return;}
        echo '<p>'.esc_html__('Remove up to 100 old journal entries. Subscriber data, consent, requests, blocks and backups stay unchanged.','yt-news').'</p>';
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="yt_news_audit_cleanup">';
        wp_nonce_field('yt_news_audit_cleanup');
        echo '<p><label><input type="checkbox" name="ack" value="yes" required> '.esc_html__('I confirm no investigation or retention hold requires keeping these old entries.','yt-news').'</label></p>';
        submit_button(__('Remove old journal entries','yt-news'),'secondary','submit',false);echo '</form>';
    }
    private function journal(): void {
        $state=AuditTrail::status($this->db);
        echo '<section style="background:#fff;border:1px solid #dcdcde;border-radius:6px;padding:20px;margin:16px 0"><h2 style="margin-top:0">'.esc_html__('Privacy journal','yt-news').'</h2>';
        echo '<p>'.esc_html__('The journal lists erasures, address corrections, unused profiles removed and changes to retention settings. It contains no subscriber addresses or tokens.','yt-news').'</p>';
        $notices=[
            'blocked'=>__('The journal could not be enabled. Check storage readiness before retrying.','yt-news'),
            'journal_cleaned'=>__('Old journal entries removed. A cleanup summary was recorded.','yt-news'),
            'journal_empty'=>__('No old journal entries needed removal.','yt-news'),
            'journal_confirmation'=>__('Confirm that no retention hold applies before removing old entries.','yt-news'),
            'retention_hold'=>__('Removal paused by retention hold or unavailable hold status. Open Privacy.','yt-news'),
            'journal_busy'=>__('Another privacy operation is in progress. Try again later.','yt-news'),
            'journal_storage'=>__('Journal cleanup could not be completed. Check storage readiness.','yt-news'),
            'journal_uncertain'=>__('Cleanup outcome uncertain. Review the current counts before trying again.','yt-news')
        ];
        $result=isset($_GET['journal'])&&is_string($_GET['journal'])?sanitize_key(wp_unslash($_GET['journal'])):'';
        if(isset($notices[$result])){echo '<div class="notice '.(in_array($result,['journal_cleaned','journal_empty'],true)?'notice-success':'notice-warning').' inline"><p>'.esc_html($notices[$result]).'</p></div>';}
        if($state==='uninitialized'){
            echo '<p><strong>'.esc_html__('Not enabled','yt-news').'</strong> — '.esc_html__('Enable the journal before making these changes.','yt-news').'</p>';
            if(Access::can(Access::SETUP)&&Access::can(Access::PRIVACY)){
                echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="yt_news_audit_init">';
                wp_nonce_field('yt_news_audit_init');submit_button(__('Enable privacy journal','yt-news'),'primary','submit',false);echo '</form>';
            }
        }elseif($state==='blocked'){
            echo '<p><strong>'.esc_html__('Journal unavailable.','yt-news').'</strong> '.esc_html__('Do not reset existing storage. Contact the site administrator.','yt-news').'</p>';
        }else{
            echo '<p><strong>'.esc_html__('Enabled','yt-news').'</strong></p>';
            $rows=AuditTrail::recent($this->db);
            if($rows===false){echo '<p>'.esc_html__('Journal entries unavailable.','yt-news').'</p>';}
            elseif(!$rows){echo '<p>'.esc_html__('No completed operations recorded yet.','yt-news').'</p>';}
            else{
                $labels=['subscriber_erasure'=>__('Subscriber data erased','yt-news'),'subscriber_correction'=>__('Subscriber email corrected','yt-news'),'marker_review'=>__('Block review recorded','yt-news'),'marker_protected'=>__('Older test block protected','yt-news'),'test_erasure'=>__('Test data erased','yt-news'),'test_correction'=>__('Test email corrected','yt-news'),'unused_cleanup'=>__('Unused test profiles removed','yt-news'),'fixture_reset'=>__('Offline synthetic fixture reset','yt-news'),'retention_policy_changed'=>__('Retention review periods changed','yt-news'),'journal_cleanup'=>__('Old journal entries removed','yt-news'),'site_hold_enabled'=>__('Site retention hold enabled','yt-news'),'site_hold_released'=>__('Site retention hold released','yt-news'),'subject_hold_enabled'=>__('Subscriber retention hold enabled','yt-news'),'subject_hold_released'=>__('Subscriber retention hold released','yt-news')];
                echo '<table class="widefat striped"><thead><tr><th>'.esc_html__('Completed operation','yt-news').'</th><th>'.esc_html__('Recorded (UTC)','yt-news').'</th><th>'.esc_html__('Count','yt-news').'</th></tr></thead><tbody>';
                foreach($rows as $row){printf('<tr><td>%s</td><td>%s</td><td>%s</td></tr>',esc_html($labels[$row['action']]??__('Unrecognized operation','yt-news')),esc_html($this->date_label($row['recorded_at'])),esc_html(number_format_i18n((int)$row['record_count'])));}
                echo '</tbody></table>';
            }
            $this->retention();
        }
        echo '</section>';
    }
    public function menu(): void {
        if(!$this->allowed()){return;}
        $hook=add_submenu_page('yt-news',__('Reports','yt-news'),__('Reports','yt-news'),Access::ACTIVITY,'yt-news-activity',[$this,'page']);
        if(is_string($hook)){
            add_action('load-'.$hook,static function(): void {if(!headers_sent()){nocache_headers();header('Cache-Control: no-store, private, max-age=0');}});
        }
    }
    private function status_label(string $value): string {
        $labels=[
            'pending'=>__('Pending','yt-news'),'verified'=>__('Identity check recorded','yt-news'),
            'confirmed'=>__('Simulation confirmed','yt-news'),'consumed'=>__('Authorization consumed','yt-news'),
            'revoked'=>__('Revoked','yt-news'),'expired'=>__('Expired','yt-news'),'cancelled'=>__('Cancelled','yt-news'),
            'recorded'=>__('Recorded','yt-news'),'reviewed'=>__('Reviewed','yt-news'),
            'visitor'=>__('Visitor link requested','yt-news'),
            'queued'=>__('Queued','yt-news'),'simulated'=>__('Simulated','yt-news'),'skipped'=>__('Skipped','yt-news'),
            'objection'=>__('Objection block','yt-news'),'complaint'=>__('Complaint block','yt-news'),
            'provider_hold'=>__('Provider hold','yt-news'),'uncertain'=>__('Protective hold','yt-news')
        ];
        return $labels[$value]??__('Unrecognized state','yt-news');
    }
    private function local_label(string $kind): string {
        $labels=[
            'intent'=>__('Consent request','yt-news'),'assert'=>__('Simulated agreement','yt-news'),
            'notice'=>__('Test confirmation email','yt-news'),
            'grant'=>__('Simulated confirmation','yt-news'),'withdraw'=>__('List withdrawal','yt-news'),
            'withdraw_all'=>__('Site-wide withdrawal','yt-news'),'hold'=>__('Protective block','yt-news'),
            'legacy_grant'=>__('Reviewed previous consent','yt-news')
        ];
        return $labels[$kind]??__('Unrecognized activity','yt-news');
    }
    private function privacy_label(string $kind): string {
        return match($kind){
            'export'=>__('Data export request','yt-news'),
            'rectify'=>__('Email correction request','yt-news'),
            'erase'=>__('Erasure request','yt-news'),
            default=>__('Unrecognized request','yt-news')
        };
    }
    private function date_label($value): string {
        // Only expected UTC timestamps are displayed. No unexpected database strings.
        return is_string($value)&&preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}$/D',$value)?$value:'—';
    }
    private function rows(string $type) {
        if(!$this->allowed()||!$this->sub->readiness()['ready']){return false;}
        $p=$this->db->suppress_errors(true);
        try{
            // The schema-qualified table helpers return null for never-initialized stores.
            $table=match($type){
                'local'=>LocalConsent::privacy_table($this->db),
                'test'=>ConsentTest::privacy_table($this->db),
                'privacy'=>PrivacyRequests::privacy_table($this->db),
                default=>false
            };
            if($table===null){return null;}
            if(!is_string($table)){return false;}
            // Do not select email, IDs, list labels, actor data, evidence references or digests.
            $sql=match($type){
                'local'=>$this->db->prepare('SELECT kind,state,created_at AS recorded_at,expires_at FROM `'.$table.'` WHERE source=%s AND kind<>%s ORDER BY id DESC LIMIT %d','fixture','probe',self::LIMIT),
                'test'=>$this->db->prepare('SELECT status AS state,COALESCE(confirmed_at,issued_at) AS recorded_at,expires_at FROM `'.$table.'` WHERE status<>%s ORDER BY recorded_at DESC,subscriber_id,list_id,version LIMIT %d','probe',self::LIMIT),
                'privacy'=>$this->db->prepare('SELECT kind,status AS state,COALESCE(closed_at,verified_at,created_at) AS recorded_at,expires_at FROM `'.$table.'` ORDER BY recorded_at DESC,id DESC LIMIT %d',self::LIMIT)
            };
            $rows=$this->db->get_results($sql,ARRAY_A);
            return is_array($rows)&&$this->db->last_error===''?$rows:false;
        }finally{$this->db->suppress_errors($p);}
    }
    private function section(string $type,string $title,string $description): void {
        $rows=$this->rows($type);
        if ($type==='test' && $rows===null && !Foundation::alpha()) { return; }
        echo '<section style="background:#fff;border:1px solid #dcdcde;border-radius:6px;padding:20px;margin:16px 0"><h2 style="margin-top:0">'.esc_html($title).'</h2><p>'.esc_html($description).'</p>';
        if($rows===false){echo '<p>'.esc_html__('Activity unavailable. Check storage readiness.','yt-news').'</p></section>';return;}
        if($rows===null||!$rows){echo '<p>'.esc_html__('No activity recorded yet.','yt-news').'</p></section>';return;}
        echo '<table class="widefat striped"><thead><tr><th scope="col">'.esc_html__('Reports','yt-news').'</th><th scope="col">'.esc_html__('Recorded (UTC)','yt-news').'</th><th scope="col">'.esc_html__('Current status','yt-news').'</th></tr></thead><tbody>';
        $now=gmdate('Y-m-d H:i:s');
        foreach($rows as $row){
            $state=(string)$row['state'];
            if(in_array($state,['pending','verified','queued'],true)&&is_string($row['expires_at'])&&$row['expires_at']<=$now){$state='expired';}
            $label=match($type){
                'local'=>$this->local_label((string)$row['kind']),
                'privacy'=>$this->privacy_label((string)$row['kind']),
                default=>__('Double opt-in test','yt-news')
            };
            printf('<tr><td>%s</td><td>%s</td><td>%s</td></tr>',esc_html($label),esc_html($this->date_label($row['recorded_at'])),esc_html($type==='privacy'&&$state==='consumed'&&$row['kind']==='rectify'?__('Correction completed','yt-news'):($type==='privacy'&&$state==='consumed'&&$row['kind']==='erase'?__('Erasure completed','yt-news'):$this->status_label($state))));
        }
        echo '</tbody></table></section>';
    }
    public function page(): void {
        if(!$this->allowed()){wp_die(esc_html__('Permission denied.','yt-news'),'', ['response'=>403]);}
        echo '<div class="wrap"><h1>'.esc_html__('Reports','yt-news').'</h1>';
        if (!RehearsalReports::filters($_GET)) {
            NewsletterDeliveryReports::screen($this->db);
            EmailTestReports::screen($this->db);
        }
        if(!$this->sub->readiness()['ready']){
            echo '<p>'.esc_html__('Subscriber storage is not ready.','yt-news').' <a href="'.esc_url(admin_url('admin.php?page=yt-news')).'">'.esc_html__('Dashboard','yt-news').'</a></p></div>';return;
        }
        echo '<div style="max-width:1100px">';
        if (Access::can(Access::CONTROL) && RehearsalReports::screen($this->db, $_GET)) {
            echo '</div></div>';
            return;
        }
        echo '<p>'.esc_html__('Recent test activity and completed privacy operations, without subscriber identities.','yt-news').'</p>';
        $this->journal();
        $this->section('local',__('Consent lifecycle','yt-news'),__('Latest 50 fixture events by creation order; statuses can change after the recorded time.','yt-news'));
        $this->section('privacy',__('Privacy requests','yt-news'),__('Up to 50 requests, most recently updated first.','yt-news'));
        $this->section('test',__('Consent tests','yt-news'),__('Latest 50 test records by issue or confirmation time.','yt-news'));
        echo '</div></div>';
    }
}
