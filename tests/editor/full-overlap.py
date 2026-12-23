"""Fresh site at both limits. Every subscriber belongs to all ten selected lists."""
import hashlib
import json
import sys

from audience import VERSION, rows, run
from harness import Site
from rehearsal import QUEUE, args, status
from roundtrip import check


# Only the fixture inputs are bulk inserted. Review and capture each run in a
# separate administrator request against the installed plugin.
SETUP = r"""
    if(getenv('YT_NEWS_DISPOSABLE')!=='yes'||DB_NAME!=='yt_news'||DB_HOST!=='127.0.0.1:35078'
        ||!preg_match('/^ytcore_[a-f0-9]{12}_$/D',$wpdb->prefix))throw new RuntimeException('fixture only');
    foreach([[$f,'initialize'],[$s,'initialize'],[$p,'initialize'],[$local,'initialize'],
             [$local,'initialize_legacy'],[$local,'initialize_budget'],[$c,'initialize'],[$a,'initialize']] as [$obj,$method]){
        if($obj->$method()!==true)throw new RuntimeException('initialization '.$method);
    }
    $prefix=$wpdb->prefix.'yt_news_';
    $lists=[];
    for($i=1;$i<=10;$i++){
        $key=wp_generate_uuid4();
        if($f->create_list('Issue '.$i,'Fixture',$key)!==true)throw new RuntimeException('list');
        $list=(int)$wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE request_key=%s',$prefix.'lists',$key));
        if($p->publish($list,0,'I agree to receive this newsletter.','Fixture','en')!==true)throw new RuntimeException('purpose');
        $lists[]=$list;
    }
    $now=gmdate('Y-m-d H:i:s');
    for($start=1;$start<=5000;$start+=250){
        $people=[];
        for($i=$start;$i<$start+250;$i++){
            $id=sprintf('20000000-0000-4000-8000-%012x',$i);
            $mail="person-$i@example.invalid";
            $hash=hash('sha256',$mail);
            // The very last person must qualify. Exclusions span all read pages.
            $state=$i%5===0?'unverified':'suppressed';
            $people[]=$wpdb->prepare('(%s,%s,%s,%s,%s,%s,%s)',$id,$mail,$hash,$hash,$state,$now,$now);
        }
        if($wpdb->query("INSERT INTO {$prefix}subscribers (id,email,canonical_key,folded_key,status,created_at,updated_at)
            VALUES ".implode(',',$people))!==250)throw new RuntimeException('subscriber seed');
    }
    $members=$wpdb->query("INSERT INTO {$prefix}memberships (subscriber_id,list_id,status,created_at,updated_at)
        SELECT s.id,l.id,'pending',s.created_at,s.updated_at FROM {$prefix}subscribers s CROSS JOIN {$prefix}lists l");
    $legacy=$wpdb->query($wpdb->prepare("INSERT INTO %i
        (subscriber_id,list_id,version,source,evidence_ref,verified_at,reviewed_at,reviewer_id)
        SELECT s.id,l.id,1,'controller_record',CONCAT('TEST-',UPPER(s.id),'-',l.id),%s,s.created_at,1
        FROM %i s CROSS JOIN %i l WHERE s.status='unverified'",
        $prefix.'legacy_fixture',gmdate('Y-m-d H:i:s',time()-3600),$prefix.'subscribers',$prefix.'lists'));
    $consent=$wpdb->query("INSERT INTO {$prefix}local_consent
        (subscriber_id,list_id,version,kind,state,source,generation,ref_id,actor_id,digest,created_at,expires_at)
        SELECT subscriber_id,list_id,version,'legacy_grant','reviewed','fixture',0,id,reviewer_id,'',reviewed_at,NULL
        FROM {$prefix}legacy_fixture");
    $draft=\YTNews\NewsletterDrafts::create('Overlap',\YTNews\NewsletterLayout::sample('5.0.59'),'5.0.59');
    $artifact=$c->review($draft['id'])['artifact'];
    $cid=wp_generate_uuid4();
    if($c->prepare($cid,$artifact->draft,$artifact->revision,$artifact->digest,'wordpress')!==true)
        throw new RuntimeException('campaign');
    $total=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$prefix}subscribers");
    echo json_encode(compact('cid','lists','total','members','legacy','consent'));
"""


def measure(site, group, digest=None):
    value, metrics = run(site, args(group['cid'], group['lists'], digest)+r"""
        [$cid,$lists,$digest]=$args;
        $q=$wpdb->num_queries;$start=hrtime(true);
        $result=$digest===null?$a->review($cid,$lists):$a->capture($cid,$lists,wp_generate_uuid4(),$digest);
        if(is_wp_error($result))throw new RuntimeException($result->get_error_code());
        echo json_encode([$result,[round((hrtime(true)-$start)/1e6),$wpdb->num_queries-$q,memory_get_peak_usage(true)]]);
    """)
    print('Capture' if digest else 'Review', '[ms, queries, peak PHP bytes]', metrics)
    return value


def main():
    if not __debug__ or len(sys.argv)!=2:
        raise SystemExit('python3 tests/editor/full-overlap.py CANDIDATE.zip')
    with Site(plugin=sys.argv[1], theme='59') as site:
        check(site.request('admin',after=VERSION).body=='0.1.0-alpha.110','Install the candidate on a fresh site')
        group=run(site, SETUP)
        check(group['total']==5000 and len(group['lists'])==10 and group['members']==50000
              and group['legacy']==group['consent']==10000,'Populate all ten lists with all 5,000 subscribers')
        review=measure(site,group)
        check(review['counts']==dict(selected=50000,eligible_scopes=10000,unique=1000,duplicates=9000,excluded=40000)
              and rows(site)==[], 'Review 50,000 memberships without writing a snapshot')
        check(measure(site,group,review['digest'])==review,'Capture agrees exactly with the review')
        records=rows(site)
        raw=records[0]['payload']
        plan=json.loads(raw)
        print('Saved snapshot bytes',len(raw.encode()))
        check(len(records)==1 and hashlib.sha256(raw.encode()).hexdigest()==review['digest']==records[0]['digest']
              and plan['counts']==review['counts'] and '@' not in raw, 'Verify the stored digest and counts independently')
        expected=[f'20000000-0000-4000-8000-{i:012x}' for i in range(5,5001,5)]
        check([person['id'] for person in plan['recipients']]==expected,'Keep only the 1,000 qualifying people through the last page')
        check(all([scope['list'] for scope in person['origins']]==group['lists'] for person in plan['recipients']),
              'Keep all ten qualifying origins per recipient')
        cid, sid = group['cid'], records[0]['id']
        approved, metrics = run(site, QUEUE+args(cid,sid,review['digest'])+r"""
            [$cid,$sid,$digest]=$args;
            if(!$approvals->initialize($cid,$sid))throw new RuntimeException('approval storage');
            $intent=['campaign'=>$cid,'snapshot'=>$sid,'digest'=>$digest,'request_id'=>wp_generate_uuid4(),
                'local'=>'','zone'=>wp_timezone_string(),'offset'=>'','utc'=>''];
            $q=$wpdb->num_queries;$start=hrtime(true);
            $approved=$approvals->approve($intent,true);
            echo json_encode([$approved,[round((hrtime(true)-$start)/1e6),$wpdb->num_queries-$q,memory_get_peak_usage(true)]]);
        """)
        print('Approval [ms, queries, peak PHP bytes]',metrics)
        check(approved is True,'Approve the same digest with all 50,000 memberships locked')
        staged, metrics = run(site, QUEUE+args(cid)+r"""
            [$cid]=$args;
            if(!$queue->initialize($cid))throw new RuntimeException('queue storage');
            $q=$wpdb->num_queries;$start=hrtime(true);
            $staged=$queue->apply($cid,'stage',0,wp_generate_uuid4());
            echo json_encode([$staged,[round((hrtime(true)-$start)/1e6),$wpdb->num_queries-$q,memory_get_peak_usage(true)]]);
        """)
        print('Queue [ms, queries, peak PHP bytes]',metrics)
        check(staged=='ok' and status(site,cid)['pending']==1000,'Queue exactly 1,000 positions at both limits')


if __name__=='__main__':
    main()
