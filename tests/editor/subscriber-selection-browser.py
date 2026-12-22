"""Save and reopen a real selection in disposable WordPress using a keyboard and a touch screen."""
from html import escape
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
admin = run_path(str(HERE / 'admin-tabs.py'))
fixture = run_path(str(HERE / 'recipient-review.py'))
HISTORY = admin['ADMIN'] + 'yt-news-campaigns'
SAVE = 'yt_news_save_subscribers'


def exercise(browser, site, mobile):
    data = fixture['setup'](site)
    label = 'Dutch mobile' if mobile else 'English desktop'
    width = 390 if mobile else 1366
    early = admin['EARLY'] + (admin['DUTCH'] if mobile else '')
    mailing = data['campaign']
    lists = sorted(data['lists'])
    private = [data[key][field] for key in ('first', 'pending', 'fresh', 'test') for field in ('id', 'email')]
    private.extend(data['tokens'])
    posts = []
    before = fixture['storage'](site)

    def intercept(route):
        req = route.request
        public = unquote_plus(req.url) + unquote_plus(req.post_data or '')
        assert not any(value in public for value in private), 'Private recipient data in a browser request'
        if req.method == 'POST' and req.url == BASE + '/wp-admin/admin-post.php':
            fields = dict(parse_qsl(req.post_data, keep_blank_values=True))
            assert not posts and fields['action'] == SAVE and fields['campaign'] == mailing
            assert fields['selection'] == ','.join(map(str, lists)) and fields['_wpnonce'] and fields['digest']
            posts.append(fields['request_id'])
            reply = site.request('post', req.url, post=fields, early=early)
            assert reply.status == 303 and reply.location.startswith(HISTORY + '&')
            assert param(reply.location, 'campaign') == mailing
            assert not any(value in unquote_plus(reply.location) for value in private)
            # Follow WordPress's destination as a new intercepted GET to keep it inside this fixture.
            refresh = '<meta http-equiv="refresh" content="0;url=' + escape(reply.location) + '">'
            return route.fulfill(content_type='text/html', body=refresh)
        if req.method != 'GET' or not req.url.startswith(BASE + '/'):
            assert not req.is_navigation_request() and 'yt_news_' not in public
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
            [root, ...root.querySelectorAll('a, button, bdi, dt, dd')].every(el => {
                const r = el.getBoundingClientRect();
                return !r.width || (r.left + scrollX >= -1 && r.right + scrollX <= width + 1 &&
                    (!el.clientWidth || el.scrollWidth <= el.clientWidth + 1));
            })""", width)

    def shot(panel, stage):
        if os.getenv('YTN_SHOTS'):
            path = Path(os.environ['YTN_SHOTS'])
            path.mkdir(exist_ok=True, parents=True)
            suffix = '-mobile' if mobile else '-desktop'
            panel.screenshot(path=path / ('selection-' + stage + suffix + '.png'))

    with browser.new_context(viewport={'width': width, 'height': 844}, is_mobile=mobile,
                             has_touch=mobile, service_workers='block') as context:
        context.route('**/*', intercept)
        page = context.new_page()
        page.set_default_timeout(12000)
        page.goto(HISTORY + '&campaign=' + mailing)
        choices = page.locator('#yt-news-review-audience')
        for key in lists:
            box = choices.locator('input[name="lists[]"][value="' + str(key) + '"]')
            box.tap() if mobile else box.press('Space')
            expect(box).to_be_checked()
        activate(choices.locator('button[name=subscriber_review]'))
        review = page.locator('#yt-news-subscriber-review')
        expect(review.locator('#ytn-eligible-count')).to_have_text('1')
        expect(review.locator('[data-eligible=yes]')).to_contain_text(data['first']['email'])
        save = page.locator('#yt-news-save-subscribers button')
        expect(save).to_have_accessible_name('Selectie opslaan' if mobile else 'Save selection')
        expect(page.locator('#yt-news-capture-audience')).to_have_count(0)
        check(fits(review) and fits(save) and not posts and before == fixture['storage'](site),
              label + ' offers one separate save after an unchanged read-only review')
        shot(review, 'review')
        activate(save)
        panel = page.locator('#yt-news-saved-subscribers')
        recheck = panel.locator('a[data-recheck]')
        latest = panel.locator('a[data-review-current]')

        def verify(status, counts, stage):
            expect(panel).to_be_visible()
            expect(page.locator('[data-status=' + status + ']')).to_be_visible()
            for key, n in zip(('saved', 'remaining', 'removed', 'added', 'changed'), counts, strict=True):
                expect(panel.locator('#ytn-' + key + '-count')).to_have_text(str(n))
            expect(recheck).to_have_accessible_name('Opnieuw controleren' if mobile else 'Check again')
            expect(latest).to_have_accessible_name('Huidige abonnees bekijken' if mobile else 'Review current subscribers')
            expect(panel.locator('form')).to_have_count(0)
            expect(page.locator('#yt-news-approve-rehearsal, #yt-news-capture-audience')).to_have_count(0)
            links = panel.locator('a').evaluate_all('links => links.map(a => a.href)')
            check(fits(panel) and posts == [param(page.url, 'subscriber_selection')]
                  and all(value not in unquote_plus(link) for link in links for value in private)
                  and all(value not in panel.inner_text() for value in private),
                  label + ' shows the ' + stage + ' summary for the original selection without approval controls')
            shot(panel, stage)

        verify('unchanged', [1, 1, 0, 0, 0], 'saved')
        saved = fixture['storage'](site)
        check(saved[1:] == before[1:], label + ' saves without scheduling a task or submitting mail')

        fixture['unsubscribe'](site, data['tokens'][0], 'list')
        partial = fixture['storage'](site)
        activate(recheck)
        verify('changed', [1, 1, 0, 0, 1], 'one-list-left')
        check(partial == fixture['storage'](site), label + ' flags a lost grant even with another list available')

        # One person leaves entirely and a different person confirms. The net total stays one.
        fixture['unsubscribe'](site, data['tokens'][1], 'all')
        private.append(fixture['confirm'](site, data['fresh']))
        changed = fixture['storage'](site)
        activate(recheck)
        verify('changed', [1, 0, 1, 1, 0], 'rechecked')
        check(changed == fixture['storage'](site), label + ' detects a replacement without adopting the newcomer')

        activate(panel.locator('a[data-change-lists]'))
        expect(choices).to_be_visible()
        recent = page.locator('a[data-subscriber-selection]')
        expect(recent).to_have_count(1)
        check(param(recent.get_attribute('href'), 'subscriber_selection') == posts[0]
              and all(value not in page.content() for value in private),
              label + ' links to the original selection without exposing subscriber records in history')
        activate(recent)
        verify('changed', [1, 0, 1, 1, 0], 'reopened')

        activate(latest)
        expect(review.locator('#ytn-eligible-count')).to_have_text('1')
        expect(review.locator('[data-eligible=yes]')).to_contain_text(data['fresh']['email'])
        expect(review.locator('[data-eligible=no]').filter(has_text=data['first']['email'])).to_have_count(1)
        expect(save).to_be_visible()
        check(len(posts) == 1 and changed == fixture['storage'](site) and fits(review),
              label + ' reviews current subscribers without overwriting the original selection or sending')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) != 2 or os.getenv('YT_NEWS_DISPOSABLE') != 'yes':
        raise SystemExit('python3 tests/editor/subscriber-selection-browser.py CANDIDATE.zip')
    with sync_playwright() as pw:
        browser = pw.chromium.launch(executable_path=os.getenv('YT_NEWS_CHROMIUM', '/usr/bin/chromium'))
        try:
            for mobile in (False, True):
                with OptInSite(plugin=sys.argv[1]) as site:
                    exercise(browser, site, mobile)
        finally:
            browser.close()
