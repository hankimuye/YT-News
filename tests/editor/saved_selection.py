"""Exercise the saved selection via the registered admin POST handlers and a local mail recorder.

Run with Python 3.9+ and PHP 8.3+. The companion fixture supplies WordPress, approval
and queue doubles. Only the private confirmation may display the selected addresses.
"""
from html.parser import HTMLParser
import json
import re

from group_run import NOW, Review, follow, readers, request, step

START = 'yt_news_prepare_selection_delivery'
ONE = 'yt_news_prepare_delivery'
GROUP = 'yt_news_prepare_group_delivery'
NEXT = 'yt_news_continue_delivery'
MORE = 'yt_news_continue_group_delivery'
SEND_ONE = 'yt_news_send_single'
SEND_GROUP = 'yt_news_send_group'


class Forms(HTMLParser):
    def __init__(self, response):
        super().__init__()
        assert response['status'] == 200 and not response['calls'], response['body'][:300]
        assert '@' not in json.dumps([response['state'], response['headers']])
        self.forms = {}
        self.current = None
        self.feed(response['body'])
        assert self.current is None

    def handle_starttag(self, tag, attrs):
        a = dict(attrs)
        assert '@' not in json.dumps(a), (tag, a)
        if tag == 'form':
            assert self.current is None and a['method'].lower() == 'post'
            assert a['action'] == 'https://example.invalid/wp-admin/admin-post.php'
            self.current = {}
        elif tag == 'button' and a.get('name') == 'ack':
            assert a['type'] == 'submit' and a['value'] == 'yes'
            assert self.current['action'] == START and self.current['approval'] == 'new'
            assert 'ack' not in self.current
            self.current['ack'] = a['value']
        elif tag in ('input', 'textarea') and self.current is not None:
            if a['name'] == 'ack':
                assert a['type'] == 'checkbox' and 'required' in a and 'checked' not in a
            assert a['name'] not in self.current
            self.current[a['name']] = a.get('value', '')

    def handle_endtag(self, tag):
        if tag == 'form':
            action = self.current['action']
            assert action not in self.forms and self.current['_wpnonce']
            self.forms[action] = self.current
            self.current = None


def start(size, new=False, **options):
    r = request(saved=True, size=size, new=new, **options)
    assert '@' not in r['body'] and not r['state']['record'] and not r['state']['times']
    forms = Forms(r).forms
    assert (ONE in forms) == (size != 1 or not options.get('easy'))
    assert (GROUP in forms) == (size > 1)
    if size > 1000:
        assert START not in forms
        return forms, r['state']
    begin = forms[START]
    assert begin['selection_count'] == str(size)
    assert set(begin) == {'action', 'campaign', 'subscriber_selection', 'request_id', 'digest',
                          'approval', 'started', 'guard', 'selection_count', '_wpnonce'} | ({'ack'} if new else set())
    assert (begin['approval'] == 'new') == new and (not new or begin['ack'] == 'yes')
    assert len({form['request_id'] for form in forms.values()}) == len(forms)
    assert (r['state']['approval'] is None) == new
    return forms, r['state']


def post(size, fields, state, **options):
    r = request(saved=True, size=size, fields=fields, state=state, **options)
    assert 'no-store' in r['headers']['cache-control'] and r['headers']['referrer-policy'] == 'no-referrer'
    assert '@' not in json.dumps([r['state'], r['headers']])
    assert 'Warning:' not in r['body'] and 'Fatal error' not in r['body']
    return r


def blocked(size, fields, state, **options):
    r = post(size, fields, state, **options)
    assert r['status'] in (403, 409, 422) and not r['calls'], (options, r['status'], r['body'][:150])
    assert '@' not in r['body'] and r['state'] == state, (options, r['state'], state)


def progress(response, size, checked):
    assert '@example.org' not in response['body'] and '<progress' in response['body']
    assert response['state']['checked'] == checked and response['state']['record'] is None
    forms = Forms(response).forms
    assert set(forms) == ({NEXT} if size == 1 else {MORE})
    fields = next(iter(forms.values()))
    assert fields['selection_count'] == str(size) and fields['approval'] == response['state']['approval']
    assert not set(fields).intersection(('email', 'emails', 'ack'))
    assert len(fields['choice'].split('.')) == size and fields['generation'] and fields['revision']
    return fields


def confirmation(response, expected):
    assert not response['state']['record'] and response['state']['checked'] == len(expected)
    forms = Forms(response).forms
    action = SEND_ONE if len(expected) == 1 else SEND_GROUP
    assert set(forms) == {action} and forms[action]['ack'] == 'yes'
    assert 'email' not in forms[action] and 'emails' not in forms[action]
    assert re.findall(r'reader\d+@example\.org', response['body']) == expected
    if len(expected) == 1:
        return forms[action]
    review = Review(response)
    return review.automatic() if len(expected) > 5 else review.fields


def deliver(size, new, easy=False):
    forms, state = start(size, new, easy=easy)
    begin = forms[START]
    expected = sorted(readers(0, size), key=str.casefold)
    now = NOW
    review = post(size, begin, state, new=new)
    if new:
        assert review['state']['approval'] == begin['request_id']
        assert len(review['state']['times']) == min(size,20)
        blocked(size, begin, review['state'])
    else:
        assert review['state'] == state
    if new:
        for checked in range(20, size+1, 20):
            # A page may be reopened during a pause, both between checks and before the final review.
            pending = progress(review, size, checked)
            before = review['state']
            waiting = post(size, pending, before, time=now+59)
            assert progress(waiting, size, checked) == pending and waiting['state'] == before
            now += 60
            review = post(size, pending, before, time=now)
            assert len(review['state']['times']) == min(size, checked+20)
            if checked == size:
                assert review['state'] == before
    final = confirmation(review, expected)
    state = review['state']
    blocked(size, {k:v for k,v in final.items() if k != 'ack'}, state, time=now)
    if size <= 5:
        reply = post(size, final, state, time=now)
        assert reply['status'] == 303 and reply['calls'] == expected
        state = reply['state']
        result = json.loads(state['record'][65:])
        assert result['status'] == 'accepted' if size == 1 else result['results'] == ['accepted'] * size
    else:
        assert int(final['issued']) == now
        fields, calls = final, []
        while len(calls) < size:
            # Preflight may have used part of this minute (one slot for a new 21-reader issue).
            available = 20 - sum(t > now - 60 for t in state['times'])
            assert available > 0
            data, state, batch = step(fields, state, size=size, saved=True, time=now)
            assert batch == expected[len(calls):len(calls)+min(available, 5)]
            if easy and size == 21 and len(calls) == 15:
                assert len(batch) == 4 and data['wait'] == 57
            calls.extend(batch)
            if len(calls) == size:
                assert data['status'] == 'complete'
                break
            fields = follow(fields, data)
            now += max(1, data['wait'])
        assert calls == expected and state['results'] == ['accepted'] * size
    assert len(state['times']) == size * (2 if new else 1)
    blocked(size, final, state, time=now)
    blocked(size, begin, state, time=now)


def dutch_fallback():
    # Submit the actual fallback form from the translated review without executing scripts.
    initial = request(saved=True, size=6, locale='nl')
    assert 'Gebruik alle 6 opgeslagen abonnees' in initial['body']
    assert 'Opgeslagen selectie controleren' in initial['body'] and '@' not in initial['body']
    start_fields = Forms(initial).forms[START]
    review = post(6, start_fields, initial['state'], locale='nl')
    assert 'Nieuwsbrief naar 5 abonnees verzenden' in review['body']
    assert 'Nieuwsbrief naar 6 abonnees verzenden' in review['body']
    manual = Review(review).fields
    result = post(6, manual, review['state'], locale='nl')
    assert result['status'] == 303 and result['calls'] == readers(0,5)
    assert result['state']['results'] == ['accepted'] * 5 + ['waiting']
    blocked(6, manual, result['state'], locale='nl')


def manual_limit():
    # Exercise maximum-width addresses plus CRLF at the same limit as the saved selection.
    initial = request(saved=True, size=1000, long=True)
    forms = Forms(initial).forms
    assert START in forms
    addresses = [f'reader{i}'.ljust(64,'x') + '@' + ('a'*58 + '.')*2 + 'a'*59 + '.example.org'
                 for i in range(1, 1002)]
    assert all(len(address) == 254 for address in addresses)
    chosen = addresses[:-1][::-1]
    text = '\r\n'.join(chosen) + '\r\n'
    limit = int(re.search(r'<textarea[^>]+name="emails"[^>]+maxlength="(\d+)"', initial['body'])[1])
    assert 256000 == len(text) <= limit
    submitted = forms[GROUP] | {'emails': text}
    review = post(1000, submitted, initial['state'], long=True)
    manual = Review(review)
    assert len(manual.automatic()['binding'].split('.')) == 1000
    assert re.findall(r'reader\d+x+@[a-z.]+', review['body']) == chosen
    fallback = post(1000, manual.fields, review['state'], long=True)
    assert fallback['status'] == 303 and fallback['calls'] == chosen[:5]
    assert fallback['state']['results'] == ['accepted']*5 + ['waiting']*995
    for invalid in ('\n'.join(addresses), text.ljust(limit+1), '\n'.join(chosen[:-1]+[chosen[0].upper()])):
        bad = post(1000, forms[GROUP] | {'emails': invalid}, initial['state'], long=True)
        assert bad['status'] == 422 and not bad['calls'] and bad['state'] == initial['state']
        assert '@' not in bad['body']


def run():
    passed = []

    def check(name):
        passed.append(name)
        print('PASS', name, flush=True)

    for size, new in ((1, True), (2, False), (6, False), (20, True), (21, False), (100, True)):
        deliver(size, new)
        check(f'{size} saved {"recipient" if size==1 else "recipients"}, {"new" if new else "existing"} approval, exact review order and no repeats')

    for size in (1, 6, 21):
        deliver(size, True, easy=True)
        check(f'Easy review with {size} {"recipient" if size == 1 else "recipients"}, explicit approval, final confirmation and no repeats')

    start(1001)
    forms, state = start(1000, True)
    blocked(1001, forms[START], state, new=True)
    check('A 1,001-person selection has no shortcut and cannot accept a stale 1,000-person review')
    manual_limit()
    check('1,000 full-length addresses preserve typed order and fallback batches. 1,001, overlong and duplicate input fail')

    forms, state = start(6, True)
    begin = forms[START]
    for label, patch in {
        'Recipient injection': {'email': 'other@example.org'},
        'List injection': {'emails': 'other@example.org'},
        'Wrong count': {'selection_count': '5'},
        'Oversized count': {'selection_count': '1001'},
        'Array count': {'selection_count': ['6']},
        'Manual nonce': {'_wpnonce': forms[GROUP]['_wpnonce']},
        'Crossed action': {'action': GROUP},
        'Wrong approval': {'approval': forms[GROUP]['request_id']},
        'Invalid acknowledgement': {'ack': 'no'},
    }.items():
        blocked(6, begin | patch, state, new=True)
        check(label + ' rejected before approval')
    for name in ('selection_count', 'ack'):
        blocked(6, {k:v for k,v in begin.items() if k != name}, state, new=True)
        check('Missing ' + name + ' rejected before approval')
    for case in ('consent', 'changed', 'duplicate', 'case_duplicate', 'missing', 'invalid', 'running',
                 'session', 'actor', 'permissions', 'restore'):
        blocked(6, begin, state, new=True, case=case)
        check(case + ' blocks issuing a new approval')
    for intent in ({'method':'GET'}, {'time':NOW-1}, {'time':NOW+7201}):
        blocked(6, begin, state, new=True, **intent)
    check('Only current POST requests can prepare a selection')
    approved, approved_state = start(6)
    blocked(6, approved[START] | {'ack':'yes'}, approved_state)
    blocked(6, approved[START], state, new=True)
    check('An old approval cannot be recreated by posting an acknowledgement')

    partial = post(6, begin, state, new=True, case='partial')
    remaining = progress(partial, 6, 2)
    state = partial['state']
    assert len(state['times']) == 2
    for case in ('generation', 'revision', 'replaced', 'consent', 'duplicate', 'changed'):
        blocked(6, remaining, state, case=case)
        check('Waiting group blocked after ' + case)
    for change in ({'selection_count':'5'}, {'choice':'.'.join(reversed(remaining['choice'].split('.')))},
                   {'action':NEXT}, {'emails':'other@example.org'}):
        blocked(6, remaining | change, state)
    blocked(6, {k:v for k,v in remaining.items() if k != 'selection_count'}, state)
    check('Waiting group cannot change scope, order or mode')
    reviewed = post(6, remaining, state)
    final = confirmation(reviewed, readers(0, 6))
    assert len(reviewed['state']['times']) == 6
    blocked(6, remaining, reviewed['state'])
    blocked(6, final, reviewed['state'], case='replaced')
    check('Only the four outstanding checks run, and a changed mailbox blocks final delivery')

    one, state = start(1)
    waiting = post(1, one[START], state, case='full')
    pending = progress(waiting, 1, 1)
    blocked(1, pending, waiting['state'], case='replaced', time=NOW+61)
    confirmation(post(1, pending, waiting['state'], time=NOW+61), readers(0, 1))
    check('Waiting single recipient also stays bound to the originally reviewed address')

    multiple, state = start(6)
    single = post(6, multiple[ONE] | {'email':'reader3@example.org'}, state)
    assert set(Forms(single).forms) == {SEND_ONE} and 'reader3@example.org' in single['body']
    subset = post(6, multiple[GROUP] | {'emails':'reader6@example.org\nreader1@example.org'}, state)
    assert Review(subset).fields['action'] == SEND_GROUP
    assert re.findall(r'reader\d+@example\.org', subset['body']) == ['reader6@example.org','reader1@example.org']
    check('Manual single and group reviews still preserve the chosen subset and order')
    dutch_fallback()
    check('Dutch selection without scripts confirms five copies and leaves the sixth waiting')
    print(f'{len(passed)} saved selection cases passed')


if __name__ == '__main__':
    if not __debug__:
        raise SystemExit('Run with assertions enabled')
    run()
