<?php
if (!defined('ABSPATH')||PHP_SAPI!=='cli') {exit(2);}
add_filter('pre_wp_mail',static function(){throw new RuntimeException('Unexpected mail');},-999);
add_filter('pre_http_request',static function(){return new WP_Error('disabled','No external requests in fixture');},-999);
if(($GLOBALS['phase']??'')==='nl'){add_filter('locale',static fn()=>'nl_NL');}
