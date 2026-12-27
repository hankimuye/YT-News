"""Isolated group delivery checks. Requires PHP 8.3+ and the plugin source tree, no database or mail server."""
from html.parser import HTMLParser
import json
import os
import re
from pathlib import Path
import shutil
import sys
from tempfile import TemporaryDirectory, TemporaryFile
import subprocess

HERE = Path(__file__).resolve().parent
NOW = 1800000000


def request(*, fixture=HERE / 'group-run-fixture.php', **params):
    # Large forms can exceed a single nonblocking pipe read in the Playground CLI.
    with TemporaryFile() as incoming:
        incoming.write(json.dumps(params).encode())
        incoming.seek(0)
        proc = subprocess.run([os.getenv('YT_NEWS_PHP', 'php'), str(fixture)],
                              stdin=incoming, capture_output=True, text=True, timeout=20)
    assert proc.returncode == 0 and not proc.stderr, (proc.stderr[:500], proc.stdout[:500])
    return json.loads(proc.stdout)


class Review(HTMLParser):
    def __init__(self, response):
        super().__init__()
        self.fields = {}
        self.run_nonce = None
        self.script = None
        self.feed(response['body'])
        assert response['status'] == 200 and not response['calls']
        assert self.fields.get('action') == 'yt_news_send_group'
        assert 'no-store' in response['headers']['cache-control']
        assert response['headers']['referrer-policy'] == 'no-referrer'
        assert '@' not in json.dumps(self.fields) and 'run' not in self.fields
        if self.run_nonce:
            csp = response['headers']['content-security-policy']
            assert f"script-src 'nonce-{self.script}'" in csp and "connect-src 'self'" in csp
            assert self.fields['_wpnonce'] != self.run_nonce

    def handle_starttag(self, tag, attrs):
        attr = dict(attrs)
        if tag == 'input':
            if attr['name'] == 'ack':
                assert 'required' in attr and 'checked' not in attr
            self.fields[attr['name']] = attr['value']
        elif tag == 'section' and attr.get('id') == 'ytn-run':
            self.run_nonce = attr['data-nonce']
        elif tag == 'script':
            assert 'src' not in attr
            self.script = attr['nonce']

    def automatic(self):
        assert self.run_nonce and self.script
        return self.fields | {'run': 'yes', '_wpnonce': self.run_nonce}


def readers(start, end):
    return [f'reader{i}@example.org' for i in range(start + 1, end + 1)]


def step(form, state=None, size=12, **kw):
    response = request(fields=form, state=state, size=size, **kw)
    assert response['status'] == 200, response['body'][:300]
    assert response['headers']['content-type'].startswith('application/json')
    assert 'no-store' in response['headers']['cache-control']
    assert '@' not in response['body'] and '@' not in response['state']['record']
    data = json.loads(response['body'])
    results = response['state']['results']
    assert data['accepted'] == results.count('accepted')
    assert data['total'] == size == len(results)
    assert data['next'] is not None if data['status'] == 'more' else data['next'] is None and 'nonce' not in data
    if data['status'] == 'more':
        assert data['nonce'] != form['_wpnonce'] and data['next'] != form['binding']
        assert set(results) == {'accepted', 'waiting'}
    return data, response['state'], response['calls']


def follow(form, data):
    assert data['status'] == 'more'
    return form | {'binding': data['next'], '_wpnonce': data['nonce']}


def reject(form, state=None, size=12, **kw):
    r = request(fields=form, state=state, size=size, **kw)
    assert r['status'] in (403, 409) and not r['calls'], (kw, r)
    assert r['state']['record'] == (state or {}).get('record')
    assert '@' not in r['body']


def run():
    tested = []

    def check(condition, name):
        assert condition, name
        tested.append(name)
        print('PASS', name)

    for n in (1, 1001):
        bad = request(size=n)
        check(bad['status'] == 409 and not bad['calls'], f'Invalid size {n} blocked')
    for n in (2, 5):
        review = Review(request(size=n))
        r = request(fields=review.fields, size=n)
        check(not review.script and r['status'] == 303 and r['calls'] == readers(0, n),
              f'One batch of {n} keeps the script-free confirmation')
    for size in (6, 11, 20):
        review = Review(request(size=size))
        fields, state, calls = review.automatic(), None, []
        while True:
            data, state, batch = step(fields, state, size=size)
            assert batch == readers(len(calls), min(size, len(calls) + 5))
            calls += batch
            assert data['accepted'] == len(calls)
            reject(fields, state, size=size)
            if len(calls) == size:
                break
            fields = follow(fields, data)
        check(calls == readers(0, size) and data['status'] == 'complete' and len(state['times']) == size,
              f'{size} ordered handoffs, one authorization, no repeats or extra readers')
        check(request(size=size, state=state)['status'] == 409, f'Completed group of {size} stays closed')

    # Exercise high recipient ordinals, four quota pauses, consent changes, and an expired review.
    pool = {'size': 100, 'audience': 1000}
    fields = Review(request(**pool)).automatic()
    assert len(fields['binding'].split('.')) == 100
    calls, state, now, proofs = [], None, NOW, set()
    for end in range(5, 101, 5):
        data, state, batch = step(fields, state, time=now, **pool)
        assert batch == readers(end-5, end) and data['accepted'] == end
        calls.extend(batch)
        assert 768 < len(state['record']) <= 2048
        assert json.loads(state['record'][65:])['positions'] == list(range(1000, 900, -1))
        if end in (5, 100):
            audit = request(audit=True, state=state, time=now, **pool)
            info = json.loads(audit['body'])
            assert not audit['calls'] and audit['state'] == state and '@' not in audit['body']
            assert info['summary']['results'] == ['accepted']*end + ['waiting']*(100-end)
            assert set(info['summary']) == {'status','started','finished','results'}
            assert len(info['proof']) == 64
            proofs.add(info['proof'])
        if end == 100:
            break
        fields = follow(fields, data)
        assert data['wait'] == (60 if end % 20 == 0 else 0)
        now += data['wait']
        if end == 20:
            reject(fields, state, time=now-1, **pool)
            reject(fields, state, time=now, case='consent', **pool)
            _, interrupted, actual = step(fields, state, time=now, case='withdraw', **pool)
            assert actual == readers(20, 21) and interrupted['results'] == ['accepted']*21 + ['stopped'] + ['waiting']*78
            assert request(state=interrupted, time=now, **pool)['status'] == 409
            check(True, 'Consent is rechecked after the 20th handoff and a mid-batch withdrawal closes that run')
        if end == 40:
            now += 601
            reject(fields, state, time=now, **pool)
            fields = Review(request(state=state, time=now, **pool)).automatic()
            check(int(fields['issued']) == now, 'Expired confirmation requires a fresh review at 40 of 100')
    check(calls == readers(0,100) and data['status'] == 'complete' and len(state['times']) == 100,
          '100 ordered handoffs from a selection of 1,000, with site limits and no duplicate after reopening')
    check(len(proofs) == 2, 'Signed rows above 768 bytes retain accurate summaries and distinct restore proofs')
    reject(fields, state, time=now, **pool)
    assert request(state=state, time=now, **pool)['status'] == 409
    damaged = state | {'record':state['record'].ljust(16385)}
    assert request(state=damaged, time=now, **pool)['status'] == 409
    audit = request(audit=True, state=damaged, time=now, **pool)
    check(json.loads(audit['body']) == {'summary':None,'proof':None} and not audit['calls'],
          'An oversized record cannot be reopened, reported as successful or used in a restore proof')

    review = Review(request())
    form = review.automatic()
    for name, fields in {
        'No acknowledgement': {k:v for k,v in form.items() if k != 'ack'},
        'Changed order': form | {'binding': '.'.join(reversed(form['binding'].split('.')))},
        'Extra recipient': form | {'email': 'someone@example.org'},
        'Manual nonce in automatic mode': review.fields | {'run': 'yes'},
        'Automatic nonce in manual mode': review.fields | {'_wpnonce': review.run_nonce},
        'Different issue time': form | {'issued': str(NOW+1)},
        'Invalid run marker': form | {'run': 'no'},
    }.items():
        reject(fields)
        check(True, name + ' blocked')
    reject(form, method='GET')
    check(True, 'GET blocked')

    first, state, calls = step(form)
    second = follow(form, first)
    check(calls == readers(0,5) and first['wait'] == 0, 'Fresh confirmation returns a single continuation')
    for key in ('actor','session','permissions','restore','expired','revision','consent','full'):
        reject(second, state, case=key)
        check(True, f'Cannot advance after {key}')
    reject(form, state)
    reject(second)
    reject(second | {'_wpnonce':form['_wpnonce']}, state)
    check(True, 'No replay, skipping ahead or mixing successive tokens')
    # A second review may use the waiting suffix only. Its first batch supersedes the original token.
    another = Review(request(state=state))
    result, newer, calls = step(another.automatic(), state)
    reject(second, newer)
    check(calls == readers(5,10) and result['accepted'] == 10, 'Competing review never repeats a copy')
    r = request(fields=review.fields)
    reject(form, r['state'], case='expired')
    check(r['status'] == 303 and r['calls'] == readers(0,5) and r['state']['results'].count('waiting') == 7,
          'No-script form sends one batch only')

    for key, expected in [('lost','uncertain'),('fault','rejected'),('write','pending'),('withdraw','stopped')]:
        outcome, interrupted, calls = step(second, state, case=key)
        assert outcome['status'] == 'stopped' and calls == readers(5,6)
        prefix = 6 if key == 'withdraw' else 5
        assert interrupted['results'] == ['accepted']*prefix + [expected] + ['waiting']*(11-prefix)
        reject(second, interrupted)
        check(request(state=interrupted)['status'] == 409, f'{key} blocks further delivery without a retry')
    for key, number in [('throttle',5),('limit',3),('slow',1)]:
        outcome, partial, calls = step(form, case=key)
        assert outcome['wait'] == (0 if key == 'slow' else 59)
        assert calls == readers(0,number) and outcome['status'] == 'more'
        fields = follow(form, outcome)
        if outcome['wait']:
            reject(fields, partial, time=NOW+58)
        after, _, calls = step(fields, partial, time=NOW+61)
        check(calls == readers(number,number+5) and after['accepted'] == number+5,
              f'{key} respects the window and continues from the first untouched copy')
    near, _, _ = step(form, case='limit', time=NOW+550)
    check(near['status'] == 'paused', 'No continuation if the wait exceeds the original ten-minute window')
    if len(sys.argv) > 1:
        prior = Path(sys.argv[1]).resolve()
        header = (prior/'yt-news.php').read_text()
        version = re.search(r'^\s*\*\s*Version:\s*(\S+)\s*$', header, re.M)
        versions = {f'0.1.0-alpha.{v}': f'Alpha {v}' for v in range(111, 132)}
        versions['1.0.0-rc.1'] = 'RC1'
        versions['1.0.0-rc.2'] = 'RC2'
        versions['1.0.0-rc.3'] = 'RC3'
        versions['1.0.0-rc.4'] = 'RC4'
        versions['1.0.0-rc.5'] = 'RC5'
        versions['1.0.0-rc.6'] = 'RC6'
        versions['1.0.0-rc.7'] = 'RC7'
        if not version or version[1] not in versions:
            raise SystemExit('Unexpected source for the group upgrade test')
        label = versions[version[1]]
        with TemporaryDirectory() as tmp:
            root = Path(tmp)
            fixture = root/'tests/editor/group-run-fixture.php'
            fixture.parent.mkdir(parents=True)
            shutil.copy2(HERE/'group-run-fixture.php', fixture)
            shutil.copytree(prior, root/'yt-news')
            mapped = os.environ.get('PHP_FILES')
            if mapped:
                os.environ['PHP_FILES'] = mapped + os.pathsep + str(root/'yt-news')
            try:
                prior_review = Review(request(fixture=fixture))
                previous = prior_review.fields
                old = request(fixture=fixture, fields=previous)
                assert old['calls'] == readers(0, 5) and old['status'] == 303
                before = old['state']
                left = Review(request(fixture=fixture, state=before))
                stale = left.fields
            finally:
                if mapped:
                    os.environ['PHP_FILES'] = mapped
        reject(previous)
        reject(stale, before)
        if version[1] != '0.1.0-alpha.111':
            reject(prior_review.automatic())
            reject(left.automatic(), before)
        check(True, f'{label} first and remaining confirmations are invalidated')
        fresh = Review(request(state=before))
        data, saved, calls = step(fresh.automatic(), before)
        end, saved, remaining = step(follow(fresh.automatic(), data), saved)
        check(calls + remaining == readers(5, 12) and end['status'] == 'complete'
              and len(saved['times']) == 12, f'{label} results survive upgrade with no duplicate handoffs')
    print(f'{len(tested)} isolated cases passed')


if __name__ == '__main__':
    if not __debug__:
        raise SystemExit('Run with assertions enabled')
    run()
