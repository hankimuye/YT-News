<?php
/** Must-use fixture guard. Runs before ordinary plugins and theme setup. */
if (!defined('RC_ISOLATED') || !RC_ISOLATED || (PHP_SAPI!=='cli'
    && !(PHP_SAPI==='cli-server' && defined('RC_EDITOR_LOOPBACK') && RC_EDITOR_LOOPBACK))) { exit(2); }
add_filter('pre_http_request', static fn()=>new WP_Error('blocked','Offline fixture'), PHP_INT_MAX);
add_filter('automatic_updater_disabled','__return_true');
remove_action('do_pings','do_all_pings',10);

// Native confirmations deliberately refuse pre_wp_mail. Keep native PHP delivery disabled
// and record only the final MIME bytes from the real WP hook chain and core PHPMailer.
if (in_array($GLOBALS['phase'],['journey_review','journey_deny','journey_send','journey_repeat'],true)) {
    if (function_exists('mail') || ini_get('sendmail_path')!=='/bin/false'
        || getenv('YT_NEWS_DISPOSABLE')!=='yes' || getcwd()!==getenv('YT_NEWS_WP_WORK')) exit(2);
    $GLOBALS['rc_mail_hooks']=0;
    add_filter('wp_mail',static function ($args) {
        if ($GLOBALS['phase']!=='journey_send' || ++$GLOBALS['rc_mail_hooks']!==1
            || ($args['to']??[])!==['reader@example.org']
            || ($args['message']??'')!==($args['subject']??null)
            || str_contains(serialize($args),'admin-post.php')) {
            ++$GLOBALS['rc_mail_attempts'];
            throw new RuntimeException('Unexpected mail arguments');
        }
        return $args;
    },PHP_INT_MAX);
    function mail($to,$subject,$message,$headers='',$extra=''): bool {
        global $phpmailer;
        if ($GLOBALS['phase']!=='journey_send' || $GLOBALS['rc_mail_hooks']!==1
            || !$phpmailer instanceof YTNews\WordPressTrialMailer || $to!=='reader@example.org'
            || $phpmailer->getToAddresses()!==[[$to,'']] || $phpmailer->getCcAddresses()
            || $phpmailer->getBccAddresses() || $phpmailer->getAttachments()
            || !is_string($headers) || preg_match('/[\r\n]/',$to.$subject)
            || !($file=fopen(getcwd().'/confirmation.eml','xb'))) {
            ++$GLOBALS['rc_mail_attempts'];
            return false;
        }
        $bytes="To: $to\r\nSubject: $subject\r\n".rtrim($headers,"\r\n")."\r\n\r\n".$message;
        $written=fwrite($file,$bytes);
        return fclose($file) && $written===strlen($bytes);
    }
    return;
}
add_filter('pre_wp_mail', static function ($result,$atts) {
    if (isset($GLOBALS['rc_recorder']) && ($atts['to']??null)==='owner@example.org') {
        ++$GLOBALS['rc_recorder'];
        return $GLOBALS['phase']!=='mix_failed';
    }
    ++$GLOBALS['rc_mail_attempts'];
    throw new RuntimeException('Blocked wp_mail call.');
}, PHP_INT_MAX,2);
