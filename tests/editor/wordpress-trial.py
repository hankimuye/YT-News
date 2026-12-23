"""A manual test on disposable WordPress. No native mail, external service or real mailbox."""
from concurrent.futures import ThreadPoolExecutor
import json
from pathlib import Path
import sys
import time

HERE = Path(__file__).resolve().parent
sys.path = [p for p in sys.path if Path(p).resolve() != HERE]
from email import policy
from email.parser import BytesParser
sys.path.insert(0, str(HERE))

from audience import Document, VERSION, run
from roundtrip import check, param, replace_existing
from worker import WorkerSite

PAGE = '/wp-admin/admin.php?page=yt-news-settings'
FORM = 'yt-news-wordpress-trial'
CONFIRM = 'yt-news-wordpress-confirm'
PREVIEW = 'yt-news-wordpress-preview'
LOCAL = 'yt-news-delivery-test'
IDENTITY = {'sender': 'Renée O\'Neil, "Lente"', 'from': 'garden+news@example.org', 'mailbox': 'reader@example.net'}
FIXTURE = (HERE / 'wordpress-trial-fixture.php').read_text().removeprefix('<?php')
DENY = "add_filter('map_meta_cap', static fn($caps,$cap)=>$cap==='CAP'?['do_not_allow']:$caps,99,2);"
HOLD = "define('YT_NEWS_RESTORE_HOLD',true);"
HOOKS = ["add_filter('pre_wp_mail','__return_true');",
         "add_filter('wp_mail',static fn($fields)=>$fields);",
         "add_filter('wp_mail_from',static fn()=>'other@example.org');",
         "add_action('phpmailer_init',static function ($mail) {$mail->addBCC('other@example.net');});"]


def forms(site, early=''):
    reply = site.request('admin', PAGE, early=FIXTURE + early, after=r'\YTNews\VisitorContact::settings();')
    assert reply.status == 200 and not any(v in reply.body for v in IDENTITY.values())
    return Document(reply.body).forms


def post(site, form, case='normal', early=''):
    reply = site.request('post', post=form, early=f"define('TRIAL_CASE','{case}');" + FIXTURE + early)
    assert not any(v in str(reply.headers) for v in IDENTITY.values())
    calls = json.loads((site.work / 'trial.json').read_text())
    if reply.status == 200:
        return Document(reply.body).forms[CONFIRM], calls, reply
    assert not any(v in reply.body for v in IDENTITY.values())
    assert reply.status in (403, 303)
    code = param(reply.location, 'delivery_result') if reply.status == 303 else 'denied'
    return code, calls, reply


def state(site):
    settings, raw = run(site, """echo json_encode([[get_option('yt_news_delivery_v1', null),
        get_option('admin_email'), get_option('blogname')],get_option('yt_news_test_receipts_v1','')]);""")
    assert '@' not in raw and 'Subject:' not in raw and not any(v in str((settings,raw)) for v in IDENTITY.values())
    return settings, json.loads(raw[65:]) if raw else []


def review_page(site, draft):
    approved, calls, page = post(site, draft)
    assert not calls and approved['step'] == 'confirm' and approved['request'] == draft['request']
    assert 'no-store' in str(page.headers['cache-control']) and "frame-ancestors 'none'" in str(page.headers)
    assert 'fixture.example.invalid' in page.body and ' UTC' in page.body and '[YT News test]' in page.body
    return approved, page


def review(site, draft):
    return review_page(site, draft)[0]


def review_html(doc):
    """Read the private srcdoc as a separate document, never from the approval form."""
    frame, = doc.all('iframe')
    assert frame['id'] == 'yt-news-review-html' and frame['sandbox'] == '' and 'src' not in frame
    assert frame['referrerpolicy'] == 'no-referrer' and frame['title']
    assert any(attrs.get('id') == 'yt-news-review-text' for _, attrs in doc.tags)
    nested = Document(frame['srcdoc'])
    assert any(m.get('http-equiv', '').lower() == 'content-security-policy'
               and "default-src 'none'" in m['content'] and 'img-src' not in m['content'] for m in nested.all('meta'))
    assert all(tag not in {'script', 'form', 'iframe', 'img', 'object', 'link'}
               and not {'href', 'src', 'srcset', 'action'}.intersection(attrs)
               for tag, attrs in nested.tags)
    assert nested.all('a') and all(link.get('aria-disabled') == 'true' for link in nested.all('a'))
    approval = doc.forms[CONFIRM]
    assert all(approval[key] not in frame['srcdoc'] for key in ('mailbox', 'request', '_wpnonce'))
    assert approval['sender'] in nested.text and nested.text.count(approval['from']) == 2
    return nested


def inspect(call, approval):
    wire = ('To: ' + call['to'] + '\r\nSubject: ' + call['subject'] + '\r\n'
            + call['headers'] + call['body']).encode()
    msg = BytesParser(policy=policy.default.clone(raise_on_defect=True)).parsebytes(wire)
    check(msg.get_all('To') == [approval['mailbox']] and 'Cc' not in msg and 'Bcc' not in msg
          and not any(h in msg for h in ('List-Unsubscribe', 'List-Unsubscribe-Post', 'Resent-To'))
          and msg.get_all('X-YT-News-Test') == ['single-recipient']
          and msg.get_all('Message-ID') == ['<' + approval['request'] + '@example.org>'],
          'The recorder receives just the nominated address and the unique test identifier')
    check(str(msg['Subject']).startswith('[YT News test]') and len(msg['From'].addresses) == 1
          and msg['From'].addresses[0].display_name == approval['sender']
          and msg['From'].addresses[0].addr_spec == approval['from'] and msg.get_all('Reply-To') == [approval['from']],
          'WordPress preserves the sender, reply address and test subject')
    parts = list(msg.iter_parts())
    check(msg.get_content_type() == 'multipart/alternative'
          and [p.get_content_type() for p in parts] == ['text/plain','text/html']
          and all(p.get_content_charset() == 'utf-8' and not p.is_attachment() for p in parts),
          'Both UTF-8 alternatives reach the recorder without attachments')
    for part in parts:
        body = part.get_content()
        check('One-time test email.' in body and 'Do not send this template.' not in body
              and body.count(approval['from']) == 2 and approval['mailbox'] not in body
              and all(body.count('#yt-news-unsubscribe-' + suffix) == 1 for suffix in ('list','all')),
              part.get_content_type() + ' has the test notice, sender, contact and inert unsubscribe links')
    return msg


def exercise(site):
    site.now = run(site, 'echo json_encode(time());')
    fresh = forms(site)
    draft = fresh[FORM] | IDENTITY
    before = state(site)
    approved, page = review_page(site, draft)
    sample = review_html(Document(page.body))
    check('[YT News test] This week in the garden' in sample.text and 'Read the garden guide' in sample.text
          and len(sample.all('a')) == 3 and 'One-time test email.' in ''.join(sample.text),
          'The sandbox shows the marked sample and quoted sender with inactive article and unsubscribe links')
    check(before == state(site) and approved['_wpnonce'] != draft['_wpnonce'],
          'Review spends no slot and requires a separately signed confirmation')
    # A later review still expires fifteen minutes after opening the original form.
    site.now += 120
    local, calls, page = post(site, draft, early="add_filter('pre_option_timezone_string', static fn()=>'Asia/Kathmandu');")
    deadline = time.gmtime(int(draft['issued']) + 900 + 5 * 3600 + 45 * 60)
    check(not calls and local == approved and time.strftime('%H:%M:%S UTC+05:45', deadline) in page.body
          and state(site) == before, 'Reopening in a different site time zone shows the same expiry without spending a slot')
    check(FORM not in forms(site, HOLD) and FORM not in forms(site, HOOKS[0]),
          'A restore hold or a preempting transport leaves no send form')

    def blocked(label, row, expected='denied', early='', case='normal'):
        code, calls, _ = post(site, row, case, early)
        check(code == expected and not calls, label + ' reaches no mailer')

    for name in ['from','mailbox']:
        blocked('Placeholder ' + name, draft | {name:'preview@example.invalid'}, 'test_trial_address')
        blocked('Multiple addresses in ' + name, draft | {name:'a@example.org,b@example.org'}, 'test_trial_address')
        blocked('Array in ' + name, draft | {name:['a@example.org']})
    blocked('Line break in name', draft | {'sender':'One\r\nCc: another@example.org'}, 'test_trial_address')
    blocked('Expired browser nonce', draft | {'_wpnonce':'expired'})
    blocked('Preview nonce', draft | {'_wpnonce':fresh[PREVIEW]['_wpnonce']})
    blocked('Local test nonce', draft | {'_wpnonce':fresh[LOCAL]['_wpnonce']})
    blocked('Preview format submitted with approval', approved | {'review_format':'text'})
    blocked('No approval', {k:v for k,v in approved.items() if k != 'approve'})
    blocked('Unchecked approval', approved | {'approve':'0'})
    blocked('Confirm with review signature', draft | {'step':'confirm','approve':'1'})
    for field, value in [('from','other@example.org'), ('mailbox','another@example.net'), ('sender','Other name'),
                         ('mail_path','a'*64),('transport','b'*64),('request',fresh[PREVIEW]['request']), ('issued',str(site.now-1)),
                         ('reply','other@example.net'), ('bcc','extra@example.net'), ('campaign','1'), ('route','smtp')]:
        blocked('Modified ' + field, approved | {field:value})
    for cap in ('yt_news_setup_site','yt_news_manage_transport_secrets','yt_news_test_transport'):
        blocked('Revoked ' + cap, approved, early=DENY.replace('CAP',cap))
    for hook in HOOKS:
        blocked('Custom ' + hook.split("'")[1] + ' callback', approved, 'test_trial_blocked', hook)
    blocked('Changed site identity', approved, early="add_filter('site_url',static fn()=> 'https://other.example.invalid/');")
    blocked('Changed sample language', approved, early="add_filter('locale',static fn()=>'nl_NL');")
    blocked('Restore hold', approved, 'test_trial_blocked', HOLD)
    site.now = int(draft['issued']) + 900
    blocked('Expired review', approved, 'test_stale')
    check(state(site) == before, 'All denied requests preserve settings and spend no test slots')
    fresh = forms(site)
    draft = fresh[FORM] | IDENTITY
    approved, review_copy = review_page(site, draft)
    blocked('Failed initial receipt', approved, 'test_trial_blocked', case='reserve')
    check(state(site) == before, 'A reservation failure can be corrected without losing a slot')
    # The first PHP process enters the local mail recorder before the second submits the same form.
    with ThreadPoolExecutor(1) as pool:
        first = pool.submit(site.request, 'post', post=approved, early="define('TRIAL_CASE','overlap');" + FIXTURE)
        waiting = site.work / 'waiting.json'
        while not waiting.exists():
            if first.done():
                raise AssertionError('No recorder handoff on the first attempt')
            time.sleep(.01)
        try:
            code, calls, _ = post(site, approved)
            check(code == 'test_uncertain' and not calls and not first.done(),
                  'A second process sees the pending result and cannot repeat the handoff')
        finally:
            (site.work / 'resume').touch()
        check(param(first.result().location, 'delivery_result') == 'test_accepted',
              'The first process reports WordPress acceptance')
    calls = json.loads(waiting.read_text())
    assert len(calls) == 1
    message = inspect(calls[0], approved)
    preview = review_html(Document(review_copy.body))
    sent = Document(message.get_body(('html',)).get_content())
    check(''.join(preview.text).strip() == ''.join(sent.text).strip()
          and len(sent.all('a')) == len(preview.all('a')) and all(a.get('href') for a in sent.all('a'))
          and all('aria-disabled' not in a for a in sent.all('a')),
          'The recorded HTML retains its links and matches the text of the isolated preview')
    after = state(site)
    check(after[0] == before[0] and len(after[1]) == 1 and after[1][0][3] == 'test_accepted'
          and post(site, approved)[:2] == ('test_accepted',[]) and state(site) == after,
          'Repeated approval reads a single redacted receipt without a second message')
    for case in ('failure','lost','write','existing'):
        confirmation = review(site, forms(site)[FORM] | IDENTITY)
        outcome = 'test_accepted' if case == 'existing' else 'test_uncertain'
        result, calls, _ = post(site, confirmation, case)
        check(result == outcome and len(calls) == 1 and state(site)[1][-1][3] == outcome,
              case + ' stores the correct result and leaves ordinary WordPress mail intact')
        check(post(site, confirmation)[:2] == (outcome,[]), case + ' replay reuses the recorded outcome')
    limited = review(site, forms(site)[FORM] | IDENTITY)
    blocked('Sixth handoff in one minute', limited, 'test_limit')
    check(len(state(site)[1]) == 5, 'WordPress tests use the shared test allowance')
    site.now += 60
    save = forms(site)['yt-news-delivery'] | dict(route='wordpress',port='587',username='',password='')
    assert param(site.request('post', post=save).location, 'delivery_result') == 'saved'
    blocked('Changed settings revision', limited, 'test_stale')
    current = review(site, forms(site)[FORM] | IDENTITY)
    check(post(site,current)[:1] == ('test_accepted',), 'A fresh confirmation works with a saved WordPress default')


def upgrade(site, candidate):
    assert site.request('admin',after=VERSION).body == '0.1.0-alpha.76'
    previous = forms(site)
    assert FORM not in previous and site.request('post', post=previous[PREVIEW]).status == 200
    before = state(site)
    replace_existing(site,candidate)
    new = forms(site)
    check(site.request('admin',after=VERSION).body == '0.1.0-alpha.116' and state(site) == before,
          'Upgrade preserves the old preview receipt')
    attempt = new[FORM] | IDENTITY | {'_wpnonce':previous[PREVIEW]['_wpnonce']}
    check(post(site,attempt)[:2] == ('denied',[]) and state(site) == before,
          'An alpha.76 preview cannot authorize a manual test')
    approval = review(site, new[FORM] | IDENTITY)
    check(post(site, approval)[0] == 'test_accepted' and state(site)[1][:-1] == before[1],
          'A new manual result coexists with the old private download')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) not in (2,3):
        raise SystemExit('python3 tests/editor/wordpress-trial.py CANDIDATE.zip [ALPHA76.zip]')
    with WorkerSite(plugin=sys.argv[1]) as site:
        exercise(site)
    if len(sys.argv) == 3:
        with WorkerSite(plugin=sys.argv[2]) as site:
            upgrade(site,sys.argv[1])
