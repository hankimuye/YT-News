"""Exercise the subscriber directory and privacy links in disposable, offline WordPress."""
import os
from pathlib import Path
from runpy import run_path
import sys
from urllib.parse import parse_qsl, urlsplit

from playwright.sync_api import expect, sync_playwright

from audience import SERVICE
from harness import BASE, Site
from navigation import intercept as asset
from roundtrip import check

shell = run_path(str(Path(__file__).with_name('admin-tabs.py')))
DIRECTORY = shell['ADMIN'] + 'yt-news-subscribers'
SEED = SERVICE + r"""
    if ($f->initialize() !== true || $s->initialize() !== true
        || $f->create_list('December', '', wp_generate_uuid4()) !== true
        || $s->create('reader@example.org') !== true || $s->create('test@example.invalid') !== true) {
        throw new RuntimeException('Subscriber setup failed');
    }
    echo json_encode($s->subscriber_count());
"""


def exercise(browser, site, mobile):
    label = 'Dutch mobile' if mobile else 'English desktop'
    early = shell['EARLY'] + (shell['DUTCH'] if mobile else '')
    types = [('real', 'reader@example.org', 'Echt adres' if mobile else 'Real address'),
             ('test', 'test@example.invalid', 'Testadres' if mobile else 'Test address')]

    def intercept(route):
        req = route.request
        if not req.url.startswith(BASE + '/'):
            return route.abort()
        if req.url == DIRECTORY or req.url.startswith(DIRECTORY + '&'):
            post = None
            if req.method == 'POST' and req.url == DIRECTORY:
                post = dict(parse_qsl(req.post_data, keep_blank_values=True))
                assert 'yt_news_search' in post and 'action' not in post
            elif req.method != 'GET':
                return route.abort()
            reply = site.request('admin', req.url, post=post, early=early, after=shell['SCREEN'])
            assert reply.status == 200
            return route.fulfill(content_type='text/html', body=reply.body)
        if req.method != 'GET' or urlsplit(req.url).path.endswith('.php'):
            return route.abort()
        return asset(site, route)

    def activate(control):
        control.tap() if mobile else control.click()

    with browser.new_context(viewport={'width': 390 if mobile else 1366, 'height': 844},
                             is_mobile=mobile, has_touch=mobile, service_workers='block') as context:
        context.route('**/*', intercept)
        page = context.new_page()
        page.set_default_timeout(12000)
        rows = page.locator('.ytn-directory tbody tr')
        choices = page.locator('#yt-news-address-type')
        profile = page.locator('.ytn-profile')

        def layout(name):
            area = page.locator('.ytn-subscribers')
            expect(area).to_be_visible()
            if os.getenv('YTN_SHOTS'):
                path = Path(os.environ['YTN_SHOTS'])
                path.mkdir(exist_ok=True, parents=True)
                area.screenshot(path=path / (name + ('-mobile' if mobile else '-desktop') + '.png'))
            check(area.evaluate("""el => {
                const width = document.documentElement.clientWidth;
                return el.scrollWidth <= el.clientWidth + 1 &&
                  [...el.querySelectorAll('input, select, button, a, table')].every(node => {
                    const r = node.getBoundingClientRect();
                    return !r.width || (r.left + scrollX >= -1 && r.right + scrollX <= width + 1);
                  });
            }"""), label + ' keeps ' + name + ' controls in bounds')

        for kind, address, badge in types:
            page.goto(DIRECTORY)
            expect(rows).to_have_count(2)
            expect(choices.locator('option[value=real]')).to_have_text('Echte adressen' if mobile else 'Real addresses')
            expect(choices.locator('option[value=test]')).to_have_text('Testadressen' if mobile else 'Test addresses')
            if kind == 'real':
                for _, mailbox, text in types:
                    expect(rows.filter(has_text=mailbox)).to_contain_text(text)
                layout('subscribers')
            choices.select_option(kind)
            activate(page.locator('.ytn-subscriber-filters button[type=submit]'))
            expect(rows).to_have_count(1)
            expect(choices).to_have_value(kind)
            expect(rows).to_contain_text(badge)
            expect(rows.locator('a').first).to_have_text(address)
            check(page.url == DIRECTORY, label + ' filters ' + kind + ' addresses without putting an email in the URL')
            activate(rows.locator('a').first)
            expect(profile.locator('.ytn-header h2')).to_have_text(address)
            expect(profile.locator('.ytn-status.unverified')).to_be_visible()
            expect(profile).to_contain_text(badge)
            expect(profile.locator('#yt-news-list')).to_be_visible()
            consent = profile.locator('a[href*="page=yt-news-local-consent"]')
            tests = profile.locator('a[href*="page=yt-news-consent-test"]')
            check(consent.count() == tests.count() == int(kind == 'test'),
                  label + ' exposes the consent tab and test tools only on test records (' + kind + ')')
            layout('subscriber-' + kind)
            activate(profile.locator('a[href*="view=privacy"]'))
            expect(profile.locator('a[href*="page=yt-news-privacy"]')).to_be_visible()
            check(profile.locator('input[value=yt_news_sub_export]').count() == int(kind == 'test'),
                  label + ' offers privacy requests and reserves direct JSON downloads for tests (' + kind + ')')
            if kind == 'real':
                layout('subscriber-privacy')


if __name__ == '__main__':
    if len(sys.argv) != 2 or not __debug__ or os.getenv('YT_NEWS_DISPOSABLE') != 'yes':
        raise SystemExit('Use a disposable installation and supply the candidate ZIP')
    with Site(plugin=sys.argv[1]) as site, sync_playwright() as pw:
        assert site.request('admin', after=SEED).json == 2
        browser = pw.chromium.launch(executable_path=os.getenv('YT_NEWS_CHROMIUM', '/usr/bin/chromium'))
        try:
            for mobile in (False, True):
                exercise(browser, site, mobile)
        finally:
            browser.close()
