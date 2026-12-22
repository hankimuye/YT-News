<?php
namespace YTNews;
if (!defined('ABSPATH')) { exit; }

/** A public controller contact route, independent of subscriber identity and token validity. */
final class VisitorContact {
    const OPTION='yt_news_contact_page';

    public static function same_site_https(string $url): bool {
        if($url===''||preg_match('/[\x00-\x20\x7f\\\\]/',$url)){return false;}
        $parts=wp_parse_url($url);$home=wp_parse_url(home_url('/'));
        if(!is_array($parts)||!is_array($home)||isset($parts['user'])||isset($parts['pass'])){return false;}
        return strtolower($parts['scheme']??'')==='https'&&strtolower($home['scheme']??'')==='https'
            &&isset($parts['host'],$home['host'])&&strcasecmp($parts['host'],$home['host'])===0
            &&($parts['port']??443)===($home['port']??443);
    }
    public static function page_url(int $id): ?string {
        if($id<1){return null;}
        $p=get_post($id);
        if(!$p||$p->post_type!=='page'||$p->post_status!=='publish'||$p->post_password!==''){return null;}
        $url=get_permalink($id);
        return is_string($url)&&self::same_site_https($url)?$url:null;
    }
    private static function selection(): ?int {
        $v=get_option(self::OPTION,'0');
        if(!is_string($v)&&!is_int($v)){return null;}
        $v=(string)$v;
        return preg_match('/^(?:0|[1-9][0-9]{0,18})$/D',$v)&&(string)(int)$v===$v?(int)$v:null;
    }
    public static function status(): string {
        $id=self::selection();
        return $id===0?'not_configured':($id!==null&&self::page_url($id)!==null?'ready':'attention');
    }
    public static function footer(): string {
        $id=self::selection();$contact=$id!==null?self::page_url($id):null;
        $out='<p class="note">'.esc_html(__('Need help with your subscription? You can contact the website owner without a working link.','yt-news')).'</p>';
        if($contact!==null){$out.='<p><a href="'.esc_url($contact).'">'.esc_html(__('Contact the website owner','yt-news')).'</a></p>';}
        else{
            $home=home_url('/');
            if(is_string($home)&&self::same_site_https($home)){$out.='<p><a href="'.esc_url($home).'">'.esc_html(__('Visit the website for contact information','yt-news')).'</a></p>';}
        }
        $privacy=get_privacy_policy_url();
        if(is_string($privacy)&&$privacy!==''&&self::same_site_https($privacy)&&$privacy!==$contact){$out.='<p><a href="'.esc_url($privacy).'">'.esc_html(__('Privacy policy','yt-news')).'</a></p>';}
        return $out;
    }
    public static function register(): void {
        add_action('admin_menu',[self::class,'menu'],75);
        add_action('admin_post_yt_news_save_contact',[self::class,'save']);
    }
    public static function menu(): void {
        if (!InterfaceMode::allowed()) { return; }
        $cap = Access::can(Access::SETUP) ? Access::SETUP
            : (Access::can(Access::PREPARE) ? Access::PREPARE : Access::NEWSLETTERS);
        add_submenu_page('yt-news', __('Settings', 'yt-news'), __('Settings', 'yt-news'), $cap,
            'yt-news-settings', [self::class, 'settings']);
    }
    private static function setting_url(): string {return admin_url('admin.php?page=yt-news-settings&section=contact');}

    public static function sections(): array {
        if (!InterfaceMode::allowed()) { return []; }
        $personal = [InterfaceMode::PAGE => __('Interface', 'yt-news')];
        if (!Access::can(Access::SETUP)) { return $personal; }
        $sections = [];
        if (DeliverySettings::allowed()) { $sections['yt-news-settings'] = __('Email delivery', 'yt-news'); }
        $sections['yt-news-settings&section=contact'] = __('Contact', 'yt-news');
        if (Access::can(Access::PRIVACY)) { $sections['yt-news-settings&section=retention'] = __('Retention', 'yt-news'); }
        return $sections + $personal;
    }

    public static function section(): string {
        $sections = self::sections();
        $name = $_GET['section'] ?? '';
        $key = is_string($name) ? 'yt-news-settings&section=' . $name : '';
        return isset($sections[$key]) ? $key : (array_key_first($sections) ?? '');
    }

    public static function save(): void {
        if(($_SERVER['REQUEST_METHOD']??'')!=='POST'||!Access::can(Access::SETUP)){wp_die(esc_html__('Permission denied.','yt-news'),'', ['response'=>403]);}
        check_admin_referer('yt_news_save_contact');
        $raw=isset($_POST['contact_page'])&&is_string($_POST['contact_page'])?wp_unslash($_POST['contact_page']):'';
        $valid=preg_match('/^(?:0|[1-9][0-9]{0,18})$/D',$raw)&&(string)(int)$raw===$raw&&($raw==='0'||self::page_url((int)$raw)!==null);
        $result='invalid';
        if($valid){update_option(self::OPTION,$raw,false);$result=self::selection()===(int)$raw?'saved':'failed';}
        wp_safe_redirect(add_query_arg('contact_result',$result,self::setting_url()));exit;
    }
    public static function settings(): void {
        $section = self::section();
        if (!InterfaceMode::allowed() || (!Access::can(Access::SETUP)
            && ($section !== InterfaceMode::PAGE || ($_GET['section'] ?? 'interface') !== 'interface'))) {
            wp_die(esc_html__('Permission denied.', 'yt-news'), '', ['response' => 403]);
        }
        echo '<div class="wrap"><h1>'.esc_html__('Settings','yt-news').'</h1>';
        switch ($section) {
            case InterfaceMode::PAGE:
                InterfaceMode::panel();
                break;
            case 'yt-news-settings':
                DeliverySettings::panel();
                break;
            case 'yt-news-settings&section=contact':
                self::contact();
                break;
            case 'yt-news-settings&section=retention':
                global $wpdb;
                RetentionPolicy::settings($wpdb);
                ExpiryMaintenance::settings();
                break;
        }
        echo '</div>';
    }

    private static function contact(): void {
        $id=self::selection();$url=$id!==null?self::page_url($id):null;
        $result=isset($_GET['contact_result'])&&is_string($_GET['contact_result'])?sanitize_key(wp_unslash($_GET['contact_result'])):'';
        if($result==='saved'){echo '<div class="notice notice-success"><p>'.esc_html__('Contact page setting saved.','yt-news').'</p></div>';}
        elseif(in_array($result,['invalid','failed'],true)){echo '<div class="notice notice-error"><p>'.esc_html__('Setting not saved. Choose a published, public page on this HTTPS website.','yt-news').'</p></div>';}
        echo '<section style="max-width:760px;background:#fff;border:1px solid #dcdcde;border-radius:6px;padding:20px;margin-top:16px"><h2 style="margin-top:0">'.esc_html__('Subscriber help and contact','yt-news').'</h2><p>'.esc_html__('Choose an existing contact page with instructions for people who need help subscribing or unsubscribing, including when a link no longer works.','yt-news').'</p>';
        if($url!==null){echo '<p><strong>'.esc_html__('Current contact page:','yt-news').'</strong> <a href="'.esc_url($url).'">'.esc_html(get_the_title($id)).'</a></p>';}
        else{echo '<p><strong>'.esc_html__('No usable contact page selected.','yt-news').'</strong> '.esc_html__('Visitor pages will link to the website homepage instead.','yt-news').'</p>';}
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="yt_news_save_contact">';wp_nonce_field('yt_news_save_contact');
        echo '<p><label for="yt-news-contact-page">'.esc_html__('Contact page','yt-news').'</label></p>';
        // Bound list; include the existing selection even if it is older than the first 200 pages by title.
        $pages=get_posts(['post_type'=>'page','post_status'=>'publish','has_password'=>false,'posts_per_page'=>200,'orderby'=>'title','order'=>'ASC','no_found_rows'=>true,'suppress_filters'=>true]);
        $ids=[];foreach($pages as $page){$ids[]=(int)$page->ID;}
        if($id!==null&&$id>0&&!in_array($id,$ids,true)){array_unshift($ids,$id);}
        echo '<select name="contact_page" id="yt-news-contact-page" style="max-width:100%"><option value="0">'.esc_html__('Use website homepage','yt-news').'</option>';
        foreach($ids as $candidate){if(self::page_url($candidate)===null){continue;}$title=get_the_title($candidate);printf('<option value="%d"%s>%s</option>',$candidate,$id===$candidate?' selected':'',esc_html($title!==''?$title.' (#'.$candidate.')':'#'.$candidate));}
        echo '</select><p class="description">'.esc_html__('Only public, published pages on this site are eligible. No message is sent and no subscriber information is included in the contact link.','yt-news').'</p>';
        submit_button(__('Save contact page','yt-news'));echo '</form></section>';
    }
}
