"""Review and check an approved group in offline Chromium without a mail handoff."""
from html import unescape
import os
from pathlib import Path
from runpy import run_path
import sys
from urllib.parse import parse_qsl, unquote_plus, urlsplit

from playwright.sync_api import expect, sync_playwright

from audience import run
from harness import BASE
from navigation import intercept as asset
from opt_in_site import OptInSite
from roundtrip import check, param

HERE = Path(__file__).resolve().parent
single = run_path(str(HERE / 'newsletter-single.py'))
admin = run_path(str(HERE / 'admin-tabs.py'))
HISTORY = admin['ADMIN'] + 'yt-news-campaigns'
POST = BASE + '/wp-admin/admin-post.php'
REVIEW, CHECK = 'yt_news_review_group', 'yt_news_check_group'


def fits(panel):
    return panel.evaluate("""root => document.documentElement.scrollWidth <= innerWidth + 1 &&
        [root, ...root.querySelectorAll('label,textarea,a,button,h1,h2,h3,p,li,progress')].every(el => {
            const r = el.getBoundingClientRect();
            return !r.width || (r.left + scrollX >= -1 && r.right + scrollX <= innerWidth + 1 &&
                (!el.clientWidth || el.scrollWidth <= el.clientWidth + 1));
        })""")


def exercise(browser, site, mobile):
    label = 'Dutch mobile Advanced' if mobile else 'English desktop Easy'
    locale = admin['DUTCH'] if mobile else ''
    early = single['CORE'] + admin['EARLY'] + locale + "add_filter('pre_option_show_avatars','__return_zero');"
    mode = 'advanced' if mobile else 'easy'
    assert run(site, "update_user_meta(get_current_user_id(),'yt_news_interface_mode','" + mode + "');"
               "echo json_encode(\\YTNews\\InterfaceMode::advanced());") == mobile
    approval = single['approval']
    data = approval['setup'](site)
    data['tokens'].append(approval['fixture']['confirm'](site, data['fresh']))
    data['selection'] = approval['save'](site, data['campaign'], data['lists'], expected=2)
    single['ready']['queue']['approve'](site, data)
    site.now = run(site, 'echo json_encode(time());') + 3601
    chosen = [data['fresh']['email'], data['first']['email']]
    url = HISTORY + '&campaign=' + data['campaign']
    private = approval['private'](data) + ['yt_news_unsubscribe#', 'yt_news_confirm_subscription#']
    recorder = site.work / 'approval-trial.json'
    posts, external = [], []

    def safe(value, selected=False):
        decoded = unquote_plus(unescape(str(value)))
        return all(secret not in decoded for secret in private if not selected or secret not in chosen)

    def intercept(route):
        req = route.request
        assert safe(req.url) and safe(req.headers) and data['digest'] not in req.url
        if not req.url.startswith(BASE + '/'):
            external.append(req.resource_type)
            return route.abort()
        if req.method == 'POST' and req.url == POST:
            fields = dict(parse_qsl(req.post_data, keep_blank_values=True))
            action = fields['action']
            assert fields['campaign'] == data['campaign'] and fields['digest'] == data['digest'] and fields['_wpnonce']
            if action == REVIEW:
                assert fields['emails'].splitlines() == chosen and safe(req.post_data, True)
            else:
                assert action == CHECK and 'emails' not in fields and fields['binding'] and safe(req.post_data)
            posts.append(action)
            reply, submitted = single['post'](site, fields, early=locale)
            assert reply.status == 200 and not reply.location and not reply.stderr and not submitted
            assert safe(reply.headers) and safe(reply.body, action == REVIEW)
            headers = {k:reply.headers[k][-1].split(':', 1)[1].strip() for k in
                       ('cache-control', 'referrer-policy', 'content-security-policy', 'x-frame-options')}
            assert 'no-store' in headers['cache-control'] and headers['referrer-policy'] == 'no-referrer'
            assert "default-src 'none'" in headers['content-security-policy']
            return route.fulfill(content_type='text/html', headers=headers, body=reply.body)
        assert safe(req.post_data or '')
        if req.method != 'GET':
            assert not req.is_navigation_request()
            return route.abort()
        if req.url.split('&', 1)[0] == HISTORY:
            reply = site.request('admin', req.url, early=early, after=admin['SCREEN'])
            assert reply.status == 200 and not reply.location and safe(reply.headers) and safe(reply.body)
            assert recorder.read_text() == '[]'
            return route.fulfill(content_type='text/html', body=reply.body)
        if urlsplit(req.url).path.endswith('.php'):
            return route.abort()
        return asset(site, route)

    def activate(control):
        expect(control).to_be_visible()
        control.tap() if mobile else control.press('Enter')

    width = 390 if mobile else 1366
    with browser.new_context(viewport={'width':width, 'height':844}, is_mobile=mobile, has_touch=mobile,
                             java_script_enabled=mobile, service_workers='block', offline=True) as context:
        context.route('**/*', intercept)
        page = context.new_page()
        page.set_default_timeout(22000)
        page.goto(url)
        expect(page.locator('.ytn-tabs a[aria-current=page]')).to_have_text('Campagnes' if mobile else 'Newsletters')
        panel = page.locator('#yt-news-group')
        if not mobile:
            expect(panel).to_be_hidden()
            activate(page.locator('#yt-news-advanced > summary'))
        expect(panel.get_by_role('heading')).to_have_text('Een kleine groep controleren' if mobile else 'Check a small group')
        emails = panel.get_by_role('textbox')
        expect(emails).to_have_accessible_name('E-mailadressen van abonnees' if mobile else 'Subscriber email addresses')
        expect(emails).to_have_value('')
        expect(emails).to_have_attribute('autocomplete', 'off')
        review = panel.get_by_role('button', name='Groep bekijken' if mobile else 'Review group', exact=True)
        activate(review)
        expect(emails).to_be_focused()
        check(fits(panel) and emails.evaluate('el => el.validity.valueMissing') and not posts,
              label + ' offers a blank, labelled group field and requires input before review')

        emails.fill('\n'.join(chosen))
        activate(review)
        main = page.get_by_role('main')
        expect(main.locator('h1')).to_have_text('Groep bekijken' if mobile else 'Review group')
        expect(main.locator('li bdi')).to_have_text(chosen)
        expect(main.locator('li[data-checked=no] small')).to_have_text(['Nog te controleren' if mobile else 'To check'] * 2)
        expect(main).to_contain_text(data['profile']['subject'])
        simulation = 'Dit is een simulatie. Er wordt geen e-mail verstuurd of ingepland.' if mobile else (
            'Simulation only. No email is sent or scheduled.')
        expect(main).to_contain_text(simulation)
        expect(main.get_by_role('progressbar')).to_have_attribute('value', '0')
        expect(main.get_by_role('progressbar')).to_have_attribute('max', '2')
        expect(main.locator('form')).to_have_count(1)
        assert safe(main.locator('form').inner_html()) and fits(main) and posts == [REVIEW]
        check(single['ready']['call'](site, data, 'status') is None and single['usage'](site)['hour'] == 0,
              label + ' privately reviews both confirmed addresses without preparing a queue or using slots')

        activate(main.get_by_role('button', name='Groep controleren' if mobile else 'Check group', exact=True))
        expect(main.locator('h1')).to_have_text('Groep gecontroleerd' if mobile else 'Group checked')
        expect(main).to_contain_text(simulation)
        expect(main.get_by_role('progressbar')).to_have_attribute('value', '2')
        expect(main.get_by_role('progressbar')).to_have_attribute('max', '2')
        expect(main.locator('form,button,input,textarea')).to_have_count(0)
        assert safe(page.content()) and fits(main) and posts == [REVIEW, CHECK]
        check(single['usage'](site)['hour'] == 2 and recorder.read_text() == '[]',
              label + ' completes two local checks and removes the addresses from the result')

        back = main.get_by_role('link', name='Terug naar de campagne' if mobile else 'Back to mailing', exact=True)
        assert param(back.get_attribute('href'), 'campaign') == data['campaign']
        activate(back)
        expect(emails).to_be_visible()
        expect(emails).to_have_value('')
        assert urlsplit(page.url).fragment == 'yt-news-group' and safe(page.content()) and fits(panel)
        queue = page.locator('#yt-news-delivery-queue')
        expect(queue).to_have_attribute('data-held', '0')
        expect(queue).to_have_attribute('data-simulated', '2')
        expect(queue).to_have_attribute('data-attempted', '2')
        check(not external and posts == [REVIEW, CHECK] and single['record'](site, data) is None
              and not single['worker']['events'](site) and recorder.read_text() == '[]',
              label + ' returns to the open group panel with correct queue totals and no scheduled or real delivery')

        emails.fill('\n'.join(chosen))
        activate(review)
        expect(main.locator('li bdi')).to_have_text(chosen)
        expect(main.locator('li[data-checked=yes] small')).to_have_text(['Al gecontroleerd' if mobile else 'Already checked'] * 2)
        expect(main.locator('form,button')).to_have_count(0)
        expect(main.get_by_role('progressbar')).to_have_attribute('value', '2')
        check(not external and posts == [REVIEW, CHECK, REVIEW] and fits(main)
              and single['usage'](site)['hour'] == 2 and recorder.read_text() == '[]',
              label + ' marks both returning readers as checked without offering or charging for another check')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) != 2 or os.getenv('YT_NEWS_DISPOSABLE') != 'yes':
        raise SystemExit('YT_NEWS_DISPOSABLE=yes python3 tests/editor/newsletter-group-browser.py CANDIDATE.zip')
    with sync_playwright() as pw:
        browser = pw.chromium.launch(executable_path=os.getenv('YT_NEWS_CHROMIUM', '/usr/bin/chromium'))
        try:
            for mobile in (False, True):
                with OptInSite(plugin=sys.argv[1]) as site:
                    exercise(browser, site, mobile)
        finally:
            browser.close()
