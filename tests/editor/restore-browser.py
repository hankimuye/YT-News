"""Verify the site-wide restore hold in the English and Dutch WordPress Tools tab."""
from html import escape
import os
from pathlib import Path
from runpy import run_path
import sys
from tempfile import TemporaryDirectory
from urllib.parse import parse_qsl

from playwright.sync_api import expect, sync_playwright

from audience import SERVICE, run, submit
from harness import BASE, Site
from rehearsal import forms, journal, prepare
from roundtrip import check
from worker import settings


fixture = run_path(str(Path(__file__).with_name('recovery-browser.py')))
admin = fixture['admin']
rooted = run_path(str(Path(__file__).with_name('subscriber-capacity.py')))['rooted']
URL = BASE + '/wp-admin/admin.php?page=yt-news-tools'
TARGET = URL + '#yt-news-restore'
SCREEN = admin['HEAD'] + SERVICE + r'(new \YTNews\Admin($f))->tools();' + admin['END']


def state(site):
    return run(site, r"""
        echo json_encode([\YTNews\RestoreGuard::status($wpdb)['state'],
            \YTNews\RehearsalWorker::report()['enabled'],
            wp_next_scheduled(\YTNews\RehearsalWorker::HOOK)!==false]);
    """)


def fits(control):
    expect(control).to_be_visible()
    return control.evaluate("""el => {
        const r = el.getBoundingClientRect();
        return r.height > 0 && r.width > 0 && r.left + scrollX >= 0 && r.right + scrollX <= innerWidth;
    }""")


def exercise(browser, site, touch):
    # Create real audience and approval storage, then arm the worker without running it.
    cid = prepare(site)['cases']['first'][0]
    assert submit(site, forms(site, cid)['init']).status == 303
    assert submit(site, settings(site, cid)['enable']).status == 303
    label = 'Touch WebKit (Dutch)' if touch else 'Desktop Chromium (English)'
    early = fixture['DUTCH'] if touch else ''
    posts = []

    def intercept(route):
        request = route.request
        if request.method == 'GET' and request.url.split('#')[0] == URL:
            reply = site.request('admin', URL, early=early + "define('CONCATENATE_SCRIPTS',false);", after=SCREEN)
            assert reply.status == 200
            return route.fulfill(content_type='text/html', body=reply.body)
        if request.method == 'GET':
            return admin['intercept'](site, route)
        if request.method != 'POST' or request.url != fixture['POST']:
            return route.abort()
        fields = dict(parse_qsl(request.post_data or '', keep_blank_values=True))
        assert fields['action'] == 'yt_news_restore_guard' and fields['_wpnonce'] and len(fields['revision']) == 64
        assert fields['operation'] == ('release' if posts else 'hold')
        if posts:
            assert fields['evidence'] == fields['privacy'] == 'yes'
        reply = site.request('post', request.url, post=fields, early=early)
        assert reply.status == 303 and reply.location == TARGET
        posts.append(fields['operation'])
        # Follow the verified Location through interception, never through an external server.
        refresh = '<meta http-equiv="refresh" content="0;url=' + escape(reply.location) + '">'
        return route.fulfill(content_type='text/html', body=refresh)

    context = browser.new_context(viewport={'width':390 if touch else 1366, 'height':844},
                                  is_mobile=touch, has_touch=touch, service_workers='block')
    context.route('**/*', intercept)
    page = context.new_page()
    page.set_default_timeout(15000)

    def activate(control):
        control.tap() if touch else control.click()

    def change(button):
        with page.expect_response(lambda r: r.request.method == 'GET' and r.url.split('#')[0] == URL):
            activate(button)

    page.goto(URL)
    panel = page.locator('#yt-news-restore')
    summary = panel.locator('summary')
    expect(summary).to_have_text('Back-up en herstel' if touch else 'Backup and restore')
    hold = panel.locator('#yt-news-restore-hold').get_by_role('button')
    release = panel.locator('#yt-news-restore-release')
    expect(hold).to_be_hidden()
    activate(summary)
    expect(hold).to_have_text('Herstelblokkade instellen' if touch else 'Place restore hold')
    check(fits(hold) and not posts and state(site) == ['open', True, True],
          label + ' opens the restore controls without affecting the enabled schedule')

    change(hold)
    expect(release).to_be_visible()
    expect(panel.locator('strong')).to_have_text('Herstelblokkade actief' if touch else 'Restore hold active')
    check(posts == ['hold'] and state(site) == ['held', False, False],
          label + ' places the hold and removes the scheduled callback')
    page.reload()
    button = release.get_by_role('button')
    expect(button).to_have_text('Herstelblokkade opheffen' if touch else 'Release restore hold')
    evidence = release.locator('input[name=evidence]')
    privacy = release.locator('input[name=privacy]')
    check(posts == ['hold'] and fits(button) and all(fits(box) and box.evaluate(
        'el => el.required && el.validity.valueMissing && !el.checked') for box in (evidence, privacy)),
        label + ' retains the hold after reload with both required checks visible and clear')
    activate(evidence)
    check(evidence.is_checked() and not release.evaluate('form => form.checkValidity()')
          and posts == ['hold'] and state(site) == ['held', False, False],
          label + ' cannot release with only the attempt history reviewed')
    activate(privacy)
    assert release.evaluate('form => form.checkValidity()')
    change(button)
    expect(panel.locator('#yt-news-restore-hold')).to_have_count(1)
    expect(hold).to_be_hidden()
    expect(release).to_have_count(0)
    page.reload()
    check(posts == ['hold', 'release'] and state(site) == ['open', False, False] and not journal(site),
          label + ' releases explicitly and keeps automatic runs off without a queue event')
    context.close()


def main():
    if len(sys.argv) != 2 or not __debug__ or os.getenv('YT_NEWS_DISPOSABLE') != 'yes':
        raise SystemExit('Use an isolated site and supply the candidate ZIP')
    with sync_playwright() as pw:
        for engine, touch in [(pw.chromium, False), (pw.webkit, True)]:
            config = Site(plugin=sys.argv[1])
            with TemporaryDirectory(dir=config.work.parent) as folder, rooted(config, folder) as site:
                browser = engine.launch(executable_path=None if touch else os.getenv('YT_NEWS_CHROMIUM'))
                try:
                    exercise(browser, site, touch)
                finally:
                    browser.close()


if __name__ == '__main__':
    main()
