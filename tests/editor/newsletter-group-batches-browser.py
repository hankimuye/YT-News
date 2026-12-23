"""Pause and resume a six-person group on Dutch mobile. Offline WordPress and mail recorder only."""
from html import escape, unescape
import json
import os
from pathlib import Path
from runpy import run_path
import sys
from urllib.parse import parse_qsl, unquote_plus, urlsplit

from playwright.sync_api import expect, sync_playwright

from audience import run
from harness import BASE
from navigation import intercept as asset
from opt_in_site import OptInSite
from roundtrip import check

here = Path(__file__).parent
screen = run_path(str(here/'newsletter-group-delivery-browser.py'))
delivery = run_path(str(here/'newsletter-group-delivery.py'))
admin, fits, single = (screen[k] for k in ('admin', 'fits', 'single'))
HISTORY, REPORT, POST, PANEL = (screen[k] for k in ('HISTORY', 'REPORT', 'POST', 'PANEL'))
START, NEXT, SEND = (delivery[k].replace('-', '_') for k in ('START', 'NEXT', 'SEND'))
RESUME = 'yt_news_review_group_remainder'
guided = delivery['guided']


def exercise(browser, site):
    assert run(site, r"""update_user_meta(get_current_user_id(),'yt_news_interface_mode','advanced');
        echo json_encode(\YTNews\InterfaceMode::advanced());""")
    data = delivery['approved_list'](site)
    early = single['CORE'] + admin['EARLY'] + admin['DUTCH'] + "add_filter('pre_option_show_avatars','__return_zero');"
    positions = [21, 2, 8, 22, 14, 3]
    chosen = [delivery['address'](n) for n in positions]
    posts, calls, external = [], [], []

    def safe(value, visible=False):
        decoded = unquote_plus(unescape(str(value)))
        if visible:
            for address in chosen:
                decoded = decoded.replace(address, '')
        return guided['private'](decoded, data)

    def intercept(route):
        req = route.request
        assert safe(req.url) and safe(req.headers) and data['digest'] not in req.url
        if not req.url.startswith(BASE + '/'):
            external.append(req.resource_type)
            return route.abort()
        if req.method == 'POST' and req.url == POST:
            fields = dict(parse_qsl(req.post_data, keep_blank_values=True))
            action = fields['action']
            assert action == [START, NEXT, SEND, RESUME, SEND][len(posts)]
            assert fields['campaign'] == data['campaign'] and fields['_wpnonce']
            assert safe(req.post_data, action == START)
            if action == START:
                assert fields['emails'].splitlines() == chosen
            else:
                assert 'emails' not in fields and 'email' not in fields
            assert fields['state'] if action == RESUME else fields['digest'] == data['digest']
            assert fields['ack'] == 'yes' if action == SEND else 'ack' not in fields
            posts.append(action)
            reply, submitted = single['post'](site, fields, early=admin['DUTCH'], case='existing')
            assert safe(reply.headers) and not reply.stderr
            if action == SEND:
                assert safe(reply.body)
                assert [item['to'] for item in submitted] == chosen[len(calls):len(calls)+5]
                calls.extend(submitted)
                if len(calls) == 5:
                    assert fields['run'] == 'yes' and reply.status == 200 and not reply.location
                    result = json.loads(reply.body)
                    assert result['accepted'] == 5 and result['status'] == 'more' and result['total'] == 6
                    assert result['next'] and result['nonce'] and 'no-store' in str(reply.headers['cache-control'])
                    return route.fulfill(content_type='application/json', body=reply.body)
                assert 'run' not in fields and guided['redirected'](reply, data)
                assert reply.location.startswith(HISTORY + '&')
                refresh = '<meta http-equiv="refresh" content="0;url=' + escape(reply.location) + '">'
                return route.fulfill(content_type='text/html', body=refresh)
            assert reply.status == 200 and not reply.location and not submitted, (action, reply.status)
            assert safe(reply.body, action != START)
            keys = ('cache-control', 'referrer-policy', 'content-security-policy', 'x-frame-options')
            headers = {k: reply.headers[k][-1].split(':', 1)[1].strip() for k in keys}
            assert 'no-store' in headers['cache-control'] and "default-src 'none'" in headers['content-security-policy']
            assert headers['referrer-policy'] == 'no-referrer' and headers['x-frame-options'] == 'DENY'
            return route.fulfill(content_type='text/html', headers=headers, body=reply.body)
        assert safe(req.post_data or '')
        if req.method != 'GET':
            assert not req.is_navigation_request()
            return route.abort()
        if req.url.split('&', 1)[0] in (HISTORY, REPORT):
            before = guided['recording'](site)
            reply = site.request('admin', req.url, early=early, after=admin['SCREEN'])
            assert reply.status == 200 and not reply.location and safe(reply.headers) and safe(reply.body)
            assert guided['recording'](site) == before
            return route.fulfill(content_type='text/html', body=reply.body)
        if urlsplit(req.url).path.endswith('.php'):
            return route.abort()
        return asset(site, route)

    def reveal(container, count):
        rows = container.locator('details.ytn-batch-progress')
        expect(rows.locator('summary')).to_be_visible(timeout=30000)
        expect(rows.locator('summary')).to_have_text('Individuele resultaten tonen')
        expect(container.locator('p strong').filter(has_text=f'{count} van de 6')).to_be_visible()
        expect(rows.locator('ol')).to_be_hidden()
        rows.locator('summary').tap()
        expect(rows.locator('ol')).to_be_visible()
        expect(rows.locator('li[data-recipient-status=accepted]')).to_have_count(count)
        expect(rows.locator('li[data-recipient-status=waiting]')).to_have_count(6-count)
        assert fits(container) and safe(page.content())

    with browser.new_context(viewport={'width':390, 'height':844}, is_mobile=True, has_touch=True,
                             service_workers='block', offline=True) as context:
        context.route('**/*', intercept)
        page = context.new_page()
        page.set_default_timeout(30000)
        page.clock.install()
        page.goto(HISTORY + '&campaign=' + data['campaign'])
        expect(page.locator('.ytn-tabs a[aria-current=page]')).to_have_text('Campagnes')
        details = page.locator('#yt-news-group-delivery')
        details.locator('summary').tap()
        details.locator('textarea').fill('\n'.join(chosen))
        assert fits(details)
        details.locator('button').tap()
        main = page.get_by_role('main')
        expect(main.locator('progress')).to_have_attribute('value', '20', timeout=30000)
        expect(main.locator('progress')).to_have_attribute('max', '22')
        assert posts == [START] and not calls and safe(page.content())
        site.now += 60
        page.clock.fast_forward(61000)
        panel = page.locator(PANEL)
        confirm = main.locator('#yt-news-send-group')
        ack, send = confirm.get_by_role('checkbox'), confirm.get_by_role('button')
        resume = panel.locator('#yt-news-review-group-remainder button')
        article = page.locator('#yt-news-delivery-results article[data-delivery-status=group]')

        for first, last in ((0, 5), (5, 6)):
            expect(send).to_be_visible(timeout=30000)
            expect(main.locator('li bdi')).to_have_text(chosen)
            expect(main.locator('li[data-batch=accepted] bdi')).to_have_text(chosen[:first])
            expect(main.locator('li[data-batch=now] bdi')).to_have_text(chosen[first:])
            expect(main.locator('li[data-batch=later] bdi')).to_have_count(0)
            expect(send).to_have_accessible_name('Naar de laatste abonnee verzenden' if first
                                                 else 'Nieuwsbrief naar 6 abonnees verzenden')
            expect(ack).not_to_be_checked()
            assert fits(main) and safe(confirm.inner_html()) and safe(page.content(), True)
            send.tap()
            expect(ack).to_be_focused()
            check(ack.evaluate('el => el.validity.valueMissing') and len(calls) == first
                  and delivery['usage'](site)['hour'] == 22 + first and posts.count(SEND) == int(bool(first)),
                  'Dutch mobile requires fresh confirmation for only the last copy' if first else
                  'Dutch mobile confirms all six recipients after all 22 checks')
            ack.tap()
            expect(ack).to_be_checked()
            if not first:
                page.clock.pause_at(page.evaluate('Date.now() / 1000 + 2'))
            send.tap()
            if not first:
                run_panel = main.locator('#ytn-run')
                expect(run_panel.locator('progress')).to_have_attribute('value', '5')
                expect(run_panel.locator('#ytn-count')).to_contain_text('5 van de 6')
                run_panel.get_by_role('button',name='Verzending pauzeren').tap()
                expect(run_panel.get_by_role('status')).to_contain_text('Verzending gepauzeerd')
                page.clock.fast_forward(5000)
                assert len(calls) == 5 and posts.count(SEND) == 1 and fits(run_panel)
                run_panel.get_by_role('link').tap()
                page.clock.resume()
            reveal(panel, last)
            assert len(calls) == last
            record = delivery['record'](site, data)
            assert record['positions'] == positions and record['results'] == ['accepted']*last + ['waiting']*(6-last)
            panel.locator('#yt-news-delivery-results-link').tap()
            reveal(article, last)
            article.get_by_role('link').tap()
            expect(panel.locator('li[data-recipient-status=accepted]')).to_have_count(last, timeout=30000)
            expect(resume).to_have_count(int(last < 6))
            check(safe(page.content()) and delivery['record'](site, data) == record
                  and len(calls) == last and not single['worker']['events'](site),
                  'Reports shows five accepted and one waiting without sending another copy' if last == 5 else
                  'Reports shows all six accepted and reopening the mailing offers no continuation')
            if last == 5:
                resume.tap()

        links = delivery['inspect'](calls, chosen)
        check(len(links) == 6 and delivery['usage'](site)['hour'] == 28 and not external
              and posts == [START, NEXT, SEND, RESUME, SEND],
              'Two confirmations account for six individual messages with distinct IDs and unsubscribe links')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) != 2 or os.getenv('YT_NEWS_DISPOSABLE') != 'yes':
        raise SystemExit('YT_NEWS_DISPOSABLE=yes python3 tests/editor/newsletter-group-batches-browser.py CANDIDATE.zip')
    with sync_playwright() as pw:
        browser = pw.chromium.launch(executable_path=os.getenv('YT_NEWS_CHROMIUM', '/usr/bin/chromium'))
        try:
            with OptInSite(plugin=sys.argv[1]) as site:
                exercise(browser, site)
        finally:
            browser.close()
