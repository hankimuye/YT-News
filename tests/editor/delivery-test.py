"""Exercise signed local route tests on a fresh site with no campaign or mail service."""
import base64
import json
import secrets
import sys
from urllib.parse import parse_qs, urlsplit

from audience import Document, run
from roundtrip import check
from worker import WorkerSite

PAGE = '/wp-admin/admin.php?page=yt-news-settings'
TEST = 'yt-news-delivery-test'
SAVE = 'yt-news-delivery'
SUCCESS = ('test_wordpress', 'test_smtp')


def exercise(site):
    site.now = run(site, 'echo json_encode(time());')
    keys = [base64.b64encode(secrets.token_bytes(32)).decode() for _ in range(2)]
    key, wrong = ["define('YT_NEWS_SMTP_KEY','" + value + "');" for value in keys]
    username, password, replacement = [secrets.token_hex(16) for _ in range(3)]
    nominee = 'garden+' + secrets.token_hex(5) + '@example.invalid'

    def private(value):
        if any(secret in str(value) for secret in [*keys, username, password, replacement, nominee]):
            raise AssertionError('Private test data exposed')

    def forms(early=key):
        reply = site.request('admin', PAGE, early=early, after=r'\YTNews\VisitorContact::settings();')
        assert reply.status == 200
        private(reply.body)
        return Document(reply.body).forms

    def state():
        settings, raw = run(site, """echo json_encode([get_option('yt_news_delivery_v1', null),
            get_option('yt_news_test_receipts_v1', '')]);""")
        private((settings, raw))
        assert '@' not in raw
        return settings, json.loads(raw[65:]) if raw else []

    def post(form, early=key):
        reply = site.request('post', post=form, early=early)
        private((reply.body, reply.headers))
        if reply.status == 303:
            location = urlsplit(reply.location)
            assert location.path == '/wp-admin/admin.php'
            return parse_qs(location.query)['delivery_result'][0]
        assert reply.status in (403, 409, 422, 429, 503)
        return 'denied'

    def reject(label, form, early=key):
        before = state()
        check(post(form, early) not in SUCCESS and state() == before, label + ' leaves settings and receipts intact')

    def notice():
        reply = site.request('admin', PAGE + '&delivery_result=test_wordpress', after=r'\YTNews\VisitorContact::settings();')
        private(reply.body)
        return 'id="yt-news-delivery-result"' in reply.body

    check(not notice(), 'Opening a result URL alone cannot claim success')
    original = forms('')[TEST]
    check(original['action'] == 'yt_news_delivery_test' and original['mailbox'] == 'preview@example.invalid'
          and 'route' not in original and original['_wpnonce'] and int(original['issued']) == site.now,
          'A new site offers a signed test without accepting a route from the browser')
    first = original | dict(mailbox=nominee)
    for label, change in [('Invalid nonce', dict(_wpnonce='invalid')), ('Injected route', dict(route='smtp')),
                          ('Extra recipient', dict(cc='second@example.invalid')), ('Outside domain', dict(mailbox='test@example.org')),
                          ('Mailbox list', dict(mailbox=[nominee])), ('Changed revision', dict(revision='0' * 64))]:
        reject(label, first | change)
    reject('Revoked test permission', first, r"""add_filter('map_meta_cap', static function($caps,$cap) {
        return $cap === 'yt_news_test_transport' ? ['do_not_allow'] : $caps;
    }, 99, 2);""")
    site.now += 900
    reject('Expired signed form', first)
    first = forms('')[TEST] | dict(mailbox=nominee)
    check(post(first, '') == 'test_wordpress' and state()[0] is None, 'WordPress needs no SMTP login or settings write')
    check(notice() and not notice(), 'The current administrator sees a one-time result')
    receipt = state()
    check(len(receipt[1]) == 1 and receipt[1][0][0] == first['request'] and post(first, '') == 'test_wordpress'
          and state() == receipt, 'Identical replay reuses one test slot')
    reject('Replay for a different mailbox', first | dict(mailbox='other@example.invalid'))

    page = forms()
    login = dict(route='smtp', username=username, password=password, port='587')
    check(post(page[SAVE] | login) == 'saved', 'Switch to an encrypted test login')
    reject('Stale WordPress test after selecting SMTP', page[TEST])
    page = forms()
    check(post(page[SAVE] | login | dict(password=replacement)) == 'saved', 'Replace the SMTP password')
    reject('Old test after login replacement', page[TEST])
    smtp = forms()[TEST] | dict(mailbox=nominee)
    reject('Missing SMTP key', smtp, '')
    reject('Wrong SMTP key', smtp, wrong)
    reject('Restore hold', smtp, key + "define('YT_NEWS_RESTORE_HOLD',true);")
    saved = state()[0]
    check(post(smtp) == 'test_smtp' and state()[0] == saved, 'SMTP uses the saved route without rewriting its login')
    for _ in range(3):
        assert post(forms()[TEST]) == 'test_smtp'
    check(len(state()[1]) == 5, 'WordPress and SMTP share five slots in the same minute')
    sixth = forms()[TEST]
    reject('Sixth test in a minute', sixth)
    site.now += 60
    check(post(sixth) == 'test_smtp' and len(state()[1]) == 6 and state()[0] == saved,
          'The next minute admits the previously limited test once')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) != 2:
        raise SystemExit('python3 tests/editor/delivery-test.py CANDIDATE.zip')
    with WorkerSite(plugin=sys.argv[1]) as site:
        exercise(site)
