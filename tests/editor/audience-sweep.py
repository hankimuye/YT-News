"""One table check per sweep, with separate decisions for each imported record."""
import json
import sys

from audience import run
from rehearsal import args, journal, status
from roundtrip import check
from worker import WorkerSite, tick
from workload import groups, seed, stage


SWEEPS = r"""
    [$group]=$args;
    $cid=$group['cid'];$lists=$group['lists'];
    $table=$wpdb->prefix.'yt_news_legacy_fixture';
    $checks=0;$reads=0;
    $watch=static function($sql)use(&$checks,&$reads,$table){
        if(!str_contains($sql,$table))return $sql;
        if(str_starts_with(ltrim($sql),'SHOW COLUMNS')){
            $checks++;
            if($checks===2)return 'SELECT 1 AS placeholder';
        }
        if(str_contains($sql,'SELECT id,source,evidence_ref')){
            $reads++;
            if($reads===200)return 'SELECT 1 AS placeholder WHERE 1=0';
        }
        return $sql;
    };
    add_filter('query',$watch,5);
    $report=[];
    try{
        for($i=0;$i<4;$i++){
            $plan=$a->review($cid,$lists);
            $report[]=[is_wp_error($plan)?$plan->get_error_code():$plan['digest']===$group['digest'],$checks,$reads];
        }
    }finally{remove_filter('query',$watch,5);}
    echo json_encode($report);
"""

GROW = r"""
    [$group,$other]=$args;
    $list=$group['lists'][0];
    $pick=static function(int $id)use($wpdb){
        return $wpdb->get_var($wpdb->prepare('SELECT subscriber_id FROM %i WHERE list_id=%d ORDER BY subscriber_id LIMIT 1',
            $wpdb->prefix.'yt_news_memberships',$id));
    };
    $first=$pick($list);$late=$pick($other['lists'][0]);
    if($s->membership($late,$list,false)!==true||is_wp_error($local->admit_legacy(
        $late,$list,1,'controller_record','TEST-LATE',gmdate('Y-m-d H:i:s',time()-3600),true
    )))throw new RuntimeException('new grant');
    $plan=$a->review($group['cid'],[$list]);
    $withdrawal=$local->action('withdraw',$first,$list,1);
    echo json_encode(is_wp_error($plan)&&$plan->get_error_code()==='audience_limit'&&!is_wp_error($withdrawal)
        &&$withdrawal['state']==='withdrawn'&&\YTNews\RehearsalWorker::configure(true,'none'));
"""


def main():
    if not __debug__ or len(sys.argv)!=2:
        raise SystemExit('python3 tests/editor/audience-sweep.py CANDIDATE.zip')
    with WorkerSite(plugin=sys.argv[1],theme='59') as site:
        group, other = groups(site,seed(site),[1,11])
        cid = group['cid']
        first, schema, missing, restored = run(site,args(group)+SWEEPS)
        check(first==[True,1,100], 'One schema verification and 100 individual evidence lookups')
        check(schema==['audience_storage',2,100], 'A changed schema in the next review blocks the whole selection')
        check(missing==['audience_storage',3,200], 'A missing final proof invalidates the review after 99 valid records')
        check(restored==[True,4,300], 'A fresh review reproduces the original audience digest')
        stage(site,group,initialize=True)
        check(run(site,args(group,other)+GROW), 'A new grant takes the list over the limit and an original member withdraws')
        reports = [tick(site) for _ in range(5)]
        check([r['positions'] for r in reports]==[20]*5 and [r['attempts'] for r in reports]==[19]+[20]*4,
              'Five bounded windows charge only eligible original recipients')
        state = status(site,cid)
        check(state['state']=='complete' and state['simulated']==state['attempts']==99
              and state['excluded']==1 and state['pending']==0, 'The added member cannot replace a withdrawal')
        rows = journal(site)
        check(''.join(json.loads(r['payload'])['mask'] for r in rows if r['action']=='tick')=='0'+'1'*99
              and tick(site)['result']=='idle' and journal(site)==rows, 'All 100 original positions reconcile in order')


if __name__=='__main__':
    main()
