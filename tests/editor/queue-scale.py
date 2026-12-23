"""DD-05 workload with a controlled clock and the installed, delivery-disabled worker."""
from collections import Counter, defaultdict
from concurrent.futures import ThreadPoolExecutor
from copy import copy
from datetime import datetime, timezone
import json
from pathlib import Path
import shutil
import sys
from tempfile import TemporaryDirectory
import time

from audience import VERSION, run
from rehearsal import QUEUE, apply, args, journal, status
from roundtrip import check
from worker import WorkerSite, tick, utc
from workload import groups, measured, seed, stage


def competing(site):
    # Two PHP processes, the same database, install prefix and site keys. Keep
    # the temporary request files and output headers separate. Pause the first
    # process after admission so contention is observed even on fast machines.
    with TemporaryDirectory(dir=site.work.parent) as folder, ThreadPoolExecutor(1) as pool:
        other = copy(site)
        other.work = Path(folder)/site.work.name
        shutil.copytree(site.work, other.work)
        other.env = dict(site.env, YT_NEWS_WP_WORK=str(other.work), TMPDIR=str(other.work/'tmp'))
        ready = site.work/'tmp'/'admitted'
        release = site.work/'tmp'/'proceed'
        winner = pool.submit(measured, site, 60, r"""
            add_filter('query',static function($sql){
                static $seen=false;
                if(!$seen&&str_contains($sql,'SELECT q.campaign_id,q.generation')){
                    $seen=true;
                    touch(H_ROOT.'/tmp/admitted');
                    $end=hrtime(true)+8000000000;
                    while(!is_file(H_ROOT.'/tmp/proceed')){
                        if(hrtime(true)>=$end)throw new RuntimeException('second callback timeout');
                        usleep(10000);
                    }
                }
                return $sql;
            });
        """)
        try:
            deadline = time.monotonic()+20
            while not ready.exists() and not winner.done() and time.monotonic()<deadline:
                time.sleep(0.01)
            assert ready.exists(), 'worker never reached the admitted scan'
            rival = tick(other, 60, after=r"""
                $key='ytnews_worker_'.substr(hash('sha256',DB_NAME.':'.$wpdb->prefix),0,44);
                if($wpdb->get_var($wpdb->prepare('SELECT IS_USED_LOCK(%s)<>CONNECTION_ID()',$key))!=='1')
                    throw new RuntimeException('expected independent lock owner');
            """)
        finally:
            release.touch()
        result, metrics = winner.result()
        check(rival['result']=='blocked' and rival['attempts'] is None and result['attempts']==20
              and rival['last']==result['last']==utc(site.now),
              'A second WordPress process sees the occupied worker and cannot take over')
        return result, metrics


def freeze(site, full):
    source = seed(site)
    numbers = list(range(1,102)) if full else [1,10,11]
    records = []
    for i in range(0,len(numbers),4):
        records.extend(groups(site, source, numbers[i:i+4]))
        if i%20==0:
            print('Frozen campaigns',len(records),flush=True)
    total = 10000 if full else 200
    counts = Counter()
    for item in records:
        counts.update(item['counts'])
    check(counts==dict(selected=total+3, eligible_scopes=total+1, unique=total, duplicates=1, excluded=2)
          and len({g['sid'] for g in records})==len({g['cid'] for g in records})==len(numbers),
          'All saved snapshots reconcile to disjoint fixture identities, one overlap and two exclusions')
    # Read back the staged payloads independently after all captures. No raw
    # address or subscriber key leaves the disposable WordPress request.
    audit = run(site, args([[g['sid'],g['digest']] for g in records])+r"""
        $ids=[];$n=0;
        foreach($args[0] as [$sid,$digest]){
            $raw=$wpdb->get_var($wpdb->prepare("SELECT payload FROM %i WHERE id=%s",$wpdb->prefix.'yt_news_audience_snapshots',$sid));
            $snapshot=\YTNews\CampaignAudiencePlan::open($raw,$digest);
            if(!$snapshot)throw new RuntimeException('snapshot validation');
            foreach($snapshot['recipients'] as $person){$ids[$person['id']]=true;$n++;}
        }
        echo json_encode([$n,count($ids)]);
    """)
    check(audit==[total,total], 'Read back '+str(total)+' distinct staged recipient IDs with the original digests')
    stats = [g['metrics'] for g in records]
    print('Review+capture [total ms, queries, peak bytes]', [sum(x[0] for x in stats),sum(x[1] for x in stats),max(x[2] for x in stats)])
    due = records[:11] if full else records
    for index, group in enumerate(due):
        stage(site,group,initialize=index==0,drill=group is due[-1])
    check(run(site,r'echo json_encode(\YTNews\RehearsalWorker::configure(true,"none"));')
          and len(journal(site))==len(due), 'Only the requested campaigns enter the automatic rehearsal')
    return [g['cid'] for g in due]


def projected(site, ids):
    return run(site, QUEUE+args(ids)+'echo json_encode($queue->summaries($args[0]));')


def simulate(site, ids, target):
    first = site.now
    result, stats = competing(site)
    metrics = [stats]
    costs = {result['last']:result['attempts']}
    before = journal(site)
    check(sum(int(row['units']) for row in before)==20 and tick(site,0)==result and journal(site)==before
          and result['last']==utc(first+60), 'One initial batch at minute one, with no repeat charge')
    # Interrupt one more position at minute two. Leave minute three without
    # a callback. At minute four recovery requires a separate resume.
    site.now += 60
    key = ids[0]
    assert apply(site,key,'interrupt',status(site,key)['generation'])=='ok'
    locked = journal(site)
    check(tick(site,0)['result']=='blocked' and journal(site)==locked,
          'No scheduler progress during the site-wide hold')
    site.now += 120
    held = status(site,key)
    check(held['recoverable'] and apply(site,key,'recover',held['generation'])=='ok'
          and apply(site,key,'resume',held['generation']+1)=='ok',
          'Explicit recovery preserves an uncertain position and releases remaining work')
    hourly = []
    for minute in range(4,66):
        if minute==12:
            continue
        result, stats = measured(site, first+minute*60-site.now)
        metrics.append(stats)
        assert result['last']==utc(site.now) and result['result'] in ('processed','rate','waiting','idle'), result
        assert 0 <= result['attempts'] <= result['positions'] <= 20 and stats[0]<20000
        costs[result['last']]=result['attempts']
        if result['result']=='rate':
            hourly.append(minute)
        if minute%10==0 or minute==4 or sum(costs.values())+1==target+3:
            rows = projected(site,ids)
            pending = sum(r['pending']+r['retry'] for r in rows.values())
            print('Minute',minute,'attempts',sum(costs.values())+1,'outstanding',pending,flush=True)
            if not pending:
                break
    check(minute<=65 and not pending and all(r['state']=='complete' for r in rows.values()),
          'All due positions reach a terminal result within 65 controlled minutes')
    check(costs[utc(first+240)]>0 and costs[utc(first+780)]<=20 and (target<1000 or hourly),
          'A missed callback creates no burst and a full hour stops further admissions')
    print('Last minute',minute,'rate-limited opportunities',hourly)
    print('Callbacks [count, total ms, max ms, total queries, max queries, peak bytes]',
          [len(metrics),sum(x[0] for x in metrics),max(x[0] for x in metrics),
           sum(x[1] for x in metrics),max(x[1] for x in metrics),max(x[2] for x in metrics)])
    return rows, costs


def reconcile(site, ids, target, rows, costs):
    events = journal(site)
    check(len({r['request_id'] for r in events})==len(events) and {r['campaign_id'] for r in events}==set(ids),
          'One journal entry per request and no unrelated campaign')
    charged, automatic = Counter(), Counter()
    paths = defaultdict(list)
    for event in events:
        units = int(event['units'])
        when = event['occurred_at']
        at = int(datetime.strptime(when,'%Y-%m-%d %H:%M:%S').replace(tzinfo=timezone.utc).timestamp())
        charged[at]+=units
        if event['action']=='tick':
            automatic[when]+=units
            data = json.loads(event['payload'])
            assert data['mask']=='1'*units and units>0
            for ordinal,attempt,outcome in data.get('outcomes',[]):
                assert event['campaign_id']==ids[-1]
                paths[ordinal].append((attempt,outcome,at))
    check(automatic==Counter(costs) and sum(charged.values())==target+3 and sum(automatic.values())==target+2,
          'Every reported attempt matches its persisted charge, including the manual interruption')
    maxima = [max(sum(n for at,n in charged.items() if end-span<at<=end) for end in charged) for span in (60,3600)]
    check(maxima==[20,min(target+3,1000)], 'Rolling minute and hour totals reach their expected maxima without exceeding them')
    expected = {0:['retry','simulated'],1:['failed'],2:['uncertain'],3:['retry','retry','exhausted'],4:['simulated']}
    check({k:[(a,o) for a,o,_ in v] for k,v in paths.items()}==
          {k:list(enumerate(v,1)) for k,v in expected.items()}
          and all(v[i+1][2]-v[i][2]>=(300,1800)[i] for v in paths.values() for i in range(len(v)-1)),
          'Only the two safe failures retry, with the five- and thirty-minute minimum waits')
    totals = {key:sum(r[key] for r in rows.values()) for key in
              ('simulated','uncertain','failed','exhausted','excluded','cancelled','attempts')}
    check(totals==dict(simulated=target-4,uncertain=2,failed=1,exhausted=1,excluded=0,cancelled=0,attempts=target+3)
          and rows[ids[0]]['uncertain']==1 and rows[ids[-1]]['uncertain']==1,
          'Terminal counts and uncertain positions reconcile across all campaigns')
    check(tick(site,3600)['result']=='idle' and journal(site)==events,
          'No repeat of a completed or uncertain position after the rate window clears')
    print('Final counts',totals,'journal rows',len(events),'peak charges',maxima)


def main():
    if not __debug__ or len(sys.argv)!=3 or sys.argv[2] not in ('--small','--full'):
        raise SystemExit('python3 tests/editor/queue-scale.py CANDIDATE.zip --small|--full')
    full = sys.argv[2]=='--full'
    with WorkerSite(plugin=sys.argv[1], theme='59') as site:
        check(site.request('admin', after=VERSION).body=='0.1.0-alpha.111','Install the workload candidate')
        ids = freeze(site, full)
        target = 1000 if full else 200
        rows, costs = simulate(site,ids,target)
        reconcile(site,ids,target,rows,costs)


if __name__=='__main__':
    main()
