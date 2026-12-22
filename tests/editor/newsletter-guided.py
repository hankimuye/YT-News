"""Exercise the guided review on disposable WordPress. Only the private mail recorder can accept a message."""
from html import unescape
import os
from pathlib import Path
from runpy import run_path
import sys
from urllib.parse import unquote_plus, urlencode, urlsplit

from audience import Document, SERVICE, URL, run
from opt_in_site import OptInSite, trial
from roundtrip import check, param

single = run_path(str(Path(__file__).with_name('newsletter-single.py')))
approval, worker, ready = single['approval'], single['worker'], single['ready']
state, post, usage = single['state'], single['post'], single['usage']
START, NEXT, SEND = 'yt-news-prepare-delivery', 'yt-news-continue-delivery', single['SEND']


def private(value, data, visible=None):
    decoded = unquote_plus(unescape(value))
    secrets = approval['private'](data) if 'tokens' in data else ['20000000-0000-4000-8000-', 'person-']
    if visible:
        decoded = decoded.replace(visible, '')
    return all(secret not in decoded for secret in (*secrets, 'yt_news_unsubscribe#', 'yt_news_confirm_subscription#'))


def fresh(site):
    data = approval['setup'](site)
    # Move the synthetic opt-in messages outside the shared hourly allowance.
    site.now = run(site, 'echo json_encode(time());') + 3601
    return data


def recording(site):
    # Only POST initializes the recorder. Reading a page must leave its last result untouched.
    path = site.work/'approval-trial.json'
    return path.read_bytes() if path.exists() else None


def screen(site, data, target):
    before = recording(site)
    reply = site.request('admin', target.split('#')[0], early=single['CORE'],
                         after=SERVICE+r'(new \YTNews\CampaignAdmin($c))->screen();')
    assert reply.status == 200 and not reply.location and private(reply.body + str(reply.headers), data)
    assert recording(site) == before
    return Document(reply.body)


def redirected(reply, data):
    return (reply.status == 303 and urlsplit(reply.location).fragment == single['PANEL']
            and param(reply.location, 'campaign') == data['campaign']
            and private(reply.location, data) and data['digest'] not in reply.location)


def form(site, data, approved=False):
    query = {'campaign':data['campaign']}
    if not approved:
        query.update(subscriber_selection=data['selection'], newsletter_review='1')
    doc = screen(site, data, URL+'&'+urlencode(query))
    assert SEND not in doc.forms and NEXT not in doc.forms
    fields = doc.forms[START]
    assert fields['action'] == START.replace('-', '_') and fields['campaign'] == data['campaign']
    assert fields['_wpnonce'] and fields['digest'] and fields['email'] == ''
    assert ('ack' not in fields if approved else fields['ack'] == 'yes')
    if not approved:
        assert fields['subscriber_selection'] == data['selection']
    return fields


def reject(site, data, fields, code=403, **params):
    reply, calls = post(site, fields, **params)
    assert not calls and not reply.location and reply.status == code, (code, reply.status)
    rendered = reply.body + str(reply.headers)
    assert private(rendered, data)
    if '@' in fields.get('email', ''):
        assert fields['email'] not in unquote_plus(unescape(rendered))
    assert SEND not in Document(reply.body).forms


def advance(site, data, fields, expected, visible=None):
    reply, calls = post(site, fields)
    assert reply.status == 200 and not reply.location and not calls, reply.status
    assert private(str(reply.headers), data) and private(reply.body, data, visible)
    assert 'no-store' in str(reply.headers.get('cache-control', [])).lower()
    assert 'no-referrer' in str(reply.headers.get('referrer-policy', [])).lower()
    doc = Document(reply.body)
    assert set(doc.forms) == {expected}, list(doc.forms)
    only, = doc.all('form')
    assert only['method'].lower() == 'post' and urlsplit(only['action']).path == '/wp-admin/admin-post.php'
    result = doc.forms[expected]
    assert result['action'] == expected.replace('-', '_') and result['_wpnonce']
    assert result['campaign'] == fields['campaign'] and result['digest'] == fields['digest']
    assert 'email' not in result and private(str(result), data)
    assert private(str([attrs for _, attrs in doc.tags]), data)
    if expected == NEXT:
        assert 'ack' not in result and not doc.all('iframe')
        assert result['choice'] and result['revision'] and result['generation']
        button, = doc.all('button')
        assert button['type'] == 'submit' and 'hidden' not in button
        return result
    assert visible in ''.join(doc.text) and result['ack'] == 'yes'
    ack, = [a for a in doc.all('input') if a.get('name') == 'ack']
    assert ack['type'] == 'checkbox' and 'checked' not in ack and 'required' in ack
    assert result['binding'] and result['request'] and int(result['issued']) == site.now
    assert not any(doc.all(tag) for tag in ('script', 'iframe', 'link', 'img'))
    back, = doc.all('a')
    assert param(back['href'], 'campaign') == data['campaign'] and 'readiness_check' not in back['href']
    return result, back['href']


def optional_test(site):
    data = fresh(site)
    opened = approval['page'](site, data, final=False, extra={'older':data['placeholder']})
    trial_form = Document(opened.body).forms[trial['FORM']]
    assert trial_form['subscriber_selection'] == data['selection'] and trial_form['older'] == data['placeholder']
    initial = state(site)
    preview, calls = post(site, trial_form | {'mailbox':trial['IDENTITY']['mailbox']})
    assert preview.status == 200 and not calls and private(preview.body, data)
    doc = Document(preview.body)
    test = doc.forms[trial['CONFIRM']]
    cancel, = [a['href'] for a in doc.all('a') if '#yt-news-wordpress-trial-panel' in a.get('href','')]
    for field in ('older','subscriber_selection','campaign'):
        assert test[field] == param(cancel, field) == trial_form[field]
    reject(site, data, test | {'subscriber_selection':data['placeholder']})
    check(state(site) == initial and single['record'](site, data) is None,
          'An optional test keeps its signed return link to the saved selection and cannot change the recipient list')
    result, calls = post(site, test)
    assert result.status == 303 and param(result.location,'delivery_result') == 'test_accepted'
    assert param(result.location,'subscriber_selection') == data['selection'] and private(result.location, data)
    resumed = screen(site, data, result.location)
    check(len(calls) == 1 and calls[0]['to'] == trial['IDENTITY']['mailbox']
          and any('data-final-review' in a for a in resumed.all('a'))
          and single['record'](site, data) is None and usage(site)['hour'] == 1,
          'A separately confirmed sample reaches only the test mailbox and returns to Review and send')


def exercise(site):
    data = fresh(site)
    initial = state(site)
    address = data['first']['email']
    fields = form(site, data) | {'email':address}
    data['digest'] = fields['digest']
    check(state(site) == initial and not usage(site)['hour'],
          'Opening the guided review leaves the selection, approvals and allowance untouched')
    get = site.request('post', '/wp-admin/admin-post.php?' + urlencode(fields), early=single['CORE'])
    assert get.status == 403 and (site.work/'approval-trial.json').read_text() == '[]'
    for key, value in (('_wpnonce',''), ('campaign',data['placeholder']), ('digest','0'*64),
                       ('subscriber_selection',data['placeholder']), ('approval',data['placeholder']),
                       ('older',data['placeholder']), ('extra','yes')):
        reject(site, data, fields | {key:value})
    reject(site, data, fields, early=trial['HOLD'])
    for cap in single['CAPS']:
        reject(site, data, fields, early=trial['DENY'].replace('CAP', cap))
    reject(site, data, {k:v for k,v in fields.items() if k != 'ack'}, 422)
    for email in ('', 'invalid', address + ',other@example.org'):
        reject(site, data, fields | {'email':email}, 422)
    for email in (data['pending']['email'], data['fresh']['email'], 'unknown@example.org'):
        reject(site, data, fields | {'email':email}, 409)
    check(state(site) == initial,
          'Missing approval, changed form fields, lost permissions and ineligible addresses create no approval or queue')

    send, cancel = advance(site, data, fields, SEND, address)
    result = ready['call'](site, data, 'status')
    assert result['held'] == result['uncertain'] == 0 and result['attempted'] == result['simulated'] == 1
    assert len(approval['approvals'](site)) == 1
    check(usage(site)['hour'] == 1 and not worker['events'](site) and single['record'](site, data) is None,
          'One guided submission sets up approval and checks one reader without a mail handoff')

    prepared = state(site)
    assert screen(site, data, cancel).forms[START]['email'] == ''
    reject(site, data, fields, 409)
    resumed = form(site, data, approved=True) | {'email':address}
    again, _ = advance(site, data, resumed, SEND, address)
    assert again['request'] != send['request']
    reject(site, data, {k:v for k,v in again.items() if k != 'ack'})
    reject(site, data, again | {'email':data['fresh']['email']})
    check(state(site) == prepared and single['record'](site, data) is None,
          'Canceling and reopening an approval reuses completed checks and still requires a separate final confirmation')

    reply, calls = post(site, again)
    assert redirected(reply, data) and len(calls) == 1
    single['inspect'](calls[0], data, 'first')
    assert single['record'](site, data)['status'] == 'accepted' and usage(site)['hour'] == 2
    after = state(site)
    for replay in (again, send, resumed):
        reject(site, data, replay, 409)
    receipt = screen(site, data, reply.location)
    check(not set(receipt.forms).intersection((START, NEXT, SEND)) and state(site) == after and not worker['events'](site),
          'Only the final confirmation reaches the private recorder and no review or replay can send another copy')


def stale(site):
    data = single['setup'](site, 1)
    address = data['first']['email']
    fields = form(site, data, approved=True) | {'email':address}
    before, used = state(site), usage(site)
    send, _ = advance(site, data, fields, SEND, address)
    check(before == state(site) and usage(site) == used,
          'A mailing prepared in the previous workflow goes straight to confirmation without another check charge')
    approval['fixture']['unsubscribe'](site, data['tokens'][0], 'list')
    before = state(site)
    reject(site, data, send, 409)
    reject(site, data, fields, 409)
    check(before == state(site) and single['record'](site, data) is None,
          'A withdrawal after review invalidates both the prepared form and the final confirmation')


def multiple(site):
    data, _ = worker['rate']['sample']['selection'](site)
    site.now = run(site, 'echo json_encode(time());') + 600
    address = 'person-0022@example.org'
    fields = form(site, data) | {'email':address}
    data['digest'] = fields['digest']
    continuation = advance(site, data, fields, NEXT)
    report = ready['call'](site, data, 'status')
    assert report['simulated'] == 20 and report['held'] == 2 and usage(site)['minute'] == 20
    rows = worker['rows'](site, data)
    reject(site, data, continuation | {'email':'person-0001@example.org'})
    reject(site, data, continuation | {'_wpnonce':''})
    for key in ('choice', 'revision', 'generation'):
        reject(site, data, continuation | {key:'f'*64})
    reject(site, data, continuation, early=trial['DENY'].replace('CAP', ready['OPERATE']))
    site.now += 7201
    reject(site, data, continuation, 409)
    site.now -= 7201
    follow = advance(site, data, continuation, NEXT)
    check(worker['rows'](site, data) == rows and usage(site)['hour'] == 20,
          'A full minute window produces private continuation forms and repeated checks consume no extra slots')
    site.now += 60
    send, _ = advance(site, data, follow, SEND, address)
    assert ready['call'](site, data, 'status')['simulated'] == 22 and usage(site)['hour'] == 22
    done = worker['rows'](site, data)
    reject(site, data, follow, 409)
    check(worker['rows'](site, data) == done and not worker['events'](site) and usage(site)['hour'] == 22,
          'A signed continuation finishes just the remaining two readers and keeps the original recipient')
    reply, calls = post(site, send)
    check(redirected(reply, data) and len(calls) == 1 and calls[0]['to'] == address
          and usage(site)['hour'] == 23 and worker['rows'](site, data) == done,
          'Only the selected reader receives a recorded copy after the two batches and explicit confirmation')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) != 2 or os.getenv('YT_NEWS_DISPOSABLE') != 'yes':
        raise SystemExit('YT_NEWS_DISPOSABLE=yes python3 tests/editor/newsletter-guided.py CANDIDATE.zip')
    for test in (exercise, stale, multiple, optional_test):
        with OptInSite(plugin=sys.argv[1]) as site:
            test(site)
