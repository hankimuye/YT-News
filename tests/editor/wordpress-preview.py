"""One private sample from Settings. The fixture blocks network and native mail."""
import base64
from html import unescape
import json
from pathlib import Path
import secrets
import sys

# Avoid importing the editor fixture named email.py as the standard library.
HERE = Path(__file__).resolve().parent
sys.path = [p for p in sys.path if Path(p).resolve() != HERE]
from email import policy
from email.parser import BytesParser
sys.path.insert(0, str(HERE))

from audience import Document, VERSION, run
from roundtrip import check, param, replace_existing
from worker import WorkerSite

PAGE = '/wp-admin/admin.php?page=yt-news-settings'
FORM = 'yt-news-wordpress-preview'
LOCAL = 'yt-news-delivery-test'
ACTION = 'yt_news_wordpress_preview'
IDENTITY = {'sender': 'Renée O\'Neil, "Lente" & Tuin', 'from': 'garden+news@example.org', 'mailbox': 'reader@example.net'}
HOLD = "define('YT_NEWS_RESTORE_HOLD', true);"
GUARD = r"""
    add_filter('query', static function ($sql) {
        if (preg_match('/yt_news_(subscribers|memberships|lists|campaigns)\b/i', $sql)) {
            throw new RuntimeException('Sample touched audience or campaign data');
        }
        return $sql;
    });
    add_filter('wp_mail', static function () { throw new RuntimeException('Unexpected mail hook'); });
"""


def private(data):
    assert not any(v in str(data) for v in IDENTITY.values()), 'Private data outside the download'


def forms(site, early=''):
    page = site.request('admin', PAGE, early=early, after=r'\YTNews\VisitorContact::settings();')
    assert page.status == 200
    private((page.body, page.headers))
    return Document(page.body).forms


def state(site):
    settings, raw = run(site, """echo json_encode([[get_option('yt_news_delivery_v1', null),
        get_option('blogname'), get_option('admin_email')],get_option('yt_news_test_receipts_v1','')]);""")
    private((settings, raw))
    assert '@' not in raw and 'Subject:' not in raw
    return settings, json.loads(raw[65:]) if raw else []


def reject(site, label, fields, code, early=''):
    before = state(site)
    reply = site.request('post', post=fields, early=early)
    private((reply.body, reply.headers))
    check(reply.status == code and 'content-disposition' not in reply.headers and 'MIME-Version:' not in reply.body
          and state(site) == before, label + ' returns no email and spends no slot')


def inspect(reply, form):
    private(reply.headers)
    check(reply.status == 200 and 'no-store' in str(reply.headers.get('cache-control'))
          and 'message/rfc822' in str(reply.headers.get('content-type'))
          and 'sandbox' in str(reply.headers.get('content-security-policy'))
          and 'attachment; filename="yt-news-wordpress-preview.eml"' in str(reply.headers.get('content-disposition')),
          'Private offline attachment, without a mail hook or access to subscriber lists or campaigns')
    msg = BytesParser(policy=policy.default.clone(raise_on_defect=True)).parsebytes(reply.body.encode('ascii'))
    check(msg.get_all('To') == [form['mailbox']] and len(msg['To'].addresses) == 1
          and not any(header in msg for header in ['Cc', 'Bcc', 'List-Unsubscribe', 'List-Unsubscribe-Post'])
          and msg.get_all('Message-ID') == ['<' + form['request'] + '@example.invalid>']
          and msg.get_all('X-YT-News-Test') == ['capture-only'], 'One nominee and a private test identifier')
    check(len(msg.get_all('From', [])) == len(msg['From'].addresses) == 1
          and msg['From'].addresses[0].display_name == form['sender']
          and msg['From'].addresses[0].addr_spec == form['from'] and msg.get_all('Reply-To') == [form['from']],
          'Sender name survives WordPress slashing, Unicode, punctuation and MIME encoding')
    parts = list(msg.iter_parts())
    check(msg.get_content_type() == 'multipart/alternative'
          and [p.get_content_type() for p in parts] == ['text/plain', 'text/html']
          and all(p.get_content_charset() == 'utf-8' and not p.is_attachment() for p in parts),
          'Only plain text and HTML are included')
    for part in parts:
        body = unescape(part.get_content())
        check(form['sender'] in body and body.count(form['from']) == 2 and form['mailbox'] not in body
              and all(body.count('#yt-news-unsubscribe-' + suffix) == 1 for suffix in ('list', 'all')),
              part.get_content_type() + ' has the same sender and contact in its footer and two inactive links')


def exercise(site):
    site.now = run(site, 'echo json_encode(time());')
    page = forms(site)
    form = page[FORM] | IDENTITY
    check(form['action'] == ACTION and form['_wpnonce'] and form['request'] != page[LOCAL]['request']
          and 'route' not in form and 'reply' not in form, 'Independent signed preview with no editable route or reply')
    for field, value in [('sender', ''), ('sender', 'a' * 101), ('sender', 'A\r\nBcc: extra@example.org'),
                         ('sender', 'A&#13;B'), ('sender', ['Name']), ('from', ['a@example.org']),
                         ('from', 'a@example.org\nBcc: b@example.net'), ('from', 'a@localhost'),
                         ('from', 'A <a@example.org>'), ('from', 'a..b@example.org'),
                         ('mailbox', ['a@example.org']), ('mailbox', 'a@example.org,b@example.org'),
                         ('mailbox', 'a@example.org\r\nCc: b@example.org'), ('mailbox', 'a' * 65 + '@example.net')]:
        reject(site, 'Malformed ' + field, form | {field: value}, 422)
    for field in ('reply', 'cc', 'bcc', 'campaign', 'route', 'username', '_wpnonce', 'request'):
        reject(site, 'Unexpected or modified ' + field, form | {field: 'extra'}, 403)
    reject(site, 'Wrong action nonce', page[LOCAL] | IDENTITY | {'action': ACTION}, 403)
    reject(site, 'Preview nonce reused on local test', page[LOCAL] | {'_wpnonce': form['_wpnonce']}, 403)
    for cap in ('yt_news_setup_site', 'yt_news_manage_transport_secrets', 'yt_news_test_transport'):
        deny = "add_filter('map_meta_cap', static fn($caps,$cap)=>$cap==='" + cap + "'?['do_not_allow']:$caps,99,2);"
        reject(site, 'Revoked ' + cap, form, 403, deny)
    reject(site, 'Restore hold', form, 503, HOLD)
    check(FORM not in forms(site, HOLD), 'Restore hold hides the preview')
    site.now += 900
    reject(site, 'Expired form', form, 409)
    form = forms(site)[FORM] | IDENTITY
    before = state(site)
    reply = site.request('post', post=form, early=GUARD)
    inspect(reply, form)
    saved = state(site)
    check(saved[0] == before[0] and len(saved[1]) == 1 and len(saved[1][0]) == 3 and saved[1][0][0] == form['request'],
          'One private download receipt and unchanged WordPress settings')
    site.now += 1
    repeat = site.request('post', post=form)
    check(repeat.status == 200 and repeat.body == reply.body and state(site) == saved,
          'Repeat download is byte-identical and uses the same slot')
    for field, value in [('from', 'other@example.org'), ('sender', 'New name'), ('mailbox', 'other@example.net')]:
        reject(site, 'Changing ' + field + ' on replay', form | {field: value}, 409)
    local = forms(site)[LOCAL] | dict(mailbox=IDENTITY['mailbox'])
    check(param(site.request('post', post=local).location, 'delivery_result') == 'test_address'
          and state(site) == saved, 'Ordinary addresses remain unavailable to local mail adapters')
    check(run(site, r"""
        $sample=\YTNews\NewsletterRenderer::sample('Name','somebody@example.org');
        echo json_encode($sample && \YTNews\NewsletterProfile::issue($sample->profile)===''
            && $sample->profile['from']==='somebody@example.org'
            && $sample->profile['reply']===$sample->profile['from']
            && $sample->profile['contact']===$sample->profile['from']
            && \YTNews\TestMessage::valid($sample,'reader@example.invalid',wp_generate_uuid4(),time())
            && !\YTNews\TestMessage::valid($sample,'reader@example.org',wp_generate_uuid4(),time())
            && \YTNews\TestMessage::build($sample,'reader@example.org',wp_generate_uuid4(),time())==='');
    """), 'An ordinary sender is valid while local rehearsal envelopes remain restricted to test recipients')
    for _ in range(4):
        assert param(site.request('post', post=forms(site)[LOCAL]).location, 'delivery_result') == 'test_wordpress'
    fresh = forms(site)[FORM] | IDENTITY
    reject(site, 'Shared minute limit', fresh, 429)
    check(site.request('post', post=form).body == reply.body and len(state(site)[1]) == 5,
          'An existing preview remains downloadable at the limit')
    site.now += 60
    check(site.request('post', post=fresh).status == 200 and len(state(site)[1]) == 6,
          'A fresh request can use the next minute')
    page = forms(site)
    key = "define('YT_NEWS_SMTP_KEY','" + base64.b64encode(secrets.token_bytes(32)).decode() + "');"
    switch = page['yt-news-delivery'] | dict(route='smtp', port='587', username='test', password=secrets.token_hex(18))
    assert param(site.request('post', post=switch, early=key).location, 'delivery_result') == 'saved'
    check(FORM not in forms(site, key), 'Dedicated SMTP has no ordinary-address form')
    reject(site, 'Changed delivery method', page[FORM] | IDENTITY, 409, key)


def upgrade(site, candidate):
    assert site.request('admin', after=VERSION).body == '0.1.0-alpha.75'
    old = forms(site)[LOCAL]
    assert param(site.request('post', post=old).location, 'delivery_result') == 'test_wordpress'
    prior = state(site)
    assert len(prior[1]) == 1 and len(prior[1][0]) == 4
    replace_existing(site, candidate)
    check(site.request('admin', after=VERSION).body == '0.1.0-alpha.105' and state(site) == prior,
          'Upgrade preserves the existing Settings result')
    reject(site, 'Older local nonce used for a preview', old | IDENTITY | {'action': ACTION}, 403)
    check(site.request('post', post=forms(site)[FORM] | IDENTITY).status == 200
          and state(site)[1][:-1] == prior[1], 'A fresh download coexists with the earlier Settings result')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) not in (2, 3):
        raise SystemExit('python3 tests/editor/wordpress-preview.py CANDIDATE.zip [ALPHA75.zip]')
    with WorkerSite(plugin=sys.argv[1]) as site:
        exercise(site)
    if len(sys.argv) == 3:
        with WorkerSite(plugin=sys.argv[2]) as site:
            upgrade(site, sys.argv[1])
