<?php
if (!defined('ABSPATH')||PHP_SAPI!=='cli'||!defined('H_ROOT')) {exit(2);}
add_filter('pre_wp_mail',static function($result){
    if (($GLOBALS['phpmailer'] ?? null) instanceof NewsCaptureMailer) { return $result; }
    throw new RuntimeException('Unexpected mail');
},-999);
add_filter('pre_http_request',static function(){return new WP_Error('disabled','No external requests in fixture');},-999);
if(H_PHASE!=='install'){add_filter('determine_current_user',static fn()=>H_USER,999);}
if(is_file(H_ROOT.'/early.php'))require H_ROOT.'/early.php';
