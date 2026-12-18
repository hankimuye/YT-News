<?php
namespace YTNews;
if (!defined('ABSPATH')) { exit; }

/** Review test blocks as a group. Never authorize a release, send, or address recovery. */
final class MarkerReview {
    public const OPTION = 'yt_news_marker_review_v1';

    private static function allowed(): bool {
        return !is_multisite() && Access::can(Access::SETUP) && Access::can(Access::PRIVACY);
    }

    /** The digest changes with the records and policy. No identities leave this method. */
    private static function snapshot($db, bool $lock): ?array {
        $table = $db->prefix.'yt_news_subscribers';
        if (!self::allowed() || !preg_match('/^[a-zA-Z0-9_]{1,64}$/D', $db->options)
            || !(new Subscribers($db, new Foundation($db)))->readiness()['ready']) { return null; }
        $policy = RetentionPolicy::read($db);
        if (!$policy) { return null; }
        $raw = $db->get_var($db->prepare('SELECT option_value FROM `'.$db->options.'` WHERE option_name=%s'.($lock?' FOR UPDATE':''), self::OPTION));
        if ($db->last_error!=='') { return null; }
        $previous = [];
        if ($raw!==null) {
            $previous = is_string($raw) && strlen($raw)<=320 ? json_decode($raw,true) : null;
            if (!is_array($previous) || array_keys($previous)!==['at','set','revision']
                || !is_string($previous['at']) || !is_string($previous['set']) || !is_string($previous['revision'])
                || !preg_match('/^[0-9a-f]{64}$/D',$previous['set']) || !preg_match('/^[0-9a-f]{32}$/D',$previous['revision'])) { return null; }
            $at = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $previous['at'], new \DateTimeZone('UTC'));
            if (!$at || $at->format('Y-m-d H:i:s')!==$previous['at'] || $at->getTimestamp()>time()) { return null; }
        }
        $hash = hash_init('sha256',HASH_HMAC,wp_salt('auth'));
        hash_update($hash,serialize(['ytnews-review-v1',get_current_blog_id(),$db->prefix,$policy['revision']]));
        $legacy = 0;
        $count = 0;
        $cursor = '';
        do {
            $rows = $db->get_results($db->prepare('SELECT id,status,canonical_key,folded_key,updated_at FROM `'.$table.'` WHERE status IN (%s,%s) AND id>%s ORDER BY id LIMIT 100'.($lock?' FOR UPDATE':''),'suppressed','erased',$cursor),ARRAY_A);
            if (!is_array($rows) || $db->last_error!=='' || $count+count($rows)>Recovery::ROW_LIMIT) { return null; }
            foreach ($rows as $row) {
                $cursor = $row['id'];
                if (!Subscribers::valid_id($cursor)) { return null; }
                if ($row['status']==='erased' && !hash_equals(SuppressionKeys::sentinel($cursor),$row['canonical_key'])) {
                    if (!hash_equals(hash('sha256','ytnews-erased:'.$cursor),$row['canonical_key'])) { return null; }
                    ++$legacy;
                }
                ++$count;
                hash_update($hash,serialize($row));
            }
        } while (count($rows)===100);
        $set = hash_final($hash);
        $cutoff = RetentionPolicy::cutoffs($policy['values'])['suppression'];
        $last = $previous['at']??'';
        $due = $count>0 && ($last<=$cutoff || !hash_equals($previous['set']??'',$set));
        $revision = hash_hmac('sha256',serialize([$set,$raw,get_current_user_id()]),wp_salt('nonce'));
        return compact('count','legacy','due','last','revision','set','raw');
    }

    public static function inspect($db): ?array {
        if (!self::allowed()) { return null; }
        $p = $db->suppress_errors(true);
        try {
            $data = self::snapshot($db,false);
            if ($data!==null) { unset($data['set'],$data['raw']); }
            return $data;
        } finally { $db->suppress_errors($p); }
    }

    public static function record($db,string $revision,bool $ack) {
        return self::change($db,$revision,$ack,null);
    }

    public static function protect($db,string $revision,string $address,bool $ack) {
        $email = Subscribers::canonical($address);
        if (!$email || !str_ends_with($email,'.invalid')) { return new \WP_Error('marker_address'); }
        return self::change($db,$revision,$ack,$email);
    }

    private static function change($db,string $revision,bool $ack,?string $email) {
        if (!self::allowed() || !$ack || !preg_match('/^[a-f0-9]{64}$/D',$revision)) { return new \WP_Error('marker_confirmation'); }
        $markers = new SuppressionKeys($db);
        $p = $db->suppress_errors(true);
        $started = $done = false;
        try {
            if (!$markers->acquire() || $markers->status()==='blocked' || AuditTrail::status($db)!=='ready'
                || !Retirement::safe_table($db,$db->options) || !Retirement::safe_table($db,$db->prefix.'yt_news_subscribers')) {
                return new \WP_Error('marker_storage');
            }
            $session=(string)$db->get_var('SELECT CONNECTION_ID()');
            $guard=Retirement::session_condition($session);
            if ($db->last_error!=='' || $guard==='0=1' || $db->get_var('SELECT DATABASE()')!==DB_NAME || $db->query('START TRANSACTION')===false) {
                return new \WP_Error('marker_storage');
            }
            $started=true;
            $s=self::snapshot($db,true);
            if (!$s || !$s['count'] || !hash_equals($s['revision'],$revision)) { return new \WP_Error('marker_changed'); }
            if ($email===null) {
                if (!$s['due']) { return new \WP_Error('marker_changed'); }
                $new=json_encode(['at'=>gmdate('Y-m-d H:i:s'),'set'=>$s['set'],'revision'=>bin2hex(random_bytes(16))]);
                $sql=$s['raw']===null
                    ? $db->prepare('INSERT INTO `'.$db->options.'` (option_name,option_value,autoload) SELECT %s,%s,%s WHERE '.$guard,self::OPTION,$new,'no')
                    : $db->prepare('UPDATE `'.$db->options.'` SET option_value=%s WHERE option_name=%s AND BINARY option_value=%s AND '.$guard,$new,self::OPTION,$s['raw']);
                $action='marker_review';
            } else {
                // Older test versions retained only the folded hash. Require the exact test identity again.
                $people=$db->prefix.'yt_news_subscribers';
                $folded=hash('sha256',strtolower($email));
                $id=$db->get_var($db->prepare('SELECT id FROM `'.$people.'` WHERE folded_key=%s AND status=%s AND email=%s FOR UPDATE',$folded,'erased',''));
                if (!is_string($id) || !Subscribers::valid_id($id) || $db->last_error!=='' || !$s['legacy']) { return new \WP_Error('marker_address'); }
                // The old record no longer identifies its owner. Defer conversion while a hold is open.
                $holds=RetentionHold::subjects($db);
                if (!RetentionHold::permits_removal($db) || $holds['state']!=='ready' || $holds['ids']
                    || $markers->match($email)!==false || !($key=$markers->marker($email))) { return new \WP_Error('marker_address'); }
                $sql=$db->prepare('UPDATE `'.$people.'` SET canonical_key=%s,folded_key=%s WHERE id=%s AND status=%s AND email=%s AND canonical_key=%s AND folded_key=%s AND '.$guard,
                    SuppressionKeys::sentinel($id),$key,$id,'erased','',hash('sha256','ytnews-erased:'.$id),$folded);
                $action='marker_protected';
            }
            if ($db->query($sql)!==1 || $db->last_error!=='' || ($email!==null && $markers->match($email)!==true)
                || !AuditTrail::record_marker($db,$action,$session)) { return new \WP_Error('marker_storage'); }
            $done=(string)$db->get_var('SELECT CONNECTION_ID()')===$session && $db->query('COMMIT')!==false
                && (string)$db->get_var('SELECT CONNECTION_ID()')===$session;
            return $done ? true : new \WP_Error('marker_uncertain');
        } finally {
            if ($started && !$done) { $db->query('ROLLBACK'); }
            if ($started && $email===null) {
                foreach ([self::OPTION,'alloptions','notoptions'] as $name) { wp_cache_delete($name,'options'); }
            }
            $markers->release();
            $db->suppress_errors($p);
        }
    }

    public static function register(): void {
        add_action('admin_post_yt_news_marker_review',[self::class,'post']);
    }

    public static function post(): void {
        if (($_SERVER['REQUEST_METHOD']??'')!=='POST' || !self::allowed()) {
            wp_die(esc_html__('Permission denied.','yt-news'),'', ['response'=>403]);
        }
        $input=static fn($k)=>isset($_POST[$k])&&is_string($_POST[$k])?wp_unslash($_POST[$k]):'';
        $op=$input('operation');
        if (!in_array($op,['review','protect'],true)) { wp_die(esc_html__('Invalid action.','yt-news'),'', ['response'=>400]); }
        check_admin_referer('yt_news_marker_'.$op);
        global $wpdb;
        $ack=$input('ack')==='yes';
        $r=$op==='review' ? self::record($wpdb,$input('revision'),$ack) : self::protect($wpdb,$input('revision'),$input('address'),$ack);
        wp_safe_redirect(add_query_arg('block_result',is_wp_error($r)?$r->get_error_code():$op,admin_url('admin.php?page=yt-news-privacy')).'#yt-news-blocks');
        exit;
    }

    public static function panel($db): void {
        if (!self::allowed()) { return; }
        $s=self::inspect($db);
        if ($s!==null && !$s['count']) { return; }
        echo '<section id="yt-news-blocks" style="background:white;border:1px solid #dcdcde;padding:20px;margin-top:16px"><h2>'.esc_html__('Review blocked addresses','yt-news').'</h2>';
        if (!$s) {
            echo '<p>'.esc_html__('Block review unavailable. Check storage in Diagnostics.','yt-news').'</p></section>';
            return;
        }
        $result=is_string($_GET['block_result']??null)?sanitize_key(wp_unslash($_GET['block_result'])):'';
        if ($result!=='') {
            $message=match($result) {
                'review'=>__('Review recorded. All blocks remain in place.','yt-news'),
                'protect'=>__('The old test block now uses the private key. The address remains removed.','yt-news'),
                'marker_changed'=>__('The records changed. Review the current summary before trying again.','yt-news'),
                'marker_address'=>__('Check the test address, retention holds and private key. No block was released.','yt-news'),
                default=>__('The result could not be confirmed. Check Activity before trying again.','yt-news')
            };
            echo '<p role="status"><strong>'.esc_html($message).'</strong></p>';
        }
        printf('<p>%s</p>',esc_html(sprintf(__('Blocked or removed records in this review: %d.','yt-news'),$s['count'])));
        if ($s['last']!=='') { echo '<p>'.esc_html__('Last review (UTC)','yt-news').' '.esc_html($s['last']).'</p>'; }
        if (AuditTrail::status($db)!=='ready') {
            echo '<p>'.esc_html__('Enable the privacy journal in Activity to record a review.','yt-news').'</p></section>';
            return;
        }
        if ($s['due']) {
            echo '<p>'.esc_html__('Review these blocks at least once a year and whenever the set changes. If any block needs further investigation, leave the review open.','yt-news').'</p>';
            echo '<p><a href="'.esc_url(admin_url('admin.php?page=yt-news-subscribers')).'">'.esc_html__('Review subscribers','yt-news').'</a></p>';
            self::form('review',$s['revision']);
            echo '<label><input type="checkbox" name="ack" value="yes" required> '.esc_html__('I reviewed all current test blocks. Each is still needed to prevent re-import.','yt-news').'</label>';
            submit_button(__('Record review','yt-news'),'secondary');
            echo '</form>';
        } else {
            echo '<p>'.esc_html__('The review is up to date. No block expires automatically.','yt-news').'</p>';
        }
        if ($s['legacy']) {
            echo '<details><summary>'.esc_html__('Protect an older test block','yt-news').'</summary>';
            echo '<p>'.esc_html__('Only use this for an erased test address you already know. Its block works without this step. The address is never saved again.','yt-news').'</p>';
            self::form('protect',$s['revision']);
            echo '<p><label>'.esc_html__('Original test address','yt-news').' <input type="email" name="address" required maxlength="254" autocomplete="off" placeholder="test@example.invalid"></label></p>';
            echo '<label><input type="checkbox" name="ack" value="yes" required> '.esc_html__('I have a separate backup of the private key and the staging data. Replace the old test block with a keyed block.','yt-news').'</label>';
            submit_button(__('Protect test block','yt-news'),'secondary');
            echo '</form></details>';
        }
        echo '</section>';
    }

    private static function form(string $op,string $revision): void {
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="yt_news_marker_review"><input type="hidden" name="operation" value="'.esc_attr($op).'"><input type="hidden" name="revision" value="'.esc_attr($revision).'">';
        wp_nonce_field('yt_news_marker_'.$op);
    }
}
