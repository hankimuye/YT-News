"""Submit the delivery form in offline Chromium with the real WordPress styles."""
import base64
import os
from pathlib import Path
from runpy import run_path
import secrets
import sys
from urllib.parse import parse_qsl

from playwright.sync_api import expect, sync_playwright

from harness import BASE, Site
from roundtrip import check

fixture = run_path(str(Path(__file__).with_name('recovery-browser.py')))
admin = fixture['admin']
URL = BASE + '/wp-admin/admin.php?page=yt-news-settings'
SCREEN = admin['HEAD'] + r'\YTNews\VisitorContact::settings();' + admin['END']


def exercise(browser, site, dutch, mobile):
    label = ('Dutch' if dutch else 'English') + (' mobile' if mobile else ' desktop')
    key = base64.b64encode(secrets.token_bytes(32)).decode()
    user, password = secrets.token_hex(12), secrets.token_hex(20)
    early = f"define('YT_NEWS_SMTP_KEY','{key}');define('CONCATENATE_SCRIPTS',false);"
    if dutch:
        early += fixture['DUTCH']
    saved = URL + '&delivery_result=saved'
    posts = []

    def intercept(route):
        request = route.request
        if request.method == 'GET' and request.url.split('#')[0] in (URL, saved):
            reply = site.request('admin', request.url, early=early, after=SCREEN)
            assert reply.status == 200 and all(token not in reply.body for token in (user, password, key))
            return route.fulfill(content_type='text/html', body=reply.body)
        if request.method == 'GET':
            return admin['intercept'](site, route)
        if request.method != 'POST' or request.url != fixture['POST']:
            return route.abort()
        fields = dict(parse_qsl(request.post_data, keep_blank_values=True))
        assert fields['operation'] == 'save' and fields['action'] == 'yt_news_save_delivery'
        reply = site.request('post', request.url, post=fields, early=early)
        assert reply.status == 303 and reply.location == saved + '#yt-news-delivery-settings'
        posts.append(fields['route'])
        return route.fulfill(content_type='text/html', body='<meta http-equiv="refresh" content="0;url=' + saved + '">')

    with browser.new_context(viewport={'width':390 if mobile else 1366, 'height':844},
                             is_mobile=mobile, has_touch=mobile, service_workers='block') as context:
        context.route('**/*', intercept)
        page = context.new_page()
        page.set_default_timeout(10000)
        page.goto(URL)
        panel = page.locator('#yt-news-delivery-settings')
        form = panel.locator('#yt-news-delivery')
        method = form.get_by_label('Standaard voor nieuwe campagnes' if dutch else 'Default for new campaigns')
        summary = form.locator('summary')
        save = form.get_by_role('button', name='Verzendinstellingen opslaan' if dutch else 'Save delivery settings')
        expect(panel.locator('h2')).to_have_text('E-mailverzending' if dutch else 'Email delivery')
        expect(summary).to_have_text('SMTP-testinstellingen' if dutch else 'SMTP test settings')
        expect(method).to_have_value('wordpress')
        method.select_option('smtp')
        summary.tap() if mobile else summary.click()
        controls = panel.locator('input:not([type=hidden]), select, button')
        check(not posts and controls.evaluate_all("""elements => elements.length >= 5 && elements.every(el => {
            const rect = el.getBoundingClientRect();
            const parent = el.closest('section').getBoundingClientRect();
            return rect.width > 0 && rect.left >= Math.max(0, parent.left)
                && rect.right <= Math.min(innerWidth, parent.right);
        })"""), label + ' offers translated controls that fit the delivery panel')
        form.locator('[name=port]').select_option('465')
        username = form.locator('[name=username]')
        secret = form.locator('input[type=password]')
        form.locator('[name=host]').fill('smtp.example.org')
        username.fill(user)
        secret.fill(password)
        with page.expect_response(lambda r: r.request.method == 'GET' and r.url == saved):
            save.tap() if mobile else save.click()
        expect(panel.locator('.notice-success')).to_be_visible()
        page.reload()
        expect(method).to_have_value('smtp')
        expect(form.locator('[name=port]')).to_have_value('465')
        expect(form.locator('[name=host]')).to_have_value('smtp.example.org')
        check(posts == ['smtp'] and not username.input_value() and not secret.input_value(),
              label + ' saves the new default once and reloads without the login')


if __name__ == '__main__':
    if len(sys.argv) != 2 or not __debug__ or os.getenv('YT_NEWS_DISPOSABLE') != 'yes':
        raise SystemExit('Use a disposable installation and supply the candidate ZIP')
    with sync_playwright() as pw:
        browser = pw.chromium.launch(executable_path=os.getenv('YT_NEWS_CHROMIUM', '/usr/bin/chromium'))
        try:
            for dutch in (False, True):
                for mobile in (False, True):
                    with Site(plugin=sys.argv[1]) as site:
                        exercise(browser, site, dutch, mobile)
        finally:
            browser.close()
