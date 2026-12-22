"""Simulate queued newsletters in an isolated WordPress site through offline Chromium."""
from html import escape, unescape
import os
from pathlib import Path
import re
from runpy import run_path
import sys
from urllib.parse import parse_qsl, unquote_plus, urlsplit

from playwright.sync_api import expect, sync_playwright

from harness import BASE
from navigation import intercept as asset
from opt_in_site import OptInSite, trial
from roundtrip import check, param
from worker import utc

HERE = Path(__file__).resolve().parent
queue = run_path(str(HERE/'newsletter-queue.py'))
screens = run_path(str(HERE/'newsletter-approval-browser.py'))
admin, history = screens['admin'], screens['HISTORY']
open_advanced = screens['open_advanced']
approval, fixture = queue['approval'], queue['fixture']
storage = approval['storage']
PANEL = '#yt-news-delivery-queue'
FORM = '#yt-news-simulate-newsletter-batch'
ACTION = 'yt_news_simulate_newsletter_batch'


def exercise(browser, site, mobile):
    label = 'Dutch mobile' if mobile else 'English desktop'
    width = 390 if mobile else 1366
    early = approval['CORE'] + admin['EARLY'] + (admin['DUTCH'] if mobile else '')
    # The fixture records four confirmation handoffs at the same instant.
    # Use those attempts to fill a lower host limit, without fabricating a queue row.
    early += "define('YT_NEWS_ATTEMPTS_PER_MINUTE', 4);"
    early += "add_filter('pre_option_show_avatars', '__return_zero');"  # Keep Gravatar offline.
    denied = trial['DENY'].replace('CAP', 'yt_news_operate_delivery')
    data = approval['setup'](site)
    campaign = data['campaign']
    data['tokens'].append(fixture['confirm'](site, data['fresh']))
    data['selection'] = approval['save'](site, campaign, data['lists'], expected=2)
    queue['approve'](site, data)
    assert queue['call'](site, data, 'initialize') and queue['call'](site, data, 'prepare')
    decision, = approval['approvals'](site)
    private = approval['private'](data) + ['yt_news_unsubscribe#', 'yt_news_confirm_subscription#']
    url = history + '&campaign=' + campaign
    posts = []
    external = []

    def safe(value):
        decoded = unquote_plus(unescape(value))
        return all(item not in decoded for item in private)

    def intercept(route):
        req = route.request
        assert safe(req.url) and safe(req.post_data or ''), 'Reader data in browser request'
        if not req.url.startswith(BASE + '/'):
            external.append(req.resource_type)
            return route.abort()
        if req.method == 'POST' and req.url == BASE + '/wp-admin/admin-post.php':
            fields = dict(parse_qsl(req.post_data, keep_blank_values=True))
            assert fields['action'] == ('yt_news_check_newsletter_queue' if posts else ACTION)
            assert fields['campaign'] == campaign and fields['digest'] == data['digest'] and fields['_wpnonce']
            posts.append(fields)
            reply = approval['post'](site, fields, early)
            assert reply.status == 303 and reply.location.startswith(history + '&')
            assert param(reply.location, 'campaign') == campaign and reply.location.endswith(PANEL)
            assert safe(str(reply.headers)) and safe(reply.body)
            refresh = '<meta http-equiv="refresh" content="0;url=' + escape(reply.location) + '">'
            return route.fulfill(content_type='text/html', body=refresh)
        if req.method != 'GET':
            assert not req.is_navigation_request()
            return route.abort()
        if req.url.split('&', 1)[0] == history:
            reply = site.request('admin', req.url, early=early, after=admin['SCREEN'])
            assert reply.status == 200 and not reply.location
            assert safe(str(reply.headers)) and safe(reply.body), 'Reader data in simulation receipt'
            return route.fulfill(content_type='text/html', body=reply.body)
        if urlsplit(req.url).path.endswith('.php'):
            return route.abort()
        return asset(site, route)

    with browser.new_context(viewport={'width': width, 'height': 844}, is_mobile=mobile,
                             has_touch=mobile, service_workers='block') as context:
        context.route('**/*', intercept)
        page = context.new_page()
        page.set_default_timeout(15000)
        before = storage(site)
        prepared = site.now
        page.goto(url + PANEL)
        panel = page.locator('#yt-news-newsletter-receipt').locator(PANEL)
        expect(panel).to_be_visible()  # Navigating to the fragment opens the native disclosure.
        batch = panel.locator(FORM)
        done = panel.locator('[data-simulation-complete]')

        def totals(held, simulated, skipped, checked=None):
            expect(panel).to_have_attribute('data-checked-at', utc(site.now if checked is None else checked))
            counts = dict(count=2, held=held, simulated=simulated, skipped=skipped)
            for name, value in counts.items():
                expect(panel).to_have_attribute('data-' + name, str(value))
            expect(panel.locator('dl dd')).to_have_text([str(v) for v in counts.values()])
            assert safe(page.content()) and approval['approvals'](site) == [decision]
            assert (site.work/'approval-trial.json').read_text() == '[]'
            assert panel.evaluate("""(root, width) => innerWidth === width &&
                document.documentElement.scrollWidth <= width + 1 &&
                [root, ...root.querySelectorAll('button, p, dt, dd, strong, a')].every(el => {
                    const r = el.getBoundingClientRect();
                    return !r.width || (r.left + scrollX >= -1 && r.right + scrollX <= width + 1 &&
                        (!el.clientWidth || el.scrollWidth <= el.clientWidth + 1));
                })""", width), 'Simulation overflows the viewport'

        wait = panel.locator('[data-delivery-wait]')
        refresh = panel.locator('a[data-delivery-refresh]')
        update = panel.locator('#yt-news-check-newsletter-queue button')
        for elapsed in (0, 59):
            if elapsed:
                site.now = prepared + elapsed
                page.reload()
            totals(2, 0, 0, prepared)
            expect(wait).to_be_visible()
            expect(wait).to_have_attribute('data-delivery-wait', str(60 - elapsed))
            expect(wait).to_contain_text('Probeer het opnieuw vanaf' if mobile else 'Try again at')
            expect(refresh).to_be_visible()
            expect(update).to_be_enabled()
            expect(update).to_be_visible()
            expect(batch).to_have_count(0)
            expect(done).to_have_count(0)
        target = refresh.evaluate('link => link.href')
        check(target.startswith(history + '&') and target.endswith(PANEL) and param(target, 'campaign') == campaign
              and safe(target) and not external and not posts and before == storage(site),
              label + ' shows the retry time and keeps Check queue available throughout the pause')

        site.now = prepared + 60
        refresh.tap() if mobile else refresh.press('Enter')
        button = batch.get_by_role('button', name='Volgende batch simuleren' if mobile else 'Simulate next batch',
                                   exact=True)
        expect(button).to_be_visible()
        expect(wait).to_have_count(0)
        expect(refresh).to_have_count(0)
        expect(done).to_have_count(0)
        totals(2, 0, 0, prepared)
        fields = batch.evaluate('form => Object.fromEntries(new FormData(form))')
        check(set(fields) == {'action', 'campaign', 'digest', 'revision', '_wpnonce'}
              and re.fullmatch('[a-f0-9]{64}', fields['revision']) and fields['action'] == ACTION
              and not external and not posts and before == storage(site),
              label + ' refresh at 60 seconds restores one signed batch without running it')
        blocked = site.request('admin', url, early=early + denied, after=admin['SCREEN'])
        modified = ('0' if fields['revision'][0] != '0' else '1') + fields['revision'][1:]
        check(blocked.status == 200 and FORM[1:] not in blocked.body
              and approval['post'](site, fields, early + denied).status == 403
              and approval['post'](site, fields | {'revision': modified}, early).status == 403
              and approval['post'](site, fields | {'_wpnonce': ''}, early).status == 403
              and before == storage(site), label + ' blocks missing operating rights, altered revision and invalid nonce')

        # Keep the original form open while one person leaves one list and the other leaves the site.
        fixture['unsubscribe'](site, data['tokens'][0], 'list')
        fixture['unsubscribe'](site, data['tokens'][2], 'all')
        changed = storage(site)
        site.now += 60
        button.tap() if mobile else button.press('Enter')
        totals(0, 1, 1)
        expect(batch).to_have_count(0)
        expect(done).to_be_visible()
        expect(done).to_contain_text('Wachtrij verwerkt.' if mobile else 'Queue complete.')
        finished = storage(site)
        check(posts == [fields] and changed != finished and changed[1:] == finished[1:],
              label + ' simulates the surviving permission and skips a global withdrawal without mail or scheduling')
        page.reload()
        totals(0, 1, 1)
        replay = approval['post'](site, fields, early)
        check(replay.status == 409 and safe(replay.body) and safe(str(replay.headers))
              and posts == [fields] and finished == storage(site),
              label + ' refresh and replay cannot run the completed batch twice')

        fixture['unsubscribe'](site, data['tokens'][1], 'list')
        withdrawn = storage(site)
        site.now += 60
        update.tap() if mobile else update.press('Enter')
        totals(0, 1, 1)
        expect(batch).to_have_count(0)
        expect(done).to_be_visible()
        check(len(posts) == 2 and not external and withdrawn[1:] == storage(site)[1:],
              label + ' preserves simulation history after the last permission is withdrawn')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) != 2 or os.getenv('YT_NEWS_DISPOSABLE') != 'yes':
        raise SystemExit('python3 tests/editor/newsletter-batch-browser.py CANDIDATE.zip')
    with sync_playwright() as pw:
        browser = pw.chromium.launch(executable_path=os.getenv('YT_NEWS_CHROMIUM', '/usr/bin/chromium'))
        try:
            for mobile in (False, True):
                with OptInSite(plugin=sys.argv[1]) as site:
                    exercise(browser, site, mobile)
        finally:
            browser.close()
