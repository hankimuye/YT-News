"""WordPress mail hook compatibility with native mail and sockets disabled."""
from pathlib import Path
from runpy import run_path
import sys

HERE = Path(__file__).resolve().parent
trial = run_path(str(HERE / 'wordpress-trial.py'))
check, run = trial['check'], trial['run']
FORM, PREVIEW = trial['FORM'], trial['PREVIEW']
CALLBACKS = HERE / 'mail-hooks-fixture.php'
DRAFT = {'sender':'Garden Team', 'from':'garden@example.org', 'mailbox':'reader@example.net'}


def exercise(site):
    site.now = run(site, 'echo json_encode(time());')
    events = site.work / 'hook-events'
    (site.work / CALLBACKS.name).write_bytes(CALLBACKS.read_bytes())

    def trace():
        result = events.read_text().splitlines() if events.exists() else []
        events.unlink(missing_ok=True)
        return result

    def hooks(case):
        # The source of all callbacks stays identical between review and dispatch.
        return "define('HOOK_CASE','" + case + "');require H_ROOT . '/mail-hooks-fixture.php';"

    def review(case):
        forms = trial['forms'](site, hooks(case))
        assert not trace() and PREVIEW in forms and FORM in forms, case
        pending, calls, page = trial['post'](site, forms[FORM] | DRAFT, early=hooks(case))
        visible = ' '.join(trial['Document'](page.body).text)
        steps = trace()
        assert isinstance(pending, dict) and pending['step'] == 'confirm' and not calls, case
        assert 'prepare' in steps and not set(steps).intersection(
            ('wp_mail', 'dispatch', 'wp_mail_succeeded', 'wp_mail_failed')), case
        assert all(value not in page.body for value in ('hook-user', 'hook-password'))
        if case == 'forced':
            html = trial['review_html'](trial['Document'](page.body))
            check('Fixed Sender' in html.text and html.text.count('fixed@example.org') == 2
                  and DRAFT['from'] not in ''.join(html.text),
                  'The HTML footer uses the corrected sender returned by the WordPress mail plugin')
        if case.startswith('smtp-'):
            assert 'smtp.example.org' in visible
        return pending, visible

    def send(case, approval, result='normal'):
        code, calls, reply = trial['post'](site, approval, case=result, early=hooks(case))
        assert 'hook-user' not in reply.body and 'hook-password' not in reply.body
        return code, calls, trace()

    blocked = trial['forms'](site, hooks('preempt'))
    check(FORM not in blocked and PREVIEW in blocked and not trace(),
          'An unknown preempting transport leaves only preview and is never called')
    accepted, visible = review('forced')
    check('fixed@example.org' in visible and 'Fixed Sender' in visible and DRAFT['mailbox'] in visible,
          'Review shows forced identity without running wp_mail or delivering a message')
    code, calls, steps = send('forced', accepted)
    check(code == 'test_accepted' and len(calls) == 1 and steps.count('wp_mail') == 1
          and steps.count('dispatch') == 1 and steps.count('wp_mail_succeeded') == 1
          and 'wp_mail_failed' not in steps and 'wp_mail_content_type' in steps and 'wp_mail_charset' in steps,
          'Non-mutating filters and success logging observe one approved native message')
    trial['inspect'](calls[0], accepted | {'from':'fixed@example.org', 'sender':'Fixed Sender'})
    code, calls, steps = send('forced', accepted)
    check(code == 'test_accepted' and not calls and 'wp_mail' not in steps and 'wp_mail_succeeded' not in steps,
          'Repeated approval cannot trigger a duplicate message or success log')
    approval, _ = review('nested')
    code, calls, steps = send('nested', approval)
    check(code == 'test_accepted' and len(calls) == 1 and steps.count('wp_mail') == 2
          and steps.count('dispatch') == 1, 'A nested notification cannot use the test approval or invalidate its receipt')
    approval, _ = review('observer')
    code, calls, steps = send('observer', approval, 'failure')
    check(code == 'test_uncertain' and len(calls) == 1 and steps.count('wp_mail_failed') == 1
          and 'wp_mail_succeeded' not in steps, 'A failed handoff reaches failure logging only')
    for case in ('redirect','copy','body','remove','sender','bcc','smtp-host','smtp-encryption',
                 'smtp-account','smtp-fallback'):
        site.now += 61
        approval, _ = review(case)
        code, calls, steps = send(case, approval)
        check(code in ('test_trial_blocked','test_uncertain','test_stale') and not calls and 'wp_mail' in steps,
              'A late change cannot reach either transport: ' + case)


if __name__ == '__main__':
    if len(sys.argv) != 2 or not __debug__:
        raise SystemExit('python3 tests/editor/mail-hooks-trial.py CANDIDATE.zip')
    with trial['WorkerSite'](plugin=sys.argv[1]) as fixture:
        exercise(fixture)
