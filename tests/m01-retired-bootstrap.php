<?php
/** Real plugin bootstrap and foundation lifecycle under scripted WP hooks. */
declare(strict_types=1);
define('ABSPATH',__DIR__);
$GLOBALS['state']=['schema'=>1,'phase'=>'retired','dispatch_inhibited'=>true,'reason'=>'synthetic_retirement'];
$GLOBALS['hooks']=[];$GLOBALS['writes']=[];$GLOBALS['roles']=0;
function get_option($k,$default=null){return $k==='yt_news_foundation_state'?$GLOBALS['state']:$default;}
function is_multisite(){return false;}
function add_action($name,$callback,...$unused){$GLOBALS['hooks'][$name]=$callback;}
function add_filter($name,$callback,...$unused){$GLOBALS['hooks'][$name]=$callback;}
function register_activation_hook($file,$fn){$GLOBALS['activation']=$fn;}
function register_deactivation_hook($file,$fn){$GLOBALS['deactivation']=$fn;}
function load_plugin_textdomain(...$args){}
function plugin_basename($file){return basename($file);}
function add_option(...$args){$GLOBALS['writes'][]=$args;}
function update_option(...$args){$GLOBALS['writes'][]=$args;}
function get_role($role){$GLOBALS['roles']++;return null;}
function wp_clear_scheduled_hook(...$args){$GLOBALS['writes'][]=$args;}
function current_user_can($cap){return true;}
function __($s,$d=''){return $s;}
function esc_html__($s,$d=''){return htmlspecialchars($s,ENT_QUOTES);}
class WP_Error {function __construct(private $code,private $message=''){}function get_error_code(){return $this->code;}}
require dirname(__DIR__).'/yt-news/yt-news.php';
use YTNews\Foundation as F;
$n=0;$f=0;
function check($name,$actual,$expected){global $n,$f;$n++;if($actual!==$expected){$f++;echo "FAIL $name\n";}}
check('retired-foundation',F::retired(),true);
$GLOBALS['activation']();check('activation-no-create',$GLOBALS['writes'],[]);check('activation-no-role',$GLOBALS['roles'],0);
$GLOBALS['deactivation']();check('deactivation-no-recreation',$GLOBALS['writes'],[]);
$GLOBALS['hooks']['plugins_loaded']();check('no-operational-hooks',array_keys($GLOBALS['hooks']),['map_meta_cap','plugins_loaded','admin_notices']);
ob_start();$GLOBALS['hooks']['admin_notices']();$msg=ob_get_clean();check('retirement-notice',str_contains($msg,'YT News is retired.'),true);
$db=(object)['prefix'=>'test_'];$r=(new F($db))->initialize();check('initialization-denied',$r->get_error_code(),'retired');
check('no-lifecycle-writes',$GLOBALS['writes'],[]);$GLOBALS['state']['phase']='ready';check('normal-not-retired',F::retired(),false);
echo "RETIRED BOOTSTRAP: $n checks, $f failed\n";exit($f?1:0);
