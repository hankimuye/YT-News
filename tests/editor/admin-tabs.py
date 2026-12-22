"""Navigate YT News through the actual WordPress admin menu and registered page hooks, offline."""
import os
from pathlib import Path
import sys
from urllib.parse import urlsplit

from playwright.sync_api import expect, sync_playwright

from harness import BASE, Site
from navigation import intercept as asset
from roundtrip import check

ADMIN = BASE + '/wp-admin/admin.php?page='
TABS = ['yt-news', 'yt-news-newsletters', 'yt-news-subscribers', 'yt-news-lists',
        'yt-news-activity', 'yt-news-settings', 'yt-news-tools', 'yt-news-help']
EARLY = """
    define('CONCATENATE_SCRIPTS', false);
    define('WP_NETWORK_ADMIN', false);
    define('WP_USER_ADMIN', false);
    define('WP_BLOG_ADMIN', true);
"""
DUTCH = """
    add_filter('locale', static fn() => 'nl_NL');
    add_filter('determine_locale', static fn() => 'nl_NL');
"""
# Site has already booted WordPress and established a disposable user. Use the
# normal admin.php dispatch sequence after authentication, including core's
# user_can_access_admin_page() check and the full sidebar, header and footer.
SCREEN = r"""
    global $pagenow, $plugin_page, $hook_suffix, $typenow, $taxnow;
    $plugin_page = plugin_basename(wp_unslash($_GET['page']));
    $typenow = $taxnow = '';
    wp_enqueue_script('common');
    require ABSPATH.'wp-admin/menu.php';
    $hook_suffix = get_plugin_page_hook($plugin_page, $pagenow)
        ?: get_plugin_page_hook($plugin_page, $plugin_page);
    if (!$hook_suffix) throw new RuntimeException('No registered page for '.$plugin_page);
    set_current_screen();
    do_action('load-'.$hook_suffix);
    require ABSPATH.'wp-admin/admin-header.php';
    do_action($hook_suffix);
    require ABSPATH.'wp-admin/admin-footer.php';
"""
SEED = r"""
    global $wpdb;
    $f = new \YTNews\Foundation($wpdb);
    $c = new \YTNews\Campaigns($wpdb, $f);
    if ($f->initialize() !== true || $c->initialize() !== true) throw new RuntimeException('Setup failed');
    $subscribers = new \YTNews\Subscribers($wpdb, $f);
    if ($subscribers->initialize() !== true || $subscribers->create('example@example.invalid') !== true
        || $subscribers->create('reader@example.invalid') !== true
        || $f->create_list('Archived', '', wp_generate_uuid4()) !== true || $f->archive_list((int)$f->lists()[0]['id']) !== true
        || $f->create_list('Garden', '', wp_generate_uuid4()) !== true) throw new RuntimeException('Audience setup failed');
    $layout = \YTNews\NewsletterLayout::sample('5.0.59');
    $draft = \YTNews\NewsletterDrafts::create('December newsletter', $layout, '5.0.59');
    $artifact = $c->review($draft['id'])['artifact'];
    $id = wp_generate_uuid4();
    if ($c->prepare($id, $artifact->draft, $artifact->revision, $artifact->digest, 'wordpress') !== true)
        throw new RuntimeException('Campaign setup failed');
    echo json_encode([$draft['id'], $id]);
"""


def exercise(browser, site, mobile, draft, campaign):
    label = 'Dutch mobile' if mobile else 'English desktop'
    early = EARLY + (DUTCH if mobile else '')

    def intercept(route):
        req = route.request
        if req.method != 'GET' or not req.url.startswith(BASE + '/'):
            return route.abort()
        if req.url.startswith(ADMIN + 'yt-news'):
            reply = site.request('admin', req.url, early=early, after=SCREEN)
            assert reply.status == 200, (req.url, reply.status)
            return route.fulfill(content_type='text/html', body=reply.body)
        if urlsplit(req.url).path.endswith('.php'):
            return route.abort()
        return asset(site, route)

    with browser.new_context(viewport={'width': 390 if mobile else 1366, 'height': 844},
                             is_mobile=mobile, has_touch=mobile, service_workers='block') as context:
        context.route('**/*', intercept)
        page = context.new_page()
        page.set_default_timeout(12000)
        primary = page.locator('.ytn-tabs')
        secondary = page.locator('.ytn-subtabs')

        def verify(main, sub=None):
            expect(primary).to_be_visible()
            expect(primary.locator('a[aria-current=page]')).to_have_attribute('href', ADMIN + main)
            if sub:
                expect(secondary.locator('a[aria-current=page]')).to_have_attribute('href', ADMIN + sub)
            assert primary.locator('a').evaluate_all('links => links.map(a => a.href)') == [ADMIN + t for t in TABS]
            check(page.locator('.ytn-tabs, .ytn-subtabs').evaluate_all("""bars => bars.every(bar => {
                const b = bar.getBoundingClientRect();
                return b.left + scrollX >= 0 && b.right + scrollX <= innerWidth &&
                    bar.scrollWidth <= bar.clientWidth + 1 && [...bar.querySelectorAll('a')].every(a => {
                        const r = a.getBoundingClientRect();
                        return r.width > 0 && r.height > 0 && r.left + scrollX >= 0 &&
                            r.right + scrollX <= innerWidth && a.textContent.trim();
                    });
            })"""), label + ' has visible, in-bounds navigation on ' + (sub or main))

        def follow(main, sub=None):
            dest = ADMIN + (sub or main)
            link = (secondary if sub else primary).locator('a[href="' + dest + '"]')
            link.tap() if mobile else link.click()
            expect(page).to_have_url(dest)
            verify(main, sub)

        def shot(name):
            if os.getenv('YTN_SHOTS'):
                path = Path(os.environ['YTN_SHOTS'])
                path.mkdir(exist_ok=True, parents=True)
                page.screenshot(path=path / (name + ('-mobile' if mobile else '-desktop') + '.png'))

        page.goto(ADMIN + TABS[0])
        verify(TABS[0])
        expect(page.locator('#adminmenu a[href*="page=yt-news"]')).to_have_count(1)
        expect(page.locator('#adminmenu a[href$="page=yt-news"]')).to_have_count(1)
        check(True, label + ' uses one WordPress sidebar link')
        labels = primary.locator('a').all_inner_texts()
        if mobile:
            check(labels[1:4] == ['Nieuwsbrieven', 'Abonnees', 'Mailinglijsten'] and labels[5] == 'Instellingen',
                  label + ' translates the tabs')
        else:
            check(labels == ['Dashboard', 'Newsletters', 'Subscribers', 'Mailing lists', 'Reports', 'Settings', 'Tools', 'Help'],
                  label + ' shows eight named tabs in task order')
        expect(page.locator('.ytn-metrics strong')).to_have_text(['1', '2', '1'])
        check(not page.locator('#yt-news-restore-hold').count() and not page.locator('#yt-news-installation').count(),
              label + ' reports draft, subscriber and active list counts without showing maintenance forms')
        shot('dashboard')
        if mobile:
            follow(TABS[1])
        else:
            primary.locator('a').first.focus()
            page.keyboard.press('Tab')
            expect(primary.locator('a').nth(1)).to_be_focused()
            page.keyboard.press('Enter')
            expect(page).to_have_url(ADMIN + TABS[1])
            verify(TABS[1])
            check(True, 'Keyboard Tab and Enter open the next section')
        shot('newsletters')
        expect(page.locator('#yt-news-title')).to_have_count(0)
        expect(page.locator('.yt-news-records')).to_be_visible()
        follow(TABS[1], TABS[1] + '&new=1')
        expect(page.locator('#yt-news-title')).to_be_visible()
        expect(page.locator('.yt-news-records')).to_have_count(0)
        check(True, label + ' separates new newsletters from existing drafts')
        shot('new')
        follow(TABS[1], 'yt-news-campaigns')
        page.goto(ADMIN + 'yt-news-campaigns&campaign=' + campaign)
        verify(TABS[1], 'yt-news-campaigns')
        expect(page.locator('#yt-news-campaign-test-panel')).to_have_count(1)
        page.goto(ADMIN + TABS[1] + '&preview=' + str(draft))
        verify(TABS[1])
        expect(page.locator('.yt-proof')).to_be_visible()
        check(True, label + ' keeps the newsletter tab active for direct campaign and preview links')
        follow(TABS[2])
        for sub in ('yt-news-consent', 'yt-news-privacy'):
            follow(TABS[2], sub)
        follow('yt-news-lists')
        follow('yt-news-activity')
        settings = 'yt-news-settings'
        follow(settings)
        panels = {
            settings: '#yt-news-delivery-settings',
            settings + '&section=contact': '#yt-news-contact-page',
            settings + '&section=retention': 'input[name=pending_days]',
            settings + '&section=interface': '#yt-news-interface-mode',
        }
        for section in panels:
            if section == settings:
                expect(secondary.locator('a[aria-current=page]')).to_have_attribute('href', ADMIN + settings)
                shot('settings')
            else:
                follow(settings, section)
            for dest, selector in panels.items():
                expect(page.locator(selector)).to_have_count(1 if section == dest else 0)
            check(True, label + ' loads only the selected Settings panel at ' + section)
        follow('yt-news-tools')
        shot('tools')
        for sub in ('yt-news-diagnostics', 'yt-news-consent-test', 'yt-news-local-consent'):
            follow(TABS[6], sub)
        follow(TABS[7])
        follow(TABS[0])
        expect(page.locator('.ytn-metrics strong')).to_have_text(['1', '2', '1'])
        check(True, label + ' leaves all three counts unchanged after opening each tab')


if __name__ == '__main__':
    if len(sys.argv) != 2 or not __debug__ or os.getenv('YT_NEWS_DISPOSABLE') != 'yes':
        raise SystemExit('Use a disposable installation and supply the candidate ZIP')
    with Site(plugin=sys.argv[1]) as site, sync_playwright() as pw:
        draft, campaign = site.request('admin', after=SEED).json
        browser = pw.chromium.launch(executable_path=os.getenv('YT_NEWS_CHROMIUM', '/usr/bin/chromium'))
        try:
            for mobile in (False, True):
                exercise(browser, site, mobile, draft, campaign)
        finally:
            browser.close()
