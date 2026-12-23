"""Install alpha.111 while an alpha.58 interruption still holds the site."""
import sys

from approval import cron_hooks, saved as decisions
from audience import VERSION, rows as snapshots, run, submit
from recovery import completion, reauthorize
from rehearsal import apply, forms, journal, prepare, status
from roundtrip import check, replace_existing
from worker import WorkerSite, settings, tick


def main():
    if not __debug__ or len(sys.argv) != 3:
        raise SystemExit('python3 tests/editor/worker-upgrade.py CANDIDATE.zip ALPHA58.zip')
    with WorkerSite(plugin=sys.argv[2], theme='59') as site:
        data = prepare(site)
        cid, other = (data['cases'][key][0] for key in ('bulk', 'first'))
        site.now = run(site, 'echo json_encode(time()+90);')
        check(site.request('admin', after=VERSION).body == '0.1.0-alpha.58'
              and submit(site, forms(site, cid)['init']).status == 303
              and submit(site, settings(site, cid)['enable']).status == 303
              and tick(site)['result'] == 'idle', 'Enable automatic rehearsals on alpha.58')
        check(all(apply(site, key, 'stage', 0) == 'ok' for key in (cid, other))
              and submit(site, forms(site, cid)['interrupt']).status == 303,
              'Interrupt the first of 22 positions with another campaign due')
        held = status(site, cid)
        before = journal(site)
        frozen, hooks = (decisions(site), snapshots(site)), cron_hooks(site)
        check(held['state'] == 'held' and held['in_progress'] == held['attempts'] == 1
              and held['pending'] == 21 and len(before) == 3, 'Record one attempt before replacement')

        replace_existing(site, sys.argv[1])
        check(site.request('admin', after=VERSION).body == '0.1.0-alpha.111'
              and status(site, cid) == held and journal(site) == before,
              'Upgrade preserves the complete queue state, deadline and event history')
        tick(site, 119)
        check(not status(site, cid)['recoverable'] and journal(site) == before,
              'The first callback cannot release the inherited hold')
        tick(site, 1)
        check(status(site, cid)['recoverable'] and journal(site) == before
              and 'run' not in forms(site, other), 'Both campaigns still wait for review at 120 seconds')
        check(submit(site, forms(site, cid)['recover']).status == 303,
              'An administrator can resolve the inherited attempt')
        renewed = reauthorize(site, other, hooks)
        tick(site)
        paused = status(site, cid)
        check(status(site, other)['simulated'] == 1 and paused['state'] == 'paused'
              and paused['uncertain'] == paused['attempts'] == 1 and paused['pending'] == 21,
              'Only the other campaign proceeds before explicit resume')
        check(submit(site, forms(site, cid)['resume']).status == 303, 'Resume the remaining positions')
        completion(site, cid)
        check((decisions(site), snapshots(site)) == frozen and cron_hooks(site) == renewed,
              'Approvals, audience records and renewed scheduler remain unchanged')


if __name__ == '__main__':
    main()
