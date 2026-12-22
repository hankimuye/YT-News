"""Sample, draft and campaign tests with WP Mail SMTP Lite 4.11.0 and no external connections."""
from hashlib import sha256
import json
from pathlib import Path
import sys
import zipfile

HERE = Path(__file__).resolve().parent
sys.path = [p for p in sys.path if Path(p).resolve() != HERE]
from email import policy
from email.parser import BytesParser
sys.path.insert(0, str(HERE))

from audience import Document
from campaigns import SCREEN, SERVICE, URL
from harness import Site
from roundtrip import check, param

PAGE = '/wp-admin/admin.php?page=yt-news-settings'
FORM = 'yt-news-wordpress-trial'
CONFIRM = 'yt-news-wordpress-confirm'
DOWNLOAD = 'yt-news-review-download'
PLUGIN_SHA = 'e4f9c34dabed372a3d8f1acf9835d9f187889e4a71e2bb73f321b30074cf1f41'
FIXTURE = (HERE / 'wp-mail-smtp-fixture.php').read_text()
BLOCKED = FIXTURE + "\ndefine('WPMS_DO_NOT_SEND', true);"
NATIVE = (HERE / 'wordpress-trial-fixture.php').read_text() + """
add_filter('option_active_plugins', static fn($paths)=>array_diff($paths, ['wp-mail-smtp/wp_mail_smtp.php']));
"""
FROM = 'garden@example.org'
NAME = 'Sample Garden'
TO = 'reader@example.net'


def load(site, archive):
    assert sha256(archive.read_bytes()).hexdigest() == PLUGIN_SHA, 'Expected official WP Mail SMTP Lite 4.11.0'
    with zipfile.ZipFile(archive) as plugin:
        assert all(name.startswith('wp-mail-smtp/') and '..' not in name.split('/') for name in plugin.namelist())
        plugin.extractall(site.work / 'wp-content/plugins')
    reply = site.request(early=FIXTURE, after="""
        $status = activate_plugin('wp-mail-smtp/wp_mail_smtp.php');
        delete_transient('wp_mail_smtp_activation_redirect');
        echo json_encode($status);
    """)
    assert reply.status == 200 and reply.json is None
    status = site.request(early=FIXTURE, after="""
        echo json_encode([WPMS_PLUGIN_VER, wp_mail_smtp()->is_blocked(),
            wp_mail_smtp()->get_connections_manager()->get_mail_connection()->get_mailer_slug(),
            function_exists('mail'),function_exists('stream_socket_client')]);
    """)
    check(status.json == ['4.11.0', False, 'smtp', False, False],
          'WP Mail SMTP 4.11.0 controls WordPress mail with native mail and sockets disabled')


def captures(site):
    path = site.work / 'wpms.jsonl'
    return [json.loads(row) for row in path.read_text().splitlines()] if path.exists() else []


def settings(site, fixture=FIXTURE):
    reply = site.request('admin', PAGE, early=fixture, after=r'\YTNews\VisitorContact::settings();')
    assert reply.status == 200 and 'WP Mail SMTP' in reply.body
    assert 'offline-user' not in reply.body and 'offline-password' not in reply.body
    return Document(reply.body).forms


def reviewed_eml(site, download, approval, fixture, secrets):
    """Verify a reviewed copy before exercising its independent approval on either SMTP route."""
    assert download['action'] == 'yt_news_wordpress_trial' and download['step'] == 'download'
    assert 'approve' not in download and download['_wpnonce'] != approval['_wpnonce']
    reply = site.request('post', post=download, early=fixture)
    headers = str(reply.headers)
    assert reply.status == 200 and 'no-store' in str(reply.headers.get('cache-control'))
    assert 'message/rfc822' in str(reply.headers.get('content-type'))
    assert 'attachment; filename="yt-news-test-preview.eml"' in str(reply.headers.get('content-disposition'))
    assert all(approval[k] not in headers for k in ('sender', 'from', 'mailbox'))
    msg = BytesParser(policy=policy.default.clone(raise_on_defect=True)).parsebytes(reply.body.encode('ascii'))
    assert msg.get_all('To') == [approval['mailbox']] and not any(h in msg for h in ('Cc', 'Bcc'))
    assert len(msg['From'].addresses) == 1 and msg['From'].addresses[0].display_name == approval['sender']
    assert msg['From'].addresses[0].addr_spec == approval['from'] and msg.get_all('Reply-To') == [approval['from']]
    assert msg.get_all('X-YT-News-Test') == ['capture-only'] and str(msg['Message-ID']).endswith('@example.invalid>')
    parts = list(msg.iter_parts())
    assert msg.get_content_type() == 'multipart/alternative'
    assert [p.get_content_type() for p in parts] == ['text/plain', 'text/html']
    bodies = [p.get_content().replace('\r\n', '\n') for p in parts]
    assert all(approval['sender'] in body and body.count(approval['from']) == 2 for body in bodies)
    exposed = headers + reply.body + ''.join(bodies) + str(list(msg.items()))
    assert all(value not in exposed for value in (*secrets, approval['_wpnonce'], download['_wpnonce']))
    return str(msg['Subject']), bodies


def submit(site, fields, fixture=FIXTURE, *, with_download=False):
    reply = site.request('post', post=fields, early=fixture)
    assert all(value not in str(reply.headers) for value in (FROM, TO, 'offline-user', 'offline-password'))
    assert 'offline-user' not in reply.body and 'offline-password' not in reply.body
    if reply.status == 200:
        assert 'WP Mail SMTP' in reply.body and TO in reply.body and FROM in reply.body and NAME in reply.body
        doc = Document(reply.body)
        frame, = doc.all('iframe')
        html = Document(frame['srcdoc'])
        assert NAME in html.text and html.text.count(FROM) == 2 and TO not in frame['srcdoc']
        if 'draft' in fields or 'campaign' in fields:
            check('[YT News test] December bulletin' in html.text and 'Winter opening hours' in html.text
                  and 'The reading room opens at ten.' in html.text and 'news@example.invalid' not in frame['srcdoc'],
                  'The ' + ('draft' if 'draft' in fields else 'saved mailing') + ' review shows the WP Mail SMTP sender and test copy')
        return (doc.forms[CONFIRM], doc.forms[DOWNLOAD]) if with_download else doc.forms[CONFIRM]
    assert reply.status in (403, 303)
    if reply.status == 303 and 'draft' in fields:
        assert param(reply.location, 'page') == 'yt-news-newsletters'
        assert param(reply.location, 'preview') == fields['draft']
    if reply.status == 303 and 'campaign' in fields:
        assert param(reply.location, 'page') == 'yt-news-campaigns'
        assert param(reply.location, 'campaign') == fields['campaign']
    return 'denied' if reply.status == 403 else param(reply.location, 'delivery_result')


def inspect(call, approval):
    msg = BytesParser(policy=policy.default.clone(raise_on_defect=True)).parsebytes(call['wire'].encode())
    check(call['from'] == FROM and call['to'] == [TO] and msg.get_all('To') == [TO]
          and not any(h in msg for h in ('Cc', 'Bcc', 'List-Unsubscribe', 'List-Unsubscribe-Post', 'Resent-To'))
          and msg.get_all('X-YT-News-Test') == ['single-recipient']
          and msg.get_all('Message-ID') == ['<' + approval['request'] + '@example.org>'],
          'The plugin hands one approved envelope and request identifier to SMTP')
    check(str(msg['Subject']).startswith('[YT News test]') and len(msg['From'].addresses) == 1
          and msg['From'].addresses[0].display_name == NAME and msg['From'].addresses[0].addr_spec == FROM
          and msg.get_all('Reply-To') == [FROM] and 'WPMailSMTP/Mailer/smtp' in str(msg['X-Mailer']),
          'The plugin controls the sender and return path while retaining the approved reply address')
    parts = list(msg.iter_parts())
    check(msg.get_content_type() == 'multipart/alternative'
          and [part.get_content_type() for part in parts] == ['text/plain','text/html']
          and all(part.get_content_charset() == 'utf-8' and not part.is_attachment()
                  and 'One-time test email.' in part.get_content() and TO not in part.get_content() for part in parts),
          'Both approved UTF-8 alternatives reach the SMTP recorder without attachments')
    return msg


def exercise_draft(site):
    draft = site.request(early=FIXTURE, after=r"""
        global $wpdb;
        if ((new \YTNews\Foundation($wpdb))->initialize() !== true) throw new RuntimeException('Setup failed');
        $layout = \YTNews\NewsletterLayout::starter('5.0.59');
        $column = $layout->children[0]->children[0]->children[0];
        $column->children[0]->props->content = 'Winter opening hours';
        $column->children[1]->props->content = '<p>The reading room opens at ten.</p>';
        $draft = \YTNews\NewsletterDrafts::create('December bulletin', $layout, '5.0.59');
        if (is_wp_error($draft)) throw new RuntimeException('Draft setup failed');
        echo json_encode($draft['id']);
    """).json
    url = '/wp-admin/admin.php?page=yt-news-newsletters&preview=' + str(draft)
    page = site.request('admin', url, early=FIXTURE, after=r'\YTNews\NewsletterAdmin::screen();')
    form = Document(page.body).forms[FORM] | {'mailbox': TO}
    check(page.status == 200 and form['draft'] == str(draft) and form['draft_revision'] == '1'
          and form['draft_digest'] and form['from'] == FROM and form['sender'] == NAME,
          'The draft preview uses the sender enforced by WP Mail SMTP')
    editable = FIXTURE.replace("'WPMS_MAIL_FROM_NAME_FORCE', true", "'WPMS_MAIL_FROM_NAME_FORCE', false")
    page = site.request('admin', url, early=editable, after=r'\YTNews\NewsletterAdmin::screen();')
    check(Document(page.body).forms[FORM]['sender'] == 'YT News',
          'An editable sender name defaults to the saved draft name')
    approval, download = submit(site, form, with_download=True)
    check(approval['step'] == 'confirm' and approval['draft'] == str(draft) and not captures(site),
          'Reviewing the saved draft does not contact the SMTP recorder')
    preview = reviewed_eml(site, download, approval, FIXTURE, ('offline-user', 'offline-password', 'smtp.example.org'))
    check(not captures(site) and preview[0] == '[YT News test] December bulletin',
          'The private draft download uses the enforced WP Mail SMTP sender without contacting the recorder')
    check(submit(site, approval) == 'test_accepted' and len(captures(site)) == 1,
          'One approved draft reaches the WP Mail SMTP recorder and returns to its preview')
    msg = inspect(captures(site)[0], approval)
    check(preview == (str(msg['Subject']), [p.get_content().replace('\r\n', '\n') for p in msg.iter_parts()]),
          'The approved WP Mail SMTP subject and both bodies match the reviewed file')
    check(str(msg['Subject']) == '[YT News test] December bulletin' and all(
          'Winter opening hours' in part.get_content() and 'The reading room opens at ten.' in part.get_content()
          and 'news@example.invalid' not in part.get_content() for part in msg.iter_parts()),
          'Both formats carry the saved content with the marked draft subject and no placeholder sender')
    check(submit(site, approval) == 'test_accepted' and len(captures(site)) == 1,
          'Repeating draft approval reuses the original receipt without a second SMTP handoff')
    return draft, msg


def exercise_campaign(site, draft, original):
    # Freeze precisely the version already captured above and change the default method afterwards.
    cid = site.request(early=FIXTURE, after=SERVICE + '$draft=' + str(int(draft)) + r''';
        if ($c->initialize() !== true) throw new RuntimeException('Campaign setup failed');
        $a = $c->review($draft)['artifact'];
        $id = wp_generate_uuid4();
        if ($c->prepare($id, $draft, $a->revision, $a->digest, 'wordpress') !== true ||
            !wp_delete_post($draft, true)) throw new RuntimeException('Freeze failed');
        echo json_encode($id);
    ''').json
    keyed = FIXTURE + "\ndefine('YT_NEWS_SMTP_KEY', base64_encode(random_bytes(32)));"
    change = settings(site, keyed)['yt-news-delivery'] | dict(route='smtp', port='587', host='',
                                                              username='fixture', password='fixture-only')
    assert submit(site, change, keyed) == 'saved'
    assert site.request(early=FIXTURE, after=r'echo \YTNews\DeliverySettings::campaignDefault();').body == 'smtp'
    page = site.request('admin', URL + '&campaign=' + cid, early=FIXTURE, after=SCREEN)
    form = Document(page.body).forms[FORM] | {'mailbox': TO}
    check(page.status == 200 and form['campaign'] == cid and form['campaign_digest'] and 'draft' not in form
          and form['sender'] == NAME and form['from'] == FROM,
          'A WordPress campaign keeps the site plugin sender after the default switches to dedicated SMTP')
    approval = submit(site, form)
    check(approval['step'] == 'confirm' and approval['campaign'] == cid and len(captures(site)) == 1,
          'Reviewing the saved campaign requires no draft, audience or additional mail handoff')
    check(submit(site, approval) == 'test_accepted' and len(captures(site)) == 2,
          'One campaign test returns to the saved campaign after WP Mail SMTP accepts the message')
    message = inspect(captures(site)[-1], approval)
    check(str(message['Subject']) == str(original['Subject'])
          and [part.get_payload(decode=True) for part in message.iter_parts()]
          == [part.get_payload(decode=True) for part in original.iter_parts()],
          'Both captured campaign bodies and the subject match the original draft test after source deletion')
    check(submit(site, approval) == 'test_accepted' and len(captures(site)) == 2,
          'Repeating campaign approval reuses the receipt without another SMTP handoff')


def exercise(site):
    forms = settings(site)
    draft = forms[FORM] | {'mailbox':TO}
    check(draft['from'] == FROM and draft['sender'] == NAME and 'yt-news-wordpress-preview' in forms,
          'The trial uses the forced sender from WP Mail SMTP without requesting credentials')
    approval = submit(site, draft)
    check(approval['step'] == 'confirm' and approval['request'] == draft['request'] and not captures(site),
          'Opening Settings and reviewing the plugin route produce no SMTP message')
    check(FORM not in settings(site, BLOCKED) and submit(site, approval, BLOCKED) != 'test_accepted' and not captures(site),
          'The WP Mail SMTP block setting prevents both the form and an earlier confirmation')
    queued = FIXTURE + "\ndefine('WPMS_OPTIMIZED_EMAIL_SENDING_ENABLED', true);"
    check(FORM not in settings(site, queued) and not captures(site),
          'An active enqueue filter cannot be mistaken for an immediate handoff')
    plain = FIXTURE.replace("'WPMS_SSL', 'tls'", "'WPMS_SSL', ''")
    check(FORM not in settings(site, plain) and not captures(site),
          'A connection without explicit encryption is left disabled')
    check(submit(site, approval, NATIVE) != 'test_accepted' and not captures(site)
          and json.loads((site.work / 'trial.json').read_text()) == [],
          'Removing WP Mail SMTP after review cannot route a confirmation through native mail')
    changed = FIXTURE.replace('smtp.example.org', 'other.example.org')
    check(submit(site, approval, changed) != 'test_accepted' and not captures(site),
          'Changing the plugin SMTP server invalidates the signed review')
    account = FIXTURE.replace('offline-user', 'another-user')
    check(submit(site, approval, account) != 'test_accepted' and not captures(site),
          'Changing the plugin SMTP account invalidates the signed review')
    check(submit(site, draft | {'from':'other@example.net'}) == 'test_stale' and not captures(site),
          'Manual changes to a forced sender are rejected')
    check(submit(site, approval | {'mailbox':'another@example.org'}) != 'test_accepted' and not captures(site),
          'Recipient substitution is refused before SMTP')
    check(submit(site, approval) == 'test_accepted' and len(captures(site)) == 1,
          'An explicit confirmation reaches the real plugin and the offline SMTP recorder once')
    inspect(captures(site)[0], approval)
    check(submit(site, approval) == 'test_accepted' and len(captures(site)) == 1,
          'A repeated confirmation reuses its receipt')
    report = site.request('admin', '/wp-admin/admin.php?page=yt-news-activity', early=FIXTURE, after=r'''
        global $wpdb;
        (new \YTNews\ActivityAdmin($wpdb, new \YTNews\Subscribers($wpdb, new \YTNews\Foundation($wpdb))))->page();
    ''')
    check(report.status == 200 and report.body.count('data-result="accepted"') == 1
          and all(item not in report.body for item in [TO, FROM, NAME, approval['request'], 'offline-user', 'offline-password'])
          and len(captures(site)) == 1, 'One accepted WP Mail SMTP result survives replay and stays private')
    fail = submit(site, settings(site)[FORM] | {'mailbox':TO})
    result = submit(site, fail, FIXTURE + "\ndefine('FIXTURE_REJECT', true);")
    check(result in ('test_uncertain', 'test_trial_blocked') and len(captures(site)) == 2
          and submit(site, fail) == result and len(captures(site)) == 2,
          'A negative SMTP result cannot trigger a fallback or another attempt')
    added = FIXTURE + """
        add_action('wp_mail_smtp_mailcatcher_smtp_send_before', static function ($mailer) {
            $mailer->addBCC('extra@example.net');
        }, 20);
    """
    altered = submit(site, settings(site, added)[FORM] | {'mailbox':TO}, added)
    check(submit(site, altered, added) in ('test_uncertain', 'test_trial_blocked') and len(captures(site)) == 2,
          'An extra recipient introduced after MIME preparation prevents the SMTP transaction')
    editable = FIXTURE.replace("'WPMS_MAIL_FROM_NAME_FORCE', true", "'WPMS_MAIL_FROM_NAME_FORCE', false")
    editable = editable.replace("'WPMS_SET_RETURN_PATH', true", "'WPMS_SET_RETURN_PATH', false")
    named = settings(site, editable)[FORM] | {'mailbox':TO, 'sender':'YT News'}
    review = site.request('post', post=named, early=editable)
    assert review.status == 200 and 'YT News' in review.body
    named_approval = Document(review.body).forms[CONFIRM]
    check(submit(site, named_approval, editable) == 'test_accepted' and len(captures(site)) == 3
          and 'YT News' in captures(site)[-1]['wire'], 'An editable From name works without forcing Return-Path')
    charset = FIXTURE + """
        add_action('wp_mail_smtp_mailcatcher_smtp_pre_send_before', static function ($mailer) {
            $mailer->CharSet = 'iso-8859-1';
        });
    """
    changed_charset = submit(site, settings(site, charset)[FORM] | {'mailbox':TO}, charset)
    check(submit(site, changed_charset, charset) in ('test_uncertain', 'test_trial_blocked') and len(captures(site)) == 3,
          'Late encoding changes cannot pass the MIME preparation guard')
    state = site.request(early=FIXTURE, after="""
        echo json_encode([get_option('yt_news_delivery_v1', null), get_option('yt_news_test_receipts_v1','')]);
    """).json
    check(state[0] is None and all(x not in state[1] for x in (TO, FROM, NAME, 'offline-user', 'offline-password')),
          'YT News keeps no duplicate SMTP login or message details in settings or receipts')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) != 3:
        raise SystemExit('python3 tests/editor/wp-mail-smtp-trial.py CANDIDATE.zip wp-mail-smtp.4.11.0.zip')
    with Site(plugin=sys.argv[1]) as site:
        load(site, Path(sys.argv[2]))
        exercise(site)
    # Keep the draft independent of the five sample attempts in the shared minute allowance.
    with Site(plugin=sys.argv[1]) as site:
        load(site, Path(sys.argv[2]))
        draft, original = exercise_draft(site)
        exercise_campaign(site, draft, original)
