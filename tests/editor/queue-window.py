"""M03f. More active queues than fit in one scheduler scan and one list page."""
import json
import re
import sys
from urllib.parse import parse_qs, urlsplit

from approval import SEED
from audience import Document, run, submit
from campaigns import screen as campaigns
from fairness import totals
from rehearsal import QUEUE, args, journal
from roundtrip import check, wp_image
from worker import WorkerSite, tick


def seed(site):
    wp_image(site)
    data = run(site, SEED)
    site.now = run(site,'echo json_encode(time()+180);')
    source = data['cases']['first']
    check(run(site,QUEUE+args(*source)+r"""
        echo json_encode($approvals->initialize(...$args));
    """), 'Initialize approval storage')
    ids = []
    # Identical creation timestamps exercise the campaign ID tie-breaker.
    for start in (1,8,15):
        ids.extend(run(site, QUEUE+args(source[0],data['lists']['first'],start)+r"""
            [$template,$list,$start]=$args;
            $draft=$c->find($template);
            $items=[];
            for($i=$start;$i<$start+7;$i++){
                $cid=sprintf('00000000-0000-4000-8000-%012x',$i);
                $sid=wp_generate_uuid4();
                if($c->prepare($cid,(int)$draft['draft_id'],(int)$draft['draft_revision'],
                    $draft['artifact_digest'],$draft['route_intent'])!==true)throw new RuntimeException('prepare');
                $plan=$a->review($cid,[$list]);
                if(is_wp_error($plan)||$plan['counts']['unique']!==1
                    ||is_wp_error($a->capture($cid,[$list],$sid,$plan['digest'])))throw new RuntimeException('capture');
                $intent=['campaign'=>$cid,'snapshot'=>$sid,'digest'=>$plan['digest'],'request_id'=>wp_generate_uuid4(),
                    'local'=>'','zone'=>wp_timezone_string(),'offset'=>'','utc'=>''];
                if(!$approvals->approve($intent,true)||($i===1&&!$queue->initialize($cid))
                    ||$queue->apply($cid,'stage',0,wp_generate_uuid4())!=='ok')throw new RuntimeException('stage');
                $items[]=$cid;
            }
            echo json_encode($items);
        """))
    check(len(ids)==21 and run(site,r'echo json_encode(\YTNews\RehearsalWorker::configure(true,"none"));'),
          'Twenty-one separate approved single-recipient queues share one event')
    return ids


def pages(site, ids):
    def rows(page):
        return re.findall(r'<tr\b[^>]*\bid="yt-news-campaign-([^"]+)"',page.body)

    def links(page):
        return [a['href'] for a in Document(page.body).all('a') if 'href' in a]

    first = campaigns(site)
    older = '&older='+ids[1]
    second = campaigns(site,older)
    newer = '&newer='+ids[0]
    check(rows(first)==ids[:0:-1] and any(older in a for a in links(first)),
          'Twenty newest rows in stable order with a link to older campaigns')
    check(len(rows(second))==6 and rows(second)[0]==ids[0] and not set(rows(first)).intersection(rows(second))
          and any(newer in a for a in links(second)) and rows(campaigns(site,newer))==rows(first),
          'Return from the second page without gaps or duplicates')
    check('>Ready</strong>' in second.body and '1 remaining' in second.body and any('campaign='+ids[0]+'#yt-news-queue' in a for a in links(second)),
          'An older pending campaign still has a direct link to its controls')
    form = Document(second.body).forms['yt-news-rename-campaign-'+ids[0]]
    target = '#yt-news-campaign-'+ids[0]
    check(form.get('older')==ids[1] and any(older in a and a.endswith(target) for a in links(second))
          and submit(site,dict(form,older=ids[2],name='Forged')).status==403,
          'Cancel preserves the page and a changed return cursor fails authentication')
    reply = submit(site,dict(form,name='Oldest queued rehearsal'))
    check(reply.status==303 and parse_qs(urlsplit(reply.location).query).get('older')==[ids[1]]
          and reply.location.endswith(target) and 'Oldest queued rehearsal' in campaigns(site,older).body,
          'Renaming on the second page returns to that row')
    check(all(not rows(campaigns(site,query)) for query in ('&older=wrong','&older[]=1',older+newer)),
          'Invalid and conflicting pagination parameters cannot select rows')


def measured(site):
    r=tick(site,before='$q=$wpdb->num_queries;$start=hrtime(true);',after=r"""
        header('X-Checks: '.json_encode([round((hrtime(true)-$start)/1e6),$wpdb->num_queries-$q,memory_get_peak_usage(true)]));
    """)
    # CLI fixture captures this header only in the disposable WordPress tree.
    print('Worker [ms, queries, peak bytes]',json.loads((site.work/'headers.json').read_text())['headers']['x-checks'][0])
    return r


def main():
    assert __debug__ and len(sys.argv)==2
    with WorkerSite(plugin=sys.argv[1],theme='59') as site:
        ids = seed(site)
        start = journal(site)
        pages(site,ids)
        check(journal(site)==start, 'Navigation and naming leave every queued campaign unchanged')
        first=measured(site)
        seen=[row['campaign_id'] for row in journal(site) if row['action']=='tick']
        check(totals(first)==(20,20,20) and seen==ids[:20], 'First window fills exactly 20 slots')
        second=measured(site)
        events=journal(site)
        check(totals(second)==(1,1,1) and [r['campaign_id'] for r in events if r['action']=='tick']==ids,
              'Next window reaches the last campaign and skips completed work after wrapping')
        check(tick(site)['result']=='scanning' and journal(site)==events,
              'A bounded scan reports an incomplete view without repeating any work')


if __name__=='__main__':
    main()
