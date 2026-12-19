"""Rehearse a queued confirmation in the real English and Dutch consent screens offline."""
import json
import os
from pathlib import Path
from runpy import run_path
import sys
from urllib.parse import parse_qsl, urlsplit

from playwright.sync_api import expect, sync_playwright

from harness import Site
from roundtrip import check


fixture = run_path(str(Path(__file__).with_name('confirmation-browser.py')))
admin = fixture['admin']
manual = 'form[id^=yt-news-simulate-notice-]'


def inspect(site, subject):
    return site.request('admin', after=fixture['SERVICE']+'$id='+json.dumps(subject)+r""";
        $view=$local->inspect($id);
        $events=array_map(static fn($row)=>[$row['kind'],$row['state']],$view['history']);
        if($view['status']!=='unverified'||count($view['choices'])!==1||$view['choices'][0]['fixture_granted']
           ||$view['choices'][0]['association']!=='pending')throw new RuntimeException('consent changed');
        if($events&&$view['history'][0]['ref_id']!==$view['history'][1]['id'])throw new RuntimeException('wrong intent');
        $receipts=get_option('yt_news_test_receipts_v1',false);
        echo json_encode([$events,$receipts===false?0:count(json_decode(substr($receipts,65),true))]);
    """).json


def visible(button):
    expect(button).to_be_visible()
    return button.evaluate("""el => {
        const r=el.getBoundingClientRect();
        return r.height > 0 && r.width > 0 && r.left + scrollX >= 0 && r.right + scrollX <= innerWidth;
    }""")


def exercise(browser, site, subject, touch):
    label = 'Touch WebKit (Dutch)' if touch else 'Desktop Chromium (English)'
    url = admin['ADMIN']+'local-consent&subscriber='+subject
    screen = admin['HEAD']+fixture['SERVICE']+r'(new \YTNews\LocalConsentAdmin($local))->page();'+admin['END']
    early = (fixture['DUTCH'] if touch else '')+"define('CONCATENATE_SCRIPTS',false);"
    posts = []

    def intercept(route):
        request = route.request
        if request.url==url and request.method in ('GET','POST'):
            fields = None
            if request.method=='POST':
                fields = dict(parse_qsl(request.post_data,keep_blank_values=True))
                assert fields['_wpnonce'] and fields['version']=='1'
                if not posts:
                    assert fields['op']=='request' and fields['visitor_link']=='queue' and fields['ack']=='yes'
                else:
                    assert fields['op']=='simulate_notice' and fields['list_id']==posts[0]['list_id']
                    assert fields['intent'].isdigit() and 'token' not in fields
                posts.append(fields)
            reply = site.request('admin',url,post=fields,early=early,after=screen)
            assert reply.status==200
            return route.fulfill(content_type='text/html',body=reply.body)
        if request.method=='GET' and urlsplit(request.url).path.startswith(('/wp-admin/css/','/wp-includes/')):
            return admin['intercept'](site,route)
        return route.abort()

    context = browser.new_context(viewport={'width':390 if touch else 1366,'height':844},
                                  is_mobile=touch,has_touch=touch,service_workers='block')
    context.route('**/*',intercept)
    page = context.new_page()
    page.set_default_timeout(15000)

    def submit(button):
        with page.expect_response(lambda r:r.request.method=='POST' and r.url==url):
            button.tap() if touch else button.click()

    page.goto(url)
    initial, charged = inspect(site,subject)
    form = page.locator('form:has(input[name=op][value=request])')
    queue = form.get_by_role('button',name='Testbevestiging in wachtrij zetten' if touch
                             else 'Queue test confirmation',exact=True)
    ack = form.locator('input[name=ack]')
    check(not initial and not posts and not ack.is_checked() and ack.evaluate('el => el.required')
          and visible(queue) and page.locator(manual).count()==0,label+' offers an explicit queue choice')
    ack.tap() if touch else ack.check()
    submit(queue)
    button = page.locator(manual).get_by_role('button',name='Bevestiging nu simuleren' if touch
                                             else 'Simulate confirmation now',exact=True)
    assert visible(button)
    link = page.locator('a[href*="action=yt_news_fixture_confirmation#"]').get_attribute('href')
    tail = [['intent','pending'],['assert','visitor']]
    queued = [[['notice','queued']]+tail,charged]
    check(bool(urlsplit(link).fragment) and page.locator(fixture['FORM']).count()==0 and inspect(site,subject)==queued,
          label+' queues one confirmation with a private link and no immediate charge')
    page.goto(url)
    check(visible(button) and link not in page.content() and len(posts)==1 and inspect(site,subject)==queued,
          label+' retains the signed manual action without redisplaying the link')
    submit(button)
    message = ('Bevestiging gesimuleerd. Er is geen e-mail verstuurd en er is geen toestemming gegeven.' if touch
               else 'Confirmation simulated. No email was sent and no consent was granted.')
    expect(page.get_by_text(message,exact=True)).to_be_visible()
    finished = [[['notice','simulated']]+tail,charged+1]
    check(len(posts)==2 and page.locator(manual).count()==0 and inspect(site,subject)==finished,
          label+' consumes one shared test slot without granting consent')
    page.goto(url)
    status = page.locator('p').filter(has_text='Laatste testbevestiging' if touch else 'Latest confirmation rehearsal')
    expect(status).to_contain_text('Gesimuleerd' if touch else 'Simulated')
    check(page.locator(manual).count()==0 and len(posts)==2 and link not in page.content()
          and inspect(site,subject)==finished,label+' keeps the outcome on reload without replay')
    context.close()


def main():
    if len(sys.argv)!=2 or not __debug__ or os.getenv('YT_NEWS_DISPOSABLE')!='yes':
        raise SystemExit('Use a disposable installation and supply the candidate ZIP')
    with Site(plugin=sys.argv[1],theme='59') as site, sync_playwright() as pw:
        subjects = site.request('admin',after=fixture['SEED']).json
        for engine,touch in [(pw.chromium,False),(pw.webkit,True)]:
            browser = engine.launch(executable_path=None if touch else os.getenv('YT_NEWS_CHROMIUM'))
            try:
                exercise(browser,site,subjects['nl' if touch else 'en'],touch)
            finally:
                browser.close()


if __name__=='__main__':
    main()
