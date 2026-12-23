"""Use the Help tab in offline WordPress, with keyboard, touch and JavaScript disabled."""
import os
from pathlib import Path
from runpy import run_path
import sys
from urllib.parse import urlsplit

from playwright.sync_api import expect, sync_playwright

from harness import BASE, Site
from navigation import intercept as asset
from roundtrip import check

shell = run_path(str(Path(__file__).with_name('admin-tabs.py')))
HOME = shell['ADMIN'] + 'yt-news'
HELP = HOME + '-help'


def exercise(browser, site, mobile=False, javascript=True):
    label = ('Dutch mobile' if mobile else 'English desktop') + ('' if javascript else ' without JavaScript')
    early = shell['EARLY'] + (shell['DUTCH'] if mobile else '')
    visits = []

    def intercept(route):
        req = route.request
        if req.method != 'GET' or not req.url.startswith(BASE + '/'):
            return route.abort()
        if req.url in (HOME, HELP):
            visits.append(req.url)
            reply = site.request('admin', req.url, early=early, after=shell['SCREEN'])
            assert reply.status == 200
            return route.fulfill(content_type='text/html', body=reply.body)
        if urlsplit(req.url).path.endswith('.php'):
            return route.abort()
        return asset(site, route)

    def activate(control):
        control.tap() if mobile else control.press('Enter')

    with browser.new_context(viewport={'width': 390 if mobile else 1366, 'height': 844},
                             is_mobile=mobile, has_touch=mobile, service_workers='block',
                             java_script_enabled=javascript) as context:
        context.route('**/*', intercept)
        page = context.new_page()
        page.set_default_timeout(10000)
        page.goto(HOME)
        tabs = page.locator('.ytn-tabs a')
        expect(tabs).to_have_count(8)
        expect(tabs.last).to_have_attribute('href', HELP)
        activate(tabs.last)
        expect(page).to_have_url(HELP)
        expect(tabs.last).to_have_attribute('aria-current', 'page')
        guide = page.locator('.ytn-help')
        expect(guide.locator('h1')).to_contain_text('Help')
        headings = guide.locator('.ytn-help-section h2').all_inner_texts()
        check(any(('Nieuwsbrieven' if mobile else 'Newsletters') in h for h in headings),
              label + ' opens the eighth tab with localized guide headings')

        articles = guide.locator('details.ytn-article')
        total = articles.count()
        check(total == 45 and len(headings) == 9 and len(set(articles.locator('summary').all_inner_texts())) == total,
              label + ' offers an administrator 45 distinct questions in nine sections')
        check(articles.evaluate_all("""items => items.every(item =>
            item.querySelector('summary')?.textContent.trim() && item.querySelector('ol li')?.textContent.trim()
        )"""), label + ' presents questions with ordered instructions')
        leave = guide.locator('#ytn-guide-unsubscribe-or-block').text_content()
        check(all(term in leave for term in (('Afmeldopties','Afmelden voor deze lijst','Afmelden voor alle nieuwsbrieven')
              if mobile else ('Unsubscribe options','Unsubscribe from this list','Unsubscribe from all newsletters'))),
              label + ' explains both subscriber choices and the administrator route')
        download = 'Testmail downloaden (.eml)' if mobile else 'Download test email (.eml)'
        check(all(download in guide.locator('#ytn-guide-' + slug).text_content()
                  for slug in ('send-draft', 'newsletter-eml', 'send-sample', 'send-campaign')),
              label + ' explains the reviewed mail file for the sample, a draft and a saved mailing')
        mode = guide.locator('#ytn-guide-interface-mode')
        check(mode.locator('a').get_attribute('href') == HOME + '-settings&section=interface'
              and ('Campagnes' if mobile else 'Campaigns') in mode.text_content()
              and ('Geavanceerd' if mobile else 'Advanced') in mode.text_content(),
              label + ' explains the two display modes and links directly to the personal preference')
        start = guide.locator('#ytn-guide-prepare-campaign')
        review = guide.locator('#ytn-guide-campaign-audience')
        group = guide.locator('#ytn-guide-check-group').text_content()
        check(all(term in group for term in (('Groep bekijken', 'Groep controleren', 'Groepscontrole voortzetten')
              if mobile else ('Review group', 'Check group', 'Continue group check'))),
              label + ' explains how to review, simulate and resume a small group')
        delivery = guide.locator('#ytn-guide-group-delivery').text_content()
        check(all(term in delivery for term in (('Naar een kleine groep verzenden', 'Groepsverzending controleren',
               'Resterende ontvangers controleren', 'Ontvangers en resultaten bekijken') if mobile else
               ('Send to a small group', 'Review group delivery', 'Review remaining recipients', 'View recipients and results'))),
              label + ' distinguishes private group review, delivery, remaining recipients and results')
        ready = guide.locator('#ytn-guide-delivery-readiness')
        check(ready.locator('a').get_attribute('href') == HOME + '-campaigns' and
              all(term in ready.text_content() for term in
                  (('Verzendgereedheid controleren', 'afmeldlinks', 'testmail') if mobile else
                   ('Check delivery readiness', 'unsubscribe links', 'test email'))),
              label + ' explains the private delivery checks and separate inbox test')
        single = guide.locator('#ytn-guide-single-delivery')
        check(single.locator('a').get_attribute('href') == HOME + '-campaigns' and
              all(term in single.text_content() for term in
                  (('Verder naar bevestiging', 'Terug zonder te verzenden', 'Nieuwsbrief naar één abonnee verzenden')
                   if mobile else ('Continue to confirmation', 'Back without sending', 'Send newsletter to one subscriber'))),
              label + ' explains recipient review, cancellation and the separate real send')
        queue = guide.locator('#ytn-guide-delivery-queue')
        check(queue.locator('a').get_attribute('href') == HOME + '-campaigns' and
              all(term in queue.text_content() for term in
                  (('Verzendwachtrij instellen', 'Verzendwachtrij voorbereiden', 'Wachtrij controleren', 'overgeslagen')
                   if mobile else ('Set up delivery queue', 'Prepare delivery queue', 'Check queue', 'skipped'))),
              label + ' explains the held queue and the effect of unsubscribing from overlapping lists')
        check(('Opgeslagen mailings' if mobile else 'Saved mailings') in headings
              and ('Instellen en ontvangers selecteren' if mobile else 'Set up and select recipients') in start.text_content()
              and start.locator('a').get_attribute('href') == HOME + '-newsletters'
              and review.locator('a').get_attribute('href') == HOME + '-campaigns'
              and ('Abonnees controleren' if mobile else 'Review subscribers') in review.text_content()
              and ('Testontvangers controleren' if mobile else 'Review test recipients') in review.text_content()
              and ('Ontvangers opslaan' if mobile else 'Save recipients') in review.text_content()
              and ('campagne' if mobile else 'campaign') not in guide.text_content().replace(mode.text_content(), '').lower(),
              label + ' explains the path from the draft preview to saved recipients in newsletter terms')
        check(guide.evaluate("""root => {
            const links = [...root.querySelectorAll('a[href]')].map(a => new URL(a.href));
            return !root.querySelector('form[method="post" i], [name*="nonce" i], [type="password"]') &&
                links.some(a => a.pathname === '/wp-admin/admin.php' && a.searchParams.get('page') !== 'yt-news-help') &&
                links.every(a => a.origin === location.origin && a.pathname === '/wp-admin/admin.php' &&
                    /^yt-news(?:-|$)/.test(a.searchParams.get('page')) &&
                    [...a.searchParams.keys()].every(k => !/nonce|token|password|subscriber|action/i.test(k)));
        }"""), label + ' links to local YT News pages without submission forms or sensitive parameters')

        def fits():
            return page.locator('.ytn-tabs, .ytn-tabs a, .ytn-help, .ytn-help-index a, .ytn-article, '
                                '.ytn-article summary, .ytn-article ol, #ytn-help-search, #ytn-help-reset'
                                ).evaluate_all("""els => els.filter(el => el.getClientRects().length).every(el => {
                const r = el.getBoundingClientRect();
                return r.left + scrollX >= -1 && r.right + scrollX <= innerWidth + 1 &&
                    (!el.clientWidth || el.scrollWidth <= el.clientWidth + 1);
            })""")

        index = guide.locator('.ytn-help-index a[href^="#"]')
        check(index.count() >= 2 and index.evaluate_all("""links => links.every(a =>
            a.hash.length > 1 && document.getElementById(a.hash.slice(1)))""") and fits(),
              label + ' fits its viewport and every index entry has a target')
        if javascript and os.environ.get('YTN_SHOTS'):
            path = Path(os.environ['YTN_SHOTS'])
            path.mkdir(exist_ok=True, parents=True)
            page.screenshot(path=path / ('help-mobile.png' if mobile else 'help-desktop.png'))

        search = guide.locator('#ytn-help-search')
        if javascript:
            reset = guide.locator('#ytn-help-reset')
            empty = guide.locator('#ytn-help-empty')
            visible = guide.locator('details.ytn-article:visible')
            expect(search).to_be_visible()
            search.fill('SMTP')
            expect(visible).not_to_have_count(total)
            expect(visible.first).to_be_visible()
            check(0 < visible.count() < total and 'smtp' in ' '.join(visible.all_text_contents()).lower()
                  and fits(), label + ' narrows the list to mail help without horizontal scrolling')
            search.fill('CSV import')
            expect(visible).to_have_count(1)
            expect(visible.first).to_have_attribute('id', 'ytn-guide-import-csv')
            expect(visible.first.locator('a')).to_have_attribute('href', HOME + '-consent')
            expect(guide.locator('#ytn-help-results')).to_have_text('Eén vraag gevonden' if mobile else 'One matching question')
            search.press('Escape')
            expect(visible).to_have_count(total)
            check(search.input_value() == '', label + ' matches multiple terms, links to import and resets with Escape')
            search.fill('unmatched-example-7z0n')
            expect(visible).to_have_count(0)
            expect(empty).to_be_visible()
            activate(reset)
            expect(search).to_have_value('')
            expect(visible).to_have_count(total)
            expect(empty).to_be_hidden()
            check(page.url == HELP and visits == [HOME, HELP], label + ' clears empty results without a page request')
        else:
            expect(search).to_be_hidden()

        target = index.first.get_attribute('href')
        activate(index.first)
        expect(page).to_have_url(HELP + target)
        question = articles.first
        if question.get_attribute('open') is not None:
            activate(question.locator('summary'))
        expect(question.locator('ol').first).to_be_hidden()
        activate(question.locator('summary'))
        expect(question.locator('ol').first).to_be_visible()
        check(fits() and visits == [HOME, HELP], label + ' jumps to a section and expands readable steps')
        articles.evaluate_all('items => items.forEach(item => { item.open = true; })')
        if mobile:
            page.set_viewport_size({'width': 320, 'height': 640})
        check(fits() and guide.locator('.ytn-help-go:visible').count() == total,
              label + ' keeps every expanded answer and its link readable')
        if not javascript:
            targets = set(guide.locator('.ytn-help-go').evaluate_all('links => links.map(a => a.href)'))
            for url in sorted(targets):
                reply = site.request('admin', url, early=early, after=shell['SCREEN'])
                assert reply.status == 200 and 'class="ytn-tabs' in reply.body and 'yt-news-help-js' not in reply.body and 'yt-news-help-css' not in reply.body, url
            check(len(targets) > 10, f'All {len(targets)} distinct destinations open in WordPress without Help assets')


if __name__ == '__main__':
    if len(sys.argv) != 2 or not __debug__ or os.getenv('YT_NEWS_DISPOSABLE') != 'yes':
        raise SystemExit('Use a disposable installation and supply the candidate ZIP')
    with Site(plugin=sys.argv[1]) as site, sync_playwright() as pw:
        browser = pw.chromium.launch(executable_path=os.getenv('YT_NEWS_CHROMIUM', '/usr/bin/chromium'))
        try:
            exercise(browser, site)
            exercise(browser, site, mobile=True)
            exercise(browser, site, javascript=False)
        finally:
            browser.close()
