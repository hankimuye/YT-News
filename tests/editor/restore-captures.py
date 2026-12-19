"""Verify that backup holds cover both private attachments and queued confirmations."""
from pathlib import Path
from runpy import run_path
import sys
from tempfile import TemporaryDirectory

from audience import run, submit
from campaigns import raw
from rehearsal import args, forms, journal, prepare
from roundtrip import check
from worker import WorkerSite, report, settings, tick

notice = run_path(str(Path(__file__).with_name('confirmation-notice.py')))
flow = notice['flow']
capture = run_path(str(Path(__file__).with_name('test-capture.py')))
queue = run_path(str(Path(__file__).with_name('confirmation-queue.py')))


def change(site, hold):
    return run(site, args(hold) + r"""
        $status=\YTNews\RestoreGuard::status($wpdb);
        $ok=\YTNews\RestoreGuard::change($args[0],$status['revision']);
        echo json_encode($ok && \YTNews\RestoreGuard::status($wpdb)['state']===($args[0]?'held':'open'));
    """)


def denied(site, form, label):
    result = submit(site, form)
    output = result.body + str(result.headers)
    check(result.status == 503 and 'content-disposition' not in result.headers
          and 'MIME-Version:' not in output and '@example.invalid' not in output
          and ('token' not in form or form['token'] not in output), label)


def main():
    if not __debug__ or len(sys.argv) != 2:
        raise SystemExit('python3 tests/editor/restore-captures.py CANDIDATE.zip')
    config = WorkerSite(plugin=sys.argv[1], theme='59')
    with TemporaryDirectory(dir=config.work.parent) as scratch, notice['privacy']['rooted'](config, scratch) as site:
        cid = prepare(site)['cases']['first'][0]
        draft = int(raw(site, cid)['draft_id'])
        _, cases = run(site, flow['SEED'])
        site.now = run(site, 'echo json_encode(time()+900);')
        check(submit(site, forms(site, cid)['init']).status == 303
              and submit(site, settings(site, cid)['enable']).status == 303
              and tick(site)['result'] == 'idle', 'Arm an idle scheduler in the disposable installation')

        used = capture['opening'](site, draft)
        unused = capture['opening'](site, draft)
        original, fresh = [flow['issue'](site, cases[name]).forms[flow['FORM']] for name in ('old', 'fresh')]
        check(submit(site, used).status == submit(site, original).status == 200
              and len(queue['evidence'](site)['times']) == 2, 'Record one receipt of each attachment type')

        withdrawn, active, new = (cases[key] for key in ('withdraw', 'manual', 'scope'))
        stale, token = notice['queued'](site, withdrawn)
        live, _ = notice['queued'](site, active)
        issue = notice['request'](site, new)
        unsubscribe = run(site, args(*withdrawn) + r"""
            echo json_encode($local->issue_unsubscribe(...$args)['unsubscribe_token']);
        """)
        before = queue['evidence'](site)
        check(change(site, True) and not report(site)['enabled']
              and before['notices'] == [[int(f['intent']), 'queued'] for f in (stale, live)],
              'Place the hold while two confirmations are eligible and waiting')

        denied(site, used, 'A previous newsletter receipt cannot reopen a download during the hold')
        denied(site, original, 'A previous confirmation receipt cannot reopen a download during the hold')
        denied(site, unused, 'A signed but unused newsletter form cannot start a download')
        denied(site, fresh, 'A signed but unused confirmation form cannot start a download')
        snapshot = notice['snapshot'](site)
        reply = notice['page'](site, new, issue)
        check(flow['VISITOR'] + '#' not in reply.body and notice['snapshot'](site) == snapshot
              and not notice['events'](site, new), 'A queued request cannot issue a link or reserve admission')
        notice['page'](site, active, live)
        check(queue['manual'](site, int(live['intent'])) == 'notice_unavailable'
              and queue['evidence'](site) == before, 'Both the pre-hold form and the manual service stay blocked')
        tick(site)
        check(queue['evidence'](site) == before and not journal(site),
              'A late callback preserves both requests, the original receipts and the campaign journal')

        reply = site.request('post', uri='/wp-admin/admin-post.php?action=yt_news_fixture_unsubscribe',
                             uid=0, post=dict(token=unsubscribe, scope='list'))
        after = queue['evidence'](site)
        check(reply.status == 200 and 'role="status"' in reply.body and not flow['review'](site, token)
              and notice['events'](site, withdrawn)[-1]['kind'] == 'withdraw'
              and after['notices'] == before['notices'] and after['receipts'] == before['receipts'],
              'A visitor can withdraw during the hold without spending a test slot')
        check(queue['manual'](site, int(stale['intent'])) == 'notice_unavailable'
              and queue['evidence'](site) == after, 'A cost-free skip must also wait for release')
        check(change(site, False) and not tick(site)['enabled'] and queue['evidence'](site) == after,
              'A release alone cannot restart a queued confirmation')
        check(submit(site, settings(site, cid)['enable']).status == 303, 'Opt in again after reviewing the hold')
        result = tick(site)
        final = queue['evidence'](site)
        check(result['confirmations'] == result['skipped'] == 1
              and final['notices'] == [[int(stale['intent']), 'skipped'], [int(live['intent']), 'simulated']]
              and final['times'] == before['times'] + [site.now] and final['records'] == after['records'],
              'Only the still-eligible notice uses a slot, preserving withdrawal and consent history')
        tick(site)
        check(queue['evidence'](site) == final and not journal(site), 'Repeated callbacks spend no additional slots')


if __name__ == '__main__':
    main()
