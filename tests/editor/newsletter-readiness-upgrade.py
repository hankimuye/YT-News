"""Exercise active Alpha 103 schedules and older completed queues after an isolated upgrade."""
import os
from pathlib import Path
from runpy import run_path
import sys

from audience import Document, SERVICE, VERSION, run
from opt_in_site import OptInSite
from roundtrip import check, param, replace_existing

ready = run_path(str(Path(__file__).with_name('newsletter-readiness.py')))
worker = ready['worker']
call, rows, usage = worker['call'], worker['rows'], worker['usage']


def review(site, data, expected, **checks):
    fields = worker['forms'](site, data)[ready['FORM']]
    redirect = worker['post'](site, fields)
    assert redirect.status == 303 and param(redirect.location, 'readiness_check')
    page = site.request('admin', redirect.location.split('#')[0], early=worker['CORE'],
                        after=SERVICE+r'(new \YTNews\CampaignAdmin($c))->screen();')
    assert page.status == 200 and not page.stderr and 'action=yt_news_unsubscribe' not in page.body
    assert (site.work/'approval-trial.json').read_text() == '[]'
    return ready['result'](Document(page.body), expected, **checks)


def active(site, candidate):
    assert site.request(after=VERSION).body == '0.1.0-alpha.103'
    data = worker['prepared'](site)
    site.now = run(site, 'echo json_encode(time());') + 600
    token = worker['start'](site, data)
    site.now += 60
    worker['tick'](site, token)
    original = rows(site, data)
    events = worker['events'](site)
    limit = usage(site)
    assert limit['minute'] == 20 and len(events) == 1 and call(site, data, 'status')['held'] == 2
    replace_existing(site, candidate)
    assert site.request(after=VERSION).body == '0.1.0-alpha.118'
    check(review(site, data, 'attention', queue='waiting', automatic='running', limits='wait')
          and rows(site, data) == original and worker['events'](site) == events and usage(site) == limit,
          'The Alpha 103 recurring event, first 20 results and allowance survive the upgrade and inspection')
    site.now += 60
    worker['tick'](site, token)
    complete = rows(site, data)
    check(review(site, data, 'passed') and rows(site, data) == complete and not worker['events'](site)
          and call(site, data, 'status')['simulated'] == 22 and usage(site)['hour'] == 22
          and all(original[i] == complete[i] for i in original if i not in (0,21,22)),
          'The original Cron event completes just the two remaining readers and passes all seven checks')


def legacy(site, candidate):
    assert site.request(after=VERSION).body == '0.1.0-alpha.99'
    data = worker['prepared'](site)
    site.now = run(site, 'echo json_encode(time());') + 600
    for _ in range(2):
        assert worker['batch'](site, data, call(site, data, 'status'))[0]
        site.now += 60
    original = rows(site, data)
    assert call(site, data, 'status')['simulated'] == 22 and len(original) == 23
    replace_existing(site, candidate)
    assert site.request(after=VERSION).body == '0.1.0-alpha.118'
    check(review(site, data, 'attention', queue='legacy', messages='pass')
          and rows(site, data) == original and usage(site)['hour'] == 0 and not worker['events'](site),
          'Alpha 99 results remain visible without backfilling missing attempt records or claiming a clean pass')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) != 4 or os.getenv('YT_NEWS_DISPOSABLE') != 'yes':
        raise SystemExit('python3 tests/editor/newsletter-readiness-upgrade.py CANDIDATE.zip ALPHA103.zip ALPHA99.zip')
    for test, archive in ((active, sys.argv[2]), (legacy, sys.argv[3])):
        with OptInSite(plugin=archive) as site:
            test(site, sys.argv[1])
