"""M03f. More active queues than fit in one scheduler scan and one list page."""
import json
import re
import sys
from urllib.parse import parse_qs, urlencode, urlsplit

from approval import SEED
from audience import Document, run, screen, submit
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
    return ids, data


def links(page):
    return [a['href'] for a in Document(page.body).all('a') if 'href' in a]


def destination(url, fragment='', **fields):
    target = urlsplit(url)
    expected = {'page':['yt-news-campaigns'], **{k:[v] for k,v in fields.items()}}
    return (target.path.endswith('/wp-admin/admin.php') and target.fragment==fragment
            and parse_qs(target.query,keep_blank_values=True)==expected)


def back(page, cid, **cursor):
    return any(destination(a,'yt-news-campaign-'+cid,**cursor) for a in links(page))


def pages(site, ids):
    def rows(page):
        return re.findall(r'<tr\b[^>]*\bid="yt-news-campaign-([^"]+)"',page.body)

    first = campaigns(site)
    older = '&older='+ids[1]
    second = campaigns(site,older)
    newer = '&newer='+ids[0]
    check(rows(first)==ids[:0:-1] and any(older in a for a in links(first)),
          'Twenty newest rows in stable order with a link to older campaigns')
    check(len(rows(second))==6 and rows(second)[0]==ids[0] and not set(rows(first)).intersection(rows(second))
          and any(newer in a for a in links(second)) and rows(campaigns(site,newer))==rows(first),
          'Return from the second page without gaps or duplicates')
    cid, anchor = ids[:2]
    check('>Ready</strong>' in second.body and '1 remaining' in second.body
          and all(any(destination(a,fragment,campaign=cid,older=anchor) for a in links(second))
                  for fragment in ('','yt-news-queue')),
          'Review and queue shortcuts include the older page position')
    returning = campaigns(site,newer)
    check(any(destination(a,campaign=anchor,newer=cid) for a in links(returning))
          and back(screen(site,anchor,newer),anchor,newer=cid),
          'The newer direction also returns to the selected campaign row')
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

    detail = screen(site,cid,older)
    controls = Document(detail.body).forms
    name = controls['yt-news-rename-campaign-'+cid]
    check(back(detail,cid,older=anchor) and name.get('older')==anchor
          and any(destination(a,campaign=cid,older=anchor) for a in links(detail))
          and any(destination(a,'yt-news-queue',campaign=cid,older=anchor) for a in links(detail)),
          'Detail keeps the campaign row, rename cancellation and queue refresh destinations')
    check(submit(site,dict(name,older=ids[2],name='Forged detail')).status==403
          and submit(site,dict(controls['yt-news-queue-pause'],older=ids[2])).status==403
          and submit(site,dict(controls['yt-news-worker-disable'],older=ids[2])).status==403,
          'Detail, queue and site settings reject a changed return position')
    reply = submit(site,dict(name,name='Renamed on the detail screen'))
    check(reply.status==303 and destination(reply.location,campaign=cid,renamed=cid,older=anchor)
          and 'Renamed on the detail screen' in campaigns(site,older).body,
          'Saving a detail name preserves the return page')
    check(not Document(screen(site,cid,older+newer).body).forms,
          'Conflicting navigation parameters cannot open detail actions')


def review_and_queue(site, ids, data):
    # Use an unapproved draft from the original fixture after the worker checks.
    cid = data['cases']['first'][0]
    anchor = ids[1]
    older = '&older='+anchor
    old = journal(site)
    picker = Document(screen(site,cid,older).body)
    review = picker.forms['yt-news-review-audience']
    # Browser submissions include the clicked button. Choose the rehearsal explicitly.
    button, = [b for b in picker.all('button') if b.get('name')=='audience_review']
    review[button['name']] = button['value']
    check(review.get('older')==anchor and review.get('campaign')==cid,
          'Audience selection preserves the original page')
    review['lists[]'] = str(data['lists']['first'])
    review.pop('page')
    capture = Document(campaigns(site,'&'+urlencode(review)).body).forms['yt-news-capture-audience']
    sid = capture['request_id']
    check(capture.get('older')==anchor and submit(site,dict(capture,older=ids[2])).status==403,
          'A forged return position cannot save an audience')
    reply = submit(site,capture)
    check(reply.status==303 and destination(reply.location,campaign=cid,snapshot=sid,older=anchor),
          'Saving an audience reopens its campaign and list position')
    audience = screen(site,cid,older+'&snapshot='+sid)
    timing = Document(audience.body).forms['yt-news-approval-time']
    check(back(audience,cid,older=anchor) and timing.get('older')==anchor
          and any(destination(a,campaign=cid,older=anchor) for a in links(audience)),
          'Reviewed audience, list selection and approval timing preserve navigation')
    timing.pop('page')
    approval = Document(campaigns(site,'&'+urlencode(timing)).body).forms['yt-news-approve-rehearsal']
    approval['ack'] = 'yes'
    check(approval.get('older')==anchor and submit(site,dict(approval,older=ids[2])).status==403,
          'A changed return position cannot authorize the rehearsal')
    reply = submit(site,approval)
    check(reply.status==303 and destination(reply.location,campaign=cid,snapshot=sid,older=anchor)
          and journal(site)==old, 'Approval keeps the page and creates no queue event')
    approved = screen(site,cid,older)
    stage = Document(approved.body).forms['yt-news-queue-stage']
    reply = submit(site,stage)
    check(stage.get('older')==anchor and reply.status==303
          and destination(reply.location,'yt-news-queue',campaign=cid,older=anchor)
          and any(destination(a,campaign=cid,snapshot=sid,older=anchor) for a in links(approved)),
          'A signed queue action and the reviewed audience retain the same page')
    events = journal(site)
    check(len(events)==len(old)+1 and sum(row['campaign_id']==cid and row['action']=='stage' for row in events)==1
          and back(screen(site,cid,older),cid,older=anchor) and 'yt-news-campaign-'+cid in campaigns(site,older).body,
          'Back after queuing returns to the right row with exactly one staged event')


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
        ids, data = seed(site)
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
        review_and_queue(site,ids,data)


if __name__=='__main__':
    main()
