<?php
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

final class SubscriberAdmin
{
    public static function capacity(?int $count): bool {
        if($count===null){
            echo '<p>'.esc_html__('Subscriber data could not be read.','yt-news').'</p>';
            return false;
        }
        echo '<p><strong>'.sprintf(esc_html__('%s of 5,000 subscriber slots used.','yt-news'),esc_html(number_format_i18n($count))).'</strong> '
            .esc_html__('Each address counts once across all lists, including unverified and suppressed addresses. Erased addresses do not count.','yt-news').'</p>';
        if($count>=Subscribers::MAX_SUBSCRIBERS){
            echo '<p>'.esc_html__('This site has reached its limit of 5,000 subscribers. You can still manage existing subscribers.','yt-news').'</p>';
            return false;
        }
        return true;
    }
    private $service;
    public function __construct(Subscribers $service) { $this->service=$service; }

    public function register(): void {
        add_action('admin_menu',[$this,'menu'],20);
        add_action('admin_post_yt_news_sub_init',[$this,'initialize']);
        add_action('admin_post_yt_news_sub_create',[$this,'create']);
        add_action('admin_post_yt_news_sub_membership',[$this,'membership']);
        add_action('admin_post_yt_news_sub_suppress',[$this,'suppress']);
        if (Foundation::alpha()) {
            add_action('admin_post_yt_news_sub_export',[$this,'export']);
        }
        add_action('admin_post_yt_news_marker_init',[$this,'initialize_markers']);
    }
    public function menu(): void {
        add_submenu_page('yt-news',__('Subscribers','yt-news'),__('Subscribers','yt-news'),Foundation::CAP,'yt-news-subscribers',[$this,'page']);
    }
    private function field(string $name): string { return isset($_POST[$name]) && is_string($_POST[$name]) ? wp_unslash($_POST[$name]) : ''; }
    private function require_post(string $cap,string $nonce): void {
        if (($_SERVER['REQUEST_METHOD']??'')!=='POST' || !current_user_can($cap)) { wp_die(esc_html__('Permission denied.','yt-news'),'', ['response'=>403]); }
        check_admin_referer($nonce);
    }
    private function redirect($result,string $success,string $id='',string $view=''): void {
        $code=is_wp_error($result)?$result->get_error_code():$success;
        $url=['page'=>'yt-news-subscribers','yt_news_result'=>$code];
        if (Subscribers::valid_id($id)) { $url['subscriber']=$id; }
        if ($view==='privacy') { $url['view']='privacy'; }
        wp_safe_redirect(add_query_arg($url,admin_url('admin.php'))); exit;
    }
    public function initialize(): void {
        $this->require_post(Access::SETUP,'yt_news_sub_init'); $this->redirect($this->service->initialize(),'sub_ready');
    }
    public function create(): void {
        $this->require_post(Foundation::CAP,'yt_news_sub_create_v2');
        $result=$this->service->create($this->field('yt_news_email'),$id);
        $this->redirect($result,'sub_created',$id??'');
    }
    public function membership(): void {
        $id=$this->field('yt_news_subscriber'); $raw=$this->field('yt_news_list'); $action=$this->field('yt_news_member_action');
        if (!Subscribers::valid_id($id) || !preg_match('/^[1-9][0-9]{0,18}$/D',$raw) || (string)(int)$raw!==$raw || !in_array($action,['add','remove'],true)) { wp_die(esc_html__('Invalid action.','yt-news'),'', ['response'=>400]); }
        $this->require_post(Foundation::CAP,'yt_news_member_'.$id.'_'.$action.($action==='remove'?'_'.$raw:''));
        $this->redirect($this->service->membership($id,(int)$raw,$action==='remove'),$action==='remove'?'member_removed':'member_pending',$id);
    }
    public function suppress(): void {
        $id=$this->field('yt_news_subscriber');
        if (!Subscribers::valid_id($id)) { wp_die(esc_html__('Invalid subscriber.','yt-news'),'', ['response'=>400]); }
        $this->require_post(Foundation::CAP,'yt_news_suppress_'.$id);
        if ($this->field('confirm_suppress')!=='yes') { wp_die(esc_html__('Confirm the global block first.','yt-news'),'', ['response'=>400]); }
        $this->redirect($this->service->suppress($id),'subscriber_blocked',$id);
    }
    public function export(): void {
        if (!Foundation::alpha()) { wp_die(esc_html__('Permission denied.','yt-news'),'', ['response'=>403]); }
        $id=$this->field('yt_news_subscriber');
        if (!Subscribers::valid_id($id)) { wp_die(esc_html__('Invalid subscriber.','yt-news'),'', ['response'=>400]); }
        $this->require_post(Access::PRIVACY,'yt_news_export_'.$id);
        if(!Access::can(Access::SETUP)){wp_die(esc_html__('Permission denied.','yt-news'),'', ['response'=>403]);}
        $data=$this->service->privacy_export($id);
        if (is_wp_error($data)) { $this->redirect($data,'',$id,'privacy'); }
        $json=wp_json_encode($data,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) { $this->redirect(new \WP_Error('privacy_read'),'',$id,'privacy'); }
        if (headers_sent()) { wp_die(esc_html__('Export cannot be downloaded securely.','yt-news'),'', ['response'=>500]); }
        nocache_headers();
        header('Cache-Control: no-store, private, max-age=0');
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="yt-news-subscriber.json"');
        header('X-Content-Type-Options: nosniff');
        echo $json; exit;
    }
    public function initialize_markers(): void {
        $id=$this->field('yt_news_subscriber');
        if(!Subscribers::valid_id($id)){wp_die(esc_html__('Invalid subscriber.','yt-news'),'', ['response'=>400]);}
        $this->require_post(Access::PRIVACY,'yt_news_marker_init_'.$id);
        if(!Access::can(Access::SETUP)){wp_die(esc_html__('Permission denied.','yt-news'),'', ['response'=>403]);}
        if($this->field('confirm_private')!=='yes'){wp_die(esc_html__('Confirm private host storage first.','yt-news'),'', ['response'=>400]);}
        $this->redirect($this->service->initialize_markers(),'marker_ready',$id,'privacy');
    }
    public static function addressLabel(string $email): string {
        return Subscribers::isTestAddress($email) ? __('Test address','yt-news') : __('Real address','yt-news');
    }

    private function status(string $status): string {
        return match($status) {
            'erased'=>__('Address removed — re-import blocked','yt-news'),
            'suppressed'=>__('Suppressed — blocked from all lists','yt-news'),
            'review'=>__('Review required — not eligible','yt-news'),
            'unverified'=>__('Check consent per list','yt-news'),
            default=>__('Unknown status — not eligible','yt-news'),
        };
    }
    private function notice(): void {
        $code=isset($_GET['yt_news_result']) && is_string($_GET['yt_news_result'])?sanitize_key(wp_unslash($_GET['yt_news_result'])):'';
        $messages=[
            'rectified'=>__('Address corrected. The old address is blocked. The new record starts without lists or consent.','yt-news'),
            'subscriber_erased'=>__('Address, list associations and test consent history removed. A fingerprint remains to prevent re-import.','yt-news'),
            'privacy_read'=>__('Privacy export unavailable. No data downloaded.','yt-news'),
            'privacy_limit'=>__('The export is too large. Nothing was downloaded.','yt-news'),
            'privacy_write'=>__('Removal not confirmed. Inspect current state before retrying.','yt-news'),
            'privacy_uncertain'=>__('Removal outcome uncertain. Inspect current state before retrying.','yt-news'),
            'privacy_test_only'=>__('Use a verified privacy request. Block the address before erasure.','yt-news'),
            'marker_ready'=>__('Protected suppression key initialized. No subscriber data was changed.','yt-news'),
            'marker_path'=>__('Private key directory is unavailable. The host must allow a private directory outside the web root. No key was placed in the web root.','yt-news'),
            'marker_storage'=>__('Suppression key unavailable or inconsistent. Creating/importing records or removing addresses may be blocked. Do not reset or replace the key.','yt-news'),
            'marker_busy'=>__('Another subscriber protection operation is running. Inspect the result before retrying.','yt-news'),
            'subscriber_blocked'=>__('Subscriber suppressed across all lists. Historic associations retained.','yt-news'),
            'subscriber_suppressed'=>__('This mailbox is globally suppressed; no new record or association was created.','yt-news'),
            'suppression_uncertain'=>__('Suppression write uncertain. Inspect subscriber status before retrying.','yt-news'),
            'suppression_blocked'=>__('Subscriber unavailable or status not supported.','yt-news'),
            'sub_ready'=>__('Subscriber tables initialized and rollback verified.','yt-news'),
            'sub_created'=>__('Subscriber recorded as unverified. No consent or email was created.','yt-news'),
            'subscriber_exists'=>__('This exact mailbox is already recorded; no duplicate was created.','yt-news'),
            'subscriber_limit'=>__('This site has reached its limit of 5,000 subscribers. You can still manage existing subscribers.','yt-news'),
            'invalid_email'=>__('Enter a single mailbox address with an ASCII part before @. Internationalized domains require PHP intl; otherwise use their ASCII (punycode) form.','yt-news'),
            'case_collision'=>__('A local-part case variant conflicts with an existing mailbox. Existing record marked for review; no duplicate created.','yt-news'),
            'member_pending'=>__('Pending list association recorded. It grants no consent.','yt-news'),
            'member_removed'=>__('Association removed; historical record retained.','yt-news'),
            'membership_removed'=>__('A removed association cannot be reactivated here. A future verified consent workflow is required.','yt-news'),
            'membership_blocked'=>__('The subscriber is suppressed or in review, or the list is unavailable/archived.','yt-news'),
            'not_ready'=>__('Subscriber storage is not ready or permission is denied.','yt-news'),
            'subscriber_lock'=>__('Initialization lock unavailable. No automatic retry.','yt-news'),
            'subscriber_recovery'=>__('Existing or interrupted subscriber initialization requires recovery review.','yt-news'),
            'subscriber_schema'=>__('Subscriber schema verification failed. Actions remain disabled.','yt-news'),
            'subscriber_state'=>__('Subscriber readiness could not be saved.','yt-news'),
            'subscriber_transaction'=>__('Transaction verification failed. No automatic retry.','yt-news'),
            'subscriber_write'=>__('Subscriber write was not confirmed. No automatic retry.','yt-news'),
            'subscriber_read'=>__('Subscriber data could not be read.','yt-news'),
            'membership_write'=>__('Association write was not confirmed.','yt-news'),
            'membership_uncertain'=>__('Association outcome is uncertain; inspect current state before retrying.','yt-news'),
            'invalid_search'=>__('Invalid search.','yt-news'),
        ];
        if (isset($messages[$code])) {
            $success=in_array($code,['sub_ready','sub_created','member_pending','member_removed','subscriber_blocked','subscriber_erased','marker_ready','rectified'],true);
            printf('<div class="notice %s is-dismissible"><p>%s%s</p></div>',$success?'notice-success':'notice-warning',esc_html($messages[$code]),$success?'':' ('.esc_html($code).')');
        }
    }
    private function form(string $action): void {
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="'.esc_attr($action).'">';
    }
    public function page(): void {
        if (!current_user_can(Foundation::CAP)) { wp_die(esc_html__('Permission denied.','yt-news'),'', ['response'=>403]); }
        echo '<div class="wrap ytn-subscribers"><h1>'.esc_html__('Subscribers','yt-news').'</h1>';
        $this->notice();
        $ready=$this->service->readiness();
        if (!$ready['ready']) {
            echo '<p>'.esc_html__('Subscriber storage not ready.','yt-news').' <code>'.esc_html($ready['reason']).'</code></p>';
            if ($ready['reason']==='uninitialized' && Access::can(Access::SETUP)) {
                $this->form('yt_news_sub_init'); wp_nonce_field('yt_news_sub_init'); submit_button(__('Initialize subscriber storage','yt-news')); echo '</form>';
            } else { echo '<p>'.esc_html__('Check the Dashboard or report the diagnostic. Keep existing tables intact.','yt-news').'</p>'; }
            echo '</div>'; return;
        }
        $id=isset($_GET['subscriber'])&&is_string($_GET['subscriber'])?wp_unslash($_GET['subscriber']):'';
        if ($id!=='') { $this->detail($id); echo '</div>';return; }
        echo '<div class="notice notice-info inline"><p>'.esc_html__('Adding an address sends no email and grants no consent. Only test addresses ending in .invalid can take part in rehearsals.','yt-news').'</p></div>';
        $this->form_requests();
        if(self::capacity($this->service->subscriber_count())){
            echo '<section class="ytn-add-subscriber"><h2>'.esc_html__('Add subscriber','yt-news').'</h2>';
            $this->form('yt_news_sub_create'); wp_nonce_field('yt_news_sub_create_v2');
            echo '<p><label for="yt-news-email">'.esc_html__('Email address','yt-news').'</label> <input type="text" inputmode="email" autocomplete="off" class="regular-text" id="yt-news-email" name="yt_news_email" required maxlength="1024" autocapitalize="none" spellcheck="false" placeholder="reader@example.com"></p>';
            echo '<p class="description">'.esc_html(function_exists('idn_to_ascii')?__('Use an address you have permission to store. Internationalized domains are converted to ASCII.','yt-news'):__('Use an address you have permission to store. Enter internationalized domains in ASCII (punycode).','yt-news')).'</p>';
            submit_button(__('Add unverified subscriber','yt-news')); echo '</form></section>';
        }
        $query='';$status='';$type='';$list=0;$page=1;
        if(($_SERVER['REQUEST_METHOD']??'')==='POST' && isset($_POST['yt_news_search'])){
            check_admin_referer('yt_news_sub_search');
            $query=$this->field('yt_news_search');$status=$this->field('yt_news_status');
            $type=$this->field('yt_news_address_type');
            $raw=$this->field('yt_news_filter_list');
            $rawPage=$this->field('yt_news_page');
            if($raw!==''&&(!preg_match('/^(0|[1-9][0-9]{0,18})$/D',$raw)||(string)(int)$raw!==$raw)){$this->search_error();return;}
            if($rawPage!==''&&(!preg_match('/^[1-9][0-9]{0,3}$/D',$rawPage)||(int)$rawPage>2000)){$this->search_error();return;}
            $list=(int)$raw;$page=$rawPage===''?1:(int)$rawPage;
        }elseif(isset($_GET['list'])){
            $raw=is_string($_GET['list'])?wp_unslash($_GET['list']):'';
            if(!preg_match('/^[1-9][0-9]{0,18}$/D',$raw)||(string)(int)$raw!==$raw){$this->search_error();return;}
            $list=(int)$raw;
        }
        $lists=$this->service->filter_lists($list);$result=$this->service->search($query,$status,$list,$page,$type);
        if(is_wp_error($lists)||is_wp_error($result)){$this->search_error();return;}
        $rows=$result['rows'];
        echo '<h2>'.esc_html__('Subscriber records','yt-news').'</h2><form method="post" action="'.esc_url(admin_url('admin.php?page=yt-news-subscribers')).'" class="ytn-subscriber-filters">';
        wp_nonce_field('yt_news_sub_search');
        echo '<div><label for="yt-news-search">'.esc_html__('Email address','yt-news').'</label><br><input id="yt-news-search" class="regular-text" name="yt_news_search" type="search" value="'.esc_attr($query).'" maxlength="1024"></div>';
        echo '<div><label for="yt-news-address-type">'.esc_html__('Address type','yt-news').'</label><br><select id="yt-news-address-type" name="yt_news_address_type">';
        foreach([''=>__('All addresses','yt-news'),'real'=>__('Real addresses','yt-news'),'test'=>__('Test addresses','yt-news')] as $value=>$label){
            echo '<option value="'.esc_attr($value).'"'.selected($type,$value,false).'>'.esc_html($label).'</option>';
        }
        echo '</select></div>';
        echo '<div><label for="yt-news-status">'.esc_html__('Status','yt-news').'</label><br><select id="yt-news-status" name="yt_news_status">';
        foreach([''=>__('All statuses','yt-news'),'unverified'=>__('Check consent per list','yt-news'),'review'=>__('Review required','yt-news'),'suppressed'=>__('Blocked','yt-news'),'erased'=>__('Address removed','yt-news')] as $value=>$label){echo '<option value="'.esc_attr($value).'"'.selected($status,$value,false).'>'.esc_html($label).'</option>';}
        echo '</select></div><div><label for="yt-news-filter-list">'.esc_html__('Mailing list','yt-news').'</label><br><select id="yt-news-filter-list" name="yt_news_filter_list"><option value="0">'.esc_html__('All mailing lists','yt-news').'</option>';
        foreach($lists as $option){echo '<option value="'.esc_attr((string)$option['id']).'"'.selected($list,(int)$option['id'],false).'>'.esc_html($option['title'].($option['status']==='archived'?' — '.__('Archived','yt-news'):'')).'</option>';}
        echo '</select></div><button name="yt_news_page" value="1" class="button button-primary" type="submit">'.esc_html__('Filter','yt-news').'</button><a class="button" href="'.esc_url(admin_url('admin.php?page=yt-news-subscribers')).'">'.esc_html__('Clear','yt-news').'</a></form>';
        echo '<p>'.esc_html__('50 records per page. List filters include pending and blocked records. Choose All addresses to see erased records.','yt-news').'</p>';
        if(!$rows){echo '<p>'.esc_html__('No matching subscriber records on this page.','yt-news').'</p>'; $this->pagination($query,$status,$list,$page,$type,false);echo '</div>';return;}
        echo '<table class="widefat striped ytn-directory"><thead><tr><th>'.esc_html__('Email','yt-news').'</th><th>'.esc_html__('Status','yt-news').'</th><th>'.esc_html__('Action','yt-news').'</th></tr></thead><tbody>';
        foreach ($rows as $row) {
            $url=add_query_arg(['page'=>'yt-news-subscribers','subscriber'=>$row['id']],admin_url('admin.php'));
            echo '<tr><td>';
            if($row['status']==='erased'){
                echo esc_html__('(address removed)','yt-news');
            }else{
                echo '<a href="'.esc_url($url).'">'.esc_html($row['email']).'</a><br><span class="description">'.esc_html(self::addressLabel($row['email'])).'</span>';
            }
            echo '</td><td>'.esc_html($this->status($row['status'])).'</td><td><a href="'.esc_url($url).'">'.esc_html__('Manage subscriber','yt-news').'</a></td></tr>';
        }
        echo '</tbody></table>';
        $this->pagination($query,$status,$list,$page,$type,$result['more']);echo '</div>';
    }
    private function form_requests(): void {
        global $wpdb;
        if (!OptIn::allowed() || (new OptIn($wpdb))->readiness()!=='ready') { return; }
        $table=$wpdb->prefix.'yt_news_local_consent';
        $rows=$wpdb->get_results($wpdb->prepare(
            "SELECT i.subscriber_id,s.email,l.title,i.expires_at FROM %i i
            JOIN %i d ON d.subscriber_id=i.subscriber_id AND d.list_id=i.list_id AND d.version=i.version AND d.ref_id=i.id
            JOIN %i s ON s.id=i.subscriber_id AND s.status='unverified'
            JOIN %i l ON l.id=i.list_id AND l.status='active' AND l.purpose_version=i.version
            JOIN %i m ON m.subscriber_id=i.subscriber_id AND m.list_id=i.list_id AND m.status='pending'
            WHERE i.source='double_opt_in' AND i.kind='intent' AND i.state='queued' AND i.actor_id=0
            AND d.kind='dispatch' AND d.state='queued' AND d.source=i.source AND d.actor_id=0
            AND i.expires_at>%s ORDER BY i.id LIMIT 50",
            $table,$table,$wpdb->prefix.'yt_news_subscribers',$wpdb->prefix.'yt_news_lists',
            $wpdb->prefix.'yt_news_memberships',gmdate('Y-m-d H:i:s')),ARRAY_A);
        if (!$rows || $wpdb->last_error!=='') { return; }
        echo '<details class="ytn-add-subscriber"><summary><strong>'.esc_html__('Form requests awaiting review','yt-news').'</strong></summary><p>'
            .esc_html__('These requests have no recorded email attempt. Check your delivery settings. A new signup can send the confirmation automatically. Up to 50 requests are shown, oldest first. Expiry times are in UTC.','yt-news').'</p><ul>';
        foreach ($rows as $r) {
            echo '<li><a href="'.esc_url($this->detail_url($r['subscriber_id'])).'">'.esc_html($r['email']).'</a> · '
                .esc_html($r['title']).' · '.esc_html($r['expires_at']).' UTC</li>';
        }
        echo '</ul></details>';
    }
    private function search_error(): void {
        echo '<p>'.esc_html__('Subscriber search could not be completed. Clear the filters and try again.','yt-news').' <a href="'.esc_url(admin_url('admin.php?page=yt-news-subscribers')).'">'.esc_html__('Clear filters','yt-news').'</a></p></div>';
    }
    private function pagination(string $query,string $status,int $list,int $page,string $type,bool $more): void {
        echo '<form method="post" action="'.esc_url(admin_url('admin.php?page=yt-news-subscribers')).'" style="display:flex;align-items:center;gap:10px;margin-top:16px">';
        wp_nonce_field('yt_news_sub_search');
        foreach(['yt_news_search'=>$query,'yt_news_status'=>$status,'yt_news_filter_list'=>(string)$list,'yt_news_address_type'=>$type] as $name=>$value){echo '<input type="hidden" name="'.esc_attr($name).'" value="'.esc_attr($value).'">';}
        if($page>1){echo '<button type="submit" class="button" name="yt_news_page" value="'.esc_attr((string)($page-1)).'">'.esc_html__('Previous','yt-news').'</button>';}
        echo '<span>'.esc_html(sprintf(__('Page %d','yt-news'),$page)).'</span>';
        if($more&&$page<2000){echo '<button type="submit" class="button" name="yt_news_page" value="'.esc_attr((string)($page+1)).'">'.esc_html__('Next','yt-news').'</button>';}
        elseif($more){echo '<span>'.esc_html__('Refine your filters to view more results.','yt-news').'</span>';}
        echo '</form>';
    }
    private function detail_url(string $id,string $view='overview'): string {
        return add_query_arg(['page'=>'yt-news-subscribers','subscriber'=>$id,'view'=>$view],admin_url('admin.php'));
    }
    private function detail(string $id): void {
        echo '<p><a href="'.esc_url(admin_url('admin.php?page=yt-news-subscribers')).'">'.esc_html__('Back to subscribers','yt-news').'</a></p>';
        $data=$this->service->detail($id);
        if (is_wp_error($data)) { echo '<p>'.esc_html($data->get_error_code()).'</p>';return; }
        $row=$data['row'];
        $consent_admin=Access::can(Access::CONSENT);
        $privacy_admin=Access::can(Access::PRIVACY);
        $synthetic=$row['status']!=='erased' && is_string($row['email']) && Subscribers::isTestAddress($row['email']);
        $consent=$consent_admin && $synthetic && in_array($row['status'],['unverified','review','suppressed'],true);
        $privacy=$privacy_admin;
        $view=isset($_GET['view'])&&is_string($_GET['view'])?sanitize_key(wp_unslash($_GET['view'])):'';
        $result=isset($_GET['yt_news_result'])&&is_string($_GET['yt_news_result'])?sanitize_key(wp_unslash($_GET['yt_news_result'])):'';
        if ($view==='' && in_array($result,['marker_ready','subscriber_erased'],true)) { $view='privacy'; }
        $view=$privacy && $view==='privacy'?'privacy':'overview';
        echo '<style>
        .ytn-profile{max-width:1100px;margin-top:16px}
        .ytn-profile .ytn-header,.ytn-profile .ytn-card{background:#fff;border:1px solid #dcdcde;border-radius:6px;padding:20px;margin:0 0 16px}
        .ytn-profile .ytn-header h2{font-size:22px;line-height:1.35;margin:0 0 10px;overflow-wrap:anywhere}
        .ytn-status{display:inline-block;padding:5px 10px;border-radius:4px;background:#f0f0f1;font-weight:600}
        .ytn-status.suppressed{background:#fcf0f1;color:#8a2424}
        .ytn-status.erased{background:#e8f4eb;color:#14532d}
        .ytn-profile .nav-tab-wrapper{margin:0 0 20px}
        .ytn-profile .ytn-card h2{font-size:17px;margin:0 0 10px}
        .ytn-profile .ytn-card h3{margin:16px 0 8px}
        .ytn-profile .ytn-card p{max-width:76ch}
        .ytn-profile .ytn-card .submit{padding:0;margin:12px 0 0}
        .ytn-profile .ytn-card details{margin-top:16px}
        .ytn-profile .ytn-card summary{cursor:pointer;color:#2271b1}
        .ytn-profile .ytn-card code{overflow-wrap:anywhere}
        .ytn-profile .ytn-good{border-left:4px solid #008a20;background:#edfaef;padding:12px;margin:12px 0}
        .ytn-profile .ytn-danger{border-left:4px solid #b32d2e}
        .ytn-profile .ytn-danger-button{color:#b32d2e!important;border-color:#b32d2e!important}
        .ytn-profile .ytn-danger-button:hover{background:#fcf0f1!important}
        .ytn-profile label{display:inline-block;margin:4px 0}
        .ytn-profile select{max-width:100%}
        </style>';
        echo '<div class="ytn-profile"><div class="ytn-header"><h2>'.esc_html($row['status']==='erased'?__('Address removed','yt-news'):$row['email']).'</h2><span class="ytn-status '.esc_attr($row['status']).'">'.esc_html($this->status($row['status'])).'</span></div>';
        if ($row['status']!=='erased') {
            echo '<p><strong>'.esc_html(self::addressLabel($row['email'])).'</strong> ';
            if (!$synthetic) {
                echo esc_html__('This address is excluded from rehearsals. Only confirmed subscriptions qualify for a newsletter.','yt-news');
            }
            echo '</p>';
        }
        echo '<nav class="nav-tab-wrapper" aria-label="'.esc_attr__('Subscriber sections','yt-news').'">';
        foreach (['overview'=>__('Overview','yt-news'),'privacy'=>__('Privacy','yt-news')] as $tab=>$label) {
            if ($tab==='privacy' && !$privacy) { continue; }
            echo '<a class="nav-tab'.($view===$tab?' nav-tab-active':'').'"'.($view===$tab?' aria-current="page"':'').' href="'.esc_url($this->detail_url($id,$tab)).'">'.esc_html($label).'</a>';
            if ($tab==='overview' && $consent) {
                echo '<a class="nav-tab" href="'.esc_url(add_query_arg(['page'=>'yt-news-local-consent','subscriber'=>$id],admin_url('admin.php'))).'">'.esc_html__('Consent','yt-news').'</a>';
            }
        }
        echo '</nav>';
        if ($view==='privacy') {
            $this->privacy_detail($id,$row);
            echo '</div>'; return;
        }
        echo '<section class="ytn-card"><h2>'.esc_html__('Mailing lists','yt-news').'</h2>';
        $optIn = !$synthetic && $row['status']==='unverified' && class_exists(OptInAdmin::class, false);
        $states = $optIn ? OptInAdmin::states($id) : [];
        global $wpdb;
        $history = !$synthetic && $row['status']!=='erased' && class_exists(Withdrawal::class,false)
            ? (new Withdrawal($wpdb))->history($id) : [];
        $withdrawals=$history['withdrawn']??[];
        if (isset($withdrawals[0])) {
            echo '<p><strong>'.esc_html__('Unsubscribed from all newsletters','yt-news').'</strong> '
                .esc_html($withdrawals[0]).' UTC</p>';
        }
        $this->member_table($id,$data,$states,$withdrawals,$history['sent']??[]);
        $associated=array_column($data['members'],null,'list_id');
        $available=array_filter($data['lists'],static fn($list)=>!isset($associated[$list['id']]));
        if ($row['status']==='unverified' && $available) {
            echo '<h3>'.esc_html__('Add to mailing list','yt-news').'</h3>';
            $this->form('yt_news_sub_membership'); wp_nonce_field('yt_news_member_'.$id.'_add');
            echo '<input type="hidden" name="yt_news_subscriber" value="'.esc_attr($id).'"><input type="hidden" name="yt_news_member_action" value="add"><label for="yt-news-list">'.esc_html__('List','yt-news').'</label> <select id="yt-news-list" name="yt_news_list">';
            foreach ($available as $list) { printf('<option value="%s">%s (#%s)</option>',esc_attr((string)$list['id']),esc_html($list['title']),esc_html((string)$list['id'])); }
            echo '</select>'; submit_button(__('Add to list (pending consent)','yt-news')); echo '</form>';
        } elseif ($row['status']==='unverified' && !$data['lists']) {
            echo '<p>'.esc_html__('No active mailing lists available. Create an active list first.','yt-news').' <a href="'.esc_url(admin_url('admin.php?page=yt-news-lists')).'">'.esc_html__('Mailing Lists','yt-news').'</a></p>';
        }

        echo '</section>';
        if ($optIn) { OptInAdmin::panel($data,$states); }
        if (in_array($row['status'],['unverified','review','suppressed'],true)) {
            echo '<section class="ytn-card"><h2>'.esc_html__('Email block','yt-news').'</h2>';
        if (in_array($row['status'],['unverified','review'],true)) {
            echo '<p>'.esc_html__('Permanently block this address across all mailing lists. Existing list records are kept; this cannot be undone.','yt-news').'</p>';
            $this->form('yt_news_sub_suppress'); wp_nonce_field('yt_news_suppress_'.$id);
            echo '<input type="hidden" name="yt_news_subscriber" value="'.esc_attr($id).'"><label><input type="checkbox" name="confirm_suppress" value="yes" required> '.esc_html__('I confirm the global block.','yt-news').'</label>';
            submit_button(__('Block subscriber','yt-news'),'secondary'); echo '</form>';
        } elseif ($row['status']==='suppressed') {
            echo '<p>'.esc_html__('Suppressed since (UTC):','yt-news').' '.esc_html($row['updated_at']).'. '.esc_html__('No reactivation is available. All retained associations are blocked.','yt-news').'</p>';
        }

            if ($row['status']==='suppressed' && $privacy) {
                echo '<p><a class="button button-primary" href="'.esc_url($this->detail_url($id,'privacy')).'">'.esc_html__('Manage data removal','yt-news').'</a></p>';
            }
            echo '</section>';
        }
        if (Foundation::alpha() && $consent && $row['status']==='unverified') {
            echo '<section class="ytn-card"><details style="margin-top:0"><summary>'.esc_html__('Development tools','yt-news').'</summary><p><a class="button" href="'.esc_url(add_query_arg(['page'=>'yt-news-consent-test','subscriber'=>$id],admin_url('admin.php'))).'">'.esc_html__('Open consent test','yt-news').'</a></p></details></section>';
        }
        echo '</div>';
    }
    private function member_table(string $id,array $data,array $states,array $withdrawals,array $sent): void {
        $row=$data['row'];

        if (!$data['members']) { echo '<p>'.esc_html__('Not on any mailing lists.','yt-news').'</p>';return; }
        echo '<table class="widefat striped ytn-members"><thead><tr><th>'.esc_html__('List','yt-news').'</th><th>'.esc_html__('Association','yt-news').'</th><th>'.esc_html__('List status','yt-news').'</th><th>'.esc_html__('Action','yt-news').'</th></tr></thead><tbody>';
        foreach ($data['members'] as $member) {
            $list=(int)$member['list_id'];
            $state=$states[$list]??null;
            $description=match(true) {
                isset($withdrawals[0]) || isset($withdrawals[$list])=>__('Unsubscribed','yt-news'),
                $member['membership']==='removed'=>__('Removed','yt-news'),
                $row['status']==='suppressed'=>__('Blocked','yt-news'),
                $state!==null=>OptInAdmin::label($state),
                default=>__('Pending','yt-news')
            };
            $listStatus=match($member['list_status']) {
                'active'=>__('Active','yt-news'),
                'archived'=>__('Archived','yt-news'),
                default=>__('Missing list','yt-news')
            };
            printf('<tr><td>%s (#%s)</td><td>%s</td><td>%s</td><td>',esc_html($member['title']??__('Missing list','yt-news')),
                $list,esc_html($description),esc_html($listStatus));
            if (isset($sent[$list]) && !isset($withdrawals[0]) && Withdrawal::canAssist()) {
                WithdrawalAdmin::button($id,$list);
            } elseif ($member['membership']==='pending') {
                $this->form('yt_news_sub_membership'); wp_nonce_field('yt_news_member_'.$id.'_remove_'.$member['list_id']);
                echo '<input type="hidden" name="yt_news_subscriber" value="'.esc_attr($id).'"><input type="hidden" name="yt_news_list" value="'.esc_attr((string)$member['list_id']).'"><input type="hidden" name="yt_news_member_action" value="remove">'; submit_button(__('Remove','yt-news'),'secondary small','submit',false);echo '</form>';
            }
            echo '</td></tr>';
        }
        echo '</tbody></table>';

    }
    private function privacy_detail(string $id,array $row): void {
        if (!Access::can(Access::PRIVACY)) { return; }
        $synthetic=$row['status']!=='erased' && is_string($row['email']) && Subscribers::isTestAddress($row['email']);
        if (in_array($row['status'],['unverified','review','suppressed'],true)) {
            echo '<section class="ytn-card"><h2>'.esc_html__('Privacy requests','yt-news').'</h2><p>'.esc_html__('Verify the request before exporting data, correcting an address or erasing a record.','yt-news').'</p><a class="button button-primary" href="'.esc_url(add_query_arg(['page'=>'yt-news-privacy','subscriber'=>$id],admin_url('admin.php'))).'">'.esc_html__('Open privacy requests','yt-news').'</a></section>';
        }
        echo '<section class="ytn-card ytn-danger"><h2>'.esc_html__('Erase subscriber data','yt-news').'</h2>';
        if ($row['status']==='erased') {
            echo '<div class="ytn-good">'.esc_html__('Address and list associations removed. A matching fingerprint remains to prevent re-import; it is not anonymous data.','yt-news').'</div>';
        } elseif ($row['status']==='suppressed') {
            $marker=$this->service->marker_status();
            if ($marker==='uninitialized'&&!Access::can(Access::SETUP)) {
                echo '<p>'.esc_html__('Ask your site administrator to enable protected suppression before erasure.','yt-news').'</p>';
            } elseif ($marker==='uninitialized') {
                echo '<p>'.esc_html__('First enable re-import protection. This is a one-time site setup and does not erase any subscriber.','yt-news').'</p><p>'.esc_html__('The host must allow a private storage directory outside the web root. Back up the key separately.','yt-news').'</p>';
                $this->form('yt_news_marker_init'); wp_nonce_field('yt_news_marker_init_'.$id);
                echo '<input type="hidden" name="yt_news_subscriber" value="'.esc_attr($id).'"><label><input type="checkbox" name="confirm_private" value="yes" required> '.esc_html__('I confirm this host permits private storage outside its public web root.','yt-news').'</label>';
                submit_button(__('Enable protected suppression','yt-news'),'primary'); echo '</form>';
            } elseif ($marker!=='ready') {
                echo '<p>'.esc_html__('Re-import protection is unavailable. Removal is blocked. Do not reset or replace the key.','yt-news').'</p>';
            } else {
                echo '<div class="ytn-good"><strong>'.esc_html__('Re-import protection is ready.','yt-news').'</strong> '.esc_html__('You can now process a verified erasure request.','yt-news').'</div>';
                echo '<p>'.esc_html__('Permanently remove this address, its original timestamps and all list associations. A matching fingerprint, record ID and removal timestamp remain to prevent re-import. This cannot be undone. Before removal, ensure the site administrator has separately backed up the private key. Do not downgrade.','yt-news').'</p>';
                echo '<p><a class="button button-primary" href="'.esc_url(add_query_arg(['page'=>'yt-news-privacy','subscriber'=>$id],admin_url('admin.php'))).'">'.esc_html__('Open erasure requests','yt-news').'</a></p>';
                if (Access::can(Access::SETUP)) {
                echo '<details><summary>'.esc_html__('Backup details (advanced)','yt-news').'</summary><p>'.esc_html__('Back up the private key separately. Do not downgrade the plugin after erasure. Key file in the parent of the public web root:','yt-news').' <code>'.esc_html($this->service->marker_backup_location()).'</code></p></details>';
                }
            }
        } else {
            echo '<p>'.esc_html__('Block the subscriber before erasing their data.','yt-news').' <a href="'.esc_url($this->detail_url($id)).'">'.esc_html__('Return to overview','yt-news').'</a></p>';
        }
        echo '</section>';
        if(!Foundation::alpha()||!$synthetic||!Access::can(Access::SETUP)){return;}
        echo '<section class="ytn-card"><details style="margin-top:0"><summary>'.esc_html__('Development tools','yt-news').'</summary><p>'.esc_html__('Download the current test record and list associations. Keep the file private.','yt-news').'</p>';
        $this->form('yt_news_sub_export'); wp_nonce_field('yt_news_export_'.$id);
        echo '<input type="hidden" name="yt_news_subscriber" value="'.esc_attr($id).'">';
        submit_button(__('Download subscriber data (JSON)','yt-news'),'secondary'); echo '</form></details></section>';
    }
}
