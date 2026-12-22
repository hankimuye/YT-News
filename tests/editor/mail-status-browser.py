"""Read the saved mail method and its alternative in an offline WordPress admin session."""
import os
from pathlib import Path
from runpy import run_path
import sys
from urllib.parse import urlsplit

from playwright.sync_api import expect, sync_playwright

from harness import BASE, Site
from navigation import intercept as asset
from roundtrip import check

HERE = Path(__file__).resolve().parent
admin = run_path(str(HERE / 'admin-tabs.py'))
URL = admin['ADMIN'] + 'yt-news-settings'
RECORDER = (HERE / 'wordpress-trial-fixture.php').read_text().removeprefix('<?php')


def exercise(browser, site, mobile):
    width, label = (390, 'Dutch mobile') if mobile else (1366, 'English desktop')
    early = admin['EARLY'] + (admin['DUTCH'] if mobile else '')
    blocked = False
    posts = []

    def intercept(route):
        req = route.request
        if req.method != 'GET':
            posts.append(req.method)
            return route.abort()
        if req.url == URL:
            # Retain the fixture's pre_wp_mail hold for the second visit.
            setup = early if blocked else early + RECORDER
            reply = site.request('admin', URL, early=setup, after=admin['SCREEN'])
            assert reply.status == 200
            return route.fulfill(content_type='text/html', body=reply.body)
        if not req.url.startswith(BASE + '/') or urlsplit(req.url).path.endswith('.php'):
            return route.abort()
        return asset(site, route)

    with browser.new_context(viewport={'width': width, 'height': 844}, is_mobile=mobile,
                             has_touch=mobile, service_workers='block') as context:
        context.route('**/*', intercept)
        page = context.new_page()
        page.set_default_timeout(15000)
        page.goto(URL)
        panel = page.locator('#yt-news-delivery-settings')
        status = panel.locator('#yt-news-mail-status')
        saved = status.locator('[data-default=yes][data-method=wordpress]')
        other = status.locator('details#yt-news-other-method')
        alternate = other.locator('[data-default=no][data-method=smtp][data-status=blocked]')
        selector = panel.locator('#yt-news-route')
        form = panel.locator('#yt-news-wordpress-trial')

        def fits():
            return status.evaluate("""(el, width) => {
                const box = el.getBoundingClientRect();
                return innerWidth === width && box.width > 0 && box.left + scrollX >= -1 &&
                    box.right + scrollX <= width + 1 && el.scrollWidth <= el.clientWidth + 1;
            }""", width)

        def shot(state):
            if os.getenv('YTN_SHOTS'):
                folder = Path(os.environ['YTN_SHOTS'])
                folder.mkdir(exist_ok=True, parents=True)
                panel.screenshot(path=folder / ('mail-status-' + state + ('-mobile.png' if mobile else '-desktop.png')))

        expect(saved).to_be_visible()
        expect(saved).to_have_attribute('data-status', 'available')
        expect(selector).to_have_value('wordpress')
        expect(form).to_have_count(1)
        expect(alternate).to_have_count(1)
        expect(alternate).to_be_hidden()
        original = saved.inner_text()
        check('WordPress' in original and fits(), label + ' shows the saved method before expanding the alternative')
        shot('default')
        summary = other.locator('summary')
        summary.tap() if mobile else summary.press('Enter')
        expect(alternate).to_be_visible()
        expect(selector).to_have_value('wordpress')
        check('SMTP' in alternate.inner_text() and fits() and not posts,
              label + ' opens the separate SMTP check without submitting settings')
        shot('expanded')
        selector.select_option('smtp')
        expect(selector).to_have_value('smtp')
        expect(saved).to_have_attribute('data-status', 'available')
        check(saved.inner_text() == original and not posts, label + ' keeps the saved method until changes are saved')

        blocked = True
        page.goto(URL)
        expect(selector).to_have_value('wordpress')
        expect(saved).to_have_attribute('data-status', 'blocked')
        expect(saved.get_by_text('pre_wp_mail')).to_be_visible()
        expect(form).to_have_count(0)
        check(fits(), label + ' explains the hold without opening the test')
        check(not posts and not (site.work / 'trial.json').exists(), label + ' makes no posts or mail attempts')
        shot('blocked')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) != 2 or os.getenv('YT_NEWS_DISPOSABLE') != 'yes':
        raise SystemExit('python3 tests/editor/mail-status-browser.py CANDIDATE.zip')
    with Site(plugin=sys.argv[1]) as site, sync_playwright() as pw:
        browser = pw.chromium.launch(executable_path=os.getenv('YT_NEWS_CHROMIUM', '/usr/bin/chromium'))
        try:
            for mobile in (False, True):
                exercise(browser, site, mobile)
        finally:
            browser.close()
