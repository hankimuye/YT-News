"""Confirm an approved group in offline Chromium. Only the private WordPress recorder receives mail."""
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

group = run_path(str(Path(__file__).with_name('newsletter-group-browser.py')))
single, admin, fits = group['single'], group['admin'], group['fits']
HISTORY, POST = group['HISTORY'], group['POST']
START, SEND = 'yt_news_prepare_group_delivery', 'yt_news_send_group'
LOOKUP = 'yt_news_group_results'
REPORT = admin['ADMIN'] + 'yt-news-activity'
PANEL = '#' + single['PANEL']


def exercise(browser, site, mobile):
    label = 'Dutch mobile Advanced' if mobile else 'English desktop Easy'
    locale = admin['DUTCH'] if mobile else ''
    early = single['CORE'] + admin['EARLY'] + locale + "add_filter('pre_option_show_avatars','__return_zero');"
    mode = 'advanced' if mobile else 'easy'
    assert run(site, "update_user_meta(get_current_user_id(),'yt_news_interface_mode','" + mode + "');"
               "echo json_encode(\\YTNews\\InterfaceMode::advanced());") == mobile
    data = single['prepare'](site, 2)
    site.now = run(site, 'echo json_encode(time());') + 3601
    # Enter the addresses in the opposite order to the frozen subscriber positions.
    people = sorted(('fresh', 'first'), key=lambda k:data[k]['id'], reverse=True)
    chosen = [data[k]['email'] for k in people]
    url = HISTORY + '&campaign=' + data['campaign']
    private = single['approval']['private'](data) + ['yt_news_unsubscribe#', 'yt_news_confirm_subscription#']
    recorder = site.work / 'approval-trial.json'
    posts, calls, external = [], [], []

    def safe(value, visible=False):
        decoded = unquote_plus(unescape(str(value)))
        return all(v not in decoded for v in private if not visible or v not in chosen)

    def intercept(route):
        req = route.request
        assert safe(req.url) and safe(req.headers) and data['digest'] not in req.url
        if not req.url.startswith(BASE + '/'):
            external.append(req.resource_type)
            return route.abort()
        if req.method == 'POST' and req.url == POST:
            fields = dict(parse_qsl(req.post_data, keep_blank_values=True))
            action = fields['action']
            assert fields['campaign'] == data['campaign'] and fields['_wpnonce']
            if action == LOOKUP:
                assert len(calls) == 2 and fields['state'] and safe(req.post_data)
            else:
                assert action in (START, SEND) and not calls and fields['digest'] == data['digest']
            if action == START:
                assert fields['emails'].splitlines() == chosen and 'ack' not in fields and safe(req.post_data, True)
            elif action == SEND:
                assert fields['ack'] == 'yes' and 'emails' not in fields and 'email' not in fields and safe(req.post_data)
            posts.append(action)
            reply, submitted = single['post'](site, fields, early=locale)
            assert safe(reply.headers) and not reply.stderr
            if action == SEND:
                assert single['redirected'](reply, data) and [item['to'] for item in submitted] == chosen
                assert safe(reply.body) and reply.location.startswith(HISTORY + '&')
                calls.extend(submitted)
                # Follow the actual validated redirect target with an intercepted, read-only navigation.
                refresh = '<meta http-equiv="refresh" content="0;url=' + escape(reply.location) + '">'
                return route.fulfill(content_type='text/html', body=refresh)
            assert reply.status == 200 and not reply.location and not submitted and safe(reply.body, True)
            headers = {k: reply.headers[k][-1].split(':', 1)[1].strip() for k in
                       ('cache-control', 'referrer-policy', 'content-security-policy', 'x-frame-options')}
            assert 'private' in headers['cache-control'] and 'no-store' in headers['cache-control']
            assert "default-src 'none'" in headers['content-security-policy']
            assert headers['referrer-policy'] == 'no-referrer' and headers['x-frame-options'] == 'DENY'
            return route.fulfill(content_type='text/html', headers=headers, body=reply.body)
        assert safe(req.post_data or '')
        if req.method != 'GET':
            assert not req.is_navigation_request()
            return route.abort()
        if req.url.split('#', 1)[0].split('&', 1)[0] in (HISTORY, REPORT):
            before = recorder.read_bytes()
            reply = site.request('admin', req.url, early=early, after=admin['SCREEN'])
            assert reply.status == 200 and not reply.location and safe(reply.headers) and safe(reply.body)
            assert recorder.read_bytes() == before
            return route.fulfill(content_type='text/html', body=reply.body)
        if urlsplit(req.url).path.endswith('.php'):
            return route.abort()
        return asset(site, route)

    def activate(control, key='Enter'):
        expect(control).to_be_visible(timeout=25000)
        control.tap() if mobile else control.press(key)

    width = 390 if mobile else 1366
    with browser.new_context(viewport={'width':width, 'height':844}, is_mobile=mobile, has_touch=mobile,
                             java_script_enabled=mobile, service_workers='block', offline=True) as context:
        context.route('**/*', intercept)
        page = context.new_page()
        page.set_default_timeout(25000)
        details = page.locator('details#yt-news-group-delivery')
        summary = details.locator('summary')
        start = details.locator('#yt-news-prepare-group-delivery')
        emails = start.locator('textarea[name=emails]')
        review = start.get_by_role('button')
        main = page.get_by_role('main')
        confirm = main.locator('#yt-news-send-group')
        ack = confirm.get_by_role('checkbox')
        send = confirm.get_by_role('button')
        cancel = main.get_by_role('link')
        panel = page.locator(PANEL)
        page.goto(url)
        expect(page.locator('.ytn-tabs a[aria-current=page]')).to_have_text('Campagnes' if mobile else 'Newsletters')
        expect(summary).to_have_text('Naar een kleine groep verzenden' if mobile else 'Send to a small group')
        expect(start).to_be_hidden()
        for attempt in range(2):
            if not details.evaluate('d => d.open'):
                activate(summary)
            expect(emails).to_be_visible()
            expect(emails).to_have_value('')
            expect(emails).to_have_attribute('autocomplete', 'off')
            assert emails.evaluate('el => !!el.labels.length && el.required && el.maxLength >= 1000 * 254 + 999')
            if not attempt:
                activate(review)
                expect(emails).to_be_focused()
                check(not posts and fits(details) and emails.evaluate('el => el.validity.valueMissing'),
                      label + ' starts with a closed group option and requires addresses before preparing')
            emails.fill('\n'.join(chosen))
            activate(review)
            expect(send).to_be_visible(timeout=25000)
            expect(main.locator('li bdi')).to_have_text(chosen)
            for field in ('subject', 'sender', 'from', 'reply'):
                expect(main).to_contain_text(data['profile'][field])
            expect(main.locator('form')).to_have_count(2)
            queued = main.locator('#'+single['SCHEDULE'])
            expect(queued).to_be_hidden()
            toggle = main.locator('details.ytn-dispatch > summary')
            activate(toggle)
            expect(queued).to_be_visible()
            expect(queued.get_by_role('checkbox')).not_to_be_checked()
            assert safe(queued.inner_html()) and fits(main) and queued.evaluate('form => !form.checkValidity()')
            activate(toggle)
            expect(page.locator('script,link,iframe,img')).to_have_count(0)
            assert safe(confirm.inner_html()) and safe(page.content(), True) and fits(main)
            assert param(cancel.get_attribute('href'), 'campaign') == data['campaign']
            expect(ack).not_to_be_checked()
            activate(send)
            expect(ack).to_be_focused()
            assert ack.evaluate('el => el.validity.valueMissing') and not calls and SEND not in posts
            if not attempt:
                activate(cancel)
                expect(summary).to_be_visible(timeout=25000)
                check(posts == [START] and safe(page.content()) and single['usage'](site)['hour'] == 2
                      and single['record'](site, data) is None and recorder.read_text() == '[]',
                      label + ' cancels a private review with two completed checks and no delivery attempt')

        check(posts == [START, START] and not calls and single['usage'](site)['hour'] == 2,
              label + ' returns to a fresh unchecked confirmation without repeating completed checks')
        activate(ack, 'Space')
        expect(ack).to_be_checked()
        activate(send)
        expect(panel).to_have_attribute('data-single-status', 'group', timeout=25000)
        expect(panel.locator('li[data-recipient-status=accepted]')).to_have_count(2)
        assert page.url == url + PANEL and safe(page.content()) and fits(panel)
        assert posts == [START, START, SEND] and [call['to'] for call in calls] == chosen
        links = [single['inspect'](call, data, k) for call, k in zip(calls, people, strict=True)]
        check(len(set(links[0].values()) | set(links[1].values())) == 4 and single['usage'](site)['hour'] == 4,
              label + ' hands two separate personalized messages to the recorder in the confirmed order')
        before = (single['state'](site), recorder.read_bytes())
        page.reload()
        expect(panel.locator('li[data-recipient-status=accepted]')).to_have_count(2)
        expect(page.locator('#yt-news-prepare-delivery, #yt-news-prepare-group-delivery, #yt-news-send-group, '
                            '#yt-news-review-single, #yt-news-send-single, #yt-news-review-group-remainder')).to_have_count(0)
        check(not external and safe(page.content()) and posts.count(SEND) == 1 and not single['worker']['events'](site)
              and before == (single['state'](site), recorder.read_bytes()),
              label + ' refreshes the address-free receipt without any repeat, scheduled work or delivery controls')

        # Only a deliberate private POST may associate an address with its result.
        activate(panel.locator('#yt-news-group-results button'))
        expect(main.locator('li bdi')).to_have_text(chosen, timeout=25000)
        expect(main.locator('li [data-delivery-status=accepted]')).to_have_count(2)
        expect(main.locator('form,button')).to_have_count(0)
        assert safe(page.content(), True) and safe(page.url) and fits(main)
        assert recorder.read_text() == '[]' and posts[-1] == LOOKUP
        activate(main.get_by_role('link'))
        expect(panel).to_have_attribute('data-single-status', 'group', timeout=25000)
        activate(panel.locator('#yt-news-delivery-results-link'))
        article = page.locator('#yt-news-delivery-results article[data-delivery-status=group]')
        expect(article.locator('li[data-recipient-status=accepted]')).to_have_count(2, timeout=25000)
        check(fits(article) and safe(page.content()) and not external and before[0] == single['state'](site)
              and posts == [START, START, SEND, LOOKUP] and len(calls) == 2,
              label + ' resolves addresses only on the private results page and keeps Reports anonymous')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) != 2 or os.getenv('YT_NEWS_DISPOSABLE') != 'yes':
        raise SystemExit('YT_NEWS_DISPOSABLE=yes python3 tests/editor/newsletter-group-delivery-browser.py CANDIDATE.zip')
    with sync_playwright() as pw:
        browser = pw.chromium.launch(executable_path=os.getenv('YT_NEWS_CHROMIUM', '/usr/bin/chromium'))
        try:
            for mobile in (False, True):
                with OptInSite(plugin=sys.argv[1]) as site:
                    exercise(browser, site, mobile)
        finally:
            browser.close()
