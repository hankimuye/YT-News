"""Exercise one shared allowance using disposable WordPress and local mail recorders."""
import os
from pathlib import Path
from runpy import run_path
import sys
import time

from approval import cron_hooks
from audience import Document, SERVICE, run
from opt_in_site import CORE, OptInSite, post, review, seed, trial
from roundtrip import check, param

HERE = Path(__file__).resolve().parent
sample = run_path(str(HERE / 'newsletter-attempts-upgrade.py'))
downloads = run_path(str(HERE / 'review-download.py'))
consent = run_path(str(HERE / 'opt-in.py'))
events = consent['events']


def usage(site):
    result = run(site, r'echo json_encode(\YTNews\DeliveryBudget::status($wpdb));')
    return result['minute'], result['hour'], result['wait']


def mixed(site):
    data, _ = sample['selection'](site)
    sample['simulation']['prepare'](site, data)
    site.now = run(site, 'echo json_encode(time());')
    report = sample['call'](site, data, 'status')
    pending = seed(site, 'new-reader@example.org')
    approve = review(site, pending)
    hooks = cron_hooks(site)
    _, download, first = downloads['review'](site)
    forms = trial['forms'](site)
    later = trial['review'](site, forms[trial['FORM']] | trial['IDENTITY'])
    assert downloads['request'](site, forms[trial['PREVIEW']]).status == 200
    assert downloads['request'](site, download).status == 200
    assert trial['post'](site, forms[trial['LOCAL']])[:2] == ('test_wordpress', [])
    check(usage(site) == (0, 0, 0) and downloads['activity'](site)['minute'] == 3,
          'Reviews, both preview downloads and a local capture leave all site delivery slots available')

    before = trial['state'](site)
    invalid_limit = "define('YT_NEWS_ATTEMPTS_PER_HOUR', 0);"
    reply, calls = post(site, approve, CORE + invalid_limit)
    check(param(reply.location, 'optin') == 'delivery_unavailable' and not calls and not events(site, pending)
          and trial['post'](site, first, early=invalid_limit)[:2] == ('test_delivery_unavailable', [])
          and trial['state'](site) == before and usage(site) == (0, 0, 0),
          'An invalid host limit blocks both send paths without creating a receipt or authorization')
    check(trial['post'](site, first, case='reserve')[:2] == ('test_trial_blocked', [])
          and trial['state'](site) == before and usage(site) == (0, 0, 0),
          'A failed test receipt cannot leave a charge or reach the mail recorder')
    lose_dispatch = r"""
        add_filter('query',static fn($sql)=>str_starts_with($sql,'INSERT INTO `'.$GLOBALS['wpdb']->prefix.'yt_news_local_consent`')
            && str_contains($sql,"'dispatch'")?'SELECT 1 WHERE 0=1':$sql);
    """
    reply, calls = post(site, approve, CORE + lose_dispatch)
    check(not calls and param(reply.location, 'optin') == 'blocked'
          and not events(site, pending) and usage(site) == (0, 0, 0),
          'An interrupted confirmation reservation rolls back the proof and the shared delivery slot together')
    result, calls, _ = trial['post'](site, first, case='lost')
    check(result == 'test_uncertain' and len(calls) == 1 and usage(site) == (1, 1, 0),
          'WordPress losing its reply still consumes one delivery slot')
    ok, partial, _ = sample['batch'](site, data, report)
    check(ok and partial['simulated'] == partial['attempted'] == 19 and partial['held'] == 3
          and not partial['uncertain'] and usage(site) == (20, 20, 60),
          'A prior WordPress test leaves room for exactly nineteen of the twenty-two queued readers')
    before = trial['state'](site)
    check(trial['post'](site, first)[:2] == ('test_uncertain', []) and trial['state'](site) == before,
          'Replaying the uncertain test returns its receipt even while the site allowance is full')
    site.now += 59
    reply, calls = post(site, approve)
    result, tests, trial_reply = trial['post'](site, later)
    check(param(reply.location, 'optin') == 'delivery_limit' and not calls and not events(site, pending)
          and result == 'test_delivery_limit' and not tests
          and trial['state'](site) == before and usage(site) == (20, 20, 1),
          'At 59 seconds the queue blocks both a confirmation and a test without creating a proof or receipt')
    zone = CORE + "add_filter('pre_option_timezone_string', static fn()=>'Asia/Kathmandu');"
    retry = time.strftime('%H:%M:%S UTC+05:45', time.gmtime(site.now + 1 + 5 * 3600 + 45 * 60))
    profile = site.request('admin', reply.location, early=zone,
                           after=SERVICE + r'(new \YTNews\SubscriberAdmin($s))->page();')
    settings = site.request('admin', trial_reply.location, early=zone, after=r'\YTNews\VisitorContact::settings();')
    check(all('No email was sent. Try again at' in page.body and retry in page.body for page in (profile, settings)),
          'The subscriber and test notices show the same next opening in the site time zone')

    site.now += 1
    reply, calls = post(site, approve)
    saved = events(site, pending)
    check(param(reply.location, 'optin') == 'accepted' and len(calls) == 1
          and [e['kind'] for e in saved] == ['intent', 'dispatch'] and usage(site) == (1, 21, 0),
          'At exactly 60 seconds the approved confirmation can use one slot')
    repeat, calls = post(site, approve)
    check(param(repeat.location, 'optin') == 'repeated' and not calls
          and events(site, pending) == saved and usage(site) == (1, 21, 0),
          'Repeating a confirmation spends no additional slot')
    result, calls, _ = trial['post'](site, later)
    check(result == 'test_accepted' and len(calls) == 1 and usage(site) == (2, 22, 0),
          'The previously throttled WordPress test can be approved once after the wait')
    ok, complete, _ = sample['batch'](site, data, partial)
    check(ok and complete['simulated'] == 22 and complete['held'] == 0 and usage(site) == (5, 25, 0)
          and cron_hooks(site) == hooks,
          'Only the last three readers resume, without scheduling another request')

    for _ in range(4):
        fields = trial['forms'](site)[trial['LOCAL']]
        assert trial['post'](site, fields)[:2] == ('test_wordpress', [])
    sixth = trial['review'](site, trial['forms'](site)[trial['FORM']] | trial['IDENTITY'])
    check(trial['post'](site, sixth)[:2] == ('test_limit', []) and usage(site) == (5, 25, 0)
          and downloads['activity'](site)['minute'] == 5,
          'The separate five-test limit still applies when the shared allowance has room')


def replacement(site):
    data = consent['setup'](site)
    token = consent['request_link'](site, data).split('#')[1]
    original = events(site, data)
    # The mailbox cooldown is over. A lower host quota still prevents a resend.
    site.now += 901
    fields = review(site, data)
    reply, calls = post(site, fields, CORE + "define('YT_NEWS_ATTEMPTS_PER_HOUR', 1);")
    check(param(reply.location, 'optin') == 'delivery_limit' and not calls
          and events(site, data) == original and usage(site) == (0, 1, 0),
          'Refusing a replacement confirmation does not invalidate an outstanding link')
    code = consent['preview'](site, data, token)
    consent['visitor'](site, token, code)
    grants = [row for row in events(site, data) if row['kind'] == 'grant']
    check(len(grants) == 1 and int(grants[0]['list_id']) == data['list'] and usage(site) == (0, 1, 0),
          'The reader can still confirm the original request without spending a second slot')


def relay(site):
    # This fixture disables native DNS and sockets and replaces both with local stubs.
    smtp = run_path(str(HERE / 'smtp-trial-settings.py'))
    early = smtp['EARLY']
    traces = site.work / 'attempts'
    site.now = run(site, 'echo json_encode(time());')

    def forms():
        page = site.request('admin', trial['PAGE'], early=early, after=r'\YTNews\VisitorContact::settings();')
        return Document(page.body).forms

    def submit(fields):
        return site.request('post', post=fields, early=early)

    profile = forms()[smtp['SETTINGS']] | dict(route='smtp', port='587', host=smtp['HOST'],
                                                username=smtp['USER'], password=smtp['PASSWORD'])
    assert param(submit(profile).location, 'delivery_result') == 'saved'
    page = submit(forms()[smtp['FORM']] | trial['IDENTITY'])
    approval = Document(page.body).forms[smtp['CONFIRM']]
    assert run(site, r"""
        $keys=new \YTNews\SuppressionKeys($wpdb);
        if (!$keys->acquire()) throw new RuntimeException('fixture site lock');
        $session=(string)$wpdb->get_var('SELECT CONNECTION_ID()');
        try {
            if ($wpdb->query('START TRANSACTION')===false) throw new RuntimeException('fixture transaction');
            for ($i=0;$i<20;$i++) {
                if (\YTNews\DeliveryBudget::reserve($wpdb,$session)!==0) throw new RuntimeException('fixture slot');
            }
            echo json_encode($wpdb->query('COMMIT')!==false);
        } finally { $keys->release(); }
    """)
    check(param(submit(approval).location, 'delivery_result') == 'test_delivery_limit'
          and not traces.exists() and not trial['state'](site)[1] and usage(site) == (20, 20, 60),
          'A full site allowance blocks dedicated SMTP before DNS or a connection')
    site.now += 60
    for _ in range(2):
        assert param(submit(approval).location, 'delivery_result') == 'test_trial_blocked'
    check(traces.read_text() == 'lookup connect ' and usage(site) == (1, 21, 0)
          and [entry[3] for entry in trial['state'](site)[1]] == ['test_failed'],
          'An SMTP connection failure counts once and a replay cannot start another lookup')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) != 2 or os.getenv('YT_NEWS_DISPOSABLE') != 'yes':
        raise SystemExit('YT_NEWS_DISPOSABLE=yes python3 tests/editor/delivery-rate.py CANDIDATE.zip')
    for case in (mixed, replacement, relay):
        with OptInSite(plugin=sys.argv[1]) as site:
            case(site)
