"""Follow real delivery results in offline WordPress. Only the private fixture can accept a message."""
from html import unescape
import os
from pathlib import Path
from runpy import run_path
import sys
from urllib.parse import unquote_plus, urlsplit

from playwright.sync_api import expect, sync_playwright

from audience import run
from harness import BASE
from navigation import intercept as asset
from opt_in_site import OptInSite
from roundtrip import check

HERE = Path(__file__).resolve().parent
single = run_path(str(HERE / 'newsletter-single.py'))
admin = run_path(str(HERE / 'admin-tabs.py'))
REPORT = admin['ADMIN'] + 'yt-news-activity'
HISTORY = admin['ADMIN'] + 'yt-news-campaigns'
SECTION = '#yt-news-delivery-results'
PANEL = '#' + single['PANEL']


def fits(panel):
    return panel.evaluate("""root => [root, ...root.querySelectorAll('article,h2,h3,a,p,time,dt,dd')].every(el => {
        const r = el.getBoundingClientRect();
        return !r.width || (r.left + scrollX >= -1 && r.right + scrollX <= innerWidth + 1 &&
            (!el.clientWidth || el.scrollWidth <= el.clientWidth + 1));
    })""")


def shots(page, label):
    if not os.getenv('YT_NEWS_REPORT_SHOTS'):
        return
    path = Path(os.environ['YT_NEWS_REPORT_SHOTS'])
    path.mkdir(parents=True, exist_ok=True)
    panel = page.locator(SECTION)
    expect(panel).to_be_visible()
    page.evaluate('document.fonts.ready')
    bottom = panel.evaluate('r => Math.ceil(r.getBoundingClientRect().bottom + scrollY + 14)')
    page.screenshot(path=path / (label + '.png'), full_page=True,
                    clip={'x':0, 'y':0, 'width':page.viewport_size['width'], 'height':bottom})
    panel.screenshot(path=path / (label + '-panel.png'))


def exercise(browser, site, data, mobile, accepted):
    label = 'Dutch mobile Advanced' if mobile else 'English desktop Easy'
    locale = admin['DUTCH'] if mobile else ''
    early = single['CORE'] + admin['EARLY'] + locale + "add_filter('pre_option_show_avatars','__return_zero');"
    mode = 'advanced' if mobile else 'easy'
    assert run(site, "update_user_meta(get_current_user_id(),'yt_news_interface_mode','" + mode + "');"
               "echo json_encode(\\YTNews\\InterfaceMode::advanced());") == mobile
    target = HISTORY + '&campaign=' + data['campaign'] + PANEL
    private = single['approval']['private'](data) + ['yt_news_unsubscribe#', 'yt_news_confirm_subscription#']
    recorder = site.work / 'approval-trial.json'
    before = (single['state'](site), recorder.read_bytes())
    navigations = []

    def safe(value):
        decoded = unquote_plus(unescape(value))
        return all(v not in decoded for v in private)

    def intercept(route):
        req = route.request
        assert safe(req.url) and data['digest'] not in req.url and safe(str(req.headers))
        if req.method != 'GET' or not req.url.startswith(BASE + '/'):
            assert not req.is_navigation_request()
            return route.abort()
        if req.url.split('#', 1)[0].split('&', 1)[0] in (REPORT, HISTORY):
            reply = site.request('admin', req.url, early=early, after=admin['SCREEN'])
            assert reply.status == 200 and not reply.location
            assert safe(reply.body) and safe(str(reply.headers))
            navigations.append(req.url)
            return route.fulfill(content_type='text/html', body=reply.body)
        if urlsplit(req.url).path.endswith('.php'):
            return route.abort()
        return asset(site, route)

    def activate(link):
        expect(link).to_be_visible()
        assert link.evaluate("el => el.tagName === 'A' && el.href && el.textContent.trim().length > 0")
        link.tap() if mobile else link.press('Enter')

    width = 390 if mobile else 1366
    with browser.new_context(viewport={'width':width, 'height':844}, is_mobile=mobile, has_touch=mobile,
                             service_workers='block', offline=True) as context:
        context.route('**/*', intercept)
        page = context.new_page()
        page.set_default_timeout(20000)
        panel = page.locator(SECTION)
        entry = panel.locator('article[data-delivery-status=accepted]')
        page.goto(HISTORY)
        row = page.locator('#yt-news-campaign-' + data['campaign'])
        expect(row).to_be_visible()
        expect(page.locator('.ytn-tabs a[aria-current=page]')).to_have_text('Campagnes' if mobile else 'Newsletters')
        if accepted:
            badge = row.locator('[data-delivery-status=accepted]')
            expect(badge).to_be_visible()
            check(fits(badge) and safe(page.content()), label + ' identifies the recorded result in mailing history')
        else:
            expect(row.locator('[data-delivery-status=accepted]')).to_have_count(0)

        activate(page.locator('.ytn-tabs').get_by_role('link', name='Rapporten' if mobile else 'Reports', exact=True))
        expect(page).to_have_url(REPORT)
        expect(panel).to_have_attribute('data-state', 'ready' if accepted else 'empty')
        expect(panel.get_by_role('heading', level=2)).to_be_visible()
        expect(panel.locator('form,button,input,iframe,img')).to_have_count(0)
        assert fits(panel) and safe(page.content()) and data['digest'] not in panel.inner_html()
        if not accepted:
            expect(panel.locator('article')).to_have_count(0)
            check(target not in panel.inner_html(), label + ' keeps checks and simulations out of the empty delivery report')
        else:
            expect(entry).to_have_count(1)
            expect(entry).to_contain_text(data['profile']['subject'])
            expect(entry).to_contain_text('WordPress-mail' if mobile else 'WordPress mail')
            assert '@' not in panel.inner_text() and fits(entry)
            shots(page, 'nl-mobile' if mobile else 'en-desktop')
            if not mobile and os.getenv('YT_NEWS_REPORT_SHOTS'):
                with browser.new_context(viewport={'width':402, 'height':874}, device_scale_factor=2, is_mobile=True,
                                         has_touch=True, service_workers='block', offline=True) as phone:
                    phone.route('**/*', intercept)
                    small = phone.new_page()
                    small.goto(REPORT)
                    assert fits(small.locator(SECTION))
                    shots(small, 'en-mobile')
            detail = entry.locator('a[href="' + target + '"]')
            activate(detail)
            expect(page).to_have_url(target)
            receipt = page.locator(PANEL)
            expect(receipt).to_have_attribute('data-single-status', 'accepted')
            expect(receipt.locator('form')).to_have_count(0)
            link = receipt.locator('#yt-news-delivery-results-link')
            expect(link).to_have_attribute('href', REPORT + SECTION)
            check(fits(receipt) and safe(page.content()), label + ' opens the correct private receipt without a send form')
            activate(link)
            expect(page).to_have_url(REPORT + SECTION)
            expect(entry).to_have_count(1)
            page.reload()
            expect(panel).to_have_attribute('data-state', 'ready')
            expect(entry).to_have_count(1)
            if mobile:
                page.set_viewport_size({'width':320,'height':640})
            check(fits(panel) and safe(page.content()), label + ' returns to the report and reloads one readable result')
    check(len(navigations) >= (5 if accepted else 2) and before == (single['state'](site), recorder.read_bytes()),
          label + ' leaves the mailing, allowance and private recorder untouched')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) != 2 or os.getenv('YT_NEWS_DISPOSABLE') != 'yes':
        raise SystemExit('YT_NEWS_DISPOSABLE=yes python3 tests/editor/newsletter-delivery-reports-browser.py CANDIDATE.zip')
    with OptInSite(plugin=sys.argv[1]) as site, sync_playwright() as pw:
        browser = pw.chromium.launch(executable_path=os.getenv('YT_NEWS_CHROMIUM', '/usr/bin/chromium'))
        try:
            data = single['setup'](site, 1)
            for mobile in (False, True):
                exercise(browser, site, data, mobile, False)
            fields = single['readiness'](site, data)
            form = single['review'](site, fields, data['first']['email'])
            reply, calls = single['post'](site, form)
            check(single['redirected'](reply, data) and len(calls) == 1 and calls[0]['to'] == data['first']['email'],
                  'One explicitly confirmed newsletter reaches the local recorder before viewing the result')
            for mobile in (False, True):
                exercise(browser, site, data, mobile, True)
        finally:
            browser.close()
