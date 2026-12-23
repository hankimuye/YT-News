"""Exercise small group recovery and admission on disposable WordPress. No live mail."""
import os
from pathlib import Path
from runpy import run_path
import sys

from audience import AUDIENCE, run
from opt_in_site import OptInSite, trial
from rehearsal import args
from roundtrip import check

worker = run_path(str(Path(__file__).with_name('newsletter-worker.py')))
rate = worker['rate']
rows, window = rate['rows'], rate['window']
messages = rate['simulation']['messages']
GROUP = [3, 6, 9, 11, 22]
STATUS = '$queue->groupStatus($id,$digest,$positions)'
SIMULATE = '$queue->simulateGroup($id,$digest,$revision,$positions)'
BOTH = f'[{STATUS},{SIMULATE}]'


def request(site, data, report, expression, positions=GROUP, *, early='', before=''):
    values = args(data['campaign'], data['digest'], report['revision'], positions)
    source = AUDIENCE + messages['SERVICE'] + values + r"""
        [$id,$digest,$revision,$positions]=$args;
        $queue=$service->queue();
    """ + before + 'echo json_encode(' + expression + ',JSON_THROW_ON_ERROR);'
    reply = site.request('admin', early=messages['CORE']+early, after=source)
    assert reply.status == 200 and not reply.location and not reply.stderr
    assert (site.work/'approval-trial.json').read_text() == '[]', 'Unexpected mail during group simulation'
    return reply.json


def guards(site, data, other, initial):
    before = rows(site, data)
    assert initial['held'] == 22 and window(site, 0, 0, 0)
    malformed = r"""
        $invalid=[[],[1],[1,2,3,4,5,6],[1,1],[0,1],[1,23],[1,-2],[1,"2"],[1,2.0],
            [1,true],[1,[2]],[0=>1,2=>2]];
        $blocked=[];
        foreach ($invalid as $sample) {
            $blocked[]=$queue->groupStatus($id,$digest,$sample)===false
                && !$queue->simulateGroup($id,$digest,$revision,$sample);
        }
    """
    check(request(site, data, initial, '$blocked', before=malformed) == [True]*12
          and request(site, data, initial, BOTH, before='$digest=str_repeat("0",64);') == [False, False]
          and request(site, data, initial, SIMULATE, before='$revision=str_repeat("0",64);') is False,
          'The service rejects wrong sizes, duplicate, out-of-range and malformed positions and stale approval data')

    for cap in (*rate['approval']['CAPS'], 'yt_news_operate_delivery', 'yt_news_setup_site', 'yt_news_test_transport'):
        assert request(site, data, initial, BOTH, early=trial['DENY'].replace('CAP',cap)) == [False, False], cap
    check(request(site, data, initial, BOTH, early=trial['HOLD']) == [False, False]
          and rows(site, data) == before and window(site, 0, 0, 0),
          'A missing permission or restore hold denies both lookup and simulation without using any slots')

    # A damaged real-delivery record cannot be treated as an unused attempt.
    name = 'yt_news_single_v1_' + data['campaign']
    assert run(site, args(name) + 'echo json_encode(add_option($args[0],"damaged","","no"));')
    try:
        check(request(site, data, initial, BOTH) == [False, False] and rows(site, data) == before,
              'An unreadable prior delivery record blocks a new group check')
    finally:
        assert run(site, args(name) + 'echo json_encode(delete_option($args[0]));')

    worker['start'](site, data)
    second = rate['call'](site, other, 'status')
    check(request(site, data, initial, BOTH) == request(site, other, second, BOTH) == [False, False]
          and rows(site, data) == before and window(site, 0, 0, 0),
          'An active automatic simulation prevents a manual group on either mailing')
    pause = worker['forms'](site, data)[worker['PAUSE']]
    assert worker['redirected'](worker['post'](site, pause), data) and not worker['events'](site)


def interrupted_window(site, data, initial):
    rate['seed_window'](site, 18)
    assert request(site, data, initial, STATUS)['checked'] == 0
    before = rows(site, data)
    result, throttled = request(site, data, initial, f'[{SIMULATE},$queue->throttled()]')
    partial = request(site, data, initial, STATUS)
    stored = rows(site, data)
    check(result and throttled and partial['checked'] == partial['simulated'] == partial['attempted'] == 2
          and partial['held'] == 20 and window(site, 20, 20, 60)
          and set(stored) == set(before) | {1003,1006,2003,2006}
          and all(row == stored[i] for i,row in before.items() if i not in (0,3,6)),
          'Only the first two chosen positions use the two remaining slots and the other 20 stay untouched')
    site.now += 59
    check(request(site, data, partial, SIMULATE) is False
          and rows(site, data) == stored and window(site, 20, 20, 1),
          'A full minute keeps even a fresh group request from advancing any reader')
    site.now += 1
    check(request(site, data, initial, SIMULATE) is False
          and rows(site, data) == stored and window(site, 0, 20, 0),
          'An old form cannot start the remainder when the allowance reopens')

    # Final COMMIT succeeds but PHP never sees its reply. A new request must
    # discover all three durable results and skip the two earlier successes.
    lost = rate['interrupt'](6, committed=True)
    assert request(site, data, partial, f'[{SIMULATE},$lost]', before=lost) == [False, True]
    done = request(site, data, partial, STATUS)
    final = rows(site, data)
    check(done['checked'] == done['attempted'] == done['simulated'] == 5 and done['held'] == 17
          and not done['uncertain'] and window(site, 3, 23, 0)
          and set(final) == set(before) | {base+i for base in (1000,2000) for i in GROUP}
          and all(final[i] == row for i,row in stored.items() if i not in (0,9,11,22)),
          'A lost final commit reply leaves exactly five results and preserves earlier attempts byte for byte')
    check(request(site, data, partial, SIMULATE) is False and request(site, data, done, SIMULATE) is False
          and request(site, data, done, STATUS, [1,2])['checked'] == 0 and rows(site, data) == final
          and window(site, 3, 23, 0),
          'Neither a replay nor a new selection of the same completed group substitutes the next waiting reader')


def interrupted_result(site, data):
    initial = rate['call'](site, data, 'status')
    # End the PHP process after the second intent, during the second result transaction.
    stop = r"""
        add_filter('query',static function ($sql) {
            static $n=0;
            if (trim($sql)==='COMMIT' && ++$n===4) exit(json_encode('interrupted'));
            return $sql;
        });
    """
    assert request(site, data, initial, SIMULATE, before=stop) == 'interrupted'
    paused = request(site, data, initial, STATUS)
    evidence = rows(site, data)
    check(paused['checked'] == paused['simulated'] == paused['uncertain'] == 1 and paused['attempted'] == 2
          and paused['held'] == 20 and evidence[3]['state'] == 'simulated' and evidence[6]['state'] == 'uncertain'
          and set(evidence) == set(range(23)) | {1003,1006,2003} and window(site, 5, 25, 0),
          'Process exit before the second result leaves one uncertain reader and charges only the two intents')
    check(request(site, data, initial, SIMULATE) is False and request(site, data, paused, SIMULATE) is False
          and request(site, data, paused, SIMULATE, [1,2]) is False
          and rows(site, data) == evidence and window(site, 5, 25, 0),
          'An unresolved intent prevents resuming the group or starting another one on the same mailing')
    closed = rate['close'](site, data, paused)
    after = rows(site, data)
    check(closed['closed'] == 1 and not closed['uncertain'] and after[2006]['state'] == 'closed'
          and set(after) == set(evidence) | {2006}
          and all(after[i] == row for i,row in evidence.items() if i not in (0,6))
          and request(site, data, closed, SIMULATE) is False and rows(site, data) == after
          and window(site, 5, 25, 0),
          'Closing the interruption keeps both original intents and never retries or refunds either reader')


def exercise(site):
    data = rate['prepared'](site)
    other = rate['another'](site, data['lists'])
    site.now = run(site, 'echo json_encode(time());') + 600
    initial = rate['call'](site, data, 'status')
    guards(site, data, other, initial)
    options = messages['option_proof'](site, exclude_budget=True)
    interrupted_window(site, data, initial)
    interrupted_result(site, other)
    check(not worker['events'](site) and messages['option_proof'](site, exclude_budget=True) == options,
          'Group checks create no scheduled job, separate recipient option or real delivery result')

    # Verify the out-of-order insertion of new events before and between existing pairs.
    mixed = [22,8,1]
    previous = rows(site, data)
    current = rate['call'](site, data, 'status')
    assert request(site, data, current, STATUS, mixed)['checked'] == 1
    assert request(site, data, current, SIMULATE, mixed) is True
    latest = request(site, data, current, STATUS, mixed)
    saved = rows(site, data)
    check(latest['checked'] == 3 and latest['simulated'] == latest['attempted'] == 7
          and latest['held'] == 15 and set(saved) == set(previous) | {1001,1008,2001,2008}
          and all(saved[i] == row for i,row in previous.items() if i not in (0,1,8))
          and window(site, 7, 27, 0),
          'Overlapping groups can check earlier positions while the shared reader keeps its original result')

    # Withdraw an unselected person just after the first reader has a durable result.
    # The approval covers all 22 people, even when this group only contains two.
    late = r"""
        $changed=false;
        add_filter('query',static function ($sql) use ($s,&$changed) {
            static $n=0;
            if (trim($sql)==='START TRANSACTION' && ++$n===3) {
                $changed=$s->suppress('20000000-0000-4000-8000-000000000010')===true;
            }
            return $sql;
        });
    """
    assert request(site, data, latest, f'[{SIMULATE},$changed]', [2,4], before=late) == [False,True]
    stopped = rate['call'](site, data, 'status')
    after = rows(site, data)
    check(stopped['simulated'] == stopped['attempted'] == 8 and stopped['held'] == 14
          and set(after) == set(saved) | {1002,2002}
          and all(after[i] == row for i,row in saved.items() if i not in (0,2))
          and request(site, data, stopped, SIMULATE, [2,4]) is False and rows(site, data) == after
          and window(site, 8, 28, 0),
          'A withdrawal outside the group between readers prevents the second intent and preserves the first result')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) != 2 or os.getenv('YT_NEWS_DISPOSABLE') != 'yes':
        raise SystemExit('YT_NEWS_DISPOSABLE=yes python3 tests/editor/newsletter-group-faults.py CANDIDATE.zip')
    with OptInSite(plugin=sys.argv[1]) as site:
        exercise(site)
