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
        if($method==='POST'){
            $r=$this->input('confirm')==='yes'?$this->service->redeem_confirmation($this->input('token')):new \WP_Error('local_agree');
            $result=!is_wp_error($r);
        }
        echo '<!doctype html><html lang="'.esc_attr(get_bloginfo('language')).'"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>'.esc_html__('Confirm subscription — YT News test','yt-news').'</title><style>body{font:16px/1.6 system-ui,sans-serif;background:#f6f7f7;color:#1d2327;margin:0;padding:24px}main{max-width:560px;margin:6vh auto;background:white;border:1px solid #dcdcde;border-radius:12px;padding:24px}h1{line-height:1.2}label{display:block;font-weight:600}input{box-sizing:border-box;width:100%;padding:10px;margin:8px 0 16px}button{display:block;width:100%;padding:12px;margin:12px 0;font:inherit;border:1px solid #2271b1;border-radius:5px;color:#135e96;background:white;cursor:pointer}button:first-of-type{background:#2271b1;color:white}a{color:#135e96}.note{font-size:14px;color:#50575e}</style></head><body><main>';
        echo '<h1>'.esc_html__('Confirm subscription','yt-news').'</h1><p class="note">'.esc_html__('Development test only. No actual subscription or email delivery is affected.','yt-news').'</p>';
        if($result===true){echo '<p role="status">'.esc_html__('Your test subscription has been confirmed. No real consent or email delivery was enabled.','yt-news').'</p>';}
        else {
            if($result===false){echo '<p role="alert">'.esc_html__('This confirmation could not be completed. The link may be expired, already used or no longer valid.','yt-news').'</p>';}
            echo '<p>'.esc_html__('Confirm only the test list for which you requested a subscription.','yt-news').'</p>';
            echo '<form method="post" action="'.esc_url(admin_url('admin-post.php?action=yt_news_fixture_confirmation')).'"><div id="code-entry"><label for="token">'.esc_html__('Confirmation code','yt-news').'</label><input id="token" name="token" type="text" required maxlength="384" autocomplete="off" spellcheck="false"></div><button name="confirm" value="yes">'.esc_html__('Confirm test subscription','yt-news').'</button></form>';
            // The token travels in the URL fragment (not a server query); manually paste it if scripting is unavailable.
            echo '<script>(()=>{const t=location.hash.slice(1);if(/^[A-Za-z0-9_-]{80,384}$/.test(t)){document.getElementById("token").value=t;document.getElementById("code-entry").hidden=true;history.replaceState(null,"",location.pathname+location.search);}})();</script>';
        }
        $privacy=get_privacy_policy_url();
        echo '<p class="note">'.esc_html__('If the link no longer works, contact the website owner using the website’s contact information.','yt-news').'</p>';
        if(is_string($privacy)&&$privacy!==''){echo '<p><a href="'.esc_url($privacy).'">'.esc_html__('Privacy policy','yt-news').'</a></p>';}
        echo '</main></body></html>';exit;
    }
}
