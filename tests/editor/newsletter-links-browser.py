"""Follow the links in synthetic, locally rendered newsletter copies. No live mail or remote requests."""
import os
from pathlib import Path
from runpy import run_path
import sys
from urllib.parse import parse_qsl, urlsplit

from playwright.sync_api import expect, sync_playwright

from opt_in_site import OptInSite, UNSUBSCRIBE
from roundtrip import check

HERE=Path(__file__).resolve().parent
messages=run_path(str(HERE/'newsletter-messages.py'))
approval=messages['approval']
dutch=run_path(str(HERE/'withdrawal-browser.py'))['DUTCH']


def exercise(browser, site, mobile):
    label='Dutch mobile' if mobile else 'English desktop'
    approval['PROFILE']['lang']='nl' if mobile else 'en'
    data=approval['setup'](site)
    approval['initialize'](site,data)
    digest=messages['approve'](site,data)
    before=messages['state'](site)
    counts,copies=messages['collect'](site,data['campaign'],digest)
    assert counts['count']==1 and counts['permissions']==2
    message,=copies
    requests,unexpected=[],[]
    visible_tokens=messages['LINK'].findall(message['text'])
    assert len(visible_tokens)==len(set(visible_tokens))==2
    scopes=('list','all')

    def intercept(route):
        req=route.request
        if req.url!=UNSUBSCRIBE or req.method not in ('GET','POST'):
            unexpected.append(req.resource_type)
            return route.abort()
        assert 'referer' not in req.headers
        fields=None
        if req.method=='POST':
            fields=dict(parse_qsl(req.post_data,keep_blank_values=True))
            assert fields['token']==visible_tokens[index]
            if fields['step']=='preview':
                assert set(fields)=={'step','token'}
            else:
                assert fields['step']=='withdraw' and fields['review'] and fields['scope']==scopes[index]
                assert set(fields)=={'step','token','review','scope'}
        requests.append(fields.get('scope','preview') if fields else 'open')
        response=site.request('post',UNSUBSCRIBE,uid=0,post=fields,early=dutch if mobile else '')
        assert response.status==200 and not response.location
        headers={k:response.headers[k][-1].split(':',1)[1].strip() for k in (
            'content-type','cache-control','content-security-policy','referrer-policy',
            'x-frame-options','x-content-type-options','x-robots-tag')}
        assert 'no-store' in headers['cache-control'] and 'no-referrer' in headers['referrer-policy']
        assert all(value not in str(response.headers) for value in visible_tokens)
        assert data['first']['email'] not in response.body and data['first']['id'] not in response.body
        return route.fulfill(status=200,headers=headers,body=response.body)

    with browser.new_context(viewport={'width':390 if mobile else 1366,'height':844},
                             is_mobile=mobile,has_touch=mobile,service_workers='block') as context:
        context.route('**/*',intercept)
        # Leave the first review untouched. The other link is confirmed in each locale.
        order=(0,1) if mobile else (1,0)
        for index in order:
            scope=scopes[index]
            page=context.new_page()
            page.set_default_timeout(12000)
            page.set_content(message['html'])
            links=page.locator('a[href^="'+UNSUBSCRIBE+'#"]')
            expect(links).to_have_count(2)
            names=[name.strip() for name in links.all_inner_texts()]
            assert all(names) and len(set(names))==2
            link=links.nth(index)
            expect(link).to_be_visible()
            assert urlsplit(link.get_attribute('href')).fragment==visible_tokens[index]
            assert page.evaluate('() => document.documentElement.scrollWidth <= innerWidth')
            assert all(value not in page.locator('body').inner_text() for value in visible_tokens)
            start=len(requests)
            link.tap() if mobile else link.press('Enter')
            button=page.locator('#withdrawal button[name=scope][value='+scope+']')
            expect(button).to_be_visible()
            expect(page.locator('#withdrawal button')).to_have_count(1)
            if scope=='list':
                titles=page.locator('#withdrawal li')
                expect(titles).to_have_count(2)
                assert sorted(s.strip() for s in titles.all_inner_texts())==sorted(
                    data[key]['title'] for key in ('first','second'))
            assert all(value not in page.locator('body').inner_text() for value in visible_tokens)
            check(page.url==UNSUBSCRIBE and not unexpected and requests[start:]==['open','preview']
                  and messages['state'](site)==before,
                  label+' opens only the '+scope+' confirmation without changing any subscription')
            if index==order[-1]:
                button.tap() if mobile else button.press('Enter')
                expect(page.locator('h1')).to_have_text('Afgemeld' if mobile else 'Unsubscribed')
                snapshot=messages['withdrawal']['snapshot'](site,data['first'])
                changes=messages['withdrawal']['withdrawals'](snapshot)
                if scope=='list':
                    changed=(snapshot['status']!='suppressed'
                             and sorted(changes)==[('withdraw',i) for i in sorted(data['lists'])])
                else:
                    changed=snapshot['status']=='suppressed' and ('withdraw_all',0) in changes
                check(changed and page.url==UNSUBSCRIBE and not page.locator('form').count()
                      and requests[start:]==['open','preview',scope] and not unexpected
                      and messages['collect'](site,data['campaign'],digest)==[None,[]],
                      label+' confirms '+scope+' withdrawal and prevents the old approval from preparing further copies')
            page.close()


if __name__=='__main__':
    if not __debug__ or len(sys.argv)!=2 or os.getenv('YT_NEWS_DISPOSABLE')!='yes':
        raise SystemExit('Use a disposable site and supply the candidate ZIP')
    with sync_playwright() as pw:
        browser=pw.chromium.launch(executable_path=os.getenv('YT_NEWS_CHROMIUM','/usr/bin/chromium'))
        try:
            for mobile in (False,True):
                with OptInSite(plugin=sys.argv[1]) as site:
                    exercise(browser,site,mobile)
        finally:
            browser.close()
