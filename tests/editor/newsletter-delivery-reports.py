"""Read real delivery results on a disposable WordPress site with a private mail recorder."""
from html import unescape
import os
from pathlib import Path
import re
from runpy import run_path
import sys
from urllib.parse import parse_qs, unquote_plus, urlsplit

from audience import Document, VERSION, run
from opt_in_site import OptInSite, trial
from rehearsal import args
from roundtrip import check, replace_existing

HERE = Path(__file__).parent
admin = run_path(str(HERE/'admin-tabs.py'))
faults = run_path(str(HERE/'newsletter-single-faults.py'))
single = faults['h']
REPORT = admin['ADMIN'] + 'yt-news-activity'
PANEL = 'yt-news-delivery-results'
LINK = REPORT + '#' + PANEL


def page(site, target=REPORT, uid=1, early=''):
    reply = site.request('admin', target, uid=uid, early=single['CORE']+admin['EARLY']+early, after=admin['SCREEN'])
    assert reply.status == 200 and not reply.location and not reply.stderr, (reply.status, reply.stderr)
    if target == REPORT:
        assert 'no-store' in str(reply.headers.get('cache-control', [])).lower()
    return reply.body


def section(body, state):
    sections = re.findall(r'<section\b[^>]*\bid="'+PANEL+r'"[^>]*>.*?</section>', body, re.S)
    assert len(sections) == 1, (state, len(sections))
    doc = Document(sections[0])
    assert doc.all('section')[0].get('data-state') == state
    assert not any(doc.all(k) for k in ('form','input','button','iframe','script'))
    return sections[0]


def private(html, data, form):
    text = unquote_plus(unescape(html))
    sensitive = single['approval']['private'](data) + [
        form[k] for k in ('request','binding','digest','_wpnonce')]
    assert all(secret not in text for secret in sensitive)
    assert all(key not in text for key in ('yt_news_unsubscribe', 'yt_news_confirm_subscription',
                                            'yt_news_send_single', 'yt_news_review_single'))


def cards(site, expected):
    html = section(page(site), 'ready' if expected else 'empty')
    articles = re.findall(r'<article\b[^>]*>.*?</article>', html, re.S)
    assert len(articles) == len(expected), (len(articles), len(expected))
    for article, (data, form, status) in zip(articles, expected):
        private(html, data, form)
        doc = Document(article)
        assert doc.all('article')[0]['data-delivery-status'] == status
        if status == 'invalid':
            assert not doc.all('a') and data['campaign'] not in article
        else:
            target, = [urlsplit(a['href']) for a in doc.all('a') if 'campaign=' in a.get('href','')]
            assert target.path == '/wp-admin/admin.php' and target.netloc == urlsplit(REPORT).netloc
            assert parse_qs(target.query, keep_blank_values=True) == {
                'page':['yt-news-campaigns'], 'campaign':[data['campaign']]}
    return html


def listing(site, data, expected):
    body = page(site, admin['ADMIN'] + 'yt-news-campaigns')
    matches = re.findall(r'<tr\b[^>]*\bid="yt-news-campaign-'+data['campaign']+r'"[^>]*>.*?</tr>', body, re.S)
    assert len(matches) == 1
    statuses = [t['data-delivery-status'] for _,t in Document(matches[0]).tags if 'data-delivery-status' in t]
    assert statuses == [expected], statuses


def snapshot(site):
    return (single['state'](site), single['usage'](site), single['worker']['events'](site),
            (site.work/'approval-trial.json').read_bytes())


def attempt(site, data, expected):
    send = single['review'](site, single['readiness'](site, data), data['first']['email'])
    early = faults['fail_write']('UPDATE') if expected == 'pending' else ''
    case = 'lost' if expected == 'uncertain' else 'normal'
    reply, calls = single['post'](site, send, early=early, case=case)
    assert single['redirected'](reply, data) and len(calls) == 1 and calls[0]['to'] == data['first']['email']
    assert single['record'](site, data)['status'] == expected
    return data, send, expected


def privileges(site):
    uid = run(site, r"""
        $id=wp_insert_user(['user_login'=>'reporter','user_pass'=>wp_generate_password(),'role'=>'subscriber']);
        if (is_wp_error($id)) throw new RuntimeException('fixture user');
        (new WP_User($id))->add_cap('yt_news_view_activity');
        echo json_encode($id);
    """)
    assert PANEL not in page(site, uid=uid)
    assert PANEL not in page(site, early=trial['HOLD'])
    assert PANEL not in page(site, early=trial['DENY'].replace('CAP', 'yt_news_operate_delivery'))
    check(PANEL not in page(site, REPORT+'&rehearsal=invalid'),
          'A reporting-only user, missing delivery permission, a restore hold and filtered rehearsal pages expose no real results')


def window(site, expected):
    """Unassociated fixture rows take their own places but cannot masquerade as the older mailing."""
    seed = args(single['PREFIX']) + r"""
        $ids = [];
        for ($i=0; $i<8; $i++) {
            $id=wp_generate_uuid4();
            if (!add_option($args[0].$id, 'PRIVATE_FIXTURE_'.$id, '', false)) throw new RuntimeException('fixture');
            $ids[]=$id;
        }
        echo json_encode($ids);
    """
    ids = run(site, seed)
    before = snapshot(site)
    section_html = section(page(site), 'ready')
    articles = re.findall(r'<article\b[^>]*>.*?</article>', section_html, re.S)
    states = [Document(article).all('article')[0]['data-delivery-status'] for article in articles]
    assert states == ['invalid'] * 9 + ['uncertain'], states
    assert all(k not in section_html for k in (*ids, 'PRIVATE_FIXTURE_', expected[2][0]['campaign']))
    listing(site, expected[2][0], 'accepted')
    check(snapshot(site) == before,
          'Only ten recent attempts are shown. Orphaned rows leak no identifiers and older copies keep their status')


def exercise(site, candidate, upgrade):
    data = single['setup'](site)
    if not upgrade:
        cards(site, [])
    original = attempt(site, data, 'accepted')
    before = snapshot(site)
    if upgrade:
        assert site.request(after=VERSION).body in ('0.1.0-alpha.107','0.1.0-alpha.108','0.1.0-alpha.109','0.1.0-alpha.110', '0.1.0-alpha.111', '0.1.0-alpha.112', '0.1.0-alpha.113', '0.1.0-alpha.114', '0.1.0-alpha.115', '0.1.0-alpha.116', '0.1.0-alpha.117')
        replace_existing(site, candidate)
    assert site.request(after=VERSION).body == '0.1.0-alpha.118'
    first = cards(site, [original])
    listing(site, data, 'accepted')
    receipt = Document(page(site, admin['ADMIN']+'yt-news-campaigns&campaign='+data['campaign']))
    assert any(a.get('id') == PANEL+'-link' and a.get('href') == LINK for a in receipt.all('a'))
    check(cards(site, [original]) == first and snapshot(site) == before,
          'Reports, saved mailings and the original receipt agree after reload without spending slots, changing data or handing off mail')
    privileges(site)
    expected = [original]
    for status in ('uncertain','pending'):
        site.now += 90
        new = faults['another'](site, data)
        row = attempt(site, new, status)
        expected.insert(0, row)
        before = snapshot(site)
        cards(site, expected)
        listing(site, new, status)
        check(snapshot(site) == before,
              'The latest '+status+' attempt appears first, without exposing a reader or repeating the handoff')
    assert run(site, args(single['PREFIX']+new['campaign'])+r"""
        echo json_encode($wpdb->query($wpdb->prepare(
            "UPDATE %i SET option_value=REPLACE(option_value,'pending','accepted') WHERE option_name=%s",
            $wpdb->options,$args[0]))===1);
    """)
    before = snapshot(site)
    cards(site, [(new, row[1], 'invalid'), *expected[1:]])
    listing(site, new, 'invalid')
    check(snapshot(site) == before, 'A damaged result cannot appear accepted, erase prior results or trigger a repair')
    single['denied'](site, row[1], 409)
    check(single['state'](site) == before[0], 'The damaged result still prevents a replay')
    window(site, expected)
    assert run(site, args(single['PREFIX'] + 'invalid') + r'''
        echo json_encode(add_option($args[0], 'PRIVATE_INVALID_KEY', '', false));
    ''')
    before = snapshot(site)
    report = section(page(site), 'unavailable')
    check('PRIVATE_INVALID_KEY' not in report and not Document(report).all('article') and snapshot(site) == before,
          'A malformed key shows an unavailable history without exposing private values or allowing an implicit repair')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) not in (2,3) or os.getenv('YT_NEWS_DISPOSABLE') != 'yes':
        raise SystemExit('YT_NEWS_DISPOSABLE=yes python3 tests/editor/newsletter-delivery-reports.py CANDIDATE.zip [PRIOR.zip]')
    with OptInSite(plugin=sys.argv[1]) as site:
        check(not Document(cards(site, [])).all('article'), 'A fresh site reports no real delivery attempts')
    with OptInSite(plugin=sys.argv[-1]) as site:
        exercise(site, sys.argv[1], len(sys.argv) == 3)
