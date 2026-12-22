"""Review one requested subscriber confirmation in a disposable, intercepted browser."""
import os
from html import escape
from pathlib import Path
from runpy import run_path
import sys
from urllib.parse import parse_qsl, urlsplit

from playwright.sync_api import expect, sync_playwright

from harness import BASE
from navigation import intercept as asset
from opt_in_site import CORE, UNSUBSCRIBE, OptInSite, link, post, setup
from roundtrip import check, param

shell = run_path(str(Path(__file__).with_name('admin-tabs.py')))
DIRECTORY = shell['ADMIN'] + 'yt-news-subscribers'
POST = BASE + '/wp-admin/admin-post.php'


def exercise(browser, site, mobile):
    label = 'Dutch mobile' if mobile else 'English desktop'
    data = setup(site, 'nl_NL' if mobile else 'en_US')
    early = shell['EARLY'] + (shell['DUTCH'] if mobile else '')
    attempts = []
    url = DIRECTORY + '&subscriber=' + data['id']

    def intercept(route):
        req = route.request
        if not req.url.startswith(BASE + '/'):
            return route.abort()
        if req.method == 'GET' and req.url.startswith(DIRECTORY + '&'):
            reply = site.request('admin', req.url, early=early, after=shell['SCREEN'])
            assert reply.status == 200
            return route.fulfill(content_type='text/html', body=reply.body)
        if req.method == 'POST' and req.url in (POST, UNSUBSCRIBE):
            fields = dict(parse_qsl(req.post_data, keep_blank_values=True))
            if req.url == UNSUBSCRIBE or fields['action']=='yt_news_review_unsubscribe':
                reply=site.request('post', req.url, post=fields, uid=1, early=early)
                assert reply.status==200
                return route.fulfill(content_type='text/html', body=reply.body)
        if req.method == 'POST' and req.url == POST:
            fields = dict(parse_qsl(req.post_data, keep_blank_values=True))
            assert fields['action']=='yt_news_opt_in' and fields['subscriber']==data['id']
            reply,calls = post(site,fields,CORE+early)
            attempts.extend(calls)
            if fields['step']=='review':
                assert not calls and reply.status == 200
                return route.fulfill(content_type='text/html',body=reply.body)
            assert fields['step']=='send' and param(reply.location,'optin')=='accepted'
            assert reply.status==303 and reply.location.startswith(DIRECTORY+'&')
            # Keep the second navigation inside the same disposable interception.
            refresh = '<meta http-equiv="refresh" content="0;url=' + escape(reply.location) + '">'
            return route.fulfill(content_type='text/html', body=refresh)
        if req.method != 'GET' or urlsplit(req.url).path.endswith('.php'):
            return route.abort()
        return asset(site,route)

    def press(control):
        control.tap() if mobile else control.click()

    with browser.new_context(viewport={'width': 390 if mobile else 1366, 'height': 850}, is_mobile=mobile,
                             has_touch=mobile, service_workers='block') as context:
        context.route('**/*',intercept)
        page=context.new_page()
        page.set_default_timeout(10000)

        def layout(name,locator):
            expect(locator).to_be_visible()
            if os.getenv('YTN_SHOTS'):
                path=Path(os.environ['YTN_SHOTS'])
                path.mkdir(exist_ok=True,parents=True)
                locator.screenshot(path=path/(name+('-mobile' if mobile else '-desktop')+'.png'))
            check(locator.evaluate("""el => el.scrollWidth <= el.clientWidth + 1 &&
                  [...el.querySelectorAll('input, button, a, table, label')].every(node => {
                    const r=node.getBoundingClientRect();
                    return !r.width || (r.left+scrollX>=-1 && r.right+scrollX<=document.documentElement.clientWidth+1);
                  })"""), label+' fits '+name+' on screen')

        page.goto(url)
        form=page.locator('#yt-news-opt-in-'+str(data['list']))
        expect(form).to_be_visible()
        form.locator('[name=sender]').fill('The Garden Club')
        form.locator('[name=from]').fill('office@example.org')
        layout('opt-in-settings',form.locator('xpath=../..'))
        press(form.locator('button'))
        review=page.locator('#yt-news-opt-in-approve')
        expect(review).to_be_visible()
        layout('opt-in-approval',page.locator('main'))
        expect(page.locator('blockquote')).to_have_text(data['notice'])
        box=review.locator('[name=approve]')
        check(not attempts and not box.is_checked() and box.get_attribute('required') is not None
              and data['email'] in page.inner_text('main') and not page.locator('[name=mailbox]').count(),
              label+' shows a fixed recipient and requires separate approval')
        press(review.locator('a'))
        expect(form).to_be_visible()
        check(not attempts, label+' cancels the review without sending anything')
        form.locator('[name=sender]').fill('The Garden Club')
        form.locator('[name=from]').fill('office@example.org')
        press(form.locator('button'))
        press(box)
        press(review.locator('button'))
        expect(page.locator('.ytn-profile .notice')).to_be_visible(timeout=12000)
        expect(page.locator('.ytn-profile table')).to_contain_text('Wacht op bevestiging' if mobile else 'Awaiting confirmation')
        check(len(attempts)==1 and link(attempts[0]) not in page.content() and data['email'] not in page.url,
              label+' displays a pending subscription after exactly one local handoff')

        table=page.locator('.ytn-members')
        layout('unsubscribe-admin',table)
        press(table.locator('button'))
        choices=page.locator('#withdrawal')
        expect(choices).to_be_visible()
        layout('unsubscribe-assistance',page.locator('main'))
        check(('namens de abonnee' if mobile else 'acting for the subscriber') in page.inner_text('main')
              and data['email'] not in page.content(),label+' distinguishes assisted withdrawal from a public review')
        press(choices.locator('[value=list]'))
        expect(page.locator('[role=status]')).to_be_visible()
        page.goto(url)
        expect(table).to_contain_text('Afgemeld' if mobile else 'Unsubscribed')
        check(not form.count() and len(attempts)==1 and not page.locator('#yt-news-list option[value="'+str(data['list'])+'"]').count(),
              label+' shows a withdrawn list without offering to resend or re-add it')


if __name__ == '__main__':
    if len(sys.argv)!=2 or not __debug__ or os.getenv('YT_NEWS_DISPOSABLE')!='yes':
        raise SystemExit('Supply the installer in a disposable environment.')
    with sync_playwright() as pw:
        browser = pw.chromium.launch(executable_path=os.getenv('YT_NEWS_CHROMIUM','/usr/bin/chromium'))
        try:
            for mobile in (False,True):
                with OptInSite(plugin=sys.argv[1]) as site:
                    exercise(browser,site,mobile)
        finally:
            browser.close()
