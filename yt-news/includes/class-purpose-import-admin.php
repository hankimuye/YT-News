<?php
namespace YTNews;
if (!defined('ABSPATH')) { exit; }

require_once __DIR__ . '/class-newsletter-languages.php';

final class PurposeImportAdmin {
    private PurposeImport $service;
    public function __construct(PurposeImport $service) { $this->service=$service; }
    public function register(): void {
        add_action('admin_menu',[$this,'menu'],30);
        add_action('admin_post_yt_news_purpose_init',[$this,'initialize']);
        add_action('admin_post_yt_news_publish_purpose',[$this,'publish']);
    }
    public function menu(): void {
        add_submenu_page('yt-news',__('Consent & Import','yt-news'),__('Consent & Import','yt-news'),Foundation::CAP,'yt-news-consent',[$this,'page']);
    }
    private function field(string $name,array $source): string {return isset($source[$name])&&is_string($source[$name])?wp_unslash($source[$name]):'';}
    private function integer(string $raw): int {return preg_match('/^(0|[1-9][0-9]{0,18})$/D',$raw)&&(string)(int)$raw===$raw?(int)$raw:-1;}
    private function url(int $id=0): string {return add_query_arg(['page'=>'yt-news-consent','list_id'=>$id],admin_url('admin.php'));}
    private function post(string $cap,string $nonce): void {
        if(($_SERVER['REQUEST_METHOD']??'')!=='POST'||!current_user_can($cap)){wp_die(esc_html__('Permission denied.','yt-news'),'', ['response'=>403]);}
        check_admin_referer($nonce);
    }
    private function redirect($result,string $success,int $id=0): void {
        wp_safe_redirect(add_query_arg('yt_news_result',is_wp_error($result)?$result->get_error_code():$success,$this->url($id)));exit;
    }
    public function initialize(): void {
        $this->post(Access::SETUP,'yt_news_purpose_init');$this->redirect($this->service->initialize(),'purpose_ready');
    }
    public function publish(): void {
        $id=$this->integer($this->field('list_id',$_POST));$version=$this->integer($this->field('version',$_POST));
        $this->post(Foundation::CAP,'yt_news_publish_purpose_'.$id);
        if($id<1||$version<0){wp_die(esc_html__('Invalid list or version.','yt-news'),'', ['response'=>400]);}
        $this->redirect($this->service->publish($id,$version,$this->field('notice',$_POST),$this->field('controller',$_POST),$this->field('locale',$_POST)),'purpose_saved',$id);
    }
    private function message(string $code): void {
        if($code===''){return;}
        $messages=[
          'purpose_ready'=>__('Consent-purpose storage initialized.','yt-news'),
          'purpose_saved'=>__('Notice version saved. No subscriber consent was granted.','yt-news'),
          'purpose_stale'=>__('Notice changed since this page was opened. Review the current version.','yt-news'),
          'purpose_invalid'=>__('Enter a plain-text notice, controller name and supported language.','yt-news'),
          'import_header'=>__('CSV must have one column headed email.','yt-news'),
          'import_file'=>__('Upload a CSV file no larger than 64 KiB.','yt-news'),
          'import_limit'=>__('CSV exceeds 100 data rows. Nothing imported.','yt-news'),
          'subscriber_limit'=>__('These new addresses would exceed the site limit of 5,000 subscribers. Nothing was imported. Upload a smaller file.','yt-news'),
          'subscriber_read'=>__('Subscriber data could not be read.','yt-news'),
          'marker_busy'=>__('Another subscriber protection operation is running. Inspect the result before retrying.','yt-news'),
          'import_empty'=>__('CSV contains no data rows.','yt-news'),
          'import_preview'=>__('Preview invalid or expired. Upload again.','yt-news'),
          'list_unavailable'=>__('List archived or notice version changed. Nothing further imported.','yt-news'),
        ];
        $success=in_array($code,['purpose_ready','purpose_saved'],true);
        printf('<div class="notice %s"><p>%s%s</p></div>',$success?'notice-success':'notice-warning',esc_html($messages[$code]??__('Operation not confirmed. Inspect current state before retrying.','yt-news')),$success?'':' ('.esc_html($code).')');
    }
    private function action_form(string $action): void {
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="'.esc_attr($action).'">';
    }
    private function hidden(string $name,string $value): void {
        printf('<input type="hidden" name="%s" value="%s">',esc_attr($name),esc_attr($value));
    }
    private function rows(array $rows): void {
        $labels=['new'=>__('Ready to import','yt-news'),'imported'=>__('Imported — unverified','yt-news'),'existing'=>__('Already exists — unchanged','yt-news'),'duplicate'=>__('Duplicate in file','yt-news'),'invalid'=>__('Invalid address or row','yt-news'),'ambiguous'=>__('Case conflict — skipped','yt-news'),'suppressed'=>__('Globally suppressed — unchanged','yt-news'),'blocked'=>__('Blocked — unchanged','yt-news'),'failed'=>__('Write/read failed','yt-news'),'uncertain'=>__('Outcome uncertain — inspect records','yt-news'),'not_processed'=>__('Not processed after a blocked or uncertain write','yt-news')];
        $counts=array_count_values(array_column($rows,'state'));
        echo '<ul>';
        foreach($counts as $state=>$count){printf('<li>%s: %d</li>',esc_html($labels[$state]??$state),$count);}
        echo '</ul><table class="widefat striped"><thead><tr><th>'.esc_html__('CSV row','yt-news').'</th><th>'.esc_html__('Outcome','yt-news').'</th><th>'.esc_html__('New address','yt-news').'</th></tr></thead><tbody>';
        foreach($rows as $r){
            $email=$r['state']==='new'?$r['email']:'';
            echo '<tr><td>'.(int)$r['row'].'</td><td>'.esc_html($labels[$r['state']]??$r['state']).'</td><td>';
            if($email!==''){
                echo esc_html($email).'<br><span class="description">'.esc_html(SubscriberAdmin::addressLabel($email)).'</span>';
            }
            echo '</td></tr>';
        }
        echo '</tbody></table>';
    }
    public function page(): void {
        if(!current_user_can(Foundation::CAP)){wp_die(esc_html__('Permission denied.','yt-news'),'', ['response'=>403]);}
        $id=$this->integer($this->field('list_id',$_GET));
        echo '<div class="wrap"><h1>'.esc_html__('Consent & Import','yt-news').'</h1><p>'.esc_html__('Only import addresses you have permission to store. New addresses remain unverified. Importing sends no email.','yt-news').'</p>';
        $this->message(sanitize_key($this->field('yt_news_result',$_GET)));
        $ready=$this->service->readiness();
        if(!$ready['ready']){
            echo '<p>'.esc_html__('Consent-purpose storage is not ready.','yt-news').' <code>'.esc_html($ready['reason']).'</code></p>';
            if($ready['reason']==='uninitialized'&&Access::can(Access::SETUP)){$this->action_form('yt_news_purpose_init');wp_nonce_field('yt_news_purpose_init');submit_button(__('Initialize consent-purpose storage','yt-news'));echo '</form>';}
            else{echo '<p>'.esc_html__('Check Subscribers and the Dashboard. Report the diagnostic and keep existing records intact.','yt-news').'</p>';}
            echo '</div>';return;
        }
        if(($_SERVER['REQUEST_METHOD']??'')==='POST'){
            $op=$this->field('yt_news_operation',$_POST);
            if($op==='preview'){
                $this->post(Foundation::CAP,'yt_news_import_preview');
                $file=$_FILES['yt_news_csv']??null;$version=$this->integer($this->field('version',$_POST));$target=$this->integer($this->field('list_id',$_POST));
                $r=is_array($file)&&($file['error']??null)===UPLOAD_ERR_OK&&is_string($file['tmp_name']??null)?$this->service->preview($file['tmp_name'],$target,$version):new \WP_Error('import_file');
                if(is_wp_error($r)){$this->message($r->get_error_code());}
                else{
                    printf('<h2>%s #%d / v%d</h2>',esc_html__('Import preview — list','yt-news'),$target,$version);
                    echo '<p>'.esc_html__('Check the list and address types before importing. Only new rows will be saved. This preview expires in 30 minutes.','yt-news').'</p>';$this->rows($r['rows']);
                    if(in_array('new',array_column($r['rows'],'state'),true)){
                        echo '<form method="post" action="'.esc_url($this->url($target)).'">';wp_nonce_field('yt_news_import_commit');$this->hidden('yt_news_operation','commit');$this->hidden('payload',$r['payload']);$this->hidden('signature',$r['sig']);submit_button(__('Confirm import of new unverified subscribers','yt-news'));echo '</form>';
                    }
                    echo '<p><a href="'.esc_url($this->url($target)).'">'.esc_html__('Cancel / return','yt-news').'</a></p></div>';return;
                }
            }elseif($op==='commit'){
                $this->post(Foundation::CAP,'yt_news_import_commit');$r=$this->service->commit($this->field('payload',$_POST),$this->field('signature',$_POST));
                if(is_wp_error($r)){$this->message($r->get_error_code());}
                else{echo '<h2>'.esc_html__('Import results','yt-news').'</h2>';$this->rows($r);echo '<p>'.esc_html__('New records are pending. Existing records stayed unchanged. No consent was granted and no email was sent.','yt-news').'</p><p><a href="'.esc_url(admin_url('admin.php?page=yt-news-subscribers')).'">'.esc_html__('View subscribers','yt-news').'</a></p></div>';return;}
            }else{wp_die(esc_html__('Invalid operation.','yt-news'),'', ['response'=>400]);}
        }
        $lists=$this->service->choices();
        if(is_wp_error($lists)){$this->message($lists->get_error_code());echo '</div>';return;}
        if(!$lists){echo '<p>'.esc_html__('Create an active mailing list first.','yt-news').' <a href="'.esc_url(admin_url('admin.php?page=yt-news-lists')).'">'.esc_html__('Mailing Lists','yt-news').'</a></p></div>';return;}
        if($id<=0){$id=(int)$lists[0]['id'];}$list=null;
        echo '<form method="get" action="'.esc_url(admin_url('admin.php')).'">';$this->hidden('page','yt-news-consent');
        echo '<label for="yt-purpose-list">'.esc_html__('Mailing list','yt-news').'</label> <select id="yt-purpose-list" name="list_id">';
        foreach($lists as $l){if((int)$l['id']===$id){$list=$l;}printf('<option value="%d" %s>%s (#%d)</option>',(int)$l['id'],selected($id,(int)$l['id'],false),esc_html($l['title']),(int)$l['id']);}
        echo '</select> ';submit_button(__('Open list','yt-news'),'secondary','submit',false);echo '</form>';
        if(!$list){echo '<p>'.esc_html__('Select an available active list.','yt-news').'</p></div>';return;}
        $version=(int)$list['purpose_version'];
        echo '<h2>'.esc_html__('Consent purpose notice','yt-news').'</h2><p>'.esc_html($version?__('Current version:','yt-news'):__('No notice yet.','yt-news')).($version?' '.esc_html((string)$version):'').'</p>';
        $site=trim(wp_strip_all_tags(html_entity_decode((string)get_bloginfo('name'),ENT_QUOTES,'UTF-8')));
        $site=preg_replace('/^the\s+/i','',$site)??$site;
        $locale = $list['locale'] ?? NewsletterLanguages::fromLocale(get_locale());
        $options = NewsletterLanguages::options();
        $defaults = [];
        if ($version === 0) {
            foreach ($options as $code=>$label) {
                $defaults[$code] = $site !== ''
                    ? sprintf(NewsletterLanguages::text($code, 'I agree to receive the %s newsletter by email. I can unsubscribe at any time using the link included in each newsletter.'), $site)
                    : NewsletterLanguages::text($code, 'I agree to receive the newsletter by email. I can unsubscribe at any time using the link included in each newsletter.');
            }
        }
        wp_enqueue_script('yt-news-list-notice', plugins_url('assets/list-notice.js', dirname(__DIR__) . '/yt-news.php'), [], Foundation::build(), true);
        if($version===0){echo '<p>'.esc_html__('Suggested starting text; adapt it to this list before saving.','yt-news').'</p>';}
        $this->action_form('yt_news_publish_purpose');wp_nonce_field('yt_news_publish_purpose_'.$id);$this->hidden('list_id',(string)$id);$this->hidden('version',(string)$version);
        echo '<p><label for="yt-controller">'.esc_html__('Controller name','yt-news').'</label><br><input class="regular-text" id="yt-controller" name="controller" required maxlength="191" value="'.esc_attr($list['controller']??'').'"></p>';
        echo '<p><label for="yt-notice">'.esc_html__('Purpose and consent notice (plain text)','yt-news').'</label><br><textarea id="yt-notice" class="large-text" name="notice" rows="5" maxlength="4000" required lang="'.esc_attr(NewsletterLanguages::tag($locale)).'">'.esc_textarea($version===0?$defaults[$locale]:($list['notice']??'')).'</textarea></p>';
        echo '<p><label for="yt-locale">'.esc_html__('Language','yt-news').'</label> <select id="yt-locale" name="locale">';
        foreach ($options as $code=>$label) {
            $hint = isset($defaults[$code]) ? ' data-suggestion="' . esc_attr($defaults[$code]) . '"' : '';
            echo '<option value="' . esc_attr($code) . '"' . $hint . selected($locale, $code, false) . '>' . esc_html($label) . '</option>';
        }
        echo '</select></p>';
        submit_button(__('Save notice version','yt-news'));echo '</form>';
        if($version>0){
            echo '<h3>'.esc_html__('Published notice history','yt-news').'</h3><p>'.esc_html__('Read-only, latest 100 versions. These are notice texts, not proof of subscriber consent.','yt-news').'</p>';
            $history=$this->service->history($id);
            if(is_wp_error($history)){$this->message($history->get_error_code());}
            else{
                echo '<table class="widefat striped"><thead><tr><th>'.esc_html__('Version','yt-news').'</th><th>'.esc_html__('Notice','yt-news').'</th><th>'.esc_html__('Controller / language','yt-news').'</th><th>'.esc_html__('Saved (UTC)','yt-news').'</th></tr></thead><tbody>';
                foreach($history as $h){printf('<tr><td>%d</td><td>%s</td><td>%s / %s</td><td>%s</td></tr>',(int)$h['version'],nl2br(esc_html($h['notice'])),esc_html($h['controller']),esc_html($h['locale']),esc_html($h['created_at']));}
                echo '</tbody></table>';
            }
        }
        echo '<hr><h2>'.esc_html__('Import subscribers from CSV','yt-news').'</h2>';
        if(!SubscriberAdmin::capacity($this->service->subscriber_count())){echo '</div>';return;}
        if($version<1||$list['notice']===null){echo '<p>'.esc_html__('Save a notice before importing to this list.','yt-news').'</p></div>';return;}
        echo '<p>'.esc_html__('Use one column named email, up to 100 addresses and 64 KiB. Existing addresses are skipped. Only .invalid addresses can join rehearsals.','yt-news').'</p>';
        echo '<form method="post" enctype="multipart/form-data" action="'.esc_url($this->url($id)).'">';wp_nonce_field('yt_news_import_preview');$this->hidden('yt_news_operation','preview');$this->hidden('list_id',(string)$id);$this->hidden('version',(string)$version);
        echo '<label for="yt-csv">'.esc_html__('CSV file','yt-news').'</label> <input type="file" id="yt-csv" name="yt_news_csv" accept=".csv,text/csv" required>';
        submit_button(__('Preview CSV','yt-news'));echo '</form></div>';
    }
}
