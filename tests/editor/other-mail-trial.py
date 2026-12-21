"""One real WordPress request path using independently packaged plugins, local recorders only."""
from hashlib import sha256
import json
from pathlib import Path
from runpy import run_path
import sys
import zipfile

from audience import Document
from harness import Site
from roundtrip import check, param

HERE = Path(__file__).resolve().parent
native = run_path(str(HERE / 'wordpress-trial.py'))
wpms = run_path(str(HERE / 'wp-mail-smtp-trial.py'))
PAGE, FORM, CONFIRM = (wpms[name] for name in ('PAGE', 'FORM', 'CONFIRM'))
IDENTITY = {'from':wpms['FROM'], 'sender':wpms['NAME'], 'mailbox':wpms['TO']}
OTHER = (HERE / 'other-mail-fixture.php').read_text()
LOGGER = ('wp-mail-logging.1.17.1', 'wp-mail-logging/wp-mail-logging.php',
          '051115048717cc37d682dd45526ad3552eb95937098930ce440b109228863311')
CONFIGURATORS = [
    ('simple-smtp-mailer.1.1.0', 'simple-smtp-mailer/simple-smtp-mailer.php',
     '78b40884fb0872eb06cc6e9be6c5023bbdc08afb2749e10ab774dbc5740bcb28'),
    ('simple-smtp.1.3.4.1', 'simple-smtp/wp-simple-smtp.php',
     'bc7695648c201955ac1dc05586fe454ad1109af22054ffce4f0f7b7194fd6a2f'),
]
PREEMPT = ('smtp-mailer.1.1.27', 'smtp-mailer/main.php',
           'c9c096327c76abb755c96c2940282c96407554e3bb27a8ed476eb0a0fecaf3c5')


def activate(site, directory, plugin, early):
    name, file, digest = plugin
    archive = directory / (name + '.zip')
    assert sha256(archive.read_bytes()).hexdigest() == digest, 'Check official WordPress.org archive ' + name
    with zipfile.ZipFile(archive) as source:
        assert all(path.startswith(file.split('/')[0] + '/') and '..' not in path.split('/')
                   and chr(92) not in path for path in source.namelist())
        source.extractall(site.work / 'wp-content/plugins')
    reply = site.request(early=early, after=f"echo json_encode(activate_plugin('{file}'));")
    assert reply.status == 200 and reply.json is None


def logs(site, early):
    reply = site.request(early=early, after="""
        $rows = $wpdb->get_results("SELECT receiver,subject FROM {$wpdb->prefix}wpml_mails ORDER BY mail_id", ARRAY_A);
        if ($wpdb->last_error) { exit(123); }
        echo json_encode($rows);
    """)
    assert reply.status == 200
    return reply.json


def settings(site, early):
    reply = site.request('admin', PAGE, early=early, after=r'\YTNews\VisitorContact::settings();')
    assert reply.status == 200 and all(token not in reply.body for token in ('offline-user','offline-password'))
    return Document(reply.body).forms, reply.body


def post(site, early, fields):
    reply = site.request('post', early=early, post=fields)
    assert all(value not in str(reply.headers) for value in IDENTITY.values())
    assert all(value not in reply.body for value in ('offline-user','offline-password'))
    if reply.status == 200:
        assert all(value in reply.body for value in IDENTITY.values())
        if early == OTHER:
            assert 'smtp.example.org' in reply.body and '587' in reply.body
        return Document(reply.body).forms[CONFIRM]
    assert reply.status in (403,303)
    return 'denied' if reply.status == 403 else param(reply.location,'delivery_result')


def captures(site, early):
    if early == wpms['FIXTURE']:
        return wpms['captures'](site)
    if early == native['FIXTURE']:
        return json.loads((site.work / 'trial.json').read_text())
    path = site.work / 'other-mail.jsonl'
    return [json.loads(row) for row in path.read_text().splitlines()] if path.exists() else []


def inspect_other(call, approval):
    parser = wpms['BytesParser'](policy=wpms['policy'].default.clone(raise_on_defect=True))
    msg = parser.parsebytes(call['wire'].encode())
    check(call['from'] == IDENTITY['from'] and call['to'] == [IDENTITY['mailbox']]
          and msg.get_all('To') == call['to'] and not any(k in msg for k in ('Cc','Bcc','Resent-To'))
          and msg.get_all('Reply-To') == [IDENTITY['from']] and msg.get_all('X-YT-News-Test') == ['single-recipient']
          and msg.get_all('Message-ID') == ['<' + approval['request'] + '@example.org>'],
          'The real plugin hands only the approved recipient to its configured SMTP transport')
    parts = list(msg.iter_parts())
    check(msg.get_content_type() == 'multipart/alternative'
          and [part.get_content_type() for part in parts] == ['text/plain','text/html']
          and all('One-time test email.' in part.get_content() and not part.is_attachment() for part in parts),
          'Both alternatives survive the mail plugin and logger together')


def exercise(site, directory, label, early, plugin=None):
    if early == wpms['FIXTURE']:
        wpms['load'](site, directory / 'wp-mail-smtp.4.11.0.zip')
    activate(site, directory, LOGGER, early)
    if plugin:
        activate(site, directory, plugin, early)
    forms, _ = settings(site, early)
    assert FORM in forms, label
    draft = forms[FORM] | IDENTITY
    approval = post(site, early, draft)
    check(approval['step'] == 'confirm' and not captures(site, early) and logs(site, early) == [],
          label + ' with WP Mail Logging creates no email or log entry at review')
    if plugin == CONFIGURATORS[0]:
        path = site.work / 'changed-host'
        path.touch()
        try:
            check(post(site, early, approval) != 'test_accepted' and not captures(site, early)
                  and logs(site, early) == [], 'A changed SMTP host invalidates approval before wp_mail')
        finally:
            path.unlink()
        check(post(site, early, approval) == 'test_trial_blocked' and not captures(site, early)
              and not logs(site, early), 'Restoring the original server cannot replay a refused attempt')
        approval = post(site, early, settings(site, early)[0][FORM] | IDENTITY)
    if plugin == CONFIGURATORS[1]:
        disabled = early + "\ndefine('SMTP_DISABLE', true);"
        check(FORM not in settings(site, disabled)[0] and post(site, disabled, approval) != 'test_accepted'
              and not captures(site, early) and not logs(site, early),
              'The Simple SMTP disable switch blocks the form and existing approval')
    result = post(site, early, approval)
    calls, rows = captures(site, early), logs(site, early)
    check(result == 'test_accepted' and len(calls) == 1 and len(rows) == 1 and rows[0]['receiver'] == IDENTITY['mailbox']
          and rows[0]['subject'].startswith('[YT News test]'), label + ' hands off one test while WP Mail Logging logs it once')
    if plugin:
        inspect_other(calls[0], approval)
    else:
        (wpms if early == wpms['FIXTURE'] else native)['inspect'](calls[0], approval)
    replay = post(site, early, approval)
    check(replay == result and logs(site, early) == rows
          and captures(site, early) == ([] if early == native['FIXTURE'] else calls),
          label + ' replay leaves both the mail transport and WP Mail Logging alone')


def preempt(site, directory):
    early = native['FIXTURE']
    draft = settings(site, early)[0][FORM] | IDENTITY
    approval = post(site, early, draft)
    activate(site, directory, PREEMPT, early)
    forms, message = settings(site, early)
    check(FORM not in forms and 'pre_wp_mail' in message and 'yt-news-wordpress-preview' in forms,
          'SMTP Mailer 1.1.27 takes over before PHPMailer, so only the preview remains available')
    check(post(site, early, approval) != 'test_accepted' and not captures(site, early),
          'A new preempting plugin cannot inherit approval from standard WordPress mail')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) != 3:
        raise SystemExit('other-mail-trial.py CANDIDATE.zip PLUGIN_ZIP_DIRECTORY')
    directory = Path(sys.argv[2])
    for plugin in CONFIGURATORS:
        with Site(plugin=sys.argv[1]) as site:
            exercise(site, directory, plugin[0], OTHER, plugin)
    for label, early in [('WordPress mail',native['FIXTURE']),('WP Mail SMTP 4.11.0',wpms['FIXTURE'])]:
        with Site(plugin=sys.argv[1]) as site:
            exercise(site, directory, label, early)
    with Site(plugin=sys.argv[1]) as site:
        preempt(site, directory)
