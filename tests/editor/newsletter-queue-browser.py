"""Prepare and recheck a held queue through WordPress in offline Chromium."""
from html import escape, unescape
import os
from pathlib import Path
from runpy import run_path
import sys
from urllib.parse import parse_qsl, unquote_plus, urlsplit

from playwright.sync_api import expect, sync_playwright

from harness import BASE
from navigation import intercept as asset
from opt_in_site import OptInSite, trial
from roundtrip import check, param
from worker import utc

fixture = run_path(str(Path(__file__).with_name('newsletter-approval-browser.py')))
admin, approval, history = fixture['admin'], fixture['approval'], fixture['HISTORY']
storage = approval['storage']
QUEUE = '#yt-news-delivery-queue'
BUTTONS = {'init': ('Set up delivery queue', 'Verzendwachtrij instellen'),
           'prepare': ('Prepare delivery queue', 'Verzendwachtrij voorbereiden'),
           'check': ('Check queue', 'Wachtrij controleren')}


def exercise(browser, site, mobile):
    label = 'Dutch mobile' if mobile else 'English desktop'
    width = 390 if mobile else 1366
    early = approval['CORE'] + admin['EARLY'] + (admin['DUTCH'] if mobile else '')
    data = approval['setup'](site)
    campaign = data['campaign']
    approval['initialize'](site, data)
    form = approval['form'](site, data)
    assert approval['posted_to_review'](approval['post'](site, form), data)
    decision, = approval['approvals'](site)
    private = approval['private'](data) + ['yt_news_unsubscribe#', 'yt_news_confirm_subscription#']
    posts = []

    def safe(value):
        decoded = unquote_plus(unescape(value))
        return all(item not in decoded for item in private)

    def intercept(route):
        req = route.request
        assert safe(req.url) and safe(req.post_data or ''), 'Subscriber data in browser request'
        if req.method == 'POST' and req.url == BASE + '/wp-admin/admin-post.php':
            fields = dict(parse_qsl(req.post_data, keep_blank_values=True))
            step = ('init', 'prepare', 'check', 'check')[len(posts)]
            assert set(fields) == {'action', 'campaign', 'digest', '_wpnonce'}
            assert fields['action'] == f'yt_news_{step}_newsletter_queue'
            assert fields['campaign'] == campaign and fields['digest'] == form['digest'] and fields['_wpnonce']
            posts.append(fields)
            reply = approval['post'](site, fields, early)
            assert reply.status == 303 and reply.location.startswith(history + '&')
            assert param(reply.location, 'campaign') == campaign and reply.location.endswith(QUEUE)
            assert safe(str(reply.headers)) and safe(reply.body)
            # Follow WordPress's redirect without letting Chromium contact any external host.
            refresh = '<meta http-equiv="refresh" content="0;url=' + escape(reply.location) + '">'
            return route.fulfill(content_type='text/html', body=refresh)
        if req.method != 'GET' or not req.url.startswith(BASE + '/'):
            assert not req.is_navigation_request()
            return route.abort()
        if req.url.split('&', 1)[0] == history:
            reply = site.request('admin', req.url, early=early, after=admin['SCREEN'])
            assert reply.status == 200 and not reply.location
            assert safe(str(reply.headers)) and safe(reply.body), 'Subscriber details in queue response'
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
        page.goto(history + '&campaign=' + campaign)
        fixture['open_advanced'](page, mobile)
        receipt = page.locator('#yt-news-newsletter-receipt')
        panel = receipt.locator(QUEUE)

        def control(step):
            expect(panel.locator(f'#yt-news-{step}-newsletter-queue')).to_be_visible()
            pending = step == 'check' and panel.get_attribute('data-held') == '1'
            expect(panel.locator('form')).to_have_count(3 if pending else 1)
            expect(panel.locator('#yt-news-start-newsletter-simulation')).to_have_count(1 if pending else 0)
            expect(panel.locator('#yt-news-simulate-newsletter-batch')).to_have_count(int(pending))
            button = panel.locator(f'#yt-news-{step}-newsletter-queue').get_by_role(
                'button', name=BUTTONS[step][int(mobile)], exact=True)
            expect(button).to_be_visible()
            assert panel.evaluate("""(root, width) => innerWidth === width &&
                [root, ...root.querySelectorAll('button, p, dt, dd, strong')].every(el => {
                    const r = el.getBoundingClientRect();
                    return !r.width || (r.left + scrollX >= -1 && r.right + scrollX <= width + 1 &&
                        (!el.clientWidth || el.scrollWidth <= el.clientWidth + 1));
                })""", width), 'Queue overflows the viewport'
            return button

        def submit(step):
            button = control(step)
            button.tap() if mobile else button.press('Enter')

        def totals(held):
            expect(panel).to_have_attribute('data-checked-at', utc(site.now))
            expect(panel.locator('dl dd')).to_have_text(['1', str(held), '0', str(1 - held)])
            for key, value in {'count': 1, 'held': held, 'simulated': 0, 'skipped': 1 - held}.items():
                expect(panel).to_have_attribute('data-' + key, str(value))
            control('check')
            assert safe(page.content()) and approval['approvals'](site) == [decision]
            assert (site.work / 'approval-trial.json').read_text() == '[]'

        control('init')
        check(not posts and storage(site) == before, label + ' offers queue setup without creating work on load')
        submit('init')
        control('prepare')
        empty = storage(site)
        check(len(posts) == 1 and empty[1:] == before[1:] and panel.get_attribute('data-count') is None,
              label + ' returns to the approved mailing after one-time setup without preparing or scheduling')
        submit('prepare')
        totals(1)
        prepared = storage(site)
        check(len(posts) == 2 and prepared != empty and prepared[1:] == before[1:],
              label + ' holds one entry for two subscriptions without scheduling or sending')
        page.reload()
        totals(1)
        site.now += 60
        replay = approval['post'](site, posts[1], early)
        check(len(posts) == 2 and replay.status == 303 and storage(site) == prepared,
              label + ' refresh and replay preserve the same queue and original check time')

        denied = trial['DENY'].replace('CAP', 'yt_news_control_campaigns')
        check(approval['post'](site, posts[1], early + denied).status == 403
              and approval['post'](site, posts[1] | {'_wpnonce': ''}, early).status == 403
              and storage(site) == prepared, label + ' rejects a revoked permission and a missing signature')
        private.append(approval['fixture']['confirm'](site, data['fresh']))
        for step, held in enumerate((1, 0)):
            approval['fixture']['unsubscribe'](site, data['tokens'][step], 'list')
            changed = storage(site)
            page.reload()
            expect(receipt).to_have_attribute('data-current', 'no')
            expect(panel.locator('dl dd')).to_have_text(['1', '1', '0', '0'])
            assert storage(site) == changed
            site.now += 60
            submit('check')
            totals(held)
            check(len(posts) == 3 + step and storage(site)[1:] == changed[1:],
                  label + (' keeps the remaining original permission and excludes the new signup' if held
                           else ' skips the reader after the last withdrawal without substituting a new reader'))


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) != 2 or os.getenv('YT_NEWS_DISPOSABLE') != 'yes':
        raise SystemExit('python3 tests/editor/newsletter-queue-browser.py CANDIDATE.zip')
    with sync_playwright() as pw:
        browser = pw.chromium.launch(executable_path=os.getenv('YT_NEWS_CHROMIUM', '/usr/bin/chromium'))
        try:
            for mobile in (False, True):
                with OptInSite(plugin=sys.argv[1]) as site:
                    exercise(browser, site, mobile)
        finally:
            browser.close()
