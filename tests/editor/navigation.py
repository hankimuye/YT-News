"""Offline Playwright regression for the private YOOtheme 5.0.59 editor.

All browser requests are intercepted. No web server, real login, external
provider, website or mail transport is needed. See README.md.
"""
from urllib.parse import parse_qsl, unquote, urlsplit
import mimetypes
import os
import sys

from playwright.sync_api import sync_playwright, expect
from harness import BASE, Site
from roundtrip import check, start, wp_image

BACK = '.yo-sidebar-breadcrumb > a'
CLOSE = '.yo-sidebar-close button'
IMAGE = '.yo-builder-element:has-text("Image") a[aria-label=Edit]'
INPUTS = '.yo-sidebar-section:visible input'
SAVE = '.yo-savebar .uk-button-primary'
ASSETS = {'.js', '.css', '.ttf', '.woff2', '.woff', '.png', '.gif', '.jpeg', '.jpg', '.svg', '.webp', '.ico'}


def intercept(site, route):
    request = route.request
    if not request.url.startswith(BASE + '/'):
        return route.abort()
    url = urlsplit(request.url)
    path = unquote(url.path)
    if path == '/wp-admin/admin-ajax.php':
        headers = {k:v for k,v in request.headers.items()
                   if k in ('x-xsrf-token','x-requested-with','content-type','accept')}
        post = raw = None
        if request.post_data is not None:
            if 'json' in headers.get('content-type',''):
                raw = request.post_data
            else:
                post = dict(parse_qsl(request.post_data, keep_blank_values=True))
        reply = site.request('ajax', request.url, method=request.method, headers=headers,
                             post=post, raw=raw, early="define('CONCATENATE_SCRIPTS',false);")
        if reply.status == 303:
            return route.fulfill(status=303, headers={'location':reply.location})
        content = reply.headers.get('content-type',['Content-Type: text/html; charset=UTF-8'])
        return route.fulfill(status=reply.status, content_type=content[-1].split(':',1)[1].strip(),
                             body=reply.body)
    # The return target is checked here. Its admin screen is exercised by roundtrip.py.
    if path == '/wp-admin/admin.php' and dict(parse_qsl(url.query)).get('page') == 'yt-news-newsletters':
        return route.fulfill(content_type='text/html', body='<p>Newsletter list target</p>')
    file = (site.work / path.lstrip('/')).resolve()
    if file.is_relative_to(site.work) and file.suffix.lower() in ASSETS and file.is_file():
        return route.fulfill(path=file, content_type=mimetypes.guess_type(str(file))[0] or 'application/octet-stream')
    return route.fulfill(status=404, body='')


def open_editor(browser, site, draft, mobile):
    context = browser.new_context(viewport={'width':390,'height':844} if mobile else {'width':1366,'height':860},
                                  is_mobile=mobile, has_touch=mobile, service_workers='block')
    context.route('**/*', lambda route: intercept(site, route))
    page = context.new_page()
    page.set_default_timeout(15000)
    page.on('dialog',lambda d:d.dismiss())
    page.goto(start(site,draft).location,wait_until='domcontentloaded',timeout=60000)
    expect(page.locator('.yt-news-builder .yo-builder-element').first).to_be_visible(timeout=45000)
    # Dismiss the optional theme news window on the first launch.
    page.wait_for_timeout(600)
    page.keyboard.press('Escape')
    expect(page.locator('.uk-modal.uk-open')).to_have_count(0)
    expect(page.locator(BACK)).to_be_hidden()
    expect(page.locator(CLOSE)).to_be_visible()
    return page


def desktop(browser, site, draft):
    page = open_editor(browser,site,draft,False)
    check(True,'Desktop newsletter root shows Close and hides the extra Back link')
    page.locator('.yo-builder-element').first.hover()
    page.locator('[aria-label="Add Element"]').first.click()
    page.locator('.yo-panel:has(img[alt=Image]) a').first.click()
    expect(page.locator(IMAGE)).to_have_count(1)
    page.locator(IMAGE).first.click()
    expect(page.locator(BACK)).to_be_visible()
    page.locator('.yo-sidebar-section:visible a.uk-placeholder').first.click()
    modal = page.locator('.media-modal')
    modal.get_by_text('Media Library',exact=True).first.click()
    modal.locator('.attachment').first.click()
    modal.locator('.media-button-select').first.click()
    expect(page.locator(INPUTS).first).to_have_value('wp-content/uploads/2026/12/garden.png')
    alt = page.locator(INPUTS).nth(1)
    alt.fill('A blue test image')
    alt.blur()
    expect(page.locator(SAVE)).to_be_visible()
    page.locator(BACK).click()
    expect(page.locator(BACK)).to_be_hidden()
    expect(page.locator(IMAGE)).to_be_visible()
    expect(page.locator('.yo-savebar .uk-button-text')).to_be_visible()
    check(True,'Element Back returns to Newsletter and preserves Cancel and Save Layout')
    with page.expect_response(lambda r: r.request.method == 'POST' and
                              dict(parse_qsl(urlsplit(r.url).query)).get('yootheme') == 'page',
                              timeout=30000) as response:
        page.locator(SAVE).click()
    check(response.value.status == 200,'Desktop Save Layout accepts the new Media Library image')
    expect(page.locator(SAVE)).to_be_hidden()
    page.locator(CLOSE).click()
    expect(page.get_by_text('Newsletter list target')).to_be_visible()
    check(True,'Native Close navigates to the WordPress newsletters list')
    page.context.close()


def reopen(browser,site,draft,mobile):
    page = open_editor(browser,site,draft,mobile)
    page.locator(IMAGE).first.click()
    expect(page.locator(BACK)).to_be_visible()
    expect(page.locator(INPUTS).first).to_have_value('wp-content/uploads/2026/12/garden.png')
    expect(page.locator(INPUTS).nth(1)).to_have_value('A blue test image')
    if mobile:
        page.locator(BACK).tap()
    else:
        page.locator(BACK).click()
    expect(page.locator(BACK)).to_be_hidden()
    expect(page.locator(IMAGE)).to_be_visible()
    expect(page.locator(CLOSE)).to_be_visible()
    check(True,('WebKit touch' if mobile else 'Desktop')+' reopen retains image and alt text, Back stops at Newsletter')
    page.context.close()


def main():
    if len(sys.argv)!=2 or not __debug__ or os.environ.get('YT_NEWS_DISPOSABLE')!='yes':
        raise SystemExit('Use a disposable installation and supply the candidate ZIP')
    with Site(plugin=sys.argv[1],theme='59') as site,sync_playwright() as pw:
        draft=site.request('admin',after=r"""
          global $wpdb;
          $f=new \YTNews\Foundation($wpdb);$f->initialize();
          $layout=\YTNews\NewsletterLayout::sample('5.0.59');
          $draft=\YTNews\NewsletterDrafts::create('Private issue',$layout,'5.0.59');
          echo json_encode($draft['id']);
        """).json
        wp_image(site)
        chrome=pw.chromium.launch(executable_path=os.getenv('YT_NEWS_CHROMIUM'))
        desktop(chrome,site,draft)
        reopen(chrome,site,draft,False)
        chrome.close()
        webkit=pw.webkit.launch()
        reopen(webkit,site,draft,True)
        webkit.close()


if __name__=='__main__':
    main()
