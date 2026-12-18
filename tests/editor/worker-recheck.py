"""Exercise changing prerequisites between shares of one anonymous cron pass."""
import sys

from audience import run, submit
from rehearsal import apply, args, counts, forms, journal, prepare, status
from roundtrip import check
from worker import WorkerSite, settings, tick


# Both one-position campaigns must already have been planned when the first
# share commits. Break a schema read in the next share, or withdraw permission
# after its provisional insert so that only this second transaction rolls back.
INJECT = r"""
    $mode=$args[0];
    $queue=$wpdb->prefix.'yt_news_rehearsal_queue';
    $snapshot=$wpdb->prefix.'yt_news_audience_snapshots';
    $writes=0;$committed=false;$hit=false;
    $filter=static function($sql)use($mode,$queue,$snapshot,&$writes,&$committed,&$hit){
        if(str_starts_with(ltrim($sql),'INSERT INTO ')&&str_contains($sql,$queue))$writes++;
        if($writes===1&&trim($sql)==='COMMIT')$committed=true;
        if($mode==='schema'&&$committed&&str_starts_with(ltrim($sql),'SHOW COLUMNS FROM ')
           &&str_contains($sql,$snapshot)){
            $hit=true;
            return 'SELECT 1 AS placeholder';
        }
        return $sql;
    };
    $revoke=static function($caps,$cap)use($mode,&$writes,&$committed,&$hit){
        if($mode==='permission'&&$committed&&$writes===2&&$cap==='yt_news_operate_delivery'){
            $hit=true;
            return ['do_not_allow'];
        }
        return $caps;
    };
    add_filter('query',$filter,5);
    add_filter('map_meta_cap',$revoke,999,2);
"""
VERIFY = r"""
    remove_filter('query',$filter,5);
    remove_filter('map_meta_cap',$revoke,999);
    if(!$hit||$writes!==($mode==='schema'?1:2))throw new RuntimeException('Missing worker recheck: '.$mode);
"""


def one_share(report):
    return report['result']=='processed' and all(report[k]==1 for k in ('campaigns','positions','attempts'))


def exercise(site, pair, mode):
    check(all(apply(site,cid,'stage',0)=='ok' for cid in pair), mode+' pair staged')
    before = journal(site)
    result = tick(site,before=args(mode)+INJECT,after=VERIFY)
    partial = journal(site)
    added = [row for row in partial if row not in before]
    check(len(partial)==len(before)+1 and len(added)==1 and added[0]['campaign_id'] in pair
          and added[0]['action']=='tick' and int(added[0]['units'])==1,
          mode+' change leaves only the first share committed')
    first = added[0]['campaign_id']
    other = next(cid for cid in pair if cid!=first)
    held = status(site,other)
    check(counts(status(site,first),'complete',2,simulated=1) and counts(held,'ready',1,pending=1)
          and held['capacity']==19, mode+' change charges just one position')
    blocked = result['result']=='blocked' and all(result[k] is None for k in ('campaigns','positions','attempts'))
    check(blocked or (mode=='schema' and one_share(result)), mode+' heartbeat excludes the uncommitted share')
    check(tick(site,0)['result']==result['result'] and journal(site)==partial,
          mode+' change cannot cause a second pass in the same minute')
    resumed = tick(site)
    finished = journal(site)
    check(one_share(resumed) and len(finished)==len(partial)+1 and all(row in finished for row in partial)
          and counts(status(site,other),'complete',2,simulated=1),
          mode+' restoration unlocks exactly the pending campaign')
    check(tick(site)['result']=='idle' and journal(site)==finished, mode+' recovery leaves no replayable work')


def main():
    if not __debug__ or len(sys.argv)!=2:
        raise SystemExit('python3 tests/editor/worker-recheck.py CANDIDATE.zip')
    with WorkerSite(plugin=sys.argv[1],theme='59') as site:
        ids = {key:case[0] for key,case in prepare(site)['cases'].items()}
        site.now = run(site,'echo json_encode(time()+90);')
        cid = ids['first']
        check(submit(site,forms(site,cid)['init']).status==303
              and submit(site,settings(site,cid)['enable']).status==303 and tick(site)['result']=='idle',
              'Enable the worker with an empty queue')
        exercise(site,(ids['first'],ids['expand']),'schema')
        exercise(site,(ids['erase'],ids['withdraw']),'permission')


if __name__=='__main__':
    main()
