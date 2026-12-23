"""Force a long first consent check in an isolated PHP request without real mail or sleeps."""
import json
import os
from pathlib import Path
from runpy import run_path
import sys

from audience import Document
from opt_in_site import OptInSite
from roundtrip import check

group = run_path(str(Path(__file__).with_name('newsletter-group.py')))


def exercise(site):
    data = group['single']['prepare'](site, 2)
    chosen = [data[k]['email'] for k in ('fresh','first')]
    fields = group['review'](site, data, group['form'](site, data), chosen)
    prior_usage = group['usage'](site)['hour']
    stamp, site.now = site.now, None
    # Advance only the monotonic timer in this PHP request, just after the intent is written.
    clocks = r"""
        namespace YTNews {
            function time(): int { return STAMP; }
            function gmdate(string $format, ?int $timestamp=null): string {
                return \gmdate($format,$timestamp??time());
            }
            function hrtime(bool $numeric=false) {
                return $numeric ? \hrtime(true) + ($GLOBALS['group_delay']??0) : \hrtime();
            }
        }
        namespace {
            add_filter('query', static function($sql) {
                if (str_starts_with($sql,'INSERT INTO') && str_contains($sql,'yt_news_newsletter_queue')) {
                    $GLOBALS['group_delay']=6000000000;
                }
                return $sql;
            });
    """.replace('STAMP',str(stamp))
    reply = site.request('post', post=fields, early=clocks + group['single']['CORE'] + '}')
    site.now = stamp
    assert reply.status == 200 and not reply.location and not reply.stderr
    assert not json.loads((site.work/'approval-trial.json').read_text()) and group['private'](reply.body, data)
    continuation = Document(reply.body).forms[group['CHECK']]
    partial = group['status'](site, data, 'status')
    before = group['rows'](site, data)
    check(partial['simulated'] == partial['attempted'] == partial['held'] == 1
          and not partial['uncertain'] and group['usage'](site)['wait'] == 0
          and continuation['revision'] == partial['revision'] != fields['revision']
          and fields['binding'] == continuation['binding'],
          'A slow first reader yields a new review revision after the result and before another intent')
    group['reject'](site, data, fields, 409)
    group['advance'](site, data, continuation, chosen)
    after = group['rows'](site, data)
    final = group['status'](site, data, 'status')
    check(final['simulated'] == final['attempted'] == 2
          and group['usage'](site)['hour'] == prior_usage + 2
          and not final['uncertain'] and not final['held']
          and all(before[i] == after[i] for i in (1,1001,2001)),
          'Continuation preserves the first reader and only charges the remaining subscriber')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) != 2 or os.getenv('YT_NEWS_DISPOSABLE') != 'yes':
        raise SystemExit('YT_NEWS_DISPOSABLE=yes python3 tests/editor/newsletter-group-timing.py CANDIDATE.zip')
    with OptInSite(plugin=sys.argv[1]) as site:
        exercise(site)
