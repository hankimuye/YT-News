"""Download one private WordPress preview on desktop and touch Chromium, fully offline."""
import os
from pathlib import Path
from runpy import run_path
import sys
from urllib.parse import parse_qsl

# Exclude our own email.py while importing the standard library parser.
HERE = Path(__file__).resolve().parent
sys.path = [p for p in sys.path if Path(p).resolve() != HERE]
from email import policy
from email.parser import BytesParser
sys.path.insert(0, str(HERE))

from playwright.sync_api import expect, sync_playwright

from harness import Site
from roundtrip import check

settings = run_path(str(HERE / 'delivery-settings-browser.py'))
fixture, admin, URL = settings['fixture'], settings['admin'], settings['URL']


def exercise(browser, site, mobile):
    label = 'Dutch mobile' if mobile else 'English desktop'
    early = "define('CONCATENATE_SCRIPTS',false);" + (fixture['DUTCH'] if mobile else '')
    values = {'sender': 'Renée de Wit', 'from': 'garden+news@example.org', 'mailbox': 'reader@example.net'}
    captures = []

    def saved_settings():
        return site.request('admin', after="""echo json_encode([
            get_option('yt_news_delivery_v1', null), get_option('admin_email'), get_option('blogname')
        ]);""").json

    def intercept(route):
        req = route.request
        if req.method == 'GET' and req.url == URL:
            reply = site.request('admin', URL, early=early, after=settings['SCREEN'])
            assert reply.status == 200 and all(value not in reply.body for value in values.values())
            return route.fulfill(content_type='text/html', body=reply.body)
        if req.method == 'GET':
            return admin['intercept'](site, route)
        if req.method != 'POST' or req.url != fixture['POST']:
            return route.abort()
        fields = dict(parse_qsl(req.post_data, keep_blank_values=True))
        assert fields['action'] == 'yt_news_wordpress_preview' and values.items() <= fields.items()
        assert not {'route', 'username', 'password', 'campaign', 'reply'}.intersection(fields)
        reply = site.request('post', req.url, early=early, post=fields)
        headers = {key: reply.headers[key][-1].split(':', 1)[1].strip()
                   for key in ('content-type', 'content-disposition', 'cache-control')}
        assert reply.status == 200 and headers['content-type'].startswith('message/rfc822')
        assert 'attachment' in headers['content-disposition'] and 'no-store' in headers['cache-control']
        assert all(value not in str(reply.headers) for value in values.values())
        captures.append(reply.body.encode())
        return route.fulfill(headers=headers, body=captures[-1])

    before = saved_settings()
    with browser.new_context(viewport={'width': 390 if mobile else 1366, 'height': 844},
                             is_mobile=mobile, has_touch=mobile, accept_downloads=True, service_workers='block') as context:
        context.route('**/*', intercept)
        page = context.new_page()
        page.set_default_timeout(15000)
        page.goto(URL)
        assert page.evaluate("""() => ['common', 'forms', 'buttons'].every(
            id => document.getElementById(id + '-css')?.sheet?.cssRules.length > 0)""")
        expect(page.locator('#yt-news-delivery [name=route]')).to_have_value('wordpress')
        form = page.locator('#yt-news-wordpress-preview')
        names = ('Naam van de afzender', 'E-mailadres van de afzender', 'Testontvanger') if mobile else (
            'Sender name', 'Sender email', 'Test recipient')
        fields = [form.get_by_label(name, exact=True) for name in names]
        button = form.get_by_role('button', exact=True,
                                  name='Voorbeeld downloaden (.eml)' if mobile else 'Download preview (.eml)')

        def defaults():
            for field, value in zip(fields, ['YT News', 'news@example.invalid', 'preview@example.invalid']):
                expect(field).to_have_value(value)

        offline = page.locator('#yt-news-offline-checks > summary')
        offline.tap() if mobile else offline.click()
        defaults()
        expect(button).to_be_visible()
        check(not captures and all(control.evaluate("""el => {
            const rect = el.getBoundingClientRect();
            const panel = el.closest('#yt-news-delivery-settings').getBoundingClientRect();
            return rect.width > 0 && rect.height > 0 && rect.left >= Math.max(0, panel.left)
                && rect.right <= Math.min(innerWidth, panel.right);
        }""") for control in [*fields, button]), label + ' fits the translated WordPress preview controls')
        for field, value in zip(fields, values.values()):
            field.fill(value)
        with page.expect_download() as download:
            button.tap() if mobile else button.click()
        assert download.value.suggested_filename == 'yt-news-wordpress-preview.eml'
        data = download.value.path().read_bytes()
        msg = BytesParser(policy=policy.default.clone(raise_on_defect=True)).parsebytes(data)
        check(captures == [data] and page.url == URL and msg.get_all('To') == [values['mailbox']]
              and msg.get_all('Reply-To') == [values['from']] and len(msg.get_all('From', [])) == 1
              and len(msg['From'].addresses) == 1 and msg['From'].addresses[0].display_name == values['sender']
              and msg['From'].addresses[0].addr_spec == values['from'] and 'Cc' not in msg and 'Bcc' not in msg
              and msg.get_all('X-YT-News-Test') == ['capture-only'],
              label + ' downloads one private preview with the chosen sender, reply address and recipient')
        page.reload()
        defaults()
        check(captures == [data] and saved_settings() == before,
              label + ' reloads without personal details, repeated downloads or changes to mail settings')


if __name__ == '__main__':
    if len(sys.argv) != 2 or not __debug__ or os.getenv('YT_NEWS_DISPOSABLE') != 'yes':
        raise SystemExit('Use a disposable installation and supply the candidate ZIP')
    with sync_playwright() as pw:
        browser = pw.chromium.launch(executable_path=os.getenv('YT_NEWS_CHROMIUM', '/usr/bin/chromium'))
        try:
            for mobile in (False, True):
                with Site(plugin=sys.argv[1]) as site:
                    exercise(browser, site, mobile)
        finally:
            browser.close()
