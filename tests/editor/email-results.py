"""Check recent test results across an in-place upgrade using disposable mail recorders."""
import base64
from datetime import datetime, timezone
from html import unescape
from pathlib import Path
import re
from runpy import run_path
import secrets
import sys

from audience import Document, SERVICE, VERSION, run
from roundtrip import check, param, replace_existing
from worker import WorkerSite

HERE = Path(__file__).resolve().parent
trial = run_path(str(HERE / 'wordpress-trial.py'))
capture = run_path(str(HERE / 'delivery-wordpress.py'))
REPORT = '/wp-admin/admin.php?page=yt-news-activity'
SHOW = r'(new \YTNews\ActivityAdmin($wpdb,$s))->page();'
SECTION = 'yt-news-email-results'


def read(site, state='ready', early='', damaged=False):
    action = SHOW
    if damaged:
        # Keep the malformed receipt inside this request and always restore the original value.
        action = r"""
            if ($wpdb->query('START TRANSACTION') === false) throw new RuntimeException('fixture transaction');
            try {
                if ($wpdb->query("UPDATE $wpdb->options SET option_value=CONCAT('!',option_value)
                                  WHERE option_name='yt_news_test_receipts_v1'") !== 1)
                    throw new RuntimeException('fixture damage');
        """ + SHOW + " } finally { $wpdb->query('ROLLBACK'); }"
    reply = site.request('admin', REPORT, early=early, after=SERVICE + action)
    assert reply.status == 200
    if state == 'hidden':
        return 'id="' + SECTION + '"' not in reply.body
    sections = re.findall(r'<section\b[^>]*id="' + SECTION + r'"[^>]*>.*?</section>', reply.body, re.S)
    assert len(sections) == 1 and Document(sections[0]).all('section')[0]['data-state'] == state
    assert not Document(sections[0]).all('form')
    if state != 'ready':
        assert 'data-result=' not in sections[0]
        return []
    table = re.search(r'<details\b[^>]*id="yt-news-test-history"[^>]*>.*?<tbody\b[^>]*>(.*?)</tbody>', sections[0], re.S)
    assert table
    records = []
    for row in re.findall(r'<tr\b.*?</tr>', table.group(1), re.S):
        doc = Document(row)
        records.append((doc.all('tr')[0]['data-result'], doc.all('time')[0]['datetime']))
    return records, unescape(sections[0])


def timestamp(when):
    return datetime.fromtimestamp(when, timezone.utc).strftime('%Y-%m-%dT%H:%M:%SZ')


def exercise(site, candidate):
    check(site.request(after=VERSION).body == '0.1.0-alpha.90'
          and run(site, 'echo json_encode($f->initialize()===true && $s->initialize()===true);'),
          'Prepare the prior installation with no queue or test records')
    start = site.now = run(site, 'echo json_encode(time());')
    forms = trial['forms']
    first = forms(site)
    assert site.request('post', post=first[trial['PREVIEW']]).status == 200
    for case, result in [('normal', 'test_accepted'), ('lost', 'test_uncertain')]:
        signed = trial['review'](site, forms(site)[trial['FORM']] | trial['IDENTITY'])
        outcome, calls, _ = trial['post'](site, signed, case)
        check(outcome == result and len(calls) == 1 and trial['post'](site, signed)[:2] == (result, []),
              'Replaying a ' + case + ' handoff reuses one recorded result')
    failed = forms(site)[trial['LOCAL']] | dict(mailbox=capture['TO'])
    check(capture['submit'](site, failed, 'changed', 'test_failed')['captures'] == 0
          and capture['submit'](site, failed, 'normal', 'test_failed')['calls'] == 0,
          'A blocked capture remains failed when replayed')
    assert param(site.request('post', post=first[trial['LOCAL']]).location, 'delivery_result') == 'test_wordpress'
    prior = trial['state'](site)
    check(len(prior[1]) == 5 and len(prior[1][0]) == 3, 'Five reservations include one download without a result')
    replace_existing(site, candidate)
    check(site.request(after=VERSION).body == '0.1.0-alpha.113' and trial['state'](site) == prior,
          'Upgrade preserves the existing receipt window')
    tied = [(value, timestamp(start)) for value in ('local-wordpress', 'failed', 'uncertain', 'accepted')]
    entries, html = read(site)
    check(entries == tied, 'Equal timestamps display newest reservations first and omit the download')
    check('5 of 5 test slots' in html and '5 of 50' in html and 'Downloads and confirmation' in html,
          'All five slots count toward both limits, including one download')

    site.now += 60
    key = base64.b64encode(secrets.token_bytes(32)).decode()
    early = "define('YT_NEWS_SMTP_KEY','" + key + "');"
    login = dict(route='smtp', port='587', username=secrets.token_hex(8), password=secrets.token_hex(16))
    saved = site.request('post', early=early, post=forms(site, early)['yt-news-delivery'] | login)
    assert param(saved.location, 'delivery_result') == 'saved'
    smtp = site.request('post', early=early, post=forms(site, early)[trial['LOCAL']])
    assert param(smtp.location, 'delivery_result') == 'test_smtp'
    snapshot = trial['state'](site)
    newest = [('local-smtp', timestamp(site.now))]
    records, html = read(site)
    check(records == newest + tied, 'Changing the default preserves the method of earlier local checks')
    check('1 of 5 test slots' in html and '6 of 50' in html,
          'The minute limit rolls over at sixty seconds while hourly usage stays visible')
    check(re.findall(r'<dd>([0-9]+)</dd>', html) == ['1', '1', '1', '2'],
          'One accepted, one failed and one uncertain attempt are separate from two local checks')
    private = [key, login['username'], login['password'], capture['TO'], *trial['IDENTITY'].values(),
               'This week in the garden', *(row[i] for row in snapshot[1] for i in (0, 2))]
    check(all(value not in html for value in private), 'No addresses, sender, credentials, content or receipt identifiers')
    for cap in ('yt_news_test_transport', 'yt_news_setup_site', 'yt_news_manage_transport_secrets'):
        check(read(site, 'hidden', trial['DENY'].replace('CAP', cap)), 'No email results without ' + cap)
    check(read(site, 'hidden', trial['HOLD']), 'A restore hold hides the test results')
    check(read(site, 'unavailable', damaged=True) == [] and read(site)[0] == records,
          'Damaged evidence yields no partial results and rolling back restores the report')
    site.now = start + 3599
    check(read(site)[0] == records, 'A result remains visible one second before expiry')
    site.now += 1
    check(read(site)[0] == newest, 'Results age out exactly at the one-hour boundary')
    site.now += 60
    check(read(site, 'empty') == [], 'The window is empty when its last result expires')
    check(trial['state'](site) == snapshot and (site.work / 'trial.json').read_text() == '[]',
          'Refreshing and aging the report never rewrites receipts, changes settings or repeats mail')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) != 3:
        raise SystemExit('python3 tests/editor/email-results.py CANDIDATE.zip ALPHA89.zip')
    with WorkerSite(plugin=sys.argv[2]) as fixture:
        exercise(fixture, sys.argv[1])
