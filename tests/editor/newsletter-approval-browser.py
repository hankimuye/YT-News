"""Final review, explicit approval and a later withdrawal in offline WordPress and Chromium."""
from html import escape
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
admin = run_path(str(HERE / 'admin-tabs.py'))
approval = run_path(str(HERE / 'newsletter-approval.py'))
storage = approval['storage']
HISTORY = admin['ADMIN'] + 'yt-news-campaigns'
INIT = 'yt_news_init_newsletter_approvals'
APPROVE = 'yt_news_approve_newsletter'


def open_advanced(page, mobile):
    """A normal page visit leaves the legacy controls behind the native disclosure."""
    summary = page.locator('details.ytn-advanced > summary')
    expect(summary).to_have_text('Geavanceerde controles' if mobile else 'Advanced checks')
    if page.locator('details.ytn-advanced:not([open])').count():
        summary.tap() if mobile else summary.press('Enter')
    expect(page.locator('details.ytn-advanced[open]')).to_have_count(1)


def exercise(browser, site, mobile):
    label = 'Dutch mobile' if mobile else 'English desktop'
    width = 390 if mobile else 1366
    early = approval['CORE'] + admin['EARLY'] + (admin['DUTCH'] if mobile else '')
    data = approval['setup'](site)
    campaign, selection, profile = data['campaign'], data['selection'], data['profile']
    url = HISTORY + '&campaign=' + campaign
    private = approval['private'](data)
    recorder = site.work / 'approval-trial.json'
    posts = []
    before = storage(site)

    def intercept(route):
        req = route.request
        public = unquote_plus(req.url) + unquote_plus(req.post_data or '')
        assert not any(value in public for value in private), 'A browser request contains subscriber data'
        if req.method == 'POST' and req.url == BASE + '/wp-admin/admin-post.php':
            fields = dict(parse_qsl(req.post_data or '', keep_blank_values=True))
            assert fields['campaign'] == campaign and fields['subscriber_selection'] == selection and fields['_wpnonce']
            assert fields['action'] == (APPROVE if posts else INIT)
            if posts:
                assert posts == [INIT] and fields['ack'] == 'yes'
            posts.append(fields['action'])
            reply = approval['post'](site, fields, early)
            assert reply.location.startswith(HISTORY + '&') and approval['posted_to_review'](reply, data)
            assert not any(value in unquote_plus(reply.location) for value in private)
            # A fresh navigation keeps the redirect inside the intercepted fixture.
            refresh = '<meta http-equiv="refresh" content="0;url=' + escape(reply.location) + '">'
            return route.fulfill(content_type='text/html', body=refresh)
        if req.method != 'GET' or not req.url.startswith(BASE + '/'):
            assert not req.is_navigation_request()
            return route.abort()
        if req.url.split('&', 1)[0] == HISTORY:
            reply = site.request('admin', req.url, early=early, after=admin['SCREEN'])
            assert reply.status == 200 and not reply.location
            return route.fulfill(content_type='text/html', body=reply.body)
        if urlsplit(req.url).path.endswith('.php'):
            return route.abort()
        return asset(site, route)

    def activate(control, key='Enter'):
        control.tap() if mobile else control.press(key)

    def fits(panel):
        return panel.evaluate("""(root, width) => innerWidth === width &&
            [root, ...root.querySelectorAll('a, button, iframe, dt, dd, label, pre, summary')].every(el => {
                const r = el.getBoundingClientRect();
                return !r.width || (r.left + scrollX >= -1 && r.right + scrollX <= width + 1 &&
                    (!el.clientWidth || el.scrollWidth <= el.clientWidth + 1));
            })""", width)

    def shot(panel, stage):
        if os.getenv('YTN_SHOTS'):
            path = Path(os.environ['YTN_SHOTS'])
            path.mkdir(exist_ok=True, parents=True)
            suffix = '-mobile' if mobile else '-desktop'
            panel.screenshot(path=path / ('newsletter-' + stage + suffix + '.png'))

    with browser.new_context(viewport={'width': width, 'height': 844}, is_mobile=mobile,
                             has_touch=mobile, service_workers='block') as context:
        context.route('**/*', intercept)
        page = context.new_page()
        page.set_default_timeout(15000)
        page.goto(url + '&subscriber_selection=' + selection)
        final = page.locator('#yt-news-saved-subscribers a[data-final-review]')
        expect(final).to_have_accessible_name('Controleren en verzenden' if mobile else 'Review and send')
        expect(page.locator('#yt-news-approve-newsletter')).to_have_count(0)
        activate(final)
        review = page.locator('#yt-news-final-review')
        init = page.locator('#yt-news-init-newsletter-approvals button')
        form = page.locator('#yt-news-approve-newsletter')
        expect(init).to_be_attached()
        open_advanced(page, mobile)
        expect(init).to_be_visible()
        expect(form).to_have_count(0)
        check(param(page.url,'newsletter_review') == '1' and param(page.url,'subscriber_selection') == selection
              and not posts and before == storage(site) and fits(init),
              label + ' opens a private review without creating approval storage or changing the selection')

        activate(init)
        expect(form).to_be_attached()
        open_advanced(page, mobile)
        expect(form).to_be_visible()
        expect(init).to_have_count(0)
        state = storage(site)
        check(posts == [INIT] and state[1:] == before[1:] and recorder.read_text() == '[]',
              label + ' sets up approvals once and returns to the same selection without scheduling or sending')

        sender = review.locator('[data-newsletter-sender]')
        recipients = review.locator('[data-newsletter-recipients]')
        expect(sender).to_be_visible()
        expect(recipients).to_be_visible()
        expect(recipients.locator('[data-recipient-count]')).to_have_text('1')
        expect(review).to_contain_text(profile['subject'])
        expect(review).to_contain_text('WordPress-mail' if mobile else 'WordPress mail')
        check(all(profile[k] in sender.inner_text() for k in ('sender','from','reply','contact'))
              and all(data[k]['title'] in recipients.inner_text() for k in ('first','second'))
              and not any(value in page.content() for value in private),
              label + ' shows the sender, reply address, contact and two lists for one recipient without exposing identities')

        # The newsletter itself retains the language of its saved draft in either admin locale.
        frame = review.locator('iframe')
        plain = review.locator('pre').first
        for item in (frame, plain):
            for details in item.locator('xpath=ancestor::details').all():
                if details.get_attribute('open') is None:
                    activate(details.locator(':scope > summary'))
            expect(item).to_be_visible()
        expect(frame).to_have_attribute('sandbox','')
        expect(frame).to_have_attribute('referrerpolicy','no-referrer')
        body = page.frame_locator('#yt-news-final-review iframe').locator('body')
        expect(body).to_contain_text('Water the roots before')
        frame.scroll_into_view_if_needed()
        expect(frame).to_be_in_viewport(ratio=0.9)
        heading = body.get_by_text('This week in the garden', exact=True).first
        expect(heading).to_be_visible()
        expect(heading).to_be_in_viewport()
        check(body.evaluate('(el) => el.scrollWidth <= el.ownerDocument.documentElement.clientWidth + 1'),
              label + ' displays the newsletter heading in the viewport without horizontal scrolling inside the preview')
        shot(frame, 'html')
        check(not body.locator('[href], [src], [srcset], form, script').count() and 'Water the roots before' in plain.inner_text()
              and fits(review) and not page.locator('#yt-news-approve-rehearsal, #yt-news-capture-audience').count(),
              label + ' presents the saved HTML and plain text without rehearsal controls or horizontal overflow')
        box = form.locator('input[name=ack]')
        approve = form.get_by_role('button', name='Nieuwsbrief goedkeuren' if mobile else 'Approve newsletter', exact=True)
        expect(box).not_to_be_checked()
        expect(approve).to_be_visible()
        shot(review, 'final-review')
        if approve.is_enabled():
            activate(approve)
        expect(form).to_be_visible()
        check(posts == [INIT] and state == storage(site) and box.evaluate('el => !el.validity.valid'),
              label + ' refuses an unchecked approval without submitting the form')
        activate(box, 'Space')
        expect(box).to_be_checked()
        activate(approve)
        receipt = page.locator('#yt-news-newsletter-receipt')

        def receipt_state(current):
            expect(receipt).to_be_visible()
            expect(receipt).to_have_attribute('data-current', 'yes' if current else 'no')
            expect(form).to_have_count(0)
            expect(init).to_have_count(0)
            return (fits(receipt) and not any(value in receipt.inner_text() for value in private)
                    and recorder.read_text() == '[]' and posts == [INIT, APPROVE])

        assert receipt_state(True)
        saved = storage(site)
        receipt_row, = approval['approvals'](site)
        check(saved[1:] == before[1:] and receipt_row['campaign_id'] == campaign
              and receipt_row['snapshot_id'] == selection and saved != state,
              label + ' records one approval and shows a receipt without mail or queued work')
        shot(receipt, 'approved')
        page.reload()
        check(receipt_state(True) and saved == storage(site),
              label + ' refreshes the receipt without repeating approval')
        history = page.locator('.ytn-subtabs').get_by_role(
            'link', name='Opgeslagen mailings' if mobile else 'Saved mailings', exact=True)
        activate(history)
        reopen = page.locator('#yt-news-campaign-' + campaign).get_by_role(
            'link', name='Mailing openen' if mobile else 'Open mailing', exact=True)
        expect(reopen).to_be_visible()
        activate(reopen)
        check(receipt_state(True) and saved == storage(site),
              label + ' reopens the original receipt from Saved mailings')
        approval['fixture']['unsubscribe'](site, data['tokens'][0], 'all')
        withdrawn = storage(site)
        page.reload()
        check(receipt_state(False) and withdrawn == storage(site),
              label + ' flags a later withdrawal while retaining the original approval and keeping delivery disabled')
        shot(receipt, 'withdrawn')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) != 2 or os.getenv('YT_NEWS_DISPOSABLE') != 'yes':
        raise SystemExit('python3 tests/editor/newsletter-approval-browser.py CANDIDATE.zip')
    with sync_playwright() as pw:
        browser = pw.chromium.launch(executable_path=os.getenv('YT_NEWS_CHROMIUM','/usr/bin/chromium'))
        try:
            for mobile in (False, True):
                with OptInSite(plugin=sys.argv[1]) as site:
                    exercise(browser, site, mobile)
        finally:
            browser.close()
