"""Upgrade both prepared and already attempted Alpha 105 mailings using a private recorder."""
import os
from pathlib import Path
from runpy import run_path
import sys

from audience import VERSION
from opt_in_site import OptInSite
from roundtrip import check, replace_existing

guided = run_path(str(Path(__file__).with_name('newsletter-guided.py')))
single = guided['single']


def exercise(site, candidate, attempted):
    assert site.request(after=VERSION).body == '0.1.0-alpha.105'
    data = single['setup'](site, 1)
    address = data['first']['email']
    if attempted:
        form = single['review'](site, single['readiness'](site, data), address, schedule=False)
        reply, calls = single['post'](site, form)
        assert single['redirected'](reply, data) and len(calls) == 1 and calls[0]['to'] == address
        receipt = single['record'](site, data)
        assert receipt['status'] == 'accepted'
    before = single['state'](site)
    usage = single['usage'](site)
    replace_existing(site, candidate)
    assert site.request(after=VERSION).body == '0.1.0-alpha.118'
    assert before == single['state'](site) and usage == single['usage'](site)
    if attempted:
        doc = guided['screen'](site, data, reply.location)
        assert single['status'](doc, 'accepted')
        assert not set(doc.forms).intersection((guided['START'], guided['NEXT'], guided['SEND']))
        single['denied'](site, form, 409)
        check(receipt == single['record'](site, data) and usage == single['usage'](site)
              and before == single['state'](site),
              'An Alpha 105 result survives replacement and blocks both a new send and a stale confirmation')
    else:
        fields = guided['form'](site, data, approved=True) | {'email':address}
        guided['advance'](site, data, fields, guided['SEND'], address)
        check(single['record'](site, data) is None and usage == single['usage'](site)
              and before == single['state'](site),
              'An Alpha 105 preparation opens the guided confirmation without another check slot or mail handoff')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) != 3 or os.getenv('YT_NEWS_DISPOSABLE') != 'yes':
        raise SystemExit('YT_NEWS_DISPOSABLE=yes python3 tests/editor/newsletter-guided-upgrade.py CANDIDATE.zip ALPHA105.zip')
    for attempted in (False, True):
        with OptInSite(plugin=sys.argv[2]) as site:
            exercise(site, sys.argv[1], attempted)
