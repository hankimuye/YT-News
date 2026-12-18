<?php
/** Render public GET with no usable database; any attempted DB read/write fails. */
declare(strict_types=1);
define('ABSPATH',__DIR__);
function is_wp_error($v):bool{return $v instanceof WP_Error;}
function __(string $s,string $d=''):string{return $s;}
function esc_html(string $s):string{return htmlspecialchars($s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function esc_html__(string $s,string $d=''):string{return esc_html($s);}
function esc_attr(string $s):string{return esc_html($s);}
function esc_url(string $s):string{return esc_html($s);}
function is_multisite():bool{return false;}
function is_ssl():bool{return true;}
function admin_url(string $p=''):string{return 'https://test.example.invalid/wp-admin/'.$p;}
function wp_parse_url(string $s,int $c=-1):mixed{return parse_url($s,$c);}
function nocache_headers():void{}
function get_bloginfo(string $s):string{return 'en-US';}
function get_option(string $s,mixed $default=null):mixed{return $default;}
function home_url(string $path='/'):string{return 'https://test.example.invalid'.$path;}
function get_privacy_policy_url():string{return 'https://test.example.invalid/privacy';}
foreach(['foundation','subscribers','purpose-import','local-consent','visitor-contact','unsubscribe-page','confirmation-page'] as $name){require dirname(__DIR__).'/yt-news/includes/class-'.$name.'.php';}
$db=(object)['prefix'=>'fake_'];
$f=new YTNews\Foundation($db);$s=new YTNews\Subscribers($db,$f);$p=new YTNews\PurposeImport($db,$s);
$_SERVER['REQUEST_METHOD']='GET';
$_GET=['token'=>'UNTRUSTED_QUERY_TOKEN','scope'=>'all'];
$local=new YTNews\LocalConsent($db,$s,$p);
if(($argv[1]??'')==='confirmation'){(new YTNews\ConfirmationPage($local))->page();}
(new YTNews\UnsubscribePage($local))->page();
