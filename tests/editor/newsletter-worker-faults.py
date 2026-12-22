"""Local WP-Cron failure drills. No external mail transport or remote website."""
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path
from runpy import run_path
from tempfile import TemporaryDirectory
import os
import sys
import time

from audience import Document, run
from opt_in_site import OptInSite
from rehearsal import args
from roundtrip import check

HERE=Path(__file__).parent
h=run_path(str(HERE/'newsletter-worker.py'))
rooted=run_path(str(HERE/'subscriber-capacity.py'))['rooted']
change=run_path(str(HERE/'restore-captures.py'))['change']
start,tick,view,events,rows,usage=(h[k] for k in ('start','tick','view','events','rows','usage'))


def interruptions(site):
    data=h['prepared'](site)
    site.now=run(site,'echo json_encode(time());')+600
    initial=rows(site,data)
    current=h['forms'](site,data)[h['START']]
    prevent=r"""
        add_filter('pre_schedule_event',static fn($v,$event)=>$event->hook===
            'yt_news_newsletter_simulation_tick'?false:$v,10,2);
    """
    reply=h['post'](site,current,h['CORE']+prevent)
    check(reply.status==409 and view(site,data)['state']=='idle' and not events(site)
          and rows(site,data)==initial and not usage(site)['hour'],
          'A rejected Cron registration starts no queue and leaves a new opt-in available')
    token=start(site,data)
    site.now+=360+1
    check(view(site,data)['reason']=='late' and not usage(site)['hour'],
          'A delayed schedule warns the operator without advancing a reader')
    assert run(site,args(h['HOOK'],token)+r'echo json_encode(wp_clear_scheduled_hook($args[0],[$args[1]],true)===1);')
    assert view(site,data)['reason']=='missing'
    tick(site,token,fire=False)
    check(view(site,data)['state']=='paused' and not events(site) and rows(site,data)==initial,
          'A direct callback without the recurring event cannot simulate readers')
    token=start(site,data)
    site.now+=60
    tick(site,token,before=r"""
        $id=$wpdb->get_var("SELECT option_value FROM $wpdb->options WHERE option_name='yt_news_contact_page'");
        delete_option('yt_news_contact_page');
        add_action('shutdown',static function() use($id) { update_option('yt_news_contact_page',(int)$id,false); });
    """)
    check(view(site,data)['state']=='paused' and not events(site) and rows(site,data)==initial
          and not usage(site)['hour'], 'Loss of the approved contact setting pauses before recording any attempt')

    token=start(site,data)
    site.now+=60
    flags=site.work/'tmp'
    stop=r"""
        add_filter('query',static function($sql) {
            static $n=0;
            if (trim($sql)==='COMMIT' && ++$n===4) {
                touch(H_ROOT.'/tmp/has-intent');
                $until=hrtime(true)+20000000000;
                while (!is_file(H_ROOT.'/tmp/end-worker')) {
                    if (hrtime(true)>=$until) throw new RuntimeException('fixture wait');
                    usleep(10000);
                }
                exit;
            }
            return $sql;
        });
    """
    # The second reader has an intent. Stop before committing its result.
    with ThreadPoolExecutor(1) as pool:
        active=pool.submit(tick,site,token,before=stop)
        try:
            deadline=time.monotonic()+25
            while not (flags/'has-intent').exists() and not active.done() and time.monotonic()<deadline:
                time.sleep(.02)
            if active.done():
                active.result()
            assert (flags/'has-intent').exists(),view(site,data)
            tick(site,token,fire=False)
            progress=h['call'](site,data,'status')
            check(progress['simulated']==progress['uncertain']==1 and progress['held']==20
                  and usage(site)['hour']==2,
                  'An overlapping callback cannot take over an active batch or reserve another attempt')
        finally:
            (flags/'end-worker').touch()
            active.result()
    frozen=rows(site,data)
    assert all(frozen[i]==initial[i] for i in range(3,23))
    site.now+=60
    tick(site,token)
    blocked=view(site,data)
    check(blocked['state']=='paused' and blocked['reason']=='interrupted' and not events(site)
          and rows(site,data)==frozen and usage(site)['hour']==2,
          'The next tick after process exit disarms the schedule and leaves the unresolved attempt intact')
    check(h['START'] not in h['forms'](site,data) and not run(site,args(data['campaign'],data['digest'],
          progress['revision'],blocked['generation'])+r'echo json_encode(\YTNews\NewsletterWorker::start(...$args));')
          and not events(site), 'An unresolved reader requires recovery before any new start')


def lifecycle(site):
    data=h['prepared'](site)
    site.now=run(site,'echo json_encode(time());')+600
    before=rows(site,data)
    token=start(site,data)
    check(change(site,True) and not events(site) and change(site,False)
          and view(site,data)['state']=='paused','A restore hold and its release leave the schedule disarmed')
    site.now+=60
    tick(site,token,fire=False)
    assert rows(site,data)==before and not events(site)
    token=start(site,data)
    page=site.request('admin',h['URL'],early=h['CORE'],after=h['SERVICE']+r'(new \YTNews\CampaignAdmin($c))->screen();')
    fields=Document(page.body).forms['yt-news-pause-saved-simulation']
    assert h['post'](site,fields|{'generation':'0'*64}).status==403
    reply=h['post'](site,fields)
    check(reply.status==303 and h['URL'] in reply.location and not events(site)
          and view(site,data)['state']=='paused' and rows(site,data)==before,
          'The Saved mailings list can pause the visible run without opening its newsletter')
    token=start(site,data)
    assert h['post'](site,fields).status==409 and events(site)
    assert run(site,r"""
        do_action('deactivate_yt-news/yt-news.php',false);
        echo json_encode(true);
    """)
    site.now+=60
    tick(site,token,fire=False)
    check(not events(site) and view(site,data)['state']=='paused' and rows(site,data)==before
          and usage(site)['hour']==0,'Deactivation revokes automatic work without deleting the prepared queue')
    token=start(site,data)
    assert run(site,r"""
        $other=new wpdb(DB_USER,DB_PASSWORD,DB_NAME,DB_HOST);
        $lock='ytnews_worker_'.substr(hash('sha256',DB_NAME.':'.$wpdb->prefix),0,44);
        if ((int)$other->get_var($other->prepare('SELECT GET_LOCK(%s,0)',$lock))!==1) throw new RuntimeException('lock');
        do_action('deactivate_yt-news/yt-news.php',false);
        echo json_encode((int)$other->get_var($other->prepare('SELECT RELEASE_LOCK(%s)',$lock))===1);
    """)
    site.now+=60
    tick(site,token,fire=False)
    check(not events(site) and view(site,data)['state']=='idle' and rows(site,data)==before
          and not usage(site)['hour'],'Deactivation also revokes the run when another connection holds the worker lock')
    token=start(site,data)
    site.now+=60
    assert run(site,r"""
        echo json_encode($wpdb->update($wpdb->options,['option_value'=>'bad'],
            ['option_name'=>'yt_news_newsletter_worker_v1'])===1);
    """)
    tick(site,token)
    check(view(site,data)['state']=='blocked' and rows(site,data)==before and usage(site)['hour']==0
          and not h['batch'](site,data,h['call'](site,data,'status'))[0],
          'A damaged authorization cannot run or silently return the active queue to manual operation')


if __name__=='__main__':
    if not __debug__ or len(sys.argv)!=2 or os.getenv('YT_NEWS_DISPOSABLE')!='yes':
        raise SystemExit('YT_NEWS_DISPOSABLE=yes python3 tests/editor/newsletter-worker-faults.py CANDIDATE.zip')
    for case in (interruptions,lifecycle):
        config=OptInSite(plugin=sys.argv[1])
        with TemporaryDirectory(dir=config.work.parent) as folder, rooted(config,folder) as site:
            case(site)
