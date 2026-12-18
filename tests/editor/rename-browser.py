"""Offline rename controls on real admin screens in a minimal WordPress shell.

Use the same environment and candidate ZIP as navigation.py. No web server,
login, live site, external assets or email delivery are involved.
"""
import os
import sys
from html import escape
from urllib.parse import parse_qsl, urlsplit

from playwright.sync_api import expect, sync_playwright

from harness import BASE, Site
from navigation import intercept as asset
from roundtrip import check


ADMIN = BASE + '/wp-admin/admin.php?page=yt-news-'
SERVICE = r'''
    global $wpdb;
    $f=new \YTNews\Foundation($wpdb);
    $c=new \YTNews\Campaigns($wpdb,$f);
'''
SCREENS = {
    'yt-news-newsletters': r'\YTNews\NewsletterAdmin::screen();',
    'yt-news-campaigns': SERVICE + r'(new \YTNews\CampaignAdmin($c))->screen();',
}
HEAD = '''?>
<!doctype html><html><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<?php wp_print_styles(['buttons','wp-admin','admin-bar']); ?>
</head><body class="wp-admin wp-core-ui auto-fold admin-color-fresh">
<div id="wpwrap"><div id="wpcontent"><div id="wpbody"><div id="wpbody-content">
<?php
'''
END = '?></div></div></div></div></body></html>'


def intercept(site, route):
    request = route.request
    if not request.url.startswith(BASE + '/'):
        return route.abort()
    url = urlsplit(request.url)
    if request.method == 'GET' and url.path == '/wp-admin/admin.php':
        screen = SCREENS[dict(parse_qsl(url.query))['page']]
        reply = site.request('admin', request.url, after=HEAD + screen + END,
                             early="define('CONCATENATE_SCRIPTS',false);")
        return route.fulfill(status=reply.status, content_type='text/html', body=reply.body)
    if request.method == 'POST' and url.path == '/wp-admin/admin-post.php':
        fields = dict(parse_qsl(request.post_data or '', keep_blank_values=True))
        assert fields['action'] == 'yt_news_rename'
        reply = site.request('post', request.url, post=fields)
        assert reply.status == 303 and reply.location.startswith(ADMIN)
        # Playwright can bypass interception on HTTP redirects. Follow the
        # verified WordPress Location with a fresh, intercepted GET instead.
        refresh = '<meta http-equiv="refresh" content="0;url=' + escape(reply.location) + '">'
        return route.fulfill(content_type='text/html', body=refresh)
    if request.method == 'GET' and url.path.startswith(('/wp-admin/css/', '/wp-includes/')):
        return asset(site, route)
    return route.abort()


def rename(page, key, name, mobile, old=None):
    form = page.locator('#yt-news-rename-' + key)
    control = form.locator('xpath=ancestor::details[1]').locator('summary')
    expect(control).to_have_text('Rename')
    field = form.locator('input[name=name]')
    expect(field).to_be_hidden()
    control.tap() if mobile else control.click()
    expect(field).to_be_visible()
    if old is not None:
        expect(field).to_have_value(old)
    save = form.get_by_role('button', name='Save name', exact=True)
    if mobile:
        for element in (field, save):
            assert element.evaluate('''el => {
                const box = el.getBoundingClientRect();
                return box.width > 0 && box.left + window.scrollX >= 0 &&
                       box.right + window.scrollX <= 390;
            }'''), 'Rename control extends beyond the 390px viewport'
    field.fill(name)
    with page.expect_response(lambda r: r.request.method == 'GET' and r.url.startswith(ADMIN)):
        save.tap() if mobile else save.click()
    message = 'Newsletter name saved.' if key.startswith('newsletter-') else 'Campaign name saved.'
    expect(page.get_by_text(message, exact=True)).to_be_visible()
    expect(field).to_have_value(name)
    page.reload()
    expect(field).to_have_value(name)


def exercise(browser, site, mobile):
    other, target, campaign = site.request('admin', after=SERVICE + r'''
        $layout=\YTNews\NewsletterLayout::sample('5.0.59');
        $one=\YTNews\NewsletterDrafts::create('My first newsletter',$layout,'5.0.59');
        $two=\YTNews\NewsletterDrafts::create('My first newsletter',$layout,'5.0.59');
        $a=$c->review($two['id'])['artifact'];
        $id=wp_generate_uuid4();
        if($c->prepare($id,$a->draft,$a->revision,$a->digest,'wordpress')!==true)
            throw new RuntimeException('fixture campaign');
        echo json_encode([$one['id'],$two['id'],$id]);
    ''').json
    label = 'WebKit touch 390px' if mobile else 'Desktop Chromium'
    context = browser.new_context(viewport={'width':390,'height':844} if mobile else {'width':1366,'height':860},
                                  is_mobile=mobile, has_touch=mobile, service_workers='block')
    context.route('**/*', lambda route: intercept(site, route))
    page = context.new_page()
    page.set_default_timeout(15000)
    page.goto(ADMIN + 'newsletters')
    assert page.evaluate('''() => ['common','forms','buttons','list-tables'].every(
        id => document.getElementById(id + '-css')?.sheet?.cssRules.length > 0)''')
    first = page.locator(f'tr#yt-news-newsletter-{other}')
    second = page.locator(f'tr#yt-news-newsletter-{target}')
    original = 'My first newsletter'
    edited = "Reader's picks & news"
    for row in (first, second):
        expect(row.get_by_text(original, exact=True)).to_be_visible()
    rename(page, f'newsletter-{target}', edited, mobile, original)
    expect(second.get_by_text(edited, exact=True)).to_be_visible()
    expect(first.get_by_text(original, exact=True)).to_be_visible()
    check(True, label + ' renames one of two identical newsletter titles and retains both after reload')

    page.goto(ADMIN + 'campaigns')
    key = 'campaign-' + campaign
    row = page.locator('tr#yt-news-' + key)
    rename(page, key, 'December review', mobile)
    expect(row.get_by_text('December review', exact=True)).to_be_visible()
    review = row.get_by_role('link', name='Review campaign draft')
    review.tap() if mobile else review.click()
    rename(page, key, 'December final', mobile, 'December review')
    assert dict(parse_qsl(urlsplit(page.url).query)).get('campaign') == campaign
    page.goto(ADMIN + 'campaigns')
    expect(row.get_by_text('December final', exact=True)).to_be_visible()
    page.goto(ADMIN + 'newsletters')
    expect(second.get_by_text(edited, exact=True)).to_be_visible()
    check(True, label + ' renames a campaign from the list and review without changing its newsletter')
    context.close()


def main():
    if len(sys.argv) != 2 or not __debug__ or os.environ.get('YT_NEWS_DISPOSABLE') != 'yes':
        raise SystemExit('Use a disposable installation and supply the candidate ZIP')
    with Site(plugin=sys.argv[1], theme='59') as site, sync_playwright() as pw:
        site.request('admin', after=SERVICE + r'''
            if($f->initialize()!==true || $c->initialize()!==true)
                throw new RuntimeException('fixture storage');
        ''')
        chrome = pw.chromium.launch(executable_path=os.getenv('YT_NEWS_CHROMIUM'))
        exercise(chrome, site, False)
        chrome.close()
        webkit = pw.webkit.launch()
        exercise(webkit, site, True)
        webkit.close()


if __name__ == '__main__':
    main()
