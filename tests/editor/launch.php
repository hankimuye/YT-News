<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||getenv('YT_NEWS_DISPOSABLE')!=='yes'||function_exists('mail')||function_exists('curl_exec')||ini_get('allow_url_fopen'))exit(126);
$root = realpath(getenv('YT_NEWS_WP_WORK'));
if(!$root||getcwd()!==$root||!preg_match('/^ytcore_[0-9a-f]{12}$/D',basename($root)))exit(126);
$req=json_decode(stream_get_contents(STDIN),true,128,JSON_THROW_ON_ERROR);
define('H_REQ',$req);
define('H_ROOT',$root);
define('H_PHASE',$req['phase']);
define('H_USER',(int)$req['uid']);
define('H_ADMIN',in_array(H_PHASE,['install','activate','ajax','admin','post'],true));
define('H_LOG',H_ROOT.'/headers.json');
ini_set('log_errors','1');
ini_set('display_errors','stderr');
ini_set('error_log','/dev/stderr');
ob_start();
$GLOBALS['fixtureHeaders']=[];
// CLI only. The runner explicitly disables the three built-ins before installing recorders.
if (!function_exists('header') && !function_exists('header_remove') && !function_exists('headers_list')) {
    function header(string $header,bool $replace=true,int $response_code=0):void{
        if($response_code)http_response_code($response_code);
        if(preg_match('~^HTTP/\d(?:\.\d)?\s+(\d+)~',$header,$m)){http_response_code((int)$m[1]);return;}
        $name=strtolower(trim(explode(':',$header,2)[0]));
        if($name==='location'&&!$response_code&&http_response_code()===200)http_response_code(302);
        if($replace){$GLOBALS['fixtureHeaders'][$name]=[];}
        $GLOBALS['fixtureHeaders'][$name][]=$header;
    }
    function header_remove(?string $name=null):void{
        if($name===null){$GLOBALS['fixtureHeaders']=[];}else{unset($GLOBALS['fixtureHeaders'][strtolower($name)]);}
    }
    function headers_list():array{return array_merge([], ...array_values($GLOBALS['fixtureHeaders']));}
} else { exit(126); }
http_response_code(200);
register_shutdown_function(static function(){
    $data=['status'=>http_response_code(),'headers'=>$GLOBALS['fixtureHeaders'],'actions'=>[]];
    if(function_exists('did_action')){
        foreach(['wp_loaded','init','admin_init','wp_ajax_yootheme','wp_ajax_yt_news_builder','wp_head','admin_print_scripts','wp_footer'] as $hook)$data['actions'][$hook]=did_action($hook);
    }
    file_put_contents(H_LOG,json_encode($data,JSON_THROW_ON_ERROR));
});
if(H_PHASE==='install'){
    function wp_new_blog_notification(...$args){}
}
$uri=$req['uri']; $path=parse_url($uri,PHP_URL_PATH); $query=parse_url($uri,PHP_URL_QUERY)??'';
parse_str($query,$_GET); $_POST=$req['post']??[]; $_COOKIE=$req['cookies']??[]; $_REQUEST=array_merge($_GET,$_POST); $_FILES=[];
$script=H_PHASE==='ajax'?'/wp-admin/admin-ajax.php':(H_PHASE==='post'?'/wp-admin/admin-post.php':(H_ADMIN?'/wp-admin/admin.php':'/index.php'));
$_SERVER=['HTTP_HOST'=>'fixture.example.invalid','SERVER_NAME'=>'fixture.example.invalid','REMOTE_ADDR'=>'192.0.2.20','SERVER_PROTOCOL'=>'HTTP/1.1','REQUEST_URI'=>$uri,'PHP_SELF'=>$script,'SCRIPT_NAME'=>$script,'SCRIPT_FILENAME'=>H_ROOT.$script,'HTTPS'=>'on','SERVER_PORT'=>443,'REQUEST_METHOD'=>$req['method'],'DOCUMENT_ROOT'=>H_ROOT,'QUERY_STRING'=>$query,'SERVER_ADDR'=>'127.0.0.1','HTTP_USER_AGENT'=>'M02 private CLI verification','HTTP_ACCEPT'=>'text/html','REQUEST_TIME'=>time(),'REQUEST_TIME_FLOAT'=>microtime(true)];
if($_SERVER['REQUEST_METHOD']==='POST'){
    $data=$req['raw']??http_build_query($_POST);
    $_SERVER['CONTENT_TYPE']=isset($req['raw'])?'application/json':'application/x-www-form-urlencoded';
    $_SERVER['CONTENT_LENGTH']=strlen($data);
    $_SERVER['HTTP_ORIGIN']='https://fixture.example.invalid';
}
foreach($req['headers']??[] as $name=>$value){
    $name=strtoupper(str_replace('-','_',$name));
    $_SERVER[(str_starts_with($name,'CONTENT_')?'':'HTTP_').$name]=$value;
}
if(isset($req['raw'])){
    // CLI has no native HTTP input stream. Supply the test body locally for JSON POST requests.
    class FixtureBody {
        public $context;
        private $file;
        public function stream_open($path,$mode,$options,&$opened_path){
            if($path==='php://input'){$this->file=fopen(H_ROOT.'/json.input','rb');return true;}
            stream_wrapper_restore('php');
            try{$this->file=fopen($path,$mode);return !!$this->file;}
            finally{stream_wrapper_unregister('php');stream_wrapper_register('php',self::class);}
        }
        public function stream_read($n){return fread($this->file,$n);}
        public function stream_write($data){return fwrite($this->file,$data);}
        public function stream_eof(){return feof($this->file);}
        public function stream_tell(){return ftell($this->file);}
        public function stream_seek($n,$w=SEEK_SET){return fseek($this->file,$n,$w)===0;}
        public function stream_stat(){return fstat($this->file);}
        public function stream_close(){fclose($this->file);}
        public function stream_flush(){return fflush($this->file);}
        public function stream_set_option($option,$arg1,$arg2){return false;}
    }
    file_put_contents(H_ROOT.'/json.input',$req['raw']);
    stream_wrapper_unregister('php');stream_wrapper_register('php',FixtureBody::class);
}
if(H_PHASE==='cron-entry'){
    if(H_USER!==0 || $uri!=='/wp-cron.php' || $_SERVER['REQUEST_METHOD']!=='GET')exit(126);
    $_SERVER['SCRIPT_NAME']=$_SERVER['PHP_SELF']=$uri;
    $_SERVER['SCRIPT_FILENAME']=H_ROOT.$uri;
    require H_ROOT.'/wp-cron.php';
    exit;
}
if(H_PHASE==='ajax'||H_PHASE==='post'){
    require H_ROOT.$script;
    exit;
}
if(H_ADMIN)define('WP_ADMIN',true);
if(H_PHASE==='preview')define('WP_USE_THEMES',true);
require H_ROOT.'/wp-load.php';
if(H_ADMIN)require_once ABSPATH.'wp-admin/includes/admin.php';
if(H_PHASE==='install'){
    require_once ABSPATH.'wp-admin/includes/upgrade.php';
    $created=wp_install('Test','fixture_admin','admin@example.invalid',false,'',bin2hex(random_bytes(26)));
    if(($created['user_id']??null)!==1)throw new RuntimeException('install failed');
    if(!wp_get_theme('yootheme')->exists())throw new RuntimeException('theme unavailable');
    // Separate process starts with the intended theme selected.
    update_option('template','yootheme');
    update_option('stylesheet','yootheme');
    update_option('current_theme','YOOtheme');
    echo 'installed'; exit;
}
if(H_PHASE==='activate'){
    if(get_template()!=='yootheme'||!function_exists('YOOtheme\\app'))throw new RuntimeException('theme unavailable');
    if(is_file(WP_PLUGIN_DIR.'/yt-news/yt-news.php')){
        $result=activate_plugin('yt-news/yt-news.php');
        if($result!==null)throw new RuntimeException('Plugin activation failed');
    }
    echo 'activated';exit;
}
if(H_PHASE==='admin'){do_action('admin_init');}
if(is_file(H_ROOT.'/after.php'))require H_ROOT.'/after.php';
if(H_PHASE==='preview'){
    wp();
    require_once ABSPATH.WPINC.'/template-loader.php';
}
