"""Small-group checks on disposable WordPress. Native mail and network access stay disabled."""
from html import unescape
import os
from pathlib import Path
from runpy import run_path
import sys
from urllib.parse import unquote_plus, urlencode, urlsplit
from uuid import uuid4

from audience import Document, SERVICE, URL, run
from opt_in_site import OptInSite, trial
from rehearsal import args
from roundtrip import check, param

guided = run_path(str(Path(__file__).with_name('newsletter-guided.py')))
single = guided['single']
approval, worker, ready = single['approval'], single['worker'], single['ready']
state, post, usage = single['state'], single['post'], single['usage']
rows, status = worker['rows'], ready['call']
REVIEW, CHECK = 'yt-news-review-group', 'yt-news-check-group'
READERS = ('person-', '20000000-0000-4000-8000-', 'yt_news_unsubscribe', 'yt_news_confirm_subscription')


def address(index):
    return f'person-{index:04d}@example.org'


def private(value, data, visible=()):
    decoded = unquote_plus(unescape(str(value)))
    for email in visible:
        decoded = decoded.replace(email, '')
    secrets = approval['private'](data) if 'tokens' in data else []
    return all(item not in decoded for item in (*READERS, *secrets))


def form(site, data, cursor=None):
    uri = URL + '&' + urlencode({'campaign':data['campaign'], **(cursor or {})})
    opened = site.request('admin', uri, early=single['CORE'],
                          after=SERVICE+r'(new \YTNews\CampaignAdmin($c))->screen();')
    assert opened.status == 200 and not opened.location
    assert private(opened.body, data) and private(opened.headers, data)
    doc = Document(opened.body)
    assert CHECK not in doc.forms and single['SEND'] not in doc.forms
    fields = doc.forms[REVIEW]
    assert fields['action'] == REVIEW.replace('-', '_') and fields['_wpnonce']
    assert fields['campaign'] == data['campaign'] and fields['digest'] == data['digest']
    assert (cursor or {}).items() <= fields.items()
    box, = [a for a in doc.all('textarea') if a.get('name') == 'emails' and a.get('id') == 'ytn-group-emails']
    assert 'required' in box and box['id'] in {a.get('for') for a in doc.all('label')}
    return fields


def reject(site, data, fields, code=403, **params):
    reply, calls = post(site, fields, **params)
    assert not calls and not reply.location and reply.status == code, (code, reply.status)
    assert private(reply.headers, data) and private(reply.body, data)
    assert '@example.org' not in unquote_plus(unescape(reply.body))
    assert not Document(reply.body).forms


def page(site, data, fields, visible):
    reply, calls = post(site, fields)
    assert not calls and reply.status == 200 and not reply.location, reply.status
    assert 'no-store' in str(reply.headers.get('cache-control'))
    assert 'no-referrer' in str(reply.headers.get('referrer-policy'))
    assert "default-src 'none'" in str(reply.headers.get('content-security-policy'))
    doc = Document(reply.body)
    assert not any(doc.all(tag) for tag in ('script', 'iframe', 'link', 'img'))
    assert private(reply.headers, data) and private(reply.body, data, visible)
    assert private([attrs for _, attrs in doc.tags], data) and private(doc.forms, data)
    back, = doc.all('a')
    assert param(back['href'], 'campaign') == data['campaign']
    if 'older' in fields:
        assert param(back['href'], 'older') == fields['older']
    return doc


def review(site, data, start, selected, *, checked=()):
    names = list(selected)
    names[0] = names[0].replace('@example.org', '@EXAMPLE.ORG')
    doc = page(site, data, start | {'emails':'\r\n'.join(names)}, selected)
    assert [part for part in doc.text if part in selected] == selected
    assert [li['data-checked'] for li in doc.all('li')] == ['yes' if email in checked else 'no' for email in selected]
    main, = doc.all('main')
    assert int(main['data-group-checked']) == len(checked) and int(main['data-group-total']) == len(selected)
    if len(checked) == len(selected):
        assert not doc.all('form') and not doc.all('button')
        return
    assert set(doc.forms) == {CHECK}
    only, = doc.all('form')
    assert only['method'].lower() == 'post' and urlsplit(only['action']).path == '/wp-admin/admin-post.php'
    fields = doc.forms[CHECK]
    cursor = {k:start[k] for k in ('newer','older') if k in start}
    assert set(fields) == {'campaign', 'digest', 'request', 'issued', 'binding', 'revision', 'generation',
                           'guard', '_wpnonce', 'action', *cursor}
    assert all(fields.values()) and cursor.items() <= fields.items()
    assert len(fields['binding'].split('.')) == len(selected)
    assert all(len(tag) == 64 and tag.isalnum() for tag in fields['binding'].split('.'))
    assert fields['action'] == CHECK.replace('-', '_') and fields['_wpnonce'] != start['_wpnonce']
    assert fields['campaign'] == data['campaign'] and fields['digest'] == data['digest']
    assert int(fields['issued']) == site.now
    return fields


def advance(site, data, fields, selected):
    doc = page(site, data, fields, ())
    main, = doc.all('main')
    assert int(main['data-group-checked']) == int(main['data-group-total']) == len(selected)
    assert not doc.all('form') and not doc.all('button')


def evidence(site, data, checked):
    """Verify every ordinal in the frozen audience, including waiting readers outside this group."""
    report, saved = status(site, data, 'status'), rows(site, data)
    assert report['simulated'] == report['attempted'] == len(checked)
    assert report['held'] == 22 - len(checked) and not any(report[k] for k in ('skipped','closed','uncertain'))
    assert set(saved) == set(range(23)) | {base+i for base in (1000,2000) for i in checked}
    assert private(saved, data) and '@' not in str(saved)
    for i in range(1,23):
        if i in checked:
            assert saved[i]['state'] == 'simulated'
            assert saved[1000+i]['state'] == 'intent' and saved[2000+i]['state'] == 'recorded'
        else:
            assert saved[i]['state'] == 'held'
    assert usage(site)['hour'] == len(checked) and not worker['events'](site)
    assert single['record'](site, data) is None
    return saved


def exercise(site):
    data, _ = worker['rate']['sample']['selection'](site)
    # The bulk fixture bypasses consent mail. Initialize the empty private recorder used by state().
    assert site.request('post', early=trial['FIXTURE']).status == 200
    ready['queue']['approve'](site, data)
    site.now = run(site, 'echo json_encode(time());') + 600
    initial = state(site)
    start = form(site, data, {'older':str(uuid4())})
    positions = (22,4,17,2,7)
    picks = set(positions)
    selected = [address(i) for i in positions]
    request = start | {'emails':'\n'.join(selected)}
    assert status(site, data, 'status') is None and not usage(site)['hour']
    assert site.request('post', '/wp-admin/admin-post.php?'+urlencode(start), early=single['CORE']).status == 403
    for key, value in (('_wpnonce',''), ('campaign',str(uuid4())), ('digest','0'*64),
                       ('older',str(uuid4())), ('extra','1')):
        reject(site, data, request | {key:value})
    reject(site, data, request, early=trial['HOLD'])
    for cap in single['CAPS']:
        reject(site, data, request, early=trial['DENY'].replace('CAP', cap))
    check(state(site) == initial,
          'The mailing, cursor, restore state and administrator rights are checked before a group review')

    for value in ('', selected[0], '\n'.join(selected+[address(9)]), selected[0]+', '+selected[1],
                  selected[0]+'\ninvalid', selected[0]+'\n'+selected[0].replace('@example.org','@EXAMPLE.ORG')):
        reject(site, data, start | {'emails':value}, 422)
    for unknown in (address(23), 'missing@example.org'):
        reject(site, data, start | {'emails':selected[0]+'\n'+unknown}, 409)
    check(state(site) == initial,
          'One or six addresses, duplicate mailboxes, malformed lines and unconfirmed readers cannot start a check')

    chosen = review(site, data, start, selected)
    other = review(site, data, start, [address(1), address(5)])
    check(chosen['binding'] != other['binding'] and state(site) == initial,
          'Private review shows only the chosen readers and leaves the queue and allowance untouched')
    for key in ('binding','revision','generation','guard','digest'):
        reject(site, data, chosen | {key:'f'*64})
    reject(site, data, chosen | {'binding':other['binding']})
    reject(site, data, chosen | {'emails':request['emails']})
    reject(site, data, chosen | {'action':'yt_news_send_single', 'ack':'yes'})
    reject(site, data, chosen, early=trial['HOLD'])
    reject(site, data, chosen, 409, early=trial['HOOKS'][0])
    reject(site, data, chosen, early=trial['DENY'].replace('CAP',ready['OPERATE']))
    site.now += 601
    reject(site, data, chosen, 409)
    site.now -= 601
    check(state(site) == initial,
          'A changed, repurposed, expired or unauthorized group cannot consume slots or create a queue')

    advance(site, data, chosen, selected)
    first = evidence(site, data, picks)
    check(usage(site)['minute'] == 5,
          'First use creates the queue and records five exact nonconsecutive readers once across overlapping lists')
    after = state(site)
    reject(site, data, chosen, 409)
    reject(site, data, other, 409)
    review(site, data, form(site, data), selected, checked=selected)
    check(state(site) == after,
          'Replaying either review or reopening the completed group cannot change evidence or consume more slots')

    mixed = [address(17), address(3)]
    step = review(site, data, form(site, data), mixed, checked=[address(17)])
    site.now += 1
    advance(site, data, step, mixed)
    picks.add(3)
    second = evidence(site, data, picks)
    check(all(row == second[i] for i,row in first.items() if i not in (0,3)),
          'A second group counts an earlier success but checks and charges only the new reader')
    site.now += 60
    ok, done, _ = worker['batch'](site, data, status(site, data, 'status'))
    final = evidence(site, data, set(range(1,23)))
    check(ok and done['held'] == 0 and usage(site)['minute'] == 16
          and all(row == final[i] for i,row in second.items() if i in picks or i > 1000),
          'The ordinary queue completes the remaining sixteen readers without replacing earlier attempts')

    # Reach, but do not submit, the separate single-recipient confirmation.
    before = state(site)
    resume = guided['form'](site, data, approved=True) | {'email':address(22)}
    confirmation, _ = guided['advance'](site, data, resume, single['SEND'], address(22))
    check(confirmation['action'] == 'yt_news_send_single' and confirmation['binding'] != chosen['binding']
          and before == state(site) and single['record'](site, data) is None,
          'The independent one-reader review still requires a new explicit confirmation and reuses all completed checks')

    # Model a prior unresolved real attempt with a sealed fixture, without invoking a transport.
    assert run(site, args(data['campaign'], single['PREFIX']) + r"""
        [$id,$prefix]=$args;
        $approval=(new \YTNews\NewsletterApprovals($wpdb,$c,$a))->history($id);
        $seal=new ReflectionMethod(\YTNews\NewsletterSingleRecord::class,'seal');
        $intent=['request'=>wp_generate_uuid4(),'position'=>22,'actor'=>1,'started'=>\YTNews\time(),
                 'status'=>'pending','finished'=>0];
        $record=$seal->invoke(null,$wpdb,$approval,$intent);
        $row=['option_name'=>$prefix.$id,'option_value'=>$record,'autoload'=>'no'];
        echo json_encode($wpdb->insert($wpdb->options,$row)===1
            && \YTNews\NewsletterSingleRecord::read($wpdb,$approval)===$intent);
    """)
    sealed = state(site)
    reject(site, data, request, 409)
    reject(site, data, chosen, 409)
    controls = worker['forms'](site, data)
    check(REVIEW not in controls and guided['START'] not in controls and state(site) == sealed,
          'A recorded pending delivery hides both review paths and stale group forms cannot reopen either one')


def limited(site):
    data = single['prepare'](site, 2)
    selected = [data[k]['email'] for k in ('fresh','first')]
    worker['rate']['seed_window'](site, 19)
    used = usage(site)
    start = review(site, data, form(site, data), selected)
    paused = page(site, data, start, ())
    progress, = paused.all('main')
    assert progress['data-group-checked'] == '1' and progress['data-group-total'] == '2'
    assert set(paused.forms) == {CHECK}
    follow = paused.forms[CHECK]
    assert follow['revision'] != start['revision'] and follow['binding'] == start['binding']
    saved = rows(site, data)
    check(usage(site) == dict(minute=20, hour=used['hour']+1, wait=60)
          and set(saved) == {0,1,2,1001,2001} and saved[2]['state'] == 'held',
          'One free slot pauses the group with a private continuation after the first check')
    site.now += 59
    reject(site, data, start, 409)
    waiting = page(site, data, follow, ())
    assert waiting.forms[CHECK]['revision'] == follow['revision']
    check(rows(site, data) == saved and usage(site)['wait'] == 1,
          'The previous form is stale and continuing a second too early cannot consume another slot')
    site.now += 1
    advance(site, data, waiting.forms[CHECK], selected)
    final = rows(site, data)
    reject(site, data, follow, 409)
    check(usage(site) == dict(minute=1, hour=used['hour']+2, wait=0)
          and set(final) == set(saved) | {1002,2002} and final[2]['state'] == 'simulated'
          and all(final[i] == saved[i] for i in (1,1001,2001)) and single['record'](site, data) is None,
          'At the minute boundary only the remaining reader uses a slot and the continuation cannot replay')


def withdrawal(site):
    data = single['prepare'](site, 2)
    selected = [data[k]['email'] for k in ('first','fresh')]
    start = form(site, data)
    chosen = review(site, data, start, selected)
    approval['fixture']['unsubscribe'](site, data['tokens'][0], 'list')
    before, used = state(site), usage(site)
    reject(site, data, chosen, 409)
    reject(site, data, start | {'emails':'\n'.join(selected)}, 409)
    check(before == state(site) and used == usage(site) and single['record'](site, data) is None
          and REVIEW not in worker['forms'](site, data),
          'Losing one of two permissions after review stops the whole group before an attempt is recorded')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) != 2 or os.getenv('YT_NEWS_DISPOSABLE') != 'yes':
        raise SystemExit('YT_NEWS_DISPOSABLE=yes python3 tests/editor/newsletter-group.py CANDIDATE.zip')
    for test in (exercise, withdrawal, limited):
        with OptInSite(plugin=sys.argv[1]) as site:
            test(site)
