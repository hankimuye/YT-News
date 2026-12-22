"""Approve and manually rehearse a saved selection inside disposable WordPress."""
from html import escape
import json
import os
from pathlib import Path
from runpy import run_path
import sys
from urllib.parse import parse_qsl, urlsplit

from playwright.sync_api import expect, sync_playwright

from approval import cron_hooks, saved
from audience import run
from campaigns import state
from harness import BASE, Site
from navigation import intercept as asset
from rehearsal import args, counts, journal, status
from roundtrip import check, param

HERE = Path(__file__).resolve().parent
admin = run_path(str(HERE / 'admin-tabs.py'))
flow = run_path(str(HERE / 'newsletter-flow.py'))
HISTORY = admin['ADMIN'] + 'yt-news-campaigns'
INIT = 'yt_news_init_rehearsal_approvals'
APPROVE = 'yt_news_approve_rehearsal'
QUEUE = 'yt_news_rehearsal_queue'


def selections(site):
    draft, _, _, list_id = flow['setup'](site)
    return run(site, args(draft, list_id) + r"""
        if ($c->initialize() !== true || $a->initialize() !== true) throw new RuntimeException('setup');
        $artifact = $c->review($args[0])['artifact'];
        $pairs = [];
        for ($i = 0; $i < 2; ++$i) {
            $cid = wp_generate_uuid4();
            $sid = wp_generate_uuid4();
            if ($c->prepare($cid,$artifact->draft,$artifact->revision,$artifact->digest,'wordpress') !== true) {
                throw new RuntimeException('mailing');
            }
            $plan = $a->review($cid, [$args[1]]);
            if (is_wp_error($plan) || $plan['counts']['unique'] !== 1 || $plan['counts']['excluded'] !== 1
                || is_wp_error($a->capture($cid,[$args[1]],$sid,$plan['digest']))) throw new RuntimeException('selection');
            $pairs[] = [$cid,$sid,$plan['digest']];
        }
        echo json_encode($pairs);
    """)


def exercise(browser, site, selection, mobile):
    cid, sid, digest = selection
    label = 'Dutch mobile' if mobile else 'English desktop'
    width = 390 if mobile else 1366
    stage = 'stage' if mobile else 'setup-stage'
    expected = ([] if mobile else [INIT]) + [APPROVE, stage, 'run']
    posts = []
    recorder = (HERE / 'wordpress-trial-fixture.php').read_text().removeprefix('<?php')
    early = recorder + admin['EARLY'] + (admin['DUTCH'] if mobile else '')

    def intercept(route):
        req = route.request
        if req.method == 'POST' and req.url == BASE + '/wp-admin/admin-post.php':
            fields = dict(parse_qsl(req.post_data or '', keep_blank_values=True))
            # Never dispatch an unexpected command, especially a test email or worker change.
            action = fields['action']
            assert action in (INIT, APPROVE, QUEUE) and fields['campaign'] == cid and fields['_wpnonce']
            operation = fields['operation'] if action == QUEUE else action
            assert operation == expected[len(posts)]
            if action != QUEUE:
                assert fields['snapshot'] == sid
            if action == APPROVE:
                assert fields['ack'] == 'yes' and fields['digest'] == digest and fields['local'] == ''
            if operation == 'run':
                assert fields['limit'] == '1'
            posts.append(operation)
            reply = site.request('post', req.url, early=early, post=fields)
            assert (site.work / 'trial.json').read_text() == '[]'
            assert reply.status == 303 and reply.location.startswith(HISTORY + '&')
            assert param(reply.location, 'campaign') == cid
            # Keep the destination inside Playwright interception after the signed POST.
            refresh = '<meta http-equiv="refresh" content="0;url=' + escape(reply.location) + '">'
            return route.fulfill(content_type='text/html', body=refresh)
        if req.method != 'GET' or not req.url.startswith(BASE + '/'):
            return route.abort()
        if req.url.startswith(HISTORY + '&'):
            assert param(req.url, 'campaign') == cid
            reply = site.request('admin', req.url, early=early, after=admin['SCREEN'])
            assert reply.status == 200 and 'pending@example.invalid' not in reply.body and 'eligible@example.invalid' not in reply.body
            return route.fulfill(content_type='text/html', body=reply.body)
        if urlsplit(req.url).path.endswith('.php'):
            return route.abort()
        return asset(site, route)

    def fits(control):
        return control.evaluate("""(el, width) => {
            const r = el.getBoundingClientRect();
            return innerWidth === width && r.left + scrollX >= -1 && r.right + scrollX <= width + 1 &&
                r.width > 0 && r.height > 0 && el.scrollWidth <= el.clientWidth + 1;
        }""", width)

    with browser.new_context(viewport={'width': width, 'height': 844}, is_mobile=mobile,
                             has_touch=mobile, service_workers='block') as context:
        context.route('**/*', intercept)
        page = context.new_page()
        page.set_default_timeout(15000)

        def activate(form, name):
            button = page.locator('#yt-news-' + form).get_by_role('button')
            expect(button).to_be_visible()
            check(fits(button), label + ' shows the full ' + name + ' button')
            if os.environ.get('YTN_SHOTS'):
                path = Path(os.environ['YTN_SHOTS'])
                path.mkdir(exist_ok=True, parents=True)
                suffix = '-mobile' if mobile else '-desktop'
                page.screenshot(path=path / ('rehearsal-' + name + suffix + '.png'), full_page=True)
            button.tap() if mobile else button.press('Enter')

        page.goto(HISTORY + '&campaign=' + cid + '&snapshot=' + sid)
        steps = page.locator('.ytn-steps')
        expect(steps.locator('[aria-current=step]')).to_have_count(1)
        expect(steps.locator('li').nth(3)).to_have_attribute('aria-current', 'step')
        check(fits(steps) and 'Harbour readers' in page.locator('#yt-news-recipients').inner_text()
              and not posts, label + ' opens the saved list at step four without approving it')
        if mobile:
            expect(page.locator('#yt-news-approval-time [name=local]')).to_have_value('')
            expect(page.locator('#yt-news-init-approval')).to_have_count(0)
            activate('approval-time', 'timing')
        else:
            activate('init-approval', 'setup')
        form = page.locator('#yt-news-approve-rehearsal')
        ack = form.get_by_role('checkbox')
        expect(ack).to_be_visible()
        expect(ack).not_to_be_checked()
        preview = page.frame_locator('.ytn-saved iframe')
        image_label = preview.get_by_text(('Afbeelding' if mobile else 'Image') + ' — Harbour view', exact=True)
        expect(image_label).to_be_visible()
        page.locator('.ytn-saved iframe').scroll_into_view_if_needed()
        check(image_label.evaluate('el => el.offsetHeight < 90 && el.clientWidth >= 180'),
              label + ' renders the image description at a readable width')
        if os.environ.get('YTN_SHOTS'):
            path = Path(os.environ['YTN_SHOTS'])
            path.mkdir(exist_ok=True, parents=True)
            suffix = '-mobile' if mobile else '-desktop'
            page.locator('.ytn-saved iframe').screenshot(path=path / ('rehearsal-email' + suffix + '.png'))
        expect(preview.locator('img, a[href]')).to_have_count(0)
        check(page.locator('#yt-news-queue, #yt-news-wordpress-trial').count() == 0
              and fits(page.locator('.ytn-rehearse')),
              label + ' shows inert image descriptions with no mail or queue controls during approval')
        check(ack.evaluate('el => el.required && !el.checkValidity()')
              and posts == ([] if mobile else [INIT]) and not any(r['campaign_id'] == cid for r in saved(site)),
              label + ' requires explicit confirmation after review and records no decision yet')
        ack.tap() if mobile else ack.press('Space')
        expect(ack).to_be_checked()
        activate('approve-rehearsal', 'approval')
        expect(page.locator('#yt-news-queue-' + stage)).to_be_visible()
        decision, = [json.loads(r['payload']) for r in saved(site) if r['campaign_id'] == cid]
        check(decision['adapter'] == 'disabled-v1' and decision['unique'] == 1
              and decision['intent']['snapshot'] == sid and decision['timing']['when'] == 'now'
              and not status(site, cid), label + ' approves one recipient without staging or sending')
        activate('queue-' + stage, 'queue')
        expect(page.locator('#yt-news-queue-run')).to_be_visible()
        check(page.url.endswith('#yt-news-queue') and counts(status(site, cid), 'ready', 1, pending=1),
              label + ' queues one test recipient and waits for manual simulation')
        activate('queue-run', 'run')
        queue = page.locator('#yt-news-queue')
        expect(queue.get_by_text('Voltooid' if mobile else 'Complete', exact=True)).to_be_visible()
        row = queue.get_by_role('row', name='Gesimuleerd 1' if mobile else 'Simulated 1', exact=True)
        expect(row).to_be_visible()
        expect(page.locator('#yt-news-queue-run')).to_have_count(0)
        check(posts == expected and counts(status(site, cid), 'complete', 2, simulated=1)
              and [r['action'] for r in journal(site) if r['campaign_id'] == cid] == ['stage', 'run']
              and state(site)[2] and not (site.work / 'attempts').exists(),
              label + ' completes a single simulation with subscriber delivery blocked and no mail handoff')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) != 2 or os.getenv('YT_NEWS_DISPOSABLE') != 'yes':
        raise SystemExit('python3 tests/editor/rehearsal-flow-browser.py CANDIDATE.zip')
    with Site(plugin=sys.argv[1]) as site, sync_playwright() as pw:
        first, second = selections(site)
        hooks = cron_hooks(site)
        browser = pw.chromium.launch(executable_path=os.getenv('YT_NEWS_CHROMIUM', '/usr/bin/chromium'))
        try:
            exercise(browser, site, first, False)
            exercise(browser, site, second, True)
            check(cron_hooks(site) == hooks, 'Manual rehearsals leave the WordPress schedule unchanged')
        finally:
            browser.close()
