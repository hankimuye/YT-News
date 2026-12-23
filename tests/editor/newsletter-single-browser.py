"""Exercise the one-subscriber forms in offline Chromium with a local WordPress mail recorder."""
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
single = run_path(str(HERE / 'newsletter-single.py'))
screens = run_path(str(HERE / 'newsletter-approval-browser.py'))
admin = screens['admin']
HISTORY = admin['ADMIN'] + 'yt-news-campaigns'
POST = BASE + '/wp-admin/admin-post.php'
PANEL = '#' + single['PANEL']
CHECK, REVIEW, SEND = (slug.replace('-', '_') for slug in
                       (single['ready']['FORM'], single['REVIEW'], single['SEND']))


def exercise(browser, site, mobile):
    label = 'Dutch mobile' if mobile else 'English desktop'
    width = 390 if mobile else 1366
    locale = admin['DUTCH'] if mobile else ''
    early = single['CORE'] + admin['EARLY'] + locale + "add_filter('pre_option_show_avatars','__return_zero');"
    data = single['setup'](site)
    expected = single['readiness'](site, data)
    url = HISTORY + '&campaign=' + data['campaign']
    private = single['approval']['private'](data) + ['yt_news_unsubscribe#', 'yt_news_confirm_subscription#']
    posts, calls, external = [], [], []

    def safe(value, visible=None):
        decoded = unquote_plus(unescape(value))
        return all(item not in decoded for item in private if item != visible)

    def intercept(route):
        req = route.request
        assert safe(req.url) and safe(str(req.headers))
        if not req.url.startswith(BASE + '/'):
            external.append(req.resource_type)
            return route.abort()
        if req.method == 'POST' and req.url == POST:
            fields = dict(parse_qsl(req.post_data, keep_blank_values=True))
            action = fields['action']
            assert fields['campaign'] == data['campaign'] and fields['digest'] == data['digest'] and fields['_wpnonce']
            posts.append(action)
            if action == REVIEW:
                address = fields.pop('email')
                assert address in (data['first']['email'], data['fresh']['email'])
                assert fields == expected and safe(req.post_data, address)
                reply, submitted = single['post'](site, fields | {'email':address}, early=locale)
                assert reply.status == 200 and not reply.location and not submitted
                assert safe(str(reply.headers)) and safe(reply.body, address)
                headers = {k:reply.headers[k][-1].split(':', 1)[1].strip() for k in
                           ('cache-control', 'referrer-policy', 'content-security-policy', 'x-frame-options')}
                assert 'no-store' in headers['cache-control'] and 'private' in headers['cache-control']
                assert headers['referrer-policy'] == 'no-referrer'
                return route.fulfill(content_type='text/html', headers=headers, body=reply.body)
            assert safe(req.post_data)
            if action == CHECK:
                assert set(fields) == set(expected)
                location = single['ready']['request'](site, data, fields)
            else:
                assert action == SEND and not calls and fields['ack'] == 'yes'
                assert set(fields) == set(expected) | {'ack', 'request', 'issued', 'binding'}
                reply, submitted = single['post'](site, fields, early=locale)
                assert single['redirected'](reply, data) and len(submitted) == 1
                assert safe(str(reply.headers)) and safe(reply.body)
                calls.extend(submitted)
                location = reply.location
            # Follow the validated 303 in a separate navigation so the entire redirect stays intercepted.
            assert location.startswith(HISTORY + '&') and safe(location) and param(location, 'campaign') == data['campaign']
            refresh = '<meta http-equiv="refresh" content="0;url=' + escape(location) + '">'
            return route.fulfill(content_type='text/html', body=refresh)
        assert safe(req.post_data or '')
        if req.method != 'GET':
            assert not req.is_navigation_request()
            return route.abort()
        if req.url.split('&', 1)[0] == HISTORY:
            reply = site.request('admin', req.url, early=early, after=admin['SCREEN'])
            assert reply.status == 200 and not reply.location
            assert safe(str(reply.headers)) and safe(reply.body)
            return route.fulfill(content_type='text/html', body=reply.body)
        if urlsplit(req.url).path.endswith('.php'):
            return route.abort()
        return asset(site, route)

    def activate(control, key='Enter'):
        control.tap() if mobile else control.press(key)

    def fits(panel):
        return panel.evaluate("""(root, width) => innerWidth === width && document.documentElement.scrollWidth <= width + 1 &&
            [root, ...root.querySelectorAll('a,button,input,label,dt,dd,p,h1,h3')].every(el => {
                const r = el.getBoundingClientRect();
                return !r.width || (r.left + scrollX >= -1 && r.right + scrollX <= width + 1 &&
                    (!el.clientWidth || el.scrollWidth <= el.clientWidth + 1));
            })""", width)

    with browser.new_context(viewport={'width':width, 'height':844}, is_mobile=mobile,
                             has_touch=mobile, service_workers='block', offline=True) as context:
        context.route('**/*', intercept)
        page = context.new_page()
        page.set_default_timeout(15000)
        panel = page.locator(PANEL)
        button = page.locator('#' + single['ready']['FORM'] + ' button')
        email = panel.get_by_label('E-mailadres van de abonnee' if mobile else 'Subscriber email address', exact=True)
        review = panel.get_by_role('button', name='Ontvanger controleren' if mobile else 'Review recipient', exact=True)
        main = page.get_by_role('main')
        ack = main.get_by_role('checkbox')
        confirm = main.get_by_role('button', exact=True, name=(
            'Nieuwsbrief naar één abonnee verzenden' if mobile else 'Send newsletter to one subscriber'))
        cancel = main.get_by_role('link', exact=True, name='Terug zonder te verzenden' if mobile else 'Back without sending')

        page.goto(url)
        screens['open_advanced'](page, mobile)
        expect(button).to_be_visible()
        expect(panel).to_have_count(0)
        before = single['state'](site)
        for recipient in ('first', 'fresh'):
            activate(button)
            expect(panel).to_have_attribute('data-single-status', 'available')
            expect(email).to_have_value('')
            assert email.get_attribute('autocomplete') == 'off' and not email.evaluate('e => e.validity.valid')
            assert fits(panel) and safe(page.content())
            address = data[recipient]['email']
            email.fill(address)
            activate(review)
            expect(confirm).to_be_visible()
            expect(cancel).to_be_visible()
            expect(ack).not_to_be_checked()
            expect(main.locator('dd').first).to_have_text(address)
            for field in ('subject', 'sender', 'from', 'reply'):
                expect(main).to_contain_text(data['profile'][field])
            assert safe(page.url) and safe(main.locator('form').inner_html()) and safe(cancel.get_attribute('href'))
            assert safe(page.content(), address) and fits(main) and not external
            assert page.locator('script,link,iframe,img').count() == 0
            activate(confirm)
            expect(ack).to_be_focused()
            assert ack.evaluate('e => e.validity.valueMissing') and not calls and SEND not in posts
            if recipient == 'first':
                activate(cancel)
                # Let the browser finish navigating and focusing the fragment
                # before sending the next keyboard or touch event.
                page.wait_for_url('**#yt-news-guided', wait_until='load')
                expect(page.locator('#yt-news-guided')).to_be_visible()
                screens['open_advanced'](page, mobile)
                expect(button).to_be_visible()
                expect(panel).to_have_count(0)
                check(posts == [CHECK, REVIEW] and single['state'](site) == before and single['record'](site, data) is None,
                      label + ' privately reviews one address and cancels without reserving an attempt')

        check(posts == [CHECK, REVIEW] * 2 and single['state'](site) == before,
              label + ' starts the next review blank and requires explicit confirmation for the new address')
        activate(ack, 'Space')
        expect(ack).to_be_checked()
        activate(confirm)
        expect(panel).to_have_attribute('data-single-status', 'accepted')
        expect(panel.get_by_role('status')).to_contain_text('Aankomst in de inbox is niet bevestigd.' if mobile
                                                            else 'Inbox delivery is unconfirmed.')
        assert page.url == url + PANEL and safe(page.content()) and fits(panel)
        assert posts == [CHECK, REVIEW] * 2 + [SEND] and len(calls) == 1
        single['inspect'](calls[0], data, 'fresh')
        check(single['record'](site, data)['status'] == 'accepted',
              label + ' submits only the second choice to the recorder and distinguishes acceptance from arrival')
        after = single['state'](site)
        page.reload()
        expect(panel).to_have_attribute('data-single-status', 'accepted')
        expect(page.locator('#' + single['REVIEW'] + ', #' + single['SEND'])).to_have_count(0)
        check(safe(page.content()) and not external and posts.count(SEND) == 1 and single['state'](site) == after,
              label + ' reopens the address-free result without offering another delivery')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) != 2 or os.getenv('YT_NEWS_DISPOSABLE') != 'yes':
        raise SystemExit('YT_NEWS_DISPOSABLE=yes python3 tests/editor/newsletter-single-browser.py CANDIDATE.zip')
    with sync_playwright() as pw:
        browser = pw.chromium.launch(executable_path=os.getenv('YT_NEWS_CHROMIUM', '/usr/bin/chromium'))
        try:
            for mobile in (False, True):
                with OptInSite(plugin=sys.argv[1]) as site:
                    exercise(browser, site, mobile)
        finally:
            browser.close()
