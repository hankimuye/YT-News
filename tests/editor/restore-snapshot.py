"""Round-trip a matching held backup in a private, disposable installation."""
from pathlib import Path
from runpy import run_path
import sys
from tempfile import TemporaryDirectory

from audience import SERVICE, run, submit
from rehearsal import apply, args, forms, journal, prepare, status
from restore import controls, STATE
from roundtrip import check
from worker import WorkerSite, report, settings, tick

rooted = run_path(str(Path(__file__).with_name('subscriber-capacity.py')))['rooted']
FORCE = "define('YT_NEWS_RESTORE_HOLD',true);"
# Only disposable fixture tables, with a unique prefix. Never write a backup to a public directory.
SNAPSHOT = r"""
    if(getenv('YT_NEWS_DISPOSABLE')!=='yes'||DB_NAME!=='yt_news'||DB_HOST!=='127.0.0.1:35078'
        ||!preg_match('/^ytcore_[0-9a-f]{12}_$/D',$wpdb->prefix))throw new RuntimeException('fixture only');
    $like=$wpdb->esc_like($wpdb->prefix.'yt_news_').'%';
    $tables=$wpdb->get_col($wpdb->prepare(
        'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME LIKE %s
        ORDER BY TABLE_NAME',$like));
    if(!$tables||$wpdb->last_error!=='')throw new RuntimeException('fixture inventory');
    $tables[]=$wpdb->options;
    $exec=static function($sql)use($wpdb){
        if($wpdb->query($sql)===false)throw new RuntimeException('fixture query');
    };
    if($restore)$exec('START TRANSACTION');
    foreach($tables as $i=>$source){
        $backup=$wpdb->prefix.'backup_'.$i;
        $where=$source===$wpdb->options?$wpdb->prepare(' WHERE option_name LIKE %s OR option_name=%s',
            $wpdb->esc_like('yt_news_').'%','cron'):'';
        if($restore){
            $exec($wpdb->prepare('DELETE FROM %i',$source).$where);
            $exec($wpdb->prepare('INSERT INTO %i SELECT * FROM %i',$source,$backup));
        }else{
            $exec($wpdb->prepare('CREATE TABLE %i LIKE %i',$backup,$source));
            $exec($wpdb->prepare('INSERT INTO %i SELECT * FROM %i',$backup,$source).$where);
        }
    }
    if($restore)$exec('COMMIT');
    echo json_encode(count($tables));
"""


def main():
    if not __debug__ or len(sys.argv)!=2:
        raise SystemExit('python3 tests/editor/restore-snapshot.py CANDIDATE.zip')
    config=WorkerSite(plugin=sys.argv[1])
    with TemporaryDirectory(dir=config.work.parent) as folder, rooted(config,folder) as site:
        data=prepare(site)
        first,withdraw=(data['cases'][x][0] for x in ('first','withdraw'))
        revoke=args(data['subjects']['withdraw'],data['lists']['withdraw'])+r"""
            echo json_encode(!is_wp_error($local->action('withdraw',$args[0],$args[1],1)));
        """
        site.now=run(site,'echo json_encode(time()+900);')
        check(submit(site,forms(site,first)['init']).status==303
              and submit(site,settings(site,first)['enable']).status==303
              and all(apply(site,cid,'stage',0)=='ok' for cid in (first,withdraw))
              and apply(site,first,'run',1)=='ok' and submit(site,controls(site)['hold']).status==303,
              'Hold with one completed campaign and another still due')
        marker,=Path(folder).glob('.ytnews-private-*/rehearsal-v1.marker')
        held=marker.read_bytes()
        rows=journal(site)
        tables=run(site,'$restore=false;'+SNAPSHOT)
        check(tables>5 and run(site,STATE)=='held' and not report(site)['enabled'],
              'Copy all fixture plugin tables, plugin options and cron with the separate held marker')
        check(submit(site,controls(site)['release']).status==303 and marker.read_bytes()!=held
              and run(site,revoke) and submit(site,settings(site,first)['enable']).status==303,
              'Rotate the live marker and record a subsequent withdrawal before restoring')
        restored=site.request('admin',early=FORCE,after=SERVICE+'$restore=true;'+SNAPSHOT)
        check(restored.json==tables and run(site,STATE)=='blocked' and not controls(site)
              and journal(site)==rows, 'Restoring the database alone leaves a mismatched installation blocked')
        marker.write_bytes(held)
        check(site.request('admin',early=FORCE,after=SERVICE+r"""
            echo json_encode(\YTNews\RestoreGuard::matchedHold($wpdb)
                &&!\YTNews\RestoreGuard::open($wpdb));
        """).json and not tick(site)['enabled'] and run(site,STATE)=='held',
              'Restoring the matching private file permits inspection and retains the hold')
        check(run(site,revoke) and submit(site,controls(site)['release']).status==303
              and not tick(site)['enabled'] and journal(site)==rows,
              'Reapply the known withdrawal and release explicitly without advancing work')
        check(submit(site,settings(site,first)['enable']).status==303
              and tick(site)['attempts']==0 and status(site,withdraw)['excluded']==1
              and status(site,first)['attempts']==1 and status(site,first)['simulated']==1,
              'Opting in again skips the withdrawn position and never repeats the completed attempt')
        finished=journal(site)
        tick(site)
        check(journal(site)==finished and run(site,r"echo json_encode(get_option(\YTNews\Foundation::STATE)['dispatch_inhibited']);"),
              'Another callback preserves the exact journal and the delivery inhibit')


if __name__=='__main__':
    main()
