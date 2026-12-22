<?php
/** M01 local-only integration runner. Use only a newly provisioned throwaway MySQL service.
 * Loads the actual WP 7.0 database driver, hooks and error classes. WP settings, roles,
 * uploads, scheduling, HTTPS and the host filesystem layout are simulated here.
 */
declare(strict_types=1);
namespace YTNews {
    function is_uploaded_file($path):bool {return is_file($path)&&realpath(dirname($path))===realpath(sys_get_temp_dir());}
}
namespace {
use YTNews\{Foundation as F,Subscribers,PurposeImport,ConsentTest,LocalConsent,AuditTrail,PrivacyRequests,Recovery,RetentionHold,SuppressionKeys,ExpiryMaintenance as Expiry,RetentionPolicy,Access};
if(PHP_SAPI!=='cli'||getenv('YT_NEWS_DISPOSABLE')!=='yes'||defined('ABSPATH')||function_exists('mail')){exit(2);}
$runtime=realpath(getenv('YT_NEWS_TEST_RUNTIME')?:dirname(__DIR__).'/runtime');
if(!$runtime||!is_file($runtime.'/test-password')){exit(2);}
$hostbase=$runtime.'/tmp/test-'.bin2hex(random_bytes(6));
mkdir($hostbase.'/public',0700,true);
define('ABSPATH',$hostbase.'/public/');$_SERVER['DOCUMENT_ROOT']=ABSPATH;$_SERVER['REMOTE_ADDR']='192.0.2.11';
define('DB_NAME','yt_news');define('DB_HOST','127.0.0.1:35078');define('DB_CHARSET','utf8mb4');define('DB_COLLATE','');
define('WP_DEBUG',false);define('WP_DEBUG_DISPLAY',false);define('WP_CLI',true);
define('YT_NEWS_ALLOW_TEST_RETIREMENT',true);define('YT_NEWS_ALLOW_TEST_RESET',true);
foreach(['version','plugin','class-wp-error','class-wpdb'] as $x){require $runtime.'/wordpress/wp-includes/'.$x.'.php';}
function mbstring_binary_safe_encoding(){} function reset_mbstring_encoding(){}
function absint($value){return abs((int)$value);}
function __(string $s,$domain=''){return $s;}
function is_wp_error($v){return $v instanceof WP_Error;}
function is_multisite(){return false;}
function wp_debug_backtrace_summary(){return 'fixture';}
function wp_die(...$args){throw new RuntimeException('WP blocked the operation');}
function wp_load_translations_early(){}
function _doing_it_wrong($fn,...$args){throw new RuntimeException($fn.' misuse');}
function wp_generate_uuid4():string{$b=random_bytes(16);$b[6]=chr(ord($b[6])&15|64);$b[8]=chr(ord($b[8])&63|128);return vsprintf('%s%s-%s-%s-%s-%s%s%s',str_split(bin2hex($b),4));}
function wp_cache_delete(...$args){return true;}
function wp_salt($purpose){return hash_hmac('sha256',$purpose,$GLOBALS['salt']);}
function wp_json_encode($v,$flags=0){return json_encode($v,$flags);}
function wp_get_environment_type(){return 'local';}
function home_url($path=''){return 'https://test.example.invalid'.$path;}
function site_url($path=''){return home_url($path);}
function admin_url($p=''){return home_url('/wp-admin/'.$p);}
function wp_parse_url($u,$component=-1){return parse_url($u,$component);}
function is_ssl(){return true;}
function get_current_blog_id(){return 1;}
function wp_next_scheduled(...$args){return false;}
function wp_clear_scheduled_hook(...$args){return 0;}
function wp_unschedule_hook(...$args){return 0;}
function wp_mail(...$args){throw new RuntimeException('Unexpected mail call');}
function test_user($id){$GLOBALS['actor']=$id;}
function get_current_user_id(){return $GLOBALS['actor'];}
function user_can($id,$cap){return in_array($cap,$GLOBALS['grants'][$id]??[],true);}
function current_user_can($cap){$id=get_current_user_id();$need=apply_filters('map_meta_cap',[$cap],$cap,$id,[]);return !array_diff($need,$GLOBALS['grants'][$id]??[]);}
function get_role($role){return $role==='administrator'?new class{function add_cap($cap){$GLOBALS['grants'][1][]=$cap;}}:null;}
define('WP_PLUGIN_DIR',dirname(__DIR__));define('WPMU_PLUGIN_DIR',ABSPATH.'mu-plugins');$wp_plugin_paths=[];function wp_normalize_path($s){return $s;}
function get_option($k,$default=false){
    global $wpdb;$v=$wpdb->get_var($wpdb->prepare("SELECT option_value FROM `$wpdb->options` WHERE option_name=%s",$k));
    if($v===null){return $default;}
    return str_starts_with($v,'a:')?unserialize($v,['allowed_classes'=>false]):$v;
}
function add_option($k,$v,$deprecated='',$autoload=false){
    global $wpdb;return $wpdb->insert($wpdb->options,['option_name'=>$k,'option_value'=>is_array($v)?serialize($v):(string)$v,'autoload'=>'no'],['%s','%s','%s'])===1;
}
function update_option($k,$v,$autoload=false){
    global $wpdb;if(get_option($k,null)===null){return add_option($k,$v);}
    return $wpdb->update($wpdb->options,['option_value'=>is_array($v)?serialize($v):(string)$v],['option_name'=>$k],['%s'],['%s'])===1;
}
function err($v){return is_wp_error($v)?$v->get_error_code():'';}
function t(string $label,bool $passed):void {
    if(!$passed){throw new RuntimeException('FAIL '.$label);}
    echo 'PASS '.$label."\n";$GLOBALS['checks']++;
}
function connect_db($prefix){
    global $runtime;
    $db=new wpdb('root',trim(file_get_contents($runtime.'/test-password')),DB_NAME,DB_HOST);
    $db->set_prefix($prefix);$db->suppress_errors(true);
    if($db->get_var('SELECT DATABASE()')!==DB_NAME||!preg_match('/^m01_[0-9a-f]{12}_$/D',$prefix)){throw new RuntimeException('not fixture storage');}
    return $db;
}
function site(){
    global $wpdb,$foundation,$sub,$purpose,$local,$privacy,$recovery,$sim,$pre;
    $pre='m01_'.bin2hex(random_bytes(6)).'_';$wpdb=connect_db($pre);
    if(!$wpdb->query("CREATE TABLE `$wpdb->options` (option_id bigint unsigned NOT NULL AUTO_INCREMENT, option_name varchar(191) NOT NULL,option_value longtext NOT NULL,autoload varchar(20) NOT NULL DEFAULT 'no', PRIMARY KEY(option_id),UNIQUE KEY option_name(option_name)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci")){throw new RuntimeException('options setup');}
    $foundation=new F($wpdb);$sub=new Subscribers($wpdb,$foundation);$purpose=new PurposeImport($wpdb,$sub);
    $sim=new ConsentTest($wpdb,$sub,$purpose);$local=new LocalConsent($wpdb,$sub,$purpose);$privacy=new PrivacyRequests($wpdb,$sub);
    $recovery=new Recovery($wpdb,$foundation,$sub,$purpose);do_action('activate_yt-news/yt-news.php');add_option('other_plugin_keep','preserve');
}
function initialize_all(){
    global $wpdb,$foundation,$sub,$purpose,$local,$privacy,$sim;
    foreach([[$foundation,'initialize'],[$sub,'initialize'],[$purpose,'initialize'],[$sim,'initialize'],[$local,'initialize'],[$local,'initialize_legacy'],[$local,'initialize_budget'],[$privacy,'initialize']] as [$obj,$method]){
        $r=$obj->$method();if($r!==true){throw new RuntimeException('Initialization '.get_class($obj).' '.$method.' '.err($r));}
    }
    if(!AuditTrail::initialize($wpdb)){throw new RuntimeException('audit failed');}
}
function subscriber_id($address){global $wpdb;return $wpdb->get_var($wpdb->prepare("SELECT id FROM `{$wpdb->prefix}yt_news_subscribers` WHERE email=%s",$address));}
function fixture_scope($address){
    global $wpdb,$foundation,$sub,$purpose,$pre;
    $key=wp_generate_uuid4();
    if($foundation->create_list('Één nieuwsbrief','Test',$key)!==true){throw new RuntimeException('fixture list');}
    $id=(int)$wpdb->get_var($wpdb->prepare("SELECT id FROM `{$pre}yt_news_lists` WHERE request_key=%s",$key));
    if($purpose->publish($id,0,'Ik ontvang deze testbrief.','Test','nl')!==true||$sub->create($address)!==true){throw new RuntimeException('fixture create');}
    $subject=subscriber_id($address);
    if($sub->membership($subject,$id,false)!==true){throw new RuntimeException('fixture membership');}
    return [$subject,$id];
}
test_user(1);$grants=[1=>['read','manage_options'],2=>['read'],3=>['read','yt_news_view_activity']];$checks=0;$salt=random_bytes(32);
require dirname(__DIR__).'/yt-news/yt-news.php';
if (defined('YT_NEWS_VISITOR_CHILD') && YT_NEWS_VISITOR_CHILD===true) {return;}
site();
echo "PHP ".PHP_VERSION." | WP components ".$wp_version." | MySQL ".$wpdb->get_var('SELECT VERSION()')."\n";
t('P04 activation inhibited',get_option(F::STATE)['dispatch_inhibited']===true);
t('P04 activation without subscriber table',!$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$pre.'yt_news_subscribers')));
test_user(2);t('S01 ordinary role denied setup',err($foundation->initialize())==='permission');test_user(1);
initialize_all();
$before=$recovery->checkpoint()['counts'];
t('P04 all ten private InnoDB stores initialized with site budget only',count($before)===10&&!in_array(null,$before,true)&&$before['yt_news_request_budget']===1&&array_sum($before)===1);
initialize_all();t('P04 repeated initialization preserves empty audience',$recovery->checkpoint()['counts']===$before);
foreach(['lifecycle','audience','privacy','qualification','locking','visitor','markers'] as $scenario){
    require __DIR__.'/fixtures/'.$scenario.'.php';
}
echo "DATABASE: $checks passed, 0 failed\n";
}
