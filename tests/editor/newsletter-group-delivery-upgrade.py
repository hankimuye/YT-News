"""Reuse Alpha 115 simulations, stop after a slow handoff and verify protected restore. No external mail."""
import json
import os
from pathlib import Path
from runpy import run_path
import sys
from tempfile import TemporaryDirectory

from audience import VERSION, run
from opt_in_site import OptInSite
from rehearsal import args
from roundtrip import check, replace_existing

here = Path(__file__).parent
upgrade = run_path(str(here/'newsletter-single-upgrade.py'))
delivery = run_path(str(here/'newsletter-group-delivery.py'))
single, change = delivery['single'], upgrade['change']


def slow_first(site, data, fields, selected):
    # Limit the monotonic clock change to the test request and the plugin namespace.
    initial = site.now
    setup = r"""
        namespace YTNews {
            function time(): int { return STAMP; }
            function gmdate(string $format, ?int $stamp=null): string {
                return \gmdate($format,$stamp??time());
            }
            function hrtime(bool $numeric=false) {
                return $numeric ? \hrtime(true) + ($GLOBALS['local_delay']??0) : \hrtime();
            }
        }
        namespace {
            add_filter('query',static function($sql) {
                if (str_starts_with($sql,'UPDATE ') && str_contains($sql,"'yt_news_single_v1_")) {
                    $GLOBALS['local_delay']=6000000000;
                }
                return $sql;
            });
    """.replace('STAMP',str(initial))
    site.now = None
    try:
        reply = site.request('post', post=fields, early=setup+single['CORE']+'}')
    finally:
        site.now = initial
    calls = json.loads((site.work/'approval-trial.json').read_text())
    assert single['redirected'](reply, data) and len(calls) == 1, reply.status
    check(calls[0]['to'] == selected[0] and delivery['record'](site,data)['results'] == ['accepted','waiting'],
          'A slow handoff stops at the first durable result with a slot still free')
    delivery['reject'](site,data,fields,409)
    return single['ready']['screen'](site,data).forms['yt-news-review-group-remainder']


def exercise(site, candidate):
    assert site.request(after=VERSION).body == '0.1.0-alpha.115'
    data = single['setup'](site, 2)
    old = single['state'](site)
    budget = single['usage'](site)
    replace_existing(site,candidate)
    assert site.request(after=VERSION).body == '0.1.0-alpha.116'
    check(old == single['state'](site) and budget == single['usage'](site) and not delivery['record'](site,data),
          'Installing Alpha 116 preserves two prior simulations and never starts a real delivery')
    names = [data[k]['email'] for k in ('first','fresh')]

    def prepare():
        start = delivery['form'](site,data,approved=True)
        return delivery['advance'](site,data,start | {'emails':'\n'.join(names)},names)

    stale = prepare()
    assert change(site,True) and change(site,False)
    delivery['reject'](site,data,stale,409)
    check(not delivery['record'](site,data) and budget == single['usage'](site),
          'A restore cycle invalidates even a fully reviewed group without repeating the simulations')
    follow = slow_first(site,data,prepare(),names)
    assert change(site,True) and change(site,False)
    delivery['reject'](site,data,follow,409)
    fresh = single['ready']['screen'](site,data).forms['yt-news-review-group-remainder']
    final = delivery['advance'](site,data,fresh,names)
    reply, calls = single['post'](site,final)
    check(single['redirected'](reply, data) and [c['to'] for c in calls] == [names[1]]
          and single['usage'](site)['hour'] == budget['hour']+2
          and delivery['record'](site,data)['results'] == ['accepted','accepted'],
          'A new review after restore can only submit the unattempted second reader')

    assert change(site,True)
    key = single['PREFIX']+data['campaign']
    original = run(site, args(key)+r"""
        $row=$wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE option_name=%s',$wpdb->options,$args[0]),ARRAY_A);
        if (!$row || $wpdb->delete($wpdb->options,['option_name'=>$args[0]])!==1) exit(1);
        echo json_encode($row);
    """)
    check(not change(site,False) and run(site,r'echo json_encode(\YTNews\RestoreGuard::status($wpdb)["state"]);')=='held',
          'An incomplete restore missing the group record stays on hold')
    assert run(site,args(original)+r'echo json_encode($wpdb->insert($wpdb->options,$args[0])===1);')
    assert change(site,False)
    delivery['reject'](site,data,final,409)
    check(delivery['record'](site,data)['results']==['accepted','accepted']
          and single['usage'](site)['hour']==budget['hour']+2,
          'Restoring the original group evidence preserves both results and cannot authorize another copy')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv)!=3 or os.getenv('YT_NEWS_DISPOSABLE')!='yes':
        raise SystemExit('python3 tests/editor/newsletter-group-delivery-upgrade.py CANDIDATE.zip ALPHA115.zip')
    config=OptInSite(plugin=sys.argv[2])
    with TemporaryDirectory(dir=config.work.parent) as folder, upgrade['rooted'](config,folder) as site:
        exercise(site,sys.argv[1])
