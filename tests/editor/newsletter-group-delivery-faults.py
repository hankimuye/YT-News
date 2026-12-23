"""Interrupt confirmed small deliveries on disposable WordPress. All calls go to private recorders."""
from concurrent.futures import ThreadPoolExecutor
import json
import os
from pathlib import Path
from runpy import run_path
import sys
import time
from urllib.parse import unquote_plus

from audience import Document, run
from opt_in_site import OptInSite, trial
from rehearsal import args
from roundtrip import check

faults = run_path(str(Path(__file__).with_name('newsletter-single-faults.py')))
single = faults['h']
ready, worker = single['ready'], single['worker']
state, post, usage, denied = (single[k] for k in ('state', 'post', 'usage', 'denied'))
PREPARE, SEND, RESUME = 'yt-news-prepare-group-delivery', 'yt-news-send-group', 'yt-news-review-group-remainder'
ORDER = ('fresh', 'first')


def record(site, data):
    """Read the committed record, including any intent pending after process death."""
    stored = run(site, args(single['PREFIX'] + data['campaign']) + r"""
        $row=$wpdb->get_row($wpdb->prepare('SELECT option_value,autoload FROM %i WHERE option_name=%s',
            $wpdb->options,$args[0]),ARRAY_N);
        if ($wpdb->last_error!=='') throw new RuntimeException('record read');
        echo json_encode($row,JSON_THROW_ON_ERROR);
    """)
    if not stored:
        return None
    raw, autoload = stored
    assert autoload == 'no' and raw[64] == '.' and '@' not in raw
    assert all(s not in raw for s in (*single['approval']['private'](data), *data['profile'].values(), 'unsubscribe'))
    row = json.loads(raw[65:])
    ranks = sorted(data[k]['id'] for k in ORDER)
    assert row['status'] == 'group' and row['positions'] == [1+ranks.index(data[k]['id']) for k in ORDER]
    assert row['actor'] == 1
    return row


def confirm(site, data, start=None):
    if start is None:
        start = ready['screen'](site, data).forms[PREPARE]
        assert 'ack' not in start
        start['emails'] = '\n'.join(data[k]['email'] for k in ORDER)
    reply, calls = post(site, start)
    assert reply.status == 200 and not reply.location and not calls, reply.status
    page = Document(reply.body)
    assert set(page.forms) == {SEND}
    send = page.forms[SEND]
    assert send['ack'] == 'yes' and send['action'] == 'yt_news_send_group'
    assert 'emails' not in send and '@' not in unquote_plus(str(send))
    assert all(address not in str(reply.headers) for address in single['approval']['private'](data))
    ack, = [el for el in page.all('input') if el.get('name') == 'ack']
    assert ack['type'] == 'checkbox' and 'required' in ack and 'checked' not in ack
    return send


def history(site, data, send, outcomes, *, resume=False):
    row = record(site, data)
    assert row['results'] == outcomes, row['results']
    before = state(site)
    denied(site, send, 409)
    doc = ready['screen'](site, data)
    assert single['status'](doc, 'group') and PREPARE not in doc.forms and SEND not in doc.forms
    assert [a['data-recipient-status'] for _, a in doc.tags if 'data-recipient-status' in a] == outcomes
    assert (RESUME in doc.forms) == resume
    assert record(site, data) == row and not worker['events'](site) and state(site) == before
    return doc.forms.get(RESUME)


def guards(site, data):
    send = confirm(site, data)
    before = state(site)
    denied(site, {k:v for k,v in send.items() if k != 'ack'})
    for key, value in (('ack', 'no'), ('ack', ['yes']), ('emails',data['first']['email']),
                       ('_wpnonce',''), ('digest','f'*64), ('action','yt_news_send_single')):
        denied(site, send | {key:value})
    for cap in (*single['approval']['CAPS'], ready['OPERATE'], 'yt_news_test_transport', 'yt_news_setup_site'):
        denied(site, send, early=trial['DENY'].replace('CAP', cap))
    denied(site, send, early=trial['HOLD'])
    denied(site, send, 409, early=trial['HOOKS'][0])
    denied(site, send, 409, early="add_filter('pre_option_yt_news_contact_page',static fn()=>0);")
    # Model an approval changed between review and submission, without changing the stored fixture.
    changed = r"""
        add_filter('query',static function($sql) {
            if (str_starts_with($sql,'SELECT campaign_id,snapshot_id,request_id,actor_id,approved_at,digest,')
                && str_contains($sql,'yt_news_newsletter_approvals')) {
                touch(H_ROOT.'/tmp/changed-approval');
                return str_replace('approved_at,digest,','approved_at,REPEAT(0,64) AS digest,',$sql);
            }
            return $sql;
        });
    """
    denied(site, send, 409, early=changed)
    assert (site.work/'tmp'/'changed-approval').is_file()
    site.now += 601
    denied(site, send, 409)
    site.now -= 601
    check(state(site) == before and record(site,data) is None,
          'Changed confirmation fields, missing permission, restore hold, expired review or changed settings block both readers')
    denied(site, send, 409, early=faults['fail_write']('INSERT INTO'))
    check(state(site) == before and record(site,data) is None,
          'A failed first intent rolls back the shared reservation and calls no transport')
    used = usage(site)['hour']
    other = single['review'](site, single['readiness'](site, data), data['first']['email'])
    reply, calls = post(site, other)
    assert single['redirected'](reply,data) and len(calls) == 1
    single['inspect'](calls[0],data,'first')
    row = single['record'](site,data)
    denied(site, send, 409)
    check(row['status'] == 'accepted' and row == single['record'](site,data) and usage(site)['hour'] == used+1,
          'A single delivery consumes the same mailing and blocks an earlier group confirmation')


def concurrent(site, data):
    """Pause inside the first mail() recorder and force a failed result write on release."""
    send = confirm(site, data)
    another = confirm(site, data)
    solo = single['review'](site, single['readiness'](site,data), data['first']['email'])
    used = usage(site)['hour']
    waiting = site.work/'waiting.json'
    fixture = "define('TRIAL_CASE','overlap');" + single['CORE'].replace('8_000_000_000','35_000_000_000')
    with ThreadPoolExecutor(1) as pool:
        active = pool.submit(site.request, 'post', post=send, early=fixture + faults['fail_write']('UPDATE'))
        try:
            deadline = time.monotonic()+25
            while not waiting.exists() and not active.done() and time.monotonic() < deadline:
                time.sleep(.02)
            if active.done():
                active.result()
            assert waiting.exists()
            prior = record(site,data)
            assert prior['results'] == ['pending','waiting']
            denied(site, another, (403,409))
            denied(site, solo, (403,409))
            check(not active.done() and prior == record(site,data) and usage(site)['hour'] == used+1,
                  'A pending group intent excludes both a competing group and an independent single submission')
        finally:
            (site.work/'resume').touch()
            reply = active.result()
    assert single['redirected'](reply,data)
    capture, = json.loads(waiting.read_text())
    single['inspect'](capture,data,ORDER[0])
    history(site,data,send,['pending','waiting'])
    check(prior == record(site,data) and usage(site)['hour'] == used+1,
          'A failed result write leaves the first intent unresolved and the second reader uncharged')


def stopped(site, data):
    send = confirm(site, data)
    used = usage(site)['hour']
    reply, calls = post(site, send, early=faults['AFTER_INTENT'])
    assert single['redirected'](reply, data) and not calls
    history(site, data, send, ['stopped', 'waiting'])
    check(usage(site)['hour'] == used+1,
          'Changed simulation evidence during the last consent check stops before any handoff or second charge')


def uncertain(site, data):
    send = confirm(site,data)
    used = usage(site)['hour']
    reply, calls = post(site,send,case='lost')
    assert single['redirected'](reply,data) and len(calls) == 1
    single['inspect'](calls[0],data,ORDER[0])
    history(site,data,send,['uncertain','waiting'])
    check(usage(site)['hour'] == used+1, 'A lost transport reply stops the group without retrying or advancing')


def interrupted(site, data):
    send = confirm(site,data)
    used = usage(site)['hour']
    stop = r"""
        add_filter('query',static function($sql) {
            if (str_starts_with($sql,'UPDATE ') && str_contains($sql,"'yt_news_single_v1_")
                && count(json_decode(file_get_contents(H_ROOT.'/approval-trial.json'),true,8,JSON_THROW_ON_ERROR))===2) {
                exit('second-result-interrupted');
            }
            return $sql;
        });
    """
    reply, calls = post(site,send,early=stop)
    assert reply.body == 'second-result-interrupted' and len(calls) == 2
    for call, name in zip(calls, ORDER):
        single['inspect'](call,data,name)
    history(site,data,send,['accepted','pending'])
    check(usage(site)['hour'] == used+2,
          'A PHP exit during the second result keeps the first acceptance and both durable charges')
    assert run(site,args(single['PREFIX']+data['campaign']) + r"""
        echo json_encode($wpdb->query($wpdb->prepare(
            "UPDATE %i SET option_value=REPLACE(option_value,'pending','accepted') WHERE option_name=%s",
            $wpdb->options,$args[0]))===1);
    """)
    before = state(site)
    denied(site, send, 409)
    doc = ready['screen'](site,data)
    check(single['status'](doc,'invalid') and RESUME not in doc.forms and PREPARE not in doc.forms
          and state(site) == before, 'Changing one result without its seal cannot open either delivery path')


def limited(site, data):
    send = confirm(site,data)
    worker['rate']['seed_window'](site,19-usage(site)['minute'])
    used = usage(site)['hour']
    reply, calls = post(site, send)
    assert single['redirected'](reply,data) and len(calls) == 1
    single['inspect'](calls[0],data,ORDER[0])
    first = record(site,data)
    history(site,data,send,['accepted', 'waiting'])
    check(first['results'] == ['accepted','waiting'] and usage(site) == dict(minute=20,hour=used+1,wait=60),
          'Only the first handoff proceeds when a site has one remaining slot')
    site.now += 59
    cooldown = ready['screen'](site, data)
    assert RESUME not in cooldown.forms and 'Refresh availability' in ''.join(cooldown.text)
    assert usage(site)['wait'] == 1
    site.now += 1
    start = history(site,data,send,['accepted','waiting'],resume=True)
    assert start['action'] == 'yt_news_review_group_remainder'
    remainder = confirm(site,data,start)
    assert remainder['_wpnonce'] != send['_wpnonce']
    denied(site, {k:v for k,v in remainder.items() if k!='ack'})
    denied(site,remainder,early=trial['HOLD'])
    check(record(site,data) == first and usage(site)['hour'] == used+1,
          'Continuing requires a new private review and explicit confirmation even when slots reopen')
    reply, calls = post(site,remainder)
    assert single['redirected'](reply,data) and len(calls) == 1
    single['inspect'](calls[0],data,ORDER[1])
    history(site,data,remainder,['accepted','accepted'])
    denied(site, send, 409)
    for stale in (start, cooldown.forms['yt-news-group-results']):
        reply, calls = post(site, stale)
        assert reply.status == 409 and not calls and '@' not in reply.body
        assert all(value not in reply.body for value in single['approval']['private'](data))
    check(usage(site)['hour'] == used+2 and record(site,data)['started'] == first['started'],
          'Only the untouched reader is handed off on continuation and stale forms cannot restart the group')


def changed_consent(site, data):
    send = confirm(site,data)
    another = faults['another'](site,data)
    other = confirm(site,another)
    used = usage(site)['hour']
    # Model a concurrent membership withdrawal during the first recorded handoff.
    before = "        if (TRIAL_CASE === 'lost')"
    withdraw = args(data['first']['id'], data['first']['list']) + r"""
        global $wpdb;
        if (count($calls)===1 && $wpdb->update($wpdb->prefix.'yt_news_memberships',
            ['status'=>'removed'],['subscriber_id'=>$args[0],'list_id'=>$args[1]])!==1) {
            throw new RuntimeException('fixture withdrawal');
        }
    """
    assert single['CORE'].count(before) == 1
    reply = site.request('post', post=send, early=single['CORE'].replace(before, withdraw+before))
    calls = json.loads((site.work/'approval-trial.json').read_text())
    assert single['redirected'](reply,data) and len(calls) == 1
    single['inspect'](calls[0],data,ORDER[0])
    denied(site, send, 409)
    doc = ready['screen'](site, data)
    check(record(site,data)['results'] == ['accepted','waiting'] and usage(site)['hour'] == used+1
          and RESUME not in doc.forms and 'yt-news-group-results' not in doc.forms,
          'Losing a permission during the first handoff stops the second before its reservation')
    previous = state(site)
    denied(site,other,409)
    check(record(site,another) is None and state(site) == previous,
          'A changed permission invalidates a separate group reviewed before the withdrawal')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) != 2 or os.getenv('YT_NEWS_DISPOSABLE') != 'yes':
        raise SystemExit('YT_NEWS_DISPOSABLE=yes python3 tests/editor/newsletter-group-delivery-faults.py CANDIDATE.zip')
    with OptInSite(plugin=sys.argv[1]) as site:
        source = single['setup'](site)
        guards(site,source)
        for scenario in (concurrent, stopped, uncertain, interrupted, limited, changed_consent):
            site.now += 60
            scenario(site, faults['another'](site, source))
