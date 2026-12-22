"""Switch the current WordPress account between Easy and Advanced in offline Chromium."""
from html import escape
import os
from pathlib import Path
from runpy import run_path
import sys
from urllib.parse import parse_qsl, urlencode, urlsplit

from playwright.sync_api import expect, sync_playwright

from campaigns import count, raw, state
from harness import BASE
from navigation import intercept as asset
from opt_in_site import OptInSite
from roundtrip import check

HERE = Path(__file__).resolve().parent
admin = run_path(str(HERE / 'admin-tabs.py'))
approval = run_path(str(HERE / 'newsletter-approval.py'))
ADMIN = admin['ADMIN']
DRAFTS = ADMIN + 'yt-news-newsletters'
HISTORY = ADMIN + 'yt-news-campaigns'
SETTINGS = ADMIN + 'yt-news-settings'
INTERFACE = SETTINGS + '&section=interface'
SAVED = INTERFACE + '&mode_saved=1'
SAVE = 'yt_news_save_interface'
CREATE = 'yt_news_prepare_campaign'


def exercise(browser, site, mobile, data):
    label = 'Dutch mobile' if mobile else 'English desktop'
    width = 390 if mobile else 1366
    early = (approval['CORE'] + admin['EARLY'] + (admin['DUTCH'] if mobile else '')
             + "add_filter('pre_option_show_avatars','__return_zero');")
    draft = str(data['draft'])
    review = HISTORY + '&' + urlencode({'campaign': data['campaign'], 'subscriber_selection': data['selection'],
                                         'newsletter_review': '1'})
    before = raw(site, data['campaign'])
    initial = count(site)
    posts, created = [], []

    def intercept(route):
        req = route.request
        if req.url == BASE + '/wp-admin/admin-post.php' and req.method == 'POST':
            fields = dict(parse_qsl(req.post_data or '', keep_blank_values=True))
            action = fields['action']
            assert fields['_wpnonce']
            if action == CREATE:
                assert posts == [SAVE] and fields['draft'] == draft and fields['route'] == 'smtp'
                created.append(fields['request_id'])
                destination = HISTORY + '&campaign=' + created[0]
            else:
                assert action == SAVE and posts in ([], [SAVE, CREATE])
                assert fields['mode'] == ('easy' if posts else 'advanced')
                destination = SAVED
            posts.append(action)
            reply = site.request('post', req.url, early=early, post=fields)
            assert reply.status == 303 and reply.location == destination, (reply.status, reply.location)
            assert (site.work / 'approval-trial.json').read_text() == '[]'
            # Make the verified redirect a fresh request so it also goes through the offline WordPress fixture.
            refresh = '<meta http-equiv="refresh" content="0;url=' + escape(destination) + '">'
            return route.fulfill(content_type='text/html', body=refresh)
        if req.method != 'GET' or not req.url.startswith(BASE + '/'):
            assert not req.is_navigation_request()
            return route.abort()
        if req.url.startswith(ADMIN + 'yt-news'):
            reply = site.request('admin', req.url, early=early, after=admin['SCREEN'])
            assert reply.status == 200 and not reply.location, (req.url, reply.status)
            return route.fulfill(content_type='text/html', body=reply.body)
        if urlsplit(req.url).path.endswith('.php'):
            return route.abort()
        return asset(site, route)

    def activate(control, key='Enter'):
        control.tap() if mobile else control.press(key)

    with browser.new_context(viewport={'width': width, 'height': 844}, is_mobile=mobile, has_touch=mobile,
                             service_workers='block', offline=True) as context:
        context.route('**/*', intercept)
        page = context.new_page()
        page.set_default_timeout(20000)
        primary, secondary = page.locator('.ytn-tabs'), page.locator('.ytn-subtabs')
        preference = page.locator('a.ytn-mode-link')
        form = page.locator('#yt-news-interface-mode')
        radios = {mode: form.locator('input[type=radio][name=mode][value=' + mode + ']')
                  for mode in ('easy', 'advanced')}
        save = form.get_by_role('button', name='Wijzigingen opslaan' if mobile else 'Save changes', exact=True)
        mailings = secondary.locator('a[href="' + HISTORY + '"]')
        shortcut = page.locator('#yt-news-newsletter-' + draft + ' a[data-new-campaign]')
        manual = page.locator('#yt-news-final-review details.ytn-advanced')

        def verify(current, advanced):
            expect(primary.locator('a[aria-current=page]')).to_have_attribute('href', current)
            mode_names = ('Eenvoudige modus', 'Geavanceerde modus') if mobile else ('Easy mode', 'Advanced mode')
            expect(preference).to_have_accessible_name(mode_names[advanced])
            expect(preference).to_have_attribute('href', INTERFACE)
            expected = [ADMIN + slug for slug in admin['TABS']]
            if advanced:
                expected.insert(2, HISTORY)
                expect(primary.locator('a').nth(2)).to_have_text('Campagnes' if mobile else 'Campaigns')
                expect(mailings).to_have_count(0)
            assert primary.locator('a').evaluate_all('links => links.map(a => a.href)') == expected
            assert page.locator('.ytn-header a, #yt-news-interface-mode, #yt-news-interface-mode label, '
                                '#yt-news-interface-mode button, a[data-new-campaign], #yt-campaign-source, '
                                '#yt-campaign-route').evaluate_all("""(items, width) => {
                return innerWidth === width && document.documentElement.scrollWidth <= width + 1 &&
                    items.every(el => {
                        const r = el.getBoundingClientRect();
                        return r.left + scrollX >= -1 && r.right + scrollX <= width + 1 &&
                            (!el.clientWidth || el.scrollWidth <= el.clientWidth + 1);
                    });
            }""", width), page.url

        def follow(url, sub=False):
            activate((secondary if sub else primary).locator('a[href="' + url + '"]'))
            expect(page).to_have_url(url)

        def settings(mode):
            if mode == 'easy':
                follow(SETTINGS)
                follow(INTERFACE, sub=True)
            else:
                activate(preference)
                expect(page).to_have_url(INTERFACE)
            expect(secondary.locator('a[aria-current=page]')).to_have_attribute('href', INTERFACE)
            expect(secondary.locator('a[aria-current=page]')).to_have_text('Interface')
            expect(page.locator('#yt-news-delivery-settings, #yt-news-contact-page, input[name=pending_days]')).to_have_count(0)
            expect(form.get_by_role('radio')).to_have_count(2)
            expect(radios['easy']).to_have_accessible_name('Eenvoudig' if mobile else 'Easy')
            expect(radios['advanced']).to_have_accessible_name('Geavanceerd' if mobile else 'Advanced')
            expect(radios[mode]).to_be_checked()
            expect(save).to_be_visible()
            verify(SETTINGS, mode == 'advanced')
            if os.environ.get('YT_NEWS_MODE_SHOTS'):
                path = Path(os.environ['YT_NEWS_MODE_SHOTS'])
                path.mkdir(exist_ok=True, parents=True)
                name = 'nl-mobile' if mobile else 'en-desktop'
                page.screenshot(path=path / (mode + '-' + name + '.png'), full_page=True)
                if not mobile:
                    with browser.new_context(viewport={'width': 402, 'height': 874}, is_mobile=True, has_touch=True,
                                             device_scale_factor=2, service_workers='block', offline=True) as phone:
                        phone.route('**/*', intercept)
                        screen = phone.new_page()
                        screen.goto(INTERFACE)
                        expect(screen.locator('#yt-news-interface-mode input[value=' + mode + ']')).to_be_checked()
                        screen.screenshot(path=path / (mode + '-en-mobile.png'), full_page=True)
                        screen.locator('.ytn-header ~ .wrap').screenshot(path=path / (mode + '-en-panel.png'))

        def switch(mode):
            activate(radios[mode], 'Space')
            expect(radios[mode]).to_be_checked()
            verify(SETTINGS, mode == 'easy')
            activate(save)
            expect(page).to_have_url(SAVED)
            expect(radios[mode]).to_be_checked()
            verify(SETTINGS, mode == 'advanced')
            submitted = posts.copy()
            page.reload()
            expect(radios[mode]).to_be_checked()
            verify(SETTINGS, mode == 'advanced')
            assert posts == submitted

        page.goto(DRAFTS)
        verify(DRAFTS, False)
        expect(shortcut).to_have_count(0)
        expect(mailings).to_have_text('Opgeslagen mailings' if mobile else 'Saved mailings')
        page.goto(review)
        verify(DRAFTS, False)
        expect(manual).to_have_js_property('open', False)
        expect(page.locator('#yt-news-prepare-delivery')).to_be_visible()
        settings('easy')
        check(not posts, label + ' starts in Easy with saved mailings under Newsletters and manual checks collapsed')
        switch('advanced')
        check(posts == [SAVE] and count(site) == initial,
              label + ' saves the preference once, adds the Campaigns tab and preserves it across refresh')

        follow(DRAFTS)
        verify(DRAFTS, True)
        target = HISTORY + '&draft=' + draft
        expect(shortcut).to_have_accessible_name('Campagne maken' if mobile else 'Create campaign')
        activate(shortcut)
        expect(page).to_have_url(target)
        verify(HISTORY, True)
        expect(page.locator('#yt-news-prepare-campaign')).to_be_visible()
        follow(HISTORY)
        verify(HISTORY, True)
        new = page.locator('details#yt-news-new-campaign')
        expect(new).to_have_js_property('open', True)
        expect(new.locator('summary')).to_have_text('Nieuwe campagne' if mobile else 'New campaign')
        new.locator('#yt-campaign-source').select_option(draft)
        activate(new.get_by_role('button', name='Nieuwsbrief bekijken' if mobile else 'Review newsletter', exact=True))
        expect(page).to_have_url(target)
        check(posts == [SAVE] and count(site) == initial,
              label + ' reaches the same private review from the draft and the new campaign picker without saving a copy')

        prepare = page.locator('#yt-news-prepare-campaign')
        prepare.locator('#yt-campaign-route').select_option('smtp')
        activate(prepare.get_by_role('button', name='Campagne maken' if mobile else 'Create campaign', exact=True))
        page.wait_for_url(lambda url: url.startswith(HISTORY + '&campaign='))
        campaign = created[0]
        verify(HISTORY, True)
        saved = raw(site, campaign)
        check(saved['route_intent'] == 'smtp' and saved['state'] == 'draft' and count(site) == initial + 1,
              label + ' creates one draft campaign with the selected delivery method and no mail')
        follow(HISTORY)
        row = page.locator('#yt-news-campaign-' + campaign)
        activate(row.get_by_role('link', name='Campagne openen' if mobile else 'Open campaign', exact=True))
        expect(page).to_have_url(HISTORY + '&campaign=' + campaign)
        page.goto(review)
        verify(HISTORY, True)
        expect(manual).to_have_js_property('open', True)
        expect(page.locator('#yt-news-prepare-delivery')).to_be_visible()
        check(posts == [SAVE, CREATE], label + ' reopens the existing review with both guided and manual controls')

        settings('advanced')
        switch('easy')
        follow(DRAFTS)
        verify(DRAFTS, False)
        expect(shortcut).to_have_count(0)
        follow(HISTORY, sub=True)
        verify(DRAFTS, False)
        activate(row.get_by_role('link', name='Mailing openen' if mobile else 'Open mailing', exact=True))
        expect(page).to_have_url(HISTORY + '&campaign=' + campaign)
        verify(DRAFTS, False)
        page.goto(review)
        expect(manual).to_have_js_property('open', False)
        check(posts == [SAVE, CREATE, SAVE] and count(site) == initial + 1 and state(site)[2]
              and raw(site, campaign) == saved and raw(site, data['campaign']) == before
              and (site.work / 'approval-trial.json').read_text() == '[]',
              label + ' reopens the same records in Easy with the delivery guard and original campaign data intact')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) != 2 or os.getenv('YT_NEWS_DISPOSABLE') != 'yes':
        raise SystemExit('YT_NEWS_DISPOSABLE=yes python3 tests/editor/interface-mode-browser.py CANDIDATE.zip')
    with OptInSite(plugin=sys.argv[1]) as site, sync_playwright() as pw:
        data = approval['setup'](site)
        browser = pw.chromium.launch(executable_path=os.getenv('YT_NEWS_CHROMIUM', '/usr/bin/chromium'))
        try:
            for mobile in (False, True):
                exercise(browser, site, mobile, data)
        finally:
            browser.close()
