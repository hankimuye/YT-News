<?php
/** Must-use fixture guard. Runs before ordinary plugins and theme setup. */
if (!defined('RC_ISOLATED') || !RC_ISOLATED || (PHP_SAPI!=='cli'
    && !(PHP_SAPI==='cli-server' && defined('RC_EDITOR_LOOPBACK') && RC_EDITOR_LOOPBACK))) { exit(2); }
add_filter('pre_http_request', static fn()=>new WP_Error('blocked','Offline fixture'), PHP_INT_MAX);
// The installed theme can ask core for its language pack index on first load.
// Keep WordPress.org offline without changing any bundled plugin translations.
add_filter('translations_api', static fn($result,$type)=>$type==='core'?['translations'=>[]]:$result,10,2);
add_filter('automatic_updater_disabled','__return_true');
remove_action('do_pings','do_all_pings',10);

// Native confirmations refuse pre_wp_mail. PHP mail stays disabled. Only this in-process
// recorder can see the final MIME bytes after the real WordPress hooks and PHPMailer.
// The two newsletter review phases inspect the real route but authorize no recipient.
if (in_array($GLOBALS['phase'],['journey_review','journey_deny','journey_send','journey_repeat','journey_eligible','journey_excluded',
    'prior_reader','prior_recovery','upgraded','checked','collision','unchecked','replay','suppressed',
    'revoked','mix_failed','auto_blocked','auto_uncertain','auto_blocked_repeat','auto_uncertain_repeat'],true)) {
    if (function_exists('mail') || ini_get('sendmail_path')!=='/bin/false' || PHP_SAPI!=='cli'
        || WP_HOME!=='https://rc1.example.org' || getenv('YT_NEWS_DISPOSABLE')!=='yes'
        || getcwd()!==getenv('YT_NEWS_WP_WORK')) exit(2);
    $GLOBALS['rc_mail_hooks']=$GLOBALS['rc_envelopes']=0;
    // Keep the recorder and counters active, but make the RC7 route
    // unavailable so that the upgrade must preserve genuine unsent receipts.
    if (in_array($GLOBALS['phase'],['prior_reader','prior_recovery'],true)) {
        add_filter('pre_wp_mail',static function () {
            ++$GLOBALS['rc_mail_attempts'];
            throw new RuntimeException('Unexpected mail on an unavailable route');
        },PHP_INT_MAX);
    }
    $GLOBALS['rc_recipient']=match ($GLOBALS['phase']) {
        'checked'=>getenv('RC_UPGRADE')==='yes'?'recovery@example.org':'reader@example.org',
        'journey_send'=>'reader@example.org',
        'mix_failed'=>'mapped@example.org',
        'auto_blocked'=>'altered@example.org',
        'auto_uncertain'=>'uncertain@example.org',
        default=>null,
    };
    add_filter('wp_mail',static function ($args) {
        if ($GLOBALS['phase']==='mix_failed' && ($args['to']??null)==='owner@example.org') {
            ++$GLOBALS['rc_recorder'];
            throw new RuntimeException('Simulated contact failure');
        }
        if (!$GLOBALS['rc_recipient'] || ++$GLOBALS['rc_mail_hooks']!==1
            || ($args['to']??[])!==[$GLOBALS['rc_recipient']]
            || ($args['message']??'')!==($args['subject']??null)
            || str_contains(serialize($args),'admin-post.php')
            || ($GLOBALS['phase']!=='journey_send' && (is_user_logged_in() || !wp_doing_ajax()))) {
            ++$GLOBALS['rc_mail_attempts'];
            throw new RuntimeException('Unexpected mail arguments');
        }
        if ($GLOBALS['phase']==='auto_blocked') $args['to']=['changed@example.org'];
        return $args;
    },PHP_INT_MAX);
    function mail($to,$subject,$message,$headers='',$extra=''): bool {
        global $phpmailer;
        if ($GLOBALS['phase']==='auto_blocked' || !$GLOBALS['rc_recipient']
            || $GLOBALS['rc_mail_hooks']!==1 || ++$GLOBALS['rc_envelopes']!==1
            || !$phpmailer instanceof YTNews\WordPressTrialMailer || $to!==$GLOBALS['rc_recipient']
            || $phpmailer->getToAddresses()!==[[$to,'']] || $phpmailer->getCcAddresses()
            || $phpmailer->getBccAddresses() || $phpmailer->getAttachments()
            || !is_string($headers) || preg_match('/[\r\n]/',$to.$subject)
            || $phpmailer->From!==($GLOBALS['phase']==='journey_send'?'sender@example.org':'wordpress@rc1.example.org')
            || $phpmailer->FromName!=='Disposable') {
            ++$GLOBALS['rc_mail_attempts'];
            return false;
        }
        if ($GLOBALS['phase']==='auto_uncertain') return false;
        if ($GLOBALS['phase']==='mix_failed') return true;
        if (!($file=fopen(getcwd().'/confirmation.eml','xb'))) {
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
