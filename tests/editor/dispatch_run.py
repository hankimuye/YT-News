"""Offline scheduled-delivery tests against the actual admin handlers and worker.

Run from the checkout root with Python 3.9+ and PHP CLI 8.3+ or set YT_NEWS_PHP.
Use --capacity or --safety for just one suite. A fresh PHP process receives each
POST and callback. WordPress, consent/approval storage and the mail service are
test doubles. Only the signed delivery row, budget and cron events persist.
"""
from datetime import datetime, timezone
from html.parser import HTMLParser
import json
import re
import sys

from group_run import NOW, readers, request

SCHEDULE = 'yt-news-schedule-dispatch'
CONTROL = 'yt-news-dispatch-'
GROUP = 'yt-news-send-group'
SINGLE = 'yt-news-send-single'
passed = []


class Forms(HTMLParser):
    def __init__(self, body):
        super().__init__()
        self.forms = {}
        self.current = None
        self.start_choices = []
        self.feed(body)
        self.close()
        assert self.current is None

    def handle_starttag(self, tag, attrs):
        a = dict(attrs)
        if tag == 'form':
            assert self.current is None and a['method'].lower() == 'post'
            assert a['action'] == 'https://example.invalid/wp-admin/admin-post.php'
            self.current = a['id']
            assert self.current not in self.forms
            self.forms[self.current] = {}
        elif tag == 'input' and self.current and a.get('name'):
            if a['name'] == 'ack':
                assert a['type'] == 'checkbox' and 'required' in a and 'checked' not in a
            if a['name'] == 'local':
                assert a['type'] == 'datetime-local' and a['step'] == '60'
            if a.get('type') != 'radio' or 'checked' in a:
                self.forms[self.current][a['name']] = a.get('value','')
        elif tag == 'select' and self.current == SCHEDULE:
            assert a['name']=='when' and 'required' in a
        elif tag == 'option' and self.current == SCHEDULE:
            assert 'selected' not in a
            self.start_choices.append(a['value'])

    def handle_endtag(self, tag):
        if tag == 'form':
            assert self.current and '_wpnonce' in self.forms[self.current]
            if self.current == SCHEDULE:
                assert self.start_choices == ['', 'now', 'later']
                assert self.forms[SCHEDULE]['local']==''
            self.current = None


def check(ok, name):
    assert ok, name
    passed.append(name)
    print('PASS', name, flush=True)


def run(mode, size, state=None, now=NOW, **kw):
    r = request(dispatch=mode, size=size, state=state, time=now, **kw)
    assert '@' not in json.dumps([r['state'],r['headers']])
    if mode not in ('review','lookup'):
        assert '@' not in r['body'], r['body'][:160]
    if mode != 'tick':
        assert not r['calls'], mode
    assert len(r['requests']) == len(r['calls'])
    return r


def record(state):
    row = state['record']
    assert row and row[64] == '.'
    data = json.loads(row[65:])
    assert data['status'] == 'dispatch' and data['results'] == state['results']
    return data


def review(size, **kwargs):
    r = run('review',size,**kwargs)
    assert r['status'] == 200 and r['state']['record'] is None and not r['state']['events']
    forms = Forms(r['body']).forms
    target = forms[SCHEDULE]
    assert target['action'] == 'yt_news_schedule_dispatch' and target['ack'] == 'yes'
    assert '@' not in json.dumps(target)
    assert len(target['binding'].split('.')) == size
    return target | {'when':'now'}, forms[SINGLE if size == 1 else GROUP]


def submit(size, fields, state=None, now=NOW, denied=False, **kwargs):
    reply = run('post',size,state,now,fields=fields,**kwargs)
    if denied:
        assert reply['status'] in (403,409,422), (reply['status'],reply['body'][:160])
        if state is None:
            assert not reply['state']['record'] and not reply['state']['events']
        else:
            assert reply['state'] == state
    else:
        assert reply['status'] == 303 and 'location' in reply['headers'], (reply['status'],reply['body'][:160])
    return reply['state']


def event(state):
    one, = state['events']
    assert one['interval'] == 60
    assert one['args'][1] == record(state)['generation']
    assert len(one['args']) == 3 and one['args'][2] == 1
    return one


def panel(size,state,now=NOW,**kwargs):
    reply = run('panel',size,state,now,method='GET',**kwargs)
    assert reply['state'] == state and reply['status'] == 200
    return Forms(reply['body']).forms


def tick(size,state,now,**kwargs):
    reply = run('tick',size,state,now,method='GET',**kwargs)
    assert reply['status'] == 200 and not reply['body'], reply['body'][:160]
    return reply['state'],reply['calls'],reply['requests']


def capacity():
    size = 1000
    fields, manual = review(size)
    due = NOW + 3600
    local = datetime.fromtimestamp(due,timezone.utc).strftime('%Y-%m-%dT%H:%M')
    fields |= {'when':'later','local':local}
    state = submit(size,fields)
    row = record(state)
    assert row['state'] == 'queued' and row['due'] == due
    assert row['positions'] == list(range(size,0,-1)) and state['results'] == ['waiting']*size
    assert not state['times'] and event(state)['timestamp'] == due
    check(tick(size,state,due-1)[0:2] == (state,[]), 'Scheduling 1,000 copies cannot send early or consume a slot')
    submit(size,fields,state,denied=True)
    submit(size,manual,state,denied=True)
    check(len(state['events']) == 1, 'Repeated scheduling and a competing manual confirmation both fail closed')

    received,requests,ledger = [],[],[]
    for turn in range(50):
        now = due + turn*60
        state, batch, ids = tick(size,state,now)
        received.extend(batch)
        requests.extend(ids)
        ledger.extend([now]*20)
        end = 20*(turn+1)
        assert batch == readers(end-20,end), (turn,len(batch),record(state)['state'],record(state)['reason'])
        assert state['times'] == ledger and state['results'] == ['accepted']*end + ['waiting']*(size-end)
        if turn != 49:
            assert record(state)['state'] == 'queued'
            event(state)
        if turn == 0:
            replay, calls, _ = tick(size,state,now)
            check(not calls and replay == state, 'Duplicate callback in the same minute never repeats a handoff')
        if end % 200 == 0:
            print(f'Background delivery {end} of 1,000',flush=True)
    check(received == readers(0,size) and len(set(requests)) == size,
          '50 background callbacks hand off 1,000 distinct copies in the reviewed order')
    check(len(state['times']) == 1000 and now - due == 2940,
          'Exactly 20 slots per minute and 1,000 in the hour are reserved')
    check(record(state)['state'] == 'complete' and not state['events'],
          'Completion retires its recurring event and keeps the signed results')
    audit = json.loads(run('audit',size,state,now,audit=True)['body'])
    assert set(audit['summary']) == {'started','finished','status','results','state','scheduled','due','attempts','reason'}
    check(audit['summary']['results'] == ['accepted']*1000 and len(audit['proof']) == 64,
          'All 1,000 final results remain readable without exposing send authority in the report')


def safety():
    size = 24
    fields, manual = review(size)
    for bad in (fields | {'_wpnonce':manual['_wpnonce']}, fields | {'emails':'other@example.org'},
                fields | {'binding':'.'.join(reversed(fields['binding'].split('.')))},
                {k:v for k,v in fields.items() if k!='ack'}, fields | {'zone':'Europe/Amsterdam'}):
        submit(size,bad,denied=True)
    submit(size,fields,denied=True,method='GET')
    submit(size,fields,denied=True,now=NOW+601)
    check(True, 'Only a timely acknowledged scheduling POST for the exact confirmed group is accepted')
    for bad_time in ('','2027-01-15T07:59','2027-02-29T12:00','2027-01-15T09:90'):
        submit(size,fields | {'when':'later','local':bad_time},denied=True)
    zone='Europe/Amsterdam'
    local,_ = review(size,zone=zone)
    for date in ('2027-03-28T02:30','2027-10-31T02:30'):
        submit(size,local | {'when':'later','local':date},zone=zone,denied=True)
    scheduled = submit(size,local | {'when':'later','local':'2027-01-15T10:00'},zone=zone)
    check(event(scheduled)['timestamp'] == NOW+3600, 'Site time converts to UTC. Past, invalid and ambiguous local minutes fail')
    submit(size,fields,denied=True,case='no_cron')
    check(True, 'A failed scheduler registration leaves no active send')

    queued = submit(size,fields)
    entry = event(queued)
    due = entry['timestamp']
    assert 'more than five minutes late' not in run('panel',size,queued,due+300)['body']
    delayed = run('panel',size,queued,due+301)
    check('more than five minutes late' in delayed['body'] and 'Original start time' in delayed['body']
          and delayed['state']==queued, 'Overdue notice retains the confirmed start and does not send')
    for case in ('outside','logged_in','busy'):
        future, calls, _ = tick(size,queued,due,case=case)
        assert not calls and future['record'] == queued['record'] and not future['times']
    for case in ('permissions','deleted','demoted','restore','guard','changed','consent','revision','issuer','running'):
        future, calls, _ = tick(size,queued,due,case=case)
        assert not calls and not future['times'],case
    check(True, 'Worker requires anonymous cron, ownership, original administrator, sender, consent and restore state')
    for args in ([entry['args'][0],'0'*64,1], [entry['args'][0],entry['args'][1],2]):
        future,calls,_ = tick(size,queued,due,args=args)
        assert not calls and not future['times']
    corrupt = queued | {'record':('a' if queued['record'][0]!='a' else 'b')+queued['record'][1:]}
    assert not tick(size,corrupt,due)[1]
    late,calls,_ = tick(size,queued,due+86401)
    check(not calls and not late['times'], 'Changed event identities, damaged signatures and stale jobs cannot deliver')

    first,calls,_ = tick(size,queued,due)
    assert calls == readers(0,20)
    controls = panel(size,first,due)
    lookup = controls['yt-news-group-results']
    report = run('lookup',size,first,due,fields=lookup)
    assert report['status'] == 200 and report['state'] == first
    assert 'no-store' in report['headers']['cache-control'] and report['headers']['referrer-policy']=='no-referrer'
    assert re.findall(r'<bdi>([^<]+)</bdi>',report['body'])==readers(0,size)
    assert re.findall(r'data-delivery-status="(\w+)"',report['body'])==first['results']
    submit(size,lookup,first,due,denied=True,method='GET')
    submit(size,lookup,first,due,denied=True,case='consent')
    pause = controls[CONTROL+'pause']
    paused = submit(size,pause,first,due)
    submit(size,lookup,paused,due,denied=True)
    check(True, 'Private recipient lookup requires a POST tied to the current results and consent')
    assert record(paused)['state'] == 'paused' and not paused['events']
    submit(size,pause,paused,due,denied=True)
    assert not tick(size,paused,due+60,args=entry['args'])[1]
    resume = panel(size,paused,due)[CONTROL+'resume']
    submit(size,{k:v for k,v in resume.items() if k!='ack'},paused,due,denied=True)
    submit(size,resume,paused,due,denied=True,case='actor')
    resumed = submit(size,resume,paused,due+61)
    assert event(resumed)['args'] != entry['args']
    assert not tick(size,resumed,due+62,args=entry['args'])[1]
    done,calls,_ = tick(size,resumed,max(event(resumed)['timestamp'],due+62))
    check(calls == readers(20,24) and record(done)['state']=='complete' and not done['events'],
          'Pause and explicit resume rotate authority and leave 20 earlier copies untouched')
    cancel = controls[CONTROL+'cancel']
    submit(size,{k:v for k,v in cancel.items() if k!='ack'},first,due,denied=True)
    cancelled = submit(size,cancel,first,due)
    assert record(cancelled)['state']=='cancelled' and not cancelled['events']
    assert not tick(size,cancelled,due+61,args=entry['args'])[1]
    submit(size,fields,cancelled,due+61,denied=True)
    check(cancelled['results'].count('accepted') == 20,'Cancellation is final and preserves accepted results')

    revoked = run('deactivate',size,queued)['state']
    assert not revoked['events']
    restored = revoked | {'events':queued['events']}
    check(not tick(size,restored,due,args=entry['args'])[1], 'Deactivation invalidates old work even if a callback reappears')

    for case in ('lost','crash','write'):
        unsafe,calls,_ = tick(size,queued,due,case=case)
        assert calls == readers(0,1) and len(unsafe['times'])==1,case
        assert unsafe['results'][0] in ('pending','uncertain')
        after,calls,_ = tick(size,unsafe,due+60,args=entry['args'])
        assert not calls and after['times']==unsafe['times']
        assert record(after)['state']=='held' and after['results'][0]=='uncertain' and not after['events']
        assert CONTROL+'resume' not in panel(size,after,due+60)
        check(True, f'No automatic repeat or manual resume after {case} leaves an unknown outcome')
    interrupted,calls,_ = tick(size,first,due+60,case='crash')
    assert calls == readers(20,21) and interrupted['results'][20]=='pending'
    held,calls,_ = tick(size,interrupted,due+120)
    check(not calls and not held['events'] and held['results']==['accepted']*20+['uncertain']+['waiting']*3,
          'An interrupted later batch preserves prior results and holds every untouched copy')
    limited,calls,_ = tick(size,queued,due,case='limit')
    check(calls == readers(0,3) and len(limited['times'])==20, 'Only the three available slots are used')
    hour = [due - 60*(50-i//20) for i in range(1000)]
    for ledger,wait in (([due-1]*20,59),(hour,600)):
        full,calls,_ = tick(size,queued | {'times':ledger},due)
        assert not calls and full['times']==ledger and record(full)['due']==due+wait
        assert not tick(size,full,due+wait-1)[1]
        next_tick = due + ((wait+59)//60)*60
        released,calls,_ = tick(size,full,next_tick)
        assert calls==readers(0,20) and released['times'][-20:]==[next_tick]*20
    check(True, 'Full minute and hour windows defer without claiming any copies until slots reopen')
    for case,slots in (('skip',19),('late_skip',20)):
        skipped,calls,_ = tick(size,queued,due,case=case)
        assert calls==readers(0,1)+readers(2,20) and skipped['results'][1]=='skipped'
        assert len(skipped['times'])==slots
    check(True, 'Full withdrawal skips one reader and retains only previously reserved mail slots')
    for case in ('withdraw','narrow'):
        changed,calls,_ = tick(size,queued,due,case=case)
        assert calls==readers(0,1) and changed['results'][1]=='stopped' and record(changed)['state']=='held',case
    check(True, 'Unknown eligibility or fewer consented lists during mailer setup blocks that handoff')
    failed,calls,_ = tick(size,queued,due,case='first_rejected')
    check(failed['results'][:2] == ['rejected','accepted'] and calls.count(readers(0,1)[0])==1,
          'A permanent rejection is recorded once and the next reader can proceed')

    one, _ = review(1)
    initial = submit(1,one)
    start = event(initial)['timestamp']
    waiting,calls,ids = tick(1,initial,start,case='transient')
    assert calls == readers(0,1) and record(waiting)['due'] == start+300
    assert not tick(1,waiting,start+299)[1]
    retry,calls,again = tick(1,waiting,start+300,case='transient')
    assert calls == readers(0,1) and record(retry)['due'] == start+2100 and not tick(1,retry,start+2099)[1]
    final,calls,last = tick(1,retry,start+2100,case='transient')
    check(calls == readers(0,1) and ids==again==last and len(final['times'])==3 and
          final['results']==['rejected'] and not final['events'],
          'A definite transient failure retries after five and thirty minutes, then stops')
    pause = panel(1,waiting,start)[CONTROL+'pause']
    paused = submit(1,pause,waiting,start)
    resume = panel(1,paused,start)[CONTROL+'resume']
    resumed = submit(1,resume,paused,start+60)
    assert event(resumed)['args']!=event(waiting)['args'] and record(resumed)['attempts']==1
    assert record(resumed)['due']==start+300 and not tick(1,resumed,start+299)[1]
    recovered,calls,again = tick(1,resumed,start+300)
    check(calls == readers(0,1) and ids==again and recovered['results']==['accepted'] and not recovered['events'],
          'Pause and resume preserve the retry delay, attempt count and original message identity')


if __name__ == '__main__':
    if not __debug__ or sys.argv[1:] not in ([],['--capacity'],['--safety']):
        raise SystemExit('python3 tests/editor/dispatch_run.py [--capacity|--safety]')
    if '--safety' not in sys.argv:
        capacity()
    if '--capacity' not in sys.argv:
        safety()
    print(f'{len(passed)} scheduled delivery cases passed')
