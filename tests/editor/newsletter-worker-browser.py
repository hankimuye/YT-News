"""Control a simulated mailing from the WordPress receipt in offline, disposable Chromium."""
from datetime import datetime, timedelta, timezone
from html import escape, unescape
import os
from pathlib import Path
from runpy import run_path
import sys
from urllib.parse import parse_qsl, unquote_plus, urlsplit

from playwright.sync_api import expect, sync_playwright

from audience import run
from harness import BASE
from navigation import intercept as asset
from opt_in_site import OptInSite
from roundtrip import check, param

HERE = Path(__file__).resolve().parent
worker = run_path(str(HERE / 'newsletter-worker.py'))
screens = run_path(str(HERE / 'newsletter-batch-browser.py'))
admin, history, PANEL = screens['admin'], screens['history'], screens['PANEL']
events, rows = worker['events'], worker['rows']
START, PAUSE = worker['START'], worker['PAUSE']


def exercise(browser, site, mobile):
    label = 'Dutch mobile' if mobile else 'English desktop'
    width = 390 if mobile else 1366
    early = worker['CORE'] + admin['EARLY'] + (admin['DUTCH'] if mobile else '')
    early += "add_filter('pre_option_show_avatars', '__return_zero');"
    # Check the displayed site time independently of the browser and the PHP host.
    early += "add_filter('pre_option_timezone_string', static fn() => 'Asia/Kathmandu');"
    zone = timezone(timedelta(hours=5, minutes=45))
    data = worker['prepared'](site)
    site.now = run(site, 'echo json_encode(time());') + 600
    campaign = data['campaign']
    url = history + '&campaign=' + campaign
    decision = worker['approval']['approvals'](site)
    before = rows(site, data)
    posts, external = [], []
    expected = [START, PAUSE, START]

    def safe(value):
        decoded = unquote_plus(unescape(value))
        return all(item not in decoded for item in (
            'person-00', '20000000-0000-4000-8000-', 'yt_news_unsubscribe#', 'yt_news_confirm_subscription#'))

    def intercept(route):
        req = route.request
        assert safe(req.url) and safe(req.post_data or ''), 'Reader data in browser request'
        if not req.url.startswith(BASE + '/'):
            external.append(req.resource_type)
            return route.abort()
        if req.method == 'POST' and req.url == BASE + '/wp-admin/admin-post.php':
            fields = dict(parse_qsl(req.post_data, keep_blank_values=True))
            action = expected[len(posts)]
            keys = {'action', 'campaign', 'digest', 'generation', '_wpnonce'}
            if action == START:
                keys.add('revision')
            assert set(fields) == keys and fields['action'] == action.replace('-', '_')
            assert fields['campaign'] == campaign and fields['digest'] == data['digest'] and fields['_wpnonce']
            posts.append(fields)
            reply = worker['post'](site, fields, early)
            assert worker['redirected'](reply, data) and reply.location.startswith(history + '&')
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
            assert (site.work/'approval-trial.json').read_text() == '[]'
            return route.fulfill(content_type='text/html', body=reply.body)
        if urlsplit(req.url).path.endswith('.php'):
            return route.abort()
        return asset(site, route)

    with browser.new_context(viewport={'width': width, 'height': 844}, is_mobile=mobile,
                             has_touch=mobile, service_workers='block') as context:
        context.route('**/*', intercept)
        page = context.new_page()
        page.set_default_timeout(15000)
        page.goto(url + PANEL)
        expect(page.locator(PANEL)).to_be_visible()  # The fragment opens the native disclosure.
        panel = page.locator('#yt-news-newsletter-receipt').locator(PANEL)
        auto = panel.locator('[data-newsletter-automatic]')
        start = auto.locator('#' + START + ' button')
        pause = auto.locator('#' + PAUSE + ' button')
        refresh = auto.locator('a[data-automatic-refresh]')
        manual = panel.locator('#' + worker['MANUAL'] + ' button')
        recheck = panel.locator('#' + worker['RECHECK'] + ' button')
        complete = panel.locator('[data-simulation-complete]')

        def activate(control):
            expect(control).to_be_visible()
            control.tap() if mobile else control.press('Enter')

        def totals(held, simulated):
            expect(panel).to_have_attribute('data-held', str(held))
            expect(panel).to_have_attribute('data-simulated', str(simulated))
            expect(panel.locator('dl dd')).to_have_text(['22', str(held), str(simulated), '0'])
            assert not external and safe(page.content())
            assert panel.evaluate("""(root, width) => innerWidth === width &&
                document.documentElement.scrollWidth <= width + 1 &&
                [root, ...root.querySelectorAll('button, p, dt, dd, strong, a')].every(el => {
                    const r = el.getBoundingClientRect();
                    return !r.width || (r.left + scrollX >= -1 && r.right + scrollX <= width + 1 &&
                        (!el.clientWidth || el.scrollWidth <= el.clientWidth + 1));
                })""", width), 'Automatic controls overflow the viewport'

        def running(due):
            expect(auto).to_have_attribute('data-newsletter-automatic', 'running')
            expect(auto).to_have_attribute('data-automatic-next', str(due))
            local = datetime.fromtimestamp(due, zone).strftime('%H:%M:%S UTC+05:45')
            expect(auto.get_by_role('status')).to_contain_text(local)
            expect(pause).to_have_text('Automatische simulatie pauzeren' if mobile else 'Pause automatic simulation')
            expect(refresh).to_have_text('Voortgang vernieuwen' if mobile else 'Refresh progress')
            for control in (start, manual, recheck, complete):
                expect(control).to_have_count(0)

        def refresh_progress():
            target = refresh.evaluate('link => link.href')
            assert target.startswith(history + '&') and target.endswith(PANEL)
            assert param(target, 'campaign') == campaign and target != page.url
            activate(refresh)
            page.wait_for_url(target)

        expect(auto).to_have_attribute('data-newsletter-automatic', 'idle')
        expect(start).to_have_text('Automatische simulatie starten' if mobile else 'Start automatic simulation')
        expect(manual).to_be_visible()
        expect(recheck).to_be_visible()
        expect(pause).to_have_count(0)
        totals(22, 0)
        check(not posts and not events(site) and rows(site, data) == before,
              label + ' opens a held queue with manual and automatic controls without scheduling it')

        activate(start)
        due = site.now + 60
        running(due)
        totals(22, 0)
        scheduled, = events(site)
        assert scheduled[0] == due
        refresh_progress()
        running(due)
        totals(22, 0)
        check(len(posts) == 1 and events(site) == [scheduled] and rows(site, data) == before,
              label + ' shows the next check in site time and refreshes without processing a batch')

        site.now = due
        worker['tick'](site, scheduled[1])
        partial = rows(site, data)
        refresh_progress()
        running(due + 60)
        totals(2, 20)
        activate(pause)
        expect(auto).to_have_attribute('data-newsletter-automatic', 'paused')
        expect(auto).to_have_attribute('data-automatic-reason', 'manual')
        expect(start).to_have_text('Automatische simulatie hervatten' if mobile else 'Resume automatic simulation')
        # The first batch consumed all 20 attempts in this minute. Scheduling a future
        # check remains available, while an immediate manual batch must stay hidden.
        expect(panel.locator('[data-delivery-wait]')).to_have_attribute('data-delivery-wait', '60')
        expect(manual).to_have_count(0)
        expect(recheck).to_be_visible()
        expect(refresh).to_have_count(0)
        expect(pause).to_have_count(0)
        totals(2, 20)
        check(len(posts) == 2 and not events(site) and rows(site, data) == partial,
              label + ' pauses after 20 readers and retains the two readers on hold')

        site.now += 60
        activate(start)
        running(site.now + 60)
        totals(2, 20)
        resumed, = events(site)
        assert resumed[0] == site.now + 60 and resumed[1] != scheduled[1]
        assert rows(site, data) == partial
        site.now = resumed[0]
        worker['tick'](site, resumed[1])
        refresh_progress()
        expect(complete).to_contain_text('Wachtrij verwerkt.' if mobile else 'Queue complete.')
        expect(auto).to_have_count(0)
        expect(manual).to_have_count(0)
        totals(0, 22)
        check(len(posts) == 3 and not events(site) and worker['approval']['approvals'](site) == decision,
              label + ' resumes once and shows completion without mail or a remaining event')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) != 2 or os.getenv('YT_NEWS_DISPOSABLE') != 'yes':
        raise SystemExit('python3 tests/editor/newsletter-worker-browser.py CANDIDATE.zip')
    with sync_playwright() as pw:
        browser = pw.chromium.launch(executable_path=os.getenv('YT_NEWS_CHROMIUM', '/usr/bin/chromium'))
        try:
            for mobile in (False, True):
                with OptInSite(plugin=sys.argv[1]) as site:
                    exercise(browser, site, mobile)
        finally:
            browser.close()
