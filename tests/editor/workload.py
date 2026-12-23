"""Generate synthetic memberships in disposable sites. Never insert a campaign or queue row."""
import json
import sys

from approval import SEED
from audience import VERSION, run
from rehearsal import QUEUE, args, status
from roundtrip import check, wp_image
from worker import WorkerSite, tick


# Bulk fixture preparation is kept separate from the real review, capture,
# approval, queue and scheduler calls. Each group has its own disjoint IDs.
GROUPS = r"""
    if(getenv('YT_NEWS_DISPOSABLE')!=='yes'||DB_NAME!=='yt_news'||DB_HOST!=='127.0.0.1:35078'
        ||!preg_match('/^ytcore_[a-f0-9]{12}_$/D',$wpdb->prefix))throw new RuntimeException('fixture only');
    [$source,$groups]=$args;
    $source=$c->find($source);
    $out=[];
    $now=gmdate('Y-m-d H:i:s');
    $earlier=gmdate('Y-m-d H:i:s',time()-3600);
    $prefix=$wpdb->prefix.'yt_news_';
    $newList=static function()use($f,$p,$wpdb,$prefix){
        $key=wp_generate_uuid4();
        if($f->create_list('Load test','Rehearsal',$key)!==true)throw new RuntimeException('list');
        $list=(int)$wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE request_key=%s',$prefix.'lists',$key));
        if($p->publish($list,0,'I agree to receive this newsletter.','Fixture','en')!==true)throw new RuntimeException('purpose');
        return $list;
    };
    $insert=static function($table,$fields,$rows)use($wpdb,$prefix){
        if($wpdb->query('INSERT INTO '.$prefix.$table.' ('.$fields.') VALUES '.implode(',',$rows))!==count($rows))
            throw new RuntimeException('seed '.$table);
    };
    foreach($groups as $group){
        $cid=sprintf('10000000-0000-4000-8000-%012x',$group);
        $lists=[$newList()];
        $mixed=$group===11;
        $size=$mixed?5:($group===10?95:100);
        $people=$members=$legacy=$expected=[];
        if($mixed)$lists[]=$newList();
        for($i=1;$i<=$size+($mixed?2:0);$i++){
            $id=sprintf('20000000-0000-4000-8000-%012x',$group*1000+$i);
            $mail=($mixed&&$i===6)?'invalid mailbox':"person-$group-$i@example.invalid";
            $hash=hash('sha256',$mail);
            $people[]=$wpdb->prepare("(%s,%s,%s,%s,'unverified',%s,%s)",$id,$mail,$hash,$hash,$now,$now);
            if($i<=$size)$expected[]=$id;
            foreach($i===1?$lists:[$lists[0]] as $list){
                $members[]=$wpdb->prepare("(%s,%d,'pending',%s,%s)",$id,$list,$now,$now);
                $legacy[]=$wpdb->prepare("(%s,%d,1,'controller_record',%s,%s,%s,1)",$id,$list,"TEST-$group-$i-$list",$earlier,$now);
            }
        }
        $insert('subscribers','id,email,canonical_key,folded_key,status,created_at,updated_at',$people);
        $insert('memberships','subscriber_id,list_id,status,created_at,updated_at',$members);
        $insert('legacy_fixture','subscriber_id,list_id,version,source,evidence_ref,verified_at,reviewed_at,reviewer_id',$legacy);
        $slots=implode(',',array_fill(0,count($lists),'%d'));
        if($wpdb->query($wpdb->prepare("INSERT INTO %i
            (subscriber_id,list_id,version,kind,state,source,generation,ref_id,actor_id,digest,created_at,expires_at)
            SELECT subscriber_id,list_id,version,'legacy_grant','reviewed','fixture',0,id,reviewer_id,'',reviewed_at,NULL
            FROM %i WHERE list_id IN ($slots)",$prefix.'local_consent',$prefix.'legacy_fixture',...$lists))!==count($legacy))
            throw new RuntimeException('consent');
        if($mixed&&$s->suppress($id)!==true)throw new RuntimeException('suppression');
        if($c->prepare($cid,(int)$source['draft_id'],(int)$source['draft_revision'],
            $source['artifact_digest'],$source['route_intent'])!==true)throw new RuntimeException('prepare');
        $sid=wp_generate_uuid4();
        $q=$wpdb->num_queries;$start=hrtime(true);
        $plan=$a->review($cid,$lists);
        if(is_wp_error($plan))throw new RuntimeException('review '.$plan->get_error_code());
        $capture=$a->capture($cid,$lists,$sid,$plan['digest']);
        if($capture!==$plan)throw new RuntimeException('review differs from capture');
        $metrics=[round((hrtime(true)-$start)/1e6),$wpdb->num_queries-$q,memory_get_peak_usage(true)];
        $raw=$wpdb->get_var($wpdb->prepare('SELECT payload FROM %i WHERE id=%s',$prefix.'audience_snapshots',$sid));
        $saved=\YTNews\CampaignAudiencePlan::open($raw,$plan['digest']);
        if(!$saved||$saved['campaign']!==$cid||array_column($saved['recipients'],'id')!==$expected
            ||str_contains($raw,'@')||str_contains($raw,'invalid mailbox'))throw new RuntimeException('snapshot');
        $counts=$saved['counts'];
        if($counts!==['selected'=>count($members),'eligible_scopes'=>$size+(int)$mixed,'unique'=>$size,
            'duplicates'=>(int)$mixed,'excluded'=>$mixed?2:0])throw new RuntimeException('unexpected counts');
        $out[]=compact('cid','sid','lists','metrics','counts')+['digest'=>$plan['digest']];
    }
    echo json_encode($out);
"""


def seed(site):
    wp_image(site)
    data = run(site, SEED)
    site.now = run(site, 'echo json_encode(time()+180);')
    first = data['cases']['first']
    check(run(site, QUEUE+args(*first)+r"""
        echo json_encode($local->initialize_legacy()===true&&$approvals->initialize(...$args));
    """), 'Initialize the disposable consent and approval stores')
    return first[0]


def groups(site, source, numbers):
    return run(site, args(source, list(numbers))+GROUPS)


def stage(site, group, initialize=False, drill=False):
    return run(site, QUEUE+args(group, initialize, drill)+r"""
        [$group,$init,$drill]=$args;
        $cid=$group['cid'];
        $intent=['campaign'=>$cid,'snapshot'=>$group['sid'],'digest'=>$group['digest'],'request_id'=>wp_generate_uuid4(),
            'local'=>'','zone'=>wp_timezone_string(),'offset'=>'','utc'=>''];
        if(!$approvals->approve($intent,true)||($init&&!$queue->initialize($cid)))throw new RuntimeException('approval');
        $q=$wpdb->num_queries;$start=hrtime(true);
        $result=$queue->apply($cid,$drill?'drill':'stage',0,wp_generate_uuid4());
        if($result!=='ok')throw new RuntimeException('queue '.$result);
        echo json_encode([round((hrtime(true)-$start)/1e6),$wpdb->num_queries-$q,memory_get_peak_usage(true)]);
    """)


def measured(site, seconds=60, before=""):
    report = tick(site, seconds, before='$q=$wpdb->num_queries;$start=hrtime(true);'+before, after=r"""
        header('X-Load: '.json_encode([round((hrtime(true)-$start)/1e6),$wpdb->num_queries-$q,memory_get_peak_usage(true)]));
    """)
    header = json.loads((site.work/'headers.json').read_text())['headers']['x-load'][0]
    return report, json.loads(header.split(': ', 1)[1])


def boundary(archive, version):
    with WorkerSite(plugin=archive, theme='59') as site:
        check(site.request('admin', after=VERSION).body == version, 'Installed '+version)
        source = seed(site)
        group, mixed = groups(site, source, [1,11])
        cid, first = group['cid'], group['lists'][0]
        check(group['counts']['unique'] == 100 and mixed['counts']['unique'] == 5,
              'Capture the full boundary and reconcile duplicate, invalid and suppressed rows')
        staging = stage(site, group, initialize=True)
        check(run(site, args(cid,first,mixed['lists'][1],version.endswith(".59"))+r"""
            [$cid,$list,$extra,$prior]=$args;
            $over=$a->review($cid,[$list,$extra]);
            $valid=$prior?is_wp_error($over)&&$over->get_error_code()==='audience_limit'
                         :!is_wp_error($over)&&$over['counts']['unique']===101;
            echo json_encode($valid
                &&\YTNews\RehearsalWorker::configure(true,'none'));
        """), 'Check the version-specific 101-member boundary and enable the original frozen queue')
        report, first_pass = measured(site)
        check(report['attempts']==20 and status(site,cid)['pending']==80, 'Twenty attempts in the first window')
        print(version, 'review+capture, stage, first worker [ms, queries, peak bytes]',
              group['metrics'], staging, first_pass)
        return [row[1] for row in (group['metrics'],staging,first_pass)]


if __name__ == '__main__':
    if not __debug__ or len(sys.argv)!=3:
        raise SystemExit('python3 tests/editor/workload.py CANDIDATE.zip ALPHA59.zip')
    before = boundary(sys.argv[2], '0.1.0-alpha.59')
    after = boundary(sys.argv[1], '0.1.0-alpha.116')
    check(all(b > a for b,a in zip(before,after)), 'Fewer queries at all three measured boundaries')
