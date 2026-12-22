"""Follow the test history links on an isolated WordPress site with mail disabled."""
from datetime import datetime, timezone
import os
from pathlib import Path
from runpy import run_path
import sys
from urllib.parse import urldefrag, urlsplit
from zoneinfo import ZoneInfo

from playwright.sync_api import expect, sync_playwright

from harness import BASE, Site
from navigation import intercept as asset
from roundtrip import check

admin = run_path(str(Path(__file__).with_name('admin-tabs.py')))
SETTINGS = admin['ADMIN'] + 'yt-news-settings'
REPORTS = admin['ADMIN'] + 'yt-news-activity'
ZONE = ZoneInfo('Asia/Kathmandu')
SEED = r"""
    global $wpdb;
    $f = new \YTNews\Foundation($wpdb);
    $s = new \YTNews\Subscribers($wpdb, $f);
    if ($f->initialize() !== true || $s->initialize() !== true) throw new RuntimeException('Setup failed');
    update_option('timezone_string', 'Asia/Kathmandu');
    $rows = [];
    $now = time();
    foreach (['test_wordpress', 'test_failed', 'test_smtp', 'test_accepted', 'test_uncertain', null] as $i=>$result) {
        $row = [wp_generate_uuid4(), $now - (6 - $i) * 90, hash('sha256', wp_generate_uuid4())];
        if ($result !== null) $row[] = $result;
        $rows[] = $row;
    }
    $json = json_encode($rows, JSON_THROW_ON_ERROR);
    if ($wpdb->insert($wpdb->options, ['option_name'=>'yt_news_test_receipts_v1',
        'option_value'=>hash('sha256', $json).'.'.$json, 'autoload'=>'no']) !== 1) {
        throw new RuntimeException('Receipt setup failed');
    }
    echo $json;
"""


def exercise(browser, site, receipts, mobile):
    label, width = ('Dutch mobile', 390) if mobile else ('English desktop', 1366)
    early = admin['EARLY'] + (admin['DUTCH'] if mobile else '')
    posts = []

    def intercept(route):
        request = route.request
        if request.method != 'GET':
            posts.append(request.method)
            return route.abort()
        url = urldefrag(request.url).url
        if url in (SETTINGS, REPORTS):
            reply = site.request('admin', url, early=early, after=admin['SCREEN'])
            assert reply.status == 200
            return route.fulfill(content_type='text/html', body=reply.body)
        if not url.startswith(BASE + '/') or urlsplit(url).path.endswith('.php'):
            return route.abort()
        return asset(site, route)

    def fits(control):
        return control.evaluate("""(element, width) => {
            const r = element.getBoundingClientRect();
            return innerWidth === width && r.width > 0 && r.height > 0 &&
                r.left + scrollX >= -1 && r.right + scrollX <= width + 1 &&
                element.scrollWidth <= element.clientWidth + 1;
        }""", width)

    def activate(control):
        expect(control).to_be_visible()
        assert fits(control)
        control.tap() if mobile else control.press('Enter')

    with browser.new_context(viewport={'width': width, 'height': 844}, is_mobile=mobile,
                             has_touch=mobile, service_workers='block') as context:
        context.route('**/*', intercept)
        page = context.new_page()
        page.set_default_timeout(15000)
        page.goto(SETTINGS)
        activate(page.locator('#yt-news-delivery-settings a#yt-news-email-results-link'))
        expect(page).to_have_url(REPORTS + '#yt-news-email-results')
        expect(page.locator('.ytn-tabs a[aria-current=page]')).to_have_attribute('href', REPORTS)
        section = page.locator('section#yt-news-email-results')
        expect(section.locator('h2')).to_have_text('Recente e-mailtests' if mobile else 'Recent email tests')
        history = section.locator('details#yt-news-test-history')
        summary = history.locator('summary')
        expect(summary).to_contain_text('Testgeschiedenis bekijken' if mobile else 'View test history')
        table = history.locator('table')
        expect(table).to_be_hidden()
        check(fits(section), label + ' opens Reports with the test history collapsed')
        activate(summary)
        expect(table).to_be_visible()
        rows = table.locator('tbody tr')
        expect(rows).to_have_count(5)
        results = rows.evaluate_all('rows => rows.map(row => row.dataset.result)')
        check(results == ['uncertain', 'accepted', 'local-smtp', 'failed', 'local-wordpress'],
              label + ' shows the five outcomes newest first and omits the download')
        for i, receipt in enumerate(reversed(receipts[:-1])):
            stamp = rows.nth(i).locator('time')
            instant = datetime.fromtimestamp(receipt[1], timezone.utc)
            expect(stamp).to_have_attribute('datetime', instant.strftime('%Y-%m-%dT%H:%M:%SZ'))
            expect(stamp).to_contain_text(instant.astimezone(ZONE).strftime('%H:%M:%S'))
        check(fits(section) and fits(table), label + ' fits the expanded history with site-local timestamps')
        expect(section.locator('form, input, button')).to_have_count(0)
        markup = section.inner_html()
        check(not any(row[0] in markup or row[2] in markup for row in receipts),
              label + ' omits receipt identifiers and bindings')
        if os.getenv('YTN_SHOTS'):
            folder = Path(os.environ['YTN_SHOTS'])
            folder.mkdir(exist_ok=True, parents=True)
            section.screenshot(path=folder / ('email-results-mobile.png' if mobile else 'email-results-desktop.png'))
        activate(section.locator('a#yt-news-email-settings-link'))
        expect(page).to_have_url(SETTINGS + '#yt-news-delivery-settings')
        expect(page.locator('#yt-news-delivery-settings')).to_be_visible()
        current = site.request(after="echo substr(get_option('yt_news_test_receipts_v1'), 65);").json
        check(not posts and current == receipts, label + ' returns to Settings without submitting or changing any test')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) != 2 or os.getenv('YT_NEWS_DISPOSABLE') != 'yes':
        raise SystemExit('python3 tests/editor/email-results-browser.py CANDIDATE.zip')
    with Site(plugin=sys.argv[1]) as site, sync_playwright() as pw:
        receipts = site.request(after=SEED).json
        browser = pw.chromium.launch(executable_path=os.getenv('YT_NEWS_CHROMIUM', '/usr/bin/chromium'))
        try:
            for mobile in (False, True):
                exercise(browser, site, receipts, mobile)
        finally:
            browser.close()
