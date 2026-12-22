<?php
namespace YTNews;
if (!defined('ABSPATH')) { exit; }

final class LocalConsentAdmin {
    public function __construct(private LocalConsent $service) {}
    private function allowed(): bool {return Access::can(Access::CONSENT);}
    private function canSimulate(): bool {
        return $this->allowed()&&Access::can(Access::SETUP)&&Access::can(Access::TEST)
            &&is_ssl()&&!is_multisite()&&!Foundation::retired()&&wp_parse_url(admin_url(),PHP_URL_SCHEME)==='https';
    }
    public function register(): void {add_action('admin_menu',[$this,'menu'],45);add_action('admin_post_yt_news_local_init',[$this,'initialize']);}
    public function menu(): void {
        if(Access::can(Access::CONSENT)){
            $hook=add_submenu_page('yt-news',__('Local Consent','yt-news'),__('Local Consent','yt-news'),Access::CONSENT,'yt-news-local-consent',[$this,'page']);
            if(is_string($hook)){add_action('load-'.$hook,static function(): void {nocache_headers();header('Cache-Control: no-store, private, max-age=0');});}
        }
    }
    private function field(string $name,array $src): string {return isset($src[$name])&&is_string($src[$name])?wp_unslash($src[$name]):'';}
    private function number(string $raw): int {return preg_match('/^(0|[1-9][0-9]{0,18})$/D',$raw)&&(string)(int)$raw===$raw?(int)$raw:-1;}
    private function url(string $id=''): string {return add_query_arg(['page'=>'yt-news-local-consent','subscriber'=>$id],admin_url('admin.php'));}
    private function hidden(string $name,string $value): void {printf('<input type="hidden" name="%s" value="%s">',esc_attr($name),esc_attr($value));}
    private function post(string $nonce): void {
        if(!$this->allowed()||($_SERVER['REQUEST_METHOD']??'')!=='POST'){wp_die(esc_html__('Permission denied.','yt-news'),'', ['response'=>403]);}check_admin_referer($nonce);
    }
    public function initialize(): void {
        $this->post('yt_news_local_init');$id=$this->field('subscriber',$_POST);$r=$this->service->initialize();
        wp_safe_redirect(add_query_arg('yt_news_result',is_wp_error($r)?$r->get_error_code():'local_ready',$this->url(Subscribers::valid_id($id)?$id:'')));exit;
    }
    private function message(string $code): void {
        if($code===''){return;}
        $messages=[
          'local_ready'=>__('Local fixture consent storage initialized.','yt-news'),
          'pending'=>__('Pending intent recorded; no grant and no email.','yt-news'),
          'fixture_granted'=>__('Fixture grant recorded for this list and notice version only. No real consent or delivery eligibility.','yt-news'),
          'already_granted'=>__('This fixture scope is already granted. No new intent created.','yt-news'),
          'withdrawn'=>__('Fixture withdrawal recorded. Earlier intents and grants are no longer valid for this scope.','yt-news'),
          'fixture_held'=>__('Protective fixture block recorded. All lists are blocked, pending tokens revoked and earlier grants invalidated. No automatic release.','yt-news'),
          'local_hold_reason'=>__('Choose a protective block reason and explicitly confirm.','yt-news'),
          'local_hold_conflict'=>__('A different or unclassified block already exists. No reason was changed and no block was cleared.','yt-news'),
          'legacy_ready'=>__('Reviewed legacy evidence storage initialized.','yt-news'),
          'legacy_reviewed'=>__('Historical verification review recorded for this test list. No actual consent or email.','yt-news'),
          'legacy_invalid'=>__('Select a source, enter a TEST- reference and a valid past UTC date and time, and confirm the review.','yt-news'),
          'legacy_storage'=>__('Legacy evidence storage is unavailable. Do not reset storage.','yt-news'),
          'legacy_withdrawn'=>__('Earlier withdrawal blocks imported consent. Only a fresh explicit confirmation can reopen this scope.','yt-news'),
          'legacy_conflict'=>__('A grant or different review already exists. No historical evidence was overwritten.','yt-news'),
          'budget_ready'=>__('Consent request protection enabled.','yt-news'),
          'confirmation_link'=>__('Test confirmation link created. Open it to try the visitor page.','yt-news'),
          'notice_queued'=>__('Test confirmation queued. Save the private link now to try the visitor page later.','yt-news'),
          'notice_simulated'=>__('Confirmation simulated. No email was sent and no consent was granted.','yt-news'),
          'notice_skipped'=>__('Confirmation skipped. The request no longer qualifies.','yt-news'),
          'notice_wait'=>__('The shared test limit has been reached. The confirmation stays queued.','yt-news'),
          'notice_unavailable'=>__('This confirmation could not be simulated. Check the latest status before trying again.','yt-news'),
          'unsubscribe_link'=>__('Test unsubscribe link created. Open it to try the visitor page.','yt-news'),
          'unsubscribe_unavailable'=>__('Test unsubscribe requires available protection (PHP sodium). Nothing changed.','yt-news'),
          'budget_storage'=>__('Request protection is not ready. Existing consent and withdrawals are unaffected.','yt-news'),
          'budget_busy'=>__('Another request is being processed. Try again shortly.','yt-news'),
          'budget_site'=>__('Site confirmation request limit reached. Try again later.','yt-news'),
          'budget_risk'=>__('Too many recent attempts. Wait before requesting or confirming again. Withdrawal remains available.','yt-news'),
          'local_ineligible'=>__('Choose a synthetic .invalid subscriber.','yt-news'),
          'local_scope'=>__('Subscriber is blocked, list unavailable, association removed or notice version changed.','yt-news'),
          'local_agree'=>__('Explicit agreement to the simulated notice and selected scope is required.','yt-news'),
          'local_rate'=>__('Request not issued: one per list per 15 minutes, at most three per mailbox per 24 hours.','yt-news'),
          'local_token'=>__('Token invalid, consumed, revoked or bound to a different scope or administrator.','yt-news'),
          'local_expired'=>__('Token expired. Request a new one when allowed.','yt-news'),
          'local_uncertain'=>__('Write outcome uncertain. Inspect history before retrying.','yt-news'),
        ];
        printf('<div class="notice %s"><p>%s</p></div>',in_array($code,['local_ready','pending','fixture_granted','already_granted','withdrawn','fixture_held','legacy_ready','legacy_reviewed','budget_ready','unsubscribe_link','confirmation_link','notice_queued','notice_simulated'],true)?'notice-success':'notice-warning',esc_html($messages[$code]??__('Local consent operation not completed.','yt-news').' ('.$code.')'));
    }
    private function form(string $id,int $list,int $version,string $op): void {
        echo '<form method="post" action="'.esc_url($this->url($id)).'">';
        $this->hidden('op',$op);$this->hidden('list_id',(string)$list);$this->hidden('version',(string)$version);
        wp_nonce_field('yt_news_local_'.$op.'_'.$id.'_'.$list.'_'.$version);
    }
    /** History is newest first. Show the original scope even after a notice revision. */
    private function notice(string $id,int $list,array $history,bool $held): void {
        foreach($history as $row){
            if($row['kind']!=='notice'||(int)$row['list_id']!==$list){continue;}
            $intent=(int)$row['ref_id'];$version=(int)$row['version'];
            $status=match($row['state']){
                'queued'=>LocalConsent::intent_unexpired($row['expires_at']??null,gmdate('Y-m-d H:i:s'))
                    ?__('Queued','yt-news'):__('Expired','yt-news'),
                'simulated'=>__('Simulated','yt-news'),
                'skipped'=>__('Skipped','yt-news'),
                default=>__('Unavailable','yt-news')
            };
            printf('<p><strong>%s</strong> · %s · %s #%d / v%d</p>',
                esc_html__('Latest confirmation rehearsal','yt-news'),esc_html($status),esc_html__('Intent','yt-news'),$intent,$version);
            if($row['state']!=='queued'||$intent<1||$version<1){return;}
            printf('<p>%s %s</p>',esc_html__('Expires UTC','yt-news'),esc_html((string)$row['expires_at']));
            if($held||!$this->canSimulate()){return;}
            echo '<form id="yt-news-simulate-notice-'.$intent.'" method="post" action="'.esc_url($this->url($id)).'">';
            $this->hidden('op','simulate_notice');$this->hidden('list_id',(string)$list);
            $this->hidden('version',(string)$version);$this->hidden('intent',(string)$intent);
            wp_nonce_field('yt_news_local_simulate_notice_'.$id.'_'.$list.'_'.$version.'_'.$intent);
            echo '<button type="submit" class="button">'.esc_html__('Simulate confirmation now','yt-news').'</button>'
                .'<p class="description">'.(InterfaceMode::advanced() ? esc_html__('Run this check here or enable automatic rehearsals under Campaigns. Each run checks up to five queued confirmations first.','yt-news') : esc_html__('Run this check here or enable automatic rehearsals under Saved mailings. Each run checks up to five queued confirmations first.','yt-news')).'</p></form>';
            return;
        }
    }
    /** Keep form availability and history consistent without writing to the ledger. */
    private static function display_history(array $history,string $now): array {
        foreach($history as $key=>$event){
            if($event['kind']==='intent'&&$event['state']==='pending'&&!LocalConsent::intent_unexpired($event['expires_at']??null,$now)){
                $history[$key]['state']='expired';
            }
        }
        return $history;
    }
    public function page(): void {
        if(!$this->allowed()){wp_die(esc_html__('Permission denied.','yt-news'),'', ['response'=>403]);}
        $id=$this->field('subscriber',$_GET);if(!Subscribers::valid_id($id)){$id='';}
        echo '<div class="wrap"><h1>'.esc_html__('Local Consent','yt-news').'</h1><p>'.esc_html__('Synthetic lifecycle fixture only. Grants shown here are not real mailbox proof, never update actual subscriber eligibility, and cannot send email.','yt-news').'</p>';
        $result=sanitize_key($this->field('yt_news_result',$_GET));
        if(!str_starts_with($result,'notice_')){$this->message($result);}
        $ready=$this->service->readiness();
        if(!$ready['ready']){
            echo '<p>'.esc_html__('Local consent storage not ready.','yt-news').' <code>'.esc_html($ready['reason']).'</code></p>';
            if($ready['reason']==='uninitialized'&&Access::can(Access::SETUP)){
                echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';$this->hidden('action','yt_news_local_init');$this->hidden('subscriber',$id);wp_nonce_field('yt_news_local_init');submit_button(__('Initialize local consent storage','yt-news'));echo '</form>';
            }else{echo '<p>'.esc_html__('Check prior storage readiness or report the diagnostic; do not reset existing tables.','yt-news').'</p>';}
            echo '</div>';return;
        }
        if($id===''){echo '<p><a href="'.esc_url(admin_url('admin.php?page=yt-news-subscribers')).'">'.esc_html__('Choose a synthetic subscriber under Subscribers.','yt-news').'</a></p></div>';return;}
        $issued=null;$issued_list=0;$issued_version=0;$unsubscribe=null;$confirmation=null;
        if(($_SERVER['REQUEST_METHOD']??'')==='POST'){
            $op=$this->field('op',$_POST);$list=$this->number($this->field('list_id',$_POST));$version=$this->number($this->field('version',$_POST));
            if(!in_array($op,['request','confirm','withdraw','withdraw_all','hold','legacy_init','legacy_review','budget_init','unsubscribe_link','simulate_notice'],true)||$list<0||$version<0){wp_die(esc_html__('Invalid action.','yt-news'),'', ['response'=>400]);}
            $intent=$this->number($this->field('intent',$_POST));
            if($op==='simulate_notice'&&($intent<1||$list<1||$version<1)){wp_die(esc_html__('Invalid action.','yt-news'),'', ['response'=>400]);}
            $this->post('yt_news_local_'.$op.'_'.$id.'_'.$list.'_'.$version.($op==='simulate_notice'?'_'.$intent:''));
            if(in_array($op,['withdraw','withdraw_all'],true)&&$this->field('ack',$_POST)!=='yes'){wp_die(esc_html__('Confirm the scoped withdrawal first.','yt-news'),'', ['response'=>400]);}
            if($op==='unsubscribe_link'){
                $r=$this->service->issue_unsubscribe($id,$list);
            }elseif($op==='simulate_notice'){
                if(!$this->canSimulate()){wp_die(esc_html__('Permission denied.','yt-news'),'', ['response'=>403]);}
                $r=['state'=>ConfirmationRehearsal::manual($id,$list,$version,$intent)];
            }elseif($op==='request'&&isset($_POST['visitor_link'])){
                $mode=$this->field('visitor_link',$_POST);
                if(!in_array($mode,['yes','queue'],true)){wp_die(esc_html__('Invalid action.','yt-news'),'', ['response'=>400]);}
                if($mode==='queue'&&!$this->canSimulate()){wp_die(esc_html__('Permission denied.','yt-news'),'', ['response'=>403]);}
                $r=$this->service->issue_confirmation($id,$list,$version,$this->field('ack',$_POST)==='yes',$mode==='queue');
                if(!is_wp_error($r)&&!empty($r['queued'])){$r['state']='notice_queued';}
            }elseif($op==='budget_init'){
                $r=$list===0&&$version===0?$this->service->initialize_budget():new \WP_Error('budget_storage');
                if($r===true){$r=['state'=>'budget_ready'];}
            }elseif($op==='legacy_init'){
                $r=$list===0&&$version===0?$this->service->initialize_legacy():new \WP_Error('legacy_invalid');
                if($r===true){$r=['state'=>'legacy_ready'];}
            }elseif($op==='legacy_review'){
                $date=$this->field('legacy_verified',$_POST);
                $date=preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/D',$date)?str_replace('T',' ',$date).':00':'';
                $r=$this->service->admit_legacy($id,$list,$version,$this->field('legacy_source',$_POST),$this->field('legacy_ref',$_POST),$date,$this->field('ack',$_POST)==='yes');
            }else{
                $r=$this->service->action($op,$id,$list,$version,$this->field('ack',$_POST)==='yes',trim($this->field('token',$_POST)),$this->number($this->field('intent',$_POST)),$this->field('hold_reason',$_POST));
            }
            if(is_wp_error($r)){$this->message($r->get_error_code());}else{$this->message($r['state']);if(isset($r['token'])){$issued=$r;$issued_list=$list;$issued_version=$version;}if(isset($r['unsubscribe_token'])){$unsubscribe=$r['unsubscribe_token'];}if(isset($r['confirmation_token'])){$confirmation=$r['confirmation_token'];}}
        }
        echo '<p><a href="'.esc_url(add_query_arg(['page'=>'yt-news-subscribers','subscriber'=>$id],admin_url('admin.php'))).'">'.esc_html__('Back to subscriber','yt-news').'</a></p>';
        $data=$this->service->inspect($id);
        if(is_wp_error($data)){$this->message($data->get_error_code());echo '</div>';return;}
        $data['history']=self::display_history($data['history'],gmdate('Y-m-d H:i:s'));
        echo '<h2>'.esc_html($data['email']).'</h2><p>'.esc_html__('Actual status:','yt-news').' '.esc_html($data['status']).' — '.esc_html__('delivery disabled','yt-news').'</p>';
        if(is_array($issued)){
            echo '<div class="notice notice-info inline"><p>'.esc_html__('Inert confirmation capture. Copy this token; it is not emailed and is displayed only now.','yt-news').'</p>';
            printf('<p>%s #%d / v%d — %s #%d — %s %s</p>',esc_html__('List','yt-news'),$issued_list,$issued_version,esc_html__('Intent','yt-news'),(int)$issued['intent'],esc_html__('Expires UTC','yt-news'),esc_html($issued['expires']));
            echo '<p><label for="yt-local-token-capture">'.esc_html__('Token','yt-news').'</label><br><input id="yt-local-token-capture" class="large-text code" type="text" readonly autocomplete="off" value="'.esc_attr($issued['token']).'"></p></div>';
        }
        if(is_string($confirmation)){
            $link=admin_url('admin-post.php?action=yt_news_fixture_confirmation').'#'.$confirmation;
            echo '<div class="notice notice-info inline"><p>'.esc_html__('This private test link is not emailed. Opening it does not confirm the subscription.','yt-news').'</p><p><a class="button button-primary" target="_blank" rel="noopener noreferrer" href="'.esc_url($link).'">'.esc_html__('Open test confirmation page','yt-news').'</a></p><p><label>'.esc_html__('Test link','yt-news').'<input class="large-text code" type="text" readonly value="'.esc_attr($link).'"></label></p></div>';
            if(empty($r['queued'])){ConfirmationCapture::panel($confirmation,$r['issued'],$r['binding'],$r['labels'],$data['email']);}
        }
        if(is_string($unsubscribe)){
            $link=admin_url('admin-post.php?action=yt_news_fixture_unsubscribe').'#'.$unsubscribe;
            echo '<div class="notice notice-info inline"><p>'.esc_html__('This private test link is not emailed. Opening it does not unsubscribe until you choose an action.','yt-news').'</p><p><a class="button button-primary" target="_blank" rel="noopener noreferrer" href="'.esc_url($link).'">'.esc_html__('Open test unsubscribe page','yt-news').'</a></p><p><label>'.esc_html__('Test link','yt-news').'<input class="large-text code" type="text" readonly value="'.esc_attr($link).'"></label></p></div>';
        }
        if($data['global']>0){
            echo '<p>'.esc_html($data['hold']===null&&$data['status']==='unverified'?__('Site-wide fixture withdrawal recorded. Only a fresh explicit request and confirmation may grant a newly selected scope.','yt-news'):__('Site-wide fixture withdrawal recorded. This subscriber is blocked from requesting any new consent.','yt-news')).'</p>';
        }
        $reasons=[
            'objection'=>__('Confirmed objection (simulated)','yt-news'),
            'complaint'=>__('Complaint (simulated)','yt-news'),
            'provider_hold'=>__('Provider restriction (simulated)','yt-news'),
            'uncertain'=>__('Unresolved status (simulated)','yt-news')
        ];
        echo '<hr><h3>'.esc_html__('Protective fixture block','yt-news').'</h3>';
        if($data['hold']!==null){
            echo '<p><strong>'.esc_html($reasons[$data['hold']['state']]).'</strong> — '.esc_html__('All scopes blocked. Controlled review is required; release is unavailable in this build.','yt-news').'</p>';
        }elseif(in_array($data['status'],['unverified','review'],true)){
            echo '<p>'.esc_html__('Simulate a hard block on this test mailbox. Unlike ordinary withdrawal, a fresh request cannot restore consent. This changes the synthetic subscriber to suppressed; no release is available here.','yt-news').'</p>';
            $this->form($id,0,0,'hold');
            echo '<label for="yt-hold-reason">'.esc_html__('Reason','yt-news').'</label> <select id="yt-hold-reason" name="hold_reason" required><option value="">'.esc_html__('Choose a reason','yt-news').'</option>';
            foreach($reasons as $key=>$label){printf('<option value="%s">%s</option>',esc_attr($key),esc_html($label));}
            echo '</select><p><label><input type="checkbox" name="ack" value="yes" required> '.esc_html__('I confirm the site-wide protective block of this synthetic subscriber.','yt-news').'</label></p>';
            submit_button(__('Record protective block','yt-news'),'secondary');echo '</form>';
        }else{
            echo '<p>'.esc_html__('Existing suppression has no classified fixture reason. It remains blocked.','yt-news').'</p>';
        }
        if(!$data['choices']){echo '<p>'.esc_html__('First associate one or more active test lists with published notices.','yt-news').'</p>';}
        if($data['choices']&&Access::can(Access::SETUP)&&(!UnsubscribeToken::available()||!is_ssl()||wp_parse_url(admin_url(),PHP_URL_SCHEME)!=='https')){
            echo '<p>'.esc_html__('Visitor unsubscribe links require HTTPS and PHP sodium. Administrative withdrawal remains available.','yt-news').'</p>';
        }
        if($data['status']==='unverified'&&$data['choices']&&$data['budget_status']!=='ready'){
            echo '<h3>'.esc_html__('Consent request protection','yt-news').'</h3>';
            if($data['budget_status']==='uninitialized'&&Access::can(Access::SETUP)){
                $this->form($id,0,0,'budget_init');submit_button(__('Enable request protection','yt-news'),'secondary');echo '</form>';
            }else{echo '<p>'.esc_html__('Request protection is blocked. New requests and confirmations are unavailable; withdrawal remains available.','yt-news').'</p>';}
        }
        if($data['legacy_ready']!=='ready'&&$data['status']==='unverified'&&$data['choices']){
            echo '<h3>'.esc_html__('Review existing consent','yt-news').'</h3>';
            if($data['legacy_ready']==='uninitialized'&&Access::can(Access::SETUP)){
                $this->form($id,0,0,'legacy_init');submit_button(__('Enable legacy evidence review','yt-news'),'secondary');echo '</form>';
            }else{echo '<p>'.esc_html__('Legacy evidence storage not ready.','yt-news').'</p>';}
        }
        $held=$this->canSimulate()&&RestoreAdmin::warning();
        foreach($data['choices'] as $l){
            $list=(int)$l['id'];$version=(int)$l['purpose_version'];
            printf('<hr><h3>%s (#%d / v%d)</h3><p><strong>%s</strong></p>',esc_html($l['title']),$list,$version,esc_html($l['fixture_granted']?__('Fixture grant current','yt-news'):__('No current fixture grant','yt-news')));
            $this->notice($id,$list,$data['history'],$held);
            if($l['available']){
                echo '<p>'.nl2br(esc_html($l['notice'])).'</p>';
                if(!$l['fixture_granted']){
                    if($data['budget_status']==='ready'){
                    $this->form($id,$list,$version,'request');
                    echo '<label><input type="checkbox" name="ack" value="yes" required> '.esc_html__('Simulate agreeing to this notice and explicitly requesting or resuming only this selected list.','yt-news').'</label>';
                    if(Access::can(Access::SETUP)&&ConfirmationToken::available()&&is_ssl()&&wp_parse_url(admin_url(),PHP_URL_SCHEME)==='https'){
                        echo '<p><button class="button button-primary" name="visitor_link" value="yes">'.esc_html__('Create test confirmation link','yt-news').'</button>';
                        if(!$held&&$this->canSimulate()){
                            echo ' <button class="button" name="visitor_link" value="queue" style="max-width:100%;white-space:normal">'.esc_html__('Queue test confirmation','yt-news').'</button></p>'
                                .'<p class="description">'.esc_html__('Queueing creates a private link and adds a simulation to the queue. Each simulated confirmation uses one shared test slot. It sends no email and grants no consent.','yt-news').'</p>';
                        }else{echo '</p>';}
                        echo '<details><summary>'.esc_html__('Manual token test','yt-news').'</summary>';
                        submit_button(__('Request (inert capture)','yt-news'),'secondary');echo '</details>';
                    }else{submit_button(__('Request (inert capture)','yt-news'),'secondary');}
                    echo '</form>';
                    foreach($data['history'] as $h){if((int)$h['list_id']!==$list||(int)$h['version']!==$version||$h['kind']!=='intent'||$h['state']!=='pending'){continue;}
                        $visitorIntent=false;
                        foreach($data['history'] as $assertion){if((int)$assertion['id']===(int)$h['ref_id']&&$assertion['kind']==='assert'&&$assertion['state']==='visitor'){$visitorIntent=true;break;}}
                        if($visitorIntent){echo '<p>'.esc_html__('Visitor confirmation link pending. Use the originally captured link; it cannot be recovered here.','yt-news').'</p>';continue;}
                        $this->form($id,$list,$version,'confirm');$this->hidden('intent',(string)$h['id']);
                        printf('<label for="yt-local-confirm-%d">%s #%d</label><br><input id="yt-local-confirm-%d" name="token" class="regular-text code" type="text" maxlength="64" required autocomplete="off">',(int)$h['id'],esc_html__('Paste token for intent','yt-news'),(int)$h['id'],(int)$h['id']);
                        submit_button(__('Confirm fixture scope','yt-news'));echo '</form>';
                    }
                    }
                    if($data['legacy_ready']==='ready'&&(int)$l['generation']===0){
                        echo '<details><summary>'.esc_html__('Review existing consent (test)','yt-news').'</summary>';
                        $this->form($id,$list,$version,'legacy_review');
                        echo '<p>'.esc_html__('For a previously verified opt-in matching this exact notice. Use fictional evidence only. A plain import is not consent.','yt-news').'</p>';
                        printf('<p><label for="yt-legacy-source-%1$d">%2$s</label> <select id="yt-legacy-source-%1$d" name="legacy_source" required><option value="">%3$s</option><option value="newsletter_export">%4$s</option><option value="controller_record">%5$s</option></select></p>',$list,esc_html__('Evidence source','yt-news'),esc_html__('Choose source','yt-news'),esc_html__('Previous newsletter system','yt-news'),esc_html__('Controller record','yt-news'));
                        printf('<p><label for="yt-legacy-ref-%1$d">%2$s</label> <input id="yt-legacy-ref-%1$d" name="legacy_ref" class="regular-text" maxlength="64" required pattern="TEST-[A-Z0-9_\-]{1,59}" aria-describedby="yt-legacy-ref-help-%1$d" placeholder="TEST-001"><br><span id="yt-legacy-ref-help-%1$d" class="description">%3$s</span></p>',$list,esc_html__('Synthetic evidence reference','yt-news'),esc_html__('Start with TEST- followed by uppercase letters, digits, hyphens or underscores, e.g. TEST-001.','yt-news'));
                        printf('<p><label for="yt-legacy-date-%1$d">%2$s</label> <input id="yt-legacy-date-%1$d" name="legacy_verified" type="datetime-local" required max="%3$s"></p>',$list,esc_html__('Original verified opt-in (UTC)','yt-news'),esc_attr(gmdate('Y-m-d\TH:i')));
                        echo '<p><label><input type="checkbox" name="ack" value="yes" required> '.esc_html__('I confirm this simulated evidence documents a verified opt-in for this exact list and notice version.','yt-news').'</label></p>';
                        submit_button(__('Record reviewed evidence','yt-news'),'secondary');echo '</form></details>';
                    }
                }
            }else{echo '<p>'.esc_html__('No new requests allowed for this scope.','yt-news').'</p>';}
            if(Access::can(Access::SETUP)&&UnsubscribeToken::available()&&is_ssl()&&wp_parse_url(admin_url(),PHP_URL_SCHEME)==='https'){
                $this->form($id,$list,$version,'unsubscribe_link');
                submit_button(__('Create test unsubscribe link','yt-news'),'secondary');echo '</form>';
            }
            $this->form($id,$list,$version,'withdraw');
            echo '<label><input type="checkbox" name="ack" value="yes" required> '.esc_html__('Simulate withdrawing this list only.','yt-news').'</label>';submit_button(__('Withdraw this list','yt-news'),'secondary');echo '</form>';
        }
        if($data['legacy_records']){
            echo '<h3>'.esc_html__('Reviewed legacy evidence (test)','yt-news').'</h3><table class="widefat striped"><thead><tr><th>'.esc_html__('List / version','yt-news').'</th><th>'.esc_html__('Source / reference','yt-news').'</th><th>'.esc_html__('Verified UTC','yt-news').'</th><th>'.esc_html__('Reviewed UTC','yt-news').'</th></tr></thead><tbody>';
            foreach($data['legacy_records'] as $e){printf('<tr><td>#%d / v%d</td><td>%s / %s</td><td>%s</td><td>%s</td></tr>',(int)$e['list_id'],(int)$e['version'],esc_html($e['source']),esc_html($e['evidence_ref']),esc_html($e['verified_at']),esc_html($e['reviewed_at']));}
            echo '</tbody></table>';
        }
        echo '<hr><h3>'.esc_html__('Site-wide fixture withdrawal','yt-news').'</h3>';
        $this->form($id,0,0,'withdraw_all');echo '<label><input type="checkbox" name="ack" value="yes" required> '.esc_html__('Simulate withdrawing all lists.','yt-news').'</label>';submit_button(__('Withdraw all','yt-news'),'secondary');echo '</form>';
        echo '<h2>'.esc_html__('Local fixture event history','yt-news').'</h2><p>'.esc_html__('Latest 100 events. Not actual consent evidence. UTC.','yt-news').'</p>';
        echo '<table class="widefat striped"><thead><tr><th>'.esc_html__('Event','yt-news').'</th><th>'.esc_html__('Scope / version','yt-news').'</th><th>'.esc_html__('Kind / state','yt-news').'</th><th>'.esc_html__('Time','yt-news').'</th><th>'.esc_html__('Generation / reference','yt-news').'</th></tr></thead><tbody>';
        foreach($data['history'] as $h){printf('<tr><td>#%d</td><td>#%d / v%d</td><td>%s / %s</td><td>%s</td><td>%d / %d</td></tr>',(int)$h['id'],(int)$h['list_id'],(int)$h['version'],esc_html($h['kind']),esc_html($h['state']),esc_html($h['created_at']),(int)$h['generation'],(int)$h['ref_id']);}echo '</tbody></table></div>';
    }
}
