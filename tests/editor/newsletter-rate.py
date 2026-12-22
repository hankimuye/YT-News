"""Two newsletter queues share one rolling allowance on disposable WordPress. No external mail."""
import json
import os
from pathlib import Path
from runpy import run_path
import sys

from audience import AUDIENCE, run
from opt_in_site import OptInSite
from rehearsal import args
from roundtrip import check

HERE = Path(__file__).parent
sample = run_path(str(HERE / 'newsletter-attempts-upgrade.py'))
interrupt = run_path(str(HERE / 'newsletter-attempts.py'))['interrupt']
simulation, approval = sample['simulation'], sample['approval']
call, batch, rows = sample['call'], sample['batch'], sample['rows']


def usage(site):
    return run(site, r'echo json_encode(\YTNews\DeliveryBudget::status($wpdb),JSON_THROW_ON_ERROR);')


def window(site, minute, hour, wait):
    actual = usage(site)
    assert actual == dict(minute=minute, hour=hour, wait=wait), actual
    return True


def prepared(site):
    data, _ = sample['selection'](site)
    simulation['prepare'](site, data)
    return data


def another(site, lists):
    campaign, _ = approval['mailing'](site)
    data = {'campaign':campaign, 'selection':approval['save'](site, campaign, lists, expected=22)}
    response = approval['post'](site, approval['form'](site, data))
    assert approval['posted_to_review'](response, data)
    row, = [r for r in approval['approvals'](site) if r['campaign_id'] == campaign]
    data['digest'] = json.loads(row['payload'])['digest']
    assert call(site, data, 'prepare')
    return data


def close(site, data, report):
    values = args(data['campaign'], data['digest'], report['revision'])
    reply = site.request('admin', early=simulation['CORE'], after=AUDIENCE + simulation['messages']['SERVICE']
                         + values + 'echo json_encode($service->queue()->closeUncertain(...$args));')
    assert reply.status == 200 and not reply.location and not reply.stderr and reply.json is True
    return call(site, data, 'status')


def exercise(site):
    a = prepared(site)
    b = another(site, a['lists'])
    first = call(site, a, 'status')
    second = call(site, b, 'status')
    hooks = simulation['fixture']['cron_hooks'](site)
    start = site.now = run(site, 'echo json_encode(time());') + 1
    assert first['held'] == second['held'] == 22 and window(site, 0, 0, 0)
    before = rows(site, a)
    check(batch(site, a, first, before=interrupt(1))[:2] == [False, first]
          and rows(site, a) == before and window(site, 0, 0, 0),
          'A failed first commit rolls back the attempt and the first site reservation together')

    # The second result never committed. Both intents must remain charged.
    ok, paused, _ = batch(site, a, first, before=interrupt(4))
    check(not ok and paused['uncertain'] == paused['simulated'] == 1
          and paused['held'] == 20 and window(site, 2, 2, 0),
          'An unresolved attempt and a completed attempt each consume one slot')
    left = close(site, a, paused)
    check(left['closed'] == 1 and not left['uncertain'] and not batch(site, a, paused)[0]
          and window(site, 2, 2, 0), 'Closing an uncertain attempt and replaying its form cannot refund a slot')

    # Reader one already finished in A. In B the same person is still waiting.
    site.now = start + 15
    assert run(site, args('20000000-0000-4000-8000-000000000001') +
               'echo json_encode($s->suppress($args[0])===true);')
    ok, right, _ = batch(site, b, second)
    b_rows = rows(site, b)
    check(ok and right['skipped'] == 1 and right['simulated'] == right['attempted'] == 18
          and right['held'] == 3 and b_rows[1]['state'] == 'skipped' and 1001 not in b_rows
          and all(b_rows[i]['state'] == 'held' and 1000+i not in b_rows for i in range(20, 23))
          and window(site, 20, 20, 45),
          'Another mailing uses only 18 available slots and a pre-intent withdrawal costs none')
    a_rows = rows(site, a)
    assert batch(site, b, second)[:2] == [False, right]
    site.now = start + 59
    check(batch(site, a, left)[:2] == [False, left] and batch(site, b, right)[:2] == [False, right]
          and rows(site, a) == a_rows and rows(site, b) == b_rows and window(site, 20, 20, 1),
          'At 59 seconds neither a new request nor switching mailings can advance either queue')

    site.now = start + 60
    assert window(site, 18, 20, 0)
    ok, left, _ = batch(site, a, left)
    check(ok and left['held'] == 18 and left['attempted'] == 4 and left['closed'] == 1
          and batch(site, b, right)[:2] == [False, right] and window(site, 20, 22, 15),
          'At exactly 60 seconds only the two oldest slots reopen')
    site.now = start + 74
    assert window(site, 20, 22, 1)
    site.now = start + 75
    ok, left, _ = batch(site, a, left)
    check(ok and left['simulated'] == 21 and not left['held'] and left['closed'] == 1
          and window(site, 20, 40, 45), 'The next 18 slots reopen on their own rolling boundary')
    site.now = start + 120
    ok, right, _ = batch(site, b, right)
    assert ok and right['held'] == 1 and window(site, 20, 42, 15)
    site.now = start + 135
    ok, right, _ = batch(site, b, right)
    final = rows(site, b)
    check(ok and not right['held'] and right['simulated'] == 21 and right['skipped'] == 1
          and window(site, 3, 43, 0) and not batch(site, b, right)[0]
          and all(final[i] == row for i, row in b_rows.items() if i > 1000)
          and hooks == simulation['fixture']['cron_hooks'](site),
          'Manual continuation preserves earlier results and finishes both queues without scheduling or mail')


def seed_window(site, count):
    """Exercise real reservations under the same site lock without creating 998 more reader records."""
    assert run(site, args(count) + r"""
        $keys=new \YTNews\SuppressionKeys($wpdb);
        if (!$keys->acquire()) throw new RuntimeException('fixture site lock');
        $session=(string)$wpdb->get_var('SELECT CONNECTION_ID()');
        if ($wpdb->query('START TRANSACTION')===false) throw new RuntimeException('fixture transaction');
        try {
            for ($i=0;$i<$args[0];$i++) {
                if (\YTNews\DeliveryBudget::reserve($wpdb,$session)!==0)
                    throw new RuntimeException('fixture reservation');
            }
            echo json_encode($wpdb->query('COMMIT')!==false);
        } finally {
            $keys->release();
        }
    """)


def hourly(site):
    data = prepared(site)
    initial = call(site, data, 'status')
    start = run(site, 'echo json_encode(time());') + 1
    # Fifty distinct minutes with the last one two short. Only the fixture's
    # YT News clock advances. The plugin and host clocks remain unchanged.
    for i in range(50):
        site.now = start + i * 60
        seed_window(site, 20 if i < 49 else 18)
    site.now = start + 3000
    assert window(site, 0, 998, 0)
    ok, partial, _ = batch(site, data, initial)
    check(ok and partial['attempted'] == partial['simulated'] == 2 and partial['held'] == 20
          and window(site, 2, 1000, 600),
          'An almost full hour stops a new batch after two readers despite spare minute slots')
    stored = rows(site, data)
    site.now = start + 3599
    check(window(site, 0, 1000, 1) and batch(site, data, partial)[:2] == [False, partial]
          and rows(site, data) == stored, 'At 3,599 seconds all remaining readers stay held')
    site.now = start + 3600
    assert window(site, 0, 980, 0)
    ok, done, _ = batch(site, data, partial)
    final = rows(site, data)
    check(ok and not done['held'] and done['simulated'] == done['attempted'] == 22
          and window(site, 20, 1000, 60) and all(stored[i] == final[i] for i in (1, 2, 1001, 1002, 2001, 2002)),
          'At exactly 3,600 seconds the oldest 20 slots reopen and newer attempts remain charged')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) != 2 or os.getenv('YT_NEWS_DISPOSABLE') != 'yes':
        raise SystemExit('YT_NEWS_DISPOSABLE=yes python3 tests/editor/newsletter-rate.py CANDIDATE.zip')
    for test in (exercise, hourly):
        with OptInSite(plugin=sys.argv[1]) as site:
            test(site)
