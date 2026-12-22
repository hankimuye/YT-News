"""Reservation failures, interrupted handoffs and concurrent sends in isolated WordPress only."""
from concurrent.futures import ThreadPoolExecutor
import json
import os
from pathlib import Path
from runpy import run_path
import sys
import time

from audience import run
from opt_in_site import OptInSite
from rehearsal import args
from roundtrip import check

h = run_path(str(Path(__file__).with_name('newsletter-single.py')))
post, record, usage = h['post'], h['record'], h['usage']
state, denied = h['state'], h['denied']


def fail_write(verb):
    """Both writes include a WHERE clause. Force zero affected rows without a database error."""
    assert verb in ('INSERT INTO', 'UPDATE')
    return r"""
        add_filter('query',static function($sql) {
            return str_starts_with($sql,'VERB ') && str_contains($sql,"'yt_news_single_v1_")
                ? $sql.' AND 0=1' : $sql;
        });
    """.replace('VERB', verb)


# Corrupt just the second locked queue read, after the intent and its charge commit.
# A stopped delivery must never be handed off, nor should it permit an automatic retry.
AFTER_INTENT = r"""
    add_filter('query',static function($sql) {
        static $insert=false,$committed=false;
        if (str_starts_with($sql,'INSERT INTO ') && str_contains($sql,"'yt_news_single_v1_")) $insert=true;
        if ($insert && $sql==='COMMIT') $committed=true;
        if ($committed && str_starts_with($sql,'SELECT campaign_id,ordinal,state,scope_mask,checked_at,seal')
            && str_contains($sql,'yt_news_newsletter_queue')) {
            return str_replace('checked_at,seal','checked_at,REPEAT(0,64) AS seal',$sql);
        }
        return $sql;
    });
"""


def history(site, data, send, location, expected):
    row = record(site, data)
    assert row['status'] == expected and row['request'] == send['request']
    assert row['finished'] == (0 if expected == 'pending' else site.now)
    after = state(site)
    denied(site, send, 409)
    history = h['ready']['screen'](site, data, location)
    assert h['status'](history, expected) and state(site) == after
    assert not h['worker']['events'](site)


def another(site, source):
    # Each outcome consumes one mailing. Keep the same two confirmed readers and shared site budget.
    approval = h['approval']
    campaign, draft = approval['mailing'](site)
    data = source | {'campaign':campaign, 'draft':draft}
    data['selection'] = approval['save'](site, campaign, data['lists'], expected=2)
    fields = approval['form'](site, data)
    assert approval['posted_to_review'](approval['post'](site, fields), data)
    data['digest'] = fields['digest']
    assert h['ready']['call'](site, data, 'prepare')
    h['finish'](site, data, 2)
    return data


def faults(site, data, mode):
    fields = h['readiness'](site, data)
    send = h['review'](site, fields, data['first']['email'])
    initial = state(site)
    used = usage(site)['hour']
    if mode == 'stopped':
        denied(site, send, 409, early=fail_write('INSERT INTO'))
        check(state(site) == initial and not record(site, data),
              'A failed intent insert rolls back its site allowance and never calls WordPress mail')
        reply, calls = post(site, send, early=AFTER_INTENT)
        assert not calls
        expected = 'stopped'
    elif mode == 'write':
        reply, calls = post(site, send, early=fail_write('UPDATE'))
        expected = 'pending'
    else:
        assert mode in ('lost','failure')
        reply, calls = post(site, send, case=mode)
        expected = 'uncertain'
    assert h['redirected'](reply, data)
    assert len(calls) == (0 if mode == 'stopped' else 1)
    if calls:
        h['inspect'](calls[0], data, 'first')
    history(site, data, send, reply.location, expected)
    check(usage(site)['hour'] == used+1 and h['approval']['storage'](site) == initial[0],
          f'{mode} leaves one charged {expected} record, no retry, and the original approval and queue')
    if mode == 'write':
        damaged(site, data, send, fields, reply.location)


def damaged(site, data, send, fields, location):
    """A changed status without a matching seal must never appear accepted or unused."""
    assert run(site, args(h['PREFIX']+data['campaign']) + r"""
        echo json_encode($wpdb->query($wpdb->prepare(
            "UPDATE %i SET option_value=REPLACE(option_value,'pending','accepted') WHERE option_name=%s",
            $wpdb->options,$args[0]))===1);
    """)
    before = state(site)
    denied(site, send, 409)
    denied(site, fields | {'email':data['first']['email']}, 409)
    doc = h['ready']['screen'](site, data, location)
    check(h['status'](doc, 'invalid') and state(site) == before,
          'An altered receipt blocks both forms and shows an unverifiable result without rewriting it')


def overlap(site):
    data = h['setup'](site)
    fields = h['readiness'](site, data)
    first, second = [h['review'](site, fields, data[k]['email']) for k in ('first','fresh')]
    before = usage(site)['hour']
    # This recorder is already inside mail(), after commit. Pause it before returning acceptance.
    fixture = "define('TRIAL_CASE','overlap');" + h['CORE'].replace('8_000_000_000','35_000_000_000')
    waiting = site.work / 'waiting.json'
    with ThreadPoolExecutor(1) as pool:
        active = pool.submit(site.request, 'post', post=first, early=fixture)
        try:
            deadline = time.monotonic()+25
            while not waiting.exists() and not active.done() and time.monotonic() < deadline:
                time.sleep(.02)
            if active.done():
                active.result()
            assert waiting.exists(), 'The first process did not reach the private recorder'
            row = record(site, data)
            assert row['status'] == 'pending' and row['request'] == first['request']
            denied(site, second, (403,409))
            check(not active.done() and record(site, data) == row and usage(site)['hour'] == before+1,
                  'A second PHP request cannot claim another subscriber while the first handoff is pending')
        finally:
            (site.work/'resume').touch()
            reply = active.result()
    assert h['redirected'](reply, data)
    capture, = json.loads(waiting.read_text())
    h['inspect'](capture, data, 'first')
    history(site, data, first, reply.location, 'accepted')
    denied(site, second, 409)
    check(usage(site)['hour'] == before+1 and record(site, data)['request'] == first['request'],
          'Only the first submission finishes its own record and only its selected address reaches the recorder')
    return data


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) != 2 or os.getenv('YT_NEWS_DISPOSABLE') != 'yes':
        raise SystemExit('YT_NEWS_DISPOSABLE=yes python3 tests/editor/newsletter-single-faults.py CANDIDATE.zip')
    with OptInSite(plugin=sys.argv[1]) as site:
        source = overlap(site)
        for mode in ('stopped','lost','failure','write'):
            faults(site, another(site, source), mode)
