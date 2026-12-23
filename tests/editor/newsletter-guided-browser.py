"""Follow the guided review in offline Chromium with disposable WordPress and a private mail recorder."""
from html import escape
import os
from pathlib import Path
from runpy import run_path
import sys
from urllib.parse import parse_qsl, urlsplit

from playwright.sync_api import expect, sync_playwright

from audience import run
from harness import BASE
from navigation import intercept as asset
from opt_in_site import OptInSite
from roundtrip import check, param

HERE = Path(__file__).resolve().parent
guided = run_path(str(HERE/'newsletter-guided.py'))
admin = run_path(str(HERE/'admin-tabs.py'))
single = guided['single']
HISTORY = admin['ADMIN'] + 'yt-news-campaigns'
POST = BASE + '/wp-admin/admin-post.php'
START, NEXT, SEND = (guided[k].replace('-', '_') for k in ('START', 'NEXT', 'SEND'))
PANEL = '#' + single['PANEL']
SAVED = 'yt_news_prepare_selection_delivery'


def exercise(browser, site, mobile):
    label = 'Dutch mobile' if mobile else 'English desktop without JavaScript'
    width = 390 if mobile else 1366
    locale = admin['DUTCH'] if mobile else ''
    early = single['CORE'] + admin['EARLY'] + locale + "add_filter('pre_option_show_avatars','__return_zero');"
    if mobile:
        data, _ = guided['worker']['rate']['sample']['selection'](site)
        site.now = run(site, 'echo json_encode(time());') + 600
        address = 'person-0022@example.org'
    else:
        data = guided['fresh'](site)
        address = data['first']['email']
    url = HISTORY + '&campaign=' + data['campaign']
    profile = guided['approval']['PROFILE']
    posts, calls, external = [], [], []

    def safe(value, visible=None):
        return guided['private'](value, data, visible)

    def intercept(route):
        req = route.request
        assert safe(req.url) and safe(str(req.headers))
        if not req.url.startswith(BASE + '/'):
            external.append(req.resource_type)
            return route.abort()
        if req.method == 'POST' and req.url == POST:
            fields = dict(parse_qsl(req.post_data, keep_blank_values=True))
            action = fields['action']
            assert action in (SAVED, START, NEXT, SEND) and not calls
            assert fields['campaign'] == data['campaign'] and fields['digest'] and fields['_wpnonce']
            if action in (SAVED, START):
                if action == SAVED:
                    assert not mobile and not posts and fields['selection_count'] == '1'
                    assert 'email' not in fields and 'emails' not in fields and safe(req.post_data)
                else:
                    assert fields['email'] == address and safe(req.post_data, address)
                if posts:
                    assert 'ack' not in fields and fields['digest'] == data['digest']
                else:
                    assert fields['ack'] == 'yes' and fields['subscriber_selection'] == data['selection']
                    data['digest'] = fields['digest']
            else:
                assert 'email' not in fields and safe(req.post_data) and fields['digest'] == data['digest']
                if action == NEXT:
                    assert mobile and 'ack' not in fields
                else:
                    assert fields['ack'] == 'yes'
            posts.append(action)
            reply, submitted = single['post'](site, fields, early=locale)
            assert safe(str(reply.headers))
            if action == SEND:
                assert guided['redirected'](reply, data) and len(submitted) == 1
                assert safe(reply.body) and reply.location.startswith(HISTORY + '&')
                calls.extend(submitted)
                refresh = '<meta http-equiv="refresh" content="0;url=' + escape(reply.location) + '">'
                return route.fulfill(content_type='text/html', body=refresh)
            assert reply.status == 200 and not reply.location and not submitted, (action, reply.status)
            headers = {k:reply.headers[k][-1].split(':', 1)[1].strip() for k in
                       ('cache-control', 'referrer-policy', 'content-security-policy', 'x-frame-options')}
            assert 'no-store' in headers['cache-control'] and headers['referrer-policy'] == 'no-referrer'
            assert safe(reply.body, address if guided['SEND'] in reply.body else None)
            return route.fulfill(content_type='text/html', headers=headers, body=reply.body)
        assert safe(req.post_data or '')
        if req.method != 'GET':
            assert not req.is_navigation_request()
            return route.abort()
        if req.url.split('&', 1)[0] == HISTORY:
            before = guided['recording'](site)
            reply = site.request('admin', req.url, early=early, after=admin['SCREEN'])
            assert reply.status == 200 and not reply.location and safe(str(reply.headers)) and safe(reply.body)
            assert guided['recording'](site) == before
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
                             has_touch=mobile, java_script_enabled=mobile, service_workers='block', offline=True) as context:
        context.route('**/*', intercept)
        page = context.new_page()
        page.set_default_timeout(25000)
        if mobile:
            page.clock.install()
        form = page.locator('#'+guided['START'])
        email = form.locator('input[name=email]')
        approve = form.locator('input[name=ack]')
        prepare = form.get_by_role('button', exact=True, name=(
            'Verder naar bevestiging' if mobile else 'Continue to confirmation'))
        main = page.get_by_role('main')
        direct = main.locator('#'+guided['SEND'])
        queued = main.locator('#'+single['SCHEDULE'])
        ack = direct.get_by_role('checkbox')
        confirm = main.get_by_role('button', exact=True, name=(
            'Nieuwsbrief naar één abonnee verzenden' if mobile else 'Send newsletter to one subscriber'))
        cancel = main.get_by_role('link', exact=True, name='Terug zonder te verzenden' if mobile else 'Back without sending')
        panel = page.locator(PANEL)
        technical = page.locator(', '.join('#'+slug+':visible' for slug in (
            'yt-news-init-newsletter-approvals', 'yt-news-approve-newsletter',
            'yt-news-init-newsletter-queue', 'yt-news-prepare-newsletter-queue',
            'yt-news-simulate-newsletter-batch', 'yt-news-check-delivery-readiness')))

        page.goto(url + '&subscriber_selection=' + data['selection'])
        expect(page.locator('.ytn-steps li')).to_have_count(4)
        expect(page.locator('.ytn-steps li').nth(2)).to_have_attribute('aria-current', 'step')
        expect(page.locator('#yt-news-wordpress-trial-panel summary')).to_be_visible()
        review = page.locator('a[data-final-review]')
        expect(review).to_have_accessible_name('Controleren en verzenden' if mobile else 'Review and send')
        activate(review)
        expect(page.locator('.ytn-steps li').nth(3)).to_have_attribute('aria-current', 'step')
        saved = page.locator('#yt-news-prepare-selection-delivery')
        expect(technical).to_have_count(0)
        expect(saved).to_be_visible()
        expect(saved.locator('input[name=selection_count]')).to_have_value('22' if mobile else '1')
        expect(email).to_be_hidden()
        assert safe(saved.inner_html()) and fits(saved)
        if mobile:
            activate(page.locator('details#yt-news-guided > summary'))
            expect(email).to_be_visible()
            expect(email).to_have_value('')
            email.fill(address)
            first_button, first_check = prepare, approve
        else:
            first_button = saved.get_by_role('button', name='Review saved selection')
            first_check = saved.get_by_role('checkbox')
        expect(first_check).not_to_be_checked()
        check(not posts and param(page.url, 'newsletter_review') == '1' and fits(form if mobile else saved),
              label + ' shows the correct review option for this selection size')
        activate(first_button)
        expect(first_check).to_be_focused()
        assert first_check.evaluate('e => e.validity.valueMissing') and not posts
        activate(first_check, 'Space')
        activate(first_button)
        if mobile:
            progress = page.locator('#'+guided['NEXT'])
            expect(progress).to_be_visible()
            expect(progress.locator('button')).to_be_hidden()
            expect(main.locator('progress')).to_have_attribute('value', '20')
            expect(main.locator('progress')).to_have_attribute('max', '22')
            assert posts == [START] and safe(page.content()) and fits(main)
            site.now += 60
            page.clock.fast_forward(61000)
            expect(confirm).to_be_visible(timeout=25000)
            check(posts == [START, NEXT] and not calls and guided['usage'](site)['hour'] == 22,
                  'The browser automatically continues after the minute limit without an operator action')
        else:
            expect(confirm).to_be_visible()
            check(posts == [SAVED] and guided['usage'](site)['hour'] == 1,
                  'One subscriber reaches confirmation in one private request with JavaScript disabled')
        expect(main.locator('dd').first).to_have_text(address)
        for field in ('subject', 'sender', 'from', 'reply'):
            expect(main).to_contain_text(profile[field])
        expect(main.locator('form')).to_have_count(2)
        assert safe(page.url) and safe(direct.inner_html()) and safe(queued.inner_html()) and safe(cancel.get_attribute('href'))
        toggle = main.locator('details.ytn-dispatch > summary')
        expect(queued).to_be_hidden()
        activate(toggle)
        expect(queued).to_be_visible()
        expect(queued.get_by_role('combobox')).to_have_value('')
        expect(queued.get_by_role('checkbox')).not_to_be_checked()
        assert fits(main) and queued.evaluate('form => !form.checkValidity()')
        activate(toggle)
        expect(queued).to_be_hidden()
        assert safe(page.content(), address) and fits(main) and not external
        expect(ack).not_to_be_checked()
        activate(confirm)
        expect(ack).to_be_focused()
        assert ack.evaluate('e => e.validity.valueMissing') and not calls and SEND not in posts
        activate(cancel)
        expect(saved).to_be_visible()
        expect(saved.get_by_role('checkbox')).to_have_count(0)
        expect(email).to_be_hidden()
        activate(page.locator('details#yt-news-guided > summary'))
        expect(prepare).to_be_visible()
        expect(technical).to_have_count(0)
        expect(email).to_have_value('')
        expect(approve).to_have_count(0)
        email.fill(address)
        activate(prepare)
        expect(confirm).to_be_visible()
        expect(ack).not_to_be_checked()
        check(posts.count(START) + posts.count(SAVED) == 2 and not calls and guided['usage'](site)['hour'] == (22 if mobile else 1),
              label + ' cancels without sending and resumes without spending more preparation slots')
        activate(ack, 'Space')
        activate(confirm)
        expect(panel).to_have_attribute('data-single-status', 'accepted')
        assert len(calls) == 1 and calls[0]['to'] == address and posts.count(SEND) == 1
        assert page.url == url + PANEL and safe(page.content()) and fits(panel)
        page.reload()
        expect(panel).to_have_attribute('data-single-status', 'accepted')
        expect(form).to_have_count(0)
        expect(saved).to_have_count(0)
        check(safe(page.content()) and not external and posts.count(SEND) == 1 and len(calls) == 1,
              label + ' hands one copy to the recorder and keeps the result private across refresh')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) != 2 or os.getenv('YT_NEWS_DISPOSABLE') != 'yes':
        raise SystemExit('YT_NEWS_DISPOSABLE=yes python3 tests/editor/newsletter-guided-browser.py CANDIDATE.zip')
    with sync_playwright() as pw:
        browser = pw.chromium.launch(executable_path=os.getenv('YT_NEWS_CHROMIUM', '/usr/bin/chromium'))
        try:
            for mobile in (False, True):
                with OptInSite(plugin=sys.argv[1]) as site:
                    exercise(browser, site, mobile)
        finally:
            browser.close()
