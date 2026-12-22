"""Check individual emails without exposing subscriber links to the offline browser."""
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

fixture = run_path(str(Path(__file__).with_name('newsletter-approval-browser.py')))
admin, approval, history = fixture['admin'], fixture['approval'], fixture['HISTORY']
storage = approval['storage']


def exercise(browser, site, mobile):
    label = 'Dutch mobile' if mobile else 'English desktop'
    width = 390 if mobile else 1366
    early = approval['CORE'] + admin['EARLY'] + (admin['DUTCH'] if mobile else '')
    data = approval['setup'](site)
    approval['initialize'](site, data)
    response = approval['post'](site, approval['form'](site, data))
    assert approval['posted_to_review'](response, data)
    decision, = approval['approvals'](site)
    before = storage(site)
    campaign = data['campaign']
    private = approval['private'](data) + ['yt_news_unsubscribe#', 'yt_news_confirm_subscription#']
    posts = []

    def safe(value):
        decoded = unquote_plus(unescape(value))
        return all(item not in decoded for item in private)

    def intercept(route):
        req = route.request
        assert safe(req.url) and safe(req.post_data or ''), 'Subscriber data in a browser request'
        if req.method == 'POST' and req.url == BASE + '/wp-admin/admin-post.php':
            fields = dict(parse_qsl(req.post_data, keep_blank_values=True))
            assert not posts and fields['action'] == 'yt_news_check_messages'
            assert fields['campaign'] == campaign and fields['digest'] and fields['_wpnonce']
            assert not {'ack', 'subscriber_selection', 'to', 'email', 'token'}.intersection(fields)
            posts.append(fields['action'])
            reply = approval['post'](site, fields, early)
            assert reply.status == 303 and reply.location.startswith(history + '&')
            assert param(reply.location, 'campaign') == campaign and param(reply.location, 'message_check')
            assert safe(str(reply.headers)) and safe(reply.body)
            # Follow the redirect through the intercepted WordPress screen.
            refresh = '<meta http-equiv="refresh" content="0;url=' + escape(reply.location) + '">'
            return route.fulfill(content_type='text/html', body=refresh)
        if req.method != 'GET' or not req.url.startswith(BASE + '/'):
            assert not req.is_navigation_request()
            return route.abort()
        if req.url.split('&', 1)[0] == history:
            reply = site.request('admin', req.url, early=early, after=admin['SCREEN'])
            assert reply.status == 200 and not reply.location
            assert safe(str(reply.headers)) and safe(reply.body), 'Subscriber data in the receipt response'
            return route.fulfill(content_type='text/html', body=reply.body)
        if urlsplit(req.url).path.endswith('.php'):
            return route.abort()
        return asset(site, route)

    def fits(panel):
        return panel.evaluate("""(root, width) => innerWidth === width &&
            [root, ...root.querySelectorAll('a, button, p, strong')].every(el => {
                const r = el.getBoundingClientRect();
                return !r.width || (r.left + scrollX >= -1 && r.right + scrollX <= width + 1 &&
                    (!el.clientWidth || el.scrollWidth <= el.clientWidth + 1));
            })""", width)

    with browser.new_context(viewport={'width': width, 'height': 844}, is_mobile=mobile,
                             has_touch=mobile, service_workers='block') as context:
        context.route('**/*', intercept)
        page = context.new_page()
        page.set_default_timeout(15000)
        page.goto(history + '&campaign=' + campaign)
        fixture['open_advanced'](page, mobile)
        receipt = page.locator('#yt-news-newsletter-receipt')
        form = receipt.locator('#yt-news-check-messages')
        button = form.get_by_role('button', name='Afzonderlijke e-mails controleren' if mobile
                                  else 'Check individual emails', exact=True)
        result = page.locator('#yt-news-message-result')

        def template():
            expect(receipt).to_have_attribute('data-current', 'yes')
            expect(button).to_be_visible()
            frame = receipt.locator('iframe')
            expect(frame).to_have_attribute('sandbox', '')
            body = receipt.frame_locator('iframe').locator('body')
            expect(body).to_contain_text('Water the roots before')
            assert not body.locator('[href], [src], [srcset], form, script').count()
            assert safe(page.content()) and fits(form)
            return frame.get_attribute('srcdoc'), receipt.locator('#yt-news-plain').text_content()

        original = template()
        expect(result).to_have_count(0)
        check(not posts and storage(site) == before,
              label + ' offers a manual check on the approved receipt without running it on load')
        button.tap() if mobile else button.press('Enter')
        expect(result).to_be_visible()
        expect(result).to_have_attribute('data-count', '1')
        expect(result).to_have_attribute('data-permissions', '2')
        expect(result).to_have_attribute('data-links', '2')
        expect(result).to_contain_text('Controle voltooid' if mobile else 'Check complete')
        check(posts == ['yt_news_check_messages'] and fits(result) and safe(page.url),
              label + ' checks one email for two subscriptions and shows only a private summary')
        check(original == template() and (site.work / 'approval-trial.json').read_text() == '[]'
              and storage(site) == before and approval['approvals'](site) == [decision],
              label + ' keeps both previews and the approval intact without mail or queued work')
        frame = receipt.locator('iframe')
        frame.scroll_into_view_if_needed()
        expect(frame).to_be_in_viewport(ratio=0.9)
        body = receipt.frame_locator('iframe').locator('body')
        heading = body.get_by_text('This week in the garden', exact=True).first
        expect(heading).to_be_visible()
        expect(heading).to_be_in_viewport()
        check(body.evaluate('(el) => el.scrollWidth <= el.ownerDocument.documentElement.clientWidth + 1'),
              label + ' keeps the newsletter readable after checking without sideways scrolling')
        if os.getenv('YTN_SHOTS'):
            path = Path(os.environ['YTN_SHOTS'])
            path.mkdir(exist_ok=True, parents=True)
            frame.screenshot(path=path / ('message-html-mobile.png' if mobile else 'message-html-desktop.png'))
            receipt.screenshot(path=path / ('message-check-mobile.png' if mobile else 'message-check-desktop.png'))
        page.reload()
        check(original == template() and len(posts) == 1 and storage(site) == before,
              label + ' refreshes the receipt without repeating the check')
        approval['fixture']['unsubscribe'](site, data['tokens'][0], 'list')
        withdrawn = storage(site)
        page.reload()
        expect(receipt).to_have_attribute('data-current', 'no')
        expect(form).to_have_count(0)
        expect(result).to_have_count(0)
        check(len(posts) == 1 and safe(page.content()) and storage(site) == withdrawn
              and approval['approvals'](site) == [decision],
              label + ' removes the previous result and check after withdrawal from one of two lists')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) != 2 or os.getenv('YT_NEWS_DISPOSABLE') != 'yes':
        raise SystemExit('python3 tests/editor/newsletter-messages-browser.py CANDIDATE.zip')
    with sync_playwright() as pw:
        browser = pw.chromium.launch(executable_path=os.getenv('YT_NEWS_CHROMIUM', '/usr/bin/chromium'))
        try:
            for mobile in (False, True):
                with OptInSite(plugin=sys.argv[1]) as site:
                    exercise(browser, site, mobile)
        finally:
            browser.close()
