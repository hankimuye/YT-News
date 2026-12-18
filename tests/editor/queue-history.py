"""Replay a full 128-event page, then resume and finish across its boundary."""
import re
import sys

from audience import Document, run, submit
from campaigns import screen as campaigns
from fairness import totals
from rehearsal import QUEUE, apply, args, counts, forms, journal, prepare
from roundtrip import check
from worker import WorkerSite, settings, tick


# Only the repetitive history is synthetic. Use the real stage event, ledger
# transitions and digest chain, then return to normal commands from event 128.
HISTORY = r"""
    $id=$args[0];
    $first=$wpdb->get_row($wpdb->prepare(
        'SELECT '.\YTNews\RehearsalBudget::COLUMNS.' FROM %i WHERE campaign_id=%s AND generation=1',
        $table,$id),ARRAY_A);
    $ledger=(new \YTNews\RehearsalLedger($id))->restore($first);
    if(!$ledger||$ledger->binding()['total']!==1)throw new RuntimeException('stage event');
    for($i=2;$i<=127;$i++){
        $event=$ledger->advance($i%2?'resume':'pause',$first['occurred_at'],get_current_user_id(),
            wp_generate_uuid4(),$ledger->binding(),$i%2?'1':'');
        if(!$event||$wpdb->insert($table,$event)!==1)throw new RuntimeException('history event');
    }
    echo json_encode($ledger->generation());
"""


def verify(site, cid, other, generation, state, peer):
    summary, detail, metrics = run(site, QUEUE+args(cid, other)+r"""
        $q=$wpdb->num_queries;$start=hrtime(true);
        $summary=$queue->summaries($args);
        $detail=$queue->status($args[0]);
        echo json_encode([$summary,$detail,[
            round((hrtime(true)-$start)/1e6),$wpdb->num_queries-$q,memory_get_peak_usage(true)
        ]]);
    """)
    print('Summary and detail at', generation, '[ms, queries, peak bytes]', metrics)
    complete = int(state == 'complete')
    check(all(counts(row, state, generation, pending=1-complete, simulated=complete)
              and row['attempts'] == complete for row in (detail, summary[cid]))
          and summary[other]['state'] == peer,
          'List and detail agree at generation '+str(generation))
    page = campaigns(site)
    rows = dict(re.findall(r'<tr\b[^>]*\bid="yt-news-campaign-([^"]+)"[^>]*>(.*?)</tr>', page.body, re.S))
    for name, key, expected in (('Long', cid, state), ('Other', other, peer)):
        text = ' '.join(''.join(Document(rows[key]).text).split())
        check(expected.capitalize()+' · '+str(int(expected != 'complete'))+' remaining' in text,
              name+' campaign row shows '+expected+' at history step '+str(generation))


def main():
    if not __debug__ or len(sys.argv) != 2:
        raise SystemExit('python3 tests/editor/queue-history.py CANDIDATE.zip')
    with WorkerSite(plugin=sys.argv[1], theme='59') as site:
        data = prepare(site)
        # Sorting forces the second campaign onto the next page of the list projection.
        cid, other = sorted(data['cases'][key][0] for key in ('first', 'withdraw'))
        site.now = run(site, 'echo json_encode(time()+90);')
        check(submit(site, forms(site, cid)['init']).status == 303
              and submit(site, settings(site, cid)['enable']).status == 303
              and all(apply(site, key, 'stage', 0) == 'ok' for key in (cid, other)),
              'Enable the worker and stage two one-position campaigns')
        check(run(site, QUEUE+args(cid)+HISTORY) == 127 and apply(site, cid, 'pause', 127) == 'ok',
              'A normal pause fills the final slot on the first page')
        verify(site, cid, other, 128, 'paused', 'ready')
        check(totals(tick(site)) == (1, 1, 1)
              and [r['campaign_id'] for r in journal(site) if r['action'] == 'tick'] == [other],
              'The worker skips the paused campaign and finishes its neighbor')
        check(submit(site, forms(site, cid)['resume']).status == 303,
              'A signed resume creates the first event on page two')
        verify(site, cid, other, 129, 'ready', 'complete')
        check(totals(tick(site)) == (1, 1, 1), 'One remaining position is simulated')
        verify(site, cid, other, 130, 'complete', 'complete')
        events = journal(site)
        check(len(events) == 132 and len({r['request_id'] for r in events}) == len(events)
              and sum(int(r['units']) for r in events) == 2
              and tick(site)['result'] == 'idle' and journal(site) == events,
              'A later pass preserves both histories and the two original charges')


if __name__ == '__main__':
    main()
