"""Review and cancel a saved campaign in offline WordPress with keyboard and touch."""
import os
from pathlib import Path
from runpy import run_path
import sys
from urllib.parse import parse_qsl, urlsplit

from playwright.sync_api import expect, sync_playwright

from harness import BASE, Site
from navigation import intercept as asset
from roundtrip import check
from review_preview import review_preview
from review_download import review_download, serve_review_file

HERE = Path(__file__).resolve().parent
admin = run_path(str(HERE / 'admin-tabs.py'))
capture = run_path(str(HERE / 'campaign-test.py'))
trial = run_path(str(HERE / 'wordpress-trial.py'))


def exercise(browser, site, campaign, mobile):
    label = 'Dutch mobile' if mobile else 'English desktop'
    width = 390 if mobile else 1366
    url = BASE + capture['URL'] + '&campaign=' + campaign
    early = trial['FIXTURE'] + admin['EARLY'] + (admin['DUTCH'] if mobile else '')
    posts = []

    def intercept(route):
        req = route.request
        if req.method == 'GET' and req.url == url:
            reply = site.request('admin', url, early=early, after=admin['SCREEN'])
        elif req.method == 'POST' and req.url == BASE + '/wp-admin/admin-post.php':
            fields = dict(parse_qsl(req.post_data or '', keep_blank_values=True))
            posts.append(fields.get('step'))
            # Reject confirmation and unrelated actions before dispatching to WordPress.
            assert posts in (['review'], ['review', 'download'], ['review', 'download', 'download'])
            assert 'approve' not in fields
            assert fields['action'] == 'yt_news_wordpress_trial' and fields['campaign'] == campaign
            assert fields['campaign_digest'] and 'draft' not in fields
            assert all(fields[key] == value for key, value in trial['IDENTITY'].items())
            reply = site.request('post', req.url, early=early, post=fields)
            assert (site.work / 'trial.json').read_text() == '[]'
            if fields['step'] == 'download':
                return serve_review_file(route, reply, fields)
        elif req.method == 'GET' and req.url.startswith(BASE + '/') and not urlsplit(req.url).path.endswith('.php'):
            return asset(site, route)
        else:
            return route.abort()
        assert reply.status == 200
        headers = {key: reply.headers[key][-1].split(':', 1)[1].strip()
                   for key in ('cache-control', 'content-security-policy', 'referrer-policy') if key in reply.headers}
        return route.fulfill(content_type='text/html', headers=headers, body=reply.body)

    def activate(control):
        control.tap() if mobile else control.press('Enter')

    def fits(container):
        return container.evaluate("""(el, width) => {
            const controls = [...el.querySelectorAll('summary, input:not([type=hidden],[type=radio]), button, a')];
            return innerWidth === width && [el, ...controls].every(item => {
                const r = item.getBoundingClientRect();
                return r.left >= -1 && r.right <= innerWidth + 1 && r.width > 0 &&
                    (!item.clientWidth || item.scrollWidth <= item.clientWidth + 1);
            });
        }""", width)

    with browser.new_context(viewport={'width': width, 'height': 844}, is_mobile=mobile,
                             has_touch=mobile, accept_downloads=True, service_workers='block') as context:
        context.route('**/*', intercept)
        page = context.new_page()
        page.set_default_timeout(12000)
        page.goto(url)
        offline = page.locator('#yt-news-campaign-test-panel')
        download = offline.locator('#yt-news-campaign-test')
        panel = page.locator('#yt-news-wordpress-trial-panel')
        summary = panel.locator('summary')
        expect(summary).to_have_text('Testmail van deze mailing versturen' if mobile else 'Send a test of this mailing')
        form = panel.locator('#yt-news-wordpress-trial')
        expect(form).to_be_hidden()
        expect(download).to_be_hidden()
        activate(offline.locator('summary'))
        expect(download.locator('[name=mailbox]')).to_have_value('preview@example.invalid')
        expect(download.get_by_role('button')).to_contain_text('.eml')
        expect(form).to_be_hidden()
        check(fits(offline) and not posts, label + ' offers the offline file separately from the email test')

        activate(offline.locator('summary'))
        activate(summary)
        expect(form).to_be_visible()
        expect(download).to_be_hidden()
        expect(form.locator('[name=mailbox]')).to_have_value('')
        check(fits(panel) and not posts, label + ' starts a campaign review with an empty recipient field')
        for key, value in trial['IDENTITY'].items():
            form.locator('[name=' + key + ']').fill(value)
        activate(form.get_by_role('button', name='Testmail controleren' if mobile else 'Review test email'))

        main = page.locator('main')
        confirm = main.locator('#yt-news-wordpress-confirm')
        expect(confirm.locator('[name=campaign]')).to_have_value(campaign)
        approval = confirm.locator('[name=approve]')
        expect(approval).to_be_visible()
        expect(approval).not_to_be_checked()
        expect(main).to_contain_text('[YT News test] Vóór de zomer 🌿')
        check(fits(main) and all(value in main.inner_text() for value in trial['IDENTITY'].values())
              and 'Later newsletter edit' not in main.inner_text()
              and approval.evaluate('el => el.required && el.validity.valueMissing'),
              label + ' shows the original campaign subject, sender, recipient and required unchecked approval')
        review_preview(page, 'campaign-trial', mobile, trial['IDENTITY'], 'Water the roots before the sun gets hot.')
        review_download(page, site, mobile, trial, 'Vóór de zomer 🌿')
        activate(main.get_by_role('link', name='Annuleren' if mobile else 'Cancel'))
        expect(page).to_have_url(url + '#yt-news-wordpress-trial-panel')
        expect(summary).to_be_visible()
        expect(page.locator('h3 bdi').first).to_have_text('Vóór de zomer 🌿')
        check(posts == ['review', 'download', 'download'] and (site.work / 'trial.json').read_text() == '[]',
              label + ' cancels back to this campaign without approval or mail')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) != 2 or os.getenv('YT_NEWS_DISPOSABLE') != 'yes':
        raise SystemExit('python3 tests/editor/campaign-trial-browser.py CANDIDATE.zip')
    with Site(plugin=sys.argv[1]) as site, sync_playwright() as pw:
        campaign, _ = capture['prepare'](site)
        browser = pw.chromium.launch(executable_path=os.getenv('YT_NEWS_CHROMIUM', '/usr/bin/chromium'))
        try:
            exercise(browser, site, campaign, False)
            exercise(browser, site, campaign, True)
        finally:
            browser.close()
