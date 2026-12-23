"""Exercise two to five approved recipients in isolated WordPress. Only private local recorders can accept mail."""
import json
import os
from pathlib import Path
import re
from runpy import run_path
import sys
from urllib.parse import urlencode, urlsplit
from uuid import uuid4

from audience import Document, URL, run
from opt_in_site import OptInSite, trial
from rehearsal import args
from roundtrip import check, param

HERE = Path(__file__).resolve().parent
group = run_path(str(HERE/'newsletter-group.py'))
reports = run_path(str(HERE/'newsletter-delivery-reports.py'))
guided, single, approval, worker = (group[key] for key in ('guided','single','approval','worker'))
post, state, usage, private, address = (group[key] for key in ('post','state','usage','private','address'))
START, NEXT, SEND = 'yt-news-prepare-group-delivery', 'yt-news-continue-group-delivery', 'yt-news-send-group'


def form(site, data, approved=False, cursor=None):
    query = {'campaign':data['campaign'], **(cursor or {})}
    if not approved:
        query.update(subscriber_selection=data['selection'], newsletter_review='1')
    doc = guided['screen'](site, data, URL+'&'+urlencode(query))
    assert not {NEXT, SEND, single['SEND']}.intersection(doc.forms)
    assert guided['START'] in doc.forms
    fields = doc.forms[START]
    assert fields['action'] == START.replace('-', '_') and fields['campaign'] == data['campaign']
    assert fields['_wpnonce'] and fields['digest'] and (cursor or {}).items() <= fields.items()
    assert ('ack' not in fields if approved else fields['ack'] == 'yes')
    box, = [a for a in doc.all('textarea') if a.get('id') == 'ytn-delivery-emails']
    assert box['name'] == 'emails' and 'required' in box and box['autocomplete'] == 'off'
    assert box['id'] in [a.get('for') for a in doc.all('label')]
    return fields


def reject(site, data, fields, code=403, **params):
    reply, calls = post(site, fields, **params)
    assert reply.status == code and not reply.location and not calls, (reply.status, code)
    assert private(reply.body + str(reply.headers), data)
    assert not {SEND, single['SEND']}.intersection(Document(reply.body).forms)


def advance(site, data, fields, selected=None, *, document=False):
    """Only the private last step displays addresses. Its signed form contains no cleartext choices."""
    expected = SEND if selected else NEXT
    reply, calls = post(site, fields)
    assert reply.status == 200 and not calls and not reply.location and not reply.stderr, reply.status
    assert 'no-store' in str(reply.headers.get('cache-control')) and 'no-referrer' in str(reply.headers.get('referrer-policy'))
    assert "default-src 'none'" in str(reply.headers.get('content-security-policy'))
    doc = Document(reply.body)
    assert private(reply.headers, data) and private(reply.body, data, selected or ())
    assert private([attrs for _, attrs in doc.tags], data) and private(doc.forms, data)
    assert set(doc.forms) == {expected}, list(doc.forms)
    submitted, = doc.all('form')
    assert submitted['method'].lower() == 'post' and urlsplit(submitted['action']).path == '/wp-admin/admin-post.php'
    next_form = doc.forms[expected]
    assert next_form['action'] == expected.replace('-', '_') and next_form['_wpnonce'] != fields['_wpnonce']
    assert next_form['campaign'] == data['campaign'] and next_form['digest'] == data['digest']
    assert 'email' not in next_form and 'emails' not in next_form
    if not selected:
        assert 'ack' not in next_form and not doc.all('iframe')
        return next_form
    assert not any(doc.all(tag) for tag in ('iframe','img','link'))
    enhanced = any(item.get('data-batch') == 'later' for item in doc.all('li'))
    if enhanced:
        script, = doc.all('script')
        policy = str(reply.headers.get('content-security-policy'))
        assert 'src' not in script and 'nonce-' + script['nonce'] in policy and "connect-src 'self'" in policy
        run, = [s for s in doc.all('section') if s.get('id') == 'ytn-run']
        assert 'hidden' in run and run['data-nonce'] != next_form['_wpnonce'] and 'run' not in next_form
    else:
        assert not doc.all('script')
    assert next_form['binding'] and next_form['request'] and int(next_form['issued']) == site.now
    ack, = [a for a in doc.all('input') if a.get('name') == 'ack']
    assert ack['type'] == 'checkbox' and 'required' in ack and 'checked' not in ack and ack['value'] == 'yes'
    plain = ''.join(doc.text)
    assert all(plain.count(value) == 1 for value in selected)
    assert sorted(selected, key=plain.index) == selected
    assert all(approval['PROFILE'][key] in plain for key in ('subject','sender','from','reply'))
    links = doc.all('a')
    assert len(links) == (2 if enhanced else 1)
    assert all(param(link['href'], 'campaign') == data['campaign'] for link in links)
    return doc if document else next_form


def record(site, data):
    stored = run(site, args(single['PREFIX']+data['campaign']) + r"""
        $row=$wpdb->get_row($wpdb->prepare('SELECT option_value,autoload FROM %i WHERE option_name=%s',
            $wpdb->options,$args[0]),ARRAY_N);
        if ($wpdb->last_error!=='') throw new RuntimeException('group record read');
        echo json_encode($row,JSON_THROW_ON_ERROR);
    """)
    if stored is None:
        return None
    raw, autoload = stored
    assert autoload == 'no' and re.fullmatch('[0-9a-f]{64}', raw[:64]) and raw[64] == '.'
    assert private(raw, data) and '@' not in raw and not any(v in raw for v in approval['PROFILE'].values())
    row = json.loads(raw[65:])
    assert row['status'] == 'group' and row['actor'] == 1
    return row


def inspect(calls, selected, sender_name=None, from_address=None):
    """Verify individual MIME envelopes, identifiers, matching plain and HTML links, and disjoint tokens."""
    assert len(calls) == len(selected)
    sender_name = sender_name or approval['PROFILE']['sender']
    from_address = from_address or approval['PROFILE']['from']
    ids, tokens = set(), set()
    links = {}
    messages = single['messages']
    for call, recipient in zip(calls, selected):
        if 'wire' in call:
            assert call['to'] == [recipient] and call['from'] == from_address
            wire = call['wire'].encode()
        else:
            assert call['to'] == recipient
            wire = ('To: '+call['to']+'\r\nSubject: '+call['subject']+'\r\n'+call['headers']+call['body']).encode()
        msg = trial['BytesParser'](policy=trial['policy'].default.clone(raise_on_defect=True)).parsebytes(wire)
        assert msg.get_all('To') == [recipient] and all(key not in msg for key in ('Cc','Bcc','Resent-To','X-YT-News-Test'))
        identifier, = msg.get_all('Message-ID')
        assert identifier and identifier not in ids
        ids.add(identifier)
        assert msg.get_all('Subject') == [approval['PROFILE']['subject']]
        assert msg.get_all('Reply-To') == [approval['PROFILE']['reply']]
        sender, = msg['From'].addresses
        assert sender.addr_spec == from_address and sender.display_name == sender_name
        parts = list(msg.iter_parts())
        assert msg.get_content_type() == 'multipart/alternative'
        assert [part.get_content_type() for part in parts] == ['text/plain','text/html']
        assert all(part.get_content_charset() == 'utf-8' and not part.is_attachment() for part in parts)
        text, html = (part.get_content() for part in parts)
        assert all('Water the roots before' in body and not any(addr in body for addr in selected)
                   for body in (text,html))
        pair = messages['LINK'].findall(text)
        assert len(set(pair)) == len(pair) == 2 and not tokens.intersection(pair)
        tokens.update(pair)
        urls = [a['href'] for a in Document(html).all('a') if 'yt_news_unsubscribe' in a.get('href','')]
        assert pair == [messages['LINK'].fullmatch(url)[1] for url in urls]
        links[recipient] = dict(zip(('list','all'),pair))
    assert len(tokens) == 2*len(selected)
    return links


def lookup(site, data, fields, selected):
    """The private results form never stores addresses or gives the operator a send action."""
    assert fields['action'] == 'yt_news_group_results' and fields['campaign'] == data['campaign']
    assert fields['_wpnonce'] and fields['state'] and private(fields, data)
    assert not {'ack','digest','request','binding','emails'}.intersection(fields)
    original = reports['snapshot'](site)[:-1], record(site, data)
    for change in ({'state':'0'*64}, {'_wpnonce':''}, {'action':'yt_news_send_group'}):
        reject(site, data, fields | change)
    reject(site, data, fields, early=trial['DENY'].replace('CAP','yt_news_review_consent'))
    reply, calls = post(site, fields)
    assert reply.status == 200 and not reply.location and not calls and not reply.stderr
    assert 'no-store' in str(reply.headers.get('cache-control')) and 'no-referrer' in str(reply.headers.get('referrer-policy'))
    assert "default-src 'none'" in str(reply.headers.get('content-security-policy'))
    doc = Document(reply.body)
    assert private(reply.headers, data) and private(reply.body, data, selected)
    assert private([attrs for _,attrs in doc.tags], data)
    assert not any(doc.all(tag) for tag in ('form','input','button','iframe','script','img','link'))
    items = [Document(item) for item in re.findall(r'<li\b[^>]*>.*?</li>', reply.body, re.S)]
    assert len(items) == len(selected)
    for doc_item, email in zip(items, selected):
        assert [part for part in doc_item.text if '@' in part] == [email]
        badge, = doc_item.all('span')
        assert badge['data-delivery-status'] == 'accepted'
    back, = doc.all('a')
    assert param(back['href'], 'campaign') == data['campaign']
    check(original == (reports['snapshot'](site)[:-1], record(site, data)),
          'The protected results view pairs each address with its status in confirmed order without changing delivery')


def history(site, data, uri, fields, selected):
    original = reports['snapshot'](site)
    doc = guided['screen'](site, data, uri)
    assert single['status'](doc, 'group')
    assert not {group['REVIEW'], guided['START'], START, NEXT, SEND}.intersection(doc.forms)
    html = reports['section'](reports['page'](site), 'ready')
    assert private(html, data) and all(fields[key] not in html for key in ('request','binding','digest','_wpnonce'))
    report = Document(html)
    article, = report.all('article')
    assert article['data-delivery-status'] == 'group'
    target, = report.all('a')
    assert param(target['href'], 'campaign') == data['campaign']
    for page in (doc, report):
        results = [a['data-recipient-status'] for _, a in page.tags if 'data-recipient-status' in a]
        assert results == ['accepted']*len(selected), results
    reports['listing'](site, data, 'group')
    check(original == reports['snapshot'](site),
          'The mailing, saved list and Reports identify the group and show private results without repeating delivery')
    fields = doc.forms['yt-news-group-results']
    lookup(site, data, fields, selected)
    return fields


def send(site, data, fields, selected, positions):
    tables, budget = approval['storage'](site), usage(site)
    reply, calls = post(site, fields, case='existing')
    assert guided['redirected'](reply, data) and not reply.stderr
    assert all(fields[k] not in reply.location for k in ('request','binding','_wpnonce'))
    links = inspect(calls, selected)
    row = record(site, data)
    check(row['positions'] == positions and row['results'] == ['accepted']*len(positions)
          and usage(site)['hour'] == budget['hour'] + len(positions)
          and approval['storage'](site) == tables and not worker['events'](site),
          f'{len(positions)} individual copies have separate envelopes, message IDs, personal link pairs and slot charges')
    return links, history(site, data, reply.location, fields, selected)


def approved_list(site):
    data, _ = worker['rate']['sample']['selection'](site)
    site.now = run(site, 'echo json_encode(time());') + 600
    assert site.request('post', early=trial['FIXTURE']).status == 200
    group['ready']['queue']['approve'](site, data)
    return data


def intermediate(site, positions):
    data = approved_list(site)
    selected = [address(i) for i in positions]
    start = form(site, data, approved=True)
    resume = advance(site, data, start | {'emails':'\n'.join(selected)})
    site.now += 60
    review = advance(site, data, resume, selected)
    assert record(site, data) is None
    send(site, data, review, selected, positions)
    reject(site, data, review, 409)


def five(site):
    data = approved_list(site)
    positions = [22,4,17,1,7]
    selected = [address(i) for i in positions]
    start = form(site, data, approved=True, cursor={'older':str(uuid4())})
    chosen = start | {'emails':'\r\n'.join(selected).replace('@example.org','@EXAMPLE.ORG')}
    before = state(site)
    for wrong in ('', selected[0], '\n'.join([address(i) for i in range(1,1002)]),
                  selected[0]+'\n'+selected[0].replace('@example.org','@EXAMPLE.ORG'), 'bad\n'+selected[1]):
        reject(site, data, start | {'emails':wrong}, 422)
    reject(site, data, start | {'emails':selected[0]+'\n'+address(23)}, 409)
    reject(site, data, chosen | {'action':'yt_news_review_group'})
    reject(site, data, chosen | {'_wpnonce':''})
    reject(site, data, chosen | {'ack':'yes'})
    check(before == state(site) and record(site, data) is None,
          'Duplicate, malformed, unauthorized and unconfirmed groups cannot prepare the approval or consume a slot')

    resume = advance(site, data, chosen)
    partial = group['status'](site, data, 'status')
    assert partial['simulated'] == 20 and partial['held'] == 2 and usage(site)['minute'] == 20
    for change in ({'emails':chosen['emails']}, {'_wpnonce':''}, {'action':'yt_news_continue_delivery'}):
        reject(site, data, resume | change)
    site.now += 60
    fields = advance(site, data, resume, selected)
    done = group['status'](site, data, 'status')
    check(done['simulated'] == done['attempted'] == 22 and not done['held']
          and usage(site)['hour'] == 22 and record(site, data) is None,
          'Two simulated batches preserve the five chosen readers in entered order and produce only a private review')
    current = state(site)
    alternate = advance(site, data, start | {'emails':'\n'.join(selected[::-1])}, selected[::-1])
    other, _ = guided['advance'](site, data, guided['form'](site, data, approved=True) | {'email':address(2)},
                                 single['SEND'], address(2))
    assert fields['binding'] != alternate['binding']
    reject(site, data, {k:v for k,v in fields.items() if k != 'ack'})
    for change in ({'ack':'no'}, {'ack':['yes']}, {'emails':chosen['emails']}, {'action':'yt_news_send_single'},
                   {'binding':alternate['binding']}, {'digest':'0'*64}, {'_wpnonce':''}):
        reject(site, data, fields | change)
    site.now += 601
    reject(site, data, fields, 409)
    site.now -= 601
    check(current == state(site) and record(site, data) is None,
          'Changing the chosen order, skipping confirmation or replaying an expired review cannot authorize a group')
    links, _ = send(site, data, fields, selected, positions)
    after = state(site)
    for stale in (fields, alternate, chosen, other):
        reject(site, data, stale, 409)
    check(after == state(site), 'The same mailing cannot repeat delivery or accept an earlier group or single-reader confirmation')
    messages = single['messages']
    messages['choices'](site, links[address(1)]['list'], 'list', ['Garden issue 1'], ['Garden issue 10'])
    messages['choices'](site, links[address(22)]['list'], 'list', ['Garden issue 1','Garden issue 10'])
    check(after == state(site), 'The approved list choices differ for subscribers with one and two active permissions')


def pair(site):
    data = approval['setup'](site)
    data['tokens'].append(approval['fixture']['confirm'](site, data['fresh']))
    data['selection'] = approval['save'](site, data['campaign'], data['lists'], expected=2)
    site.now = run(site, 'echo json_encode(time());') + 3601
    start = form(site, data)
    data['digest'] = start['digest']
    keys = sorted(('first','fresh'), key=lambda k:data[k]['id'], reverse=True)
    selected = [data[k]['email'] for k in keys]
    fields = start | {'emails':'\n'.join(selected)}
    before = state(site)
    reject(site, data, {k:v for k,v in fields.items() if k != 'ack'}, 422)
    reject(site, data, fields | {'emails':'\n'.join([selected[0],data['pending']['email']])}, 409)
    assert state(site) == before
    confirm = advance(site, data, fields, selected)
    check(len(approval['approvals'](site)) == 1 and usage(site)['hour'] == 2 and record(site, data) is None,
          'The first approval fixes the newsletter and simulates both copies without making a real attempt')
    links, results = send(site, data, confirm, selected, [2,1])
    original = record(site, data)
    messages, reader, other = single['messages'], data['fresh'], data['first']
    withdrawal = messages['withdrawal']
    untouched = withdrawal['snapshot'](site, other)
    leave = messages['choices'](site, links[reader['email']]['list'], 'list')
    assert withdrawal['succeeded'](withdrawal['page'](site, leave | {'scope':'list'}))
    reject(site, data, results, 409)
    check(withdrawal['withdrawals'](withdrawal['snapshot'](site, reader)) == [('withdraw',reader['list'])]
          and withdrawal['snapshot'](site, other) == untouched and record(site, data) == original,
          'A withdrawal closes private lookup and leaves the other subscriber and original group receipt unchanged')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) != 2 or os.getenv('YT_NEWS_DISPOSABLE') != 'yes':
        raise SystemExit('YT_NEWS_DISPOSABLE=yes python3 tests/editor/newsletter-group-delivery.py CANDIDATE.zip')
    for test in (five, pair):
        with OptInSite(plugin=sys.argv[1]) as site:
            test(site)
    for positions in ([18,2,9], [2,20,3,1]):
        with OptInSite(plugin=sys.argv[1]) as site:
            intermediate(site, positions)
