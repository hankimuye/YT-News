"""Exercise scheduler repair and slow planning in a disposable WordPress site."""
import sys

from approval import cron_hooks
from audience import run, submit
from fairness import totals
from rehearsal import apply, forms, journal, prepare
from roundtrip import check
from worker import HOOK, WorkerSite, report, settings, tick


def heartbeat(site):
    return run(site, "echo json_encode(get_option('yt_news_rehearsal_heartbeat',false));")


def repair(site, cid):
    before = journal(site)
    previous = report(site)
    damaged = run(site, r"""
        $bad=['revision'=>'','campaign'=>'','last'=>gmdate('Y-m-d H:i:s'),'result'=>'idle'];
        update_option('yt_news_rehearsal_heartbeat',$bad,false);
        echo json_encode(get_option('yt_news_rehearsal_heartbeat'));
    """)
    check(damaged['revision']=='' and not tick(site)['healthy'] and journal(site)==before,
          'An empty run revision stops automatic work')
    form = settings(site,cid)['enable']
    # Fail only the replacement event. Do not leave this filter installed
    # for the next administrator request.
    failure = run(site, r"""
        $hit=false;
        add_filter('pre_schedule_event',static function($pre,$event)use(&$hit){
            if($event->hook!==\YTNews\RehearsalWorker::HOOK)return $pre;
            $hit=true;
            return new WP_Error('fixture_schedule_failed');
        },10,2);
        $revision=\YTNews\RehearsalWorker::report()['revision'];
        $restored=\YTNews\RehearsalWorker::configure(true,$revision);
        echo json_encode([$hit,$restored]);
    """)
    failed = report(site)
    check(failure==[True,False] and failed['revision']==previous['revision'] and failed['next'] is None
          and not failed['healthy'] and heartbeat(site)==damaged and journal(site)==before,
          'A failed event replacement preserves the unreadable heartbeat and old authorization')
    check(submit(site,form).status==303 and report(site)['healthy'] and heartbeat(site) is False
          and sum(n for name,_,n in cron_hooks(site) if name==HOOK)==1 and journal(site)==before,
          'Administrator repair restores one event without processing queued work')
    check(submit(site,form).status==409 and journal(site)==before,
          'A repeated repair cannot replace the new authorization')


def delayed(site, seconds):
    # Charge simulated elapsed time only for unlocked planning reads. In the
    # original all-or-nothing scan, two ten-second reads prevent every commit.
    return tick(site, before='$delay='+str(seconds*1_000_000_000)+';'+r"""
        $table=$wpdb->prefix.'yt_news_rehearsal_queue';
        $reads=0;
        $slow=static function($sql)use($table,$delay,&$reads){
            if(str_contains($sql,$table) && str_contains($sql,' AND generation>=')
                && !str_contains($sql,'FOR UPDATE')){
                $GLOBALS['fixture_elapsed']+=$delay;
                $reads++;
            }
            return $sql;
        };
        add_filter('query',$slow,5);
    """, after=r"""
        remove_filter('query',$slow,5);
        if($reads!==1)throw new RuntimeException('Expected one planning read, observed '.$reads);
    """)


def main():
    if not __debug__ or len(sys.argv)!=2:
        raise SystemExit('python3 tests/editor/slow-worker.py CANDIDATE.zip')
    with WorkerSite(plugin=sys.argv[1],theme='59') as site:
        data = prepare(site)
        ids = sorted(data['cases'][key][0] for key in ('first','expand','erase'))
        site.now = run(site,'echo json_encode(time()+90);')
        check(submit(site,forms(site,ids[0])['init']).status==303
              and all(apply(site,cid,'stage',0)=='ok' for cid in ids)
              and submit(site,settings(site,ids[0])['enable']).status==303,
              'Three due single-recipient queues share the automatic schedule')
        repair(site,ids[0])

        # Only the disposable cron process sees the simulated monotonic clock.
        (site.work/'wp-content/mu-plugins/slow-clock.php').write_text(r"""<?php
            namespace YTNews;
            if (H_PHASE==='cron') {
                $GLOBALS['fixture_elapsed']=0;
                function hrtime(bool $as_number=false): int|array {
                    return $as_number ? $GLOBALS['fixture_elapsed'] : \hrtime();
                }
            }
        """)
        before = journal(site)
        expired = delayed(site,20)
        check(expired['result']=='blocked' and totals(expired)==(None,None,None)
              and heartbeat(site)['campaign']==ids[0] and journal(site)==before,
              'An exhausted 20-second budget advances the cursor without committing')
        check(tick(site,0)==expired and journal(site)==before,
              'An immediate repeat of a timed-out callback is ignored')
        expected = []
        for cid in (ids[1],ids[2],ids[0]):
            result = delayed(site,10)
            expected.append(cid)
            done = [r['campaign_id'] for r in journal(site) if r['action']=='tick']
            check(result['result']=='processed' and totals(result)==(1,1,1)
                  and heartbeat(site)['campaign']==cid and done==sorted(expected),
                  'Slow planning reserves time for one commit and rotates to queue '+str(ids.index(cid)+1))
        completed = journal(site)
        check(delayed(site,10)['result']=='scanning' and heartbeat(site)['campaign']==ids[1]
              and journal(site)==completed, 'An incomplete scan through finished queues advances without replay')
        check(tick(site)['result']=='idle' and journal(site)==completed,
              'A fast scan sees all three completions and no work remains')


if __name__=='__main__':
    main()
