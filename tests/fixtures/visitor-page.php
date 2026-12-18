<?php
/** Isolated request process for controllers that call exit. No web server or real email. */
declare(strict_types=1);
if (PHP_SAPI!=='cli'||getenv('YT_NEWS_DISPOSABLE')!=='yes'||function_exists('mail')) {exit(2);}
define('YT_NEWS_VISITOR_CHILD',true);
require dirname(__DIR__).'/m01-database.php';
function esc_html($s){return htmlspecialchars($s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function esc_html__($s,$d=''){return esc_html(__($s,$d));}
function esc_attr($s){return esc_html($s);}
function esc_url($s){return esc_html($s);}
function wp_unslash($s){return stripslashes($s);}
function get_bloginfo($k){return 'en-US';}
function get_privacy_policy_url(){return home_url('/privacy');}
function get_post($id){return $id===100?(object)['post_status'=>'publish','post_type'=>'page','post_password'=>'']:null;}
function get_permalink($id){return home_url('/help');}
function is_admin(){return true;} // admin-post.php defines WP_ADMIN for logged-out visitors too.
function load_plugin_textdomain(...$args){return true;}
function nocache_headers(){$GLOBALS['nocache_called']=true;}
function status_header($code){$GLOBALS['visitor_status']=$code;}
class WP_CLI {static function add_command(...$args){}}

$request=json_decode(stream_get_contents(STDIN,8192),true,16,JSON_THROW_ON_ERROR);
if (!in_array($request['type'],['confirmation','unsubscribe'],true)||
    !in_array($request['method'],['GET','POST','PUT'],true)||
    !preg_match('/^[a-f0-9]{64}$/D',$request['salt'])||
    !preg_match('/^m01_[0-9a-f]{12}_$/D',$request['prefix'])) {exit(2);}
$salt=hex2bin($request['salt']);
$wpdb=connect_db($request['prefix']);
test_user(0);
$action='yt_news_fixture_'.$request['type'];
$_SERVER['REQUEST_METHOD']=$request['method'];
$_GET=['action'=>$action]+$request['query'];
$_POST=$request['post'];
$_REQUEST=$_POST+$_GET;
do_action('plugins_loaded');
if (!has_action('admin_post_nopriv_'.$action)||!has_action('admin_post_'.$action)) {exit(3);}
$status=200;$visitor_status=200;$nocache_called=false;
ob_start();
// Only allow these checks and the exact review form field to cross the private response pipe.
// Never print a claim, secret, identity or HTML response.
register_shutdown_function(static function()use($request,$action){
    global $nocache_called,$visitor_status;
    $html=ob_get_clean();
    $review='';
    if(preg_match('/name="review" value="([a-f0-9]{64})"/D',$html,$match)){$review=$match[1];}
    $has=static fn($s)=>str_contains($html,$s);
    $token=$_POST['token']??$_GET['token']??null;
    $contains=is_string($token)&&$token!==''&&$has($token);
    $result=[
        'status'=>$visitor_status,
        'noCache'=>$nocache_called,
        'safe'=>!$has('@example.invalid')&&!$has($request['subject'])&&!$has($request['salt'])
            &&(!$contains||($review!==''&&substr_count($html,$token)===1&&$has('name="token" value="'.$token.'"'))),
        'help'=>$has('href="https://test.example.invalid/help"')&&$has('href="https://test.example.invalid/privacy"'),
        'form'=>$has('method="post" action="https://test.example.invalid/wp-admin/admin-post.php?action='.$action.'"'),
        'options'=>$has('name="scope" value="list"')&&$has('name="scope" value="all"'),
        'notice'=>$has('<section lang="nl"><h2>Één nieuwsbrief</h2><p>Test</p><blockquote>Ik ontvang deze testbrief.</blockquote>')
            &&$has('name="confirm" value="yes"')&&$has('name="step" value="confirm"')&&$contains,
        'review'=>$review,
        'alert'=>$has('role="alert"'),
        'confirmed'=>$has('role="status"')&&$has('Your test subscription has been confirmed.'),
        'withdrawn'=>$has('role="status"')&&$has('Your test unsubscribe request has been recorded.'),
    ];
    file_put_contents('php://fd/3',json_encode($result,JSON_THROW_ON_ERROR));
});
do_action('admin_post_nopriv_'.$action);
exit(4); // Both real page handlers terminate after rendering.
