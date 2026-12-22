"""Review a WP Mail SMTP sample in offline mobile Chromium, stopping at the approval checkbox."""
import os
from pathlib import Path
from runpy import run_path
import sys
from urllib.parse import parse_qsl

from playwright.sync_api import expect, sync_playwright

from harness import BASE, Site
from roundtrip import check
from review_preview import review_preview

HERE = Path(__file__).resolve().parent
trial = run_path(str(HERE / 'wp-mail-smtp-trial.py'))
admin = run_path(str(HERE / 'admin-tabs.py'))
URL = admin['ADMIN'] + 'yt-news-settings'
EARLY = trial['FIXTURE'] + admin['EARLY']


def exercise(browser, site):
    posts = []

    def intercept(route):
        req = route.request
        if req.method == 'GET':
            if req.url != URL:
                return admin['asset'](site, route)
            reply = site.request('admin', req.url, early=EARLY, after=admin['SCREEN'])
        elif req.method == 'POST' and req.url == BASE + '/wp-admin/admin-post.php':
            fields = dict(parse_qsl(req.post_data or '', keep_blank_values=True))
            posts.append(fields.get('step'))
            # A confirmation is never forwarded to the WordPress site.
            assert posts == ['review'] and fields['action'] == 'yt_news_wordpress_trial'
            assert 'approve' not in fields and 'password' not in fields
            assert fields['from'] == trial['FROM'] and fields['sender'] == trial['NAME']
            assert fields['mailbox'] == trial['TO']
            reply = site.request('post', req.url, early=EARLY, post=fields)
        else:
            return route.abort()
        assert reply.status == 200 and 'offline-user' not in reply.body and 'offline-password' not in reply.body
        headers = {key: reply.headers[key][-1].split(':', 1)[1].strip()
                   for key in ('cache-control', 'content-security-policy', 'referrer-policy') if key in reply.headers}
        return route.fulfill(content_type='text/html', headers=headers, body=reply.body)

    def fits(container):
        return container.evaluate("""el => {
            const box = el.getBoundingClientRect();
            const controls = [...el.querySelectorAll('input:not([type=hidden]), button, a')];
            return innerWidth === 390 && document.documentElement.scrollWidth <= 390
                && box.left >= 0 && box.right <= innerWidth && el.scrollWidth <= el.clientWidth
                && controls.length > 0 && controls.every(control => {
                    const rect = control.getBoundingClientRect();
                    return (rect.width === 0 && rect.height === 0) || (rect.width > 0 && rect.left >= box.left && rect.right <= box.right);
                });
        }""")

    with browser.new_context(viewport={'width':390, 'height':844}, is_mobile=True, has_touch=True,
                             service_workers='block') as context:
        context.route('**/*', intercept)
        page = context.new_page()
        page.set_default_timeout(10000)
        page.goto(URL)
        status = page.locator('#yt-news-mail-status [data-default=yes]')
        expect(status.locator('.ytn-mail-heading')).to_have_css('display', 'flex')
        expect(status).to_have_attribute('data-status', 'available')
        expect(status).to_contain_text('WP Mail SMTP sets the sender name and address.')
        check(status.is_visible() and not posts and not trial['captures'](site),
              'The saved sender policy is visible before opening the test')
        if os.getenv('YTN_SHOTS'):
            page.locator('#yt-news-delivery-settings').screenshot(
                path=Path(os.environ['YTN_SHOTS']) / 'mail-status-wpms-mobile.png')
        panel = page.locator('#yt-news-wordpress-trial-panel')
        form = panel.locator('#' + trial['FORM'])
        if not form.is_visible():
            panel.locator('summary').tap()
        expect(form).to_be_visible()
        expect(panel.get_by_text('WP Mail SMTP · smtp.example.org:587', exact=True)).to_be_visible()
        check(fits(page.locator('#yt-news-delivery-settings')) and not posts and not trial['captures'](site),
              'WP Mail SMTP and the trial form fit the 390 px touch viewport')
        for field, value in [('sender', trial['NAME']), ('from', trial['FROM'])]:
            control = form.locator('[name=' + field + ']')
            expect(control).to_have_value(value)
            check(control.evaluate('el => el.readOnly && !el.disabled'),
                  'The plugin supplies the read-only ' + field + ' field')
        form.locator('[name=mailbox]').fill(trial['TO'])
        form.get_by_role('button', name='Review test email').tap()
        confirm = page.locator('#' + trial['CONFIRM'])
        approve = confirm.locator('[name=approve]')
        expect(approve).to_be_visible()
        expect(approve).not_to_be_checked()
        text = page.locator('main').inner_text()
        check(fits(page.locator('main')) and all(value in text for value in
              ('WP Mail SMTP', trial['FROM'], trial['NAME'], trial['TO'])),
              'The review page shows the plugin, sender and recipient without horizontal scrolling')
        review_preview(page, 'wp-mail-smtp', True,
                       {'sender': trial['NAME'], 'from': trial['FROM'], 'mailbox': trial['TO']},
                       'Water the roots before the sun gets hot.')
        check(approve.evaluate('el => el.required && el.validity.valueMissing') and posts == ['review']
              and not trial['captures'](site), 'The required approval is initially unchecked and no SMTP call was made')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) != 3 or os.getenv('YT_NEWS_DISPOSABLE') != 'yes':
        raise SystemExit('python3 tests/editor/wp-mail-smtp-browser.py CANDIDATE.zip wp-mail-smtp.4.11.0.zip')
    with Site(plugin=sys.argv[1]) as site, sync_playwright() as pw:
        trial['load'](site, Path(sys.argv[2]))
        browser = pw.chromium.launch(executable_path=os.getenv('YT_NEWS_CHROMIUM', '/usr/bin/chromium'))
        try:
            exercise(browser, site)
        finally:
            browser.close()
