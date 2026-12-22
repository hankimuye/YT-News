"""Check private rehearsal reports against an isolated WordPress queue journal."""
from pathlib import Path
import re
from runpy import run_path
import sys
from urllib.parse import parse_qs, urlsplit

from approval import cron_hooks, saved
from audience import AUDIENCE, Document, rows, run
from rehearsal import QUEUE, args, journal
from roundtrip import check
from worker import WorkerSite, tick

HERE = Path(__file__).resolve().parent
admin = run_path(str(HERE / 'admin-tabs.py'))
window = run_path(str(HERE / 'queue-window.py'))
REPORT = admin['ADMIN'] + 'yt-news-activity'
SECTION = 'yt-news-rehearsals'


def page(site, query='', uid=1):
    return site.request('admin', REPORT + query, uid=uid, early=admin['EARLY'], after=admin['SCREEN'])


def cards(body):
    matches = re.findall(r'<article\b[^>]*\bid="yt-news-rehearsal-([a-f0-9-]{36})"[^>]*>(.*?)</article>', body, re.S)
    assert len(matches) == len(dict(matches)), 'Duplicate mailing on the same page'
    return {cid: Document(html) for cid, html in matches}


def link(body, **fields):
    expected = {'page': ['yt-news-activity'], **{key: [value] for key, value in fields.items()}}
    for anchor in Document(body).all('a'):
        target = urlsplit(anchor.get('href', ''))
        if (target.path == '/wp-admin/admin.php' and target.fragment == SECTION
                and parse_qs(target.query, keep_blank_values=True) == expected):
            return True
    return False


def count(doc, label, value):
    return re.search(r'\b' + label + r'\s+' + str(value) + r'\b', ' '.join(doc.text)) is not None


def roles(site, users, cid):
    query = '&rehearsal=' + cid
    check(page(site, query, users['both']).status == 403, 'Mailing controls alone do not grant Reports access')
    only = run(site, args(users) + r"""
        $uid = wp_insert_user(['user_login'=>'reports_only','user_pass'=>wp_generate_password(),'role'=>'subscriber']);
        if (is_wp_error($uid)) throw new RuntimeException('Cannot create fixture delegate');
        foreach (array_merge([$uid],array_values($args[0])) as $id) {
            (new WP_User($id))->add_cap('yt_news_view_activity');
        }
        echo json_encode($uid);
    """)
    for name, uid in [('activity', only), ('activity and preparation', users['prepare']),
                      ('activity and control', users['control'])]:
        reply = page(site, query, uid)
        check(reply.status == 200 and not cards(reply.body) and cid not in ''.join(Document(reply.body).text),
              'No rehearsal details for a user with only ' + name)
    check(list(cards(page(site, query, users['both']).body)) == [cid],
          'A delegate with activity, preparation and control can review one rehearsal')


def pages(site, ids, data):
    first = page(site)
    second = page(site, '&older=' + ids[11])
    third = page(site, '&older=' + ids[1])
    check(first.status == second.status == third.status == 200 and 'id="' + SECTION + '"' in first.body
          and list(cards(first.body)) == ids[20:10:-1] and list(cards(second.body)) == ids[10:0:-1]
          and list(cards(third.body)) == ids[:1], 'Three pages of equally timed rehearsals have no duplicates or gaps')
    check(link(first.body, older=ids[11]) and link(second.body, older=ids[1])
          and link(second.body, newer=ids[10]) and link(third.body, newer=ids[0]),
          'Report links use the visible boundary and return to the results section')
    check(list(cards(page(site, '&newer=' + ids[0]).body)) == ids[10:0:-1]
          and list(cards(page(site, '&newer=' + ids[10]).body)) == ids[20:10:-1],
          'Both newer links return to the exact previous page')
    unqueued = data['cases']['first'][0]
    for query in ['&older=invalid', '&newer[]=1', '&rehearsal[]=1', '&rehearsal=' + unqueued,
                  '&older=' + ids[11] + '&newer=' + ids[10], '&older=' + ids[11] + '&rehearsal=' + ids[20]]:
        check(not cards(page(site, query).body), 'An invalid, conflicting or unqueued reference cannot show report rows')
    hidden = [*data['subjects'].values(), 'approval-first@example.invalid', 'Issue First', 'garden.png',
              *(r['request_id'] for r in journal(site)), *(r['digest'] for r in rows(site))]
    check(not any(secret in body for body in (first.body, second.body, third.body) for secret in hidden),
          'Result pages omit subscriber addresses, identities, list labels, private events and proof details')


def damaged(site, cid):
    # Damage only this disposable history, in the same transaction as the read.
    reply = site.request('admin', REPORT, after=AUDIENCE + QUEUE + args(cid) + r"""
        if ($wpdb->query('START TRANSACTION') === false) throw new RuntimeException('fixture transaction');
        try {
            if ($wpdb->update($table, ['units'=>19], ['campaign_id'=>$args[0],'generation'=>2]) !== 1) {
                throw new RuntimeException('fixture event');
            }
            (new \YTNews\ActivityAdmin($wpdb,$s))->page();
        } finally {
            $wpdb->query('ROLLBACK');
        }
    """)
    return cards(reply.body)


def checks(site):
    check(run(site, r'echo json_encode($f->initialize()===true && $s->initialize()===true);'),
          'Start with subscriber storage and no queue')
    empty = page(site)
    check(empty.status == 200 and not cards(empty.body)
          and run(site, r'echo json_encode((new \YTNews\RehearsalStorage($wpdb))->absent());'),
          'Viewing an empty report does not initialize the queue')
    ids, data = window['seed'](site)
    start = journal(site), saved(site), rows(site), cron_hooks(site)
    check(len({row['occurred_at'] for row in start[0]}) == 1, 'The queue fixture exercises timestamp ties')
    pages(site, ids, data)
    roles(site, data['users'], ids[-1])
    check(start == (journal(site), saved(site), rows(site), cron_hooks(site)),
          'Reading a queued mailing preserves the journal, approvals, selections and automatic schedule')

    tick(site)
    tick(site)
    events = journal(site)
    hooks = cron_hooks(site)
    check(len(events) == len(ids) * 2 and sum(row['action'] == 'tick' for row in events) == len(ids),
          'Each report has exactly one completed simulation')
    result = page(site, '&rehearsal=' + ids[0])
    item = cards(result.body)
    check(list(item) == [ids[0]] and count(item[ids[0]], 'Simulated', 1)
          and 'Complete' in ''.join(item[ids[0]].text) and not item[ids[0]].all('form'),
          'The selected rehearsal shows a completed count without action forms')
    check(link(result.body) and any(window['destination'](a.get('href', ''), 'yt-news-queue', campaign=ids[0])
                                  for a in Document(result.body).all('a')),
          'The single report links to all rehearsals and the matching queue')
    invalid = damaged(site, ids[-1])
    check(list(invalid) == ids[20:10:-1] and 'Queue status unavailable' in ''.join(invalid[ids[-1]].text)
          and not count(invalid[ids[-1]], 'Simulated', 1)
          and all(count(invalid[cid], 'Simulated', 1) for cid in ids[19:10:-1]),
          'One invalid event hides only that rehearsal’s counts')
    check(events == journal(site) and hooks == cron_hooks(site) and saved(site) == start[1] and rows(site) == start[2],
          'Reading results never replays a batch or modifies saved work')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) != 2:
        raise SystemExit('python3 tests/editor/rehearsal-reports.py CANDIDATE.zip')
    with WorkerSite(plugin=sys.argv[1], theme='59') as fixture:
        checks(fixture)
