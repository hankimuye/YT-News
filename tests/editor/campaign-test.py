"""Download both campaign mail formats from an isolated site with outbound mail blocked."""
import base64
import json
import secrets
import sys
from pathlib import Path

# This directory also contains an email.py test fixture.
directory = str(Path(__file__).resolve().parent)
sys.path = [p for p in sys.path if str(Path(p).resolve()) != directory]
from email import policy
from email.parser import BytesParser
sys.path.insert(0, directory)

from audience import Document, run
from campaigns import SCREEN, URL, raw
from roundtrip import check
from worker import WorkerSite

FORM = 'yt-news-campaign-test'
NOMINEE = 'garden+campaign@example.invalid'


def prepare(site):
    return run(site, r"""
        if ($f->initialize() !== true || $c->initialize() !== true) throw new RuntimeException('fixture init');
        $d=\YTNews\NewsletterDrafts::create('Garden',\YTNews\NewsletterLayout::sample('5.0.59'),'5.0.59');
        $profile=$d['profile'];
        $profile['sender']='Tuinclub • Édith';
        $profile['subject']='Vóór de zomer 🌿';
        $saved=\YTNews\NewsletterDrafts::saveProfile($d['id'],$d['revision'],$profile);
        $artifact=$c->review($d['id'])['artifact'];
        $ids=[];
        foreach (['wordpress','smtp'] as $method) {
            $ids[]=$id=wp_generate_uuid4();
            if ($c->prepare($id,$artifact->draft,$artifact->revision,$artifact->digest,$method)!==true) {
                throw new RuntimeException('fixture campaign');
            }
        }
        $profile['subject']='Later newsletter edit';
        $later=\YTNews\NewsletterDrafts::saveProfile($d['id'],$saved['revision'],$profile);
        if (is_wp_error($later)) throw new RuntimeException('fixture edit');
        echo json_encode($ids);
    """)


def inspect(reply, route, saved, request):
    check(reply.status == 200 and 'message/rfc822' in str(reply.headers.get('content-type'))
          and 'attachment' in str(reply.headers.get('content-disposition'))
          and '.eml' in str(reply.headers['content-disposition'])
          and 'no-store' in str(reply.headers.get('cache-control')), route + ' private test download')
    msg = BytesParser(policy=policy.default.clone(raise_on_defect=True)).parsebytes(reply.body.encode('ascii'))
    check(msg.get_all('To') == [NOMINEE] and 'Cc' not in msg and 'Bcc' not in msg
          and msg['X-YT-News-Test'] == 'capture-only' and msg['Message-ID'] == '<' + request + '@example.invalid>',
          route + ' uses one fictional mailbox and marks the capture')
    check(msg['Subject'] == 'Vóór de zomer 🌿' and msg['From'].addresses[0].display_name == 'Tuinclub • Édith'
          and msg['From'].addresses[0].addr_spec == 'news@example.invalid' and msg['Reply-To'] == 'reply@example.invalid',
          route + ' retains the original UTF-8 headers after the newsletter changes')
    parts = list(msg.iter_parts())
    check(msg.get_content_type() == 'multipart/alternative'
          and [p.get_content_type() for p in parts] == ['text/plain', 'text/html']
          and all(p.get_content_charset() == 'utf-8' and p.get_payload(decode=True) == saved[k].encode()
                  for p, k in zip(parts, ('text', 'html'))), route + ' reproduces both frozen bodies exactly')


def exercise(site):
    wordpress, smtp = prepare(site)
    site.now = run(site, 'echo json_encode(time());')
    rows = {cid: raw(site, cid) for cid in (wordpress, smtp)}
    key = base64.b64encode(secrets.token_bytes(32)).decode()
    enable = "define('YT_NEWS_SMTP_KEY','" + key + "');"
    user, password, replacement = [secrets.token_hex(16) for _ in range(3)]

    def request(phase, early=enable, **kwargs):
        reply = site.request(phase, early=early, **kwargs)
        if any(secret in str(reply.headers) or secret in reply.body for secret in (key, user, password, replacement)):
            raise AssertionError('Credentials exposed')
        return reply

    def form(cid, early=enable):
        reply = request('admin', early, uri=URL + '&campaign=' + cid, after=SCREEN)
        assert reply.status == 200
        return Document(reply.body).forms.get(FORM)

    def settings():
        reply = request('admin', uri='/wp-admin/admin.php?page=yt-news-settings', after=r'\YTNews\VisitorContact::settings();')
        return Document(reply.body).forms

    def save(route, secret):
        login = dict(route=route, port='587', username=user, password=secret)
        response = request('post', post=settings()['yt-news-delivery'] | login)
        assert response.status == 303 and 'delivery_result=saved' in response.location

    def receipts():
        value = run(site, "echo json_encode(get_option('yt_news_test_receipts_v1',''));")
        assert '@' not in value and 'Subject:' not in value
        return json.loads(value[65:]) if value else []

    def reject(label, fields, early=enable, codes=(403, 409, 422, 503)):
        reply = request('post', early, post=fields)
        check(reply.status in codes and 'content-disposition' not in reply.headers
              and 'MIME-Version:' not in reply.body and NOMINEE not in reply.body, label)

    check(form(smtp) is None, 'No SMTP campaign download before a login is saved')
    save('smtp', password)
    wp = form(wordpress, '')
    check(wp['action'] == 'yt_news_campaign_test' and wp['campaign'] == wordpress and wp['_wpnonce']
          and wp['mailbox'] == 'preview@example.invalid' and 'route' not in wp,
          'WordPress campaign still offers its own signed test while the default is locked SMTP')
    wp = wp | dict(mailbox=NOMINEE)
    for label, change in [('changed campaign', dict(campaign=smtp)), ('changed revision', dict(revision='0'*64)),
                          ('invalid nonce', dict(_wpnonce='wrong')), ('injected method', dict(route='smtp')),
                          ('extra address', dict(cc='second@example.invalid')), ('outside domain', dict(mailbox='test@example.org'))]:
        reject('Reject ' + label, wp | change)
    for cap in ('yt_news_test_transport', 'yt_news_prepare_campaigns'):
        remove = "add_filter('map_meta_cap',static fn($caps,$cap)=>$cap==='" + cap + "'?['do_not_allow']:$caps,100,2);"
        reject('Recheck ' + cap + ' at download', wp, remove)
    reject('Restore hold blocks the download', wp, "define('YT_NEWS_RESTORE_HOLD',true);")
    site.now += 900
    reject('Expired signed campaign form', wp)
    check(not receipts(), 'Rejected downloads leave all test slots unused')
    wp = form(wordpress, '') | dict(mailbox=NOMINEE)
    inspect(request('post', '', post=wp), 'WordPress', json.loads(rows[wordpress]['artifact']), wp['request'])
    first = receipts()
    check(len(first) == 1 and request('post', '', post=wp).status == 200 and receipts() == first,
          'A repeated download reuses the same test slot')
    reject('Cannot change the recipient of a repeated download', wp | dict(mailbox='other@example.invalid'))

    save('wordpress', password)
    old = form(smtp)
    save('wordpress', replacement)
    reject('Replacing the SMTP login invalidates a previous campaign test', old)
    test = form(smtp) | dict(mailbox=NOMINEE)
    check(form(smtp, '') is None, 'A locked SMTP campaign cannot fall back to the WordPress default')
    reject('Missing SMTP key after opening the form', test, '')
    no_secrets = enable + """add_filter('map_meta_cap', static fn($caps,$cap) =>
        $cap === 'yt_news_manage_transport_secrets' ? ['do_not_allow'] : $caps, 100, 2);"""
    check(form(smtp, no_secrets) is None, 'No SMTP test form without permission to use its settings')
    reject('Recheck SMTP permission on download', test, no_secrets)
    inspect(request('post', post=test), 'SMTP', json.loads(rows[smtp]['artifact']), test['request'])
    change = settings()['yt-news-delivery'] | dict(route='smtp', port='587', username='', password='')
    assert 'delivery_result=saved' in request('post', post=change).location
    check(request('post', post=wp).status == 200 and request('post', post=test).status == 200
          and len(receipts()) == 2, 'Changing just the site default preserves both campaign tests')
    for _ in range(3):
        assert 'delivery_result=test_smtp' in request('post', post=settings()['yt-news-delivery-test']).location
    reject('Settings and campaign tests share the five per minute limit', form(wordpress), codes=(429,))
    check(len(receipts()) == 5 and all(raw(site, cid) == row for cid, row in rows.items()),
          'No test rewrites campaign content, state or saved delivery method')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) != 2:
        raise SystemExit('python3 tests/editor/campaign-test.py CANDIDATE.zip')
    with WorkerSite(plugin=sys.argv[1]) as site:
        exercise(site)
