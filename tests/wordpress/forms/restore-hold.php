<?php
/** Held MySQL snapshot, stale suppression and separate private files. Disposable CLI prefix only. */
declare(strict_types=1);
use YTNews\{Foundation,NewsletterDispatch,NewsletterWorker,RehearsalWorker,RestoreAdmin,RestoreGuard,SuppressionKeys};

if (!defined('RC_ISOLATED') || !RC_ISOLATED || PHP_SAPI!=='cli' || function_exists('mail')
    || getenv('YT_NEWS_DISPOSABLE')!=='yes' || getenv('RC_RESTORE')!=='yes'
    || DB_NAME!=='yt_news' || !str_starts_with(DB_HOST,'127.0.0.1:') || WP_HOME!=='https://rc1.example.org'
    || getcwd()!==$work || realpath(ABSPATH)!==$work.'/restore-core' || get_current_user_id()!==1
    || $wpdb->prefix!==str_replace('rcwp_','bkp_',basename($work)).'_'
    || !preg_match('/^bkp_[a-f0-9]{12}_$/D',$wpdb->prefix)) exit(2);

function rc_restore_snapshot(bool $restore): void {
    global $wpdb,$prefix;
    $tables=$wpdb->get_col($wpdb->prepare('SELECT TABLE_NAME FROM information_schema.TABLES
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME LIKE %s ORDER BY TABLE_NAME',$wpdb->esc_like($prefix).'%'));
    if (!$tables || $wpdb->last_error!=='' || count($tables)<3) throw new RuntimeException('Empty test schema');
    $tables[]=$wpdb->options;
    $copy=static fn(string $t): string=>$wpdb->prefix.'copy_'.substr($t,strlen($wpdb->prefix));
    $exec=static function(string $sql) use ($wpdb): void {
        if ($wpdb->query($sql)===false || $wpdb->last_error!=='') throw new RuntimeException('Snapshot query failed');
    };
    foreach ($tables as $t) {
        if (!str_starts_with($t,$wpdb->prefix) || !preg_match('/^[a-z0-9_]+$/D',$t)) exit(2);
        if (!$restore) $exec($wpdb->prepare('CREATE TABLE %i LIKE %i',$copy($t),$t));
    }
    $exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');
    try {
        foreach ($tables as $t) {
            $where=$t===$wpdb->options?$wpdb->prepare(' WHERE option_name LIKE %s OR option_name=%s',
                $wpdb->esc_like('yt_news_').'%','cron'):'';
            if ($restore) {
                $exec($wpdb->prepare('DELETE FROM %i',$t).$where);
                $exec($wpdb->prepare('INSERT INTO %i SELECT * FROM %i',$t,$copy($t)));
            } else {
                $exec($wpdb->prepare('INSERT INTO %i SELECT * FROM %i',$copy($t),$t).$where);
            }
        }
        $exec('COMMIT');
    } catch (Throwable $e) { $wpdb->query('ROLLBACK'); throw $e; }
}

function rc_restore_status(string $name): string {
    global $wpdb,$prefix;
    return (string)$wpdb->get_var($wpdb->prepare('SELECT status FROM %i WHERE email=%s',
        $prefix.'subscribers',$name.'@example.org'));
}

function rc_no_ticks(): bool {
    foreach (_get_cron_array() as $hooks) {
        foreach ([NewsletterDispatch::HOOK,NewsletterWorker::HOOK,RehearsalWorker::HOOK] as $hook) {
            if (isset($hooks[$hook])) return false;
        }
    }
    return get_option(Foundation::STATE)['dispatch_inhibited']===true;
}

final class RcRestoreDenied extends RuntimeException {}
function rc_missing_review(string $revision,string $ack): int {
    $action='yt_news_restore_guard';
    $nonce=wp_create_nonce(implode('|',[$action,get_current_blog_id(),get_current_user_id(),'release',$revision]));
    $deny=static fn()=>static function($message,$title,$args) {
        throw new RcRestoreDenied('',(int)$args['response']);
    };
    add_filter('wp_die_handler',$deny);
    $_SERVER['REQUEST_METHOD']='POST';
    $_POST=['action'=>$action,'operation'=>'release','revision'=>$revision,'_wpnonce'=>$nonce,$ack=>'yes'];
    try { do_action('admin_post_'.$action); }
    catch (RcRestoreDenied $e) { return $e->getCode(); }
    finally {
        remove_filter('wp_die_handler',$deny);
        $_POST=[];
        $_SERVER['REQUEST_METHOD']='GET';
    }
    return 0;
}

$dir=(new SuppressionKeys($wpdb))->privateDirectory();
if (!$dir || dirname($dir)!==$work || is_link($dir)) exit(2);
$marker=$dir.'/rehearsal-v1.marker';
$key=$dir.'/suppression-v1.key';
$saved=$work.'/held-marker';
$guard=RestoreGuard::status($wpdb);
switch ($phase) {
case 'restore_snapshot':
    rc_check('Backup fixture has independent audience and private storage',
        $f->initialize()===true && $s->initialize()===true && $s->initialize_markers()===true
        && $s->marker_status()==='ready' && RestoreGuard::backupAvailable($wpdb));
    rc_check('One suppression predates the backup and another address is still unverified',
        $s->create('before@example.org',$first)===true && $s->suppress($first)===true
        && $s->create('later@example.org',$later)===true);
    rc_check('Place hold before taking snapshot', $guard['state']==='open'
        && RestoreGuard::change(true,$guard['revision']) && RestoreGuard::status($wpdb)['state']==='held'
        && rc_no_ticks());
    rc_restore_snapshot(false);
    rc_check('Held marker kept separately from database and public files',
        is_file($marker) && is_file($key) && copy($marker,$saved) && chmod($saved,0600));
    break;
case 'restore_later':
    rc_check('Original installation releases its held copy and rotates the marker',
        $guard['state']==='held' && RestoreGuard::change(false,$guard['revision'])
        && file_get_contents($marker)!==file_get_contents($saved) && rc_no_ticks());
    $later=(string)$wpdb->get_var("SELECT id FROM {$prefix}subscribers WHERE email='later@example.org'");
    rc_check('Record independent evidence of a later suppression',
        $s->suppress($later)===true && rc_restore_status('later')==='suppressed'
        && file_put_contents($work.'/later-evidence',$later,LOCK_EX)===strlen($later));
    break;
case 'restore_old':
    rc_check('External override inhibits the site before loading older rows',
        RestoreGuard::forced() && $guard['state']==='blocked' && RestoreGuard::automatic($wpdb)===null);
    rc_restore_snapshot(true);
    break;
case 'restore_mismatch':
    rc_check('Older database paired with the newer marker stays blocked',
        RestoreGuard::forced() && !RestoreGuard::matchedHold($wpdb) && !RestoreGuard::open($wpdb)
        && rc_restore_status('before')==='suppressed' && rc_restore_status('later')==='unverified');
    rc_check('Recover only the original held marker',copy($saved,$marker) && chmod($marker,0600));
    break;
case 'restore_pair':
    rc_check('Matching held backup stays blocked under the external override',
        RestoreGuard::matchedHold($wpdb) && $guard['state']==='blocked'
        && RestoreGuard::automatic($wpdb)===null && rc_no_ticks());
    break;
case 'restore_review':
    rc_check('Stored hold survives removal of the independent override',
        !RestoreGuard::forced() && $guard['state']==='held' && RestoreGuard::automatic($wpdb)===null);
    ob_start();
    RestoreAdmin::warning();
    RestoreAdmin::panel();
    $panel=ob_get_clean();
    rc_check('Review screen identifies delivery hold and post-backup evidence',
        str_contains($panel,'Newsletter delivery') && str_contains($panel,'independent records')
        && str_contains($panel,'name="evidence"') && str_contains($panel,'name="privacy"'));
    rc_check('A missing private key prevents release',
        rename($key,$key.'.isolated') && $s->marker_status()==='blocked'
        && !RestoreGuard::change(false,$guard['revision']) && RestoreGuard::status($wpdb)===$guard);
    rc_check('Restore the matching private key',rename($key.'.isolated',$key) && $s->marker_status()==='ready');
    rc_check('Review requires both operator acknowledgements',
        rc_missing_review($guard['revision'],'privacy')===422 && rc_missing_review($guard['revision'],'evidence')===422
        && RestoreGuard::status($wpdb)===$guard);
    $later=file_get_contents($work.'/later-evidence');
    rc_check('Operator reapplies independent suppression evidence under the hold',
        $s->suppress($later)===true && rc_restore_status('before')==='suppressed'
        && rc_restore_status('later')==='suppressed' && !RestoreGuard::open($wpdb) && rc_no_ticks());
    rc_check('Explicit release rotates the marker and invalidates the old revision',
        RestoreGuard::change(false,$guard['revision']) && !RestoreGuard::change(false,$guard['revision'])
        && file_get_contents($marker)!==file_get_contents($saved) && rc_no_ticks());
    break;
case 'restore_final':
    foreach (['before','later'] as $name) {
        $result=$s->create(strtoupper($name).'@example.org');
        rc_check($name.' suppression still blocks re-entry after a fresh bootstrap',
            is_wp_error($result) && $result->get_error_code()==='subscriber_suppressed');
    }
    rc_check('After reconciliation no schedules or implicit sends return',
        $guard['state']==='open' && rc_no_ticks() && $s->marker_status()==='ready');
    break;
default: exit(2);
}
