"""Confirm a privately recorded request through the public pages in offline Chromium."""
import os
from pathlib import Path
import sys
from urllib.parse import parse_qsl, urlsplit

from playwright.sync_api import expect, sync_playwright

from harness import BASE
from opt_in_site import OptInSite, UNSUBSCRIBE, VISITOR, link as confirmation_link, message, review, send, setup, unsubscribe_link
from roundtrip import check

DUTCH = """
    add_filter('locale', static fn() => 'nl_NL');
    add_filter('determine_locale', static fn() => 'nl_NL');
"""


def exercise(browser, site, mobile):
    label = 'Dutch mobile' if mobile else 'English desktop'
    data = setup(site, locale='nl_NL' if mobile else 'en_US')
    call = send(site, review(site, data))
    link = confirmation_link(call)
    token = urlsplit(link).fragment
    assert token and link == VISITOR + '#' + token
    leave = unsubscribe_link(call)
    leave_label = 'Afmelden voor deze of alle nieuwsbrieven' if mobile else 'Unsubscribe from this list or all newsletters'
    check(urlsplit(leave).fragment != token and all(leave_label in p.get_content() for p in message(call).iter_parts()),
          label + ' receives a localized unsubscribe link in both email alternatives')
    events, unexpected = [], []

    def intercept(route):
        req = route.request
        if req.url != VISITOR or req.method not in ('GET', 'POST'):
            unexpected.append(req.resource_type)
            return route.abort()
        assert 'referer' not in req.headers
        fields = None
        if req.method == 'POST':
            fields = dict(parse_qsl(req.post_data, keep_blank_values=True))
            assert fields['token'] == token
            if fields['step'] == 'preview':
                assert set(fields) == {'step', 'token'}
            else:
                assert fields['step'] == 'confirm' and fields['confirm'] == 'yes' and fields['review']
                assert set(fields) == {'step', 'token', 'review', 'confirm'}
        events.append(fields['step'] if fields else 'open')
        reply = site.request('post', VISITOR, uid=0, post=fields, early=DUTCH if mobile else '')
        assert reply.status == 200 and not reply.location
        headers = {k: reply.headers[k][-1].split(':', 1)[1].strip() for k in (
            'content-type', 'cache-control', 'content-security-policy', 'x-frame-options',
            'referrer-policy', 'x-content-type-options', 'x-robots-tag')}
        assert 'private' in headers['cache-control'] and 'no-store' in headers['cache-control']
        assert headers['referrer-policy'] == 'no-referrer' and headers['x-frame-options'] == 'DENY'
        assert 'noindex' in headers['x-robots-tag'] and headers['x-content-type-options'] == 'nosniff'
        assert "default-src 'none'" in headers['content-security-policy'] and token not in str(reply.headers)
        assert data['email'] not in reply.body and data['id'] not in reply.body
        return route.fulfill(status=200, headers=headers, body=reply.body)

    def visit(scripts):
        context = browser.new_context(viewport={'width': 390 if mobile else 1366, 'height': 844},
                                      is_mobile=mobile, has_touch=mobile, java_script_enabled=scripts,
                                      service_workers='block')
        context.route('**/*', intercept)
        return context

    def press(control):
        control.tap() if mobile else control.click()

    def fits(page):
        return page.evaluate("""() => document.documentElement.scrollWidth <= innerWidth &&
            Array.from(document.querySelectorAll('button')).every(el => {
                const rect=el.getBoundingClientRect();
                return rect.left >= 0 && rect.right <= innerWidth && rect.height >= 44;
            })""")

    def snapshot(page, state):
        folder = os.getenv('YTN_SHOTS')
        if folder:
            Path(folder).mkdir(parents=True, exist_ok=True)
            page.screenshot(path=str(Path(folder) / ('opt-in-' + data['locale'] + '-' + state + '.png')),
                            full_page=True)

    # The manual fallback only reviews the notice. Leave without confirming and follow the same link again.
    with visit(False) as context:
        page = context.new_page()
        page.goto(VISITOR)
        field = page.get_by_label('Bevestigingscode' if mobile else 'Confirmation code')
        expect(field).to_be_visible()
        assert events == ['open'] and not page.locator('[name=confirm]').count()
        field.fill(token)
        press(page.get_by_role('button'))
        expect(page.locator('blockquote')).to_have_text(data['notice'])
        check(events == ['open', 'preview'] and page.url == VISITOR,
              label + ' reviews a manually pasted code without JavaScript or a consent change')

    with visit(True) as context:
        page = context.new_page()
        page.goto(link, wait_until='commit')
        submit = page.get_by_role('button', name='Mijn inschrijving bevestigen' if mobile
                                  else 'Confirm my subscription', exact=True)
        expect(submit).to_be_visible()
        expect(page.locator('section')).to_have_attribute('lang', data['locale'])
        expect(page.locator('h2')).to_have_text(data['title'])
        expect(page.locator('section p')).to_have_text(data['controller'])
        expect(page.locator('blockquote')).to_have_text(data['notice'])
        check(events == ['open', 'preview'] * 2 and page.url == VISITOR and fits(page),
              label + ' removes the fragment and shows the scoped notice and a separate confirmation button')
        links = page.locator('footer a').evaluate_all('links => links.map(a => a.href)')
        check(links and all(href.startswith(BASE + '/') and token not in href for href in links)
              and token not in page.locator('body').inner_text() and UNSUBSCRIBE not in page.content() and not unexpected,
              label + ' keeps the code off the page and contact links and loads no third-party resources')
        snapshot(page, 'review')
        press(submit)
        expect(page.get_by_role('status')).to_be_visible()
        expect(page.locator('h1')).to_have_text('Inschrijving bevestigd' if mobile else 'Subscription confirmed')
        check(events == ['open', 'preview'] * 2 + ['confirm'] and fits(page) and token not in page.content()
              and page.url == VISITOR and not page.locator('form').count(),
              label + ' confirms once after the visitor acts and clears the code')
        anchor = page.get_by_role('link', name=leave_label, exact=True)
        expect(anchor).to_be_visible()
        destination = anchor.get_attribute('href')
        check(destination.startswith(UNSUBSCRIBE+'#') and 80 <= len(urlsplit(destination).fragment) <= 256
              and urlsplit(destination).fragment not in page.inner_text('body') and not unexpected,
              label + ' offers a separate private withdrawal link on the success page only')
        snapshot(page, 'success')
        # Opening the email again starts a fresh document, not a hash change on the success page.
        page = context.new_page()
        page.goto(link, wait_until='commit')
        expect(page.get_by_role('alert')).to_be_visible()
        check(events[-2:] == ['open', 'preview'] and events.count('confirm') == 1
              and not page.locator('form').count() and not unexpected and fits(page)
              and all(value not in page.content() for value in (token, data['title'], data['notice'], UNSUBSCRIBE)),
              label + ' reopens the link with generic guidance and no further confirmation')
        snapshot(page, 'used')


if __name__ == '__main__':
    if len(sys.argv) != 2 or not __debug__ or os.getenv('YT_NEWS_DISPOSABLE') != 'yes':
        raise SystemExit('Use a disposable site and supply the candidate ZIP')
    with sync_playwright() as pw:
        browser = pw.chromium.launch(executable_path=os.getenv('YT_NEWS_CHROMIUM', '/usr/bin/chromium'))
        try:
            for mobile in (False, True):
                with OptInSite(plugin=sys.argv[1]) as site:
                    exercise(browser, site, mobile)
        finally:
            browser.close()
