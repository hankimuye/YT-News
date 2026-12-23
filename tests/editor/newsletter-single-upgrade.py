"""Upgrade a completed Alpha 104 mailing and verify backup protection in disposable WordPress."""
import os
from pathlib import Path
from runpy import run_path
import sys
from tempfile import TemporaryDirectory

from audience import VERSION, run
from opt_in_site import OptInSite
from rehearsal import args
from roundtrip import check, replace_existing

HERE = Path(__file__).parent
single = run_path(str(HERE/'newsletter-single.py'))
change = run_path(str(HERE/'restore-captures.py'))['change']
rooted = run_path(str(HERE/'subscriber-capacity.py'))['rooted']


def exercise(site, candidate):
    assert site.request(after=VERSION).body == '0.1.0-alpha.104'
    data = single['setup'](site)
    before = single['state'](site)
    limit = single['usage'](site)
    replace_existing(site, candidate)
    assert site.request(after=VERSION).body == '0.1.0-alpha.111'
    check(before == single['state'](site) and single['usage'](site) == limit
          and single['record'](site, data) is None,
          'Upgrade preserves a fully simulated Alpha 104 mailing without creating a real attempt')

    def review():
        fields = single['readiness'](site, data)
        return single['review'](site, fields, data['first']['email'])

    stale = review()
    assert change(site, True) and change(site, False)
    single['denied'](site, stale, 409)
    check(single['record'](site, data) is None and single['usage'](site) == limit,
          'A hold and release invalidate a previous recipient confirmation without spending a slot')
    current = review()
    reply, calls = single['post'](site, current)
    check(single['redirected'](reply, data) and len(calls) == 1 and calls[0]['to'] == data['first']['email']
          and single['record'](site, data)['status'] == 'accepted'
          and single['usage'](site)['hour'] == limit['hour'] + 1,
          'Fresh confirmation after upgrade hands only the chosen subscriber to the private recorder')

    assert change(site, True)
    # Model restoring the options table from a backup missing only the new result.
    key = single['PREFIX'] + data['campaign']
    original = run(site, args(key) + r"""
        $row=$wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE option_name=%s',$wpdb->options,$args[0]),ARRAY_A);
        if (!$row || $wpdb->delete($wpdb->options,['option_name'=>$args[0]])!==1) exit(1);
        echo json_encode($row);
    """)
    check(not change(site, False) and run(site, r'echo json_encode(\YTNews\RestoreGuard::status($wpdb)["state"]);') == 'held',
          'A missing delivery result prevents release of the protected restore')
    assert run(site, args(original) + r'echo json_encode($wpdb->insert($wpdb->options,$args[0])===1);')
    assert change(site, False)
    single['denied'](site, current, 409)
    check(single['record'](site, data)['status'] == 'accepted' and single['usage'](site)['hour'] == limit['hour'] + 1,
          'Restoring the original record permits release and preserves the single-attempt limit')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) != 3 or os.getenv('YT_NEWS_DISPOSABLE') != 'yes':
        raise SystemExit('YT_NEWS_DISPOSABLE=yes python3 tests/editor/newsletter-single-upgrade.py CANDIDATE.zip ALPHA104.zip')
    config = OptInSite(plugin=sys.argv[2])
    with TemporaryDirectory(dir=config.work.parent) as folder, rooted(config, folder) as site:
        exercise(site, sys.argv[1])
