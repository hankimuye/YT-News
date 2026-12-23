"""Verify the two independent deadlines for a long confirmed group run.

The local fixture advances a simulated clock and records each handoff in memory.
Run at the repository root with PHP CLI 8.3+ on PATH or set YT_NEWS_PHP.
"""
from group_run import NOW, Review, follow, readers, reject, request, step

SIZE = 1000


def run():
    review = Review(request(size=SIZE))
    original = current = review.automatic()
    reject(original, size=SIZE, time=NOW + 601)
    reject(review.fields, size=SIZE, time=NOW + 601)
    print('PASS A 1,000-person mailing still requires its first confirmation within ten minutes')

    state = None
    # A slow, active run can keep advancing, even after the original ten minutes.
    for batch in range(1, 13):
        now = NOW + batch * 599
        data, state, calls = step(current, state, size=SIZE, time=now)
        assert calls == readers((batch-1)*5, batch*5) and data['accepted'] == batch * 5
        assert data['wait'] == 0
        current = follow(current, data)
        if batch == 2:
            reject(current, state, size=SIZE, time=now + 601)
            print('PASS A continuation expires after ten minutes without another accepted batch')

    assert now == NOW + 7188
    reject(current, state, size=SIZE, time=NOW + 7201)
    assert state['results'] == ['accepted'] * 60 + ['waiting'] * 940
    print('PASS The original two-hour limit holds even 13 seconds after the last completed batch')

    # A separate branch exactly before the cap should finish its batch without promising another.
    data, paused, calls = step(current, state, size=SIZE, time=NOW + 7199)
    assert calls == readers(60, 65) and data['status'] == 'paused' and data['next'] is None
    assert paused['results'] == ['accepted'] * 65 + ['waiting'] * 935
    print('PASS No continuation is issued at the end of the automatic delivery window')

    now = NOW + 7201
    fresh = Review(request(size=SIZE, state=state, time=now)).automatic()
    assert int(fresh['issued']) == now and fresh['request'] != original['request']
    reject(fresh, state, size=SIZE, time=now + 601)
    data, resumed, calls = step(fresh, state, size=SIZE, time=now)
    assert calls == readers(60, 65) and data['accepted'] == 65
    assert resumed['results'] == ['accepted'] * 65 + ['waiting'] * 935
    reject(current, resumed, size=SIZE, time=now)
    assert data['status'] == 'more' and data['next']
    print('PASS Fresh confirmation resumes at 61, skipping all 60 accepted recipients')
    print('5 long-run expiry cases passed')


if __name__ == '__main__':
    if not __debug__:
        raise SystemExit('Run with assertions enabled')
    run()
