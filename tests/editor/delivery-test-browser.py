"""Use the saved delivery method in the offline WordPress settings screen."""
import base64
from html import escape
import os
from pathlib import Path
from runpy import run_path
import secrets
import sys
from urllib.parse import parse_qsl

from playwright.sync_api import expect, sync_playwright

from harness import Site
from roundtrip import check

settings = run_path(str(Path(__file__).with_name('delivery-settings-browser.py')))
fixture, admin, URL = settings['fixture'], settings['admin'], settings['URL']


def exercise(browser, site, mobile):
    label = 'Dutch mobile' if mobile else 'English desktop'
    key = base64.b64encode(secrets.token_bytes(32)).decode()
    user, password = secrets.token_hex(12), secrets.token_hex(20)
    mailbox = secrets.token_hex(8) + '@example.invalid'
    early = f"define('YT_NEWS_SMTP_KEY','{key}');define('CONCATENATE_SCRIPTS',false);"
    if mobile:
        early += fixture['DUTCH']
    outcomes = ('test_wordpress', 'saved', 'test_smtp')
    pages = {name: URL + '&delivery_result=' + name for name in outcomes}
    posts = []

    def intercept(route):
        req = route.request
        if req.method == 'GET':
            if req.url.split('#')[0] not in (URL, *pages.values()):
                return admin['intercept'](site, route)
            reply = site.request('admin', req.url, early=early, after=settings['SCREEN'])
            assert reply.status == 200 and all(token not in reply.body for token in (user, password, key, mailbox))
            return route.fulfill(content_type='text/html', body=reply.body)
        if req.method != 'POST' or req.url != fixture['POST']:
            return route.abort()
        fields = dict(parse_qsl(req.post_data or '', keep_blank_values=True))
        outcome = outcomes[len(posts)]
        if outcome == 'saved':
            assert fields['action'] == 'yt_news_save_delivery' and fields['route'] == 'smtp'
        else:
            assert fields['action'] == 'yt_news_delivery_test' and fields['mailbox'] == mailbox
            assert not {'username', 'password'}.intersection(fields)
        reply = site.request('post', req.url, post=fields, early=early)
        assert reply.status == 303 and reply.location == pages[outcome] + '#yt-news-delivery-settings'
        posts.append(outcome)
        refresh = '<meta http-equiv="refresh" content="0;url=' + escape(reply.location) + '">'
        return route.fulfill(content_type='text/html', body=refresh)

    with browser.new_context(viewport={'width': 390 if mobile else 1366, 'height': 844},
                             is_mobile=mobile, has_touch=mobile, service_workers='block') as context:
        context.route('**/*', intercept)
        page = context.new_page()
        page.set_default_timeout(15000)
        page.goto(URL)
        panel = page.locator('#yt-news-delivery-settings')
        config = panel.locator('#yt-news-delivery')
        test = panel.locator('#yt-news-delivery-test')
        field = test.locator('[name=mailbox]')
        button = test.get_by_role('button', name='Lokale test uitvoeren' if mobile else 'Run local test', exact=True)
        notice = page.locator('#yt-news-delivery-result')

        def submit(control, outcome):
            with page.expect_response(lambda r: r.request.method == 'GET' and r.url.split('#')[0] == pages[outcome]):
                control.tap() if mobile else control.click()

        def run(method, name):
            expect(config.locator('[name=route]')).to_have_value(method)
            offline = page.locator('#yt-news-offline-checks > summary')
            offline.tap() if mobile else offline.click()
            expect(field).to_have_value('preview@example.invalid')
            expect(button).to_be_visible()
            check(all(control.evaluate("""el => {
                const r = el.getBoundingClientRect();
                const panel = el.closest('#yt-news-delivery-settings').getBoundingClientRect();
                return r.width > 0 && r.left >= Math.max(0, panel.left)
                    && r.right <= Math.min(innerWidth, panel.right);
            }""") for control in (field, button)), label + ' fits the ' + name + ' test controls')
            field.fill(mailbox)
            submit(button, 'test_' + method)
            expect(notice).to_be_visible()
            expect(notice).to_contain_text(name)
            expect(notice).to_contain_text('Er is geen e-mail verzonden.' if mobile else 'No email was sent.')
            page.reload()
            check(posts == list(outcomes[:1 if method == 'wordpress' else 3]),
                  label + ' reports one local ' + name + ' test and refresh does not repeat it')

        run('wordpress', 'WordPress')
        config.locator('[name=route]').select_option('smtp')
        if not config.locator('[name=username]').is_visible():
            summary = config.locator('summary')
            summary.tap() if mobile else summary.click()
        config.locator('[name=port]').select_option('465')
        config.locator('[name=username]').fill(user)
        config.locator('[name=password]').fill(password)
        submit(config.get_by_role('button'), 'saved')
        expect(config.locator('[name=route]')).to_have_value('smtp')
        page.reload()
        run('smtp', 'SMTP')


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
