<?php
namespace YTNews;
if (!defined('ABSPATH')) { exit; }

final class ConsentTestAdmin {
    public function __construct(private ConsentTest $service) {}
    public function register(): void {
        add_action('admin_menu',[$this,'menu'],40);
        add_action('admin_post_yt_news_test_init',[$this,'initialize']);
    }
    public function menu(): void {
        if(current_user_can('manage_options')){
            $hook=add_submenu_page('yt-news',__('Consent Test','yt-news'),__('Consent Test','yt-news'),Foundation::CAP,'yt-news-consent-test',[$this,'page']);
            if(is_string($hook)){add_action('load-'.$hook,static function(): void {nocache_headers();header('Cache-Control: no-store, private, max-age=0');});}
        }
    }
    private function allowed(): bool {return current_user_can('manage_options')&&current_user_can(Foundation::CAP);}
    private function field(string $name,array $src): string {return isset($src[$name])&&is_string($src[$name])?wp_unslash($src[$name]):'';}
    private function number(string $raw): int {return preg_match('/^[1-9][0-9]{0,18}$/D',$raw)&&(string)(int)$raw===$raw?(int)$raw:0;}
    private function url(string $id=''): string {return add_query_arg(['page'=>'yt-news-consent-test','subscriber'=>$id],admin_url('admin.php'));}
    private function hidden(string $name,string $value): void {printf('<input type="hidden" name="%s" value="%s">',esc_attr($name),esc_attr($value));}
    private function require_post(string $nonce): void {
        if(!$this->allowed()||($_SERVER['REQUEST_METHOD']??'')!=='POST'){wp_die(esc_html__('Permission denied.','yt-news'),'', ['response'=>403]);}
        check_admin_referer($nonce);
    }
    public function initialize(): void {
        $this->require_post('yt_news_test_init');$id=$this->field('subscriber',$_POST);
        $r=$this->service->initialize();
        wp_safe_redirect(add_query_arg('yt_news_result',is_wp_error($r)?$r->get_error_code():'test_ready',$this->url(Subscribers::valid_id($id)?$id:'')));exit;
    }
    private function message(string $code): void {
        if($code===''){return;}
        $messages=[
          'test_ready'=>__('Consent test storage initialized.','yt-news'),
          'test_confirmed'=>__('Simulation confirmed. Subscriber remains unverified and is not eligible for delivery.','yt-news'),
          'test_ineligible'=>__('Select an unverified synthetic .invalid subscriber. Suppressed or removed records cannot be tested.','yt-news'),
          'test_scope_changed'=>__('List, notice version, subscriber or pending association changed. This confirmation cannot be used.','yt-news'),
          'test_invalid_token'=>__('Confirmation token is invalid for this subscriber, list, notice version or administrator.','yt-news'),
          'test_expired'=>__('Confirmation token expired. Generate a new test token.','yt-news'),
          'test_used'=>__('This test was already confirmed. The token cannot be used again.','yt-news'),
          'test_schema'=>__('Test storage is not ready. Report this diagnostic; do not reset storage.','yt-news'),
          'test_uncertain'=>__('Test write outcome is uncertain. Inspect history before retrying.','yt-news'),
          'test_agreement'=>__('Explicitly confirm the simulated consent text before generating a test token.','yt-news'),
        ];
        printf('<div class="notice %s"><p>%s</p></div>',in_array($code,['test_ready','test_confirmed'],true)?'notice-success':'notice-warning',esc_html($messages[$code]??__('Consent test could not be completed.','yt-news').' ('.$code.')'));
    }
    private function form(string $id,int $list,int $version,string $op): void {
        echo '<form method="post" action="'.esc_url($this->url($id)).'">';
        $this->hidden('yt_news_test_op',$op);$this->hidden('list_id',(string)$list);$this->hidden('version',(string)$version);
        wp_nonce_field('yt_news_test_'.$op.'_'.$id.'_'.$list.'_'.$version);
    }
    public function page(): void {
        if(!$this->allowed()){wp_die(esc_html__('Permission denied.','yt-news'),'', ['response'=>403]);}
        $id=$this->field('subscriber',$_GET);if(!Subscribers::valid_id($id)){$id='';}
        echo '<div class="wrap"><h1>'.esc_html__('Consent Test','yt-news').'</h1><p>'.esc_html__('Staging simulation only. No email is generated or sent. No actual consent, mailbox verification or delivery eligibility is granted.','yt-news').'</p>';
        $this->message(sanitize_key($this->field('yt_news_result',$_GET)));
        $ready=$this->service->readiness();
        if(!$ready['ready']){
            echo '<p>'.esc_html__('Consent test storage not ready.','yt-news').' <code>'.esc_html($ready['reason']).'</code></p>';
            if($ready['reason']==='uninitialized'){
                echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';$this->hidden('action','yt_news_test_init');$this->hidden('subscriber',$id);wp_nonce_field('yt_news_test_init');submit_button(__('Initialize consent test storage','yt-news'));echo '</form>';
            }else{echo '<p>'.esc_html__('Check Consent & Import readiness or report the diagnostic.','yt-news').'</p>';}
            echo '</div>';return;
        }
        if($id===''){echo '<p><a href="'.esc_url(admin_url('admin.php?page=yt-news-subscribers')).'">'.esc_html__('Choose a synthetic subscriber under Subscribers.','yt-news').'</a></p></div>';return;}
        $issued=null;$issued_list=0;$issued_version=0;
        if(($_SERVER['REQUEST_METHOD']??'')==='POST'){
            $op=$this->field('yt_news_test_op',$_POST);$list=$this->number($this->field('list_id',$_POST));$version=$this->number($this->field('version',$_POST));
            if(!in_array($op,['issue','confirm'],true)||$list<1||$version<1){wp_die(esc_html__('Invalid test action.','yt-news'),'', ['response'=>400]);}
            $this->require_post('yt_news_test_'.$op.'_'.$id.'_'.$list.'_'.$version);
            if($op==='issue'){
                $r=$this->field('agree',$_POST)==='yes'?$this->service->issue($id,$list,$version):new \WP_Error('test_agreement');
                if(is_wp_error($r)){$this->message($r->get_error_code());}else{$issued=$r;$issued_list=$list;$issued_version=$version;}
            }else{
                $r=$this->service->confirm($id,$list,$version,trim($this->field('token',$_POST)));$this->message(is_wp_error($r)?$r->get_error_code():'test_confirmed');
            }
        }
        echo '<p><a href="'.esc_url(add_query_arg(['page'=>'yt-news-subscribers','subscriber'=>$id],admin_url('admin.php'))).'">'.esc_html__('Back to subscriber','yt-news').'</a></p>';
        $data=$this->service->inspect($id);
        if(is_wp_error($data)){$this->message($data->get_error_code());echo '</div>';return;}
        echo '<h2>'.esc_html($data['email']).'</h2>';
        if(is_array($issued)){
            echo '<div class="notice notice-success inline"><p>'.esc_html__('Test token generated. Copy it now; only its digest is stored. It expires in 15 minutes. Generating a replacement invalidates the previous token.','yt-news').'</p><p><label for="yt-test-generated">'.esc_html__('Test token','yt-news').'</label><br><input id="yt-test-generated" class="large-text code" type="text" readonly autocomplete="off" value="'.esc_attr($issued['token']).'"></p>';
            printf('<p>%s #%d / v%d — %s %s</p>',esc_html__('List','yt-news'),$issued_list,$issued_version,esc_html__('Expires UTC','yt-news'),esc_html($issued['expires_at']));echo '</div>';
        }
        if(!$data['choices']){echo '<p>'.esc_html__('Associate this subscriber with an active list and publish a consent notice under Consent & Import.','yt-news').'</p>';}
        foreach($data['choices'] as $l){
            $list=(int)$l['id'];$version=(int)$l['purpose_version'];
            printf('<hr><h3>%s (#%d / v%d)</h3><p>%s</p>',esc_html($l['title']),$list,$version,nl2br(esc_html($l['notice'])));
            $confirmed=false;foreach($data['history'] as $h){if((int)$h['list_id']===$list&&(int)$h['version']===$version&&$h['status']==='confirmed'){$confirmed=true;break;}}
            if($confirmed){echo '<p>'.esc_html__('Simulation confirmed for this notice version; no actual consent.','yt-news').'</p>';continue;}
            $this->form($id,$list,$version,'issue');
            echo '<label><input type="checkbox" name="agree" value="yes" required> '.esc_html__('Simulate agreeing to this notice.','yt-news').'</label>';
            submit_button(__('Generate test confirmation token','yt-news'),'secondary');echo '</form>';
            $this->form($id,$list,$version,'confirm');
            printf('<label for="yt-test-token-%d">%s</label><br><input id="yt-test-token-%d" name="token" class="regular-text code" type="text" maxlength="64" required autocomplete="off">',$list,esc_html__('Paste the test token','yt-news'),$list);
            submit_button(__('Simulate confirmation','yt-news'));echo '</form>';
        }
        echo '<h2>'.esc_html__('Test history','yt-news').'</h2><p>'.esc_html__('Latest 100 simulated exercises, not real consent evidence. All times UTC.','yt-news').'</p>';
        if(!$data['history']){echo '<p>'.esc_html__('No test exercises recorded.','yt-news').'</p>';}
        else{
            echo '<table class="widefat striped"><thead><tr><th>'.esc_html__('List / notice version','yt-news').'</th><th>'.esc_html__('Simulation status','yt-news').'</th><th>'.esc_html__('Issued','yt-news').'</th><th>'.esc_html__('Expires','yt-news').'</th><th>'.esc_html__('Confirmed','yt-news').'</th></tr></thead><tbody>';
            foreach($data['history'] as $h){$status=$h['status']==='pending'&&$h['expires_at']<=gmdate('Y-m-d H:i:s')?'expired':$h['status'];printf('<tr><td>#%d / v%d</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td></tr>',(int)$h['list_id'],(int)$h['version'],esc_html($status),esc_html($h['issued_at']),esc_html($h['expires_at']),esc_html($h['confirmed_at']??'—'));}echo '</tbody></table>';
        }
        echo '</div>';
    }
}
