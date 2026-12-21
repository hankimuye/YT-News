"""Check the private confirmation message from the real consent screen, entirely offline."""
from html.parser import HTMLParser
import json
import os
from pathlib import Path
from runpy import run_path
import sys
from urllib.parse import parse_qsl, urlsplit

# The editor fixture named email.py must not shadow the standard email package.
directory = str(Path(__file__).resolve().parent)
sys.path = [p for p in sys.path if str(Path(p).resolve()) != directory]
from email import policy
from email.parser import BytesParser
sys.path.insert(0, directory)

from playwright.sync_api import expect, sync_playwright

from harness import BASE, Site
from roundtrip import check


admin = run_path(str(Path(__file__).with_name('rename-browser.py')))
POST = BASE + '/wp-admin/admin-post.php'
FORM = '#yt-news-confirmation-capture'
FILE = 'yt-news-confirmation.eml'
DUTCH = """
    add_filter('locale', static fn() => 'nl_NL');
    add_filter('determine_locale', static fn() => 'nl_NL');
"""
SERVICE = r"""
    global $wpdb;
    $f=new \YTNews\Foundation($wpdb);
    $s=new \YTNews\Subscribers($wpdb,$f);
    $p=new \YTNews\PurposeImport($wpdb,$s);
    $local=new \YTNews\LocalConsent($wpdb,$s,$p);
"""
SEED = SERVICE + r"""
    foreach([[$f,'initialize'],[$s,'initialize'],[$p,'initialize'],[$local,'initialize'],
             [$local,'initialize_budget']] as [$service,$method]){
        if($service->$method()!==true)throw new RuntimeException('fixture initialization failed');
    }
    $subjects=[];
    foreach(['en'=>'I agree to receive the newsletter.', 'nl'=>'Ik wil de nieuwsbrief ontvangen.'] as $lang=>$notice){
        $key=wp_generate_uuid4();
        if($f->create_list('Test '.strtoupper($lang),'Fixture',$key)!==true)throw new RuntimeException('list');
        $list=(int)$wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE request_key=%s',$wpdb->prefix.'yt_news_lists',$key));
        if($p->publish($list,0,$notice,'Test Club',$lang)!==true)throw new RuntimeException('notice');
        $email='fixture-'.$lang.'@example.invalid';
        if($s->create($email)!==true)throw new RuntimeException('fixture mailbox');
        $id=$wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE email=%s',$wpdb->prefix.'yt_news_subscribers',$email));
        if($s->membership($id,$list,false)!==true)throw new RuntimeException('association');
        $subjects[$lang]=$id;
    }
    echo json_encode($subjects);
"""


class Links(HTMLParser):
    def __init__(self):
        super().__init__()
        self.hrefs = []

    def handle_starttag(self, tag, attrs):
        if tag == 'a':
            self.hrefs.append(dict(attrs).get('href'))


def pending(site, subject):
    return site.request('admin', after=SERVICE + '$id=' + json.dumps(subject) + r""";
        $view=$local->inspect($id);
        $events=array_map(static fn($row)=>[$row['kind'],$row['state']],$view['history']);
        if($view['status']!=='unverified'||count($view['choices'])!==1
           ||$view['choices'][0]['fixture_granted']||$view['choices'][0]['association']!=='pending'
           ||$events!==[['intent','pending'],['assert','visitor']])throw new RuntimeException('unexpected grant or request');
        echo json_encode(hash('sha256',serialize($view['history'])));
    """).json


def exercise(browser, site, subject, touch):
    lang = 'nl' if touch else 'en'
    webkit = browser.browser_type.name == 'webkit'
    label = 'Desktop Chromium (English)'
    if touch:
        label = 'Touch WebKit (Dutch)' if webkit else 'Touch Chromium (Dutch)'
    early = DUTCH if touch else ''
    url = admin['ADMIN'] + 'local-consent&subscriber=' + subject
    screen = admin['HEAD'] + SERVICE + r'(new \YTNews\LocalConsentAdmin($local))->page();' + admin['END']
    captures = []

    def intercept(route):
        request = route.request
        fields = dict(parse_qsl(request.post_data or '', keep_blank_values=True)) if request.method == 'POST' else None
        if request.url == url and request.method in ('GET', 'POST'):
            if fields is not None:
                assert fields['op'] == 'request' and fields['visitor_link'] == fields['ack'] == 'yes'
            reply = site.request('admin', url, post=fields, early=early + "define('CONCATENATE_SCRIPTS',false);",
                                 after=screen)
            assert reply.status == 200
            return route.fulfill(status=200, content_type='text/html', body=reply.body)
        if request.method == 'GET' and urlsplit(request.url).path.startswith(('/wp-admin/css/', '/wp-includes/')):
            return admin['intercept'](site, route)
        if request.method != 'POST' or request.url != POST:
            return route.abort()
        assert fields['action'] == 'yt_news_confirmation_capture'
        reply = site.request('post', POST, early=early, post=fields)
        assert reply.status == 200
        headers = {k: reply.headers[k][-1].split(':', 1)[1].strip() for k in
                   ('content-type', 'content-disposition', 'cache-control', 'x-content-type-options', 'referrer-policy')}
        assert headers['content-type'].startswith('message/rfc822')
        assert 'attachment' in headers['content-disposition'] and FILE in headers['content-disposition']
        assert 'private' in headers['cache-control'] and 'no-store' in headers['cache-control']
        assert headers['x-content-type-options'] == 'nosniff' and headers['referrer-policy'] == 'no-referrer'
        captures.append(reply.body.encode('ascii'))
        return route.fulfill(status=200, headers=headers, body=captures[-1])

    context = browser.new_context(viewport={'width':390 if touch else 1366, 'height':844},
                                  is_mobile=touch, has_touch=touch, accept_downloads=True, service_workers='block')
    context.route('**/*', intercept)
    page = context.new_page()
    page.set_default_timeout(15000)
    page.goto(url)
    assert page.locator(FORM).count() == 0
    request = page.locator('form:has(input[name=op][value=request])')
    checkbox = request.locator('input[name=ack]')
    assert checkbox.is_enabled() and not checkbox.is_checked() and checkbox.evaluate('el => el.required')
    checkbox.tap() if touch else checkbox.check()
    trigger = request.locator('button[name=visitor_link][value=yes]')
    with page.expect_response(lambda r: r.request.method == 'POST' and r.url == url):
        trigger.tap() if touch else trigger.click()
    form = page.locator(FORM)
    submit = form.get_by_role('button', name='Bevestigingsmail downloaden (.eml)' if touch
                              else 'Download confirmation email (.eml)', exact=True)
    expect(submit).to_be_visible()
    assert submit.evaluate("""el => {
        const r=el.getBoundingClientRect();
        return r.width > 0 && r.height > 0 && r.left + scrollX >= 0 && r.right + scrollX <= innerWidth;
    }"""), 'Confirmation button extends beyond viewport'
    link = page.locator('a[href*="action=yt_news_fixture_confirmation#"]').get_attribute('href')
    assert link.startswith(POST + '?action=yt_news_fixture_confirmation#') and urlsplit(link).fragment
    before = pending(site, subject)
    check(not captures, label + ' shows a localized download only after an explicit visitor request')

    if webkit:
        # WebKit exposes an intercepted attachment response but no download event.
        with page.expect_response(lambda r: r.request.method == 'POST' and r.url == POST) as response:
            submit.tap()
        assert response.value.status == 200 and FILE in response.value.headers['content-disposition']
    else:
        with page.expect_download() as download:
            submit.tap() if touch else submit.click()
        assert download.value.suggested_filename == FILE and download.value.path().read_bytes() == captures[0]
    check(len(captures) == 1, label + ' requests one private confirmation attachment')
    message = BytesParser(policy=policy.default).parsebytes(captures[0])
    plain = message.get_body(('plain',)).get_content()
    links = Links()
    links.feed(message.get_body(('html',)).get_content())
    check(str(message['To']) == 'fixture-' + lang + '@example.invalid' and links.hrefs == [link]
          and plain.count(link) == 1, label + ' preserves the original visitor link and single nominated mailbox')

    # A fresh GET must not resubmit the agreement or recreate the one-time form.
    page.goto(url)
    check(page.locator(FORM).count() == 0 and link not in page.content()
          and pending(site, subject) == before and len(captures) == 1,
          label + ' leaves consent pending and never redisplays the private form on GET')
    context.close()


def main():
    if (len(sys.argv) < 2 or sys.argv[2:] not in ([], ['--touch-chromium'])
            or not __debug__ or os.getenv('YT_NEWS_DISPOSABLE') != 'yes'):
        raise SystemExit('Use a disposable installation and supply the candidate ZIP')
    with Site(plugin=sys.argv[1], theme='59') as site, sync_playwright() as pw:
        subjects = site.request('admin', after=SEED).json
        mobile = pw.chromium if '--touch-chromium' in sys.argv[2:] else pw.webkit
        for engine, touch in [(pw.chromium, False), (mobile, True)]:
            browser = engine.launch(executable_path=os.getenv('YT_NEWS_CHROMIUM') if engine.name == 'chromium' else None)
            try:
                exercise(browser, site, subjects['nl' if touch else 'en'], touch)
            finally:
                browser.close()


if __name__ == '__main__':
    main()
