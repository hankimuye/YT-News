"""M03e. Upgrade a disposable 5.0.59 site and exercise the local-only WP-Cron worker."""
from datetime import datetime, timezone
import json
import sys
from urllib.parse import urlencode

from approval import cron_hooks, saved as decisions
from audience import Document, VERSION, rows as snapshots, run, screen, submit
from harness import Site
from rehearsal import apply, args, counts, forms, journal, prepare, status
from roundtrip import check, replace_existing, webstate


HOOK = 'yt_news_rehearsal_tick'
WORKER = r'\YTNews\RehearsalWorker'
REPORT = 'echo json_encode(' + WORKER + '::report());'


class WorkerSite(Site):
    """The fixture's PHP processes share a chosen YT News UTC clock.

    Supply namespaced clock functions in the isolated harness only. WordPress,
    MySQL and the host clock are untouched. No plugin switch or HTTP parameter
    can manipulate time. Existing approval timestamps predate the first tick.
    """
    now = None

    def request(self, *args, early='', **kwargs):
        if self.now is not None:
            early = r"""
                namespace YTNews {
                    function time(): int {return """ + str(int(self.now)) + r""";}
                    function gmdate(string $format, ?int $timestamp=null): string {
                        return \gmdate($format,$timestamp??time());
                    }
                }
                namespace {""" + early + '}'
        return super().request(*args, early=early, **kwargs)


def utc(value):
    return datetime.fromtimestamp(value, timezone.utc).strftime('%Y-%m-%d %H:%M:%S')


def report(site):
    return run(site, REPORT)


def settings(site, cid, uid=1):
    prefix = 'yt-news-worker-'
    doc = Document(screen(site, cid, uid=uid).body)
    return {key[len(prefix):]: form for key, form in doc.forms.items() if key.startswith(prefix)}


def tick(site, seconds=60, before='', after='', hook=True, cron=True):
    """Invoke the WordPress callback on an anonymous, non-admin request."""
    site.now += seconds
    setup = "define('DOING_CRON',true);" if cron else ''
    invoke = 'do_action(Worker::HOOK);' if hook else 'Worker::run();'
    output = site.request('cron', uid=0, early=setup, after=r"""
        use YTNews\RehearsalWorker as Worker;
        global $wpdb;
        if(is_admin()||get_current_user_id()!==0)throw new RuntimeException('anonymous request expected');
        $changed=false;
        add_action('set_current_user',static function()use(&$changed){$changed=true;},-999);
        """ + before + invoke + after + r"""
        if($changed||get_current_user_id()!==0)throw new RuntimeException('unexpected account switch');
        echo json_encode(Worker::report());
    """)
    if output.status != 200:
        raise AssertionError('Wrong callback status')
    return output.json


def commands(site, cid):
    return [row for row in journal(site) if row['campaign_id'] == cid]


def delegated_approval(site, data):
    # The empty candidate left the ninth campaign without a decision. Save a
    # different audience on that same campaign and approve as the controller.
    cid = data['cases']['zero'][0]
    check(run(site, args(cid,data['lists']['expand'])+r"""
        [$cid,$list]=$args;
        $plan=$a->review($cid,[$list]);
        $sid=wp_generate_uuid4();
        if(is_wp_error($plan)||$plan['counts']['unique']!==1
            ||is_wp_error($a->capture($cid,[$list],$sid,$plan['digest']))){
            throw new RuntimeException('delegated snapshot');
        }
        $intent=['campaign'=>$cid,'snapshot'=>$sid,'digest'=>$plan['digest'],'request_id'=>wp_generate_uuid4(),
                 'local'=>'','zone'=>wp_timezone_string(),'offset'=>'','utc'=>''];
        $service=new \YTNews\CampaignApprovals($wpdb,$c,$a);
        echo json_encode($service->approve($intent,true)&&$service->history($cid)['actor']===get_current_user_id());
    """,uid=data['users']['both']), 'Separate controller approves an additional campaign before upgrade')


def old_queues(site, ids):
    check(submit(site,forms(site,ids['first'])['init']).status == 303, 'Initialize alpha.51 queue storage')
    for case in ('first','second','withdraw','expand'):
        check(apply(site,ids[case],'stage',0) == 'ok','Stage alpha.51 '+case+' campaign')
    check(apply(site,ids['first'],'run',1) == 'ok' and counts(status(site,ids['first']),'complete',2,simulated=1),
          'Complete an ordinary queue before upgrade')
    check(apply(site,ids['withdraw'],'pause',1) == 'ok', 'Pause another queue before upgrade')


def opt_in(site, ids, delegate):
    cid = ids['expand']
    prior = journal(site)
    off = report(site)
    check(not off['enabled'] and off['next'] is None and off['revision']=='none', 'Automatic processing starts disabled')
    check(tick(site)['enabled'] is False and journal(site) == prior,'An unsolicited callback cannot opt in')
    check(not settings(site,cid,delegate), 'The campaign controller cannot configure the scheduler')
    check('drill' not in forms(site,ids['overlap'],delegate)
          and apply(site,ids['overlap'],'drill',0,uid=delegate) not in ('ok','replay'),
          'A drill also requires the operator capability')
    check(run(site, args(delegate)+r"""
        $u=new WP_User($args[0]);$u->add_cap(\YTNews\Access::OPERATE);
        echo json_encode($u->has_cap(\YTNews\Access::OPERATE));
    """), 'Grant batch operation to a delegated controller')
    check(not settings(site,cid,delegate) and not run(site,r"""
        echo json_encode(\YTNews\RehearsalWorker::configure(true,'none'));
    """, uid=delegate), 'The operator still lacks site-wide configuration rights')
    enable = settings(site,cid)['enable']
    check(enable['operation']=='enable' and enable['action']=='yt_news_rehearsal_worker' and enable['revision']=='none'
          and enable['campaign']==cid and enable['ack']=='yes' and enable['_wpnonce'], 'Signed opt-in form bound to campaign and revision')
    check(submit(site,enable,uid=0).status in (400,403), 'Anonymous opt-in denied')
    check(submit(site,enable,uid=delegate).status == 403, 'Operator cannot reuse the administrator form')
    check(site.request('post',uri='/wp-admin/admin-post.php?'+urlencode(enable)).status == 403,'GET cannot start the worker')
    for field, value in [('_wpnonce','invalid'),('operation','disable'),('campaign',ids['first']),('revision',ids['second'])]:
        check(submit(site,dict(enable,**{field:value})).status == 403, 'Reject changed opt-in '+field)
    check(submit(site,dict(enable,ack='')).status == 422, 'Explicit acknowledgement for all queued campaigns')
    check(report(site)==off and journal(site)==prior, 'Invalid settings leave the queue and scheduler untouched')
    check(run(site,r"""
        deactivate_plugins('yt-news/yt-news.php');
        echo json_encode(!is_plugin_active('yt-news/yt-news.php'));
    """) and site.request('activate').body=='activated', 'Cycle the plugin before first opt-in')
    check(submit(site,enable).status==409 and not report(site)['enabled'],
          'A previously signed first-use form cannot enable a reactivated plugin')
    enable = settings(site,cid)['enable']
    enabled = submit(site,enable)
    check(enabled.status == 303 and 'campaign='+cid in enabled.location, 'Enable and return to the chosen campaign')
    current = report(site)
    check(current['enabled'] and current['next'] and current['revision']!='none', 'Enable creates a new worker revision')
    check(submit(site,enable).status == 409 and report(site)['revision']==current['revision'],
          'A stale settings request cannot replace the new configuration')
    events = cron_hooks(site)
    check(sum(n for name,_,n in events if name==HOOK)==1 and run(site,r"""
        $hook=\YTNews\RehearsalWorker::HOOK;
        $event=wp_get_scheduled_event($hook);
        echo json_encode($hook==='yt_news_rehearsal_tick'&&$event&&$event->args===[]&&(int)$event->interval===60);
    """), 'Exactly one recurring one-minute event with no recipient arguments')
    check(journal(site)==prior, 'Configuring the worker does not process work')
    check(apply(site,cid,'tick',1) not in ('ok','replay'), 'A signed-in operator cannot request a cron transition directly')
    tick(site, hook=False)
    tick(site, cron=False)
    check(journal(site)==prior, 'Direct invocation and ordinary non-cron hooks cannot run the queue')
    revoked = tick(site, before=r"""
        add_filter('map_meta_cap',static function($caps,$name){
            return $name==='yt_news_operate_delivery'?['do_not_allow']:$caps;
        },999,2);
    """)
    check(revoked['result']=='blocked' and not revoked['healthy'] and journal(site)==prior,
          'Revoked operation permission prevents an unattended batch')
    moved = tick(site, before=r"""
        add_filter('home_url',static fn()=> 'https://moved.example.invalid/',999);
    """)
    check(moved['result']=='blocked' and journal(site)==prior,
          'A site identity change blocks the inherited worker configuration')
    return enable


def interrupt(site, when, seconds=60):
    # Only a disposable server. Interrupt the original database session at
    # the journal boundary and require the independent peer to observe it.
    result = tick(site, seconds, before=args(when)+r"""
        $phase=$args[0];
        $peer=new wpdb(DB_USER,DB_PASSWORD,DB_NAME,DB_HOST);
        $old=(string)$wpdb->get_var('SELECT CONNECTION_ID()');
        $table=$wpdb->prefix.'yt_news_rehearsal_queue';
        $inserting=false;$committed=false;$hit=false;
        $interrupt=static function($sql)use($peer,$old,$table,$phase,&$inserting,&$committed,&$hit){
            if(str_starts_with(ltrim($sql),'INSERT INTO `'.$table.'`'))$inserting=true;
            if(!$inserting||$hit)return $sql;
            $disconnect=$phase==='insert'||($phase==='after'&&$committed);
            if(trim($sql)==='COMMIT'){
                $committed=true;
                $disconnect=$phase==='commit';
            }
            if($disconnect){
                // The independent peer also invokes the global query filter.
                $hit=true;
                if(!ctype_digit($old)||$peer->query('KILL CONNECTION '.(int)$old)===false){
                    throw new RuntimeException('fixture disconnect');
                }
            }
            return $sql;
        };
        add_filter('query',$interrupt,5);
    """, after=r"""
        remove_filter('query',$interrupt,5);
        $peer->close();
        if(!$hit||(string)$wpdb->get_var('SELECT CONNECTION_ID()')===$old){
            throw new RuntimeException('worker interruption did not change sessions');
        }
    """)
    return result


def ordinary(site, ids, data):
    cid = ids['expand']
    before = journal(site)
    blocked = tick(site, before=r"""
        $peer=new wpdb(DB_USER,DB_PASSWORD,DB_NAME,DB_HOST);
        $peer->set_prefix($wpdb->prefix);
        $lock=new \YTNews\SuppressionKeys($peer);
        if(!$lock->acquire())throw new RuntimeException('peer lock');
    """, after=r"""
        $lock->release();$peer->close();
    """)
    check(blocked['result']=='blocked' and journal(site)==before, 'Competing site lock blocks autonomous work')
    for phase in ('insert','commit'):
        lost = interrupt(site,phase)
        check(lost['result']=='blocked' and journal(site)==before, 'Worker disconnect at '+phase+' leaves the original job pending')
        check(tick(site,0)['last']==lost['last'] and journal(site)==before, 'Interrupted '+phase+' cannot start a second batch in the same minute')
    result = tick(site)
    rows = commands(site,cid)
    check(result['result']=='processed' and result['last']==utc(site.now), 'A genuine anonymous cron callback records its opportunity')
    check(len(rows)==2 and rows[-1]['action']=='tick' and int(rows[-1]['actor_id'])==1 and int(rows[-1]['units'])==1,
          'Cron records the enabling operator and one simulated outcome')
    check(counts(status(site,cid),'complete',2,simulated=1), 'Existing ordinary jobs still use the success simulation')
    check(counts(status(site,ids['withdraw']),'paused',2,pending=1) and status(site,ids['second'])['scheduled'],
          'Paused and future queues do not run')
    check(apply(site,ids['reconfirm'],'stage',0)=='ok', 'Queue another approved campaign after opt-in')
    before = journal(site)
    tick(site,0)
    tick(site,59)
    check(journal(site)==before,'Duplicate and sub-minute callbacks cannot consume the next campaign')
    lost = interrupt(site,'after',1)
    check(lost['result']=='blocked' and counts(status(site,ids['reconfirm']),'complete',2,simulated=2),
          'Lost acknowledgement after COMMIT preserves the two simulated results')
    committed = journal(site)
    tick(site)
    check(journal(site)==committed, 'A new opportunity cannot replay committed work after a lost acknowledgement')
    check(apply(site,ids['withdraw'],'resume',2)=='ok' and run(site,args(data['subjects']['withdraw'],data['lists']['withdraw'])+r"""
        echo json_encode(!is_wp_error($local->action('withdraw',$args[0],$args[1],1)));
    """), 'Withdraw original consent after resuming')
    tick(site)
    check(counts(status(site,ids['withdraw']),'complete',4,excluded=1)
          and int(commands(site,ids['withdraw'])[-1]['units'])==0, 'Cron rechecks current consent and excludes without a simulated attempt')


def small_drill(site, ids, delegate):
    cid = ids['overlap']
    options = forms(site,cid,delegate)
    check('stage' in options and 'drill' in options, 'Operators can choose between a normal queue and a failure drill')
    drill = options['drill']
    check(submit(site,dict(drill,operation='stage'),delegate).status==403, 'A drill request cannot become ordinary staging')
    check(submit(site,dict(drill,ack=''),delegate).status==422 and status(site,cid) is None, 'Failure drill requires deliberate acknowledgement')
    check(submit(site,drill,delegate).status==303 and status(site,cid)['drill'], 'Record the separate drill choice')
    check(submit(site,options['stage'],delegate).status==409, 'The previous stage form cannot override a drill')
    tick(site)
    first = status(site,cid)
    check(first['retry']==1 and first['failed']==1 and first['attempts']==2 and first['pending']==0
          and first['waiting'] and first['next_retry']==utc(site.now+300), 'Transient waits five minutes and permanent failure is terminal')
    body = screen(site,cid).body
    check(first['next_retry'] in body and 'run' not in forms(site,cid), 'Retry time shown without a premature run button')
    check(apply(site,cid,'run',2)=='waiting', 'Manual attempts cannot skip retry backoff')
    check(apply(site,cid,'pause',2)=='ok' and apply(site,cid,'resume',3)=='ok'
          and status(site,cid)['next_retry']==first['next_retry'], 'Pause and resume preserve the retry clock')
    tick(site,120)
    check(status(site,cid)['attempts']==2, 'A premature scheduled callback cannot retry')
    check(apply(site,cid,'stop',4)=='ok', 'Stop a queue while a retry is pending')
    tick(site,180)
    stopped = status(site,cid)
    check(stopped['state']=='stopped' and stopped['cancelled']==1 and stopped['failed']==1
          and stopped['attempts']==2 and stopped['retry']==0, 'A stopped retry stays cancelled when its due time arrives')


def bulk_drill(site, ids):
    cid = ids['bulk']
    check(submit(site,forms(site,cid)['drill']).status==303, 'Stage 22 synthetic positions for an automatic failure drill')
    tick(site)
    initial = site.now
    first = status(site,cid)
    check(first['attempts']==20 and first['pending']==2 and first['retry']==8 and first['failed']==4
          and first['simulated']==4 and first['uncertain']==4, 'First batch classifies every position and caps attempts at twenty')
    check(first['capacity']==0 and first['refresh']==utc(initial+60)
          and apply(site,cid,'run',first['generation'])=='rate', 'Ordinary operator controls share the automatic rate reservation')
    tick(site)
    second = status(site,cid)
    check(second['attempts']==22 and second['failed']==5 and second['retry']==9 and second['waiting']
          and second['next_retry']==utc(initial+300), 'Second batch processes only two genuinely new positions')
    tick(site,180)
    check(status(site,cid)['attempts']==22, 'No premature retries after four minutes')
    tick(site)
    partial = status(site,cid)
    check(partial['attempts']==30 and partial['retry']==5 and partial['simulated']==8
          and partial['next_retry']==utc(initial+360), 'Only eight due retries advance at the first boundary')
    tick(site)
    extended = status(site,cid)
    check(extended['attempts']==31 and extended['retry']==4 and extended['simulated']==9
          and extended['next_retry']==utc(initial+2100), 'The remaining safe retries wait thirty minutes after attempt two')
    tick(site,1680)
    check(status(site,cid)['attempts']==31,'The longer retry window still holds after 29 minutes')
    tick(site)
    final = status(site,cid)
    check(final['state']=='complete' and final['attempts']==35 and final['simulated']==9 and final['exhausted']==4
          and final['uncertain']==4 and final['failed']==5 and final['pending']==final['retry']==0,
          'All 22 recipients reconcile to nine successes, five permanent, four exhausted and four uncertain')
    rows = commands(site,cid)
    check([int(r['units']) for r in rows if r['action']=='tick']==[20,2,8,1,4]
          and len({r['request_id'] for r in rows})==len(rows), 'Every automatic attempt consumes one unit under a unique request')
    check(not forms(site,cid) and apply(site,cid,'run',final['generation']) not in ('ok','replay'),
          'Complete queue offers no manual retry for uncertain outcomes')
    check('Complete with exceptions' in screen(site,cid).body,
          'A completed drill with unresolved outcomes never reports ordinary success')
    tick(site,3600)
    check(commands(site,cid)==rows, 'Further scheduler opportunities never repeat uncertain, permanent or exhausted jobs')


def revoked_approval(site, cid, delegate):
    check(apply(site,cid,'stage',0)=='ok' and status(site,cid)['available'],
          'Administrator stages an audience approved by the delegated controller')
    batch = forms(site,cid)['run']
    before = journal(site)
    check(run(site,args(delegate)+r"""
        $user=new WP_User($args[0]);
        $user->remove_cap(\YTNews\Access::CONTROL);
        echo json_encode($user->has_cap(\YTNews\Access::PREPARE)&&!$user->has_cap(\YTNews\Access::CONTROL));
    """), 'Revoke the original approver’s campaign control permission')
    held = status(site,cid)
    check(not held['available'] and counts(held,'ready',1,pending=1) and 'run' not in forms(site,cid),
          'Withdrawal of approval authority hides the operator run control')
    check(submit(site,batch).status==409 and journal(site)==before,
          'An authorized administrator cannot run a revoked approval with an earlier signed form')
    tick(site)
    check(journal(site)==before and not status(site,cid)['available'],
          'The worker operator cannot substitute for the original approver')
    check(submit(site,forms(site,cid)['pause']).status==303 and counts(status(site,cid),'paused',2,pending=1),
          'Revoked approval still permits a signed pause')
    check(submit(site,forms(site,cid)['stop']).status==303 and counts(status(site,cid),'stopped',3,cancelled=1),
          'Revoked approval still permits a signed stop')


def shutdown(site, ids, stale):
    cid = ids['erase']
    check(apply(site,cid,'stage',0)=='ok', 'Stage one pending job for lifecycle checks')
    before = journal(site)
    check(run(site,r"""
        $beat=get_option('yt_news_rehearsal_heartbeat');
        $beat['last']="2026-12-18 12:00:0\0";
        update_option('yt_news_rehearsal_heartbeat',$beat,false);
        echo json_encode(get_option('yt_news_rehearsal_heartbeat')===$beat);
    """), 'Inject a malformed heartbeat containing a NUL byte')
    invalid = report(site)
    check(invalid['enabled'] and not invalid['healthy'] and invalid['last'] is None
          and 'enable' in settings(site,cid), 'Malformed timestamp shows an unhealthy worker and offers repair')
    tick(site)
    check(journal(site)==before, 'Malformed heartbeat cannot start a batch')
    check(run(site,r"""
        update_option('yt_news_rehearsal_heartbeat',['unknown'=>true],false);
        echo json_encode(!\YTNews\RehearsalWorker::report()['healthy']);
    """), 'A heartbeat without a revision requires repair')
    check(submit(site,settings(site,cid)['enable']).status==303 and report(site)['healthy']
          and journal(site)==before, 'Explicit repair clears an unreadable heartbeat without processing jobs')
    check(run(site,r"""
        echo json_encode(wp_clear_scheduled_hook(\YTNews\RehearsalWorker::HOOK,[],true)===1);
    """), 'Remove the dedicated event to reproduce a missed schedule')
    missing = tick(site)
    check(missing['enabled'] and not missing['healthy'] and missing['next'] is None and journal(site)==before,
          'Missing event blocks processing and leaves the queue intact')
    repair = settings(site,cid)['enable']
    check(submit(site,repair).status==303 and report(site)['healthy']
          and sum(n for name,_,n in cron_hooks(site) if name==HOOK)==1 and journal(site)==before,
          'Explicit repair schedules one event without running the queue')
    check(submit(site,repair).status==409, 'A repeated repair cannot replace the restored event')
    held = tick(site,86401)
    check(held['result']=='blocked' and status(site,cid)['stale'] and journal(site)==before,
          'Automatic work idle for over 24 hours needs review')
    controls = forms(site,cid)
    check('run' not in controls and apply(site,cid,'run',1)=='stale',
          'Manual processing cannot bypass the stale hold')
    check(submit(site,controls['pause']).status==303 and submit(site,forms(site,cid)['resume']).status==303
          and not status(site,cid)['stale'] and counts(status(site,cid),'ready',3,pending=1),
          'A reviewed pause and resume releases only the original pending job')
    before = journal(site)
    disable = settings(site,cid)['disable']
    check(submit(site,disable).status==303 and not report(site)['enabled']
          and not any(name==HOOK for name,_,_ in cron_hooks(site)), 'Disabling removes the worker event')
    check(submit(site,stale).status==409, 'Original opt-in cannot rearm a disabled worker')
    tick(site)
    check(journal(site)==before,'Disabled worker ignores stray callbacks')
    enable = settings(site,cid)['enable']
    check(submit(site,enable).status==303 and report(site)['enabled'], 'A new signed decision can opt in again')
    check(submit(site,disable).status==409 and report(site)['enabled'], 'An obsolete disable cannot rewrite newer settings')
    check(run(site,r"""
        deactivate_plugins('yt-news/yt-news.php');
        echo json_encode(!is_plugin_active('yt-news/yt-news.php')&&wp_next_scheduled('yt_news_rehearsal_tick')===false);
    """), 'Plugin deactivation removes the dedicated trigger')
    check(site.request('activate').body=='activated' and not report(site)['enabled'], 'Reactivation keeps automatic work disarmed')
    tick(site)
    check(journal(site)==before, 'No extra job or attempt appears across deactivation and reactivation')


def main():
    if not __debug__ or len(sys.argv)!=3:
        raise SystemExit('python3 tests/editor/worker.py ALPHA52.zip ALPHA51.zip')
    with WorkerSite(plugin=sys.argv[2],theme='59') as site:
        check(site.request('admin',after=VERSION).body=='0.1.0-alpha.51','Start with verified alpha.51')
        data = prepare(site)
        delegated_approval(site,data)
        ids = {key:case[0] for key,case in data['cases'].items()}
        before, prior, frozen, hooks = webstate(site), decisions(site), snapshots(site), cron_hooks(site)
        check(len(prior)==9, 'Nine rehearsal decisions saved before upgrade')
        old_queues(site,ids)
        rows = journal(site)
        replace_existing(site,sys.argv[1])
        check(site.request('admin',after=VERSION).body=='0.1.0-alpha.105' and journal(site)==rows,
              'In-place upgrade leaves alpha.51 history byte-identical')
        check(cron_hooks(site)==hooks and decisions(site)==prior, 'Upgrade creates no event and changes no approval')
        site.now = run(site,'echo json_encode(time()+90);')
        delegate = data['users']['both']
        enable = opt_in(site,ids,delegate)
        ordinary(site,ids,data)
        small_drill(site,ids,delegate)
        bulk_drill(site,ids)
        revoked_approval(site,ids['zero'],delegate)
        shutdown(site,ids,enable)
        check(webstate(site)==before and snapshots(site)==frozen and decisions(site)==prior,
              'Website, approvals and frozen audiences remain unchanged')
        check(cron_hooks(site)==hooks and run(site,r"""
            echo json_encode(get_option(\YTNews\Foundation::STATE)['dispatch_inhibited']===true);
        """), 'Original scheduler hooks restored and delivery remains inhibited')
        raw = json.dumps([journal(site), report(site)])
        check('@example.invalid' not in raw and all(v not in raw for v in data['subjects'].values()),
              'No recipient address or identity in worker telemetry or journal')
        print('M03e worker checks complete')


if __name__=='__main__':
    main()
