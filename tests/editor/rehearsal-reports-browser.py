"""Read individual and combined rehearsal results on an isolated WordPress site."""
import os
from pathlib import Path
import re
from runpy import run_path
import sys
from urllib.parse import urldefrag, urlsplit

from playwright.sync_api import expect, sync_playwright

from approval import cron_hooks, saved
from audience import rows, run
from campaigns import state
from harness import BASE, Site
from navigation import intercept as asset
from rehearsal import QUEUE, apply, args, counts, journal, status
from roundtrip import check

HERE = Path(__file__).resolve().parent
flow = run_path(str(HERE / 'rehearsal-flow-browser.py'))
admin = flow['admin']
REPORTS = admin['ADMIN'] + 'yt-news-activity'
TITLE = 'Harbour notes — winter edition'
SECOND = 'December & januari · ' + 'Winterwandeling' * 5


def seed(site):
    selections = flow['selections'](site)
    done, pending = (item[0] for item in selections)
    assert run(site, QUEUE + args(selections, SECOND) + r"""
        [$pairs, $name] = $args;
        if (!$approvals->initialize($pairs[0][0], $pairs[0][1])) throw new RuntimeException('setup');
        foreach ($pairs as [$cid, $sid, $digest]) {
            $intent = ['campaign'=>$cid, 'snapshot'=>$sid, 'digest'=>$digest,
                'request_id'=>wp_generate_uuid4(), 'local'=>'', 'zone'=>wp_timezone_string(),
                'offset'=>'', 'utc'=>''];
            if (!$approvals->approve($intent, true)) throw new RuntimeException('approval');
        }
        echo json_encode($queue->initialize($pairs[0][0]) &&
            \YTNews\RecordNames::rename('campaign', $pairs[1][0], 'initial', $name) === 'saved');
    """)
    assert apply(site, done, 'stage', 0) == 'ok' and apply(site, done, 'run', 1) == 'ok'
    assert apply(site, pending, 'stage', 0) == 'ok'
    check(counts(status(site, done), 'complete', 2, simulated=1)
          and counts(status(site, pending), 'ready', 1, pending=1),
          'One mailing is complete and a second mailing from the same draft is waiting')
    return done, pending


def exercise(browser, site, done, pending, mobile):
    width, label = (390, 'Dutch mobile') if mobile else (1366, 'English desktop')
    early = admin['EARLY'] + (admin['DUTCH'] if mobile else '')
    queue = flow['HISTORY'] + '&campaign=' + done
    report = REPORTS + '&rehearsal=' + done
    posts = []

    def intercept(route):
        request = route.request
        if request.method != 'GET':
            posts.append(request.method)
            return route.abort()
        if not request.url.startswith(BASE + '/'):
            return route.abort()
        url = urldefrag(request.url).url
        if url in (queue, report, REPORTS):
            reply = site.request('admin', url, early=early, after=admin['SCREEN'])
            assert reply.status == 200
            return route.fulfill(content_type='text/html', body=reply.body)
        if urlsplit(request.url).path.endswith('.php'):
            return route.abort()
        return asset(site, route)

    def fits(control):
        return control.evaluate("""(el, width) => {
            const r = el.getBoundingClientRect();
            return innerWidth === width && r.width > 0 && r.height > 0 && r.left + scrollX >= -1 &&
                r.right + scrollX <= width + 1 && el.scrollWidth <= el.clientWidth + 1;
        }""", width)

    with browser.new_context(viewport={'width': width, 'height': 844}, is_mobile=mobile,
                             has_touch=mobile, service_workers='block') as context:
        context.route('**/*', intercept)
        page = context.new_page()
        page.set_default_timeout(15000)
        section = page.locator('#yt-news-rehearsals')
        completed = section.locator('#yt-news-rehearsal-' + done)
        waiting = section.locator('#yt-news-rehearsal-' + pending)

        def follow(parent, name):
            link = parent.get_by_role('link', name=name, exact=True)
            expect(link).to_be_visible()
            check(fits(link), label + ' displays the full link ' + name)
            link.tap() if mobile else link.press('Enter')

        def verify(listing):
            expect(page.locator('.ytn-tabs a[aria-current=page]')).to_have_attribute('href', REPORTS)
            expect(section.locator('article.ytn-result')).to_have_count(2 if listing else 1)
            expect(completed.locator('h3')).to_contain_text(TITLE)
            metric = completed.locator('.ytn-result-counts dt').filter(
                has_text=re.compile(r'^\s*Gesimuleerd\s*$' if mobile else r'^\s*Simulated\s*$'))
            expect(metric).to_be_visible()
            expect(metric.locator('xpath=following-sibling::dd[1]')).to_have_text('1')
            check(fits(section) and fits(completed) and fits(metric),
                  label + ' shows the completed total without horizontal scrolling')
            expect(section.locator('form, input, iframe')).to_have_count(0)
            assert not any(text in section.inner_html() for text in
                           ('eligible@example.invalid', 'pending@example.invalid', 'The first ferry sails at dawn.'))
            if listing:
                expect(waiting.locator('h3')).to_contain_text(SECOND)
                check(fits(waiting) and fits(waiting.locator('h3')), label + ' wraps a long private name')
            else:
                expect(waiting).to_have_count(0)
                check(SECOND not in section.inner_text(), label + ' isolates the selected rehearsal')
            if os.environ.get('YTN_SHOTS'):
                folder = Path(os.environ['YTN_SHOTS'])
                folder.mkdir(exist_ok=True, parents=True)
                name = 'reports-list' if listing else 'reports-one'
                section.screenshot(path=folder / (name + ('-mobile.png' if mobile else '-desktop.png')))

        page.goto(queue)
        follow(page.locator('#yt-news-queue'), 'Rapport bekijken' if mobile else 'View report')
        expect(page).to_have_url(report + '#yt-news-rehearsals')
        verify(False)
        follow(section, 'Alle proefverzendingen' if mobile else 'All rehearsals')
        expect(waiting).to_be_visible()
        assert urldefrag(page.url).url == REPORTS
        verify(True)
        follow(completed, 'Proefverzending openen' if mobile else 'Open rehearsal')
        expect(page).to_have_url(queue + '#yt-news-queue')
        expect(page.locator('#yt-news-queue').get_by_text(
            'Voltooid' if mobile else 'Complete', exact=True)).to_be_visible()
        check(not posts, label + ' returns to the correct completed queue using only GET requests')


def snapshot(site):
    return journal(site), saved(site), rows(site), cron_hooks(site), state(site)


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) != 2 or os.getenv('YT_NEWS_DISPOSABLE') != 'yes':
        raise SystemExit('python3 tests/editor/rehearsal-reports-browser.py CANDIDATE.zip')
    with Site(plugin=sys.argv[1]) as site, sync_playwright() as pw:
        done, pending = seed(site)
        before = snapshot(site)
        browser = pw.chromium.launch(executable_path=os.getenv('YT_NEWS_CHROMIUM', '/usr/bin/chromium'))
        try:
            for mobile in (False, True):
                exercise(browser, site, done, pending, mobile)
                check(snapshot(site) == before and before[-1][2] and not (site.work / 'attempts').exists(),
                      'Viewing reports leaves queues, approvals, selections, schedule and delivery block intact')
        finally:
            browser.close()
