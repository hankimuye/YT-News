"""Read-only delivery checks against isolated WordPress, with no mail or network."""
import os
from pathlib import Path
from runpy import run_path
import sys
from urllib.parse import unquote_plus, urlencode, urlsplit

from audience import Document, SERVICE, URL, run
from opt_in_site import OptInSite, trial
from rehearsal import args
from roundtrip import check, param

worker = run_path(str(Path(__file__).with_name('newsletter-worker.py')))
rate, approval, CORE = worker['rate'], worker['approval'], worker['CORE']
queue = rate['simulation']['queue']
state, call = queue['messages']['state'], queue['call']
FORM = 'yt-news-check-delivery-readiness'
PANEL = 'yt-news-delivery-readiness'
ROWS = {'approval', 'audience', 'delivery', 'messages', 'queue', 'automatic', 'limits'}
OPERATE = 'yt_news_operate_delivery'


def screen(site, data, url=None, early=''):
    target = (url or URL+'&campaign='+data['campaign']).split('#')[0]
    reply = site.request('admin', target, early=CORE+early,
                         after=SERVICE+r'(new \YTNews\CampaignAdmin($c))->screen();')
    assert reply.status == 200 and not reply.location and not reply.stderr
    assert (site.work/'approval-trial.json').read_text() == '[]'
    rendered = unquote_plus(reply.body+str(reply.headers))
    assert all(value not in rendered for value in (*approval['private'](data), 'action=yt_news_unsubscribe'))
    return Document(reply.body)


def result(doc, expected=None, **entries):
    panels = [t for _, t in doc.tags if t.get('id') == PANEL]
    assert len(panels) <= 1
    rows = [t for _, t in doc.tags if 'data-check' in t and 'data-result' in t]
    if expected is None:
        return not rows and not any(t.get('data-readiness') in ('attention', 'passed') for t in panels)
    assert len(panels) == 1 and panels[0].get('data-readiness') == expected, (expected, panels)
    checks = {t['data-check']: t['data-result'] for t in rows}
    assert len(rows) == len(ROWS) and set(checks) == ROWS, checks
    assert all(code == 'pass' for code in checks.values()) == (expected == 'passed'), checks
    assert entries.items() <= checks.items(), checks
    return True


def request(site, data, fields):
    reply = worker['post'](site, fields)
    assert reply.status == 303 and urlsplit(reply.location).fragment == PANEL
    assert param(reply.location, 'campaign') == data['campaign'] and param(reply.location, 'readiness_check')
    assert all(item not in unquote_plus(reply.location) for item in (*approval['private'](data), data['digest']))
    return reply.location


def permissions(site, data, fields):
    initial = state(site)
    assert fields['action'] == FORM.replace('-', '_')
    assert fields['campaign'] == data['campaign'] and fields['digest'] == data['digest']
    assert site.request('post', '/wp-admin/admin-post.php?'+urlencode(fields), early=CORE).status == 403
    assert worker['post'](site, fields, uid=0).status in (400, 403)
    for field, changed in {'_wpnonce':'', 'campaign':data['placeholder'], 'digest':'0'*64,
                           'newer':data['placeholder'], 'older':['bad']}.items():
        assert worker['post'](site, fields | {field:changed}).status == 403, field
    for capability in (*approval['CAPS'], OPERATE):
        denied = trial['DENY'].replace('CAP', capability)
        assert worker['post'](site, fields, CORE+denied).status == 403, capability
    assert worker['post'](site, fields, CORE+trial['HOLD']).status == 403
    check(state(site) == initial,
          'Readiness requires a signed POST, the correct mailing and cursor, all review rights and operation permission')

    # Render a correctly scoped request for a digest that is no longer the stored decision.
    stale = fields | {'digest':'0'*64}
    stale['_wpnonce'] = run(site, args(stale['action'], stale['campaign'], stale['digest']) + r"""
        echo json_encode(wp_create_nonce(\YTNews\CampaignAdmin::scope(implode('|',$args),[])));
    """)
    check(worker['post'](site, stale).status == 409 and state(site) == initial,
          'Even a valid form nonce cannot substitute another approval digest')

    paged = screen(site, data, URL+'&'+urlencode({'campaign':data['campaign'], 'older':data['placeholder']}))
    signed = paged.forms[FORM]
    assert signed['older'] == data['placeholder']
    location = request(site, data, signed)
    check(param(location, 'older') == data['placeholder'] and result(screen(site, data, location), 'attention')
          and state(site) == initial, 'A valid request retains the saved mailing list position without initializing a queue')


def exercise(site):
    data = approval['setup'](site)
    queue['approve'](site, data)
    site.now = run(site, 'echo json_encode(time());') + 600
    initial = state(site)
    plain = screen(site, data)
    check(FORM in plain.forms and result(plain) and state(site) == initial,
          'Opening an approval offers the check without running it or changing any records')
    fields = plain.forms[FORM]
    permissions(site, data, fields)
    url = request(site, data, fields)
    check(result(screen(site, data, url), 'attention', queue='missing') and state(site) == initial,
          'An unprepared queue needs attention and the check creates no storage, event or attempt')
    denied = screen(site, data, url, trial['DENY'].replace('CAP', OPERATE))
    assert FORM not in denied.forms and result(denied)
    key = param(url, 'readiness_check')
    assert result(screen(site, data, url.replace(key, 'invalid')))
    assert result(screen(site, data, url.replace('#', '&newer='+data['placeholder']+'#')))
    site.now -= 1
    assert result(screen(site, data, url))
    site.now += 602
    check(result(screen(site, data, url)) and state(site) == initial,
          'Lost permission, a modified link or cursor, a future link and a link over ten minutes old hide the report')

    assert call(site, data, 'initialize') and call(site, data, 'prepare')
    before = state(site)
    url = request(site, data, fields)
    check(result(screen(site, data, url), 'attention', queue='waiting') and state(site) == before,
          'A held reader needs simulation and checking never advances the queue')
    token = worker['start'](site, data)
    before = state(site)
    check(result(screen(site, data, url), 'attention', automatic='running') and state(site) == before,
          'Refreshing during an automatic run leaves the active schedule and allowance untouched')
    site.now += 60
    worker['tick'](site, token)
    assert call(site, data, 'status')['simulated'] == 1 and not worker['events'](site)
    before = state(site)
    check(result(screen(site, data, url), 'passed') and state(site) == before,
          'One completed reader with two list permissions passes all seven local checks without further attempts')

    foreign = r"""
        add_filter('admin_url',static fn($url)=>str_contains($url,'action=yt_news_unsubscribe')
            ? 'https://other.example.org/wp-admin/admin-post.php?action=yt_news_unsubscribe' : $url);
    """
    assert result(screen(site, data, url, foreign), 'attention', messages='failed')
    assert result(screen(site, data, url, trial['HOOKS'][0]), 'attention', delivery='route')
    no_contact = "add_filter('pre_option_yt_news_contact_page',static fn()=>0);"
    check(result(screen(site, data, url, no_contact), 'attention', delivery='contact') and state(site) == before,
          'A changed unsubscribe endpoint, mail setup or contact page invalidates a previously passing report')

    # Distort the result of a read, leaving the actual queue and allowance intact.
    damaged = r"""
        add_filter('query',static function($sql) {
            if (str_starts_with($sql,'SELECT campaign_id,ordinal,state,scope_mask,checked_at,seal')
                && str_contains($sql,'yt_news_newsletter_queue')) {
                return str_replace('checked_at,seal','checked_at,REPEAT(0,64) AS seal',$sql);
            }
            return $sql;
        });
    """
    assert result(screen(site, data, url, damaged), 'attention', queue='unavailable')
    invalid_limit = "define('YT_NEWS_ATTEMPTS_PER_MINUTE',0);"
    check(result(screen(site, data, url, invalid_limit), 'attention', limits='unavailable') and state(site) == before,
          'An unverifiable queue or invalid site limit cannot show a passing report')

    site.now += 60
    rate['seed_window'](site, 20)
    before = state(site)
    assert result(screen(site, data, url), 'attention', limits='wait')
    site.now += 60
    check(result(screen(site, data, url), 'passed') and state(site) == before,
          'The report recalculates a full minute allowance at the boundary without reserving a slot')

    approval['fixture']['unsubscribe'](site, data['tokens'][0], 'all')
    before = state(site)
    stale = screen(site, data, url)
    assert FORM in stale.forms and result(stale, 'attention', audience='changed')
    check(result(screen(site, data, request(site, data, stale.forms[FORM])), 'attention', audience='changed')
          and state(site) == before,
          'A withdrawal after simulation blocks both the existing result link and a fresh check without rewriting history')


def interrupted(site):
    data = approval['setup'](site)
    rate['simulation']['prepare'](site, data)
    site.now = run(site, 'echo json_encode(time());') + 600
    url = request(site, data, screen(site, data).forms[FORM])
    ok, pending, _ = worker['batch'](site, data, call(site, data, 'status'), before=rate['interrupt'](2))
    assert not ok and pending['uncertain'] == 1
    before = state(site)
    check(result(screen(site, data, url), 'attention', queue='uncertain') and state(site) == before,
          'A missing attempt result needs recovery and the report leaves it unresolved')
    assert rate['close'](site, data, pending)['closed'] == 1
    before = state(site)
    check(result(screen(site, data, url), 'attention', queue='closed') and state(site) == before,
          'Closing without retry cannot turn an incomplete simulation into a pass')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) != 2 or os.getenv('YT_NEWS_DISPOSABLE') != 'yes':
        raise SystemExit('YT_NEWS_DISPOSABLE=yes python3 tests/editor/newsletter-readiness.py CANDIDATE.zip')
    for test in (exercise, interrupted):
        with OptInSite(plugin=sys.argv[1]) as site:
            test(site)
