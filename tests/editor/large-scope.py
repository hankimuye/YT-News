"""One ten-list rehearsal with overlapping, withdrawn and newly granted scopes."""
import json
import sys

from audience import VERSION, run
from rehearsal import QUEUE, apply, args, journal, status
from roundtrip import check
from worker import WorkerSite
from workload import groups, seed, stage


CAPTURE = r"""
    [$cid,$lists]=$args;
    $plan=$a->review($cid,$lists);
    $sid=wp_generate_uuid4();
    if(is_wp_error($plan)||$a->capture($cid,$lists,$sid,$plan['digest'])!==$plan)
        throw new RuntimeException('large audience capture');
    echo json_encode(compact('cid','sid','lists')+['digest'=>$plan['digest'],'counts'=>$plan['counts']]);
"""

# The mixed fixture sorts first. Its first five recipients are eligible.
SCOPES = r"""
    $group=$args[0];
    [$first,$second]=$group['lists'];
    $people=$wpdb->get_col($wpdb->prepare(
        'SELECT subscriber_id FROM %i WHERE list_id=%d ORDER BY subscriber_id LIMIT 3',
        $wpdb->prefix.'yt_news_memberships',$first));
    $add=static function($id,$ref)use($second,$s,$local){
        if($s->membership($id,$second,false)!==true||is_wp_error($local->admit_legacy(
            $id,$second,1,'controller_record',$ref,gmdate('Y-m-d H:i:s',time()-3600),true
        )))throw new RuntimeException('additional scope');
    };
"""

STALE = SCOPES+r"""
    $add($people[1],'TEST-SECOND-ORIGIN');
    $intent=['campaign'=>$group['cid'],'snapshot'=>$group['sid'],'digest'=>$group['digest'],
        'request_id'=>wp_generate_uuid4(),'local'=>'','zone'=>wp_timezone_string(),'offset'=>'','utc'=>''];
    echo json_encode(!$approvals->approve($intent,true)&&$approvals->history($group['cid'])===null);
"""

CHANGES = SCOPES+r"""
    if(is_wp_error($local->action('withdraw',$people[0],$first,1))
        ||is_wp_error($local->action('withdraw_all',$people[1],0,0))
        ||is_wp_error($local->action('withdraw',$people[2],$first,1)))
        throw new RuntimeException('withdrawals');
    $add($people[2],'TEST-REPLACEMENT-ORIGIN');
    $late='late-entry@example.invalid';
    if($s->create($late)!==true)throw new RuntimeException('late identity');
    $add($wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE email=%s',
        $wpdb->prefix.'yt_news_subscribers',$late)),'TEST-LATE-ENTRY');
    $live=$a->review($group['cid'],$group['lists']);
    echo json_encode($live['counts']);
"""


def main():
    if not __debug__ or len(sys.argv)!=2:
        raise SystemExit('python3 tests/editor/large-scope.py CANDIDATE.zip')
    with WorkerSite(plugin=sys.argv[1],theme='59') as site:
        check(site.request('admin',after=VERSION).body=='0.1.0-alpha.102', 'Install the large audience candidate')
        cid = seed(site)
        inputs = [g for start in (11,14,17) for g in groups(site,cid,range(start,start+3))]
        lists = [key for group in inputs for key in group['lists']]
        original = run(site,args(cid,lists)+CAPTURE)
        check(len(lists)==10 and original['counts']==dict(selected=808,eligible_scopes=806,unique=805,
              duplicates=1,excluded=2), 'One campaign deduplicates ten lists and excludes invalid and suppressed rows')
        check(run(site,QUEUE+args(original)+STALE), 'A new qualifying origin invalidates the old approval request')
        frozen = run(site,args(cid,lists)+CAPTURE)
        check(frozen['digest']!=original['digest'] and frozen['counts']==dict(selected=809,eligible_scopes=807,
              unique=805,duplicates=2,excluded=2), 'Fresh review changes the digest despite an identical recipient count')
        stage(site,frozen,initialize=True)
        check(status(site,cid)['pending']==805, 'Approve and queue exactly one position per frozen recipient')
        check(run(site,args(frozen)+CHANGES)==dict(selected=811,eligible_scopes=805,unique=805,duplicates=0,excluded=6),
              'Two later grants leave the live unique count unchanged after withdrawals')
        check(apply(site,cid,'run',1)=='ok', 'Run one manual batch against the original audience')
        rows = journal(site)
        check([r['action'] for r in rows]==['stage','run'] and json.loads(rows[1]['payload'])['mask']=='100'+'1'*17,
              'A surviving original scope works, global withdrawal and a replacement scope both exclude')
        state = status(site,cid)
        check(state['attempts']==state['simulated']==18 and state['excluded']==2 and state['pending']==785,
              'The two excluded positions cost no attempts and the newcomer cannot expand the queue')
        check(run(site,QUEUE+args(frozen)+r"""
            [$group]=$args;
            $decision=$approvals->history($group['cid']);
            $saved=$a->find($group['cid'],$group['sid']);
            echo json_encode($decision['intent']['snapshot']===$group['sid']
                &&$decision['intent']['digest']===$group['digest']&&$saved['digest']===$group['digest']
                &&$saved['counts']===$group['counts']);
        """), 'Approval and snapshot still match the exact pre-withdrawal audience')


if __name__=='__main__':
    main()
