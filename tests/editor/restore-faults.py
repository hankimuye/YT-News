"""Partial backup and interrupted restore checks. Disposable database and private files only."""
from pathlib import Path
from runpy import run_path
import sys
from tempfile import TemporaryDirectory

from audience import run, submit
from campaigns import raw
from rehearsal import QUEUE, apply, args, forms, journal, prepare, status
from restore import controls, STATE
from roundtrip import check
from worker import WorkerSite, settings, tick

notices = run_path(str(Path(__file__).with_name('confirmation-queue.py')))
capture = run_path(str(Path(__file__).with_name('test-capture.py')))
rooted = run_path(str(Path(__file__).with_name('subscriber-capacity.py')))['rooted']


def empty(archive):
    config = WorkerSite(plugin=archive)
    with TemporaryDirectory(dir=config.work.parent) as folder, rooted(config, folder) as site:
        check(run(site, r'echo json_encode($f->initialize()===true);')
              and submit(site, controls(site)['hold']).status == 303
              and submit(site, controls(site)['release']).status == 303
              and run(site, r"""echo json_encode(get_option('yt_news_rehearsal_worker')===false
                  &&get_option(\YTNews\Subscribers::STATE)===false);"""),
              'An installation without subscriber or campaign tables can hold and release without creating a scheduler')


def marker_checks(site, marker, campaign):
    saved = marker.read_bytes()
    check(len(saved)==64 and marker.stat().st_mode & 0o777 == 0o600 and marker.parent.stat().st_mode & 0o777 == 0o700
          and run(site, args(saved.decode())+r"""
            $raw=get_option('yt_news_restore_v1');
            echo json_encode(is_string($raw)&&!str_contains($raw,$args[0])&&!str_contains($raw,'@'));
          """), 'The database contains neither the private marker nor a mailbox')
    parked = marker.with_suffix('.saved')
    marker.rename(parked)
    try:
        check(run(site, STATE)=='blocked' and apply(site,campaign,'run',1)=='blocked'
              and not controls(site), 'A missing external marker cannot be silently replaced')
        marker.symlink_to(parked)
        check(run(site, STATE)=='blocked', 'A symlink to the correct bytes is refused')
        marker.unlink()
        for case, data, mode in [('damaged', saved[:-1], 0o600), ('foreign', b'0'*64, 0o600), ('readable', saved, 0o644)]:
            marker.write_bytes(data)
            marker.chmod(mode)
            check(run(site, STATE)=='blocked', 'Refuse '+case+' private marker')
            marker.unlink()
    finally:
        parked.replace(marker)
    check(run(site, r"""
        $name='yt_news_restore_v1';
        $original=get_option($name);
        $wpdb->query('START TRANSACTION');
        $wpdb->delete($wpdb->options,['option_name'=>$name]);
        $blocked=get_option($name)===$original && \YTNews\RestoreGuard::status($wpdb)['state']==='blocked';
        $wpdb->query('ROLLBACK');
        echo json_encode($blocked);
    """), 'The private marker detects a missing database record despite a primed option cache')


def interrupt_batch(site, marker, campaign):
    before = journal(site)
    saved = marker.read_bytes()
    try:
        result=run(site,QUEUE+args(campaign,str(marker))+r"""
            $damaged=false;
            add_filter('query',static function($sql)use($args,$table,&$damaged){
                if(str_starts_with(ltrim($sql),'INSERT INTO ')&&str_contains($sql,$table)){
                    $damaged=file_put_contents($args[1],'fault')===5;
                }
                return $sql;
            });
            $result=$queue->apply($args[0],'run',1,wp_generate_uuid4());
            echo json_encode([$damaged,$result]);
        """)
        check(result==[True,'blocked'] and journal(site)==before and run(site,STATE)=='blocked',
              'Losing the private marker during a reservation rolls back the pending event')
    finally:
        marker.write_bytes(saved)


def partial_restore(site, campaign):
    check(apply(site,campaign,'run',1)=='ok' and status(site,campaign)['attempts']==1
          and submit(site,controls(site)['hold']).status==303,
          'Hold after a committed attempt and a separate private receipt')
    release=controls(site)['release']
    before=journal(site)
    last=before[-1]
    check(last['action']=='run' and run(site,QUEUE+args(last['request_id'])+r"""
        echo json_encode($wpdb->delete($table,['request_id'=>$args[0]])===1);
    """) and status(site,campaign)['pending']==1 and submit(site,release).status==409
          and run(site,STATE)=='held' and apply(site,campaign,'run',1)=='blocked',
          'A valid but older queue prefix cannot make a committed attempt runnable')
    check(run(site,QUEUE+args(last)+r"""
        echo json_encode($wpdb->insert($table,$args[0])===1);
    """) and journal(site)==before, 'Reapply the exact missing journal record')
    old = run(site, r"""
        $name='yt_news_test_receipts_v1';
        $value=get_option($name);
        echo json_encode(is_string($value)&&delete_option($name)?$value:null);
    """)
    check(old and submit(site,release).status==409 and run(site,STATE)=='held',
          'The review cannot accept a restored database missing its prior receipt window')
    check(run(site, args(old)+r"""
        echo json_encode($wpdb->insert($wpdb->options,['option_name'=>'yt_news_test_receipts_v1',
            'option_value'=>$args[0],'autoload'=>'no'])===1);
    """) and submit(site,release).status==303 and journal(site)==before
          and status(site,campaign)['simulated']==1 and not tick(site)['enabled'],
          'The complete checkpoint releases without replaying the finished position')


def restored_controls(site, campaign):
    intent, pending = run(site, args('rolled', 2)+notices['ISSUE'])
    old = run(site,args(intent)+r"""
        echo json_encode($wpdb->get_var($wpdb->prepare("SELECT digest FROM %i
            WHERE kind='notice' AND ref_id=%d", $wpdb->prefix.'yt_news_local_consent',$args[0])));
    """)
    check(old and notices['manual'](site,intent)=='notice_simulated' and apply(site,campaign,'stage',0)=='ok'
          and apply(site,campaign,'stop',1)=='ok', 'Finish a confirmation and stop another campaign')
    site.now += 3601
    check(submit(site,controls(site)['hold']).status==303, 'Hold with an expired receipt window and a live request')
    release = controls(site)['release']
    stopped, = (r for r in journal(site) if r['campaign_id']==campaign and r['action']=='stop')
    check(run(site,QUEUE+args(stopped['request_id'])+r"""
        echo json_encode($wpdb->delete($table,['request_id'=>$args[0]])===1);
    """) and submit(site,release).status==409 and status(site,campaign)['state']=='ready'
          and apply(site,campaign,'run',1)=='blocked', 'A lost pre-backup stop cannot reactivate work')
    check(run(site,QUEUE+args(stopped,old,intent)+r"""
        echo json_encode($wpdb->insert($table,$args[0])===1
          &&$wpdb->update($wpdb->prefix.'yt_news_local_consent',['digest'=>$args[1],'state'=>'queued'],
              ['kind'=>'notice','ref_id'=>$args[2]])===1);
    """) and submit(site,release).status==409 and notices['manual'](site,intent)=='notice_unavailable',
          'A simulated confirmation cannot reappear as queued even after an hour')
    check(run(site,args(intent)+r"""
        echo json_encode($wpdb->update($wpdb->prefix.'yt_news_local_consent',['digest'=>'','state'=>'simulated'],
            ['kind'=>'notice','ref_id'=>$args[0]])===1);
    """) and submit(site,release).status==303 and notices['manual'](site,pending)=='notice_simulated'
          and status(site,campaign)['state']=='stopped', 'Restoring the evidence leaves only the original pending request usable')


def torn_write(site, campaign):
    check(submit(site,controls(site)['hold']).status==303, 'Set another independent restore hold')
    release=controls(site)['release']
    before=journal(site)
    config_hold=site.request('admin',early="define('YT_NEWS_RESTORE_HOLD',true);",after=r'''
        global $wpdb;
        echo json_encode([\YTNews\RestoreGuard::matchedHold($wpdb),\YTNews\RestoreGuard::status($wpdb)['state']]);
    ''')
    check(config_hold.json==[True,'blocked'] and site.request('post',early="define('YT_NEWS_RESTORE_HOLD',true);",
          post=release).status==409, 'The external override allows inspection but no release')
    fail_write=r"""
        add_filter('query',static function($sql) {
            if(str_starts_with(ltrim($sql),'UPDATE ')&&str_contains($sql,'yt_news_restore_v1')){
                return 'UPDATE '.$GLOBALS['wpdb']->options.' SET autoload=autoload WHERE 1=0';
            }
            return $sql;
        });
    """
    check(site.request('post',post=release,early=fail_write).status==409 and run(site,STATE)=='blocked'
          and not controls(site) and submit(site,release).status==409,
          'If the database write fails after file rotation neither the old nor the new authorization works')
    check(run(site,r"""
        \YTNews\Foundation::deactivate();
        \YTNews\RehearsalWorker::deactivate();
        \YTNews\Foundation::activate();
        """+STATE)=='blocked' and not tick(site)['enabled'] and journal(site)==before
          and 'enable' not in settings(site,campaign), 'Reactivation and a late callback cannot clear the mismatch')


def main():
    if not __debug__ or len(sys.argv)!=2:
        raise SystemExit('python3 tests/editor/restore-faults.py CANDIDATE.zip')
    empty(sys.argv[1])
    config=WorkerSite(plugin=sys.argv[1])
    with TemporaryDirectory(dir=config.work.parent) as folder, rooted(config,folder) as site:
        cases=prepare(site)['cases']
        cid=cases['first'][0]
        site.now=run(site,'echo json_encode(time()+900);')
        draft=int(raw(site,cid)['draft_id'])
        check(submit(site,forms(site,cid)['init']).status==303
              and submit(site,settings(site,cid)['enable']).status==303
              and submit(site,capture['opening'](site,draft)).status==200 and apply(site,cid,'stage',0)=='ok',
              'Start with one queued recipient and one successful private test capture')
        check(not list(Path(folder).glob('.ytnews-private-*/rehearsal-v1.marker'))
              and submit(site,controls(site)['hold']).status==303
              and submit(site,controls(site)['release']).status==303,
              'Only an explicit backup hold creates a private marker')
        marker,=Path(folder).glob('.ytnews-private-*/rehearsal-v1.marker')
        marker_checks(site,marker,cid)
        interrupt_batch(site,marker,cid)
        partial_restore(site,cid)
        restored_controls(site,cases['expand'][0])
        torn_write(site,cid)


if __name__=='__main__':
    main()
