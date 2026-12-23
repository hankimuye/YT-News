"""Exercise simulated interruptions on an upgraded site. No external mail or clock changes."""
import json
import sys
from urllib.parse import urlencode

from approval import cron_hooks, saved as decisions
from audience import Document, VERSION, rows as snapshots, run, screen, submit
from campaigns import raw
from rename import newsletters
from rehearsal import apply, args, forms, journal, prepare, status
from roundtrip import check, replace_existing
from worker import HOOK, WorkerSite, commands, delegated_approval, report, settings, tick, utc


STARTS = {'claim', 'interrupt'}


def reauthorize(site, cid, hooks):
    """A pre-marker schedule stays visible but cannot process pending work."""
    old, before = report(site), journal(site)
    check(old['enabled'] and not old['healthy'] and tick(site) == old
          and journal(site) == before and cron_hooks(site) == hooks,
          'An inherited schedule cannot advance the heartbeat or process a due campaign')
    enabled = submit(site, settings(site,cid)['enable'])
    current, renewed = report(site), cron_hooks(site)
    others = [event for event in hooks if event[0] != HOOK]
    check(enabled.status == 303 and current['healthy'] and current['enabled']
          and current['revision'] != old['revision'] and journal(site) == before
          and len(others) == len(hooks)-1 and sorted(renewed) == sorted(others+[[HOOK,site.now+60,1]]),
          'Explicit enrollment replaces only the rehearsal event and runs no batch')
    return renewed


def baseline(site, ids):
    cid = ids['bulk']
    check(site.request('admin', after=VERSION).body == '0.1.0-alpha.57'
          and submit(site, forms(site,cid)['init']).status == 303
          and submit(site, settings(site,cid)['enable']).status == 303
          and tick(site)['result'] == 'idle', 'Enable the idle scheduler on alpha.57')
    check(all(apply(site,ids[name],'stage',0) == 'ok' for name in ('bulk','first','second'))
          and not STARTS.intersection(forms(site,cid)), 'Keep ordinary queues, a competing campaign and future work')
    before = journal(site)
    check(len(before) == 3 and all(row['action'] == 'stage' and int(row['units']) == 0 for row in before)
          and status(site,cid)['pending'] == 22, 'All 22 eligible positions start untouched')
    return before


def restricted(site, ids, delegate):
    cid = ids['bulk']
    initial = journal(site)
    old = forms(site,cid)
    check(STARTS.issubset(old) and 'recover' not in old and old['run']['limit'] == '20',
          'An authorized operator can choose a normal batch or a deliberate interruption')
    check(not STARTS.intersection(forms(site,ids['second']))
          and all(apply(site,ids['second'],op,1) == 'early' for op in sorted(STARTS)),
          'Neither interruption can preempt a future start')
    check(not STARTS.intersection(forms(site,cid,delegate))
          and all(apply(site,cid,op,1,uid=delegate) not in ('ok','replay') for op in sorted(STARTS)),
          'Campaign control by itself cannot interrupt work')
    for operation in sorted(STARTS):
        form = old[operation]
        check(form['ack'] == 'yes' and submit(site,dict(form,ack='')).status == 422,
              operation+' requires an explicit choice')
        check(submit(site,dict(form,_wpnonce='bad')).status == 403
              and submit(site,dict(form,campaign=ids['first'])).status == 403
              and submit(site,dict(form,generation='2')).status == 403,
              operation+' binds its campaign and generation to the signed form')
        check(submit(site,form,delegate).status == 403
              and site.request('post',uri='/wp-admin/admin-post.php?'+urlencode(form)).status == 403,
              operation+' cannot move to another operator or a GET request')
    check(submit(site,dict(old['claim'],operation='interrupt')).status == 403
          and submit(site,dict(old['interrupt'],limit='20')).status == 403 and journal(site) == initial,
          'An interruption cannot change phase or claim a whole batch')
    return old


def interruption(site, ids, delegate, old, action):
    cid = ids['bulk']
    other = forms(site,ids['first']) if action == 'claim' else None
    draft = int(raw(site,cid)['draft_id'])
    preview = Document(newsletters(site,draft).body).forms['yt-news-test-capture']
    form = old[action]
    units = int(action == 'interrupt')
    deadline = site.now + 120
    check(submit(site,form).status == 303, action+' commits the deliberate interruption')
    held = status(site,cid)
    before = journal(site)
    event = next(row for row in before if row['request_id'] == form['request_id'])
    check(held['state'] == 'held' and held['recovery_kind'] == action and held['position'] == 1
          and held['recovery_at'] == utc(deadline) and not held['recoverable']
          and held['claimed'] == 1-units and held['in_progress'] == units and held['pending'] == 21
          and held['attempts'] == units and held['uncertain'] == 0, action+' isolates exactly one position')
    check(int(event['units']) == units and event['action'] == action and event['occurred_at'] == utc(site.now)
          and json.loads(event['payload'])['mask'] == '1' and '@' not in event['payload'],
          action+' records the correct site charge without a mailbox')
    check(submit(site,form).status == 303 and submit(site,old['run']).status == 409
          and apply(site,cid,'run',held['generation']) not in ('ok','replay') and journal(site) == before,
          action+' replay and obsolete or direct run cannot start more work')
    blocked = submit(site,preview)
    check(blocked.status == 503 and 'content-disposition' not in blocked.headers
          and 'MIME-Version:' not in blocked.body, action+' blocks a signed newsletter capture before any attachment')
    if other:
        check(submit(site,other['run']).status == 409 and submit(site,other['interrupt']).status == 409
              and not (STARTS | {'run'}).intersection(forms(site,ids['first'])),
              'A different signed queue cannot take over a live claim')
    tick(site)
    site.now += 59
    check(not status(site,cid)['recoverable'] and not (STARTS | {'run','recover','resume'}).intersection(forms(site,cid))
          and apply(site,cid,'recover',held['generation']) == 'early' and journal(site) == before,
          action+' remains fenced at 119 seconds, including for the operator')
    tick(site,1)
    check(site.now == deadline and status(site,cid)['recoverable'] and journal(site) == before,
          action+' at 120 seconds permits review without an automatic takeover')
    if other:
        check(submit(site,other['run']).status == 409 and journal(site) == before,
              'A stale claim still blocks the other campaign until explicit recovery')
    recovery = forms(site,cid)['recover']
    competitor = forms(site,cid)['recover']
    check(submit(site,dict(recovery,ack='')).status == 422
          and submit(site,dict(recovery,_wpnonce='bad')).status == 403
          and submit(site,dict(recovery,campaign=ids['first'])).status == 403,
          action+' recovery requires acknowledgement and an intact signature')
    check('recover' not in forms(site,cid,delegate)
          and apply(site,cid,'recover',held['generation'],uid=delegate) not in ('ok','replay')
          and journal(site) == before, action+' recovery requires operator authority at execution')
    check(submit(site,recovery).status == 303, action+' recovery commits once')
    after = journal(site)
    current = status(site,cid)
    disposition = next(row for row in after if row['request_id'] == recovery['request_id'])
    check(disposition['action'] == 'recover' and int(disposition['units']) == 0
          and json.loads(disposition['payload'])['recovery'] == json.loads(event['payload'])['recovery'],
          action+' disposition retains the original attempt correlation and costs no second slot')
    check(current['state'] == 'paused' and current['pending'] == 22-units and current['uncertain'] == units
          and current['attempts'] == units and current['claimed'] == current['in_progress'] == 0
          and not current['recoverable'] and len(after) == len(before)+1,
          action+' recovery accounts for every position and leaves the campaign paused')
    check(submit(site,recovery).status == 303 and submit(site,competitor).status == 409
          and submit(site,form).status == 303 and journal(site) == after,
          action+' cannot be reopened by a replay or competing disposition')
    attachment = submit(site,preview)
    check(attachment.status == 200 and 'content-disposition' in attachment.headers,
          action+' permits the unexpired newsletter form after explicit recovery')
    tick(site)
    check(commands(site,cid) == [r for r in after if r['campaign_id'] == cid]
          and status(site,ids['first'])['simulated'] == 1,
          action+' releases the site while the recovered campaign awaits explicit resume')
    check(submit(site,forms(site,cid)['resume']).status == 303 and submit(site,old['run']).status == 409,
          action+' resume cannot reauthorize a pre-interruption button')


def completion(site, cid):
    tick(site)
    progress = status(site,cid)
    check(progress['simulated'] == 20 and progress['uncertain'] == progress['pending'] == 1
          and progress['attempts'] == 21, 'Only 20 of the remaining 21 positions enter the first resumed batch')
    tick(site)
    done = status(site,cid)
    rows = commands(site,cid)
    check(done['state'] == 'complete' and done['simulated'] == 21 and done['uncertain'] == 1
          and done['pending'] == done['retry'] == 0 and done['attempts'] == 22
          and sum(int(r['units']) for r in rows) == 22,
          'Exactly 22 charged attempts reconcile to 21 simulated and one uncertain')
    check('Complete with exceptions' in screen(site,cid).body and not forms(site,cid)
          and len(set(r['request_id'] for r in rows)) == len(rows),
          'The completed campaign reports the exception without offering another attempt')
    tick(site,3600)
    check(commands(site,cid) == rows, 'An hour later the original uncertain position remains unrepeated')


def stopping(site, cid):
    check(apply(site,cid,'stage',0) == 'ok' and apply(site,cid,'interrupt',1) == 'ok',
          'Start a separate two-position interruption')
    check(submit(site,forms(site,cid)['stop']).status == 303,
          'Stop remains available during an interrupted attempt')
    stopped = status(site,cid)
    check(stopped['state'] == 'stopping' and stopped['cancelled'] == stopped['in_progress'] == 1
          and stopped['attempts'] == 1 and not stopped['recoverable'],
          'Stop cancels unstarted work and preserves the unresolved attempt')
    tick(site,120)
    check(submit(site,forms(site,cid)['recover']).status == 303, 'Review a stopped attempt at its deadline')
    done = status(site,cid)
    check(done['state'] == 'stopped' and done['cancelled'] == done['uncertain'] == 1
          and done['attempts'] == 1 and not forms(site,cid) and apply(site,cid,'resume',done['generation']) != 'ok',
          'Recovery cannot reactivate a stopped campaign or retry its uncertain attempt')


def ineligible(site, cid, data):
    check(apply(site,cid,'stage',0) == 'ok', 'Stage an ordinary single-recipient campaign')
    form = forms(site,cid)['interrupt']
    check(run(site,args(data['subjects']['withdraw'],data['lists']['withdraw'])+r"""
        echo json_encode(!is_wp_error($local->action('withdraw',$args[0],$args[1],1)));
    """) and submit(site,form).status == 303, 'Withdraw consent between viewing the form and submitting it')
    done = status(site,cid)
    check(done['state'] == 'complete' and done['excluded'] == 1 and done['attempts'] == done['uncertain'] == 0
          and int(commands(site,cid)[-1]['units']) == 0, 'Ineligible position is excluded without an attempt or hold')


def revoked(site, cid, delegate):
    check(apply(site,cid,'stage',0) == 'ok' and apply(site,cid,'claim',1) == 'ok',
          'An eligible delegated approval can be claimed')
    check(run(site,args(delegate)+r"""
        $u=new WP_User($args[0]);
        $u->remove_cap(\YTNews\Access::CONTROL);
        echo json_encode(!$u->has_cap(\YTNews\Access::CONTROL));
    """) and not status(site,cid)['available'], 'Revoke the original approval while recovery is outstanding')
    tick(site,120)
    check(submit(site,forms(site,cid)['recover']).status == 303, 'Retired approval still permits safe recovery')
    current = status(site,cid)
    check(current['state'] == 'paused' and current['pending'] == 1 and not current['attempts']
          and 'resume' not in forms(site,cid) and apply(site,cid,'resume',current['generation']) not in ('ok','replay'),
          'Releasing a claim cannot restore a retired approval')


def main():
    assert __debug__ and len(sys.argv) == 3, 'recovery.py CANDIDATE.zip ALPHA57.zip'
    with WorkerSite(plugin=sys.argv[2],theme='59') as site:
        data = prepare(site)
        ids = {key:case[0] for key,case in data['cases'].items()}
        delegate = data['users']['both']
        delegated_approval(site,data)
        site.now = run(site,'echo json_encode(time()+90);')
        prior = baseline(site,ids)
        frozen, hooks = (decisions(site), snapshots(site)), cron_hooks(site)
        replace_existing(site,sys.argv[1])
        check(site.request('admin',after=VERSION).body == '0.1.0-alpha.112' and journal(site) == prior,
              'Upgrade preserves every old event and introduces no interruption')
        renewed = reauthorize(site,ids['bulk'],hooks)
        fresh = restricted(site,ids,delegate)
        interruption(site,ids,delegate,fresh,'claim')
        interruption(site,ids,delegate,forms(site,ids['bulk']),'interrupt')
        completion(site,ids['bulk'])
        stopping(site,ids['overlap'])
        ineligible(site,ids['withdraw'],data)
        revoked(site,ids['zero'],delegate)
        check((decisions(site),snapshots(site)) == frozen and cron_hooks(site) == renewed and run(site,r"""
            echo json_encode(get_option(\YTNews\Foundation::STATE)['dispatch_inhibited']===true);
        """), 'Original approvals, audience snapshots, renewed scheduler and dispatch gate remain intact')


if __name__ == '__main__':
    main()
