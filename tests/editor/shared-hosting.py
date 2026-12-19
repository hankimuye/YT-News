"""Rehearse on fresh sites whose public root has a restricted parent directory."""
from pathlib import Path
from runpy import run_path
import sys
from tempfile import TemporaryDirectory

from audience import run, submit
from campaigns import raw
from rehearsal import args, forms, journal, prepare, status
from roundtrip import check
from worker import WorkerSite, report, settings, tick

rooted = run_path(str(Path(__file__).with_name('subscriber-capacity.py')))['rooted']
notice = run_path(str(Path(__file__).with_name('confirmation-queue.py')))
opening = run_path(str(Path(__file__).with_name('test-capture.py')))['opening']


class RestrictedSite(WorkerSite):
    def request(self, phase='admin', *args, **kwargs):
        # The harness creates the public root before the first WordPress request.
        if phase == 'install':
            self.work.parent.chmod(self.mode)
        return super().request(phase, *args, **kwargs)


def exercise(site, label):
    cases = prepare(site)['cases']
    manual, scheduled = (cases[k][0] for k in ('first', 'expand'))
    site.now = run(site, 'echo json_encode(time()+900);')
    check(submit(site, forms(site, manual)['init']).status == 303
          and all(submit(site, forms(site, cid)['stage']).status == 303 for cid in (manual, scheduled))
          and not report(site)['enabled'], label + ' initializes two queues with automatic processing off')
    batch = forms(site, manual)['run']
    before = journal(site)
    held = site.request('post', post=batch, early="define('YT_NEWS_RESTORE_HOLD',true);")
    check(held.status == 409 and journal(site) == before, label + ' honors the external restore hold')
    check(submit(site, batch).status == 303 and status(site, manual)['simulated'] == 1,
          label + ' processes a manual batch')
    draft = int(raw(site, manual)['draft_id'])
    mail = submit(site, opening(site, draft))
    check(mail.status == 200 and 'message/rfc822' in str(mail.headers.get('content-type'))
          and 'no-store' in str(mail.headers.get('cache-control')), label + ' allows a private test email download')
    ids = run(site, args('shared', 1) + notice['ISSUE'])
    check(submit(site, settings(site, scheduled)['enable']).status == 303 and report(site)['enabled'],
          label + ' accepts an explicit automatic opt-in')
    result = tick(site)
    evidence = notice['evidence'](site)
    check(result['attempts'] == result['confirmations'] == 1 and status(site, scheduled)['simulated'] == 1
          and evidence['notices'] == notice['expected'](ids, 1), label + ' processes one campaign and one confirmation')
    done = journal(site)
    tick(site, 0)
    check(submit(site, batch).status == 303 and journal(site) == done and notice['evidence'](site) == evidence,
          label + ' ignores duplicate callbacks and manual replays')
    check(submit(site, settings(site, scheduled)['disable']).status == 303 and not report(site)['enabled'],
          label + ' allows the administrator to disable the schedule')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) != 2:
        raise SystemExit('python3 tests/editor/shared-hosting.py CANDIDATE.zip')
    for mode, label in ((0o100, 'Traverse-only parent'), (0o500, 'Read-only parent')):
        config = RestrictedSite(plugin=sys.argv[1])
        config.mode = mode
        with TemporaryDirectory(dir=config.work.parent) as tmp:
            parent = Path(tmp)
            original = parent.stat().st_mode & 0o777
            with rooted(config, tmp) as site:
                try:
                    exercise(site, label)
                finally:
                    parent.chmod(original)
                check(list(parent.iterdir()) == [site.work],
                      label + ' requires no files or directories above the public root')
