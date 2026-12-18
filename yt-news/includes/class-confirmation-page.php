<?php
namespace YTNews;
if (!defined('ABSPATH')) { exit; }

/** Public test-only confirmation: GET never changes anything; an intentional POST consumes a scoped test intent. */
final class ConfirmationPage {
    public function __construct(private LocalConsent $service){}
    public function register(): void {
        add_action('admin_post_yt_news_fixture_confirmation',[$this,'page']);
        add_action('admin_post_nopriv_yt_news_fixture_confirmation',[$this,'page']);
    }
    private function input(string $name): string {
        return isset($_POST[$name])&&is_string($_POST[$name])?wp_unslash($_POST[$name]):'';
    }
    public function page(): void {
        $method=$_SERVER['REQUEST_METHOD']??'';
        if(!in_array($method,['GET','POST'],true)||is_multisite()){status_header(405);exit;}
        if(!is_ssl()||wp_parse_url(admin_url(),PHP_URL_SCHEME)!=='https'){status_header(403);echo 'HTTPS required for this test page.';exit;}
        nocache_headers();
        header('Cache-Control: no-store, private, max-age=0');
        header('Referrer-Policy: no-referrer');
        header('X-Content-Type-Options: nosniff');
        header('X-Robots-Tag: noindex, nofollow');
        header('X-Frame-Options: DENY');
        header("Content-Security-Policy: default-src 'none'; script-src 'unsafe-inline'; style-src 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
        header('Content-Type: text/html; charset=UTF-8');
        $result=null;
        $token=$this->input('token');
        if($method==='POST'){
            $result=match($this->input('step')){
                'preview'=>$this->service->preview_confirmation($token),
                'confirm'=>$this->input('confirm')==='yes'?$this->service->redeem_confirmation($token,$this->input('review')):new \WP_Error('local_agree'),
                default=>new \WP_Error('local_token')
            };
        }
        $action=esc_url(admin_url('admin-post.php?action=yt_news_fixture_confirmation'));
        echo '<!doctype html><html lang="'.esc_attr(get_bloginfo('language')).'"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>'.esc_html__('Confirm subscription — YT News test','yt-news').'</title><style>body{font:16px/1.6 system-ui,sans-serif;background:#f6f7f7;color:#1d2327;margin:0;padding:24px}main{overflow-wrap:anywhere;max-width:560px;margin:6vh auto;background:white;border:1px solid #dcdcde;border-radius:12px;padding:24px}h1{line-height:1.2;font-size:1.65rem;margin-top:0}h2{font-size:1.25rem;margin-bottom:0}blockquote{white-space:pre-wrap;margin:16px 0;padding:16px;background:#f6f7f7;border-left:3px solid #2271b1}@media(max-width:480px){body{padding:12px}main{margin:12px auto;padding:18px}}label{display:block;font-weight:600}input{box-sizing:border-box;width:100%;padding:10px;margin:8px 0 16px}button{display:block;width:100%;padding:12px;margin:12px 0;font:inherit;border:1px solid #2271b1;border-radius:5px;color:#135e96;background:white;cursor:pointer}button:first-of-type{background:#2271b1;color:white}a{color:#135e96}.note{font-size:14px;color:#50575e}</style></head><body><main>';
        echo '<h1>'.esc_html__('Confirm subscription','yt-news').'</h1><p class="note">'.esc_html__('Development test only. No actual subscription or email delivery is affected.','yt-news').'</p>';
        if(is_wp_error($result)){
            echo '<p role="alert">'.esc_html__('Unable to confirm. Reopen the original link to check the latest notice. If it has expired or was already used, request a new link.','yt-news').'</p>';
        }elseif(($result['state']??'')==='fixture_granted'){
            echo '<p role="status">'.esc_html__('Your test subscription has been confirmed. No email will be sent.','yt-news').'</p>';
        }elseif(is_array($result)&&isset($result['review'])){
            echo self::review_form($result,$token,$action);
        }else{
            echo '<form id="preview" method="post" action="'.$action.'"><input type="hidden" name="step" value="preview"><label for="token">'.esc_html__('Confirmation code','yt-news').'</label><input id="token" name="token" type="text" required maxlength="384" autocomplete="off" spellcheck="false"><button>'.esc_html__('Review subscription','yt-news').'</button></form>';
            // The automatic request can only display the notice. It contains no confirmation action.
            echo '<script>(()=>{const t=location.hash.slice(1);if(/^[A-Za-z0-9_-]{80,384}$/.test(t)){const f=document.getElementById("preview");const field=document.getElementById("token");field.type="hidden";field.value=t;history.replaceState(null,"",location.pathname+location.search);f.submit();}})();</script>';
        }
        $privacy=get_privacy_policy_url();
        echo '<p class="note">'.esc_html__('If the link no longer works, contact the website owner using the website’s contact information.','yt-news').'</p>';
        if(is_string($privacy)&&$privacy!==''){echo '<p><a href="'.esc_url($privacy).'">'.esc_html__('Privacy policy','yt-news').'</a></p>';}
        echo '</main></body></html>';exit;
    }
    private static function review_form(array $view,string $token,string $action): string {
        return '<section lang="'.esc_attr($view['locale']).'"><h2>'.esc_html($view['title']).'</h2><p>'.esc_html($view['controller']).'</p><blockquote>'.esc_html($view['notice']).'</blockquote></section>'
            .'<p class="note">'.esc_html__('Consent notice version','yt-news').' '.(int)$view['version'].'</p>'
            .'<form method="post" action="'.$action.'"><input type="hidden" name="step" value="confirm"><input type="hidden" name="token" value="'.esc_attr($token).'"><input type="hidden" name="review" value="'.esc_attr($view['review']).'"><button name="confirm" value="yes">'.esc_html__('Confirm test subscription','yt-news').'</button></form>';
    }
}
