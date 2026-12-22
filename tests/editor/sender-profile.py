"""Saved sender details on a private WordPress fixture. Only local mail recorders are available."""
from pathlib import Path
from runpy import run_path
import sys

HERE = Path(__file__).resolve().parent
draft = run_path(str(HERE / 'draft-trial.py'))
trial = draft['trial']
smtp = run_path(str(HERE / 'wp-mail-smtp-trial.py'))
from audience import Document, mail, run
from campaigns import SCREEN, URL, state
from harness import Site
from rehearsal import args
from rename import NEWSLETTERS
from roundtrip import check, param

PROFILE = {'from': 'editor+news@example.org', 'sender': 'Édith & Jo',
           'reply': 'replies@example.net', 'contact': 'desk@example.com'}
TO = 'one-inbox@example.net'
FORM, CONFIRM = trial['FORM'], trial['CONFIRM']
DOWNLOAD = 'yt-news-review-download'


def screen(site, ident, early=trial['FIXTURE']):
    response = site.request('admin', NEWSLETTERS + '&preview=' + str(ident), early=early, after=mail['SCREEN'])
    assert response.status == 200
    return Document(response.body)


def settings(doc, **updates):
    original = doc.forms['yt-news-settings']
    request = {k: original[k] for k in ('action', 'draft', 'revision', '_wpnonce')}
    profile = {k[8:-1]: v for k, v in original.items() if k.startswith('profile[')}
    return request | {'profile': profile | updates}


def freeze(site, ident):
    return run(site, args(ident) + r"""
        if ($c->initialize() !== true) throw new RuntimeException('Setup failed');
        $mail = $c->review($args[0])['artifact'];
        $id = wp_generate_uuid4();
        if ($c->prepare($id,$mail->draft,$mail->revision,$mail->digest,'wordpress') !== true) {
            throw new RuntimeException('Could not save mailing');
        }
        echo json_encode($id);
    """)


def message(data, sender, address, to, label):
    msg = trial['BytesParser'](policy=trial['policy'].default.clone(raise_on_defect=True)).parsebytes(data)
    source, = msg['From'].addresses
    parts = list(msg.iter_parts())
    bodies = [p.get_content().replace('\r\n', '\n') for p in parts]
    check(source.display_name == sender and source.addr_spec == address
          and msg.get_all('Reply-To') == [PROFILE['reply']] and msg.get_all('To') == [to]
          and 'Cc' not in msg and 'Bcc' not in msg, label + ' has exactly the reviewed sender, reply address and recipient')
    check([p.get_content_type() for p in parts] == ['text/plain', 'text/html']
          and all(address in body and PROFILE['contact'] in body and PROFILE['reply'] not in body
                  and to not in body and 'news@example.invalid' not in body for body in bodies),
          label + ' retains the distinct contact in both footers and the reply address in headers only')
    return str(msg['Subject']), bodies


def exercise(site, archive):
    ident, _, _ = draft['setup'](site)
    initial = screen(site, ident)
    form = settings(initial, **PROFILE)
    assert not initial.forms[FORM]['from'] and not initial.forms[FORM]['mailbox']
    before = trial['state'](site)
    for key, bad in [('from', 'news@example.invalid'), ('contact', 'desk@local.test'),
                     ('reply', 'a@example.org, b@example.org'), ('contact', 'team@a..com'),
                     ('from', 'Name <office@example.org>'), ('sender', 'News\r\nBcc: x@example.org'),
                     ('reply', 'hello@example.net\nCc: another@example.org')]:
        result = site.request('post', post=settings(initial, **(PROFILE | {key: bad})))
        check(result.status == 422 and all(v not in result.body for v in PROFILE.values()),
              'Invalid or mixed ' + key + ' rejected without reflecting profile data')
    denied = site.request('post', post=form, early=mail['DENY'])
    saved = site.request('post', post=form)
    check(denied.status == 403 and saved.status == 303 and param(saved.location, 'saved') == '3'
          and all(value not in str(saved.headers) for value in PROFILE.values())
          and site.request('post', post=form).status == 409, 'Only an authorized editor can save one new revision')
    doc = screen(site, ident)
    current = settings(doc)
    test = doc.forms[FORM]
    check(all(current['profile'][k] == v for k, v in PROFILE.items())
          and test['sender'] == PROFILE['sender'] and test['from'] == PROFILE['from'] and not test['mailbox']
          and trial['state'](site) == before, 'The saved sender reopens without populating a recipient or using a test slot')
    rejected = site.request('admin', NEWSLETTERS + '&preview=' + str(ident), early=mail['DENY'], after=mail['SCREEN'])
    check(rejected.status == 403 and all(v not in rejected.body for v in PROFILE.values())
          and run(site, args(ident) + 'echo json_encode(get_post_meta($args[0]));') == [],
          'Revoked preview access and generic metadata reads expose no sender profile')
    offline = doc.forms['yt-news-test-capture']
    assert site.request('post', post=offline | {'mailbox': TO}).status == 422
    capture = site.request('post', post=offline)
    assert capture.status == 200
    message(capture.body.encode('ascii'), PROFILE['sender'], PROFILE['from'], offline['mailbox'], 'Private file')
    approved, calls, review = trial['post'](site, test | {'mailbox': TO})
    check(not calls and PROFILE['reply'] in review.body and PROFILE['contact'] in review.body
          and 'reply' not in approved and 'contact' not in approved, 'Review takes reply and contact from the saved revision')
    assert trial['post'](site, approved | {'reply': 'new@example.org'})[:2] == ('denied', [])
    result, calls, _ = trial['post'](site, approved)
    assert result == 'test_accepted'
    call, = calls
    wire = 'To: ' + call['to'] + '\r\nSubject: ' + call['subject'] + '\r\n' + call['headers'] + call['body']
    message(wire.encode(), PROFILE['sender'], PROFILE['from'], TO, 'WordPress recorder')
    frozen = freeze(site, ident)
    stale, _ = trial['review_page'](site, screen(site, ident).forms[FORM] | {'mailbox': TO})
    assert site.request('post', post=settings(doc, reply='new@example.org')).status == 303
    check(trial['post'](site, stale)[:2] == ('test_stale', []), 'A reply-only change invalidates draft approval')
    smtp['load'](site, archive)
    fixture = smtp['FIXTURE']
    # A false WPMS_MAIL_FROM_FORCE constant alone falls back to the saved default (true).
    unlocked = fixture.replace("'WPMS_MAIL_FROM_FORCE', true", "'WPMS_MAIL_FROM_FORCE', false") + """
        add_filter('wp_mail_smtp_options_get', static fn($v, $group, $key) =>
            $group === 'mail' && $key === 'from_email_force' ? false : $v, 10, 3);
    """
    editable = screen(site, ident, unlocked).forms[FORM]
    check(editable['sender'] == smtp['NAME'] and editable['from'] == PROFILE['from'],
          'WP Mail SMTP forces only its locked sender field')
    page = site.request('admin', URL + '&campaign=' + frozen, early=fixture, after=SCREEN)
    saved_form = Document(page.body).forms[FORM]
    assert saved_form['sender'] == smtp['NAME'] and saved_form['from'] == smtp['FROM']
    review = site.request('post', post=saved_form | {'mailbox': TO}, early=fixture)
    forms = Document(review.body).forms
    private = site.request('post', post=forms[DOWNLOAD], early=fixture)
    check(private.status == 200 and not smtp['captures'](site) and PROFILE['reply'] in review.body
          and 'new@example.org' not in review.body, 'Saved mailing keeps its own reply address after edits and SMTP overrides')
    file_copy = message(private.body.encode('ascii'), smtp['NAME'], smtp['FROM'], TO, 'Reviewed mailing file')
    result = site.request('post', post=forms[CONFIRM], early=fixture)
    assert param(result.location, 'delivery_result') == 'test_accepted'
    call, = smtp['captures'](site)
    handed_off = message(call['wire'].encode(), smtp['NAME'], smtp['FROM'], TO, 'WP Mail SMTP recorder')
    check(file_copy == handed_off and call['to'] == [TO] and call['from'] == smtp['FROM'],
          'The reviewed message matches the one recorded by WP Mail SMTP')
    check(state(site)[2] is True and '@' not in run(site, "echo json_encode(get_option('yt_news_test_receipts_v1'));"),
          'Dispatch stays blocked and the test history has no addresses')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) != 3:
        raise SystemExit('python3 tests/editor/sender-profile.py CANDIDATE.zip wp-mail-smtp.4.11.0.zip')
    with Site(plugin=sys.argv[1]) as site:
        exercise(site, Path(sys.argv[2]))
