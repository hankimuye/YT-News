"""Isolated group delivery checks. Requires PHP 8.3+ and the plugin source tree, no database or mail server."""
from html.parser import HTMLParser
import json
import os
from pathlib import Path
import shutil
import sys
from tempfile import TemporaryDirectory
import subprocess

HERE = Path(__file__).resolve().parent
NOW = 1800000000


def request(*, fixture=HERE / 'group-run-fixture.php', **params):
    proc = subprocess.run([os.getenv('YT_NEWS_PHP', 'php'), str(fixture)],
                          input=json.dumps(params), capture_output=True, text=True, timeout=20)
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

    for n in (1, 21):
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
        version = next(v for v in (111,112) if f'Version: 0.1.0-alpha.{v}' in header)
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
        if version == 112:
            reject(prior_review.automatic())
            reject(left.automatic(), before)
        check(True, f'Alpha {version} first and remaining confirmations are invalidated')
        fresh = Review(request(state=before))
        data, saved, calls = step(fresh.automatic(), before)
        end, saved, remaining = step(follow(fresh.automatic(), data), saved)
        check(calls + remaining == readers(5, 12) and end['status'] == 'complete'
              and len(saved['times']) == 12, f'Alpha {version} results survive upgrade with no duplicate handoffs')
    print(f'{len(tested)} isolated cases passed')


if __name__ == '__main__':
    if not __debug__:
        raise SystemExit('Run with assertions enabled')
    run()
