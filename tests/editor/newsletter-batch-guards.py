"""Offline batch permission, integrity, concurrency and rollback checks on disposable WordPress."""
from concurrent.futures import ThreadPoolExecutor
import json
import os
from pathlib import Path
import re
from runpy import run_path
import sys
import time

from audience import AUDIENCE
from opt_in_site import OptInSite, trial
from rehearsal import args
from roundtrip import check

queue = run_path(str(Path(__file__).with_name('newsletter-queue.py')))
messages, approval, fixture = queue['messages'], queue['approval'], queue['fixture']
state = messages['state']
REPORT = '$queue->status($campaign)'
SIMULATE = '$queue->simulate($campaign,$digest,$revision)'
SERVICE = messages['SERVICE'] + r"""
    [$campaign,$digest,$revision,$other]=$args;
    $table=$wpdb->prefix.'yt_news_newsletter_queue';
    $queue=$service->queue();
    $bad=str_repeat('0',64);
"""


def compete(site, request, prior):
    """Two independent PHP requests use one site and exactly the same queue revision."""
    pause = r"""
        add_filter('query',static function ($sql) use ($table) {
            static $seen=false;
            if (str_starts_with(ltrim($sql),'UPDATE `'.$table.'`')) $seen=true;
            if ($seen && trim($sql)==='COMMIT') {
                touch(H_ROOT.'/tmp/batch-updated');
                $deadline=hrtime(true)+15000000000;
                while (!is_file(H_ROOT.'/tmp/batch-release')) {
                    if (hrtime(true)>=$deadline) throw new RuntimeException('fixture pause');
                    usleep(10000);
                }
            }
            return $sql;
        });
    """
    contender = r"""
        add_filter('query',static function ($sql) {
            if (str_contains($sql,'GET_LOCK(')) touch(H_ROOT.'/tmp/batch-contender');
            return $sql;
        });
    """
    # The first process has consumed its fixture and stops before writing response logs.
    # Run the reader and rival in order, then let the first process finish.
    with ThreadPoolExecutor(1) as pool:
        first = pool.submit(request, SIMULATE, before=pause)
        try:
            entered = site.work/'tmp'/'batch-updated'
            deadline = time.monotonic()+15
            while not entered.exists() and not first.done() and time.monotonic()<deadline:
                time.sleep(.01)
            assert entered.exists(), 'No simulated batch reached commit'
            visible = request(REPORT)
            rival = request(SIMULATE, before=contender)
        finally:
            (site.work/'tmp'/'batch-release').touch()
        committed = first.result()
    check(visible==prior and committed is True and rival is False and (site.work/'tmp'/'batch-contender').exists(),
          'A competing batch sees only committed counts and cannot claim work held by another WordPress process')


def exercise(site):
    data = approval['setup'](site)
    data['tokens'].append(fixture['confirm'](site, data['fresh']))
    data['selection'] = approval['save'](site, data['campaign'], data['lists'], expected=2)
    queue['approve'](site,data)
    assert queue['call'](site,data,'initialize')
    revision = '0'*64

    def request(expression, early='', before=''):
        params = args(data['campaign'],data['digest'],revision,data['placeholder'])
        reply = site.request('admin',early=messages['CORE']+early,after=AUDIENCE+params+SERVICE+before+
                             'echo json_encode('+expression+',JSON_THROW_ON_ERROR);')
        assert reply.status==200 and not reply.location and not reply.stderr
        assert (site.work/'approval-trial.json').read_text()=='[]', 'Mail attempted during simulation'
        return reply.json

    check(request(SIMULATE) is False and request(REPORT) is None and not queue['entries'](site,data),
          'A batch cannot create work for an approved newsletter without a prepared queue')
    assert queue['call'](site,data,'prepare')
    original = request(REPORT)
    revision = original['revision']
    assert re.fullmatch('[a-f0-9]{64}',revision) and original['held']==2 and original['simulated']==0
    before = state(site)
    for cap in (*approval['CAPS'],'yt_news_operate_delivery'):
        assert request(SIMULATE,trial['DENY'].replace('CAP',cap)) is False, cap
    check(state(site)==before, 'The service enforces all newsletter permissions and delivery operator access')
    check(request(SIMULATE,trial['HOLD']) is False and request(SIMULATE,trial['HOOKS'][0]) is False
          and state(site)==before, 'A restore hold or changed WordPress mail route blocks simulated progress')
    check(request(r"""[
        $queue->simulate($other,$digest,$revision),
        $queue->simulate($campaign,$bad,$revision),
        $queue->simulate($campaign,$digest,$bad),
        $queue->simulate($campaign,$digest,'')
    ]""")==[False]*4 and state(site)==before,
          'An unrelated mailing, wrong approval, wrong revision or empty revision cannot start a batch')

    # Change one row without changing its seal, then restore only that fixture field.
    assert request('$wpdb->query("UPDATE `$table` SET state=\'skipped\' WHERE ordinal=1")')==1
    try:
        damaged = state(site)
        check(request(REPORT) is False and request(SIMULATE) is False and state(site)==damaged,
              'A forged skipped state blocks simulation and leaves all entries untouched')
    finally:
        assert request('$wpdb->query("UPDATE `$table` SET state=\'held\' WHERE ordinal=1")')==1
    assert request(REPORT)==original and state(site)==before

    # Keep both the time and recipient count fixed. Only the retained permissions differ.
    fixture['unsubscribe'](site,data['tokens'][0],'list')
    assert queue['call'](site,data,'check')
    prior = request(REPORT)
    before = state(site)
    check(prior['checked_at']==original['checked_at'] and prior['held']==2 and prior['revision']!=revision
          and request(SIMULATE) is False and state(site)==before,
          'A same-second permission change invalidates the open batch even when both readers still qualify')
    revision = prior['revision']

    # Let the real UPDATE run, then reject COMMIT after the plugin has verified the write.
    fault = r"""
        $written=$failed=$rolled=false;
        add_filter('query',static function ($sql) use ($table,&$written,&$failed,&$rolled) {
            if (str_starts_with(ltrim($sql),'UPDATE `'.$table.'`')) $written=true;
            if ($written && trim($sql)==='COMMIT') { $failed=true; return ''; }
            if ($failed && trim($sql)==='ROLLBACK') $rolled=true;
            return $sql;
        });
    """
    check(request(f'[{SIMULATE},$written,$failed,$rolled]',before=fault)==[False,True,True,True]
          and request(REPORT)==prior and state(site)==before,
          'An interrupted commit rolls back the first intent and leaves both entries untouched with their original revision available')

    options=messages['option_proof'](site,exclude_budget=True)
    budget=r'\YTNews\DeliveryBudget::status($wpdb)'
    start=request(budget)
    compete(site,request,prior)
    end=request(budget)
    done = request(REPORT)
    rows = queue['entries'](site,data)
    check(done['count']==done['simulated']==2 and done['held']==done['skipped']==0
          and done['revision']!=revision and len(rows)==7
          and [r['state'] for r in rows[3:]]==['intent','intent','recorded','recorded'],
          'A safe retry completes two readers once without adding jobs')
    after = state(site)
    (tables,receipts),hooks,mail = before[0]
    (next_tables,next_receipts),next_hooks,next_mail = after[0]
    changed = [key for key in tables if tables[key]!=next_tables.get(key)]
    sensitive = approval['private'](data)+list(approval['PROFILE'].values())+['yt_news_unsubscribe','<html']
    check(tables.keys()==next_tables.keys() and len(changed)==1 and changed[0].endswith('yt_news_newsletter_queue')
          and (receipts,hooks,mail)==(next_receipts,next_hooks,next_mail)
          and options==messages['option_proof'](site,exclude_budget=True)
          and end['minute']==start['minute']+2 and end['hour']==start['hour']+2
          and not any(token in json.dumps([rows,done]) for token in sensitive),
          'Two attempts change only the queue and shared allowance without storing a message or scheduling a task')
    check(request(SIMULATE) is False and request(REPORT)==done and state(site)==after,
          'Repeating a committed request leaves the original batch result intact')
    revision = done['revision']
    check(request(SIMULATE) is False and state(site)==after,
          'A fresh revision cannot restart an exhausted queue')


if __name__=='__main__':
    if not __debug__ or len(sys.argv)!=2 or os.getenv('YT_NEWS_DISPOSABLE')!='yes':
        raise SystemExit('YT_NEWS_DISPOSABLE=yes python3 tests/editor/newsletter-batch-guards.py CANDIDATE.zip')
    with OptInSite(plugin=sys.argv[1]) as site:
        exercise(site)
