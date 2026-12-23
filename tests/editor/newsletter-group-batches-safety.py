"""Upgrade an active Alpha 116 mailing, then interrupt larger groups. Local recorders only."""
import os
from pathlib import Path
from runpy import run_path
import sys
from tempfile import TemporaryDirectory

from audience import VERSION, run
from opt_in_site import OptInSite
from roundtrip import check, replace_existing

HERE = Path(__file__).parent
upgrade = run_path(str(HERE/'newsletter-group-delivery-upgrade.py'))
d = upgrade['delivery']
single, usage, record, post = (d[k] for k in ('single', 'usage', 'record', 'post'))
RESUME = 'yt-news-review-group-remainder'


def check_upgrade(site, candidate):
    assert site.request(after=VERSION).body == '0.1.0-alpha.116'
    data = single['setup'](site)
    names = [data[k]['email'] for k in ('fresh', 'first')]
    start = d['form'](site, data, approved=True) | {'emails':'\n'.join(names)}
    first = d['advance'](site, data, start, names, schedule=False)
    resume = upgrade['slow_first'](site, data, first, names)
    old = d['advance'](site, data, resume, names)
    prior = record(site, data)
    budget = usage(site)
    replace_existing(site, candidate)
    assert site.request(after=VERSION).body == '0.1.0-alpha.117'
    d['reject'](site, data, old, 409)
    d['reject'](site, data, first, 409)
    check(prior == record(site, data) and usage(site) == budget,
          'An Alpha 116 pause survives the upgrade and neither old confirmation can send another copy')
    fresh = single['ready']['screen'](site, data).forms[RESUME]
    final = d['advance'](site, data, fresh, names)
    reply, calls = post(site, final)
    assert single['redirected'](reply, data)
    d['inspect'](calls, names[1:])
    d['reject'](site, data, final, 409)
    check(record(site,data)['results'] == ['accepted','accepted'] and usage(site)['hour'] == budget['hour']+1,
          'The new review preserves the original order and resumes only the second Alpha 116 reader')


def pause(site, limited):
    data = d['approved_list'](site)
    order = [21, 12, 14, 1, 7, 10, 2, 15, 5]
    names = [d['address'](i) for i in order]
    start = d['form'](site,data,approved=True) | {'emails':'\n'.join(names)}
    progress = d['advance'](site,data,start)
    site.now += 60
    fields = d['advance'](site,data,progress,names)
    if limited:
        d['worker']['rate']['seed_window'](site,17-usage(site)['minute'])
    count = 3 if limited else 5
    reply, calls = post(site,fields)
    assert d['guided']['redirected'](reply, data)
    d['inspect'](calls,names[:count])
    row = record(site,data)
    assert row['positions'] == order and row['results'] == ['accepted']*count+['waiting']*(9-count)
    screen = d['guided']['screen'](site, data, reply.location)
    if limited:
        assert RESUME not in screen.forms and usage(site)['minute'] == 20
        site.now += 60
        screen = d['guided']['screen'](site, data, reply.location)
    resume = screen.forms[RESUME]
    doc = d['advance'](site,data,resume,names,document=True)
    now = min(5,len(names)-count)
    marks = [item['data-batch'] for item in doc.all('li')]
    check(marks == ['accepted']*count+['now']*now+['later']*(len(names)-count-now),
          f'After {count} accepted messages the next confirmation starts at recipient {count+1} and covers exactly {now}')
    final = doc.forms[d['SEND']]
    used = usage(site)
    if limited:
        reply, calls = post(site,final,case='lost')
        assert d['guided']['redirected'](reply, data)
        d['inspect'](calls,names[count:count+1])
        d['reject'](site,data,final,409)
        d['reject'](site,data,resume,409)
        assert RESUME not in d['guided']['screen'](site, data, reply.location).forms
        check(record(site,data)['results'] == ['accepted']*3+['uncertain']+['waiting']*5
              and usage(site)['hour'] == used['hour']+1,
              'A lost response in the second batch preserves the first three results and blocks the final five')
    else:
        assert run(site,"echo json_encode($s->suppress('20000000-0000-4000-8000-000000000010')===true);")
        d['reject'](site,data,final,409)
        d['reject'](site,data,resume,409)
        assert RESUME not in d['guided']['screen'](site, data, reply.location).forms
        check(record(site,data) == row and usage(site) == used,
              'Withdrawal by recipient six after review prevents the second batch without changing the first five results')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv)!=3 or os.getenv('YT_NEWS_DISPOSABLE')!='yes':
        raise SystemExit('python3 tests/editor/newsletter-group-batches-safety.py CANDIDATE.zip ALPHA116.zip')
    config=OptInSite(plugin=sys.argv[2])
    with TemporaryDirectory(dir=config.work.parent) as folder, upgrade['upgrade']['rooted'](config,folder) as site:
        check_upgrade(site, sys.argv[1])
    for limited in (True, False):
        with OptInSite(plugin=sys.argv[1]) as site:
            pause(site, limited)
