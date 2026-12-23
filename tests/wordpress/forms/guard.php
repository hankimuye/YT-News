<?php
/** Must-use fixture guard. Runs before ordinary plugins and theme setup. */
if (!defined('RC_ISOLATED') || !RC_ISOLATED || PHP_SAPI!=='cli') { exit(2); }
add_filter('pre_http_request', static fn()=>new WP_Error('blocked','Offline fixture'), PHP_INT_MAX);
add_filter('pre_wp_mail', static function ($result,$atts) {
    if (isset($GLOBALS['rc_recorder']) && ($atts['to']??null)==='owner@example.org') {
        ++$GLOBALS['rc_recorder'];
        return $GLOBALS['phase']!=='mix_failed';
    }
    ++$GLOBALS['rc_mail_attempts'];
    throw new RuntimeException('Blocked wp_mail call.');
}, PHP_INT_MAX,2);
add_filter('automatic_updater_disabled','__return_true');
remove_action('do_pings','do_all_pings',10);
