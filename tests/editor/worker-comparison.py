"""Compare two isolated installations with the same 21 single-recipient queues."""
import json
from pathlib import Path
from runpy import run_path
import sys

from audience import VERSION
from fairness import totals
from rehearsal import journal
from roundtrip import check
from worker import WorkerSite

window = run_path(str(Path(__file__).with_name('queue-window.py')))


def measure(archive, version):
    with WorkerSite(plugin=archive, theme='59') as site:
        check(site.request('admin', after=VERSION).body == version, 'Installed '+version)
        ids, _ = window['seed'](site)
        queries = []
        for expected in (20, 1):
            result = window['measured'](site)
            header = json.loads((site.work/'headers.json').read_text())['headers']['x-checks'][0]
            _, count, _ = json.loads(header.split(': ', 1)[1])
            check(count > 0 and result['result'] == 'processed' and totals(result) == (expected,)*3,
                  version+' processes exactly '+str(expected)+' campaigns, positions and attempts')
            queries.append(count)
        rows = journal(site)
        ticks = [(r['campaign_id'], int(r['generation']), int(r['units']), json.loads(r['payload'])['mask'])
                 for r in rows if r['action'] == 'tick']
        check(len(rows) == 2*len(ids) and ticks == [(cid, 2, 1, '1') for cid in ids],
              version+' records one attempt per campaign without additional events')
        return queries, ticks


def main():
    if not __debug__ or len(sys.argv) != 3:
        raise SystemExit('python3 tests/editor/worker-comparison.py CANDIDATE.zip ALPHA58.zip')
    prior, before = measure(sys.argv[2], '0.1.0-alpha.58')
    current, after = measure(sys.argv[1], '0.1.0-alpha.107')
    check(before == after, 'Same campaigns, generations, charges and eligibility decisions')
    check(current[0] < prior[0] and current[1] <= prior[1],
          'Fewer queries in the full window and no increase in the second window')


if __name__ == '__main__':
    main()
