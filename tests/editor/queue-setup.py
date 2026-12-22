"""First-use rehearsal queue controls on an isolated site. No mail or worker."""
import sys
from urllib.parse import urlencode

from approval import cron_hooks, saved
from audience import Document, run, screen, submit
from harness import Site
from rehearsal import QUEUE, counts, forms, journal, prepare, status
from roundtrip import check


def exercise(site):
    data = prepare(site)
    cid = data['cases']['first'][0]
    later = data['cases']['second'][0]
    controller = data['users']['both']
    before, hooks = saved(site), cron_hooks(site)
    page = screen(site, cid, '&older=' + later)
    controls = Document(page.body).forms
    setup = controls['yt-news-queue-setup-stage']
    init = controls['yt-news-queue-init']
    other = forms(site, later)['setup-stage']
    check(setup['operation'] == 'setup-stage' and setup['generation'] == '0'
          and setup['older'] == later and setup['request_id'] != init['request_id'],
          'The primary setup and setup-only commands have separate signed requests')
    check('setup-stage' not in forms(site, cid, controller)
          and 'setup-stage' not in forms(site, data['cases']['zero'][0]),
          'Setup needs administrator rights and a recorded approval')
    check(site.request('post', '/wp-admin/admin-post.php?' + urlencode(setup)).status == 403
          and submit(site, setup, uid=controller).status == 403,
          'A link or another account cannot use a reviewed command')
    deny = "add_filter('map_meta_cap',static fn($caps,$cap)=>$cap==='yt_news_setup_site'?['do_not_allow']:$caps,99,2);"
    check(site.request('post', post=setup, early=deny).status == 403,
          'Setup access is checked again at submission')
    for name, value in [('operation', 'stage'), ('operation', 'init'), ('generation', '1'),
                        ('older', cid), ('campaign', later), ('request_id', other['request_id']),
                        ('_wpnonce', init['_wpnonce']), ('limit', '1'), ('ack', 'yes')]:
        check(submit(site, setup | {name: value}).status == 403, 'Changed or extra field rejected — ' + name)
    check(site.request('post', post=setup, early="define('YT_NEWS_RESTORE_HOLD',true);").status == 422
          and run(site, QUEUE + r'echo json_encode((new \YTNews\RehearsalStorage($wpdb))->absent());'),
          'Denied requests and a restore hold leave queue storage absent')
    reply = submit(site, setup)
    first = journal(site)
    check(reply.status == 303 and reply.location.endswith('&campaign=' + cid + '&older=' + later + '#yt-news-queue')
          and len(first) == 1 and first[0]['action'] == 'stage' and first[0]['request_id'] == setup['request_id']
          and counts(status(site, cid), 'ready', 1, pending=1),
          'One action opens the correct queue with one staged event and no simulation')
    check(submit(site, setup).status == 303 and journal(site) == first, 'Double submission reuses the same event')
    check(submit(site, other).status == 409 and submit(site, init).status == 303 and journal(site) == first,
          'An outdated setup or a setup-only command cannot stage a second mailing')
    check(submit(site, forms(site, later)['stage']).status == 303 and 'run' not in forms(site, later)
          and status(site, later)['scheduled'], 'Normal staging respects a future approval time')
    check(submit(site, forms(site, cid)['run']).status == 303 and submit(site, setup).status == 303
          and counts(status(site, cid), 'complete', 2, simulated=1) and len(journal(site)) == 3,
          'Replaying first use after a batch cannot queue or run the rehearsal again')
    check(saved(site) == before and cron_hooks(site) == hooks,
          'The approvals and site-wide processing schedule stay unchanged')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) != 2:
        raise SystemExit('python3 tests/editor/queue-setup.py CANDIDATE.zip')
    with Site(plugin=sys.argv[1], theme='59') as site:
        exercise(site)
