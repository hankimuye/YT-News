"""Compare the same twenty-reader simulation on two isolated installations."""
import json
import os
from pathlib import Path
from runpy import run_path
import sys

from audience import AUDIENCE, VERSION
from opt_in_site import OptInSite
from rehearsal import args
from roundtrip import check

sample=run_path(str(Path(__file__).with_name('newsletter-attempts-upgrade.py')))
simulation=sample['simulation']

# Never log the query body. Keep counters only during the simulated batch.
MEASURE=r"""
    $queue=$service->queue();
    $counters=['transactions'=>0,'commits'=>0,'evidence'=>0,'schema'=>0,'history'=>0];
    $probe=static function ($sql) use (&$counters) {
        $statement=trim($sql);
        if ($statement==='START TRANSACTION') ++$counters['transactions'];
        if ($statement==='COMMIT') ++$counters['commits'];
        if (str_starts_with($statement,'INSERT INTO') && str_contains($sql,'yt_news_newsletter_queue'))
            ++$counters['evidence'];
        if (str_starts_with($statement,'SHOW ') || str_contains($sql,'information_schema.')
            || $statement==='SELECT VERSION()') ++$counters['schema'];
        if (str_contains($sql,'MAX(e.source<>') && str_contains($sql,'yt_news_local_consent'))
            ++$counters['history'];
        return $sql;
    };
    add_filter('query',$probe);
    $before=$wpdb->num_queries;
    $ok=$queue->simulate(...$args);
    $queries=$wpdb->num_queries-$before;
    remove_filter('query',$probe);
    echo json_encode([$ok,$counters,$queries,$queue->status($args[0])],JSON_THROW_ON_ERROR);
"""


def measure(path,version):
    with OptInSite(plugin=path) as site:
        assert site.request(after=VERSION).body=='0.1.0-alpha.'+version
        data,_=sample['selection'](site)
        simulation['prepare'](site,data)
        report=sample['call'](site,data,'status')
        assert report['held']==22
        hooks=simulation['fixture']['cron_hooks'](site)
        values=args(data['campaign'],data['digest'],report['revision'])
        php=AUDIENCE+simulation['messages']['SERVICE']+values+MEASURE
        reply=site.request('admin',early=simulation['CORE'],after=php)
        assert reply.status==200 and not reply.stderr and not reply.location
        ok,counters,queries,after=reply.json
        check(ok and after['attempted']==after['simulated']==20 and after['held']==2
              and not any(after[k] for k in ('uncertain','skipped','closed'))
              and (site.work/'approval-trial.json').read_text()=='[]' and hooks==simulation['fixture']['cron_hooks'](site),
              'Alpha '+version+' completes twenty readers with no mail or scheduling')
        rows=sample['rows'](site,data)
        check(counters['transactions']==counters['commits']==counters['evidence']==counters['history']==40
              and len(rows)==63 and all(rows[1000+i]['state']=='intent' and rows[2000+i]['state']=='recorded'
                                        for i in range(1,21)),
              'Alpha '+version+' keeps two consent reads and two committed events per eligible reader')
        print('Alpha '+version,queries,'queries',json.dumps(counters,sort_keys=True))
        return queries,counters['schema']


if __name__=='__main__':
    if not __debug__ or len(sys.argv)!=3 or os.getenv('YT_NEWS_DISPOSABLE')!='yes':
        raise SystemExit('YT_NEWS_DISPOSABLE=yes python3 tests/editor/newsletter-optimization-cost.py CANDIDATE.zip ALPHA100.zip')
    before,metadata=measure(sys.argv[2],'100')
    after,repeated=measure(sys.argv[1],'105')
    check(0<after*10<=before*3 and 0<repeated*10<=metadata,
          'The matched fixture reduces total queries by at least 70% and schema queries by at least 90%')
