"""One disposable queue, an anonymous scheduler and consent-only test notifications."""
import os
import sys
import shutil
import time
from concurrent.futures import ThreadPoolExecutor
from copy import copy
from pathlib import Path
from tempfile import TemporaryDirectory

from audience import VERSION, run, submit
from rehearsal import apply, args, forms, journal, prepare, status
from roundtrip import check
from worker import WorkerSite, settings, tick, utc


# Create real visitor intents, never insert a job or record a receipt in the fixture.
ISSUE = r"""
    [$name,$count]=$args;
    $key=wp_generate_uuid4();
    if($f->create_list('Requests '.$name,'Local confirmation test',$key)!==true)throw new RuntimeException('list');
    $list=(int)$wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE request_key=%s',
        $wpdb->prefix.'yt_news_lists',$key));
    if($p->publish($list,0,'I agree to receive this newsletter.','Tuinclub','nl')!==true)
        throw new RuntimeException('purpose');
    $intents=$private=[];
    for($i=0;$i<$count;$i++){
        $mail="confirmation-$name-$i@example.invalid";
        if($s->create($mail)!==true)throw new RuntimeException('subscriber');
        $id=$wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE email=%s',$wpdb->prefix.'yt_news_subscribers',$mail));
        if($s->membership($id,$list,false)!==true)throw new RuntimeException('membership');
        $request=$local->issue_confirmation($id,$list,1,true,true);
        if(is_wp_error($request))throw new RuntimeException('issue '.$request->get_error_code());
        $token=$request['confirmation_token'];
        $claim=\YTNews\ConfirmationToken::open($token,
            \YTNews\ConfirmationToken::key(DB_NAME.':'.$wpdb->prefix.':'.home_url('/')));
        if(!$claim||$claim['intent']!==$request['intent'])throw new RuntimeException('visitor proof');
        $intents[]=$request['intent'];
        array_push($private,$mail,$token,$claim['raw']);
    }
    $stored=serialize($wpdb->get_results($wpdb->prepare("SELECT * FROM %i WHERE list_id=%d",
        $wpdb->prefix.'yt_news_local_consent',$list),ARRAY_A));
    $stored.=serialize($wpdb->get_results("SELECT option_value FROM $wpdb->options WHERE option_name LIKE 'yt_news_%'",ARRAY_A));
    foreach($private as $secret)if(str_contains($stored,$secret))throw new RuntimeException('private data in notice storage');
    echo json_encode($intents);
"""


def evidence(site):
    """Expose counts, event references and digests only. Never log subscriber details."""
    return run(site,r"""
        $prefix=$wpdb->prefix.'yt_news_';
        $query=static function($sql)use($wpdb){
            $rows=$wpdb->get_results($sql,ARRAY_A);
            if(!is_array($rows)||$wpdb->last_error!=='')throw new RuntimeException('fixture read');
            return $rows;
        };
        $notices=$query("SELECT ref_id,state FROM {$prefix}local_consent WHERE kind='notice' AND source='fixture' ORDER BY id");
        $records=[$query("SELECT * FROM {$prefix}local_consent WHERE kind<>'notice' ORDER BY id"),
                  $query("SELECT * FROM {$prefix}subscribers ORDER BY id"),
                  $query("SELECT * FROM {$prefix}memberships ORDER BY subscriber_id,list_id")];
        $frozen=[$query("SELECT * FROM {$prefix}campaigns ORDER BY id"),
                 $query("SELECT * FROM {$prefix}audience_snapshots ORDER BY id"),
                 $query("SELECT * FROM {$prefix}rehearsal_approvals ORDER BY campaign_id"),
                 $query("SELECT * FROM $wpdb->posts WHERE post_type='yt_news_draft' ORDER BY ID"),
                 $query("SELECT * FROM $wpdb->postmeta WHERE meta_key='_yt_news_draft_history_v1' ORDER BY meta_id")];
        $receipts=get_option('yt_news_test_receipts_v1',false);
        if($receipts!==false&&(!is_string($receipts)||str_contains($receipts,'@')
            ||!hash_equals(substr($receipts,0,64),hash('sha256',substr($receipts,65)))))
            throw new RuntimeException('invalid or identifying receipts');
        $tokens=$receipts===false?[]:json_decode(substr($receipts,65),true,4,JSON_THROW_ON_ERROR);
        echo json_encode(['notices'=>array_map(static fn($r)=>[(int)$r['ref_id'],$r['state']],$notices),
            'records'=>hash('sha256',serialize($records)),'frozen'=>hash('sha256',serialize($frozen)),
            'times'=>array_column($tokens,1),'receipts'=>hash('sha256',serialize($receipts))]);
    """)


def expected(ids, done):
    return [[intent, 'simulated' if i < done else 'queued'] for i,intent in enumerate(ids)]


def manual(site, intent):
    return run(site,args(intent)+r"""
        $row=$wpdb->get_row($wpdb->prepare("SELECT subscriber_id,list_id,version FROM %i
            WHERE kind='intent' AND id=%d",$wpdb->prefix.'yt_news_local_consent',$args[0]),ARRAY_A);
        echo json_encode(\YTNews\ConfirmationRehearsal::manual(
            $row['subscriber_id'],(int)$row['list_id'],(int)$row['version'],$args[0]));
    """)


def competing(site, intent):
    # Hold the automatic receipt write while a separate administrator process
    # tries to process the same notice using the same site database.
    with TemporaryDirectory(dir=site.work.parent) as temp, ThreadPoolExecutor(1) as pool:
        other=copy(site)
        other.work=Path(temp)/site.work.name
        shutil.copytree(site.work,other.work)
        other.env=dict(site.env,YT_NEWS_WP_WORK=str(other.work),TMPDIR=str(other.work/'tmp'))
        other.now+=60
        ready=site.work/'tmp'/'writing'
        release=site.work/'tmp'/'continue'
        winner=pool.submit(tick,site,60,r"""
            add_filter('query',static function($sql){
                if(str_starts_with($sql,'UPDATE ')&&str_contains($sql,"'yt_news_test_receipts_v1'")){
                    touch(H_ROOT.'/tmp/writing');
                    $deadline=hrtime(true)+8000000000;
                    while(!is_file(H_ROOT.'/tmp/continue')){
                        if(hrtime(true)>=$deadline)throw new RuntimeException('competing request timeout');
                        usleep(10000);
                    }
                }
                return $sql;
            });
        """)
        try:
            end=time.monotonic()+15
            while not ready.exists() and not winner.done() and time.monotonic()<end:
                time.sleep(0.01)
            assert ready.exists(), 'worker did not reach the reservation'
            check(manual(other,intent)=='notice_unavailable',
                  'A competing manual action cannot take over an automatic reservation')
        finally:
            release.touch()
        return winner.result()


def main():
    if len(sys.argv)!=2 or not __debug__ or os.getenv('YT_NEWS_DISPOSABLE')!='yes':
        raise SystemExit('Use an isolated database and supply the candidate ZIP')
    with WorkerSite(plugin=sys.argv[1],theme='59') as site:
        check(site.request('admin',after=VERSION).body=='0.1.0-alpha.106','Install the confirmation queue candidate')
        cases=prepare(site)['cases']
        bulk,peer=cases['bulk'][0],cases['first'][0]
        site.now=run(site,'echo json_encode(time()+900);')
        check(submit(site,forms(site,bulk)['init']).status==303
              and submit(site,settings(site,bulk)['enable']).status==303
              and apply(site,bulk,'stage',0)=='ok','Enable automatic rehearsals and queue 22 campaign positions')
        prior=evidence(site)
        ids=run(site,args('first',6)+ISSUE)
        before=evidence(site)
        check(len(ids)==len(set(ids))==6 and before['notices']==expected(ids,0),
              'Six requests persist six distinct work references without the visitor links or raw proofs')
        check(before['times']==[] and before['frozen']==prior['frozen'] and status(site,bulk)['pending']==22,
              'Queueing notifications costs no attempts and does not change a newsletter, campaign, approval or snapshot')
        check(apply(site,peer,'stage',0)=='ok' and apply(site,peer,'claim',1)=='ok',
              'An independent campaign establishes an interruption hold')
        held=journal(site)
        check(tick(site,120)['result']=='blocked' and evidence(site)==before and journal(site)==held,
              'The interruption blocks both queues until explicit recovery')
        check(apply(site,peer,'recover',2)=='ok' and status(site,peer)['state']=='paused',
              'Release the hold while keeping the interrupted campaign paused')
        start=journal(site)
        fault=r"""
            add_filter('query',static function($sql){
                if(str_starts_with($sql,'INSERT INTO ')&&str_contains($sql,"'yt_news_test_receipts_v1'"))
                    return $sql.' AND 0=1';
                return $sql;
            });
        """
        check(tick(site,before=fault)['result']=='blocked' and evidence(site)==before and journal(site)==start,
              'A failed reservation cannot complete a notice or spend campaign capacity')
        first=tick(site)
        at=site.now
        current=evidence(site)
        check(current['notices']==expected(ids,5) and current['times']==[at]*5,
              'Five oldest confirmations have priority and the sixth remains queued')
        check(first['last']==utc(at) and first['result']=='processed' and first['confirmations']==5
              and first['attempts']==15 and status(site,bulk)['pending']==7
              and sum(int(row['units']) for row in journal(site))==15,
              'The campaign uses the remaining 15 of 20 shared attempts')
        rows=journal(site)
        check(tick(site,0)==first and evidence(site)==current and journal(site)==rows,
              'Repeating the callback cannot claim the same minute twice')
        check(manual(site,ids[-1])=='notice_wait' and evidence(site)==current and journal(site)==rows,
              'Manual processing cannot bypass the full test window or discard a waiting request')
        second=competing(site,ids[-1])
        after=evidence(site)
        check(after['notices']==expected(ids,6) and after['times']==[at]*5+[site.now],
              'Only the last pending confirmation is charged in the next minute')
        check(second['confirmations']==1 and second['attempts']==7 and status(site,bulk)['simulated']==22
              and sum(int(row['units']) for row in journal(site))==22,
              'All original campaign positions finish exactly once')
        check(after['records']==before['records'] and after['frozen']==before['frozen'],
              'Processing grants no consent and preserves every frozen record')
        finished=journal(site)
        extra=run(site,args('solo',1)+ISSUE)
        solo=evidence(site)
        alone=tick(site)
        final=evidence(site)
        check(alone['result']=='processed' and alone['confirmations']==1 and alone['campaigns']==alone['attempts']==0,
              'The worker reports confirmation-only work separately from campaign attempts')
        check(final['notices']==expected(ids+extra,7) and final['times']==after['times']+[site.now]
              and final['records']==solo['records'] and final['frozen']==before['frozen'] and journal(site)==finished,
              'A confirmation runs independently with no due campaign or new campaign journal entries')
        tick(site)
        check(evidence(site)==final and journal(site)==finished,'A later idle callback never repeats a completed notice')


if __name__=='__main__':
    main()
