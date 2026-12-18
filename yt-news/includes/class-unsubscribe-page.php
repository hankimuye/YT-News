<?php
namespace YTNews;
if (!defined('ABSPATH')) { exit; }

/** Public test-only landing page: GET never changes anything; an intentional POST can only withdraw. */
final class UnsubscribePage {
    public function __construct(private LocalConsent $service){}
    public function register(): void {
        add_action('admin_post_yt_news_fixture_unsubscribe',[$this,'page']);
        add_action('admin_post_nopriv_yt_news_fixture_unsubscribe',[$this,'page']);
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
            $r=$this->service->redeem_unsubscribe($this->input('token'),$this->input('scope'));
            $result=!is_wp_error($r);
        }
        echo '<!doctype html><html lang="'.esc_attr(get_bloginfo('language')).'"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>'.esc_html__('Unsubscribe — YT News test','yt-news').'</title><style>body{font:16px/1.6 system-ui,sans-serif;background:#f6f7f7;color:#1d2327;margin:0;padding:24px}main{max-width:560px;margin:6vh auto;background:white;border:1px solid #dcdcde;border-radius:12px;padding:24px}h1{line-height:1.2}label{display:block;font-weight:600}input{box-sizing:border-box;width:100%;padding:10px;margin:8px 0 16px}button{display:block;width:100%;padding:12px;margin:12px 0;font:inherit;border:1px solid #2271b1;border-radius:5px;color:#135e96;background:white;cursor:pointer}button:first-of-type{background:#2271b1;color:white}a{color:#135e96}.note{font-size:14px;color:#50575e}</style></head><body><main>';
        echo '<h1>'.esc_html__('Unsubscribe','yt-news').'</h1><p class="note">'.esc_html__('Development test only. No actual subscription or email delivery is affected.','yt-news').'</p>';
        if($result===true){echo '<p role="status">'.esc_html__('Your test unsubscribe request has been recorded.','yt-news').'</p>';}
        else {
            if($result===false){echo '<p role="alert">'.esc_html__('This test request could not be completed. Check the link or contact the website owner.','yt-news').'</p>';}
            echo '<p>'.esc_html__('Choose whether to unsubscribe from the associated test list or all test lists.','yt-news').'</p>';
            echo '<form method="post" action="'.esc_url(admin_url('admin-post.php?action=yt_news_fixture_unsubscribe')).'"><div id="code-entry"><label for="token">'.esc_html__('Unsubscribe code','yt-news').'</label><input id="token" name="token" type="text" required maxlength="256" autocomplete="off" spellcheck="false"></div><button name="scope" value="list">'.esc_html__('Unsubscribe from this list','yt-news').'</button><button name="scope" value="all">'.esc_html__('Unsubscribe from all lists','yt-news').'</button></form>';
            // The token travels in the URL fragment (not a server query); manually paste it if scripting is unavailable.
            echo '<script>(()=>{const t=location.hash.slice(1);if(/^[A-Za-z0-9_-]{80,256}$/.test(t)){document.getElementById("token").value=t;document.getElementById("code-entry").hidden=true;history.replaceState(null,"",location.pathname+location.search);}})();</script>';
        }
        $privacy=get_privacy_policy_url();
        echo '<p class="note">'.esc_html__('If the link no longer works, contact the website owner using the website’s contact information.','yt-news').'</p>';
        if(is_string($privacy)&&$privacy!==''){echo '<p><a href="'.esc_url($privacy).'">'.esc_html__('Privacy policy','yt-news').'</a></p>';}
        echo '</main></body></html>';exit;
    }
}
