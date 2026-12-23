"""Use the newsletter workflow on a private WordPress fixture with keyboard and touch."""
import os
from html import escape
from pathlib import Path
from runpy import run_path
import sys
from urllib.parse import parse_qsl, urlsplit

from playwright.sync_api import expect, sync_playwright

from harness import BASE, Site
from navigation import intercept as asset
from roundtrip import check, param

HERE = Path(__file__).resolve().parent
admin = run_path(str(HERE / 'admin-tabs.py'))
flow = run_path(str(HERE / 'newsletter-flow.py'))
from audience import rows, run
from campaigns import count, state

DRAFTS = admin['ADMIN'] + 'yt-news-newsletters'
HISTORY = admin['ADMIN'] + 'yt-news-campaigns'
SELECT = 'yt_news_select_recipients'
SAVE = 'yt_news_capture_audience_snapshot'
SUBJECT = 'Harbour notes — winter edition'


def exercise(browser, site, draft, list_id, mobile):
    label = 'Dutch mobile' if mobile else 'English desktop'
    width = 390 if mobile else 1366
    recorder = (HERE / 'wordpress-trial-fixture.php').read_text().removeprefix('<?php')
    early = recorder + admin['EARLY'] + (admin['DUTCH'] if mobile else '')
    posts = []
    before, saved = count(site), len(rows(site))

    def intercept(route):
        req = route.request
        if req.method == 'POST' and req.url == BASE + '/wp-admin/admin-post.php':
            fields = dict(parse_qsl(req.post_data or '', keep_blank_values=True))
            # Only create a private copy and save an audience. Reject mail and approvals.
            posts.append(fields['action'])
            if posts == [SELECT]:
                assert fields['draft'] == str(draft) and fields['route'] == 'wordpress'
            else:
                assert posts == [SELECT, SAVE] and fields['selection'] == str(list_id)
            reply = site.request('post', req.url, early=early, post=fields)
            assert (site.work / 'trial.json').read_text() == '[]'
            assert reply.status == 303 and reply.location.startswith(HISTORY + '&')
            assert param(reply.location, 'campaign') == (fields['request_id'] if len(posts) == 1 else fields['campaign'])
            # Playwright can skip interception on redirected requests. Load the verified
            # WordPress destination as a fresh GET so it also stays inside the fixture.
            refresh = '<meta http-equiv="refresh" content="0;url=' + escape(reply.location) + '">'
            return route.fulfill(content_type='text/html', body=refresh)
        if req.method != 'GET' or not req.url.startswith(BASE + '/'):
            return route.abort()
        if req.url.split('&', 1)[0] in (DRAFTS, HISTORY):
            reply = site.request('admin', req.url, early=early, after=admin['SCREEN'])
            assert reply.status == 200
            return route.fulfill(content_type='text/html', body=reply.body)
        if urlsplit(req.url).path.endswith('.php'):
            return route.abort()
        return asset(site, route)

    def activate(control):
        control.tap() if mobile else control.press('Enter')

    def fits(control):
        return control.evaluate("""(el, width) => {
            const r = el.getBoundingClientRect();
            return innerWidth === width && r.left + scrollX >= -1 && r.right + scrollX <= width + 1 &&
                r.width > 0 && r.height > 0 && (!el.clientWidth || el.scrollWidth <= el.clientWidth + 1);
        }""", width)

    with browser.new_context(viewport={'width': width, 'height': 844}, is_mobile=mobile,
                             has_touch=mobile, service_workers='block') as context:
        context.route('**/*', intercept)
        page = context.new_page()
        page.set_default_timeout(12000)
        wrap = page.locator('.ytn-header ~ .wrap')
        history = page.locator('.ytn-subtabs').get_by_role(
            'link', name='Opgeslagen mailings' if mobile else 'Saved mailings', exact=True)

        def verify(stage, step=None):
            expect(history).to_be_visible()
            expect(page.locator('.ytn-brand small')).to_have_text('Alfa 109' if mobile else 'Alpha 109')
            expect(wrap).to_be_visible()
            wording = page.locator('.ytn-header').inner_text() + wrap.inner_text()
            check(fits(history) and 'campaign' not in wording.lower() and 'campagne' not in wording.lower(),
                  label + ' uses newsletter and mailing labels during ' + stage)
            if step:
                steps = page.locator('.ytn-steps')
                expect(steps.locator('[aria-current=step]')).to_have_count(1)
                item = steps.locator('li').nth(step - 1)
                expect(item).to_have_attribute('aria-current', 'step')
                check(fits(steps) and fits(item), label + ' identifies the current step during ' + stage)
            if os.environ.get('YTN_SHOTS'):
                path = Path(os.environ['YTN_SHOTS'])
                path.mkdir(exist_ok=True, parents=True)
                suffix = '-mobile' if mobile else '-desktop'
                page.screenshot(path=path / ('flow-' + stage + suffix + '.png'), full_page=True)
            return wording

        page.goto(DRAFTS)
        verify('drafts')
        preview = page.locator('#yt-news-newsletter-' + str(draft)).get_by_role(
            'link', name='E-mailvoorbeeld' if mobile else 'Preview email', exact=True)
        activate(preview)
        expect(page).to_have_url(DRAFTS + '&preview=' + str(draft))
        select = page.locator('#yt-news-select-recipients').get_by_role(
            'button', name='Ontvangers selecteren' if mobile else 'Select recipients', exact=True)
        expect(select).to_be_visible()
        expect(page.locator('#yt-news-wordpress-trial-panel summary')).to_be_visible()
        expect(page.locator('#yt-news-wordpress-trial')).to_be_hidden()
        check(SUBJECT in verify('preview', 2) and fits(select) and not posts and count(site) == before,
              label + ' can proceed from preview without sending a test or saving a copy on page load')

        activate(select)
        choices = page.locator('#yt-news-review-audience')
        expect(choices).to_be_visible()
        mailing = param(page.url, 'campaign')
        expect(page).to_have_url(HISTORY + '&campaign=' + mailing)
        wording = verify('recipients', 2)
        route_name = 'WordPress-mail' if mobile else 'WordPress mail'
        check(posts == [SELECT] and count(site) == before + 1 and fits(choices)
              and wording.index(SUBJECT) < wording.index('Harbour readers')
              and wording.index(route_name) < wording.index('Harbour readers'),
              label + ' shows the subject and saved method before the list in one action')
        choice = choices.locator('input[name="lists[]"][value="' + str(list_id) + '"]')
        expect(choice).not_to_be_checked()
        choice.tap() if mobile else choice.press('Space')
        expect(choice).to_be_checked()
        review = choices.get_by_role('button', name='Testontvangers controleren' if mobile else 'Review test recipients')
        activate(review)
        save = page.locator('#yt-news-capture-audience').get_by_role(
            'button', name='Ontvangers opslaan' if mobile else 'Save recipients')
        expect(save).to_be_visible()
        total = 'Unieke testontvangers (1)' if mobile else 'Unique test recipients (1)'
        summary = verify('review')
        check('Harbour readers' in summary and total in summary and fits(save) and posts == [SELECT]
              and param(page.url, 'campaign') == mailing and len(rows(site)) == saved,
              label + ' reviews the selected list without saving or approving it')
        activate(save)
        page.wait_for_url(lambda url: 'snapshot=' in url)
        snapshot = param(page.url, 'snapshot')
        expect(wrap).to_contain_text('Opgeslagen ontvangers' if mobile else 'Saved recipients')
        check('Harbour readers' in verify('saved') and any(
            row['id'] == snapshot and row['campaign_id'] == mailing for row in rows(site)),
            label + ' saves the selection only for this newsletter copy')

        activate(history)
        expect(page).to_have_url(HISTORY)
        verify('history')
        reopen = page.locator('#yt-news-campaign-' + mailing).get_by_role(
            'link', name='Mailing openen' if mobile else 'Open mailing', exact=True)
        expect(reopen).to_be_visible()
        activate(reopen)
        expect(page).to_have_url(HISTORY + '&campaign=' + mailing)
        expect(page.locator('a[href*="snapshot=' + snapshot + '"]')).to_have_count(1)
        check(posts == [SELECT, SAVE] and state(site)[2] and count(site) == before + 1
              and len(rows(site)) == saved + 1 and (site.work / 'trial.json').read_text() == '[]',
              label + ' reopens the saved selection without another copy, approval or mail')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) != 2 or os.getenv('YT_NEWS_DISPOSABLE') != 'yes':
        raise SystemExit('python3 tests/editor/newsletter-flow-browser.py CANDIDATE.zip')
    with Site(plugin=sys.argv[1]) as site, sync_playwright() as pw:
        draft, _, _, list_id = flow['setup'](site)
        assert run(site, 'echo json_encode($c->initialize() === true && $a->initialize() === true);')
        browser = pw.chromium.launch(executable_path=os.getenv('YT_NEWS_CHROMIUM', '/usr/bin/chromium'))
        try:
            for mobile in (False, True):
                exercise(browser, site, draft, list_id, mobile)
        finally:
            browser.close()
