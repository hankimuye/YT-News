"""Continue a real Alpha 99 simulation on disposable WordPress without inventing prior attempts."""
import os
from pathlib import Path
from runpy import run_path
import sys

from audience import VERSION, run
from opt_in_site import OptInSite
from rehearsal import args
from roundtrip import check, replace_existing

simulation=run_path(str(Path(__file__).with_name('newsletter-batch.py')))
approval,fixture=simulation['approval'],simulation['fixture']
call,batch=simulation['call'],simulation['batch']


def selection(site):
    # Keep one page of the isolated bulk fixture and qualify exactly 22 readers.
    # Both versions use their unmodified 20-reader batch size.
    bulk=fixture['BULK']
    for old,new in [
        ('$start<=5000;', '$start<=250;'),
        ('$members!==50000', '$members!==2500'),
        ('if ($i!==1 && $i%5!==0) continue;', 'if ($i>22) continue;'),
        ('$cid,$lists,$identity(1)', '$cid,$lists,$identity(22)'),
    ]:
        assert bulk.count(old)==1
        bulk=bulk.replace(old,new)
    _,lists,last=run(site,bulk)
    assert run(site,r"""
        $page=wp_insert_post(['post_type'=>'page','post_status'=>'publish','post_title'=>'Contact',
            'post_content'=>'Get help with subscriptions.']);
        update_option(\YTNews\VisitorContact::OPTION,$page,false);
        echo json_encode(\YTNews\VisitorContact::status()==='ready');
    """)
    campaign,_=approval['mailing'](site)
    return {'campaign':campaign,'lists':lists,'selection':approval['save'](site,campaign,lists,expected=22)},last


def rows(site,data):
    raw=run(site,args(data['campaign'])+r"""
        $rows=$wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE campaign_id=%s ORDER BY ordinal',
            $wpdb->prefix.'yt_news_newsletter_queue',$args[0]),ARRAY_A);
        if (!is_array($rows) || $wpdb->last_error!=='') throw new RuntimeException('fixture queue');
        echo json_encode($rows);
    """)
    return {int(row['ordinal']):row for row in raw}


def exercise(site,candidate):
    assert site.request(after=VERSION).body=='0.1.0-alpha.99'
    data,last=selection(site)
    simulation['prepare'](site,data)
    hooks=fixture['cron_hooks'](site)
    site.now=run(site,'echo json_encode(time());')+1
    initial=call(site,data,'status')
    ok,partial,_=batch(site,data,initial)
    original=rows(site,data)
    prior=approval['approvals'](site)
    check(ok and partial['simulated']==20 and partial['held']==2 and set(original)==set(range(23))
          and all(original[i]['state']=='simulated' for i in range(1,21)),
          'Alpha 99 completes its first 20 readers and leaves two waiting in the same queue')

    replace_existing(site,candidate)
    assert site.request(after=VERSION).body=='0.1.0-alpha.104'
    current=call(site,data,'status')
    check(all(current[key]==partial[key] for key in ('held','simulated','skipped','count','checked_at'))
          and not any(current.get(key,0) for key in ('attempted','closed','uncertain'))
          and rows(site,data)==original and approval['approvals'](site)==prior,
          'Alpha 100 reads the approval and partial queue without writing retroactive attempts')
    check(batch(site,data,initial)[:2]==[False,current] and rows(site,data)==original,
          'The original first-batch form cannot restart historical simulations after upgrade')

    # Recheck, then withdraw the final reader while the second batch form is open.
    site.now+=60
    assert call(site,data,'check')
    waiting=call(site,data,'status')
    refreshed=rows(site,data)
    check(waiting['held']==2 and waiting['simulated']==20 and not waiting.get('attempted',0)
          and set(refreshed)==set(original) and all(refreshed[i]==original[i] for i in range(1,21)),
          'A later consent check preserves all 20 original reader seals and timestamps')
    assert run(site,args(last)+r"""echo json_encode($s->suppress($args[0])===true);""")
    site.now+=1
    ok,done,_=batch(site,data,waiting)
    final=rows(site,data)
    check(ok and done['count']==22 and done['held']==0 and done['simulated']==21
          and done['skipped']==done['attempted']==1 and not done.get('uncertain',0) and not done.get('closed',0)
          and set(final)==set(original)|{1021,2021} and final[21]['state']=='simulated'
          and final[22]['state']=='skipped' and all(final[i]==original[i] for i in range(1,21)),
          'Only reader 21 receives a new attempt and result while the late withdrawal is skipped')
    check(all(batch(site,data,report)[:2]==[False,done] for report in (partial,waiting,done))
          and rows(site,data)==final and approval['approvals'](site)==prior and fixture['cron_hooks'](site)==hooks,
          'Legacy, stale and current forms cannot reactivate the completed queue or schedule work')


if __name__=='__main__':
    if not __debug__ or len(sys.argv)!=3 or os.getenv('YT_NEWS_DISPOSABLE')!='yes':
        raise SystemExit('YT_NEWS_DISPOSABLE=yes python3 tests/editor/newsletter-attempts-upgrade.py CANDIDATE.zip ALPHA99.zip')
    with OptInSite(plugin=sys.argv[2]) as site:
        exercise(site,sys.argv[1])
