"""Simulate bounded batches on a disposable WordPress site. No external message transport."""
import json
import os
from pathlib import Path
from runpy import run_path
import sys

from audience import AUDIENCE, VERSION, run
from opt_in_site import OptInSite
from rehearsal import args
from roundtrip import check, replace_existing
from worker import utc

queue = run_path(str(Path(__file__).with_name('newsletter-queue.py')))
messages, approval, fixture = queue['messages'], queue['approval'], queue['fixture']
call, entries = queue['call'], queue['entries']
CORE = messages['CORE']


def batch(site,data,report,early=CORE,before=''):
    params = args(data['campaign'],data['digest'],report['revision'])
    php = AUDIENCE+messages['SERVICE']+params+before+r"""
        $queue=$service->queue();
        $start=hrtime(true);
        $queries=$wpdb->num_queries;
        $result=$queue->simulate(...$args);
        $stats=[round((hrtime(true)-$start)/1e6),$wpdb->num_queries-$queries,memory_get_peak_usage(true)];
        echo json_encode([$result,$queue->status($args[0]),$stats],JSON_THROW_ON_ERROR);
    """
    reply=site.request('admin',early=early,after=php)
    assert reply.status==200 and not reply.location and not reply.stderr
    assert (site.work/'approval-trial.json').read_text()=='[]'
    return reply.json


def prepare(site,data):
    queue['approve'](site,data)
    assert call(site,data,'initialize') and call(site,data,'prepare')


def exercise(site):
    data=approval['setup'](site)
    prepare(site,data)
    initial=call(site,data,'status')
    before=entries(site,data)
    broken=CORE+r"""
        add_filter('admin_url',static fn($url)=>str_contains($url,'action=yt_news_unsubscribe')
            ? 'https://other.example.org/wp-admin/admin-post.php?action=yt_news_unsubscribe' : $url);
    """
    check(batch(site,data,initial,broken)[:2]==[False,initial] and entries(site,data)==before,
          'An invalid unsubscribe endpoint blocks the batch without consuming the entry')

    # The disposable harness replaces only the plugin clock and only for this PHP request.
    site.now=None
    clock=r"""
        namespace YTNews {
            function hrtime(bool $numeric=false) {
                if ($numeric && !empty($GLOBALS['fixture_overrun'])) return \hrtime(true)+21000000000;
                return \hrtime($numeric);
            }
        }
        namespace {
    """ + CORE + '}'
    timeout=r"""
        add_filter('query',static function ($sql) {
            if (str_starts_with($sql,'UPDATE') && str_contains($sql,'yt_news_newsletter_queue')) {
                touch(H_ROOT.'/tmp/overrun');
                $GLOBALS['fixture_overrun']=true;
            }
            return $sql;
        });
    """
    check(batch(site,data,initial,clock,timeout)[:2]==[False,initial] and (site.work/'tmp'/'overrun').exists()
          and entries(site,data)==before,
          'Exceeding the time budget before committing the first intent rolls it back')

    # Between loading the approval and taking the transaction locks, a list is withdrawn.
    late=args(data['first']['id'],data['first']['list']).replace('$args','$member')+r"""
        add_filter('query',static function($sql) use ($wpdb,$member) {
            static $seen=false;
            if (!$seen && trim($sql)==='START TRANSACTION') {
                $seen=true;
                $where=['subscriber_id'=>$member[0],'list_id'=>$member[1]];
                if ($wpdb->update($wpdb->prefix.'yt_news_memberships',['status'=>'removed'],$where)!==1)
                    throw new RuntimeException('fixture membership');
            }
            return $sql;
        });
    """
    ok,done,_=batch(site,data,initial,before=late)
    row=entries(site,data)[1]
    check(ok and done['simulated']==1 and done['held']==0 and row['state']=='simulated'
          and int(row['scope_mask'])==2 and int(before[1]['scope_mask'])==3,
          'A last-minute removal leaves only the other original grant in the simulated outcome')
    # A previous well-formed reader row is still inconsistent with the new manifest.
    assert run(site,args(data['campaign'],before[1])+r"""
        $r=$args[1];
        echo json_encode($wpdb->update($wpdb->prefix.'yt_news_newsletter_queue',
            ['scope_mask'=>$r['scope_mask'],'state'=>$r['state'],'checked_at'=>$r['checked_at'],'seal'=>$r['seal']],
            ['campaign_id'=>$args[0],'ordinal'=>1])===1);
    """)
    check(call(site,data,'status') is False and batch(site,data,initial)[:2]==[False,False],
          'A formerly valid waiting entry cannot replace the signed completed outcome')


def upgrade(site,candidate):
    assert site.request(after=VERSION).body=='0.1.0-alpha.98'
    data=approval['setup'](site)
    data['tokens'].append(fixture['confirm'](site,data['fresh']))
    data['selection']=approval['save'](site,data['campaign'],data['lists'],expected=2)
    prepare(site,data)
    fixture['unsubscribe'](site,data['tokens'][2],'all')
    assert call(site,data,'check')
    before=messages['state'](site)
    old=entries(site,data)
    replace_existing(site,candidate)
    assert site.request(after=VERSION).body=='0.1.0-alpha.111'
    initial=call(site,data,'status')
    check((initial['held'],initial['simulated'],initial['skipped'])==(1,0,1)
          and messages['state'](site)==before and old==entries(site,data),
          'An Alpha 98 queue opens with its original held and skipped rows, without a migration')
    site.now+=60
    ok,done,_=batch(site,data,initial)
    after=entries(site,data)
    check(ok and done['count']==2 and done['simulated']==done['skipped']==1 and not done['held']
          and all(r==after[i] for i,r in enumerate(old) if r['state']=='skipped')
          and done['checked_at']==utc(site.now),
          'Only the remaining reader is processed and the previous skip stays intact')
    fixture['unsubscribe'](site,data['tokens'][0],'all')
    site.now+=60
    assert call(site,data,'check')
    latest=call(site,data,'status')
    check(latest['held']==0 and latest['simulated']==latest['skipped']==1
          and all(r==entries(site,data)[i] for i,r in enumerate(after) if r['state']=='simulated')
          and not batch(site,data,latest)[0] and fixture['cron_hooks'](site)==before[0][1],
          'Later withdrawals do not rewrite simulation history or allow another batch')


def capacity(site):
    lists,last=approval['overlap_fixture'](site)
    campaign,_=approval['mailing'](site)
    data={'campaign':campaign,'selection':approval['save'](site,campaign,lists,expected=1000)}
    prepare(site,data)
    hooks=fixture['cron_hooks'](site)
    site.now=run(site,'echo json_encode(time());')
    def suppress(number):
        ident=f'20000000-0000-4000-8000-{number:012x}'
        assert run(site,args(ident)+r"""echo json_encode($s->suppress($args[0])===true);""")
    # Scattered holes before the simulation, and a suppression while the form is open.
    for number in (2,18,24):
        suppress(number)
    assert call(site,data,'check')
    initial=report=call(site,data,'status')
    original=entries(site,data)
    assert report['held']==997 and report['skipped']==3
    suppress(21)
    metrics=[]
    for step in range(50):
        # One simulated minute between manual batches. No sleeping or change
        # to WordPress, the database clock or the plugin under test.
        site.now+=60
        if step==49:
            assert last=='20000000-0000-4000-8000-0000000003e8'
            suppress(1000)
        ok,now,stats=batch(site,data,report)
        metrics.append(stats)
        assert ok and now['revision']!=report['revision'] and now['checked_at']==utc(site.now), (step+1,stats)
        assert report['held']-now['held']==min(20,report['held']) and sum(
            now[key] for key in ('held','simulated','skipped'))==1000
        if step==0:
            after=entries(site,data)
            touched=[i for i in range(1,1001) if original[i]!=after[i]]
            check(touched==[i for i in range(1,23) if i not in (2,18)]
                  and now['held']==977 and now['simulated']==19 and now['skipped']==4
                  and after[21]['state']=='skipped',
                  'The first batch processes exactly 20 waiting positions across gaps and skips a late suppression')
            check(batch(site,data,initial)[:2]==[False,now] and entries(site,data)==after,
                  'Replaying a submitted batch cannot start the following 20 readers')
        if step==1:
            check(not call(site,data,'prepare') and call(site,data,'status')==now,
                  'Repeating stale preparation cannot reset a partly simulated queue')
        report=now
    results=entries(site,data)
    check(report['held']==0 and report['simulated']==995 and report['skipped']==5
          and [int(r['ordinal']) for r in results if r['state']=='skipped']==[2,18,21,24,1000]
          and all(r['state']=='simulated' and int(r['scope_mask'])==1023 for r in results[1:1001] if r['state']!='skipped')
          and report['attempted']==995 and report['closed']==report['uncertain']==0
          and len(results)==2991 and [int(r['ordinal']) for r in results[1001:]]==[
              offset+i for offset in (1000,2000) for i in range(1,1001) if i not in (2,18,21,24,1000)]
          and all(r['state']=='intent' for r in results[1001:1996])
          and all(r['state']=='recorded' for r in results[1996:])
          and after[1]==results[1] and fixture['cron_hooks'](site)==hooks,
          '50 batches complete 997 waiting entries with a partial last batch and no duplicate, schedule or mail')
    check(batch(site,data,report)[:2]==[False,report] and entries(site,data)==results,
          'The completed 1,000-reader queue cannot start a 51st batch')
    print('Maximum batch [ms, queries, peak PHP bytes]', [max(group) for group in zip(*metrics)])
    print('Sum of 50 batch calls [ms, queries]', [sum(group) for group in list(zip(*metrics))[:2]])
    print('Per-batch database queries', [m[1] for m in metrics])


if __name__=='__main__':
    if not __debug__ or len(sys.argv) not in (2,3) or os.getenv('YT_NEWS_DISPOSABLE')!='yes':
        raise SystemExit('python3 tests/editor/newsletter-batch.py CANDIDATE.zip [ALPHA98.zip | --full-overlap]')
    if len(sys.argv)==2:
        with OptInSite(plugin=sys.argv[1]) as site:
            exercise(site)
    elif sys.argv[2]=='--full-overlap':
        with OptInSite(plugin=sys.argv[1]) as site:
            capacity(site)
    else:
        with OptInSite(plugin=sys.argv[2]) as site:
            upgrade(site,sys.argv[1])
