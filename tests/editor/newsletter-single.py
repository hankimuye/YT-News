"""Exercise the one-reader admin workflow in disposable WordPress. Native mail and sockets stay disabled."""
import json
import os
from pathlib import Path
import re
from runpy import run_path
import sys
from urllib.parse import unquote_plus, urlencode, urlsplit

from audience import Document, URL, run
from opt_in_site import OptInSite, trial
from rehearsal import args
from roundtrip import check, param

ready = run_path(str(Path(__file__).with_name('newsletter-readiness.py')))
approval, worker, CORE = ready['approval'], ready['worker'], ready['CORE']
messages, state = ready['queue']['messages'], ready['state']
usage = worker['usage']
REVIEW, SEND = 'yt-news-review-single', 'yt-news-send-single'
SCHEDULE = 'yt-news-schedule-dispatch'
PANEL = 'yt-news-single-delivery'
CAPS = (*approval['CAPS'], ready['OPERATE'], 'yt_news_test_transport', 'yt_news_setup_site', 'manage_options')
PREFIX = 'yt_news_single_v1_'


def prepare(site, count):
    """One subscriber belongs to both lists. The other belongs only to the second list."""
    assert count in (1, 2)
    data = approval['setup'](site)
    if count == 2:
        data['tokens'].append(approval['fixture']['confirm'](site, data['fresh']))
        data['selection'] = approval['save'](site, data['campaign'], data['lists'], expected=count)
    ready['rate']['simulation']['prepare'](site, data)
    site.now = run(site, 'echo json_encode(time());') + 600
    return data


def finish(site, data, count):
    before = ready['call'](site, data, 'status')
    assert before['held'] == count
    ok, done, _ = worker['batch'](site, data, before)
    assert ok and done['simulated'] == count and not done['held']


def setup(site, count=2):
    data = prepare(site, count)
    finish(site, data, count)
    return data


def status(doc, expected):
    panel, = [a for _, a in doc.tags if a.get('id') == PANEL]
    assert panel.get('data-single-status') == expected, panel
    return (REVIEW in doc.forms) == (expected == 'available') and SEND not in doc.forms


def readiness(site, data, cursor=None):
    target = URL+'&'+urlencode({'campaign':data['campaign'], **(cursor or {})})
    plain = ready['screen'](site, data, target)
    assert REVIEW not in plain.forms and SEND not in plain.forms
    url = ready['request'](site, data, plain.forms[ready['FORM']])
    doc = ready['screen'](site, data, url)
    assert ready['result'](doc, 'passed') and status(doc, 'available')
    fields = doc.forms[REVIEW]
    assert fields.pop('email') == '' and fields['action'] == 'yt_news_review_single'
    assert fields['campaign'] == data['campaign'] and fields['digest'] == data['digest'] and fields['_wpnonce']
    assert (cursor or {}).items() <= fields.items()
    return fields


def post(site, fields, early='', uid=1, case='normal'):
    mode = '' if case == 'normal' else f"define('TRIAL_CASE','{case}');"
    reply = site.request('post', post=fields, early=mode+CORE+early, uid=uid)
    calls = json.loads((site.work/'approval-trial.json').read_text())
    return reply, calls


def review_forms(doc, foreground, *, schedule, confirmation=True):
    """Each send path must separately confirm the same private, server-bound review."""
    expected = [foreground, SCHEDULE] if schedule else [foreground]
    assert list(doc.forms) == expected and len(doc.all('form')) == len(expected)
    for form in doc.all('form'):
        assert form['method'].lower() == 'post' and urlsplit(form['action']).path == '/wp-admin/admin-post.php'
    boxes = [a for a in doc.all('input') if a.get('name') == 'ack']
    assert len(boxes) == (len(expected) if confirmation else 0)
    for box in boxes:
        assert box['type'] == 'checkbox' and 'required' in box and 'checked' not in box and box['value'] == 'yes'
    send = doc.forms[foreground]
    if schedule:
        queued = doc.forms[SCHEDULE]
        assert queued['action'] == 'yt_news_schedule_dispatch' and queued['zone']
        assert queued['_wpnonce'] and queued['_wpnonce'] != send['_wpnonce']
        assert set(queued) == set(send) | {'zone', 'when', 'local'}
        assert all(send[k] == queued[k] for k in set(send) - {'action', '_wpnonce'})
        assert queued['ack'] == 'yes' and queued['when'] == queued['local'] == ''
        when, = doc.all('select')
        assert when['name'] == 'when' and 'required' in when
        assert [option['value'] for option in doc.all('option')] == ['', 'now', 'later']
        local, = [a for a in doc.all('input') if a.get('name') == 'local']
        assert local['type'] == 'datetime-local' and local['step'] == '60'
    return send


def review(site, fields, email, *, expected=(), data=None, schedule=True):
    reply, calls = post(site, fields | {'email':email})
    assert reply.status == 200 and not reply.location and not calls and not reply.stderr
    cache = str(reply.headers.get('cache-control', [])).lower()
    assert 'no-store' in cache and 'private' in cache and 'no-referrer' in str(reply.headers.get('referrer-policy'))
    doc = Document(reply.body)
    address = email.split('@')[0]+'@'+email.split('@')[1].lower()
    assert all(value in ''.join(doc.text) for value in (address, *expected))
    assert address not in unquote_plus(str(reply.headers))
    assert all(address not in unquote_plus(v) for _, a in doc.tags for v in a.values() if v)
    assert 'action=yt_news_unsubscribe' not in reply.body
    assert "default-src 'none'" in str(reply.headers.get('content-security-policy'))
    assert not any(doc.all(tag) for tag in ('script','link','iframe','img'))
    back, = doc.all('a')
    assert param(back['href'], 'campaign') == fields['campaign'] and 'readiness_check' not in back['href']
    if data:
        assert all(v not in reply.body for v in approval['private'](data) if v != address)
        assert REVIEW not in ready['screen'](site, data, back['href']).forms
    send = review_forms(doc, SEND, schedule=schedule)
    assert set(send) == set(fields) | {'request','issued','binding','ack'}
    assert send['action'] == 'yt_news_send_single' and send['_wpnonce'] != fields['_wpnonce']
    assert all(send[k] == fields[k] for k in set(fields)-{'action','_wpnonce'})
    assert all(send.values()) and int(send['issued']) == site.now
    return send


def record(site, data, *, size=2):
    stored = run(site, args(PREFIX+data['campaign']) + r"""
        $row=$wpdb->get_row($wpdb->prepare('SELECT option_value,autoload FROM %i WHERE option_name=%s',
            $wpdb->options,$args[0]),ARRAY_N);
        if ($wpdb->last_error!=='') throw new RuntimeException('record read');
        echo json_encode($row,JSON_THROW_ON_ERROR);
    """)
    if stored is None:
        return None
    raw, autoload = stored
    assert autoload == 'no' and re.fullmatch('[0-9a-f]{64}', raw[:64]) and raw[64] == '.'
    assert all(value not in raw for value in (*approval['private'](data), *data['profile'].values(), 'unsubscribe'))
    row = json.loads(raw[65:])
    assert set(row) == {'request','position','actor','started','status','finished'}
    assert 1 <= row['position'] <= size and row['actor'] == 1
    return row


def denied(site, fields, code=403, **params):
    reply, calls = post(site, fields, **params)
    assert not calls and not reply.location and reply.status in (code if isinstance(code, tuple) else (code,)), reply.status
    assert all(v not in unquote_plus(reply.body + str(reply.headers))
               for v in ('@example.', fields['digest'], fields.get('request', 'yt_news_unsubscribe')))


def authorized_only(site, data, fields):
    assert site.request('post', '/wp-admin/admin-post.php?'+urlencode(fields), early=CORE).status == 403
    denied(site, fields, (400,403), uid=0)
    denied(site, fields, early=trial['HOLD'])
    for cap in CAPS:
        denied(site, fields, early=trial['DENY'].replace('CAP', cap))
    for key, value in (('_wpnonce',''), ('campaign',data['placeholder']), ('digest','0'*64),
                       ('newer',data['placeholder']), ('extra','1')):
        denied(site, fields | {key:value})


def redirected(reply, data):
    assert reply.status == 303 and urlsplit(reply.location).fragment == PANEL
    assert param(reply.location, 'campaign') == data['campaign']
    assert all(v not in unquote_plus(reply.location) for v in (*approval['private'](data), data['digest']))
    return True


def inspect(call, data, chosen):
    wire = ('To: '+call['to']+'\r\nSubject: '+call['subject']+'\r\n'+call['headers']+call['body']).encode()
    msg = trial['BytesParser'](policy=trial['policy'].default.clone(raise_on_defect=True)).parsebytes(wire)
    assert msg.get_all('To') == [data[chosen]['email']]
    assert all(k not in msg for k in ('Cc','Bcc','Resent-To','X-YT-News-Test'))
    assert len(msg.get_all('From')) == len(msg.get_all('Reply-To')) == len(msg.get_all('Subject')) == 1
    sender, = msg['From'].addresses
    reply, = msg['Reply-To'].addresses
    parts = list(msg.iter_parts())
    assert msg.get_content_type() == 'multipart/alternative'
    assert [p.get_content_type() for p in parts] == ['text/plain','text/html']
    assert all(p.get_content_charset() == 'utf-8' and not p.is_attachment() for p in parts)
    message = {'sender':sender.display_name, 'from':sender.addr_spec, 'reply':reply.addr_spec,
               'subject':str(msg['Subject']), 'text':parts[0].get_content(), 'html':parts[1].get_content()}
    origins = data['lists'] if chosen == 'first' else [data[chosen]['list']]
    if 'copy' in data:
        def normalize(body):
            return messages['LINK'].sub('<private link>', body.replace('\r\n','\n').strip())
        assert all(normalize(message[k]) == normalize(data['copy'][k]) for k in ('html','text'))
    return messages['links'](message, data, origins)


def guards(site, data, review_fields, send, alternate):
    for fields in (review_fields, send):
        authorized_only(site, data, fields)
    denied(site, {k:v for k,v in send.items() if k != 'ack'})
    for key, value in (('ack','no'), ('ack',['yes']), ('request',alternate['request']), ('issued',str(site.now+1)),
                       ('binding',alternate['binding']), ('email',review_fields['email'])):
        denied(site, send | {key:value})
    # Exercise the service's own binding check after WordPress has authenticated the form.
    changed = send | {'binding':alternate['binding']}
    scope = '|'.join(changed[k] for k in ('action','campaign','digest','request','issued','binding'))
    changed['_wpnonce'] = run(site, args(scope, {'older':changed['older']}) + r'''
        echo json_encode(wp_create_nonce(\YTNews\CampaignAdmin::scope(...$args)));
    ''')
    denied(site, changed, 409)
    check(record(site, data) is None,
          'Both steps check access, restore hold, nonce and cursor. Confirmation binds one choice and requires consent')
    for offset in (-1, 601):
        site.now += offset
        try:
            denied(site, send, 409)
        finally:
            site.now -= offset
    for change in ("add_filter('pre_option_yt_news_contact_page',static fn()=>0);",
                   trial['HOOKS'][0], trial['HOOKS'][2], "define('YT_NEWS_ATTEMPTS_PER_MINUTE',2);"):
        for fields in (review_fields, send):
            denied(site, fields, 409, early=change)
    check(record(site, data) is None,
          'Stale times, contact or mail changes and a full shared allowance prevent the attempt')


def exercise(site):
    data = prepare(site, 2)
    initial = state(site)
    request = ready['screen'](site, data).forms[ready['FORM']]
    waiting = ready['screen'](site, data, ready['request'](site, data, request))
    check(ready['result'](waiting, 'attention', queue='waiting') and REVIEW not in waiting.forms
          and state(site) == initial, 'A waiting simulation offers no real delivery action')
    finish(site, data, 2)
    before = state(site)
    fields = readiness(site, data, {'older':data['placeholder']})
    denied(site, fields)
    denied(site, fields | {'email':[data['first']['email']]})
    for address in (data['test']['email'], data['pending']['email'], 'unknown@example.org', 'Reader@example.org',
                    '', 'invalid', 'reader@example.org,new@example.org', 'reader@example.org\r\nCc: new@example.org'):
        denied(site, fields | {'email':address}, (403,409))
    check(state(site) == before, 'Only an exact, eligible mailbox can reach confirmation. No reader is preselected')

    # Choose the second frozen entry, even when its address sorts ahead of the first.
    _, copies = messages['collect'](site, data['campaign'], data['digest'])
    other, chosen = sorted(('first','fresh'), key=lambda k:data[k]['id'])
    data['copy'], = [copy for copy in copies if copy['to'] == data[chosen]['email']]
    selected = data[chosen]['email'].replace('example.org','EXAMPLE.ORG')
    send = review(site, fields, selected, data=data, expected=[data['profile'][k] for k in ('subject','sender','from','reply')])
    assert REVIEW not in ready['screen'](site, data).forms and state(site) == before
    alternate = review(site, fields, data[other]['email'])
    check(send['request'] != alternate['request'] and send['binding'] != alternate['binding']
          and state(site) == before, 'Leaving either private confirmation page creates no reservation or message')
    guards(site, data, fields | {'email':selected}, send, alternate)
    assert state(site) == before
    used = usage(site)
    reply, calls = post(site, send, case='existing')
    assert redirected(reply, data) and param(reply.location, 'older') == data['placeholder']
    assert send['request'] not in reply.location and send['binding'] not in reply.location
    capture, = calls
    links = inspect(capture, data, chosen)
    row = record(site, data)
    check(row['status'] == 'accepted' and row['request'] == send['request'] and row['position'] == 2
          and row['started'] == row['finished'] == site.now,
          'The selected reader alone gets the approved subject, sender, reply address, two alternatives and active links')
    check(usage(site)['hour'] == used['hour'] + 1 and approval['storage'](site) == before[0],
          'Exactly one site attempt is charged. Approval, simulated queue, contact records and schedules are unchanged')

    after = state(site)
    denied(site, send, 409)
    denied(site, alternate, 409)
    denied(site, fields | {'email':data[other]['email']}, 409)
    history = ready['screen'](site, data, reply.location)
    checked = ready['screen'](site, data, ready['request'](site, data, history.forms[ready['FORM']]))
    check(status(history, 'accepted') and status(checked, 'accepted') and state(site) == after,
          'Replay, a second independently reviewed reader and a fresh check cannot send again or reveal the mailbox')

    # Validate the links from the captured MIME alternatives against the anonymous WordPress endpoint.
    withdrawal = messages['withdrawal']
    other_reader = data[other]
    untouched = withdrawal['snapshot'](site, other_reader)
    messages['choices'](site, links['all'], 'all')
    leave = messages['choices'](site, links['list'], 'list')
    assert withdrawal['succeeded'](withdrawal['page'](site, leave | {'scope':'list'}))
    left = withdrawal['withdrawals'](withdrawal['snapshot'](site, data[chosen]))
    lists = data['lists'] if chosen == 'first' else [data[chosen]['list']]
    check(sorted(left) == [('withdraw',i) for i in sorted(lists)]
          and withdrawal['snapshot'](site, other_reader) == untouched and record(site, data) == row,
          'The delivered list link withdraws only the selected reader from the approved source lists')


def withdrawal(site):
    data = setup(site, 1)
    fields = readiness(site, data)
    send = review(site, fields, data['first']['email'])
    approval['fixture']['unsubscribe'](site, data['tokens'][0], 'list')
    before = state(site)
    denied(site, send, 409)
    denied(site, fields | {'email':data['first']['email']}, 409)
    check(record(site, data) is None and state(site) == before,
          'A withdrawal between review and confirmation blocks handoff even with another active list permission')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) != 2 or os.getenv('YT_NEWS_DISPOSABLE') != 'yes':
        raise SystemExit('YT_NEWS_DISPOSABLE=yes python3 tests/editor/newsletter-single.py CANDIDATE.zip')
    for test in (exercise, withdrawal):
        with OptInSite(plugin=sys.argv[1]) as site:
            test(site)
