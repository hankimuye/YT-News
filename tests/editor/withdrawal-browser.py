"""Use only the private email recorder and intercepted WordPress pages on a disposable site."""
import os
from pathlib import Path
import sys
from urllib.parse import parse_qsl, urlsplit

from playwright.sync_api import expect, sync_playwright

from harness import BASE
from opt_in_site import OptInSite, UNSUBSCRIBE, request_unsubscribe_link, setup
from roundtrip import check

DUTCH = """
    add_filter('locale', static fn() => 'nl_NL');
    add_filter('determine_locale', static fn() => 'nl_NL');
"""


def exercise(browser, site, mobile):
    label = 'Dutch mobile' if mobile else 'English desktop'
    data = setup(site, locale='nl_NL' if mobile else 'en_US')
    link = request_unsubscribe_link(site, data)
    token = urlsplit(link).fragment
    assert token and link == UNSUBSCRIBE + '#' + token
    modified = ('A' if token[0] != 'A' else 'B') + token[1:]
    events, unexpected = [], []

    def intercept(route):
        req = route.request
        if req.url != UNSUBSCRIBE or req.method not in ('GET', 'POST'):
            unexpected.append(req.resource_type)
            return route.abort()
        assert 'referer' not in req.headers
        fields = None
        if req.method == 'POST':
            fields = dict(parse_qsl(req.post_data, keep_blank_values=True))
            assert fields['token'] in (token, modified)
            if fields['step'] == 'preview':
                assert set(fields) == {'step', 'token'}
            else:
                assert fields['step'] == 'withdraw' and fields['scope'] in ('list', 'all') and fields['review']
                assert set(fields) == {'step', 'token', 'review', 'scope'}
        events.append(fields.get('scope', 'preview') if fields else 'open')
        reply = site.request('post', UNSUBSCRIBE, uid=0, post=fields, early=DUTCH if mobile else '')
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
            page.screenshot(path=str(Path(folder) / ('withdrawal-' + data['locale'] + '-' + state + '.png')),
                            full_page=True)

    def choices(page):
        expect(page.locator('section h2').first).to_have_text(data['title'])
        buttons = page.locator('#withdrawal button')
        expect(buttons).to_have_text(['Afmelden voor deze lijst', 'Afmelden voor alle nieuwsbrieven'] if mobile else
                                    ['Unsubscribe from this list', 'Unsubscribe from all newsletters'])
        expect(page.locator('main > .note')).to_contain_text('niet ongedaan' if mobile else 'cannot be undone')
        assert page.url == UNSUBSCRIBE

    with visit(False) as context:
        page = context.new_page()
        page.goto(UNSUBSCRIBE)
        field = page.get_by_label('Afmeldcode' if mobile else 'Unsubscribe code')
        expect(field).to_be_visible()
        assert events == ['open'] and not page.locator('[name=scope]').count()
        field.fill(token)
        press(page.get_by_role('button'))
        choices(page)
        check(events == ['open', 'preview'] and token not in page.locator('body').inner_text(),
              label + ' offers both choices after a manual code review without JavaScript')
        # A manual review can end here. No withdrawal has been requested.

    with visit(True) as context:
        for index, scope in enumerate(('list', 'list', 'all', 'all')):
            start = len(events)
            page = context.new_page()
            page.goto(link, wait_until='commit')
            choices(page)
            assert events[start:] == ['open', 'preview']
            if index == 0:
                links = page.locator('footer a').evaluate_all('links => links.map(a => a.href)')
                check(links and all(href.startswith(BASE + '/') and token not in href for href in links)
                      and token not in page.locator('body').inner_text() and not unexpected and fits(page),
                      label + ' removes the fragment and loads no third-party content or private contact links')
                snapshot(page, 'choices')
            press(page.locator('button[value=' + scope + ']'))
            expect(page.locator('h1')).to_have_text('Afgemeld' if mobile else 'Unsubscribed')
            expect(page.get_by_role('status')).to_contain_text({
                'list': 'deze lijst' if mobile else 'this list',
                'all': 'alle nieuwsbrieven' if mobile else 'all newsletters',
            }[scope])
            check(events[start:] == ['open', 'preview', scope] and fits(page) and token not in page.content()
                  and page.url == UNSUBSCRIBE and not page.locator('form').count() and not unexpected,
                  label + (' repeats ' if index % 2 else ' submits ') + scope + ' withdrawal after an explicit click')
            if index % 2 == 0:
                snapshot(page, scope)
            page.close()
        page = context.new_page()
        page.goto(UNSUBSCRIBE + '#' + modified, wait_until='commit')
        expect(page.get_by_role('alert')).to_be_visible()
        check(events[-2:] == ['open', 'preview'] and page.url == UNSUBSCRIBE
              and not page.locator('form').count() and page.locator('footer a').count()
              and all(value not in page.content() for value in (modified, data['title'], data['notice']))
              and not unexpected and fits(page), label + ' shows only generic guidance for an invalid link')
        snapshot(page, 'invalid')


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
