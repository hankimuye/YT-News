"""Check an approved newsletter in offline Chromium. All mail and requests stay local."""
from html import escape, unescape
import os
from pathlib import Path
from runpy import run_path
import sys
from urllib.parse import parse_qsl, unquote_plus, urlsplit

from playwright.sync_api import expect, sync_playwright

from harness import BASE
from navigation import intercept as asset
from opt_in_site import OptInSite
from roundtrip import check, param

HERE = Path(__file__).resolve().parent
screens = run_path(str(HERE / 'newsletter-batch-browser.py'))
simulation = run_path(str(HERE / 'newsletter-batch.py'))
admin, history = screens['admin'], screens['history']
approval, state = simulation['approval'], simulation['messages']['state']
PANEL = '#yt-news-delivery-readiness'
FORM = '#yt-news-check-delivery-readiness'
ACTION = 'yt_news_check_delivery_readiness'
CHECKS = {'approval', 'audience', 'delivery', 'messages', 'queue', 'automatic', 'limits'}


def exercise(browser, site, mobile):
    label = 'Dutch mobile' if mobile else 'English desktop'
    width = 390 if mobile else 1366
    early = approval['CORE'] + admin['EARLY'] + (admin['DUTCH'] if mobile else '')
    early += "add_filter('pre_option_show_avatars', '__return_zero');"
    data = approval['setup'](site)
    simulation['prepare'](site, data)
    decision, = approval['approvals'](site)
    campaign = data['campaign']
    url = history + '&campaign=' + campaign
    private = approval['private'](data) + ['yt_news_unsubscribe#', 'yt_news_confirm_subscription#']
    posts, external = [], []

    def safe(value):
        decoded = unquote_plus(unescape(value))
        return all(item not in decoded for item in private)

    def intercept(route):
        req = route.request
        assert safe(req.url) and safe(req.post_data or ''), 'Subscriber data in a browser request'
        if not req.url.startswith(BASE + '/'):
            external.append(req.resource_type)
            return route.abort()
        if req.method == 'POST' and req.url == BASE + '/wp-admin/admin-post.php':
            fields = dict(parse_qsl(req.post_data, keep_blank_values=True))
            assert set(fields) == {'action', 'campaign', 'digest', '_wpnonce'}
            assert fields['action'] == ACTION and fields['campaign'] == campaign
            assert fields['digest'] == data['digest'] and fields['_wpnonce']
            reply = approval['post'](site, fields, early)
            assert reply.status == 303 and reply.location.startswith(history + '&') and reply.location.endswith(PANEL)
            assert param(reply.location, 'campaign') == campaign and param(reply.location, 'readiness_check')
            assert safe(str(reply.headers)) and safe(reply.body)
            posts.append(reply.location)
            refresh = '<meta http-equiv="refresh" content="0;url=' + escape(reply.location) + '">'
            return route.fulfill(content_type='text/html', body=refresh)
        if req.method != 'GET':
            assert not req.is_navigation_request()
            return route.abort()
        if req.url.split('&', 1)[0] == history:
            reply = site.request('admin', req.url, early=early, after=admin['SCREEN'])
            assert reply.status == 200 and not reply.location
            assert safe(str(reply.headers)) and safe(reply.body), 'Subscriber data in the readiness response'
            assert (site.work / 'approval-trial.json').read_text() == '[]'
            return route.fulfill(content_type='text/html', body=reply.body)
        if urlsplit(req.url).path.endswith('.php'):
            return route.abort()
        return asset(site, route)

    with browser.new_context(viewport={'width': width, 'height': 844}, is_mobile=mobile,
                             has_touch=mobile, service_workers='block') as context:
        context.route('**/*', intercept)
        page = context.new_page()
        page.set_default_timeout(15000)
        receipt = page.locator('#yt-news-newsletter-receipt')
        panel = receipt.locator(PANEL)
        button = panel.locator(FORM).get_by_role('button', exact=True, name=(
            'Verzendgereedheid controleren' if mobile else 'Check delivery readiness'))
        rows = panel.locator('[data-check]')
        passed = 'Lokale controles geslaagd' if mobile else 'Local checks passed'
        attention = 'Actie nodig' if mobile else 'Action needed'

        def unchanged(original):
            assert safe(page.content()) and safe(page.url) and not external
            assert panel.evaluate("""(root, width) => innerWidth === width &&
                document.documentElement.scrollWidth <= width + 1 &&
                [root, ...root.querySelectorAll('[data-check],button,p,strong,a,dd,dt')].every(el => {
                    const r = el.getBoundingClientRect();
                    return !r.width || (r.left + scrollX >= -1 && r.right + scrollX <= width + 1 &&
                        (!el.clientWidth || el.scrollWidth <= el.clientWidth + 1));
                })""", width), 'Readiness panel overflows the viewport'
            return original == state(site) and approval['approvals'](site) == [decision]

        def blank():
            expect(button).to_be_visible()
            expect(rows).to_have_count(0)
            assert panel.get_attribute('data-readiness') is None
            expect(panel).not_to_contain_text(passed)

        def result(clean):
            expect(panel).to_have_attribute('data-readiness', 'passed' if clean else 'attention')
            expect(panel.get_by_role('status')).to_have_text(passed if clean else attention)
            expect(panel).to_contain_text('Groepsverzending is uitgeschakeld.' if mobile
                                          else 'Bulk sending is disabled.')
            if clean:
                expect(panel.locator('[data-result="pass"]')).to_have_count(len(CHECKS))
            if not clean:
                expect(panel).not_to_contain_text(passed)
            expect(rows).to_have_count(len(CHECKS))
            assert set(rows.evaluate_all('nodes => nodes.map(n => n.dataset.check)')) == CHECKS
            for row in rows.all():
                expect(row).to_be_visible()
                assert row.get_attribute('data-result') and row.inner_text().strip()

        before = state(site)
        page.goto(url + PANEL)
        expect(page.locator(PANEL)).to_be_visible()  # The fragment opens the native disclosure.
        blank()
        check(not posts and unchanged(before), label + ' opens a saved approval without starting a readiness check')

        button.tap() if mobile else button.press('Enter')
        result(False)
        expect(panel.locator('[data-check="queue"]')).to_have_attribute('data-result', 'waiting')
        expect(receipt.locator(screens['PANEL'])).to_have_attribute('data-held', '1')
        check(posts == [page.url] and unchanged(before),
              label + ' checks the held queue without simulating the reader or scheduling mail')

        # Another operator completes the one-reader simulation. Revisit the same signed report.
        initial = simulation['call'](site, data, 'status')
        ok, done, _ = simulation['batch'](site, data, initial)
        assert ok and done['simulated'] == 1 and done['held'] == 0 and done['attempted'] == 1
        completed = state(site)
        page.reload()
        result(True)
        expect(panel.locator('[data-check="messages"] dd')).to_have_text(
            'Gecontroleerde e-mails in HTML en platte tekst · 1. Afmeldlinks · 2.' if mobile
            else 'Emails checked in HTML and plain text · 1. Unsubscribe links · 2.')
        expect(receipt.locator('[data-simulation-complete]')).to_be_visible()
        check(posts == [page.url] and completed != before and unchanged(completed),
              label + ' refreshes all seven local checks after one simulation without repeating the form submission')

        token = param(page.url, 'readiness_check')
        page.goto(page.url.replace(token, token + 'x'))
        blank()
        check(len(posts) == 1 and unchanged(completed),
              label + ' hides the previous passing result when the check link has changed')

        approval['fixture']['unsubscribe'](site, data['tokens'][0], 'list')
        withdrawn = state(site)
        page.goto(posts[0])
        result(False)
        expect(receipt).to_have_attribute('data-current', 'no')
        expect(panel.locator('[data-check="audience"]')).to_have_attribute('data-result', 'changed')
        check(posts == [page.url] and withdrawn != completed and unchanged(withdrawn),
              label + ' revisits a passing report after withdrawal and flags changed consent without exposing the reader')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) != 2 or os.getenv('YT_NEWS_DISPOSABLE') != 'yes':
        raise SystemExit('YT_NEWS_DISPOSABLE=yes python3 tests/editor/newsletter-readiness-browser.py CANDIDATE.zip')
    with sync_playwright() as pw:
        browser = pw.chromium.launch(executable_path=os.getenv('YT_NEWS_CHROMIUM', '/usr/bin/chromium'))
        try:
            for mobile in (False, True):
                with OptInSite(plugin=sys.argv[1]) as site:
                    exercise(browser, site, mobile)
        finally:
            browser.close()
