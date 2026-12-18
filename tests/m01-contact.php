<?php
/** Isolated contact route and setting tests: no WordPress runtime or network. */
declare(strict_types=1);
define('ABSPATH',__DIR__);
function __(string $s,string $d=''):string{return $s;}
function esc_html(string $s):string{return htmlspecialchars($s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function esc_html__(string $s,string $d=''):string{return esc_html($s);}
function esc_url(string $s):string{return esc_html($s);}
function wp_parse_url(string $s):mixed{return parse_url($s);}
function home_url(string $s='/'):string{return 'https://stage.example.invalid'.$s;}
function get_privacy_policy_url():string{return $GLOBALS['privacy'];}
function get_option(string $s,mixed $d=null):mixed{return $GLOBALS['options'][$s]??$d;}
function update_option(string $s,mixed $v,bool $autoload):bool{$GLOBALS['writes']++;if($GLOBALS['write_fail']){return false;}$GLOBALS['options'][$s]=$v;return true;}
function get_post(int $id):?object{return $GLOBALS['pages'][$id]??null;}
function get_permalink(int $id):string|false{return $GLOBALS['links'][$id]??false;}
function current_user_can(string $s):bool{return $GLOBALS['allowed'];}
function admin_url(string $s):string{return 'https://stage.example.invalid/wp-admin/'.$s;}
function add_query_arg(string $k,string $v,string $url):string{return $url.'&'.$k.'='.$v;}
function wp_unslash(string $s):string{return stripslashes($s);}
function check_admin_referer(string $s):void{if(!$GLOBALS['nonce']){throw new RuntimeException('nonce');}}
function wp_die(string $s,string $t,array $a):void{throw new RuntimeException('forbidden');}
function wp_safe_redirect(string $s):void{throw new RuntimeException(substr($s,strrpos($s,'=')+1));}
foreach(['foundation','access','visitor-contact'] as $name){require dirname(__DIR__).'/yt-news/includes/class-'.$name.'.php';}
use YTNews\VisitorContact as C;
$GLOBALS['options']=[];$GLOBALS['writes']=0;$GLOBALS['write_fail']=false;$GLOBALS['allowed']=true;$GLOBALS['nonce']=true;
$GLOBALS['privacy']='https://stage.example.invalid/privacy';
$GLOBALS['pages']=[1=>(object)['post_status'=>'publish','post_type'=>'page','post_password'=>''],2=>(object)['post_status'=>'draft','post_type'=>'page','post_password'=>''],3=>(object)['post_status'=>'publish','post_type'=>'page','post_password'=>'secret'],4=>(object)['post_status'=>'publish','post_type'=>'post','post_password'=>''],5=>(object)['post_status'=>'publish','post_type'=>'page','post_password'=>'']];
$GLOBALS['links']=[1=>'https://stage.example.invalid/contact?x=1&y=2',2=>'https://stage.example.invalid/draft',3=>'https://stage.example.invalid/password',4=>'https://stage.example.invalid/post',5=>'https://other.invalid/contact'];
$n=0;$fail=0;$i=0;$j=0;
function check(string $id,mixed $a,mixed $b):void{global $n,$fail;$n++;if($a===$b){echo "PASS $id\n";}else{$fail++;echo "FAIL $id\n";}}
foreach(['https://stage.example.invalid/contact'=>true,'https://STAGE.example.invalid:443/contact'=>true,'http://stage.example.invalid/contact'=>false,'https://stage.example.invalid:444/contact'=>false,'https://stage.example.invalid.other.invalid/contact'=>false,'https://stage.example.invalid@other.invalid/contact'=>false,'https://user@stage.example.invalid/contact'=>false,'//stage.example.invalid/contact'=>false,"https://stage.example.invalid/\ncontact"=>false,'https://stage.example.invalid\\@other.invalid'=>false,'javascript:alert(1)'=>false] as $u=>$expected){check('same-site-'.(++$i),C::same_site_https($u),$expected);}
check('published-page',C::page_url(1),$GLOBALS['links'][1]);
foreach([0,2,3,4,5,99] as $id){check('refused-page-'.$id,C::page_url($id),null);}
check('default-status',C::status(),'not_configured');check('default-home',str_contains(C::footer(),'Visit the website for contact information'),true);
$GLOBALS['options'][C::OPTION]='1';check('configured',C::status(),'ready');check('escaped-link',str_contains(C::footer(),'contact?x=1&amp;y=2'),true);check('privacy-link',str_contains(C::footer(),'/privacy'),true);
$GLOBALS['pages'][1]->post_status='private';check('unpublished-status',C::status(),'attention');check('unpublished-fallback',str_contains(C::footer(),'Visit the website'),true);check('unpublished-no-contact',str_contains(C::footer(),'contact?x='),false);$GLOBALS['pages'][1]->post_status='publish';
$GLOBALS['privacy']='https://elsewhere.invalid/privacy';check('offsite-privacy-not-used',str_contains(C::footer(),'elsewhere.invalid'),false);
$GLOBALS['options'][C::OPTION]=['1'];check('corrupt-option',C::status(),'attention');
function save(string $method,mixed $input,bool $allow=true,bool $nonce=true):string{$_SERVER['REQUEST_METHOD']=$method;$_POST=['contact_page'=>$input];$GLOBALS['allowed']=$allow;$GLOBALS['nonce']=$nonce;try{C::save();}catch(RuntimeException $e){return $e->getMessage();}return 'unexpected';}
check('get-denied',save('GET','1'),'forbidden');check('permission-denied',save('POST','1',false),'forbidden');check('nonce-denied',save('POST','1',true,false),'nonce');check('no-unauthorized-writes',$GLOBALS['writes'],0);
foreach(['02','5','2','3','4','99','-1','1x','9999999999999999999',[],null] as $v){check('invalid-input-'.(++$j),save('POST',$v),'invalid');}check('no-invalid-writes',$GLOBALS['writes'],0);
check('valid-save',save('POST','1'),'saved');check('saved-selection',C::status(),'ready');check('clear-save',save('POST','0'),'saved');check('cleared',C::status(),'not_configured');$GLOBALS['write_fail']=true;check('failed-write',save('POST','1'),'failed');check('unchanged',C::status(),'not_configured');
echo "CONTACT: $n checks, $fail failed\n";exit($fail?1:0);
