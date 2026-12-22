"""Run anonymous newsletter simulations against two offline WordPress transport fixtures."""
import os
from pathlib import Path
from runpy import run_path
import sys

from audience import run
from opt_in_site import OptInSite, trial
from rehearsal import args
from roundtrip import check

HERE = Path(__file__).resolve().parent
worker = run_path(str(HERE / 'newsletter-worker.py'))
approval = worker['approval']
dedicated = run_path(str(HERE / 'newsletter-approval-smtp.py'))
wpms = run_path(str(HERE / 'wp-mail-smtp-trial.py'))

# The two transport fixtures replace the plain PHP mail recorder. Count WordPress
# handoffs independently without registering extra callbacks on the mail hooks.
AUDIT = r"""
    register_shutdown_function(static function () {
        $used=[];
        foreach (['wp_mail','pre_wp_mail','phpmailer_init','wp_mail_smtp_mailcatcher_smtp_send_before'] as $hook) {
            if (did_filter($hook) || did_action($hook)) { $used[]=$hook; }
        }
        file_put_contents(H_ROOT.'/approval-trial.json',json_encode($used,JSON_THROW_ON_ERROR));
    });
"""


class RouteSite(OptInSite):
    """Keep the worker clock, actual Cron recurrence, anonymous user and full queue checks."""
    route = None

    def request(self, *params, early='', **kwargs):
        if self.route is None or worker['CORE'] not in early:
            return super().request(*params, early=early, **kwargs)
        early = early.replace(worker['CORE'], self.route + AUDIT)
        log = self.work / 'approval-trial.json'
        log.unlink(missing_ok=True)
        reply = super().request(*params, early=early, **kwargs)
        assert log.read_text() == '[]', 'Unexpected WordPress mail call'
        assert not wpms['captures'](self) and not (self.work / 'attempts').exists()
        return reply


def prepare(site, data, expected):
    site.now = run(site, 'echo json_encode(time());') + 600
    approval['initialize'](site, data)
    page = approval['page'](site, data)
    private = (*approval['private'](data), *dedicated['PRIVATE'], 'offline-user', 'offline-password')
    assert all(value in page.body for value in expected)
    assert all(value not in page.body + str(page.headers) for value in private)
    fields = approval['form'](site, data)
    assert approval['posted_to_review'](approval['post'](site, fields), data)
    data['digest'] = fields['digest']
    assert worker['call'](site, data, 'initialize') and worker['call'](site, data, 'prepare')
    assert worker['call'](site, data, 'status')['held'] == 1
    return worker['rows'](site, data), approval['approvals'](site), worker['usage'](site)


def blocked(site, data, token, original, early=''):
    site.now += 60
    worker['tick'](site, token, early=early)
    state = worker['view'](site, data)
    return (state['state'] == 'paused' and state['reason'] == 'blocked' and not worker['events'](site)
            and (worker['rows'](site, data), approval['approvals'](site), worker['usage'](site)) == original)


def complete(site, data, original):
    token = worker['start'](site, data)
    site.now += 60
    worker['tick'](site, token)
    final = worker['call'](site, data, 'status')
    return (final['simulated'] == final['attempted'] == 1 and final['held'] == final['uncertain'] == 0
            and worker['view'](site, data)['state'] == 'idle' and not worker['events'](site)
            and approval['approvals'](site) == original[1] and worker['usage'](site)['hour'] == original[2]['hour'] + 1)


def readiness(site, data, expected):
    h = run_path(str(HERE / 'newsletter-readiness.py'))
    original = h['state'](site)
    fields = h['screen'](site, data).forms[h['FORM']]
    location = h['request'](site, data, fields)
    report = h['screen'](site, data, location)
    return h['result'](report, expected, delivery='pass' if expected == 'passed' else 'changed') and original == h['state'](site)


def plugin(site, archive):
    data = approval['setup'](site)
    site.now = None
    wpms['load'](site, archive)
    reviewed = wpms['FIXTURE'].removeprefix('<?php')
    site.route = reviewed
    original = prepare(site, data, (wpms['FROM'], wpms['NAME'], approval['PROFILE']['reply']))
    token = worker['start'](site, data)
    site.route = reviewed.replace("'WPMS_MAIL_FROM', 'garden@example.org'", "'WPMS_MAIL_FROM', 'changed@example.org'")
    assert site.route != reviewed
    check(blocked(site, data, token, original),
          'A different WP Mail SMTP forced sender at Cron time pauses the queue without consuming an attempt')
    check(readiness(site, data, 'attention'), 'Readiness flags the changed WP Mail SMTP sender without a mail handoff')
    site.route = reviewed
    check(complete(site, data, original),
          'With the reviewed WP Mail SMTP sender restored, anonymous Cron simulates one reader without handing off mail')
    check(readiness(site, data, 'passed'), 'The restored WP Mail SMTP sender passes the complete local check')


def relay(site):
    data = approval['setup'](site)
    site.now = None
    dedicated['settings'](site, dedicated['smtp']['PASSWORD'])
    site.route = dedicated['EARLY']
    data['campaign'] = run(site, args(data['draft']) + r"""
        $artifact=$c->review($args[0])['artifact'];
        $id=wp_generate_uuid4();
        if ($c->prepare($id,$artifact->draft,$artifact->revision,$artifact->digest,'smtp')!==true)
            throw new RuntimeException('dedicated mailing');
        echo json_encode($id);
    """)
    data['selection'] = approval['save'](site, data['campaign'], data['lists'])
    original = prepare(site, data, ('Dedicated SMTP', dedicated['HOST'] + ':587'))
    token = worker['start'](site, data)
    # Copy only the encrypted fixture option so we can restore the exact reviewed account.
    assert run(site, r"""echo json_encode(add_option('fixture_delivery',get_option('yt_news_delivery_v1'),'',false));""")
    dedicated['settings'](site, dedicated['NEW_PASSWORD'])
    check(blocked(site, data, token, original),
          'Changing the dedicated SMTP password before Cron pauses the queue without using the relay or an attempt')
    check(readiness(site, data, 'attention'), 'Readiness flags a changed SMTP login without contacting the relay')
    assert run(site, r"""echo json_encode(update_option('yt_news_delivery_v1',get_option('fixture_delivery')));""")
    token = worker['start'](site, data)
    denied = trial['DENY'].replace('CAP', 'yt_news_manage_transport_secrets')
    check(blocked(site, data, token, original, denied),
          'Anonymous Cron pauses when the authorizing operator loses permission to manage the dedicated SMTP login')
    check(complete(site, data, original),
          'With the reviewed dedicated SMTP profile and operator restored, Cron finishes without DNS, sockets or mail')
    check(readiness(site, data, 'passed'), 'The reviewed dedicated SMTP route passes without a socket or mail handoff')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) != 3 or os.getenv('YT_NEWS_DISPOSABLE') != 'yes':
        raise SystemExit('python3 tests/editor/newsletter-worker-routes.py CANDIDATE.zip WP_MAIL_SMTP.zip')
    with RouteSite(plugin=sys.argv[1]) as site:
        plugin(site, Path(sys.argv[2]))
    with RouteSite(plugin=sys.argv[1]) as site:
        relay(site)
