"""Stop a disposable PHP process with one attempt committed and a result in flight."""
from concurrent.futures import ThreadPoolExecutor
import os
from pathlib import Path
from runpy import run_path
import sys
import time

from audience import AUDIENCE
from opt_in_site import OptInSite
from rehearsal import args
from roundtrip import check

recovery=run_path(str(Path(__file__).with_name('newsletter-attempts.py')))
queue,approval,fixture=recovery['queue'],recovery['approval'],recovery['fixture']
messages=recovery['messages']


def exercise(site):
    data=approval['setup'](site)
    data['tokens'].append(fixture['confirm'](site,data['fresh']))
    data['selection']=approval['save'](site,data['campaign'],data['lists'],expected=2)
    queue['approve'](site,data)
    assert queue['call'](site,data,'initialize') and queue['call'](site,data,'prepare')
    prior=queue['call'](site,data,'status')
    hooks=fixture['cron_hooks'](site)
    flags=site.work/'tmp'

    def request(command,report,before=''):
        values=args(data['campaign'],data['digest'],report['revision'],data['placeholder'])
        php=AUDIENCE+values+recovery['SERVICE']+before+'echo json_encode('+recovery[command]+',JSON_THROW_ON_ERROR);'
        reply=site.request('admin',early=messages['CORE'],after=php)
        assert reply.status==200 and not reply.location and not reply.stderr
        assert (site.work/'approval-trial.json').read_text()=='[]'
        return reply.json

    # Reader 1 has finished. Reader 2 has a durable intent. Terminate during
    # the fourth COMMIT, without returning control to the queue's finally block.
    stop=r"""
        add_filter('query',static function ($sql) {
            static $n=0;
            if (trim($sql)==='COMMIT' && ++$n===4) {
                touch(H_ROOT.'/tmp/before-result');
                $deadline=hrtime(true)+20000000000;
                while (!is_file(H_ROOT.'/tmp/finish-process')) {
                    if (hrtime(true)>=$deadline) throw new RuntimeException('worker pause timeout');
                    usleep(10000);
                }
                exit(json_encode('exited'));
            }
            return $sql;
        });
    """
    with ThreadPoolExecutor(1) as pool:
        worker=pool.submit(request,'SIMULATE',prior,stop)
        try:
            arrived=flags/'before-result'
            deadline=time.monotonic()+20
            while not arrived.exists() and not worker.done() and time.monotonic()<deadline:
                time.sleep(.01)
            assert arrived.exists(), 'No second result transaction'
            visible=queue['call'](site,data,'status')
            check(recovery['counts'](visible,0,1,1,0) and request('CLOSE',visible) is False
                  and request('SIMULATE',visible) is False,
                  'Another operator cannot close or replay an active attempt while its result is in flight')
            original=queue['entries'](site,data)
        finally:
            (flags/'finish-process').touch()
        assert worker.result()=='exited'

    check(visible==queue['call'](site,data,'status') and original==queue['entries'](site,data)
          and [int(r['ordinal']) for r in original]==[0,1,2,1001,1002,2001]
          and request('SIMULATE',prior) is False and request('SIMULATE',visible) is False,
          'Process exit leaves the first result and both intents durable without guessing the second outcome')
    assert request('CLOSE',visible) is True
    closed=queue['call'](site,data,'status')
    rows=queue['entries'](site,data)
    check(recovery['counts'](closed,0,1,0,1) and len(rows)==7 and rows[-1]['state']=='closed'
          and all(original[i]==rows[i] for i in [1,3,4,5])
          and not request('SIMULATE',closed) and fixture['cron_hooks'](site)==hooks,
          'The next process can abandon only the interrupted reader and cannot send or restart either reader')


if __name__=='__main__':
    if not __debug__ or len(sys.argv)!=2 or os.getenv('YT_NEWS_DISPOSABLE')!='yes':
        raise SystemExit('YT_NEWS_DISPOSABLE=yes python3 tests/editor/newsletter-attempts-exit.py CANDIDATE.zip')
    with OptInSite(plugin=sys.argv[1]) as site:
        exercise(site)
