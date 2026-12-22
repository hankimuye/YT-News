"""Upgrade in-progress rehearsals from Alpha 90 and reconcile the reports with their queues."""
from pathlib import Path
from runpy import run_path
import sys

from approval import cron_hooks, saved
from audience import VERSION, rows, run
from rehearsal import QUEUE, apply, args, journal, prepare
from roundtrip import check, replace_existing
from worker import WorkerSite

reports = run_path(str(Path(__file__).resolve().parent / 'rehearsal-reports.py'))
page, cards, count = reports['page'], reports['cards'], reports['count']


def snapshot(site):
    return journal(site), cron_hooks(site), saved(site), rows(site)


def checks(site, candidate):
    check(site.request('admin', after=VERSION).body == '0.1.0-alpha.90', 'Start with Alpha 90')
    data = prepare(site)
    ids = {k: v[0] for k, v in data['cases'].items()}
    bulk = ids['bulk']
    site.now = run(site, 'echo json_encode(time()+90);')
    check(run(site, QUEUE + args(bulk) + 'echo json_encode($queue->initialize($args[0]));'),
          'Initialize the queue on the prior release')
    for case, action in [('second','stage'), ('first','stage'), ('withdraw','stage'), ('bulk','drill')]:
        check(apply(site, ids[case], action, 0) == 'ok', 'Queue ' + case)
    check(apply(site, ids['first'], 'stop', 1) == 'ok', 'Stop before the first attempt')
    check(apply(site, bulk, 'run', 1) == 'ok', 'Process the first batch of the failure drill')
    check(run(site, args(data['subjects']['withdraw'], data['lists']['withdraw']) + r"""
        echo json_encode(!is_wp_error($local->action('withdraw',$args[0],$args[1],1)));
    """), 'Withdraw consent before processing another queue')
    site.now += 65
    check(apply(site, ids['withdraw'], 'run', 1) == 'ok', 'Process the withdrawn selection')

    before = snapshot(site)
    replace_existing(site, candidate)
    check(site.request('admin', after=VERSION).body == '0.1.0-alpha.105', 'Upgrade in place')
    result = cards(page(site).body)
    check(set(result) == {bulk, ids['second'], ids['first'], ids['withdraw']},
          'Keep all four queued rehearsals and omit approvals awaiting queue setup')
    check('Scheduled' in result[ids['second']].text and count(result[ids['second']], 'Pending', 1),
          'A future rehearsal still waits for its scheduled time')
    check('Stopped' in result[ids['first']].text and count(result[ids['first']], 'Cancelled', 1),
          'A stopped rehearsal retains the cancelled position')
    withdrawn = cards(page(site, '&rehearsal=' + ids['withdraw']).body)[ids['withdraw']]
    check(count(withdrawn, 'Excluded', 1) and count(withdrawn, 'Test recipients', 1)
          and 'Simulated attempts · 0' in ' '.join(withdrawn.text),
          'A withdrawn address counts as an exclusion and uses no attempt')
    check(count(result[bulk], 'Test recipients', 22) and count(result[bulk], 'Pending', 2)
          and count(result[bulk], 'Retry scheduled', 8) and count(result[bulk], 'Simulated', 4)
          and count(result[bulk], 'Uncertain', 4) and count(result[bulk], 'Permanent failures', 4),
          'All 22 positions remain accounted for after the upgrade')
    check(before == snapshot(site), 'Opening upgrade reports leaves all four queues and decisions intact')

    for generation, advance in [(2, 301), (3, 1801)]:
        site.now += advance
        check(apply(site, bulk, 'run', generation) == 'ok', 'Continue the drill at generation ' + str(generation))
    before = snapshot(site)
    final = cards(page(site, '&rehearsal=' + bulk).body)[bulk]
    check('Complete with exceptions' in final.text and 'Simulated attempts · 35' in ' '.join(final.text)
          and count(final, 'Test recipients', 22) and count(final, 'Simulated', 9)
          and count(final, 'Permanent failures', 5) and count(final, 'Retries exhausted', 4)
          and count(final, 'Uncertain', 4) and count(final, 'Retry scheduled', 0),
          'Report 35 attempts against 22 test recipients after retries')
    check(before == snapshot(site), 'Viewing a completed drill cannot repeat any attempt')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) != 3:
        raise SystemExit('python3 tests/editor/report-outcomes.py CANDIDATE.zip ALPHA89.zip')
    with WorkerSite(plugin=sys.argv[2], theme='59') as fixture:
        checks(fixture, sys.argv[1])
