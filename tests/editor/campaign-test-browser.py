"""Download the frozen campaign from its WordPress review screen in offline Chromium."""
import os
from pathlib import Path
from runpy import run_path
import sys
from urllib.parse import parse_qsl

from playwright.sync_api import expect, sync_playwright

from harness import Site
from roundtrip import check

fixture = run_path(str(Path(__file__).with_name('capture-browser.py')))
admin, POST = fixture['admin'], fixture['POST']


def exercise(browser, site, campaign, mobile):
    label = 'Dutch mobile' if mobile else 'English desktop'
    url = admin['ADMIN'] + 'campaigns&campaign=' + campaign
    early = "define('CONCATENATE_SCRIPTS',false);" + (fixture['DUTCH'] if mobile else '')
    address = 'proof+campaign@example.invalid'
    captures = []

    def intercept(route):
        req = route.request
        if req.method == 'GET' and req.url == url:
            screen = admin['HEAD'] + admin['SCREENS']['yt-news-campaigns'] + admin['END']
            reply = site.request('admin', url, early=early, after=screen)
            assert reply.status == 200
            return route.fulfill(content_type='text/html', body=reply.body)
        if req.method == 'GET':
            return admin['intercept'](site, route)
        if req.method != 'POST' or req.url != POST:
            return route.abort()
        fields = dict(parse_qsl(req.post_data, keep_blank_values=True))
        assert fields['action'] == 'yt_news_campaign_test' and fields['campaign'] == campaign
        assert fields['mailbox'] == address and 'route' not in fields
        reply = site.request('post', POST, early=early, post=fields)
        headers = {k: reply.headers[k][-1].split(':', 1)[1].strip()
                   for k in ('content-type', 'content-disposition', 'cache-control')}
        assert reply.status == 200 and headers['content-type'].startswith('message/rfc822')
        assert 'attachment' in headers['content-disposition'] and 'no-store' in headers['cache-control']
        captures.append(reply.body.encode())
        return route.fulfill(headers=headers, body=captures[-1])

    with browser.new_context(viewport={'width': 390 if mobile else 1366, 'height': 844},
                             is_mobile=mobile, has_touch=mobile, accept_downloads=True, service_workers='block') as context:
        context.route('**/*', intercept)
        page = context.new_page()
        page.set_default_timeout(15000)
        page.goto(url)
        assert page.evaluate("""() => ['common', 'forms', 'buttons'].every(
            id => document.getElementById(id + '-css')?.sheet?.cssRules.length > 0)""")
        toggle = page.locator('#yt-news-campaign-test-panel summary')
        form = page.locator('#yt-news-campaign-test')
        field = form.get_by_label('Testontvanger' if mobile else 'Test recipient')
        button = form.get_by_role('button', name='Testmail downloaden (.eml)' if mobile else 'Download test email (.eml)')
        expect(toggle).to_be_visible()
        expect(form).to_be_hidden()
        toggle.tap() if mobile else toggle.click()
        expect(field).to_have_value('preview@example.invalid')
        expect(button).to_be_visible()
        check(not captures and all(control.evaluate("""el => {
            const r = el.getBoundingClientRect();
            return r.width > 0 && r.left + scrollX >= 0 && r.right + scrollX <= innerWidth;
        }""") for control in (toggle, field, button)), label + ' fits the translated campaign test controls')
        field.fill(address)
        with page.expect_download() as download:
            button.tap() if mobile else button.click()
        assert download.value.suggested_filename.endswith('.eml')
        data = download.value.path().read_bytes()
        headers = data.split(b'\r\n\r\n', 1)[0].split(b'\r\n')
        check(captures == [data] and ('To: ' + address).encode() in headers
              and b'X-YT-News-Test: capture-only' in headers and page.url == url,
              label + ' downloads one campaign test email and stays on the review screen')


if __name__ == '__main__':
    if len(sys.argv) != 2 or not __debug__ or os.getenv('YT_NEWS_DISPOSABLE') != 'yes':
        raise SystemExit('Use a disposable installation and supply the candidate ZIP')
    with Site(plugin=sys.argv[1]) as site, sync_playwright() as pw:
        campaign = site.request('admin', after=admin['SERVICE'] + r"""
            if ($f->initialize() !== true || $c->initialize() !== true) throw new RuntimeException('fixture setup');
            $layout = \YTNews\NewsletterLayout::sample('5.0.59');
            $draft = \YTNews\NewsletterDrafts::create('Browser proof', $layout, '5.0.59');
            $a = $c->review($draft['id'])['artifact'];
            $id = wp_generate_uuid4();
            if ($c->prepare($id, $a->draft, $a->revision, $a->digest, 'wordpress') !== true)
                throw new RuntimeException('fixture campaign');
            echo json_encode($id);
        """).json
        browser = pw.chromium.launch(executable_path=os.getenv('YT_NEWS_CHROMIUM', '/usr/bin/chromium'))
        try:
            for mobile in (False, True):
                exercise(browser, site, campaign, mobile)
        finally:
            browser.close()
