"""M03g. Competing local captures and the opted-in rehearsal callback on a disposable site."""
import os
import sys

from audience import Document, run, submit
from campaigns import raw
from fairness import opportunity
from rehearsal import apply, forms, journal, prepare, status
from rename import newsletters
from roundtrip import check
from worker import WorkerSite, settings, tick


def form(site, draft):
    return Document(newsletters(site, draft).body).forms['yt-news-test-capture']


def main():
    if len(sys.argv) != 2 or not __debug__ or os.getenv('YT_NEWS_DISPOSABLE') != 'yes':
        raise SystemExit('Use an isolated database and supply the candidate ZIP')
    with WorkerSite(plugin=sys.argv[1], theme='59') as site:
        bulk = prepare(site)['cases']['bulk'][0]
        draft = int(raw(site, bulk)['draft_id'])
        site.now = run(site, 'echo json_encode(time()+90);')
        check(submit(site, forms(site,bulk)['init']).status == 303
              and submit(site, settings(site,bulk)['enable']).status == 303
              and tick(site)['result'] == 'idle', 'Enable the idle local scheduler in a disposable installation')
        check(apply(site,bulk,'stage',0) == 'ok' and status(site,bulk)['capacity'] == 20,
              'Start the 22-recipient queue with 20 shared places')
        site.now += 45
        original = form(site,draft)
        # Alter only this request in the fixture, leaving the database available for rollback.
        failed = site.request('post', post=original, early=r"""
            add_filter('query', static function($sql) {
                if (str_starts_with($sql,'INSERT INTO ') && str_contains($sql,"'yt_news_test_receipts_v1'")) {
                    return $sql.' AND 0=1';
                }
                return $sql;
            });
        """)
        check(failed.status == 503 and 'content-disposition' not in failed.headers
              and status(site,bulk)['capacity'] == 20, 'No attachment or budget reservation when the receipt insert fails')
        first = submit(site,original)
        check(first.status == 200 and submit(site,form(site,draft)).status == 200
              and submit(site,form(site,draft)).status == 200 and status(site,bulk)['capacity'] == 17,
              'Retry a failed insert and capture three distinct messages before the next tick')
        opportunity(site,{bulk:17},seconds=15)
        rows = journal(site)
        check(submit(site,form(site,draft)).status == 429 and submit(site,original).body == first.body
              and journal(site) == rows, 'A full automatic minute blocks a new test and allows an exact replay')
        # Exercise a failed receipt read in the anonymous callback only. Never edit real site records.
        fault = r"""
            add_filter('query', static function($sql) {
                if (str_starts_with($sql,'SELECT option_name,autoload,IF(') && str_contains($sql,"'yt_news_test_receipts_v1'")) {
                    return "SELECT 'yt_news_test_receipts_v1' AS option_name,'no' AS autoload,'broken' AS raw";
                }
                return $sql;
            });
        """
        check(tick(site, before=fault)['result'] == 'blocked' and journal(site) == rows,
              'An unreadable test window prevents a scheduled batch without advancing the queue')
        opportunity(site,{bulk:5})
        check(status(site,bulk)['pending'] == 0 and sum(int(r['units']) for r in journal(site)) == 22,
              'All 22 positions finish once after the next valid check')


if __name__ == '__main__':
    main()
