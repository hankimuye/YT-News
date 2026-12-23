"""M03d. Disposable alpha.50 → alpha.115 upgrade. No network, mail or scheduler."""
from datetime import datetime, timedelta
import hashlib
import json
import sys
from urllib.parse import urlencode

from approval import SEED, cron_hooks, saved as decisions
from audience import Document, VERSION, rows as snapshots, run, screen, submit
from harness import Site
from roundtrip import check, replace_existing, webstate, wp_image


PREFIX = 'yt-news-queue-'
QUEUE = r"""
    $approvals=new \YTNews\CampaignApprovals($wpdb,$c,$a);
    $queue=new \YTNews\RehearsalQueue($wpdb,$c,$a,$approvals);
    $table=$wpdb->prefix.'yt_news_rehearsal_queue';
"""


def args(*values):
    return '$args=json_decode('+json.dumps(json.dumps(values))+',true,32,JSON_THROW_ON_ERROR);'


def prepare(site):
    """Keep real approvals, local consent and images from the previous release."""
    wp_image(site)
    prior = run(site, SEED)
    return run(site, args(prior)+r"""
        ['cases'=>$cases,'subjects'=>$subjects,'lists'=>$lists,'users'=>$users]=$args[0];
        $service=new \YTNews\CampaignApprovals($wpdb,$c,$a);
        if(!$service->initialize(...$cases['first'])||$local->initialize_legacy()!==true){
            throw new RuntimeException('fixture setup');
        }
        $approve=static function(array $case,bool $later=false)use($service,$a){
            [$cid,$sid]=$case;
            $snapshot=$a->find($cid,$sid);
            $zone=wp_timezone_string();
            $time=$later?\YTNews\CampaignTime::options(((int)gmdate('Y')+1).'-01-02T10:00',$zone)[0]:
                         ['local'=>'','zone'=>$zone,'offset'=>'','utc'=>''];
            $intent=['campaign'=>$cid,'snapshot'=>$sid,'digest'=>$snapshot['digest'],'request_id'=>wp_generate_uuid4()]+$time;
            if(!$service->approve($intent,true))throw new RuntimeException('fixture approval');
        };
        foreach(['first','second','withdraw','expand'] as $name)$approve($cases[$name],$name==='second');
        $source=$c->find($cases['first'][0]);
        $copy=static function(array $ids,int $count)use($source,$a,$c,$approve){
            $cid=wp_generate_uuid4();$sid=wp_generate_uuid4();
            if($c->prepare($cid,(int)$source['draft_id'],(int)$source['draft_revision'],
                $source['artifact_digest'],$source['route_intent'])!==true)throw new RuntimeException('fixture preparation');
            $plan=$a->review($cid,$ids);
            if(is_wp_error($plan)||$plan['counts']['unique']!==$count||is_wp_error($a->capture($cid,$ids,$sid,$plan['digest']))){
                throw new RuntimeException('fixture capture');
            }
            $approve([$cid,$sid]);
            return [$cid,$sid];
        };
        $grant=static function(string $id,int $list,string $label)use($s,$local){
            if($s->membership($id,$list,false)!==true||is_wp_error($local->admit_legacy(
                $id,$list,1,'controller_record','TEST-'.$label,gmdate('Y-m-d H:i:s',time()-3600),true
            )))throw new RuntimeException('fixture legacy grant');
        };
        $grant($subjects['first'],$lists['second'],'OVERLAP');
        $cases['overlap']=$copy([$lists['first'],$lists['second']],2);
        $cases['erase']=$copy([$lists['expand']],1);
        $grant($subjects['zero'],$lists['withdraw'],'RECONFIRM');
        $cases['reconfirm']=$copy([$lists['withdraw']],2);
        for($i=1;$i<=22;$i++){
            $mail='batch-'.$i.'@example.invalid';
            if($s->create($mail)!==true)throw new RuntimeException('fixture identity');
            $id=$wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE email=%s',$wpdb->prefix.'yt_news_subscribers',$mail));
            $grant($id,$lists['zero'],'BATCH-'.$i);
            $subjects['batch-'.$i]=$id;
        }
        $cases['bulk']=$copy([$lists['zero']],22);
        echo json_encode(compact('cases','subjects','lists','users'));
    """)


def forms(site, campaign, uid=1):
    page = screen(site, campaign, uid=uid)
    return {key[len(PREFIX):]: form for key, form in Document(page.body).forms.items() if key.startswith(PREFIX)}


def journal(site):
    return run(site, QUEUE+r"""
        $rows=$wpdb->get_results($wpdb->prepare('SELECT * FROM %i ORDER BY campaign_id,generation',$table),ARRAY_A);
        if(!is_array($rows)||$wpdb->last_error!=='')throw new RuntimeException('queue read');
        echo json_encode($rows);
    """)


def status(site, campaign):
    return run(site, QUEUE+args(campaign)+'echo json_encode($queue->status($args[0]));')


def apply(site, campaign, operation, generation, request=None, uid=1):
    return run(site, QUEUE+args(campaign, operation, generation, request)+r"""
        [$cid,$op,$gen,$rid]=$args;
        echo json_encode($queue->apply($cid,$op,$gen,$rid??wp_generate_uuid4()));
    """, uid=uid)


def counts(state, name, generation, pending=0, simulated=0, excluded=0, cancelled=0):
    return (state['state'], state['generation'], state['pending'], state['simulated'],
            state['excluded'], state['cancelled']) == (name, generation, pending, simulated, excluded, cancelled)


def failed_batch(site, form, member, scenario):
    # The peer has no access to the writer's uncommitted state. Test both a
    # dropped connection and an independent writer trying to suppress a member.
    return run(site, QUEUE+args(form, member, scenario)+r"""
        [$form,$id,$scenario]=$args;
        $peer=new wpdb(DB_USER,DB_PASSWORD,DB_NAME,DB_HOST);
        $peer->suppress_errors(true);
        $people=$wpdb->prefix.'yt_news_subscribers';
        $old=(string)$wpdb->get_var('SELECT CONNECTION_ID()');
        if(!ctype_digit($old)||$peer->query('SET SESSION innodb_lock_wait_timeout=1')===false)throw new RuntimeException('peer');
        $hit=false;$blocked=false;
        $inject=static function($sql)use($peer,$old,$table,$scenario,$people,$id,&$hit,&$blocked){
            $match=$scenario==='commit'?trim($sql)==='COMMIT':str_starts_with(ltrim($sql),'INSERT INTO `'.$table.'`');
            if($hit||!$match)return $sql;
            $hit=true;
            if($scenario!=='contention'){
                if($peer->query('KILL CONNECTION '.(int)$old)===false)throw new RuntimeException('fixture disconnect');
                return $sql;
            }
            if($peer->query('START TRANSACTION')===false)throw new RuntimeException('fixture transaction');
            try{
                $n=$peer->update($people,['status'=>'suppressed'],['id'=>$id]);
                $blocked=$n===false&&stripos($peer->last_error,'lock wait timeout')!==false;
            }finally{$peer->query('ROLLBACK');}
            return 'INSERT INTO missing_queue_fixture_table (id) VALUES (0)';
        };
        add_filter('query',$inject,5);
        try{$result=$queue->apply($form['campaign'],'run',(int)$form['generation'],$form['request_id']);}
        finally{remove_filter('query',$inject,5);}
        $new=(string)$wpdb->get_var('SELECT CONNECTION_ID()');
        $rows=$peer->get_var($peer->prepare('SELECT COUNT(*) FROM %i WHERE request_id=%s',$table,$form['request_id']));
        $peer->close();
        echo json_encode($hit&&!in_array($result,['ok','replay'],true)&&(string)$rows==='0'&&ctype_digit($new)
            &&($scenario==='contention'?($blocked&&$old===$new):$old!==$new));
    """)


def denied_tampering(site, campaign):
    # SQL projections and historical payloads must both be authenticated.
    return run(site, QUEUE+args(campaign)+r"""
        $cid=$args[0];$state=$queue->status($cid);
        if(!is_array($state))throw new RuntimeException('tamper precondition');
        $out=[];
        foreach([['units'=>19],['digest'=>str_repeat('0',64)],['actor_id'=>42]] as $change){
            if($wpdb->query('START TRANSACTION')===false)throw new RuntimeException('tamper transaction');
            try{
                if($wpdb->update($table,$change,['campaign_id'=>$cid,'generation'=>$state['generation']])!==1){
                    throw new RuntimeException('tamper update');
                }
                $out[]=$queue->status($cid)===false;
            }finally{$wpdb->query('ROLLBACK');}
        }
        echo json_encode(!in_array(false,$out,true)&&$queue->status($cid)===$state);
    """)


def controls(site, data):
    cid = data['cases']['first'][0]
    delegate = data['users']['both']
    init = forms(site, cid)['init']
    check(run(site, QUEUE+r"""
        echo json_encode($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$wpdb->esc_like($table)))===null);
    """), 'Viewing approval after upgrade creates no queue table')
    check('init' not in forms(site, cid, delegate), 'Controller has no storage setup control')
    check(submit(site, dict(init, _wpnonce='invalid')).status == 403, 'Forged setup refused')
    check(submit(site, init).status == 303 and journal(site) == [], 'Initialize empty queue explicitly')
    check(submit(site, init).status == 303 and journal(site) == [], 'Repeat setup is harmless')
    zero = data['cases']['zero'][0]
    check(not forms(site, zero) and apply(site, zero, 'stage', 0) not in ('ok','replay'),
          'Unapproved campaign has no controls or service bypass')
    for name in ('prepare', 'control'):
        check(not forms(site, cid, data['users'][name]), name+' alone confers no queue controls')
    stage = forms(site, cid, delegate)['stage']
    check(stage['campaign'] == cid and stage['operation'] == 'stage' and stage['generation'] == '0'
          and stage['request_id'] and stage['_wpnonce'], 'Signed command binds initial state')
    check(submit(site, stage, uid=0).status in (400,403), 'Anonymous command refused')
    check(site.request('post', uri='/wp-admin/admin-post.php?'+urlencode(stage), uid=delegate).status == 403,
          'GET cannot execute a signed command')
    check(submit(site, stage).status == 403, 'Signed command is actor-specific')
    for field, value in [('_wpnonce','x'), ('campaign',zero), ('operation','run'), ('generation','1'),
                         ('generation','00'), ('request_id',init['request_id'])]:
        check(submit(site, dict(stage, **{field:value}), delegate).status == 403, 'Changed '+field+' denied')
    check(journal(site) == [] and status(site, cid) is None, 'Refused controls leave storage empty')
    submitted = submit(site, stage, delegate)
    check(submitted.status == 303 and submitted.location.endswith('&campaign='+cid+'#yt-news-queue'),
          'Authorized controller returns to the same queue')
    first = journal(site)
    check(len(first) == 1 and first[0]['request_id'] == stage['request_id'] and int(first[0]['actor_id']) == delegate
          and counts(status(site,cid),'ready',1,pending=1), 'One pending ordinal with the original request and operator')
    check(submit(site, stage, delegate).status == 303 and journal(site) == first, 'Stage replay is idempotent')
    check(apply(site, cid, 'stage', 0, stage['request_id']) not in ('ok','replay'), 'Replay cannot change actor')
    check(apply(site, cid, 'pause', 1, stage['request_id'], delegate) not in ('ok','replay'),
          'Reusing a request for a new action is refused')
    check('run' not in forms(site, cid, delegate) and apply(site, cid, 'run', 1, uid=delegate) not in ('ok','replay'),
          'Controller cannot operate the worker without a separate grant')
    current = forms(site, cid)
    check(submit(site, current['pause']).status == 303 and counts(status(site,cid),'paused',2,pending=1),
          'Pause retains pending work')
    check(submit(site, current['run']).status == 409 and apply(site, cid, 'run', 2) not in ('ok','replay'),
          'Both obsolete and current-generation attempts fail while paused')
    paused = forms(site, cid)
    check('run' not in paused and 'resume' in paused, 'Paused queue offers explicit resume')
    check(submit(site, dict(paused['resume'],ack='')).status == 422, 'Resume needs acknowledgement')
    check(submit(site, paused['resume']).status == 303 and counts(status(site,cid),'ready',3,pending=1),
          'Reviewed resume preserves the original job')
    check(submit(site, current['run']).status == 409, 'A pre-pause run cannot become valid after resume')
    check(run(site, args(delegate)+r"""
        $u=new WP_User($args[0]);$u->add_cap(\YTNews\Access::OPERATE);
        echo json_encode($u->has_cap(\YTNews\Access::OPERATE));
    """), 'Explicitly grant operation to the controller')
    batch = forms(site, cid, delegate)['run']
    for cap in ('yt_news_prepare_campaigns','yt_news_control_campaigns','yt_news_operate_delivery'):
        revoke = r"""add_filter('map_meta_cap',static function($caps,$cap){
            return $cap==='"""+cap+r"""'?['do_not_allow']:$caps;
        },100,2);"""
        check(site.request('post', uid=delegate, post=batch, early=revoke).status == 403,
              'Recheck '+cap+' after the batch form has been issued')

    before = journal(site)
    picture = site.work/'wp-content/uploads/2026/12/garden.png'
    held = picture.with_suffix('.held')
    picture.rename(held)
    try:
        check(submit(site,batch,delegate).status == 409 and journal(site) == before,
              'An unavailable approved image blocks the batch without advancing work')
    finally:
        held.rename(picture)
    check(run(site, QUEUE+args(cid)+r"""
        $peer=new wpdb(DB_USER,DB_PASSWORD,DB_NAME,DB_HOST);
        $peer->set_prefix($wpdb->prefix);
        $lock=new \YTNews\SuppressionKeys($peer);
        if(!$lock->acquire())throw new RuntimeException('peer lock unavailable');
        try{$result=$queue->apply($args[0],'run',3,wp_generate_uuid4());}
        finally{$lock->release();$peer->close();}
        echo json_encode(!in_array($result,['ok','replay'],true));
    """) and journal(site) == before, 'Competing site permit prevents a second batch')
    for scenario in ('insert','commit','contention'):
        check(failed_batch(site,batch,data['subjects']['first'],scenario) and journal(site) == before,
              'Rollback and no false success under '+scenario+' fault')
    competing = forms(site, cid)['run']
    check(submit(site,batch,delegate).status == 303 and counts(status(site,cid),'complete',4,simulated=1),
          'Clean retry after interruption simulates the single recipient')
    done = journal(site)
    check([r['action'] for r in done] == ['stage','pause','resume','run']
          and [int(r['units']) for r in done] == [0,0,0,1] and int(done[-1]['actor_id']) == delegate,
          'Journal records one simulation and all control changes')
    check(submit(site,batch,delegate).status == 303 and journal(site) == done, 'Lost response replay never runs another batch')
    check(submit(site,competing).status == 409 and journal(site) == done, 'Competing signed request cannot repeat the batch')
    check(not forms(site,cid) and 'Simulated</th><td>1</td>' in screen(site,cid).body,
          'Complete queue shows aggregate counts with no executable controls')
    check(denied_tampering(site,cid) and journal(site) == done, 'Corrupt ledger count, digest or actor fails closed')


def scheduled(site, case, prior):
    cid = case[0]
    due = json.loads(next(r for r in prior if r['campaign_id'] == cid)['payload'])['timing']['utc']
    check(apply(site,cid,'stage',0) == 'ok', 'Stage future work before its approved instant')
    state = status(site,cid)
    check(state['scheduled'] and state['due'] == due and counts(state,'ready',1,pending=1),
          'Scheduled work retains the approved UTC instant')
    controls = forms(site,cid)
    check('run' not in controls and apply(site,cid,'run',1) == 'early', 'No early start from UI or service')
    stop = controls['stop']
    check(submit(site,dict(stop,ack='')).status == 422, 'Permanent stop requires confirmation')
    check(submit(site,stop).status == 303 and counts(status(site,cid),'stopped',2,cancelled=1),
          'Stop cancels all unstarted jobs')
    check(not forms(site,cid) and all(apply(site,cid,op,2) not in ('ok','replay') for op in ('resume','stage','run'))
          and counts(status(site,cid),'stopped',2,cancelled=1), 'Stopped campaign cannot resume or restage')


def eligibility(site, data):
    ids = {key:case[0] for key,case in data['cases'].items()}
    for name in ('overlap','withdraw','expand','erase','reconfirm','bulk'):
        check(apply(site,ids[name],'stage',0) == 'ok', 'Stage '+name+' fixture')
    check(counts(status(site,ids['overlap']),'ready',1,pending=2), 'Three qualifying origins produce two jobs')
    check(apply(site,ids['reconfirm'],'pause',1) == 'ok', 'Pause before new confirmation')
    check(run(site,args(data['subjects'],data['lists'],ids['withdraw'])+r"""
        [$who,$lists]=$args;
        foreach(['first','withdraw','zero'] as $key){
            $list=$lists[$key==='zero'?'withdraw':$key];
            if(is_wp_error($local->action('withdraw',$who[$key],$list,1)))throw new RuntimeException('withdrawal');
        }
        $id=$who['zero'];$list=$lists['withdraw'];
        $r=$local->action('request',$id,$list,1,true);
        if(is_wp_error($r)||is_wp_error($local->action('confirm',$id,$list,1,true,$r['token'],$r['intent']))){
            throw new RuntimeException('fixture confirmation');
        }
        if(is_wp_error($local->action('hold',$who['second'],0,0,true,'',0,'complaint')))throw new RuntimeException('hold');
        $list=$lists['expand'];
        if($s->membership($id,$list,false)!==true||is_wp_error($local->admit_legacy(
            $id,$list,1,'controller_record','TEST-ADDED',gmdate('Y-m-d H:i:s',time()-3600),true
        )))throw new RuntimeException('expanded list');
        echo json_encode([$a->review($args[2],[$lists['withdraw']])['counts']['unique'],
                          $a->review($args[2],[$list])['counts']['unique']]);
    """) == [1,2], 'Current audiences include fresh evidence and an added member')
    for name, action, simulated, excluded, label in [
        ('withdraw','run',0,1,'A withdrawal before the batch excludes the original job'),
        ('reconfirm','resume',0,2,'Review on resume cannot reinstate a withdrawn and reconfirmed member'),
        ('overlap','run',1,1,'One original origin survives while a complaint blocks the other person'),
        ('expand','run',1,0,'New consent cannot expand the frozen audience'),
    ]:
        gen = 2 if action == 'resume' else 1
        check(apply(site,ids[name],action,gen) == 'ok'
              and counts(status(site,ids[name]),'complete',gen+1,simulated=simulated,excluded=excluded), label)


def batch_limit(site, cid):
    check(counts(status(site,cid),'ready',1,pending=22), 'Larger campaign starts with one pending job per eligible member')
    batch = forms(site,cid)['run']
    check(submit(site,batch).status == 303, 'Run one capacity-limited batch')
    rows = journal(site)
    progress = status(site,cid)
    # Derive available capacity from actual UTC rows to allow slow test hosts.
    instant = next(r['occurred_at'] for r in rows if r['request_id'] == batch['request_id'])
    start = datetime.fromisoformat(instant) - timedelta(seconds=60)
    used = sum(int(r['units']) for r in rows if start < datetime.fromisoformat(r['occurred_at']) <= datetime.fromisoformat(instant))
    done = progress['simulated']
    check(used == 20 and 0 < done <= 20 and counts(progress,'ready',2,pending=22-done,simulated=done),
          'One rolling minute is shared across campaigns and leaves the excess pending')
    check(progress['capacity'] == 0 and progress['refresh'] and 'run' not in forms(site,cid)
          and progress['refresh']+' UTC' in screen(site,cid).body, 'Show the next budget window instead of a blocked run control')
    check(submit(site,batch).status == 303 and journal(site) == rows, 'Replaying a partial batch cannot consume the next one')
    check(apply(site,cid,'run',2) == 'rate' and journal(site) == rows, 'Exhausted budget survives a fresh request')
    check(apply(site,cid,'stop',2) == 'ok' and counts(status(site,cid),'stopped',3,simulated=done,cancelled=22-done),
          'Stopping partial work preserves prior results and cancels only pending ordinals')


def erasure(site, cid, person, batch):
    check(run(site,args(person)+r"""
        $id=$args[0];$privacy=new \YTNews\PrivacyRequests($wpdb,$s);
        if($privacy->initialize()!==true||!\YTNews\AuditTrail::initialize($wpdb)||$s->initialize_markers()!==true
            ||$s->suppress($id)!==true||is_wp_error($privacy->action('create_erase',$id)))throw new RuntimeException('erase setup');
        $rid=$privacy->inspect($id)['rows'][0]['id'];
        if(is_wp_error($privacy->action('verify_erase',$id,$rid,true)))throw new RuntimeException('erase verify');
        echo json_encode(!is_wp_error($s->erase_synthetic($id,$rid,true)));
    """) and person not in json.dumps(snapshots(site)), 'Verified erasure removes the person from every original snapshot')
    retired = status(site,cid)
    check(not retired['available'] and counts(retired,'ready',1,pending=1) and 'run' not in forms(site,cid),
          'Retired approval cannot be used to remap a pending ordinal')
    check(submit(site,batch).status == 409 and status(site,cid) == retired, 'Prior signed run fails after retirement')
    check(submit(site,forms(site,cid)['stop']).status == 303 and counts(status(site,cid),'stopped',2,cancelled=1),
          'The operator can still close a retired queue')


def integrity(rows, data):
    raw = json.dumps(rows)
    check('@example.invalid' not in raw and all(person not in raw for person in data['subjects'].values()),
          'No recipient addresses or subscriber IDs in queue history')
    check(len(rows) == len({r['request_id'] for r in rows}), 'One event per accepted command across all campaigns')
    heads = {}
    for row in rows:
        payload = json.loads(row['payload'])
        cid = row['campaign_id']
        if payload['previous'] != heads.get(cid,'') or payload['format'] != 'local-rehearsal-v1':
            raise AssertionError('Queue history link changed')
        columns = ('campaign_id','generation','request_id','actor_id','action','occurred_at','units','payload')
        encoded = json.dumps({k:row[k] for k in columns},separators=(',',':'))
        heads[cid] = hashlib.sha256(encoded.encode()).hexdigest()
        if row['digest'] != heads[cid]:
            raise AssertionError('Queue event checksum changed')
    check(len(heads) == 8, 'All eight independently reconstructed event chains match the recorded digests')


def main():
    if not __debug__ or len(sys.argv) != 3:
        raise SystemExit('python3 tests/editor/rehearsal.py ALPHA51.zip ALPHA50.zip')
    with Site(plugin=sys.argv[2], theme='59') as site:
        check(site.request('admin', after=VERSION).body == '0.1.0-alpha.50', 'Prior approval build active')
        data = prepare(site)
        cases = data['cases']
        before, prior, frozen, hooks = webstate(site), decisions(site), snapshots(site), cron_hooks(site)
        check(len(prior) == 8, 'Eight approvals prepared before the upgrade')
        replace_existing(site,sys.argv[1])
        check(site.request('admin', after=VERSION).body == '0.1.0-alpha.115' and decisions(site) == prior,
              'In-place upgrade preserves earlier decisions')
        controls(site,data)
        scheduled(site,cases['second'],prior)
        eligibility(site,data)
        erase_form = forms(site,cases['erase'][0])['run']
        batch_limit(site,cases['bulk'][0])
        check(snapshots(site) == frozen, 'Queue operations leave frozen audience rows byte-identical')
        erasure(site,cases['erase'][0],data['subjects']['expand'],erase_form)
        integrity(journal(site),data)
        check(decisions(site) == prior and webstate(site) == before, 'Historical approvals and website remain unchanged')
        check(run(site,r"""echo json_encode(get_option(\YTNews\Foundation::STATE)['dispatch_inhibited']);""")
              and cron_hooks(site) == hooks, 'Mail remains inhibited and scheduler registrations are unchanged')
        print('M03d queue checks complete')


if __name__ == '__main__':
    main()
