"""Run WordPress's unmodified wp-cron.php on a disposable site using the real clock."""
import os
from pathlib import Path
from runpy import run_path
import sys
import time

from audience import run
from opt_in_site import OptInSite
from roundtrip import check

h = run_path(str(Path(__file__).with_name('newsletter-worker.py')))


def request(site):
    assert site.now is None
    reply = site.request('cron-entry', '/wp-cron.php', uid=0, early=h['CORE'] + r"""
        if (!wp_doing_cron() || is_admin()) throw new RuntimeException('Unexpected WordPress context');
        add_action('yt_news_newsletter_simulation_tick', static function() {
            if (get_current_user_id() !== 0) throw new RuntimeException('Unexpected user');
            file_put_contents(H_ROOT.'/tmp/cron-calls','1',FILE_APPEND);
        }, 1);
    """)
    assert reply.status == 200 and not reply.stderr and not reply.body
    assert (site.work/'approval-trial.json').read_text() == '[]'


def exercise(site):
    data = h['approval']['setup'](site)
    site.now = None
    h['rate']['simulation']['prepare'](site, data)
    # Only test the opted-in mailing in this disposable copy. Background maintenance
    # from the fresh WordPress install has no role in this check.
    assert run(site, r'echo json_encode(_set_cron_array([],true)===true || !_get_cron_array());')
    fields = h['forms'](site, data)[h['START']]
    assert h['redirected'](h['post'](site, fields), data)
    event, = h['events'](site)
    called = site.work/'tmp/cron-calls'
    request(site)
    check(not called.exists() and h['events'](site) == [event] and h['call'](site,data,'status')['held'] == 1,
          'The WordPress Cron entry point leaves the future event alone')
    delay = event[0] + 1 - time.time()
    assert 0 < delay <= 62
    time.sleep(delay)
    request(site)
    progress = h['call'](site, data, 'status')
    check(called.read_text() == '1' and progress['simulated'] == 1 and progress['held'] == 0
          and h['view'](site, data)['state'] == 'idle' and not h['events'](site),
          'Unmodified wp-cron.php dispatches the due event anonymously and removes the recurrence on completion')
    original = h['rows'](site, data)
    request(site)
    check(called.read_text() == '1' and h['rows'](site, data) == original and not h['events'](site),
          'A second request to wp-cron.php leaves the finished queue unchanged without mail')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) != 2 or os.getenv('YT_NEWS_DISPOSABLE') != 'yes':
        raise SystemExit('YT_NEWS_DISPOSABLE=yes python3 tests/editor/newsletter-worker-entry.py CANDIDATE.zip')
    with OptInSite(plugin=sys.argv[1]) as site:
        exercise(site)
