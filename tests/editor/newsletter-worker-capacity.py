"""A full 1,000-reader automatic simulation with disposable WordPress Cron and no mail."""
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
    # Replay after the hour has cleared so throttling cannot mask a second attempt.
    site.now += 3600
    worker['tick'](site, token, fire=False)
    check(worker['rows'](site, data) == final and not worker['usage'](site)['hour']
          and not worker['events'](site) and cron_hooks(site) == hooks and decisions == approval['approvals'](site),
          'An expired callback cannot restart a completed queue even with the entire allowance available')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) != 2 or os.getenv('YT_NEWS_DISPOSABLE') != 'yes':
        raise SystemExit('YT_NEWS_DISPOSABLE=yes python3 tests/editor/newsletter-worker-capacity.py CANDIDATE.zip')
    with OptInSite(plugin=sys.argv[1]) as site:
        exercise(site)
