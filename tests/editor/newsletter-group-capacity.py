"""Verify a five-person check at the audience limit on disposable WordPress."""
import os
from pathlib import Path
from runpy import run_path
import sys

from audience import run
from opt_in_site import OptInSite
from roundtrip import check

group = run_path(str(Path(__file__).with_name('newsletter-group.py')))
approval = group['approval']


def exercise(site):
    lists, _ = approval['overlap_fixture'](site)
    campaign, _ = approval['mailing'](site)
    data = {'campaign':campaign, 'selection':approval['save'](site, campaign, lists, expected=1000)}
    group['ready']['queue']['approve'](site, data)
    site.now = run(site, 'echo json_encode(time());') + 600
    positions = [1000, 700, 501, 23, 1]
    selected = [group['address'](position) for position in positions]
    hooks = approval['fixture']['cron_hooks'](site)
    start = group['form'](site, data)
    fields = group['review'](site, data, start, selected)
    check(group['status'](site, data, 'status') is None and not group['usage'](site)['hour'],
          'Five addresses across ten overlapping lists can be reviewed without queue or budget writes')
    original = fields
    checked = -1
    for step in range(6):
        doc = group['page'](site, data, fields, ())
        main, = doc.all('main')
        current = int(main['data-group-checked'])
        assert checked < current <= 5 and int(main['data-group-total']) == 5
        checked = current
        print('Completed readers after step', step+1, checked)
        if checked == 5:
            assert not doc.forms
            break
        fields = doc.forms[group['CHECK']]
        assert fields['revision'] != original['revision'] and fields['binding'] == original['binding']
        assert fields['issued'] == original['issued']
    assert checked == 5
    report = group['status'](site, data, 'status')
    saved = group['rows'](site, data)
    check(report['held'] == 995 and report['simulated'] == report['attempted'] == 5
          and all(saved[i]['state'] == ('simulated' if i in positions else 'held')
                  and int(saved[i]['scope_mask']) == 1023 for i in range(1,1001))
          and set(saved) == set(range(1001)) | {base+i for base in (1000,2000) for i in positions},
          'The first and last readers and three other chosen positions have one intent and one result each')
    group['reject'](site, data, original, 409)
    group['review'](site, data, start, selected[::-1], checked=selected)
    check(group['rows'](site, data) == saved and group['usage'](site)['hour'] == 5
          and approval['fixture']['cron_hooks'](site) == hooks and not group['single']['record'](site, data),
          'Reordering or replaying a completed group leaves all 1,000 rows and five reservations unchanged')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) != 2 or os.getenv('YT_NEWS_DISPOSABLE') != 'yes':
        raise SystemExit('YT_NEWS_DISPOSABLE=yes python3 tests/editor/newsletter-group-capacity.py CANDIDATE.zip')
    with OptInSite(plugin=sys.argv[1]) as site:
        exercise(site)
