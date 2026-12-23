"""Preserve an interrupted simulation from Alphas 100 to 117 during an in-place upgrade on disposable WordPress."""
import os
from pathlib import Path
from runpy import run_path
import sys

from audience import AUDIENCE, VERSION, run
from opt_in_site import OptInSite, trial
from rehearsal import args
from roundtrip import check, replace_existing

recovery = run_path(str(Path(__file__).with_name('newsletter-attempts.py')))
queue, approval, fixture = recovery['queue'], recovery['approval'], recovery['fixture']
simulate, close, counts = recovery['SIMULATE'], recovery['CLOSE'], recovery['counts']


def exercise(site, candidate):
    prior = site.request(after=VERSION).body
    assert prior in ('0.1.0-alpha.100', '0.1.0-alpha.101', '0.1.0-alpha.102', '0.1.0-alpha.103', '0.1.0-alpha.104', '0.1.0-alpha.105', '0.1.0-alpha.106', '0.1.0-alpha.107', '0.1.0-alpha.108', '0.1.0-alpha.109', '0.1.0-alpha.110', '0.1.0-alpha.111', '0.1.0-alpha.112', '0.1.0-alpha.113', '0.1.0-alpha.114', '0.1.0-alpha.115', '0.1.0-alpha.116', '0.1.0-alpha.117')
    data = approval['setup'](site)
    data['tokens'].append(fixture['confirm'](site, data['fresh']))
    data['selection'] = approval['save'](site, data['campaign'], data['lists'], expected=2)
    queue['approve'](site, data)
    assert queue['call'](site, data, 'initialize') and queue['call'](site, data, 'prepare')

    def request(expression, report, before='', early=''):
        values = args(data['campaign'], data['digest'], report['revision'], data['placeholder'])
        php = AUDIENCE + values + recovery['SERVICE'] + before + 'echo json_encode(' + expression + ',JSON_THROW_ON_ERROR);'
        reply = site.request('admin', early=recovery['messages']['CORE'] + early, after=php)
        assert reply.status == 200 and not reply.location and not reply.stderr
        assert (site.work / 'approval-trial.json').read_text() == '[]', 'Mail attempted during upgrade'
        return reply.json

    def status():
        return queue['call'](site, data, 'status')

    def rows():
        return {int(row['ordinal']): row for row in queue['entries'](site, data)}

    initial = status()
    hooks = fixture['cron_hooks'](site)
    receipts = approval['approvals'](site)
    assert counts(initial, 2, 0, 0, 0)
    assert request(f'[{simulate},$lost]', initial, recovery['interrupt'](2)) == [False, True]
    paused = status()
    original = rows()
    check(counts(paused, 1, 0, 1, 0) and paused['revision'] != initial['revision']
          and set(original) == {0, 1, 2, 1001} and original[1001]['state'] == 'intent',
          prior + ' records an unresolved first attempt and leaves the second reader waiting')

    usage = r'echo json_encode(\YTNews\DeliveryBudget::status($wpdb));'
    previous = run(site, usage) if prior.endswith(('.102', '.103', '.104', '.105', '.106', '.107', '.108', '.109', '.110', '.111', '.112', '.113', '.114', '.115', '.116', '.117')) else dict(minute=0, hour=0, wait=0)
    if prior.endswith(('.102', '.103', '.104', '.105', '.106', '.107', '.108', '.109', '.110', '.111', '.112', '.113', '.114', '.115', '.116', '.117')):
        assert previous['hour'] >= 1 and previous['minute'] >= 1
    replace_existing(site, candidate)
    assert site.request(after=VERSION).body == '0.1.0-alpha.118'
    check(run(site, usage) == previous,
          'The upgrade preserves any existing allowance usage without recounting historical receipts')
    check(status() == paused and rows() == original and approval['approvals'](site) == receipts,
          'Alpha 118 preserves the exact queue revision, receipt, timestamps and unfinished intent')
    denied = trial['DENY'].replace('CAP', 'yt_news_operate_delivery')
    check(request(simulate, initial) is False and request(simulate, paused) is False
          and request(close, initial) is False and request(close, paused, early=denied) is False
          and rows() == original and status() == paused,
          'Old and current forms cannot repeat the attempt or bypass recovery permissions')

    assert request(close, paused) is True
    closed = status()
    history = rows()
    check(counts(closed, 1, 0, 0, 1) and closed['revision'] != paused['revision']
          and set(history) == set(original) | {2001} and history[2001]['state'] == 'closed'
          and history[1001] == original[1001] and history[2] == original[2],
          'An operator closes the original attempt without changing the waiting reader')

    site.now += 1
    assert request(simulate, closed) is True
    done = status()
    final = rows()
    check(counts(done, 0, 1, 0, 1) and done['revision'] != closed['revision']
          and set(final) == set(history) | {1002, 2002}
          and all(final[i] == history[i] for i in (1, 1001, 2001))
          and final[1002]['state'] == 'intent' and final[2002]['state'] == 'recorded',
          'Only the waiting reader receives a new simulation attempt and a recorded result')
    check(all(request(action, report) is False for action in (simulate, close) for report in (paused, closed, done))
          and rows() == final and status() == done and approval['approvals'](site) == receipts
          and fixture['cron_hooks'](site) == hooks and run(site, usage) == dict(minute=previous['minute']+1, hour=previous['hour']+1, wait=0),
          'Replaying a recovery or batch request cannot duplicate work, change the approval or schedule mail')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) != 3 or os.getenv('YT_NEWS_DISPOSABLE') != 'yes':
        raise SystemExit('YT_NEWS_DISPOSABLE=yes python3 tests/editor/newsletter-optimization-upgrade.py CANDIDATE.zip PRIOR.zip')
    with OptInSite(plugin=sys.argv[2]) as site:
        exercise(site, sys.argv[1])
