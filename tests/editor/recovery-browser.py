"""Exercise an interrupted local rehearsal through real controls in an offline WordPress shell."""
from html import escape
import os
from pathlib import Path
from runpy import run_path
import sys
from urllib.parse import parse_qsl

from playwright.sync_api import expect, sync_playwright

from audience import run, submit
from harness import BASE
from rehearsal import apply, forms, journal, prepare, status
from roundtrip import check
from worker import WorkerSite


admin = run_path(str(Path(__file__).with_name('rename-browser.py')))
POST = BASE + '/wp-admin/admin-post.php'
DUTCH = """
    add_filter('locale', static fn() => 'nl_NL');
    add_filter('determine_locale', static fn() => 'nl_NL');
"""


def exercise(browser, site, touch):
    campaign = prepare(site)['cases']['bulk'][0]
    site.now = run(site, 'echo json_encode(time()+90);')
    assert submit(site, forms(site, campaign)['init']).status == 303
    assert apply(site, campaign, 'stage', 0) == 'ok'
    url = admin['ADMIN'] + 'campaigns&campaign=' + campaign
    target = url + '#yt-news-queue'
    label = 'Touch WebKit (Dutch)' if touch else 'Desktop Chromium (English)'
    early = DUTCH if touch else ''
    posts = []

    def intercept(route):
        request = route.request
        if request.method == 'GET' and request.url.split('#')[0] == url:
            screen = admin['HEAD'] + admin['SCREENS']['yt-news-campaigns'] + admin['END']
            reply = site.request('admin', url, early=early + "define('CONCATENATE_SCRIPTS',false);", after=screen)
            assert reply.status == 200
            return route.fulfill(content_type='text/html', body=reply.body)
        if request.method == 'GET':
            return admin['intercept'](site, route)
        if request.method != 'POST' or request.url != POST:
            return route.abort()
        fields = dict(parse_qsl(request.post_data or '', keep_blank_values=True))
        assert fields['action'] == 'yt_news_rehearsal_queue' and fields['campaign'] == campaign
        assert fields['ack'] == 'yes' and fields['operation'] == ('recover' if posts else 'interrupt')
        reply = site.request('post', POST, post=fields, early=early)
        assert reply.status == 303 and reply.location == target
        posts.append(fields['operation'])
        # As in rename-browser.py, make the verified redirect a fresh intercepted GET.
        refresh = '<meta http-equiv="refresh" content="0;url=' + escape(reply.location) + '">'
        return route.fulfill(content_type='text/html', body=refresh)

    context = browser.new_context(viewport={'width':390 if touch else 1366, 'height':844},
                                  is_mobile=touch, has_touch=touch, service_workers='block')
    context.route('**/*', intercept)
    page = context.new_page()
    page.set_default_timeout(15000)

    def activate(control):
        control.tap() if touch else control.click()

    def confirm(operation):
        form = page.locator('#yt-news-queue-' + operation)
        box = form.locator('input[type=checkbox][name=ack]')
        button = form.get_by_role('button')
        expect(box).to_be_visible()
        expect(box).not_to_be_checked()
        expect(button).to_be_visible()
        for control in (box, button):
            assert control.evaluate("""el => {
                const r = el.getBoundingClientRect();
                return r.width > 0 && r.height > 0 && r.left + scrollX >= 0 &&
                       r.right + scrollX <= innerWidth;
            }"""), 'A rehearsal control extends outside the viewport'
        assert box.evaluate('el => el.required && el.validity.valueMissing && !el.form.checkValidity()')
        activate(box)
        expect(box).to_be_checked()
        assert box.evaluate('el => el.form.checkValidity()')
        with page.expect_response(lambda r: r.request.method == 'GET' and r.url.split('#')[0] == url):
            activate(button)

    page.goto(target)
    expect(page.locator('#yt-news-queue-heading')).to_have_text(
        'Wachtrij voor testcampagnes' if touch else 'Rehearsal queue')
    drill = page.locator('details#yt-news-recovery-drill')
    interrupt = drill.locator('#yt-news-queue-interrupt')
    expect(interrupt).to_be_hidden()
    activate(drill.locator('summary'))
    expect(interrupt).to_be_visible()
    check(not posts and status(site, campaign)['pending'] == 22,
          label + ' opens the optional interruption controls without advancing the queue')

    confirm('interrupt')
    hold = page.locator('#yt-news-recovery-hold')
    recover = page.locator('#yt-news-queue-recover')
    expect(hold).to_be_visible()
    expect(page.locator('#yt-news-queue-stop')).to_be_visible()
    expect(page.locator('#yt-news-queue-run, #yt-news-queue-resume')).to_have_count(0)
    expect(recover).to_have_count(0)
    held = status(site, campaign)
    check(posts == ['interrupt'] and held['state'] == 'held' and held['in_progress'] == 1
          and held['attempts'] == 1 and held['pending'] == 21,
          label + ' records one interrupted attempt and withholds early recovery')

    site.now += 120
    page.reload()
    expect(hold).to_be_visible()
    expect(recover).to_be_visible()
    check(posts == ['interrupt'] and status(site, campaign)['state'] == 'held',
          label + ' offers explicit recovery after two minutes without an automatic restart')

    confirm('recover')
    resume = page.locator('#yt-news-queue-resume')
    expect(resume.get_by_role('button')).to_have_text('Testcampagne hervatten' if touch else 'Resume rehearsal')
    expect(resume).to_be_visible()
    expect(hold).to_have_count(0)
    expect(page.locator('#yt-news-queue-run')).to_have_count(0)
    result = status(site, campaign)
    check(posts == ['interrupt','recover'] and result['state'] == 'paused' and result['pending'] == 21
          and result['attempts'] == result['uncertain'] == 1 and result['in_progress'] == 0
          and [row['action'] for row in journal(site)] == ['stage','interrupt','recover'],
          label + ' leaves one uncertain position and pauses the rest without retrying')
    context.close()


def main():
    if len(sys.argv) != 2 or not __debug__ or os.getenv('YT_NEWS_DISPOSABLE') != 'yes':
        raise SystemExit('Use an isolated site and supply the candidate ZIP')
    with sync_playwright() as pw:
        for engine, touch in [(pw.chromium, False), (pw.webkit, True)]:
            with WorkerSite(plugin=sys.argv[1]) as site:
                browser = engine.launch(executable_path=None if touch else os.getenv('YT_NEWS_CHROMIUM'))
                try:
                    exercise(browser, site, touch)
                finally:
                    browser.close()


if __name__ == '__main__':
    main()
