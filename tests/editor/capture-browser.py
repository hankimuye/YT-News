"""Offline test-message download from the real newsletter preview in a minimal admin shell."""
import os
from pathlib import Path
from runpy import run_path
import sys
from urllib.parse import parse_qsl

from playwright.sync_api import expect, sync_playwright

from harness import BASE, Site
from roundtrip import check


admin = run_path(str(Path(__file__).with_name('rename-browser.py')))
POST = BASE + '/wp-admin/admin-post.php'
DUTCH = """
    add_filter('locale', static fn() => 'nl_NL');
    add_filter('determine_locale', static fn() => 'nl_NL');
"""


def exercise(browser, site, preview, touch):
    label = 'Touch WebKit (Dutch)' if touch else 'Desktop Chromium (English)'
    early = DUTCH if touch else ''
    address = 'review+proof@example.invalid'
    captures = []

    def route_request(route):
        request = route.request
        if request.method == 'GET' and request.url == preview:
            screen = admin['SCREENS']['yt-news-newsletters']
            reply = site.request('admin', preview, after=admin['HEAD'] + screen + admin['END'],
                                 early=early + "define('CONCATENATE_SCRIPTS',false);")
            return route.fulfill(status=reply.status, content_type='text/html', body=reply.body)
        if request.method == 'GET':
            return admin['intercept'](site, route)
        if request.method != 'POST' or request.url != POST:
            return route.abort()
        fields = dict(parse_qsl(request.post_data or '', keep_blank_values=True))
        assert fields['action'] == 'yt_news_test_capture' and fields['mailbox'] == address
        reply = site.request('post', POST, early=early, post=fields)
        headers = {key: reply.headers[key][-1].split(':', 1)[1].strip()
                   for key in ('content-type', 'content-disposition', 'cache-control', 'x-content-type-options')}
        assert reply.status == 200 and headers['content-type'].startswith('message/rfc822')
        assert 'attachment' in headers['content-disposition'] and '.eml' in headers['content-disposition']
        assert 'no-store' in headers['cache-control'] and headers['x-content-type-options'] == 'nosniff'
        captures.append(reply.body.encode('ascii'))
        return route.fulfill(status=reply.status, headers=headers, body=captures[-1])

    width = 390 if touch else 1366
    context = browser.new_context(viewport={'width':width, 'height':844}, is_mobile=touch,
                                  has_touch=touch, accept_downloads=True, service_workers='block')
    context.route('**/*', route_request)
    page = context.new_page()
    page.set_default_timeout(15000)
    page.goto(preview)
    expect(page.locator('.yt-proof')).to_contain_text(
        'Er wordt geen e-mail verzonden.' if touch else 'No email is sent.')
    panel = page.locator('details#yt-news-test-panel')
    toggle = panel.locator('summary')
    form = panel.locator('form#yt-news-test-capture')
    mailbox = form.locator('input[name=mailbox]')
    submit = form.locator('button[type=submit]')
    expect(mailbox).to_be_hidden()
    expect(toggle).to_be_visible()
    assert toggle.inner_text().strip()
    toggle.tap() if touch else toggle.click()
    expect(panel).to_contain_text('.eml')
    expect(mailbox).to_have_value('preview@example.invalid')
    for control in (mailbox, submit):
        expect(control).to_be_visible()
        assert control.evaluate("""el => {
            const r=el.getBoundingClientRect();
            return r.width > 0 && r.left + scrollX >= 0 && r.right + scrollX <= innerWidth;
        }"""), 'Capture control extends beyond the viewport'
    assert mailbox.evaluate('el => el.labels.length && el.labels[0].textContent.trim()')
    assert submit.inner_text().strip()
    check(True, label + ' opens labeled test controls within the viewport and explains that no email is sent')

    mailbox.fill('reader@example.org')
    assert mailbox.evaluate('el => el.validity.patternMismatch && !el.validity.typeMismatch')
    submit.tap() if touch else submit.click()
    check(not captures and page.url == preview and mailbox.evaluate('el => !el.validity.valid'),
          label + ' rejects a different domain before dispatch')
    mailbox.fill(address)
    assert mailbox.evaluate('el => el.validity.valid')
    if touch:
        # Intercepted attachment navigations in WebKit expose a response but no download event.
        with page.expect_response(lambda r: r.request.method == 'POST' and r.url == POST) as response:
            submit.tap()
        assert response.value.status == 200 and '.eml' in response.value.headers['content-disposition']
    else:
        with page.expect_download() as download:
            submit.click()
        assert download.value.suggested_filename.endswith('.eml')
        assert download.value.path().read_bytes() == captures[0]
    assert len(captures) == 1
    headers = captures[0].split(b'\r\n\r\n', 1)[0].split(b'\r\n')
    check(b'X-YT-News-Test: capture-only' in headers and ('To: ' + address).encode() in headers,
          label + (' requests one private .eml attachment' if touch else ' downloads the exact test-message bytes'))
    context.close()


def main():
    if len(sys.argv) != 2 or not __debug__ or os.getenv('YT_NEWS_DISPOSABLE') != 'yes':
        raise SystemExit('Use a disposable installation and supply the candidate ZIP')
    with Site(plugin=sys.argv[1], theme='59') as site, sync_playwright() as pw:
        preview = site.request('admin', after=r"""
            global $wpdb;
            if ((new \YTNews\Foundation($wpdb))->initialize() !== true) throw new RuntimeException('setup');
            $layout = \YTNews\NewsletterLayout::sample('5.0.59');
            $draft = \YTNews\NewsletterDrafts::create('Browser proof', $layout, '5.0.59');
            echo json_encode(\YTNews\NewsletterPreview::url($draft['id']));
        """).json
        for engine, touch in [(pw.chromium, False), (pw.webkit, True)]:
            browser = engine.launch(executable_path=None if touch else os.getenv('YT_NEWS_CHROMIUM'))
            try:
                exercise(browser, site, preview, touch)
            finally:
                browser.close()


if __name__ == '__main__':
    main()
