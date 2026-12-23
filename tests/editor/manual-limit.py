"""An old manual button can do less work than displayed but never more."""
import json
import sys

from approval import saved as decisions, cron_hooks
from audience import VERSION, run, screen, submit, rows as snapshots
from rehearsal import QUEUE, apply, args, forms, journal, prepare, status
from roundtrip import check, replace_existing
from worker import WorkerSite


def verify_batch(site, form, size):
    before = journal(site)
    response = submit(site, form)
    after = journal(site)
    rows = [r for r in after if r['request_id'] == form['request_id']]
    check(response.status == 303 and len(after) == len(before) + 1 and len(rows) == 1
          and rows[0]['campaign_id'] == form['campaign'] and rows[0]['action'] == 'run'
          and json.loads(rows[0]['payload'])['mask'] == '1' * size and int(rows[0]['units']) == size,
          f"Button offering {form['limit']} checks committed exactly {size} eligible positions")
    check(submit(site, form).status == 303 and journal(site) == after,
          'Resubmitting the same signed request adds no second batch')


def main():
    assert __debug__ and len(sys.argv) == 3, 'manual-limit.py CANDIDATE.zip ALPHA54.zip'
    with WorkerSite(plugin=sys.argv[2]) as site:
        data = prepare(site)
        small, bulk, pair = (data['cases'][k][0] for k in ('first', 'bulk', 'overlap'))
        site.now = run(site, 'echo json_encode(time()+90);')
        check(site.request('admin', after=VERSION).body == '0.1.0-alpha.54'
              and submit(site, forms(site, small)['init']).status == 303, 'Initialize the alpha.54 queue')
        check(apply(site, small, 'stage', 0) == apply(site, pair, 'stage', 0) == apply(site, bulk, 'drill', 0) == 'ok'
              and apply(site, small, 'run', 1) == 'ok', 'Use one shared slot and leave two competing campaigns')
        legacy = forms(site, bulk)['run']
        prior = journal(site)
        frozen = (decisions(site), snapshots(site), cron_hooks(site))
        check('limit' not in legacy and 'up to 19' in screen(site, bulk).body, 'Capture the former 19-place button')
        replace_existing(site, sys.argv[1])
        check(site.request('admin', after=VERSION).body == '0.1.0-alpha.116'
              and journal(site) == prior, 'Upgrade preserves the journal')
        check(submit(site, legacy).status == submit(site, dict(legacy, limit='19')).status == 403,
              'Pre-upgrade run forms must be refreshed, even if a limit is added')
        nineteen = forms(site, bulk)['run']
        two = forms(site, pair)['run']
        check(nineteen['limit'] == '19' and two['limit'] == '2' and 'up to 19' in screen(site, bulk).body,
              'The signed fields match current capacity and the smaller audience')
        for raw in ('20', '1', '0', '-1', '21', '019', '19.0', '19 ', '', ['19']):
            check(submit(site, dict(nineteen, limit=raw)).status == 403, 'Reject altered batch limit ' + repr(raw))
        missing = {k: v for k, v in nineteen.items() if k != 'limit'}
        check(submit(site, missing).status == 403 and submit(site, dict(forms(site, pair)['pause'], limit='1')).status == 403,
              'Reject missing limit and limits on unrelated actions')
        check(run(site, QUEUE + args(bulk) + r"""
            foreach ([0, -1, 21] as $limit) {
                if ($queue->apply($args[0],'run',1,wp_generate_uuid4(),$limit)!=='blocked') {
                    throw new RuntimeException('invalid service limit');
                }
            }
            echo json_encode(true);
        """) and journal(site) == prior, 'Service rejects out-of-range limits before writing anything')
        site.now += 61
        check(status(site, bulk)['capacity'] == 20 and forms(site, bulk)['run']['limit'] == '20',
              'A fresh page offers 20 after the original minute expires')
        verify_batch(site, nineteen, 19)
        one = forms(site, bulk)['run']
        check(one['limit'] == '1' and 'up to 1)' in screen(site, bulk).body,
              'With one remaining slot the label and signed limit both say one')
        verify_batch(site, two, 1)
        blocked = journal(site)
        check(submit(site, one).status == 409 and 'run' not in forms(site, bulk) and journal(site) == blocked,
              'No grant survives an exhausted budget')
        site.now += 301
        state = status(site, bulk)
        check(state['due_count'] == 11 and state['capacity'] == 20 and state['retry'] == 8,
              'Eight retries have become due alongside three pending recipients')
        verify_batch(site, one, 1)
        state = status(site, bulk)
        check(state['pending'] == 3 and state['attempts'] == 20 and state['retry'] == 7,
              'Only one retry was processed despite the additional time and capacity')
        check((decisions(site), snapshots(site), cron_hooks(site)) == frozen and run(site, r"""
            echo json_encode(get_option(\YTNews\Foundation::STATE)['dispatch_inhibited']===true);
        """), 'Approval, snapshot, scheduler and dispatch protection are unchanged')


if __name__ == '__main__':
    main()
