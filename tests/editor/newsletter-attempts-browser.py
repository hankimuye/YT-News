"""Recover an interrupted simulation in offline Chromium on a disposable WordPress site."""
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

batch = run_path(str(Path(__file__).with_name('newsletter-batch-browser.py')))
admin, history, approval = batch['admin'], batch['history'], batch['approval']
queue, fixture, storage = batch['queue'], batch['fixture'], batch['storage']
PANEL, SIMULATE = batch['PANEL'], batch['ACTION']
CLOSE = 'yt_news_close_newsletter_attempts'

# Reject the result commit only after the first reader's intent is durable.
INTERRUPT = r"""
    add_action('admin_post_yt_news_simulate_newsletter_batch',static function () {
        add_filter('query',static function ($sql) {
            static $commits=0;
            if (trim($sql)==='COMMIT' && ++$commits===2) {
                touch(H_ROOT.'/tmp/result-lost');
                return '';
            }
            return $sql;
        });
    },1);
"""


def exercise(browser, site, mobile):
    label = 'Dutch mobile' if mobile else 'English desktop'
    width = 390 if mobile else 1366
    early = approval['CORE'] + admin['EARLY'] + (admin['DUTCH'] if mobile else '')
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
    original = storage(site)
    names = {CLOSE: 'Afsluiten zonder opnieuw te proberen' if mobile else 'Close without retry',
             SIMULATE: 'Volgende batch simuleren' if mobile else 'Simulate next batch'}

    def safe(value):
        decoded = unquote_plus(unescape(value))
        return all(item not in decoded for item in private)

    def intercept(route):
        req = route.request
        assert safe(req.url) and safe(req.post_data or ''), 'Reader data in browser request'
        if req.method == 'POST' and req.url == BASE + '/wp-admin/admin-post.php':
            fields = dict(parse_qsl(req.post_data, keep_blank_values=True))
            assert fields['action'] == (SIMULATE, CLOSE, SIMULATE)[len(posts)]
            posts.append(fields)
            reply = approval['post'](site, fields, early + (INTERRUPT if len(posts) == 1 else ''))
            assert safe(str(reply.headers)) and safe(reply.body)
            if len(posts) == 1:
                assert reply.status == 409 and (site.work / 'tmp' / 'result-lost').is_file()
                return route.fulfill(status=409, content_type='text/html', body=reply.body)
            assert reply.status == 303 and reply.location.startswith(history + '&')
            assert param(reply.location, 'campaign') == campaign and reply.location.endswith(PANEL)
            refresh = '<meta http-equiv="refresh" content="0;url=' + escape(reply.location) + '">'
            return route.fulfill(content_type='text/html', body=refresh)
        if req.method != 'GET' or not req.url.startswith(BASE + '/'):
            assert not req.is_navigation_request()
            return route.abort()
        if req.url.split('&', 1)[0] == history:
            reply = site.request('admin', req.url, early=early, after=admin['SCREEN'])
            assert reply.status == 200 and not reply.location
            assert safe(str(reply.headers)) and safe(reply.body)
            return route.fulfill(content_type='text/html', body=reply.body)
        if urlsplit(req.url).path.endswith('.php'):
            return route.abort()
        return asset(site, route)

    with browser.new_context(viewport={'width': width, 'height': 844}, is_mobile=mobile,
                             has_touch=mobile, service_workers='block') as context:
        context.route('**/*', intercept)
        page = context.new_page()
        page.set_default_timeout(15000)
        page.goto(url)
        batch['open_advanced'](page, mobile)
        panel = page.locator('#yt-news-newsletter-receipt').locator(PANEL)
        simulate = panel.locator(batch['FORM'])
        close = panel.locator('#' + CLOSE.replace('_', '-'))

        def totals(held, simulated, uncertain, closed):
            counts = dict(count=2, held=held, simulated=simulated, skipped=0, uncertain=uncertain, closed=closed)
            for key, value in counts.items():
                expect(panel).to_have_attribute('data-' + key, str(value))
            expect(panel).to_have_attribute('data-attempted', str(uncertain + closed + simulated))
            if uncertain:
                expect(panel.get_by_role('alert')).to_be_visible()
                expect(panel.locator('dl dt').last).to_have_text('Uitkomst onzeker' if mobile else 'Uncertain')
            if closed:
                expect(panel.locator('dl dt').last).to_have_text('Afgesloten' if mobile else 'Closed')
            expect(panel.locator('dl dd')).to_have_text(['2', str(held), str(simulated), '0'] +
                                                        [str(v) for v in (uncertain, closed) if v])
            expect(simulate).to_have_count(int(held > 0 and not uncertain))
            expect(close).to_have_count(int(uncertain > 0))
            expect(panel.locator('[data-simulation-complete]')).to_have_count(int(not held and not uncertain))
            assert safe(page.content()) and approval['approvals'](site) == [decision]
            assert original[1:] == storage(site)[1:] and (site.work / 'approval-trial.json').read_text() == '[]'
            assert panel.evaluate("""(root, width) => innerWidth === width &&
                [root, ...root.querySelectorAll('button, p, dt, dd, strong')].every(el => {
                    const r = el.getBoundingClientRect();
                    return !r.width || (r.left + scrollX >= -1 && r.right + scrollX <= width + 1 &&
                        (!el.clientWidth || el.scrollWidth <= el.clientWidth + 1));
                })""", width), 'Recovery controls overflow the viewport'

        def submit(action):
            form = close if action == CLOSE else simulate
            fields = form.evaluate('form => Object.fromEntries(new FormData(form))')
            assert set(fields) == {'action', 'campaign', 'digest', 'revision', '_wpnonce'}
            assert fields['campaign'] == campaign and fields['digest'] == data['digest'] and fields['_wpnonce']
            assert fields['action'] == action and re.fullmatch('[a-f0-9]{64}', fields['revision'])
            button = form.get_by_role('button', name=names[action], exact=True)
            expect(button).to_be_visible()
            with page.expect_response(lambda response: response.request.method == 'POST') as pending:
                button.tap() if mobile else button.press('Enter')
            assert pending.value.status == (409 if len(posts) == 1 else 200) and posts[-1] == fields
            return fields

        totals(2, 0, 0, 0)
        first = submit(SIMULATE)
        page.goto(url)
        batch['open_advanced'](page, mobile)
        totals(1, 0, 1, 0)
        blocked = storage(site)
        page.reload()
        batch['open_advanced'](page, mobile)
        totals(1, 0, 1, 0)
        check(approval['post'](site, first, early).status == 409 and storage(site) == blocked,
              label + ' reopens an interrupted attempt without replaying it or starting the next reader')

        fields = close.evaluate('form => Object.fromEntries(new FormData(form))')
        restricted = site.request('admin', url, early=early + denied, after=admin['SCREEN'])
        modified = ('0' if fields['revision'][0] != '0' else '1') + fields['revision'][1:]
        check(restricted.status == 200 and CLOSE not in restricted.body
              and approval['post'](site, fields, early + denied).status == 403
              and approval['post'](site, fields | {'revision': modified}, early).status == 403
              and approval['post'](site, fields | {'_wpnonce': first['_wpnonce']}, early).status == 403
              and storage(site) == blocked,
              label + ' requires delivery permission and a signature for the exact recovery action')

        assert submit(CLOSE) == fields
        totals(1, 0, 0, 1)
        closed = storage(site)
        check(closed != blocked and approval['post'](site, fields, early).status == 409
              and approval['post'](site, first, early).status == 409 and storage(site) == closed,
              label + ' closes only the uncertain attempt and rejects both old forms')
        resumed = submit(SIMULATE)
        totals(0, 1, 0, 1)
        finished = storage(site)
        page.reload()
        totals(0, 1, 0, 1)
        check(approval['post'](site, resumed, early).status == 409 and storage(site) == finished
              and len({post['revision'] for post in posts}) == 3,
              label + ' completes only the untouched reader and preserves the closed result without sending mail')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) != 2 or os.getenv('YT_NEWS_DISPOSABLE') != 'yes':
        raise SystemExit('python3 tests/editor/newsletter-attempts-browser.py CANDIDATE.zip')
    with sync_playwright() as pw:
        browser = pw.chromium.launch(executable_path=os.getenv('YT_NEWS_CHROMIUM', '/usr/bin/chromium'))
        try:
            for mobile in (False, True):
                with OptInSite(plugin=sys.argv[1]) as site:
                    exercise(browser, site, mobile)
        finally:
            browser.close()
