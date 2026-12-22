"""A full 1,000-reader automatic simulation with disposable WordPress Cron and an optional private mail recorder."""
import json
import os
from pathlib import Path
from runpy import run_path
import sys

from approval import cron_hooks
from audience import AUDIENCE, run
from opt_in_site import OptInSite
from rehearsal import args
from roundtrip import check
from worker import utc

worker = run_path(str(Path(__file__).with_name('newsletter-worker.py')))
approval = worker['approval']
simulation = worker['rate']['simulation']


def progress(site, data, token):
    """Read queue, site allowance and next WordPress event together after each anonymous request."""
    php = AUDIENCE + simulation['messages']['SERVICE'] + args(data['campaign'], worker['HOOK'], token) + r"""
        echo json_encode([$service->queue()->status($args[0]), \YTNews\DeliveryBudget::status($wpdb),
            wp_next_scheduled($args[1],[$args[2]])],JSON_THROW_ON_ERROR);
    """
    reply = site.request('admin', early=worker['CORE'], after=php)
    assert reply.status == 200 and not reply.location and not reply.stderr
    assert (site.work/'approval-trial.json').read_text() == '[]'
    return reply.json


def inspect(site, data, full):
    php = AUDIENCE + simulation['messages']['SERVICE'] + args(data['campaign']) + r"""
        $receipt=$service->history($args[0]);
        $start=hrtime(true);
        $result=\YTNews\NewsletterReadiness::inspect($service,$receipt);
        echo json_encode([$result,round((hrtime(true)-$start)/1e6),memory_get_peak_usage(true)]);
    """
    reply = site.request('admin', early=worker['CORE'], after=php)
    assert reply.status == 200 and not reply.location and not reply.stderr
    assert (site.work/'approval-trial.json').read_text() == '[]'
    report, elapsed, peak = reply.json
    counts = report['counts']
    print('Readiness check [ms, peak PHP bytes]', [elapsed, peak])
    assert report['passed'] == (not full) and len(report['checks']) == 7, report
    assert all(value == ('wait' if full and key == 'limits' else 'pass')
               for key, value in report['checks'].items()), report
    assert counts['approved'] == counts['messages'] == counts['simulated'] == 1000
    assert counts['links'] == 2000 and counts['permissions'] == 10000
    assert counts['wait'] == (660 if full else 0) and counts['available'] == (0 if full else 20)
    assert not any(word in json.dumps(report) for word in ('@', 'yt_news_unsubscribe', '<html', data['campaign']))
    return True


def exercise(site):
    lists, _ = approval['overlap_fixture'](site)
    campaign, _ = approval['mailing'](site)
    data = {'campaign':campaign, 'selection':approval['save'](site, campaign, lists, expected=1000)}
    counts = approval['selection']['compare'](site, campaign, data['selection'])['saved']['counts']
    check(counts['unique'] == 1000 and counts['eligible_scopes'] == 10000 and counts['selected'] == 50000,
          '50,000 list memberships yield 1,000 eligible readers with 10 permissions apiece')
    simulation['prepare'](site, data)
    decisions = approval['approvals'](site)
    hooks = cron_hooks(site)
    site.now = run(site, 'echo json_encode(time());') + 600
    report = worker['call'](site, data, 'status')
    assert report['held'] == report['count'] == 1000 and not worker['usage'](site)['hour']
    token = worker['start'](site, data)
    for step in range(1, 51):
        site.now += 60
        worker['tick'](site, token)
        previous = report
        report, budget, due = progress(site, data, token)
        assert report['revision'] != previous['revision'] and report['checked_at'] == utc(site.now), step
        assert report['attempted'] == report['simulated'] == 20*step and report['held'] == 1000-20*step, step
        assert report['uncertain'] == report['closed'] == report['skipped'] == 0, step
        assert budget == dict(minute=20, hour=20*step, wait=60 if step < 50 else 660), (step, budget)
        assert due == (site.now+60 if step < 50 else False), step
    final = worker['rows'](site, data)
    check(set(final) == set(range(3001)) and all(
          final[i]['state'] == 'simulated' and int(final[i]['scope_mask']) == 1023
          and final[i+1000]['state'] == 'intent' and final[i+2000]['state'] == 'recorded'
          for i in range(1, 1001)),
          '50 anonymous Cron ticks record exactly one simulation and one attempt per eligible reader')
    stored = json.dumps(final)
    check(all(value not in stored for value in (
          '@', 'yt_news_unsubscribe', '<html', '20000000-0000-4000-8000-', token)),
          'The queue contains no email addresses, unsubscribe links, HTML documents, reader IDs or Cron token')
    check(worker['view'](site, data)['state'] == 'idle' and not worker['events'](site)
          and cron_hooks(site) == hooks and decisions == approval['approvals'](site),
          'Reaching 1,000 attempts finishes the approved queue and removes its recurring event without mail')
    check(inspect(site, data, True) and worker['rows'](site, data) == final and worker['usage'](site) == budget,
          'A full queue checks 1,000 messages and 2,000 private links but reports the 660-second allowance wait')
    # Replay after the hour has cleared so throttling cannot mask a second attempt.
    site.now += 3600
    check(inspect(site, data, False) and worker['rows'](site, data) == final and not worker['usage'](site)['hour'],
          'All seven checks pass after the hour clears without recording any new attempt or message')
    worker['tick'](site, token, fire=False)
    check(worker['rows'](site, data) == final and not worker['usage'](site)['hour']
          and not worker['events'](site) and cron_hooks(site) == hooks and decisions == approval['approvals'](site),
          'An expired callback cannot restart a completed queue even with the entire allowance available')

    return data


def last_reader(site, data):
    """Exercise the ordinary recipient form after a full simulation, then inspect just the local recorder."""
    single = run_path(str(Path(__file__).with_name('newsletter-single.py')))
    targets = {'first':1, 'pending':5000, 'fresh':1000, 'test':1001}
    for label, i in targets.items():
        data[label] = {'id':f'20000000-0000-4000-8000-{i:012x}', 'email':f'person-{i:04d}@example.org'}
    data['tokens'] = []
    data['profile'] = approval['PROFILE']
    before = worker['rows'](site, data)
    fields = single['readiness'](site, data)
    choice = data['fresh']['email']
    send = single['review'](site, fields, choice)
    check(not worker['usage'](site)['hour'] and single['record'](site, data) is None,
          'Reviewing subscriber 1,000 leaves every available slot unused')
    reply, calls = single['post'](site, send)
    check(single['redirected'](reply, data) and len(calls) == 1 and calls[0]['to'] == choice,
          'One manual confirmation sends only reader 1,000 to the private mail recorder')
    single['denied'](site, send, 409)
    result = single['record'](site, data, size=1000)
    check(result['position'] == 1000 and result['status'] == 'accepted' and worker['usage'](site)['hour'] == 1
          and worker['rows'](site, data) == before and not worker['events'](site),
          'All simulated results remain unchanged, with one charged attempt and no follow-up schedule')


if __name__ == '__main__':
    if (not __debug__ or len(sys.argv) not in (2, 3) or os.getenv('YT_NEWS_DISPOSABLE') != 'yes'
            or sys.argv[2:] not in ([], ['--with-single'])):
        raise SystemExit('YT_NEWS_DISPOSABLE=yes python3 tests/editor/newsletter-worker-capacity.py CANDIDATE.zip [--with-single]')
    with OptInSite(plugin=sys.argv[1]) as site:
        data = exercise(site)
        if sys.argv[2:]:
            last_reader(site, data)
