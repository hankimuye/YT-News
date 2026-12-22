"""Simulate loss of a queue lock or the restore guard on a disposable site."""
import os
from pathlib import Path
from runpy import run_path
import sys

from opt_in_site import OptInSite
from roundtrip import check

batch=run_path(str(Path(__file__).with_name('newsletter-batch.py')))
source=run_path(str(Path(__file__).with_name('newsletter-attempts-upgrade.py')))

# The UPDATE is part of the reader transaction. Inserting a malformed restore
# marker through this same transaction must roll it back with the queue write.
FAULT=r"""
    add_filter('query',static function ($sql) use ($wpdb) {
        static $updates=0;
        if (!str_starts_with(ltrim($sql),'UPDATE') || !str_contains($sql,'yt_news_newsletter_queue')
            || ++$updates!==NUMBER) return $sql;
        if ('CASE'==='lock') {
            $name='ytnews_marker_'.substr(hash('sha256',DB_NAME.':'.$wpdb->prefix.'yt_news_subscribers'),0,44);
            if ((string)$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$name))!=='1')
                throw new RuntimeException('fixture lock');
        } else {
            if ($wpdb->insert($wpdb->options,[
                'option_name'=>'yt_news_restore_v1','option_value'=>'fixture-hold','autoload'=>'no'
            ])!==1) throw new RuntimeException('fixture hold');
        }
        touch(H_ROOT.'/tmp/CASE-NUMBER');
        return $sql;
    });
"""


def exercise(site):
    data,_=source['selection'](site)
    batch['prepare'](site,data)
    report=batch['call'](site,data,'status')
    original=source['rows'](site,data)
    hooks=batch['fixture']['cron_hooks'](site)

    def interrupt(case,number):
        sql=FAULT.replace('CASE',case).replace('NUMBER',str(number))
        ok,now,_=batch['batch'](site,data,report,before=sql)
        assert not ok and (site.work/'tmp'/f'{case}-{number}').exists()
        return now

    for case in ('lock','restore'):
        check(interrupt(case,1)==report and source['rows'](site,data)==original,
              'A mid-write '+case+' failure prevents the first intent commit without changing queue rows')
    held=interrupt('restore',2)
    rows=source['rows'](site,data)
    check(held['held']==21 and held['attempted']==held['uncertain']==1 and held['simulated']==0
          and rows[1001]['state']=='intent' and 2001 not in rows
          and all(rows[i]==r for i,r in original.items() if i>1),
          'A restore problem during the result write leaves the committed intent unresolved')
    check(not batch['batch'](site,data,held)[0] and source['rows'](site,data)==rows
          and hooks==batch['fixture']['cron_hooks'](site),
          'The interrupted reader cannot be replayed and the remaining twenty-one readers stay held')


if __name__=='__main__':
    if not __debug__ or len(sys.argv)!=2 or os.getenv('YT_NEWS_DISPOSABLE')!='yes':
        raise SystemExit('YT_NEWS_DISPOSABLE=yes python3 tests/editor/newsletter-optimization-locks.py CANDIDATE.zip')
    with OptInSite(plugin=sys.argv[1]) as site:
        exercise(site)
