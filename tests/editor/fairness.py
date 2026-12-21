"""M03f. Share one site opportunity across isolated WordPress campaign rehearsals."""
from collections import defaultdict
from hashlib import sha256
import json
import re
import sys
from urllib.parse import parse_qs, urlsplit

from approval import cron_hooks, saved as decisions
from audience import Document, VERSION, rows as snapshots, run, screen, submit
from campaigns import screen as campaigns
from recovery import reauthorize
from rehearsal import apply, args, counts, forms, journal, prepare, status
from roundtrip import check, replace_existing, webstate
from worker import WorkerSite, report, settings, tick, utc


METRICS = ('campaigns', 'positions', 'attempts')


def copies(site, data):
    # Use the original draft and grants, but independent immutable decisions.
    return run(site, args(data['cases']['bulk'][0], data['lists']) + r"""
        [$source,$lists]=$args;
        $draft=$c->find($source);
        $service=new \YTNews\CampaignApprovals($wpdb,$c,$a);
        $ids=[];
        foreach(['twin','mixed','ordinary','failure','manual1','manual2','pair'] as $name){
            $cid=wp_generate_uuid4();$sid=wp_generate_uuid4();
            if($c->prepare($cid,(int)$draft['draft_id'],(int)$draft['draft_revision'],
                $draft['artifact_digest'],$draft['route_intent'])!==true)throw new RuntimeException('copy preparation');
            $scope=[$lists[$name==='pair'?'withdraw':'zero']];
            $plan=$a->review($cid,$scope);
            if(is_wp_error($plan)||$plan['counts']['unique']!==($name==='pair'?2:22)
                ||is_wp_error($a->capture($cid,$scope,$sid,$plan['digest'])))throw new RuntimeException('copy capture');
            $intent=['campaign'=>$cid,'snapshot'=>$sid,'digest'=>$plan['digest'],'request_id'=>wp_generate_uuid4(),
                     'local'=>'','zone'=>wp_timezone_string(),'offset'=>'','utc'=>''];
            if(!$service->approve($intent,true))throw new RuntimeException('copy approval');
            $ids[$name]=$cid;
        }
        echo json_encode($ids);
    """)


def stage(site, ids, *names):
    for name in names:
        check(apply(site,ids[name],'drill' if name=='failure' else 'stage',0)=='ok', 'Stage '+name)


def totals(result):
    return tuple(result[key] for key in METRICS)


def opportunity(site, expected, seconds=60, excluded=0):
    result = tick(site,seconds)
    rows = [r for r in journal(site) if r['action']=='tick' and r['occurred_at']==utc(site.now)]
    masks = {r['campaign_id']:json.loads(r['payload'])['mask'] for r in rows}
    slots = {cid:len(mask) for cid,mask in masks.items()}
    units = sum(int(r['units']) for r in rows)
    recipients = sum(slots.values())
    check(len(masks)==len(rows) and (slots==expected if isinstance(expected,dict) else sorted(slots.values())==expected),
          'One journal event per selected campaign, allocation '+str(sorted(slots.values())))
    check(result['result']=='processed' and result['last']==utc(site.now) and totals(result)==(len(rows),recipients,units)
          and recipients<=20 and units==recipients-excluded and sum(m.count('1') for m in masks.values())==units,
          'Worker totals reconcile to positions, attempts and exclusions')
    return slots


def overview(site, ids, data):
    before = journal(site)
    page = campaigns(site,uid=data['users']['both'])
    only_prepare = campaigns(site,uid=data['users']['prepare'])
    tag = 'yt-news-queue-summary'
    check(page.status==only_prepare.status==200 and tag in page.body and tag not in only_prepare.body,
          'Only controllers can see rehearsal summaries in the campaign list')
    rows = dict(re.findall(r'<tr\b[^>]*\bid="yt-news-campaign-([^"]+)"[^>]*>(.*?)</tr>',page.body,re.S))
    for name, label in [('bulk','12 remaining'),('second','Scheduled'),('withdraw','Paused'),
                        ('expand','Stopped'),('mixed','Not queued')]:
        row = Document(rows[ids[name]])
        check(label in ' '.join(''.join(row.text).split()), 'Campaign row shows '+label)
    detail = Document(rows[ids['bulk']])
    links = [urlsplit(a.get('href','')) for a in detail.all('a')]
    check('Rehearsal queue' in detail.text and any(link.fragment=='yt-news-queue'
          and parse_qs(link.query).get('campaign')==[ids['bulk']] for link in links),
          'Queue shortcut targets this campaign and the queue heading')
    detail = Document(screen(site,ids['bulk']).body)
    check('Campaigns processed · 2 · Recipients checked · 20 · Simulated attempts · 20'
          in ' '.join(''.join(detail.text).split()), 'Detail reports the site totals after two campaigns shared a check')
    broken = site.request('admin',uri='/wp-admin/admin.php?page=yt-news-campaigns',after=args(ids['bulk'])+r"""
        global $wpdb;
        $admin=new \YTNews\CampaignAdmin(new \YTNews\Campaigns($wpdb,new \YTNews\Foundation($wpdb)));
        if($wpdb->query('START TRANSACTION')===false)throw new RuntimeException('fixture start');
        try{
            if($wpdb->update($wpdb->prefix.'yt_news_rehearsal_queue',['digest'=>str_repeat('0',64)],
                ['campaign_id'=>$args[0],'generation'=>2])!==1)throw new RuntimeException('fixture change');
            $admin->screen();
        }finally{$wpdb->query('ROLLBACK');}
    """)
    check('Queue status unavailable' in broken.body and '12 remaining' in broken.body,
          'An unverifiable journal shows an unavailable status without hiding an unrelated queue')
    check(journal(site)==before and all(v not in page.body for v in data['subjects'].values())
          and 'batch-1@example.invalid' not in page.body, 'Read-only overview omits recipient identities')


def heartbeat_faults(site):
    fetch = "echo json_encode(get_option('yt_news_rehearsal_heartbeat'));"
    saved, before = run(site,fetch), journal(site)
    for label, change in [('impossible totals',dict(attempts=21)),('an invalid revision',dict(revision='')),('a future timestamp',dict(last=utc(site.now+3600)))]:
        malformed = dict(saved,**change)
        update = "update_option('yt_news_rehearsal_heartbeat',$args[0],false);"
        check(run(site,args(malformed)+update+fetch)==malformed and not tick(site)['healthy']
              and run(site,fetch)==malformed and journal(site)==before,
              'A heartbeat with '+label+' blocks automatic work')
    assert run(site,args(saved)+update+fetch)==saved


def split_and_reuse(site, ids, data):
    equal = [ids['bulk'],ids['twin']]
    opportunity(site,dict.fromkeys(equal,10))
    previous, events = report(site), journal(site)
    check(tick(site,0)==previous and tick(site,59)==previous and journal(site)==events,
          'Duplicate and sub-minute hooks cannot process either campaign again')
    overview(site,ids,data)
    heartbeat_faults(site)
    opportunity(site,dict.fromkeys(equal,10))
    opportunity(site,dict.fromkeys(equal,2))
    check(all(counts(status(site,cid),'complete',4,simulated=22) for cid in equal),
          'Both equal queues finish in three opportunities without duplicates')
    idle = tick(site)
    check(idle['result']=='waiting' and totals(idle)==(0,0,0),
          'A check with only future work clears counts from the last active minute')
    stage(site,ids,'first','reconfirm','mixed')
    opportunity(site,{ids['first']:1,ids['reconfirm']:2,ids['mixed']:17})
    check(status(site,ids['mixed'])['pending']==5,'Unused small-queue shares are available to the larger campaign')
    opportunity(site,{ids['mixed']:5})


def exclusions(site, ids, data):
    stage(site,ids,'ordinary','failure')
    # Withdraw the first three positions in both frozen, ID-ordered bulk audiences.
    chosen = sorted(v for k,v in data['subjects'].items() if k.startswith('batch-'))[:3]
    check(run(site,args(chosen,data['lists']['zero'])+r"""
        foreach($args[0] as $person){
            if(is_wp_error($local->action('withdraw',$person,$args[1],1)))throw new RuntimeException('withdraw');
        }
        echo json_encode(true);
    """),'Three members withdraw between queuing and the next batch')
    opportunity(site,{ids['ordinary']:10,ids['failure']:10},excluded=6)
    standard, drill = [status(site,ids[k]) for k in ('ordinary','failure')]
    check(counts(standard,'ready',2,pending=12,simulated=7,excluded=3) and standard['capacity']==6
          and drill['excluded']==3 and drill['pending']==12 and drill['attempts']==7 and drill['uncertain']==1,
          'Exclusions use batch positions only and the failure drill retains its own results')
    check(all(apply(site,ids[k],'stop',2)=='ok' for k in ('ordinary','failure')),
          'Stop remaining ordinary and retry work before the next experiment')


def rotate(site, ids):
    stage(site,ids,'overlap','pair')
    contenders = {ids['overlap'],ids['pair']}
    winners = set()
    for name in ('manual1','manual2'):
        site.now += 60
        stage(site,ids,name)
        check(apply(site,ids[name],'run',1)=='ok' and counts(status(site,ids[name]),'complete',2,simulated=19,excluded=3),
              'Manual run consumes 19 of the available 20 attempts')
        winners.update(opportunity(site,[1],0))
        check(status(site,ids['overlap'])['capacity']==0 and status(site,ids['pair'])['capacity']==0,
              'Both campaigns see the same exhausted site budget')
    check(winners==contenders and all(status(site,cid)['pending']==1 for cid in contenders),
          'One remaining slot rotates across two consecutive opportunities')

    # Commit one small share, make the next write fail, then inspect the journal independently.
    result = tick(site,before=r"""
        $table=$wpdb->prefix.'yt_news_rehearsal_queue';$writes=0;
        $inject=static function($query)use($table,&$writes){
            if(str_starts_with(ltrim($query),'INSERT INTO `'.$table.'`')&&++$writes===2){
                return 'INSERT INTO missing_fairness_fixture_table (id) VALUES (1)';
            }
            return $query;
        };
        add_filter('query',$inject,5);
    """,after=r"""
        remove_filter('query',$inject,5);
        if($writes!==2)throw new RuntimeException('second write not exercised');
    """)
    rows = journal(site)
    remaining = {cid for cid in contenders if status(site,cid)['pending']==1}
    check(result['result']=='blocked' and totals(result)==(None,None,None) and len(remaining)==1
          and tick(site,0)['result']=='blocked' and journal(site)==rows,
          'A failed second write leaves the first committed and reports no unverified totals')
    opportunity(site,dict.fromkeys(remaining,1))
    check(all(counts(status(site,cid),'complete',3,simulated=2) for cid in contenders),
          'Recovery processes just the remaining campaign and preserves the committed result')


def reconcile(site, data):
    rows = journal(site)
    heads = defaultdict(str)
    requests = set()
    by_time = defaultdict(int)
    for row in rows:
        key = row['campaign_id']
        canonical = {k:v for k,v in row.items() if k!='digest'}
        digest = sha256(json.dumps(canonical,separators=(',',':')).encode()).hexdigest()
        assert row['digest']==digest and json.loads(row['payload'])['previous']==heads[key]
        assert row['request_id'] not in requests
        requests.add(row['request_id'])
        heads[key] = digest
        by_time[row['occurred_at']] += int(row['units'])
    check(max(by_time.values())==20 and sum(by_time.values())==44+25+14+38+4,
          'Journal chains and unique requests reconcile to 125 attempts including manual work')
    raw = json.dumps([rows,report(site)])
    check('@example.invalid' not in raw and all(v not in raw for v in data['subjects'].values()),
          'Journal and worker totals contain no recipient identities')


def main():
    if not __debug__ or len(sys.argv)!=3:
        raise SystemExit('python3 tests/editor/fairness.py CANDIDATE.zip ALPHA53.zip')
    with WorkerSite(plugin=sys.argv[2],theme='59') as site:
        check(site.request('admin',after=VERSION).body=='0.1.0-alpha.53','Start with alpha.53')
        data = prepare(site)
        ids = {name:case[0] for name,case in data['cases'].items()}
        ids.update(copies(site,data))
        cid = ids['bulk']
        check(submit(site,forms(site,cid)['init']).status==303,'Initialize rehearsal storage on alpha.53')
        site.now = run(site,'echo json_encode(time()+90);')
        check(submit(site,settings(site,cid)['enable']).status==303 and tick(site)['result']=='idle',
              'Save an idle heartbeat using the prior worker')
        stage(site,ids,'bulk','twin','second','withdraw','expand')
        check(apply(site,ids['withdraw'],'pause',1)=='ok' and apply(site,ids['expand'],'stop',1)=='ok',
              'Pause and stop two separate test queues')
        prior, hooks, old = journal(site), cron_hooks(site), report(site)
        website, frozen, approvals = webstate(site), snapshots(site), decisions(site)
        replace_existing(site,sys.argv[1])
        current = report(site)
        check(site.request('admin',after=VERSION).body=='0.1.0-alpha.75' and current['enabled']
              and current['last']==old['last'] and totals(current)==(None,None,None)
              and journal(site)==prior and cron_hooks(site)==hooks,
              'Upgrade preserves the old settings, history and schedule without inventing legacy totals')
        renewed = reauthorize(site,cid,hooks)
        split_and_reuse(site,ids,data)
        exclusions(site,ids,data)
        rotate(site,ids)
        check(counts(status(site,ids['withdraw']),'paused',2,pending=1)
              and counts(status(site,ids['expand']),'stopped',2,cancelled=1)
              and status(site,ids['second'])['scheduled'] and status(site,ids['second'])['generation']==1,
              'Paused, stopped and scheduled campaigns stay untouched')
        reconcile(site,data)
        check(webstate(site)==website and snapshots(site)==frozen and decisions(site)==approvals
              and cron_hooks(site)==renewed and run(site,r"""
                  echo json_encode(get_option(\YTNews\Foundation::STATE)['dispatch_inhibited']===true);
              """),'Website, original snapshots, approvals and renewed schedule stay unchanged with sending locked')


if __name__=='__main__':
    main()
