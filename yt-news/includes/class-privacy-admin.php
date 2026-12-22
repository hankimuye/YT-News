<?php
namespace YTNews;
if (!defined('ABSPATH')) { exit; }

final class PrivacyAdmin {
    public function __construct(private PrivacyRequests $requests,private Subscribers $sub){}
    private function allowed(): bool {return Access::can(Access::PRIVACY);}
    public function register(): void {add_action('admin_menu',[$this,'menu'],50);add_action('admin_post_yt_news_privacy_request',[$this,'post']);}
    public function menu(): void {
        if(!$this->allowed()){return;}$hook=add_submenu_page('yt-news',__('Privacy','yt-news'),__('Privacy','yt-news'),Access::PRIVACY,'yt-news-privacy',[$this,'page']);
        if(is_string($hook)){add_action('load-'.$hook,static function(): void {nocache_headers();header('Cache-Control: no-store, private, max-age=0');});}
    }
    private function field(string $name,array $src): string {return isset($src[$name])&&is_string($src[$name])?wp_unslash($src[$name]):'';}
    private function url(string $subject): string {return add_query_arg(['page'=>'yt-news-privacy','subscriber'=>$subject],admin_url('admin.php'));}
    private function redirect(string $subject,string $code): void {wp_safe_redirect(add_query_arg('yt_news_result',$code,$this->url($subject)));exit;}
    private function hidden(string $name,string $v): void {printf('<input type="hidden" name="%s" value="%s">',esc_attr($name),esc_attr($v));}
    private function form(string $op,string $subject,string $request=''): void {
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';$this->hidden('action','yt_news_privacy_request');$this->hidden('op',$op);$this->hidden('subscriber',$subject);$this->hidden('request',$request);wp_nonce_field('yt_news_privacy_'.$op.'_'.$subject.'_'.$request);
    }
    public function post(): void {
        if(!$this->allowed()||($_SERVER['REQUEST_METHOD']??'')!=='POST'){wp_die(esc_html__('Permission denied.','yt-news'),'', ['response'=>403]);}
        $op=$this->field('op',$_POST);$subject=$this->field('subscriber',$_POST);$request=$this->field('request',$_POST);
        if(in_array($op,['subject_hold_enable','subject_hold_release'],true)){
            if(!Subscribers::valid_id($subject)||$request!==''||!Access::can(Access::SETUP)){wp_die(esc_html__('Permission denied.','yt-news'),'', ['response'=>403]);}
            check_admin_referer('yt_news_privacy_'.$op.'_'.$subject.'_');
            global $wpdb;
            $enable=$op==='subject_hold_enable';
            $r=$this->sub->readiness()['ready']?RetentionHold::change_subject($wpdb,$subject,$enable,$this->field('revision',$_POST),$this->field('ack',$_POST)==='yes'):new \WP_Error('hold_storage');
            $this->redirect($subject,is_wp_error($r)?$r->get_error_code():($enable?'subject_hold_enabled':'subject_hold_released'));
        }
        if(in_array($op,['hold_enable','hold_release'],true)){
            if($subject!==''||$request!==''||!Access::can(Access::SETUP)){wp_die(esc_html__('Permission denied.','yt-news'),'', ['response'=>403]);}
            check_admin_referer('yt_news_privacy_'.$op.'__');
            global $wpdb;
            $next=$op==='hold_enable'?'active':'inactive';
            $r=$this->sub->readiness()['ready']?RetentionHold::change($wpdb,$next,$this->field('revision',$_POST),$this->field('ack',$_POST)==='yes'):new \WP_Error('hold_storage');
            $this->redirect('',is_wp_error($r)?$r->get_error_code():($next==='active'?'hold_enabled':'hold_released'));
        }
        if($op==='cleanup_unused'){
            if($subject!==''||$request!==''||!Access::can(Access::SETUP)){wp_die(esc_html__('Permission denied.','yt-news'),'', ['response'=>403]);}
            check_admin_referer('yt_news_privacy_cleanup_unused__');
            $r=$this->sub->cleanup_unused($this->field('revision',$_POST),$this->field('ack',$_POST)==='yes');
            $this->redirect('',is_wp_error($r)?$r->get_error_code():($r===0?'cleanup_empty':'unused_done'));
        }
        if(in_array($op,['cleanup','cleanup_consent','cleanup_risk'],true)){
            if($subject!==''||$request!==''){wp_die(esc_html__('Invalid request.','yt-news'),'', ['response'=>400]);}
            check_admin_referer('yt_news_privacy_'.$op.'__');
            $r=match($op){'cleanup'=>$this->requests->close_expired(),'cleanup_consent'=>$this->requests->close_expired_consent(),'cleanup_risk'=>$this->requests->cleanup_expired_risk()};
            $success=match($op){'cleanup'=>'cleanup_done','cleanup_consent'=>'cleanup_consent_done','cleanup_risk'=>'cleanup_risk_done'};
            $this->redirect('',is_wp_error($r)?$r->get_error_code():($r===0?'cleanup_empty':$success));
        }
        if(!Subscribers::valid_id($subject)||!in_array($op,['init','create','verify','cancel','consume','create_rectify','verify_rectify','cancel_rectify','apply_rectify','create_erase','verify_erase','cancel_erase','apply_erase'],true)||(in_array($op,['init','create','create_rectify','create_erase'],true)?$request!=='':!Subscribers::valid_id($request))){wp_die(esc_html__('Invalid request.','yt-news'),'', ['response'=>400]);}
        check_admin_referer('yt_news_privacy_'.$op.'_'.$subject.'_'.$request);
        if($op==='init'){$r=$this->requests->initialize();$this->redirect($subject,is_wp_error($r)?$r->get_error_code():'request_ready');}
        if($op==='apply_erase'){
            $r=$this->sub->erase_verified($subject,$request,$this->field('ack',$_POST)==='yes');
            if(is_wp_error($r)){$this->redirect($subject,$r->get_error_code());}
            wp_safe_redirect(add_query_arg(['page'=>'yt-news-subscribers','subscriber'=>$subject,'view'=>'privacy','yt_news_result'=>'subscriber_erased'],admin_url('admin.php')));exit;
        }
        if($op==='apply_rectify'){
            $r=$this->requests->rectify($subject,$request,$this->field('corrected_email',$_POST),$this->field('ack',$_POST)==='yes');
            if(is_wp_error($r)){$this->redirect($subject,$r->get_error_code());}
            wp_safe_redirect(add_query_arg(['page'=>'yt-news-subscribers','subscriber'=>$r['id'],'yt_news_result'=>'rectified'],admin_url('admin.php')));exit;
        }
        if($op==='consume'&&headers_sent()){wp_die(esc_html__('Export cannot be downloaded securely.','yt-news'),'', ['response'=>500]);}
        if($op!=='consume'){
            $r=$this->requests->action($op,$subject,$request,$this->field('ack',$_POST)==='yes');
            $this->redirect($subject,is_wp_error($r)?$r->get_error_code():$r['state']);
        }
        $data=$this->sub->verified_export($subject,$request);
        if(is_wp_error($data)){$this->redirect($subject,$data->get_error_code());}
        $json=wp_json_encode($data,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);if(!is_string($json)||headers_sent()){wp_die(esc_html__('Export could not be generated. Create another request if needed.','yt-news'),'', ['response'=>500]);}
        $name=$data['format']==='yt-news-subscriber-v1'?'yt-news-subscriber.json':'yt-news-verified-test-export.json';
        nocache_headers();header('Cache-Control: no-store, private, max-age=0');header('Content-Type: application/json; charset=utf-8');header('Content-Disposition: attachment; filename="'.$name.'"');header('X-Content-Type-Options: nosniff');echo $json;exit;
    }
    private function message(string $code): void {
        if($code===''){return;}$m=[
            'subject_hold_enabled'=>__('This subscriber is now protected from erasure and unused-profile removal.','yt-news'),
            'subject_hold_released'=>__('Subscriber hold released. No records have been removed.','yt-news'),
            'subject_hold_limit'=>__('Individual hold storage is full. Use the site-wide retention hold if further preservation is needed.','yt-news'),
            'subject_hold'=>__('Removal paused by an individual subscriber hold or unavailable hold storage.','yt-news'),
            'hold_enabled'=>__('Retention hold enabled. Erasure and the two removal tools are paused.','yt-news'),
            'hold_released'=>__('Retention hold released. No records have been removed.','yt-news'),
            'hold_confirmation'=>__('Explicit confirmation is required to change the retention hold.','yt-news'),
            'hold_busy'=>__('Another privacy operation is in progress. Try again later.','yt-news'),
            'hold_changed'=>__('The retention hold changed. Review the current status before trying again.','yt-news'),
            'hold_audit_unavailable'=>__('Hold change was not confirmed. Enable the privacy journal in Reports or check its storage and capacity before retrying.','yt-news'),
            'hold_uncertain'=>__('Hold change outcome uncertain. Review the current hold status and Activity before retrying.','yt-news'),
            'hold_storage'=>__('Retention hold status could not be confirmed. Do not remove records until reviewed.','yt-news'),
            'retention_hold'=>__('Removal paused by retention hold or unavailable hold status. Open Privacy.','yt-news'),
            'unused_done'=>__('Reviewed unused test records removed. No associations, consent evidence, privacy requests or suppression records were removed.','yt-news'),
            'audit_unavailable'=>__('Privacy operation not completed: the privacy journal must be enabled and available. Open YT News → Activity. If the journal is already enabled, contact the site administrator before retrying.','yt-news'),
            'unused_changed'=>__('The cleanup candidates or review periods changed. Preview the current batch before trying again.','yt-news'),
            'policy_storage'=>__('Retention review periods are unreadable. Review Settings before removing unused test addresses.','yt-news'),
            'unused_storage'=>__('Unused-record cleanup unavailable or storage inconsistent. No cleanup was confirmed.','yt-news'),
            'unused_uncertain'=>__('Cleanup outcome uncertain. Review the current batch before trying again.','yt-news'),
            'cleanup_risk_done'=>__('Expired request-protection slots removed. Active limits and site admission history are unchanged.','yt-news'),
            'budget_storage'=>__('Request-protection storage unavailable or inconsistent. No cleanup was confirmed.','yt-news'),
            'budget_busy'=>__('Request protection is busy. Review the current count before trying again.','yt-news'),
            'budget_uncertain'=>__('Request-protection cleanup outcome uncertain. Review the current count before trying again.','yt-news'),
            'cleanup_empty'=>__('No expired requests needed cleanup.','yt-news'),
            'cleanup_consent_done'=>__('Expired consent requests closed and their temporary token references cleared. Consent history is unchanged.','yt-news'),
            'cleanup_done'=>__('Expired requests closed and temporary identity references cleared. The remaining count is shown below.','yt-news'),
            'erase_created'=>__('Erasure requested. Check the identity before continuing.','yt-news'),
            'erase_verified'=>__('Identity check recorded. Review and confirm permanent removal.','yt-news'),
            'erase_blocked'=>__('Block this address before requesting erasure.','yt-news'),
            'privacy_write'=>__('Removal was not confirmed. Inspect the subscriber and request before retrying.','yt-news'),
            'privacy_uncertain'=>__('Removal outcome uncertain. Return to the subscriber and review its status before retrying.','yt-news'),
            'marker_storage'=>__('Protected suppression key unavailable. Removal is blocked. Do not reset the key.','yt-news'),
            'marker_busy'=>__('Another protection operation is running. Review the current subscriber before trying again.','yt-news'),
            'not_ready'=>__('Removal unavailable or explicit confirmation missing. Review the current subscriber and request.','yt-news'),
            'rectify_created'=>__('Correction requested. Check the identity before continuing.','yt-news'),
            'rectify_verified'=>__('Identity check recorded. Enter the corrected address below.','yt-news'),
            'rectify_blocked'=>__('Only unverified addresses can be corrected. Blocked addresses stay blocked.','yt-news'),
            'rectify_address'=>__('Enter a valid email address. Corrections must keep test addresses separate from real addresses.','yt-news'),
            'rectify_conflict'=>__('That address is already recorded or blocked. Nothing changed.','yt-news'),
            'rectify_retry'=>__('Correction could not be completed. Check the original subscriber before retrying.','yt-news'),
            'subscriber_limit'=>__('A correction keeps the old address suppressed and needs a new subscriber record. This site has reached its limit of 5,000 subscribers. Nothing was changed.','yt-news'),
            'request_ready'=>__('Privacy request storage enabled.','yt-news'),
            'request_created'=>__('Export requested. Check the identity to enable the download.','yt-news'),
            'request_verified'=>__('Identity check recorded. One private download is available for 24 hours.','yt-news'),
            'request_cancelled'=>__('Request cancelled.','yt-news'),
            'request_storage'=>__('Privacy request storage unavailable. Do not reset existing tables.','yt-news'),
            'request_subject'=>__('Choose a subscriber whose address is still on file.','yt-news'),
            'request_verify'=>__('Confirm that you checked the identity first.','yt-news'),
            'request_unavailable'=>__('Request expired, used, cancelled, changed or belongs to another administrator.','yt-news'),
            'request_export_failed'=>__('Export unavailable; one-time access was consumed. Create a new request only if needed.','yt-news'),
            'request_uncertain'=>__('Write outcome uncertain. Inspect requests before retrying.','yt-news'),
            'request_limit'=>__('This subscriber has reached the limit for stored requests.','yt-news')];
        printf('<div class="notice %s"><p>%s</p></div>',in_array($code,['subject_hold_enabled','subject_hold_released','hold_enabled','hold_released','request_ready','request_created','request_verified','request_cancelled','cleanup_empty','cleanup_done','cleanup_consent_done','cleanup_risk_done','unused_done','rectify_created','rectify_verified','erase_created','erase_verified'],true)?'notice-success':'notice-warning',esc_html($m[$code]??__('Privacy request could not be completed.','yt-news')));
    }
    public function page(): void {
        if(!$this->allowed()){wp_die(esc_html__('Permission denied.','yt-news'),'', ['response'=>403]);}
        $subject=$this->field('subscriber',$_GET);echo '<div class="wrap"><h1>'.esc_html__('Privacy requests','yt-news').'</h1><p>'.esc_html__('Verify the identity and authority of the person making the request before proceeding. YT News records your check and sends no email.','yt-news').'</p>';
        $this->message(sanitize_key($this->field('yt_news_result',$_GET)));
        global $wpdb;
        if(!RetentionHold::permits_removal($wpdb)){
            echo '<div class="notice notice-warning"><p>'.esc_html__('A retention hold is active or unavailable. Removal of subscriber data, unused profiles and journal entries is paused.','yt-news').'</p></div>';
        }
        if(AuditTrail::status($wpdb)!=='ready'){
            echo '<div class="notice notice-info"><p>'.esc_html__('Enable the privacy journal before changing holds, correcting email addresses or removing records.','yt-news').' ';
            if(Access::can(Access::ACTIVITY)){echo '<a href="'.esc_url(admin_url('admin.php?page=yt-news-activity')).'">'.esc_html__('Open Reports','yt-news').'</a>';}
            else{echo esc_html__('Ask the site administrator to enable it.','yt-news');}
            echo '</p></div>';
        }
        if($subject===''){$this->overview();echo '</div>';return;}
        if(!Subscribers::valid_id($subject)){$this->message('request_subject');echo '</div>';return;}
        echo '<p><a href="'.esc_url(add_query_arg(['page'=>'yt-news-subscribers','subscriber'=>$subject,'view'=>'privacy'],admin_url('admin.php'))).'">'.esc_html__('Back to subscriber','yt-news').'</a></p>';
        $d=$this->requests->inspect($subject);if(is_wp_error($d)){$this->message($d->get_error_code());echo '</div>';return;}
        $test=Subscribers::isTestAddress($d['email']);
        echo '<h2 style="overflow-wrap:anywhere">'.esc_html($d['email']).'</h2>';
        if($test){echo '<p>'.esc_html__('Test address. Identity checks are simulated.','yt-news').'</p>';}
        $this->subject_hold_section($subject);
        if($d['storage']!=='ready'){
            if($d['storage']==='uninitialized'&&Access::can(Access::SETUP)){$this->form('init',$subject);submit_button(__('Enable privacy requests','yt-news'));echo '</form>';}else{$this->message('request_storage');}echo '</div>';return;
        }
        $this->form('create',$subject);submit_button(__('Create data export request','yt-news'));echo '</form>';
        if($d['status']==='unverified'){
            echo '<section style="max-width:900px;background:#fff;border:1px solid #dcdcde;border-radius:6px;padding:16px;margin:16px 0"><h2 style="margin-top:0">'.esc_html__('Correct email address','yt-news').'</h2><p>'.esc_html__('A correction blocks the old address and creates a new unverified subscriber. Mailing lists and consent do not transfer.','yt-news').'</p>';
            $this->form('create_rectify',$subject);submit_button(__('Create correction request','yt-news'),'secondary','submit',false);echo '</form></section>';
        }
        $marker=$d['status']==='suppressed'?$this->sub->marker_status():'blocked';
        if($d['status']==='suppressed'){
            echo '<section style="max-width:900px;background:#fff;border:1px solid #dcdcde;border-left:4px solid #b32d2e;border-radius:6px;padding:16px;margin:16px 0"><h2 style="margin-top:0">'.esc_html__('Erase subscriber data','yt-news').'</h2><p>'.esc_html($test
                ?__('Create an erasure request, check the test identity and confirm permanent removal. This removes the subscriber from saved test audiences and permanently retires those snapshots. The suppression marker and minimal request history remain.','yt-news')
                :__('Create a request, verify the identity and confirm permanent removal. A protected record of the block prevents the same address from being added again.','yt-news')).'</p>';
            if($marker!=='ready'){
                echo '<p>'.esc_html__('Protected suppression key is not ready. Removal remains blocked.','yt-news').' <a href="'.esc_url(add_query_arg(['page'=>'yt-news-subscribers','subscriber'=>$subject,'view'=>'privacy'],admin_url('admin.php'))).'">'.esc_html__('Review re-import protection','yt-news').'</a></p>';
            }
            $this->form('create_erase',$subject);submit_button(__('Create erasure request','yt-news'),'secondary','submit',false);echo '</form></section>';
        }
        if(!$d['rows']){echo '<p>'.esc_html__('No privacy requests yet.','yt-news').'</p></div>';return;}
        echo '<h3>'.esc_html__('Privacy request history','yt-news').'</h3><div style="max-width:100%;overflow-x:auto"><table class="widefat striped"><thead><tr><th>'.esc_html__('Request','yt-news').'</th><th>'.esc_html__('Created (UTC)','yt-news').'</th><th>'.esc_html__('Status','yt-news').'</th><th>'.esc_html__('Expires (UTC)','yt-news').'</th><th>'.esc_html__('Action','yt-news').'</th></tr></thead><tbody>';
        $labels=['pending'=>__('Awaiting identity check','yt-news'),'verified'=>__('Ready to download','yt-news'),'cancelled'=>__('Cancelled','yt-news'),'consumed'=>__('Download authorization consumed','yt-news'),'expired'=>__('Expired','yt-news')];$now=gmdate('Y-m-d H:i:s');
        foreach($d['rows'] as $r){
            $state=in_array($r['status'],['pending','verified'],true)&&$r['expires_at']<=$now?'expired':$r['status'];
            $rectify=$r['kind']==='rectify';$erase=$r['kind']==='erase';$known=$rectify||$erase||$r['kind']==='export';$suffix=$rectify?'_rectify':($erase?'_erase':'');
            $label=match(true){
                $rectify&&$state==='verified'=>__('Ready to correct','yt-news'),
                $rectify&&$state==='consumed'=>__('Correction completed','yt-news'),
                $erase&&$state==='verified'=>__('Ready to erase','yt-news'),
                $erase&&$state==='consumed'=>__('Erasure completed','yt-news'),
                default=>$labels[$state]??__('Unavailable','yt-news')
            };
            $kind_label=match($r['kind']){'rectify'=>__('Email correction','yt-news'),'erase'=>__('Erasure','yt-news'),'export'=>__('Data export','yt-news'),default=>__('Unknown','yt-news')};
            printf('<tr><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>',esc_html($kind_label),esc_html($r['created_at']),esc_html($label),esc_html($r['expires_at']));
            if($known&&(int)$r['owner_id']===get_current_user_id()&&in_array($state,['pending','verified'],true)){
                if((!$rectify||$d['status']==='unverified')&&(!$erase||$d['status']==='suppressed')){
                    if($state==='pending'){
                        $this->form('verify'.$suffix,$subject,$r['id']);
                        echo '<label><input type="checkbox" name="ack" value="yes" required> '.esc_html($test
                            ?__('I confirm simulated verification of this test identity.','yt-news')
                            :__('I verified the identity and authority of the person making this request outside YT News.','yt-news')).'</label>';
                        submit_button($test?__('Verify test request','yt-news'):__('Record verification','yt-news'),'secondary','submit',false);echo '</form>';
                    }elseif($rectify){
                        $this->form('apply_rectify',$subject,$r['id']);echo '<p><label>'.esc_html($test?__('Corrected test email','yt-news'):__('Corrected email address','yt-news')).' <input type="text" inputmode="email" autocomplete="off" name="corrected_email" required maxlength="1024"></label></p><p><label><input type="checkbox" name="ack" value="yes" required> '.esc_html__('Block the old address and create a new unverified subscriber.','yt-news').'</label></p>';submit_button(__('Apply correction','yt-news'),'primary','submit',false);echo '</form>';
                    }elseif($erase){
                        if($marker==='ready'&&RetentionHold::permits_removal($wpdb)&&RetentionHold::subject_permits_removal($wpdb,$subject)){
                            $this->form('apply_erase',$subject,$r['id']);
                            echo '<p>'.esc_html__('This permanently removes the address, original timestamps, list associations and test consent history. The protected block and limited request history remain. Back up the private key separately and keep this plugin version or later.','yt-news').'</p><p><label><input type="checkbox" name="ack" value="yes" required> '.esc_html__('Permanently remove this blocked subscriber’s data.','yt-news').'</label></p>';
                            submit_button(__('Permanently erase data','yt-news'),'secondary','submit',false);echo '</form>';
                        }else{echo '<p>'.esc_html((!RetentionHold::permits_removal($wpdb)||!RetentionHold::subject_permits_removal($wpdb,$subject))?__('Removal paused by retention hold or unavailable hold status.','yt-news'):__('Removal blocked until protected suppression is ready.','yt-news')).'</p>';}
                    }else{
                        $this->form('consume',$subject,$r['id']);submit_button(__('Download private JSON (once)','yt-news'),'primary','submit',false);echo '</form>';
                    }
                }
                $this->form('cancel'.$suffix,$subject,$r['id']);submit_button(__('Cancel request','yt-news'),'secondary small','submit',false);echo '</form>';
            }else{echo '—';}echo '</td></tr>';
        }echo '</tbody></table></div></div>';
    }
    private function subject_hold_section(string $subject): void {
        global $wpdb;
        $holds=RetentionHold::subjects($wpdb);
        $active=in_array($subject,$holds['ids'],true);
        echo '<section style="max-width:900px;background:#fff;border:1px solid #dcdcde;border-radius:6px;padding:16px;margin:16px 0"><h2 style="margin-top:0">'.esc_html__('Subscriber retention hold','yt-news').'</h2>';
        echo '<p>'.esc_html__('Protect this record from removal. Other subscribers and the journal have separate controls.','yt-news').'</p>';
        printf('<p><strong>%s</strong></p>',esc_html($holds['state']!=='ready'?__('Unavailable — removal paused','yt-news'):($active?__('Active — removal paused','yt-news'):__('Inactive','yt-news'))));
        if($holds['state']==='ready'&&Access::can(Access::SETUP)){
            $this->form($active?'subject_hold_release':'subject_hold_enable',$subject);
            $this->hidden('revision',$holds['revision']);
            echo '<p><label><input type="checkbox" name="ack" value="yes" required> '.esc_html($active?__('I confirm there is no remaining preservation reason for this subscriber hold.','yt-news'):__('Keep this subscriber record until the hold is released.','yt-news')).'</label></p>';
            submit_button($active?__('Release subscriber hold','yt-news'):__('Enable subscriber hold','yt-news'),'secondary','submit',false);echo '</form>';
        }
        echo '</section>';
    }
    private function hold_section(): void {
        global $wpdb;
        $hold=RetentionHold::state($wpdb);
        $subjects=RetentionHold::subjects($wpdb);
        echo '<section style="background:#fff;border:1px solid #dcdcde;border-radius:6px;padding:20px;margin:16px 0"><h2 style="margin-top:0">'.esc_html__('Retention hold','yt-news').'</h2>';
        echo '<p>'.esc_html__('Pause removal of subscriber data, unused profiles and old journal entries across this site. You can still block addresses and clear expired requests.','yt-news').'</p>';
        printf('<p>%s</p>',esc_html($subjects['state']==='ready'?sprintf(__('Individual subscriber holds: %s','yt-news'),number_format_i18n(count($subjects['ids']))):__('Individual subscriber hold storage unavailable. Subscriber removal is paused.','yt-news')));
        $state=$hold['state'];
        printf('<p><strong>%s</strong></p>',esc_html(match($state){'active'=>__('Active — removal paused','yt-news'),'inactive'=>__('Inactive','yt-news'),default=>__('Unavailable — removal paused','yt-news')}));
        if($state!=='blocked'&&Access::can(Access::SETUP)){
            $active=$state==='active';
            $this->form($active?'hold_release':'hold_enable','');
            $this->hidden('revision',$hold['revision']);
            echo '<p><label><input type="checkbox" name="ack" value="yes" required> '.esc_html($active?__('I confirm that this site no longer needs the retention hold.','yt-news'):__('Pause the three removal operations until this hold is released.','yt-news')).'</label></p>';
            submit_button($active?__('Release retention hold','yt-news'):__('Enable retention hold','yt-news'),'secondary','submit',false);echo '</form>';
        }
        echo '</section>';
    }
    private function overview(): void {
        global $wpdb;
        echo '<div style="max-width:900px"><section style="background:#fff;border:1px solid #dcdcde;border-radius:6px;padding:20px;margin:16px 0"><h2 style="margin-top:0">'.esc_html__('Subscriber privacy','yt-news').'</h2><p>'.esc_html__('Choose a subscriber to export their data or manage removal.','yt-news').'</p><a class="button button-primary" href="'.esc_url(admin_url('admin.php?page=yt-news-subscribers')).'">'.esc_html__('Choose a subscriber','yt-news').'</a></section>';
        $this->hold_section();
        MarkerReview::panel($wpdb);
        echo '<section style="background:#fff;border:1px solid #dcdcde;border-radius:6px;padding:20px;margin:16px 0"><h2 style="margin-top:0">'.esc_html__('Expired privacy requests','yt-news').'</h2><p>'.esc_html__('Close requests that are past their deadline and clear their temporary identity references. Request history, subscribers, mailing lists and suppression protection are kept.','yt-news').'</p>';
        $status=$this->requests->status();
        if($status==='uninitialized'){echo '<p>'.esc_html__('No privacy request storage has been initialized yet.','yt-news').'</p>';}
        elseif($status!=='ready'){$this->message('request_storage');}
        else{
            $count=$this->requests->expired_count();
            if(is_wp_error($count)){$this->message($count->get_error_code());}
            else{
                printf('<p><strong>%s</strong></p>',esc_html(sprintf(_n('%s expired request waiting for cleanup','%s expired requests waiting for cleanup',$count,'yt-news'),number_format_i18n($count))));
                if($count>0){$this->form('cleanup','');submit_button(__('Clean up expired requests','yt-news'),'secondary','submit',false);echo '</form><p class="description">'.esc_html__('Up to 100 requests per operation.','yt-news').'</p>';}
                else{echo '<p>'.esc_html__('Nothing to clean up.','yt-news').'</p>';}
            }
        }
        echo '</section><section style="background:#fff;border:1px solid #dcdcde;border-radius:6px;padding:20px;margin:16px 0"><h2 style="margin-top:0">'.esc_html__('Expired consent requests','yt-news').'</h2><p>'.esc_html__('Clear expired test confirmation tokens. Existing consent history and request limits remain unchanged.','yt-news').'</p>';
        $count=$this->requests->expired_consent_count();
        if(is_wp_error($count)){$this->message($count->get_error_code());}
        else{
            printf('<p><strong>%s</strong></p>',esc_html(sprintf(_n('%s expired consent request waiting for cleanup','%s expired consent requests waiting for cleanup',$count,'yt-news'),number_format_i18n($count))));
            if($count>0){$this->form('cleanup_consent','');submit_button(__('Clean up expired consent requests','yt-news'),'secondary','submit',false);echo '</form><p class="description">'.esc_html__('Up to 100 requests per consent store per operation.','yt-news').'</p>';}
            else{echo '<p>'.esc_html__('Nothing to clean up.','yt-news').'</p>';}
        }
        echo '</section><section style="background:#fff;border:1px solid #dcdcde;border-radius:6px;padding:20px;margin:16px 0"><h2 style="margin-top:0">'.esc_html__('Expired request-protection records','yt-news').'</h2><p>'.esc_html__('Remove expired short-lived risk slots only. Recent request attempts and site-wide admission limits are preserved.','yt-news').'</p>';
        $risk=$this->requests->expired_risk_count();
        if(is_wp_error($risk)){$this->message($risk->get_error_code());}
        else{
            printf('<p><strong>%s</strong></p>',esc_html(sprintf(_n('%s expired slot','%s expired slots',$risk,'yt-news'),number_format_i18n($risk))));
            if($risk>0){$this->form('cleanup_risk','');submit_button(__('Clean up expired risk slots','yt-news'),'secondary','submit',false);echo '</form><p class="description">'.esc_html__('Up to 64 expired slots per operation.','yt-news').'</p>';}
            else{echo '<p>'.esc_html__('Nothing to clean up.','yt-news').'</p>';}
        }
        echo '</section><section style="background:#fff;border:1px solid #dcdcde;border-radius:6px;padding:20px;margin:16px 0"><h2 style="margin-top:0">'.esc_html__('Retention review','yt-news').'</h2><p>'.esc_html__('These age-based counts flag records for review, not automatic deletion. Review the reason for keeping data before removing it. Suppression must never be cleared simply because a record is old.','yt-news').'</p>';
        $review=$this->requests->retention_review();
        if(is_wp_error($review)){$this->message($review->get_error_code());}
        else{
            echo '<table class="widefat striped"><thead><tr><th scope="col">'.esc_html__('Review category','yt-news').'</th><th scope="col">'.esc_html__('Records','yt-news').'</th></tr></thead><tbody>';
            foreach([
                'unverified'=>sprintf(__('Unverified test addresses unchanged for %d days','yt-news'),$review['windows']['pending_days']),
                'blocks'=>sprintf(__('Suppressed or removed records not updated for %d months','yt-news'),$review['windows']['suppression_months']),
                'requests'=>sprintf(__('Closed privacy requests older than %d months','yt-news'),$review['windows']['privacy_months']),
                'ended'=>sprintf(__('Recorded test withdrawal events older than %d months','yt-news'),$review['windows']['ended_months'])
            ] as $key=>$label){
                $n=$review[$key]??null;
                printf('<tr><th scope="row">%s</th><td>%s</td></tr>',esc_html($label),esc_html(is_int($n)?number_format_i18n($n):__('Not checked','yt-news')));
            }
            echo '</tbody></table><p class="description">'.esc_html__('These timestamps are not a record of an annual review or a determination that retention is unnecessary. No records are altered.','yt-news').'</p>';
        }
        echo '<p><a class="button" href="'.esc_url(admin_url('admin.php?page=yt-news-subscribers')).'">'.esc_html__('Review subscribers','yt-news').'</a>';
        if(Access::can(Access::SETUP)){echo ' <a class="button" href="'.esc_url(admin_url('admin.php?page=yt-news-settings&section=retention')).'">'.esc_html__('Change review periods','yt-news').'</a>';}echo '</p></section>';
        if(Access::can(Access::SETUP)){
            echo '<section style="background:#fff;border:1px solid #dcdcde;border-radius:6px;padding:20px;margin:16px 0"><h2 style="margin-top:0">'.esc_html__('Unused test addresses','yt-news').'</h2><p>'.esc_html__('Review a batch of up to 25 unverified .invalid addresses unchanged for at least the configured review period and with no list associations, consent or privacy request history. Blocked, removed, review-required and individually held addresses are excluded.','yt-news').'</p>';
            if($this->field('unused',$_GET)==='1'){
                $preview=$this->sub->unused_preview();
                if(is_wp_error($preview)){$this->message($preview->get_error_code());}
                else{
                    printf('<p><strong>%s</strong></p>',esc_html(sprintf(_n('%s unused test record in this batch','%s unused test records in this batch',$preview['count'],'yt-news'),number_format_i18n($preview['count']))));
                    echo '<p class="description">'.esc_html(sprintf(__('Current age threshold: %d days.','yt-news'),$preview['days'])).'</p>';
                    if($preview['count']>0&&RetentionHold::permits_removal($wpdb)){
                        echo '<table class="widefat striped"><thead><tr><th scope="col">'.esc_html__('Test address','yt-news').'</th><th scope="col">'.esc_html__('Last updated (UTC)','yt-news').'</th></tr></thead><tbody>';
                        foreach($preview['records'] as $record){printf('<tr><td>%s</td><td>%s</td></tr>',esc_html($record['email']),esc_html($record['updated_at']));}
                        echo '</tbody></table>';
                        echo '<p>'.esc_html__('This permanently removes the selected unused profiles, without creating suppression markers. A later explicit add can create a fresh unverified record. Nothing else is deleted.','yt-news').'</p>';
                        $this->form('cleanup_unused','');$this->hidden('revision',$preview['revision']);
                        echo '<label><input type="checkbox" name="ack" value="yes" required> '.esc_html__('I confirm these unused synthetic records are no longer needed and may be removed.','yt-news').'</label>';
                        submit_button(__('Remove reviewed unused test records','yt-news'),'secondary','submit',true);echo '</form>';
                    }
                }
            }
            echo '<p><a class="button" href="'.esc_url(admin_url('admin.php?page=yt-news-privacy&unused=1')).'">'.esc_html__('Preview unused test records','yt-news').'</a></p></section>';
        }
        echo '</div>';
    }

}
