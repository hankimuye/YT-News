"""Read both delivery checks on a disposable site without attempting mail, DNS or SMTP."""
import base64
from html.parser import HTMLParser
from pathlib import Path
from runpy import run_path
import secrets
import sys

import harness
from audience import Document
from roundtrip import check

wpms = run_path(str(Path(__file__).with_name('wp-mail-smtp-trial.py')))
SCREEN = r'\YTNews\VisitorContact::settings();'
SAVE = 'yt-news-delivery'
KEY = base64.b64encode(secrets.token_bytes(32)).decode()
LOGIN = dict(username=secrets.token_hex(12), password=secrets.token_hex(24))
HOST = 'separate.example.org'
KEYED = "\ndefine('YT_NEWS_SMTP_KEY','" + KEY + "');"
# Advertise the two PHP functions for the configuration check. Any use fails the test.
SOCKETS = """
if (function_exists('dns_get_record') || function_exists('stream_socket_client')) { exit(126); }
else {
    function dns_get_record(...$args) { exit(125); }
    function stream_socket_client(...$args) { exit(124); }
}
"""
PLUGIN = wpms['FIXTURE'] + SOCKETS
PAUSED = wpms['BLOCKED'] + SOCKETS


class Status(HTMLParser):
    """Keep the status text separate from the authorized test form and login fields."""

    def __init__(self, html):
        super().__init__()
        self.stack, self.rows, self.parts = [], {}, []
        self.feed(html)
        self.close()
        assert not self.stack and set(self.rows) == {'wordpress', 'smtp'}

    def handle_starttag(self, tag, attrs):
        attrs = dict(attrs)
        if not self.stack and attrs.get('id') != 'yt-news-mail-status':
            return
        assert tag not in ('form', 'input', 'button')
        self.parts.append(self.get_starttag_text())
        if tag not in ('br', 'hr', 'wbr'):
            method = attrs.get('data-method')
            if method:
                assert method not in self.rows
                self.rows[method] = [attrs['data-default'], attrs['data-status'], '']
            self.stack.append(method or (self.stack[-1] if self.stack else None))

    def handle_endtag(self, tag):
        if self.stack and tag not in ('br', 'hr', 'wbr'):
            self.stack.pop()

    def handle_data(self, data):
        if self.stack:
            self.parts.append(data)
            if self.stack[-1]:
                self.rows[self.stack[-1]][2] += data


def snapshot(site):
    return site.request(early=PLUGIN, after=r"""
        echo hash('sha256', serialize([get_option('yt_news_delivery_v1'),get_option('yt_news_test_receipts_v1'),
            get_option(\YTNews\Foundation::STATE)]));
    """).body


def exercise(site):
    def page(label, early, wordpress, smtp='blocked', default='wordpress', reason='', locks=None):
        reply = site.request('admin', wpms['PAGE'], early=early, after=SCREEN)
        assert reply.status == 200
        status = Status(reply.body)
        doc = Document(reply.body)
        forms = doc.forms
        forbidden = (HOST, 'smtp.example.org', wpms['NAME'], wpms['FROM'], 'offline-user', 'offline-password')
        assert all(item not in ''.join(status.parts) for item in forbidden)
        assert all(item not in reply.body for item in (KEY, *LOGIN.values()))
        for method, expected in [('wordpress', wordpress), ('smtp', smtp)]:
            chosen, actual, description = status.rows[method]
            assert chosen == ('yes' if method == default else 'no') and actual == expected, (label, method, actual)
            assert description.strip()
        assert reason.lower() in status.rows['wordpress'][2].lower(), (label, status.rows['wordpress'])
        check(forms[SAVE]['route'] == default and wpms['CONFIRM'] not in forms
              and (wpms['FORM'] in forms) == (status.rows[default][1] == 'available'), label)
        if locks is not None:
            locked = {f['name'] for f in doc.all('input') if f.get('id', '').startswith('yt-news-trial-')
                      and 'readonly' in f}
            assert locked == locks
        return forms[SAVE]

    before = snapshot(site)
    native = wpms['NATIVE'] + """
        foreach (['wp_mail','phpmailer_init','wp_mail_from','wp_mail_from_name'] as $hook) {
            add_filter($hook, static function () { exit(123); });
        }
    """
    page('A generic mail plugin waits for review without running any mail hooks', native,
         'available', reason='review')
    for name, address, message in [
        (True, True, 'sets the sender name and address'),
        (False, True, 'sets the sender address'),
        (True, False, 'sets the sender name'),
        (False, False, 'lets you choose the sender name and address'),
    ]:
        early = PLUGIN.replace("'WPMS_MAIL_FROM_NAME_FORCE', true", "'WPMS_MAIL_FROM_NAME_FORCE', " + str(name).lower())
        early = early.replace("'WPMS_MAIL_FROM_FORCE', true", "'WPMS_MAIL_FROM_FORCE', " + str(address).lower())
        # False constants defer to the persisted plugin option, which defaults to forcing the address.
        early += '''
            add_filter('option_wp_mail_smtp', static function ($options) {
                $options['mail']['from_email_force'] = WPMS_MAIL_FROM_FORCE;
                $options['mail']['from_name_force'] = WPMS_MAIL_FROM_NAME_FORCE;
                return $options;
            });
        '''
        locks = ({'sender'} if name else set()) | ({'from'} if address else set())
        page('WP Mail SMTP ' + message, early, 'available', reason='WP Mail SMTP ' + message + '.', locks=locks)
    page('A paused site mailer blocks the test', PAUSED, 'blocked', reason='paused')
    other = PLUGIN.replace("'WPMS_MAILER', 'smtp'", "'WPMS_MAILER', 'mail'")
    page('An unsupported WP Mail SMTP method stays blocked', other, 'blocked', reason='unsupported')
    check(snapshot(site) == before, 'Reading the status preserves delivery settings, receipts and dispatch state')

    form = page('A key alone does not configure a dedicated account', PLUGIN + KEYED, 'available')
    assert wpms['submit'](site, form | LOGIN | dict(route='smtp', host=''), PLUGIN + KEYED) == 'saved'
    form = page('A local-only login cannot fall back to WordPress mail', PLUGIN + KEYED,
                'available', default='smtp')
    assert wpms['submit'](site, form | LOGIN | dict(host=HOST), PLUGIN + KEYED) == 'saved'
    before = snapshot(site)
    page('A missing key blocks only the saved dedicated account', PLUGIN, 'available', default='smtp')
    page('Missing server functions block only the dedicated account', wpms['FIXTURE'] + KEYED,
         'available', default='smtp')
    form = page('Both methods can be configured with only one review form', PLUGIN + KEYED,
                'available', 'available', 'smtp')
    page('A paused plugin leaves the selected dedicated method independent', PAUSED + KEYED,
         'blocked', 'available', 'smtp', 'paused')
    check(snapshot(site) == before, 'Inspecting an unavailable login leaves its saved profile unchanged')
    assert wpms['submit'](site, form | dict(route='wordpress'), PLUGIN + KEYED) == 'saved'
    page('A configured alternative never enables a paused WordPress test', PAUSED + KEYED,
         'blocked', 'available', reason='paused')
    denied = PLUGIN + KEYED + """
        add_filter('map_meta_cap', static fn($caps,$cap) =>
            $cap === 'yt_news_test_transport' ? ['do_not_allow'] : $caps,99,2);
    """
    restricted = site.request('admin', wpms['PAGE'], early=denied, after=SCREEN)
    check(restricted.status == 200 and SAVE in Document(restricted.body).forms
          and wpms['FORM'] not in Document(restricted.body).forms and 'yt-news-mail-status' not in restricted.body,
          'Settings access without test permission reveals neither test status nor the form')
    held = site.request('admin', wpms['PAGE'], early=PLUGIN + KEYED + "define('YT_NEWS_RESTORE_HOLD',true);",
                        after=SCREEN)
    check(held.status == 200 and 'yt-news-mail-status' not in held.body and wpms['FORM'] not in Document(held.body).forms,
          'A restore hold hides the status and the review form')
    check(not wpms['captures'](site) and not (site.work / 'trial.json').exists(),
          'No native mail or WP Mail SMTP handoff during configuration checks')


if __name__ == '__main__':
    if len(sys.argv) != 3 or not __debug__:
        raise SystemExit('python3 tests/editor/mail-status.py CANDIDATE.zip wp-mail-smtp.4.11.0.zip')
    harness.DENY += ',dns_get_record'
    with harness.Site(plugin=sys.argv[1]) as fixture:
        wpms['load'](fixture, Path(sys.argv[2]))
        exercise(fixture)
