"""Use the private recipient review through registered WordPress screens with no network or delivery."""
import os
from pathlib import Path
from runpy import run_path
import sys
from urllib.parse import parse_qs, unquote, urlsplit

from playwright.sync_api import expect, sync_playwright

from harness import BASE
from navigation import intercept as asset
from opt_in_site import OptInSite
from roundtrip import check

HERE = Path(__file__).resolve().parent
admin = run_path(str(HERE / 'admin-tabs.py'))
fixture = run_path(str(HERE / 'recipient-review.py'))
HISTORY = admin['ADMIN'] + 'yt-news-campaigns'


def exercise(browser, site, data, mobile):
    label = 'Dutch mobile' if mobile else 'English desktop'
    width = 390 if mobile else 1366
    early = admin['EARLY'] + (admin['DUTCH'] if mobile else '')
    selected = sorted(str(i) for i in data['lists'])
    eligible = [data['first']['email']]
    excluded = [data[key]['email'] for key in ('pending', 'fresh', 'long')]
    private = eligible + excluded + [data['test']['email']]
    before = fixture['storage'](site)
    forbidden = []

    def intercept(route):
        req = route.request
        if any(email in unquote(req.url) for email in private):
            forbidden.append('address in request')
            return route.abort()
        if req.method != 'GET' or not req.url.startswith(BASE + '/'):
            if req.is_navigation_request() or 'yt_news_' in (req.post_data or ''):
                forbidden.append('unexpected submission')
            return route.abort()
        if req.url.split('&', 1)[0] == HISTORY:
            reply = site.request('admin', req.url, early=early, after=admin['SCREEN'])
            assert reply.status == 200 and not reply.location
            return route.fulfill(content_type='text/html', body=reply.body)
        if urlsplit(req.url).path.endswith('.php'):
            return route.abort()
        return asset(site, route)

    def activate(control):
        control.tap() if mobile else control.press('Enter')

    def fits(panel):
        return panel.evaluate("""(root, width) => innerWidth === width &&
            [root, ...root.querySelectorAll('a, button, [data-eligible], bdi, td, th')].every(el => {
                const r = el.getBoundingClientRect();
                return !r.width || (r.left + scrollX >= -1 && r.right + scrollX <= width + 1 &&
                    (!el.clientWidth || el.scrollWidth <= el.clientWidth + 1));
            })""", width)

    def shot(panel, stage):
        if os.getenv('YTN_SHOTS'):
            path = Path(os.environ['YTN_SHOTS'])
            path.mkdir(exist_ok=True, parents=True)
            suffix = '-mobile' if mobile else '-desktop'
            panel.screenshot(path=path / ('recipients-' + stage + suffix + '.png'))

    with browser.new_context(viewport={'width': width, 'height': 844}, is_mobile=mobile,
                             has_touch=mobile, service_workers='block') as context:
        context.route('**/*', intercept)
        page = context.new_page()
        page.set_default_timeout(12000)
        page.goto(HISTORY + '&campaign=' + data['campaign'])
        choices = page.locator('#yt-news-review-audience')
        submit = choices.locator('button[name=subscriber_review]')
        rehearsal = choices.locator('button[name=audience_review]')
        expect(submit).to_have_accessible_name('Abonnees controleren' if mobile else 'Review subscribers')
        expect(rehearsal).to_be_visible()
        boxes = [choices.locator('input[name="lists[]"][value="' + key + '"]') for key in selected]
        for box in boxes:
            expect(box).not_to_be_checked()
            box.tap() if mobile else box.press('Space')
            expect(box).to_be_checked()
        check(fits(choices) and all(email not in page.content() for email in private),
              label + ' offers separate subscriber and rehearsal actions before revealing addresses')
        shot(choices, 'choose')
        activate(submit)
        panel = page.locator('#yt-news-subscriber-review')
        yes, no = (panel.locator('[data-eligible=' + key + ']') for key in ('yes', 'no'))

        def verify(view):
            expect(panel).to_be_visible()
            shown = (eligible if view != 'excluded' else []) + (excluded if view != 'eligible' else [])
            expect(yes).to_have_count(0 if view == 'excluded' else len(eligible))
            expect(no).to_have_count(0 if view == 'eligible' else len(excluded))
            expect(panel.locator('#ytn-eligible-count')).to_have_text('1')
            query = parse_qs(urlsplit(page.url).query)
            lists = [value for key, values in query.items() if key.startswith('lists[') for value in values]
            assert sorted(lists) == selected and query['subscriber_review'] == ['1']
            assert query['campaign'] == [data['campaign']] and 'audience_review' not in query
            expect(page.locator('#yt-news-capture-audience')).to_have_count(0)
            content = page.content()
            text = panel.inner_text()
            urls = panel.locator('a').evaluate_all('links => links.map(a => a.href)')
            check(fits(panel) and all(text.count(email) == 1 if email in shown else email not in content
                                       for email in private)
                  and all(email not in unquote(url) for url in urls for email in private)
                  and not forbidden, label + ' fits the ' + view + ' view and keeps addresses out of links')

        verify('all')
        expect(yes).to_contain_text(eligible[0])
        check(all(data[key]['title'] in yes.inner_text() for key in ('first', 'second')),
              label + ' counts an overlapping subscriber once and shows both qualifying lists')
        shot(panel, 'all')
        for view in ('eligible', 'excluded', 'all'):
            activate(panel.locator('a[data-filter=' + view + ']'))
            verify(view)
        activate(panel.locator('a[data-change-lists]'))
        expect(choices).to_be_visible()
        for box in boxes:
            expect(box).to_be_checked()
        check(all(email not in page.content() for email in private),
              label + ' restores both checkboxes without retaining the recipient details')
        activate(rehearsal)
        expect(page.locator('#yt-news-capture-audience')).to_be_visible()
        expect(panel).to_have_count(0)
        check(not forbidden and all(email not in page.content() for email in private)
              and fixture['storage'](site) == before,
              label + ' keeps rehearsal review separate without changing records, scheduled events or mail')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) != 2 or os.getenv('YT_NEWS_DISPOSABLE') != 'yes':
        raise SystemExit('python3 tests/editor/recipient-review-browser.py CANDIDATE.zip')
    with OptInSite(plugin=sys.argv[1]) as site, sync_playwright() as pw:
        data = fixture['setup'](site)
        data['long'] = fixture['add'](site, data['lists'][0], 'garden' * 10 + '@example.org')
        browser = pw.chromium.launch(executable_path=os.getenv('YT_NEWS_CHROMIUM', '/usr/bin/chromium'))
        try:
            for mobile in (False, True):
                exercise(browser, site, data, mobile)
        finally:
            browser.close()
