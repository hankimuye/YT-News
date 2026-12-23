"""Exercise a backup hold on a disposable WordPress site with two pending queues."""
from pathlib import Path
from runpy import run_path
import sys
from urllib.parse import urlencode

from approval import cron_hooks
from audience import Document, SERVICE, VERSION, run, submit
from campaigns import raw
from rehearsal import apply, args, forms, journal, prepare, status
from rename import newsletters
from roundtrip import check
from worker import HOOK, WorkerSite, report, settings, tick


notice = run_path(str(Path(__file__).with_name('confirmation-queue.py')))
STATE = r'echo json_encode(\YTNews\RestoreGuard::status($wpdb)["state"]);'


def controls(site, uid=1):
    page = site.request('admin', '/wp-admin/admin.php?page=yt-news-tools', uid=uid,
                        after=SERVICE+r'(new \YTNews\Admin($f))->tools();')
    prefix = 'yt-news-restore-'
    return {key[len(prefix):]: form for key, form in Document(page.body).forms.items() if key.startswith(prefix)}


def options(site, copy=None):
    # Restore just the options that can make an old scheduler look runnable.
    # Keep stored bytes intact, without logging any settings or site identifiers.
    return run(site, args(copy)+r"""
        $out=[];
        foreach(['yt_news_restore_v1','yt_news_rehearsal_worker','cron'] as $name){
            if($args[0]!==null){
                if($wpdb->update($wpdb->options,['option_value'=>base64_decode($args[0][$name],true)],
                    ['option_name'=>$name])===false)throw new RuntimeException('fixture update');
            }
            $raw=$wpdb->get_var($wpdb->prepare("SELECT option_value FROM %i WHERE option_name=%s",$wpdb->options,$name));
            if(!is_string($raw))throw new RuntimeException('missing fixture option');
            $out[$name]=base64_encode($raw);
        }
        echo json_encode($out);
    """)


def hold(site, delegate):
    form = controls(site)['hold']
    check(not controls(site, delegate) and submit(site, form, delegate).status == 403
          and not run(site, args(form['revision'])+r'echo json_encode(\YTNews\RestoreGuard::change(true,$args[0]));', delegate),
          'A campaign controller cannot set a restore hold through the screen or service')
    check(site.request('post', '/wp-admin/admin-post.php?'+urlencode(form)).status == 403
          and submit(site, dict(form, _wpnonce='wrong')).status == 403
          and submit(site, dict(form, revision='0'*64)).status == 403
          and submit(site, dict(form, operation='release', evidence='yes', privacy='yes')).status == 403
          and run(site, STATE) == 'open' and report(site)['enabled'],
          'Only a signed POST for the current operation and revision can change the guard')
    for cap in ('yt_news_manage_privacy', 'yt_news_operate_delivery'):
        deny = "add_filter('map_meta_cap',static fn($caps,$name)=>$name==='%s'?['do_not_allow']:$caps,100,2);" % cap
        check(site.request('post', post=form, early=deny).status == 403 and run(site, STATE) == 'open',
              'A signed form cannot bypass revocation of '+cap)
    before = options(site)
    held = submit(site, form)
    check(held.status == 303 and held.location.endswith('admin.php?page=yt-news-tools#yt-news-restore')
          and run(site, STATE) == 'held' and not report(site)['enabled']
          and all(hook != HOOK for hook, _, _ in cron_hooks(site)),
          'The hold disarms automatic work and removes the recurring event')
    check(submit(site, form).status == 409 and set(controls(site)) == {'release'},
          'Replaying the old form cannot change the active hold')
    return before


def copied_schedule(site, before, campaign):
    current = options(site)
    check(options(site, before) == before and any(hook == HOOK for hook, _, _ in cron_hooks(site))
          and run(site, STATE) == 'blocked' and not controls(site),
          'Restoring the old enabled settings and cron event cannot undo the independent hold')
    tick(site)
    check(apply(site, campaign, 'run', 1) == 'blocked' and not run(site, r"""
        $revision=get_option('yt_news_rehearsal_worker')['revision'];
        echo json_encode(\YTNews\RehearsalWorker::configure(true,$revision));
    """), 'A copied scheduler cannot run or be repaired around the hold')
    check(options(site, current) == current and run(site, STATE) == 'held',
          'Returning the exact matching backup still requires review')


def release(site, delegate):
    form = controls(site)['release']
    check(form['evidence'] == form['privacy'] == 'yes' and submit(site, form, delegate).status == 403
          and all(submit(site, {k:v for k,v in form.items() if k != key}).status == 422
                  for key in ('privacy', 'evidence')) and run(site, STATE) == 'held',
          'Releasing the hold requires both reviews and administrator authority')
    check(submit(site, form).status == 303 and run(site, STATE) == 'open'
          and submit(site, form).status == 409 and not report(site)['enabled'],
          'A release is single-use and leaves automatic processing disabled')
    return form


def main():
    if not __debug__ or len(sys.argv) != 2:
        raise SystemExit('python3 tests/editor/restore.py CANDIDATE.zip')
    with WorkerSite(plugin=sys.argv[1]) as site:
        data = prepare(site)
        ids = {key: pair[0] for key, pair in data['cases'].items()}
        delegate = data['users']['both']
        first, bulk = ids['first'], ids['bulk']
        site.now = run(site, 'echo json_encode(time()+900);')
        check(site.request('admin', after=VERSION).body == '0.1.0-alpha.110'
              and submit(site, forms(site, first)['init']).status == 303
              and submit(site, settings(site, first)['enable']).status == 303
              and all(apply(site, ids[k], 'stage', 0) == 'ok' for k in ('first','withdraw','expand','second')),
              'Enable the scheduler and stage three due campaigns and one future campaign')
        intent, = run(site, args('restore', 1)+notice['ISSUE'])
        original, queued = journal(site), notice['evidence'](site)
        signed = forms(site, first)['run']
        draft = int(raw(site, first)['draft_id'])
        preview = Document(newsletters(site, draft).body).forms['yt-news-test-capture']
        check(site.request('post', post=signed, early="define('YT_NEWS_RESTORE_HOLD',true);").status == 409
              and run(site, r"add_filter('home_url',static fn()=>'https://moved.example.invalid/');"+STATE) == 'blocked',
              'The external hold and a changed site identity independently block work')
        before = hold(site, delegate)
        copied_schedule(site, before, first)
        blocked = submit(site, preview)
        check(blocked.status == 503 and 'content-disposition' not in blocked.headers
              and notice['manual'](site, intent) == 'notice_unavailable'
              and submit(site, signed).status == 409 and 'run' not in forms(site, first)
              and 'enable' not in settings(site, first)
              and all(apply(site, bulk, op, 0) == 'blocked' for op in ('stage','drill'))
              and all(apply(site, first, op, 1) == 'blocked' for op in ('interrupt','claim')),
              'The hold blocks existing buttons, downloads, notices, staging and deliberate interruptions')
        tick(site)
        check(journal(site) == original and notice['evidence'](site) == queued,
              'The copied and disabled callbacks leave all pending positions, notices and receipts untouched')
        check(apply(site, ids['expand'], 'pause', 1) == 'ok' and apply(site, ids['expand'], 'resume', 2) == 'blocked'
              and apply(site, ids['second'], 'stop', 1) == 'ok',
              'Pause and stop remain available while resume is inhibited')
        check(run(site, args(data['subjects']['withdraw'], data['lists']['withdraw'])+r"""
            echo json_encode(!is_wp_error($local->action('withdraw',$args[0],$args[1],1)));
        """), 'Reapply a withdrawal during the hold')
        pending = journal(site)
        prior_release = release(site, delegate)
        tick(site)
        check(journal(site) == pending and notice['evidence'](site)['notices'] == [[intent,'queued']],
              'A release alone cannot restart either queue')
        check(submit(site, settings(site, first)['enable']).status == 303 and tick(site)['confirmations'] == 1
              and status(site, first)['simulated'] == 1 and status(site, ids['withdraw'])['excluded'] == 1
              and status(site, ids['expand'])['state'] == 'paused' and status(site, ids['second'])['state'] == 'stopped',
              'Explicit reactivation respects the reapplied withdrawal, pause and stop')
        check(apply(site, bulk, 'stage', 0) == 'ok' and apply(site, bulk, 'interrupt', 1) == 'ok'
              and submit(site, controls(site)['hold']).status == 303, 'Set a restore hold over a started attempt')
        tick(site, 120)
        check(submit(site, prior_release).status == 409 and apply(site, bulk, 'recover', 2) == 'blocked'
              and status(site, bulk)['in_progress'] == 1,
              'Neither an older signed release nor the interruption deadline can bypass a new hold')
        check(submit(site, controls(site)['release']).status == 303 and status(site, bulk)['state'] == 'held'
              and apply(site, bulk, 'recover', 2) == 'ok' and status(site, bulk)['uncertain'] == 1
              and status(site, bulk)['attempts'] == 1 and not report(site)['enabled']
              and run(site, r"echo json_encode(get_option(\YTNews\Foundation::STATE)['dispatch_inhibited']);"),
              'Recovery remains separate and retains the uncertain attempt without replay or dispatch')


if __name__ == '__main__':
    main()
