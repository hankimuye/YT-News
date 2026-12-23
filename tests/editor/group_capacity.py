"""Simulate a fresh 1,000-person selection through the final accepted copy.

Run with Python 3.9+ and PHP CLI 8.3+. No network or real waiting. Each request
gets a new PHP process and the prior fixture's stored state. Approval and queue
services are doubles, but the plugin performs the guided review, site budget
reservations, confirmation, per-recipient authorization and result storage.
"""
import json

from group_run import NOW, follow, readers, request, step
from saved_selection import START, blocked, confirmation, post, progress, start

SIZE = 1000


def check(condition, name):
    assert condition, name
    print('PASS', name, flush=True)


def audit(state, now):
    reply = request(saved=True, size=SIZE, state=state, audit=True, time=now)
    assert reply['status'] == 200 and not reply['calls'] and reply['state'] == state
    assert '@' not in reply['body']
    result = json.loads(reply['body'])
    assert set(result['summary']) == {'status', 'started', 'finished', 'results'}
    assert result['summary']['results'] == state['results'] and len(result['proof']) == 64
    return result['proof']


def run():
    forms, state = start(SIZE, new=True)
    first = fields = forms[START]
    expected = sorted(readers(0, SIZE), key=str.casefold)
    ledger = []
    for index in range(50):
        now = NOW + 60 * index
        reply = post(SIZE, fields, state, time=now, new=index == 0)
        fields = progress(reply, SIZE, (index + 1) * 20)
        state = reply['state']
        ledger.extend([now] * 20)
        assert state['approval'] == first['request_id'] and state['times'] == ledger
        assert len(set(fields['choice'].split('.'))) == SIZE
    check(state['checked'] == SIZE, '50 preparation rounds check 1,000 saved recipients without sending')
    # The last minute reopens at 3,000 seconds but the first hourly slot only at 3,600.
    assert now == NOW + 2940
    for early in (now + 60, NOW + 3599):
        waiting = post(SIZE, fields, state, time=early)
        assert progress(waiting, SIZE, SIZE) == fields and waiting['state'] == state
    now = NOW + 3600
    review = post(SIZE, fields, state, time=now)
    original = fields = confirmation(review, expected)
    check(int(fields['issued']) == now and state == review['state'],
          'Hourly limit holds the review until the first slot opens 660 seconds after the last checks')
    blocked(SIZE, fields, state, time=now + 601)
    blocked(SIZE, {k:v for k,v in fields.items() if k != 'ack'}, state, time=now)
    check(len(set(fields['binding'].split('.'))) == SIZE,
          'The private review binds all 1,000 addresses in order and still requires timely confirmation')

    calls = []
    proofs = set()
    positions = [SIZE + 1 - int(address[6:address.index('@')]) for address in expected]
    for sent in range(0, SIZE, 5):
        if sent == 995:
            # Fork the stored state to test stopped runs independently of the successful path.
            for case in ('consent', 'session', 'restore', 'expired'):
                blocked(SIZE, fields, state, time=now, case=case)
            stopped, interrupted, tried = step(fields, state, size=SIZE, saved=True, time=now, case='withdraw')
            assert stopped['status'] == 'stopped' and tried == expected[995:996]
            assert interrupted['results'] == ['accepted'] * 996 + ['stopped'] + ['waiting'] * 3
            blocked(SIZE, fields, interrupted, time=now)
            check(interrupted['record'] != state['record'],
                  'After 995 copies, stale continuations fail and a withdrawal at 997 stops that run')
        data, state, batch = step(fields, state, size=SIZE, saved=True, time=now)
        assert batch == expected[sent:sent+5] and data['accepted'] == sent + 5
        calls.extend(batch)
        assert state['results'] == ['accepted'] * len(calls) + ['waiting'] * (SIZE - len(calls))
        row = json.loads(state['record'][65:])
        assert row['positions'] == positions and row['request'] == original['request']
        assert len(state['record']) <= 16384 and '@' not in json.dumps(state)
        ledger.extend([now] * 5)
        hour = [t for t in ledger if t > now - 3600]
        minute = [t for t in hour if t > now - 60]
        assert state['times'] == hour and len(hour) <= 1000 and len(minute) <= 20
        if len(calls) in (5, 500, 1000):
            blocked(SIZE, fields, state, time=now)
            proofs.add(audit(state, now))
        if len(calls) % 100 == 0:
            print(f'{len(calls)} copies accepted at simulated T+{now - NOW}s', flush=True)
        if len(calls) == SIZE:
            break
        wait = max(minute[0] + 60 - now if len(minute) == 20 else 0,
                   hour[0] + 3600 - now if len(hour) == 1000 else 0)
        assert data['wait'] == wait
        fields = follow(fields, data)
        # Whole-second model of the controller's backoff and 1.8-second inter-batch delay.
        now += wait + 1 if wait else 2

    check(data['status'] == 'complete' and calls == expected and len(set(calls)) == SIZE,
          '200 batches of five reach all 1,000 recipients exactly once in the reviewed order')
    check(len(ledger) == 2000 and state['times'] == ledger[SIZE:] and now - NOW > 4200,
          'All reservations respect both rolling limits across the hour boundary and beyond ten minutes')
    check(len(proofs) == 3 and 2048 < len(state['record']) <= 16384,
          f'Restore proofs and private summaries track the signed record through {len(state["record"])} bytes')
    blocked(SIZE, original, state, time=now)
    blocked(SIZE, first, state, time=now)
    closed = request(size=SIZE, state=state, time=now + 3600)
    check(closed['status'] == 409 and not closed['calls'] and closed['state']['record'] == state['record'],
          'A completed mailing remains closed after the site allowance fully recovers')


if __name__ == '__main__':
    if not __debug__:
        raise SystemExit('Run with assertions enabled')
    run()
