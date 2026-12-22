"""Review and confirm one test against the disposable CLI mail recorder in offline Chromium."""
from html import escape
import json
import os
from pathlib import Path
from runpy import run_path
import sys
from urllib.parse import parse_qsl

from playwright.sync_api import expect, sync_playwright

from harness import Site
from roundtrip import check
from review_preview import review_preview

HERE = Path(__file__).resolve().parent
settings = run_path(str(HERE / 'delivery-settings-browser.py'))
fixture, admin, URL = settings['fixture'], settings['admin'], settings['URL']
RECORDER = (HERE / 'wordpress-trial-fixture.php').read_text().removeprefix('<?php')
ACCEPTED = URL + '&delivery_result=test_accepted'


def exercise(browser, site, mobile):
    label = 'Dutch mobile' if mobile else 'English desktop'
    early = RECORDER + "\ndefine('CONCATENATE_SCRIPTS',false);" + (fixture['DUTCH'] if mobile else '')
    values = {'sender': 'Renée de Wit', 'from': 'garden+news@example.org', 'mailbox': 'reader@example.net'}
    record = site.work / 'trial.json'
    steps = []

    def recorded():
        return json.loads(record.read_text()) if record.exists() else []

    def intercept(route):
        req = route.request
        if req.method == 'GET':
            if req.url.split('#')[0] not in (URL, ACCEPTED):
                return admin['intercept'](site, route)
            reply = site.request('admin', req.url, early=early, after=settings['SCREEN'])
            assert reply.status == 200 and all(value not in reply.body for value in values.values())
            return route.fulfill(content_type='text/html', body=reply.body)
        if req.method != 'POST' or req.url != fixture['POST']:
            return route.abort()

        fields = dict(parse_qsl(req.post_data or '', keep_blank_values=True))
        assert fields['action'] == 'yt_news_wordpress_trial'
        assert fields['step'] == ('confirm' if steps else 'review')
        assert not recorded() and not {'cc', 'bcc', 'campaign', 'password'}.intersection(fields)
        if not steps:
            assert values.items() <= fields.items() and 'approve' not in fields
        else:
            assert steps == ['review'] and fields['approve'] == '1'
        reply = site.request('post', req.url, early=early, post=fields)
        assert all(value not in str(reply.headers) for value in values.values())
        steps.append(fields['step'])
        if fields['step'] == 'review':
            assert reply.status == 200 and 'no-store' in str(reply.headers.get('cache-control'))
            headers = {key: reply.headers[key][-1].split(':', 1)[1].strip()
                       for key in ('cache-control', 'content-security-policy', 'referrer-policy') if key in reply.headers}
            return route.fulfill(content_type='text/html', headers=headers, body=reply.body)
        assert reply.status == 303 and reply.location == ACCEPTED + '#yt-news-delivery-settings'
        # A fresh intercepted GET keeps the verified WordPress redirect inside the fixture.
        refresh = '<meta http-equiv="refresh" content="0;url=' + escape(reply.location) + '">'
        return route.fulfill(content_type='text/html', body=refresh)

    def press(control):
        control.tap() if mobile else control.click()

    def fits(controls):
        return all(control.evaluate("""el => {
            const rect = el.getBoundingClientRect();
            return rect.width > 0 && rect.height > 0 && rect.left + scrollX >= 0
                && rect.right + scrollX <= innerWidth;
        }""") for control in controls)

    with browser.new_context(viewport={'width': 390 if mobile else 1366, 'height': 844},
                             is_mobile=mobile, has_touch=mobile, service_workers='block') as context:
        context.route('**/*', intercept)
        page = context.new_page()
        page.set_default_timeout(15000)
        page.goto(URL)
        panel = page.locator('#yt-news-wordpress-trial-panel')
        form = panel.locator('#yt-news-wordpress-trial')
        if not form.is_visible():
            press(panel.locator('summary'))
        fields = [form.locator('[name=' + name + ']') for name in values]
        review = form.get_by_role('button')
        expect(review).to_be_visible()
        check(not steps and not recorded() and fits([*fields, review]),
              label + ' offers a review form that fits without calling mail')
        for field, value in zip(fields, values.values()):
            field.fill(value)
        press(review)
        confirmation = page.locator('#yt-news-wordpress-confirm')
        approve = confirmation.locator('[name=approve]')
        send = confirmation.get_by_role('button', exact=True,
                                        name='Eén testmail verzenden' if mobile else 'Send one test email')
        expect(send).to_be_visible()
        expect(approve).not_to_be_checked()
        visible = page.locator('body').inner_text()
        check(steps == ['review'] and not recorded() and all(value in visible for value in values.values())
              and fits([approve, send]) and approve.evaluate('el => el.required && el.validity.valueMissing'),
              label + ' shows the sender and recipient before explicit approval')
        review_preview(page, 'wordpress-trial', mobile, values,
                       'Geef de wortels water voordat de zon te fel wordt.' if mobile
                       else 'Water the roots before the sun gets hot.')
        press(send)
        check(steps == ['review'] and not recorded() and confirmation.is_visible(),
              label + ' cannot submit while approval is unchecked')
        press(approve)
        expect(approve).to_be_checked()
        with page.expect_response(lambda r: r.request.method == 'GET' and r.url.split('#')[0] == ACCEPTED):
            press(send)
        notice = page.locator('#yt-news-delivery-result')
        expect(notice).to_be_visible()
        calls = recorded()
        check(steps == ['review', 'confirm'] and len(calls) == 1 and calls[0]['to'] == values['mailbox'],
              label + ' reports one accepted handoff to the nominated mailbox in the recorder')
        page.reload()
        expect(notice).to_have_count(0)
        check(steps == ['review', 'confirm'] and recorded() == calls
              and all(value not in page.content() and value not in page.url for value in values.values()),
              label + ' reloads without repeating the handoff or exposing test details')


if __name__ == '__main__':
    if len(sys.argv) != 2 or not __debug__ or os.getenv('YT_NEWS_DISPOSABLE') != 'yes':
        raise SystemExit('Use a disposable installation and supply the candidate ZIP')
    with sync_playwright() as pw:
        browser = pw.chromium.launch(executable_path=os.getenv('YT_NEWS_CHROMIUM', '/usr/bin/chromium'))
        try:
            for mobile in (False, True):
                with Site(plugin=sys.argv[1]) as site:
                    exercise(browser, site, mobile)
        finally:
            browser.close()
