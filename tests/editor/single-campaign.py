"""One thousand eligible recipients across three thousand and two memberships."""
import hashlib
import json
import sys
import time

from approval import APPROVE, page, saved
from audience import Document, VERSION, review, rows, run, screen, submit
from rehearsal import apply, args, forms, journal, status
from roundtrip import check, replace_existing
from worker import WorkerSite, settings, tick
from workload import groups, measured, seed, stage


def upgrade(site, candidate):
    check(site.request('admin',after=VERSION).body=='0.1.0-alpha.60', 'Start on alpha.60')
    cid = seed(site)
    records = [g for start in (12,14,16,18,20) for g in groups(site,cid,[start,start+1])]
    lists = [g['lists'][0] for g in records]
    old = records[0]['cid']
    stage(site,records[0],initialize=True)
    check(apply(site,old,'pause',1)=='ok' and status(site,old)['pending']==100,
          'Keep an existing 100-person queue paused')
    check(run(site,args(cid,lists)+r"""
        $review=$a->review(...$args);
        echo json_encode(is_wp_error($review)&&$review->get_error_code()==='audience_limit');
    """), 'The same ten lists exceed the previous maximum')
    before = journal(site), saved(site), rows(site), status(site,old)
    replace_existing(site,candidate)
    check(site.request('admin',after=VERSION).body=='0.1.0-alpha.101'
          and (journal(site),saved(site),rows(site),status(site,old))==before,
          'In-place upgrade preserves every event, approval, snapshot and paused count')
    return cid,lists,old,before[0]


def overlap(site, lists):
    # Keep workload.groups' original memberships. All recipients also belong
    # to the first two lists, so one list alone has 1,002 selected memberships.
    check(run(site,args(lists)+r"""
        if(getenv('YT_NEWS_DISPOSABLE')!=='yes'||DB_NAME!=='yt_news'||DB_HOST!=='127.0.0.1:35078'
            ||!preg_match('/^ytcore_[a-f0-9]{12}_$/D',$wpdb->prefix))throw new RuntimeException('fixture only');
        $lists=$args[0];
        $prefix=$wpdb->prefix.'yt_news_';
        $now=gmdate('Y-m-d H:i:s');
        $earlier=gmdate('Y-m-d H:i:s',time()-3600);
        foreach($lists as $i=>$source){
            $members=$legacy=[];
            for($n=1;$n<=100;$n++){
                $id=sprintf('20000000-0000-4000-8000-%012x',($i+12)*1000+$n);
                foreach(array_slice(array_diff($lists,[$source]),0,2) as $list){
                    $members[]=$wpdb->prepare("(%s,%d,'pending',%s,%s)",$id,$list,$now,$now);
                    $legacy[]=$wpdb->prepare("(%s,%d,1,'controller_record',%s,%s,%s,1)",$id,$list,
                        "TEST-OVERLAP-$source-$n-$list",$earlier,$now);
                }
            }
            if($wpdb->query("INSERT INTO {$prefix}memberships (subscriber_id,list_id,status,created_at,updated_at)
                 VALUES ".implode(',',$members))!==200
                ||$wpdb->query("INSERT INTO {$prefix}legacy_fixture
                 (subscriber_id,list_id,version,source,evidence_ref,verified_at,reviewed_at,reviewer_id)
                 VALUES ".implode(',',$legacy))!==200)throw new RuntimeException('overlap');
        }
        if($wpdb->query("INSERT INTO {$prefix}local_consent
            (subscriber_id,list_id,version,kind,state,source,generation,ref_id,actor_id,digest,created_at,expires_at)
            SELECT subscriber_id,list_id,version,'legacy_grant','reviewed','fixture',0,id,reviewer_id,'',reviewed_at,NULL
            FROM {$prefix}legacy_fixture WHERE evidence_ref LIKE 'TEST-OVERLAP-%'")!==2000)
            throw new RuntimeException('extra grants');
        foreach(['unconfirmed','suppressed'] as $label){
            $mail=$label.'-only@example.invalid';
            if($s->create($mail)!==true)throw new RuntimeException('extra identity');
            $id=$wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE email=%s',$prefix.'subscribers',$mail));
            if($s->membership($id,$lists[0],false)!==true)throw new RuntimeException('extra membership');
            if($label==='suppressed'&&(is_wp_error($local->admit_legacy(
                $id,$lists[0],1,'controller_record','TEST-SUPPRESSED',$earlier,true
            ))||$s->suppress($id)!==true))throw new RuntimeException('suppression');
        }
        echo json_encode(true);
    """), 'Add 2,000 overlapping grants, one unconfirmed membership and one suppressed subscriber')


def timed_submit(site, form, label):
    start = time.monotonic()
    response = submit(site,form)
    print(label,'request time (ms)',round(1000*(time.monotonic()-start)))
    check(response.status==303,label+' succeeds via its signed control')


def prepare(site, cid, lists):
    check('Each eligible subscriber counts once toward the limit of 1,000 recipients.' in screen(site,cid).body,
          'The audience picker explains how overlapping lists count')
    separate = run(site,args(cid,lists[:2])+r"""
        [$cid,$lists]=$args;
        $out=[];
        foreach($lists as $list){
            $review=$a->review($cid,[$list]);
            if(is_wp_error($review))throw new RuntimeException('single list '.$review->get_error_code());
            $out[]=$review['counts'];
        }
        echo json_encode($out);
    """)
    check(separate==[dict(selected=1000+n,eligible_scopes=1000,unique=1000,duplicates=0,excluded=n) for n in (2,0)],
          'Both a 1,002-member list with two exclusions and an exact 1,000-member list qualify')
    capture = review(site,cid,lists)
    sid = capture['request_id']
    timed_submit(site,capture,'Save the full audience')
    record = next(row for row in rows(site) if row['id']==sid)
    raw = record['payload'].encode()
    snapshot = json.loads(raw)
    people = [person['id'] for person in snapshot['recipients']]
    expected = [f'20000000-0000-4000-8000-{group*1000+n:012x}' for group in range(12,22) for n in range(1,101)]
    check(people==expected and snapshot['counts']==dict(selected=3002,eligible_scopes=3000,unique=1000,duplicates=2000,excluded=2)
          and 524288<len(raw)<=2097152 and b'@' not in raw
          and hashlib.sha256(raw).hexdigest()==capture['digest']==record['digest'],
          '3,002 selected memberships produce 1,000 exact ordered identities and no mailboxes')
    check(all([o['list'] for o in person['origins']]==[lists[0],lists[1],lists[max(2,i//100)]]
              for i,person in enumerate(snapshot['recipients'])),
          'Every recipient retains all three distinct qualifying lists in the saved plan')
    print('Snapshot bytes',len(raw))
    result = page(site,(cid,sid),local='')
    approval = Document(result.body).forms[APPROVE]
    check('per hour maximum) — 50.' in result.body and 'person-12-1@example.invalid' not in result.body
          and approval['digest']==record['digest'], 'Review estimates 50 batches with the saved digest')
    timed_submit(site,dict(approval,ack='yes'),'Approve the rehearsal')
    form = forms(site,cid)['stage']
    timed_submit(site,form,'Queue 1,000 positions')
    first = journal(site)
    check(submit(site,form).status==303 and journal(site)==first and status(site,cid)['pending']==1000,
          'A repeated stage action cannot create extra positions')
    return sid,people


def resume(site,cid,lists,sid):
    timed_submit(site,forms(site,cid)['pause'],'Pause before the first batch')
    before = rows(site)
    digest = next(row['digest'] for row in before if row['id']==sid)
    check(run(site,args(cid,lists,digest)+r"""
        [$cid,$lists,$digest]=$args;
        $mail='late-single@example.invalid';
        if($s->create($mail)!==true)throw new RuntimeException('late subscriber');
        $id=$wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE email=%s',$wpdb->prefix.'yt_news_subscribers',$mail));
        if($s->membership($id,$lists[0],false)!==true||is_wp_error($local->admit_legacy(
            $id,$lists[0],1,'controller_record','TEST-LATE-SINGLE',gmdate('Y-m-d H:i:s',time()-3600),true
        )))throw new RuntimeException('late grant');
        $plan=$a->review($cid,$lists);
        $new=$a->capture($cid,$lists,wp_generate_uuid4(),$digest);
        echo json_encode(is_wp_error($plan)&&$plan->get_error_code()==='audience_limit'
            &&is_wp_error($new)&&$new->get_error_code()==='audience_limit');
    """), 'A 1,001st eligible recipient blocks both review and a new capture with the previously valid digest')
    result = screen(site,cid,'&audience_review=1'+''.join('&lists%5B%5D='+str(key) for key in lists))
    check('no more than 1,000 unique eligible recipients' in result.body
          and 'yt-news-capture-audience' not in Document(result.body).forms and rows(site)==before,
          'An oversize selection has no partial save option')
    timed_submit(site,forms(site,cid)['resume'],'Resume the original 1,000 positions')
    events = [r for r in journal(site) if r['campaign_id']==cid]
    sizes = [len(e['payload'].encode()) for e in events]
    check([e['action'] for e in events]==['stage','pause','resume'] and max(sizes)<=1024
          and status(site,cid)['pending']==1000, 'Stage and resume fit the existing event limit')
    print('Stage, pause and resume bytes',sizes)
    timed_submit(site,settings(site,cid)['enable'],'Enable automatic rehearsals')


def finish(site,cid,old,prior):
    metrics = []
    for window in range(1,51):
        report,cost = measured(site)
        assert report['result']=='processed' and report['campaigns']==1 and report['attempts']==report['positions']==20
        assert cost[0]<20000
        metrics.append(cost)
        if window==1:
            before = journal(site)
            check(tick(site,0)==report and journal(site)==before, 'Two invocations cannot claim the same minute')
        if window%10==0:
            progress = status(site,cid)
            check(progress['pending']==1000-20*window and progress['attempts']==progress['simulated']==20*window,
                  str(window)+' batches reconcile against the original thousand')
    events = journal(site)
    rows = [r for r in events if r['campaign_id']==cid]
    check(len(rows)==53 and [int(r['generation']) for r in rows]==list(range(1,54))
          and len({r['request_id'] for r in rows})==53
          and all(r['action']=='tick' and r['units']=='20' and json.loads(r['payload'])['mask']=='1'*20 for r in rows[3:]),
          'Fifty distinct 20-position charges follow the three control events')
    check([r for r in events if r['campaign_id']==old]==prior and status(site,old)['state']=='paused'
          and status(site,cid)['state']=='complete' and tick(site)['result']=='idle' and journal(site)==events,
          'The older queue stays paused and no completed work can repeat')
    print('Worker [total ms, max ms, total queries, max queries, peak PHP bytes]',
          [sum(x[0] for x in metrics),max(x[0] for x in metrics),sum(x[1] for x in metrics),
           max(x[1] for x in metrics),max(x[2] for x in metrics)])


def privacy(site,cid,sid,people):
    before = journal(site)
    check(run(site,args(people[-1],people[0])+r"""
        [$id,$other]=$args;
        $export=$s->privacy_export($id);
        echo json_encode(!is_wp_error($export)&&count($export['audience_rehearsals'])===2
            &&array_sum(array_map('count',array_column($export['audience_rehearsals'],'origins')))===4
            &&!str_contains(json_encode($export),$other));
    """), 'The final person can export both original and combined scopes privately')
    check(run(site,args(people[-1])+r"""
        $id=$args[0];$privacy=new \YTNews\PrivacyRequests($wpdb,$s);
        if($privacy->initialize()!==true||!\YTNews\AuditTrail::initialize($wpdb)||$s->initialize_markers()!==true
            ||$s->suppress($id)!==true||is_wp_error($privacy->action('create_erase',$id)))throw new RuntimeException('erase setup');
        $rid=$privacy->inspect($id)['rows'][0]['id'];
        echo json_encode(!is_wp_error($privacy->action('verify_erase',$id,$rid,true))
            &&!is_wp_error($s->erase_synthetic($id,$rid,true)));
    """), 'A verified erasure succeeds on the large snapshot')
    all_rows = rows(site)
    redacted = next(row for row in all_rows if row['id']==sid)
    plan = json.loads(redacted['payload'])
    check(people[-1] not in json.dumps(all_rows) and plan['mode']=='fixture-redacted'
          and plan['counts']==dict(selected=2999,eligible_scopes=2997,unique=999,duplicates=1998,excluded=2)
          and [p['id'] for p in plan['recipients']]==people[:-1]
          and hashlib.sha256(redacted['payload'].encode()).hexdigest()==redacted['digest']
          and not status(site,cid)['available'] and journal(site)==before,
          'Retire the approval, preserve 999 unrelated identities and leave the ledger intact')


def main():
    if not __debug__ or len(sys.argv)!=3:
        raise SystemExit('python3 tests/editor/single-campaign.py CANDIDATE.zip ALPHA60.zip')
    with WorkerSite(plugin=sys.argv[2],theme='59') as site:
        cid,lists,old,prior = upgrade(site,sys.argv[1])
        overlap(site,lists)
        sid,people = prepare(site,cid,lists)
        resume(site,cid,lists,sid)
        finish(site,cid,old,prior)
        privacy(site,cid,sid,people)


if __name__=='__main__':
    main()
