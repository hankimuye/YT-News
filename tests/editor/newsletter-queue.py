"""Offline publication, simultaneous writers and late consent changes on disposable WordPress."""
from concurrent.futures import ThreadPoolExecutor
import json
import os
from pathlib import Path
from runpy import run_path
import sys
import time

from audience import AUDIENCE, VERSION, run
from opt_in_site import OptInSite
from rehearsal import args
from roundtrip import check, replace_existing
from worker import utc

HERE = Path(__file__).parent
messages = run_path(str(HERE/'newsletter-messages.py'))
approval, fixture = messages['approval'], messages['fixture']


def call(site, data, action, before=''):
    assert action in ('status', 'initialize', 'prepare', 'check')
    payload = AUDIENCE + messages['SERVICE'] + args(data['campaign'], data['digest']) + before + r"""
        $queue=$service->queue();
        [$campaign,$digest]=$args;
        $answer=$queue->ACTION;
        echo json_encode($answer,JSON_THROW_ON_ERROR);
    """.replace('ACTION', action + ('($campaign)' if action=='status' else '($campaign,$digest)'))
    reply = site.request('admin', early=messages['CORE'], after=payload)
    assert reply.status==200 and not reply.stderr and not reply.location
    assert (site.work/'approval-trial.json').read_text()=='[]'
    return reply.json


def entries(site, data):
    return run(site, args(data['campaign']) + r"""
        $table=$wpdb->prefix.'yt_news_newsletter_queue';
        $rows=$wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE campaign_id=%s ORDER BY ordinal',
            $table,$args[0]),ARRAY_A);
        if (!is_array($rows) || $wpdb->last_error!=='') throw new RuntimeException('queue read');
        echo json_encode($rows);
    """)


def approve(site, data):
    approval['initialize'](site, data)
    data['digest'] = messages['approve'](site, data)


def compete(site, data):
    """Stop one PHP process during publication and try to queue from another request."""
    pause = r"""
        add_filter('query',static function($sql) {
            if (str_starts_with($sql,'INSERT INTO') && str_contains($sql,'yt_news_newsletter_queue')) {
                touch(H_ROOT.'/tmp/entered');
                $deadline=hrtime(true)+15000000000;
                while (!is_file(H_ROOT.'/tmp/proceed')) {
                    if (hrtime(true)>=$deadline) throw new RuntimeException('fixture pause');
                    usleep(10000);
                }
            }
            return $sql;
        });
    """
    # Use two PHP processes on the same installation. After the first has read its
    # fixture and paused, the rival finishes before we release it to write its response.
    observe = r"""
        add_filter('query',static function($sql) {
            if (str_contains($sql,'GET_LOCK(') && str_contains($sql,'ytnews_marker_')) {
                touch(H_ROOT.'/tmp/rival');
            }
            return $sql;
        });
    """
    with ThreadPoolExecutor(1) as pool:
        first = pool.submit(call,site,data,'prepare',pause)
        try:
            flag = site.work/'tmp'/'entered'
            deadline = time.monotonic()+15
            while not flag.exists() and not first.done() and time.monotonic()<deadline:
                time.sleep(.01)
            assert flag.exists()
            hidden = call(site,data,'status') is None
            rival = call(site,data,'prepare',observe)
        finally:
            (site.work/'tmp'/'proceed').touch()
        published = first.result()
        retried = call(site,data,'prepare')
        size = len(entries(site,data))
        check(published and hidden and (site.work/'tmp'/'rival').exists() and not rival and retried and size==2,
              'Two concurrent preparations and a retry publish one complete reader entry and one manifest')


def exercise(site):
    data = approval['setup'](site)
    approve(site,data)
    assert call(site,data,'initialize')
    hooks = fixture['cron_hooks'](site)
    check(not call(site,data,'check') and not entries(site,data),
          'A check cannot create a queue and an approval alone cannot schedule delivery')
    # Simulate a membership being removed after message checks, before the final
    # transaction takes its locks. Even the other valid grant cannot hide a change.
    late = args(data['first']['id'],data['first']['list']).replace('$args', '$member') + r"""
        add_filter('query',static function($sql) use ($wpdb,$member) {
            static $seen=false;
            if (!$seen && trim($sql)==='START TRANSACTION') {
                $seen=true;
                $where=['subscriber_id'=>$member[0],'list_id'=>$member[1]];
                if ($wpdb->update($wpdb->prefix.'yt_news_memberships',['status'=>'removed'],$where)!==1)
                    throw new RuntimeException('fixture membership');
            }
            return $sql;
        });
    """
    check(not call(site,data,'prepare',late) and not entries(site,data)
          and run(site,args(data['first']['id'],data['first']['list'])+r"""
              echo json_encode($wpdb->update($wpdb->prefix.'yt_news_memberships',['status'=>'pending'],
                  ['subscriber_id'=>$args[0],'list_id'=>$args[1],'status'=>'removed'])===1);
          """), 'A membership lost after message preparation blocks publication under lock at the same reader count')
    compete(site,data)
    rows = entries(site,data)
    check([r['state'] for r in rows]==['paused','held'] and int(rows[1]['scope_mask'])==3
          and not any(s in json.dumps(rows) for s in approval['private'](data)+list(approval['PROFILE'].values())),
          'One held job represents two grants without storing subscriber IDs, addresses, tokens or message content')
    site.now += 60
    assert run(site,args(data['lists'][0])+r"""echo json_encode($f->archive_list($args[0])===true);""")
    assert call(site,data,'check')
    report=call(site,data,'status')
    revision=report.pop('revision')
    check(int(entries(site,data)[1]['scope_mask'])==2 and len(revision)==64
          and report==dict(count=1,held=1,skipped=0,simulated=0,uncertain=0,closed=0,attempted=0,checked_at=utc(site.now)),
          'Archiving one contributing list preserves only the other original permission')
    # Simulate the old list coming back. Previously removed scopes must never reappear.
    assert run(site,args(data['lists'][0])+r"""
        echo json_encode($wpdb->update($wpdb->prefix.'yt_news_lists',['status'=>'active'],['id'=>$args[0]])===1);
    """)
    check(call(site,data,'check') and call(site,data,'prepare') and int(entries(site,data)[1]['scope_mask'])==2,
          'Restoring an old list and replaying preparation cannot reinstate a dropped permission')
    assert run(site,args(data['lists'][1])+r"""
        echo json_encode($p->publish($args[0],1,'The newsletter now covers other topics.','The Garden Club','en')===true);
    """)
    check(call(site,data,'check') and call(site,data,'status')['skipped']==1
          and int(entries(site,data)[1]['scope_mask'])==0 and hooks==fixture['cron_hooks'](site),
          'Changing the last retained purpose skips the entry without reusing a lost permission or scheduling work')


def upgrade(site, candidate):
    assert site.request(after=VERSION).body=='0.1.0-alpha.97'
    data = approval['setup'](site)
    token = fixture['confirm'](site,data['fresh'])
    data['selection'] = approval['save'](site,data['campaign'],data['lists'],expected=2)
    approve(site,data)
    before = messages['state'](site)
    replace_existing(site,candidate)
    check(site.request(after=VERSION).body=='0.1.0-alpha.116' and call(site,data,'status') is None
          and messages['state'](site)==before,
          'An Alpha 97 receipt reopens without a schema change, queued work or scheduling')
    assert call(site,data,'initialize') and call(site,data,'prepare')
    old = entries(site,data)
    assert len(old)==3
    # Change one exact recipient address in the fixture, preserving both its hashes and ID.
    assert run(site,args(data['fresh']['id'])+r"""
        $email='different@example.org';
        $hash=hash('sha256',$email);
        echo json_encode($wpdb->update($wpdb->prefix.'yt_news_subscribers',
            ['email'=>$email,'canonical_key'=>$hash,'folded_key'=>$hash],['id'=>$args[0]])===1);
    """)
    check(call(site,data,'check') and call(site,data,'status')['skipped']==1
          and sorted(int(r['scope_mask']) for r in entries(site,data)[1:])==[0,3],
          'An address change cannot redirect an approved job to the replacement mailbox')
    fixture['unsubscribe'](site,data['tokens'][0],'all')
    check(call(site,data,'check') and call(site,data,'status')['skipped']==2 and not call(site,data,'prepare')
          and all(r['state']=='skipped' for r in entries(site,data)[1:]) and token not in str(entries(site,data)),
          'A pre-upgrade global unsubscribe stops the remaining entry and stale preparation cannot reopen either one')
    privacy = approval['selection']['privacy']
    assert run(site,privacy['PRIVACY']+r"""
        echo json_encode($privacy->initialize()===true && \YTNews\AuditTrail::initialize($wpdb)
            && $s->initialize_markers()===true);
    """)
    def action(op,**updates):
        return privacy['post'](site,privacy['form'](site,data['first']['id'],op),**updates)
    assert action('create_erase')=='erase_created' and action('verify_erase',ack='yes')=='erase_verified'
    assert action('apply_erase',ack='yes')=='subscriber_erased'
    before = entries(site,data)
    check(not call(site,data,'check') and not call(site,data,'prepare') and entries(site,data)==before
          and data['first']['id'] not in str(before),
          'Verified erasure retires the queue source and the remaining ordinals cannot be reassigned')


def capacity(site):
    lists,last = approval['overlap_fixture'](site)
    campaign,_ = approval['mailing'](site)
    data = {'campaign':campaign,'selection':approval['save'](site,campaign,lists,expected=1000)}
    approve(site,data)
    assert call(site,data,'initialize')
    hooks = fixture['cron_hooks'](site)
    interrupt = r"""
        add_filter('query',static function($sql) {
            static $seen=0;
            if (str_starts_with($sql,'INSERT INTO') && str_contains($sql,'yt_news_newsletter_queue')
                && ++$seen===6) { touch(H_ROOT.'/tmp/halfway'); return ''; }
            return $sql;
        });
    """
    check(not call(site,data,'prepare',interrupt) and (site.work/'tmp'/'halfway').exists()
          and not entries(site,data) and call(site,data,'status') is None,
          'Interrupting the sixth insert rolls back every prior batch and the manifest')
    start = time.monotonic()
    assert call(site,data,'prepare')
    print('Queue publication at capacity, seconds',round(time.monotonic()-start,2))
    rows = entries(site,data)
    check(len(rows)==1001 and rows[0]['state']=='paused'
          and [int(r['ordinal']) for r in rows]==list(range(1001))
          and all(r['state']=='held' and int(r['scope_mask'])==1023 for r in rows[1:]),
          '10,000 original permissions create exactly 1,000 distinct held jobs and one paused manifest')
    assert run(site,args(last)+r"""echo json_encode($s->suppress($args[0])===true);""")
    start = time.monotonic()
    assert call(site,data,'check')
    print('Queue recheck at capacity, seconds',round(time.monotonic()-start,2))
    updated = entries(site,data)
    check(len(updated)==1001 and updated[-1]['state']=='skipped' and int(updated[-1]['scope_mask'])==0
          and all(r['state']=='held' for r in updated[1:-1]) and call(site,data,'status')['held']==999
          and hooks==fixture['cron_hooks'](site),
          'Suppressing the last reader skips only job 1,000 without creating a scheduler event')


if __name__=='__main__':
    if not __debug__ or len(sys.argv) not in (2,3) or os.getenv('YT_NEWS_DISPOSABLE')!='yes':
        raise SystemExit('python3 tests/editor/newsletter-queue.py CANDIDATE.zip [ALPHA97.zip | --full-overlap]')
    if len(sys.argv)==2:
        with OptInSite(plugin=sys.argv[1]) as site:
            exercise(site)
    elif sys.argv[2]=='--full-overlap':
        with OptInSite(plugin=sys.argv[1]) as site:
            capacity(site)
    else:
        with OptInSite(plugin=sys.argv[2]) as site:
            upgrade(site,sys.argv[1])
