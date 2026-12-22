"""Exercise the opt-in newsletter simulation through disposable WordPress Cron with no live mailbox."""
import os
from pathlib import Path
import re
from runpy import run_path
import sys
from urllib.parse import urlencode

from approval import cron_hooks
from audience import Document, SERVICE, URL, run
from opt_in_site import OptInSite, trial
from rehearsal import args
from roundtrip import check, param

rate = run_path(str(Path(__file__).with_name('newsletter-rate.py')))
prepared, another, rows = rate['prepared'], rate['another'], rate['rows']
call, batch, usage = rate['call'], rate['batch'], rate['usage']
approval = rate['approval']
CORE = approval['CORE']
HOOK = 'yt_news_newsletter_simulation_tick'
START = 'yt-news-start-newsletter-simulation'
PAUSE = 'yt-news-pause-newsletter-simulation'
MANUAL = 'yt-news-simulate-newsletter-batch'
RECHECK = 'yt-news-check-newsletter-queue'


def view(site, data):
    reply = site.request('admin', early=CORE, after=SERVICE + args(data['campaign']) + r"""
        echo json_encode(\YTNews\NewsletterWorker::view($args[0]),JSON_THROW_ON_ERROR);
    """)
    assert reply.status == 200 and not (reply.headers and reply.location) and not reply.stderr
    return reply.json


def forms(site, data, early=CORE):
    page = site.request('admin', URL+'&campaign='+data['campaign'], early=early,
                        after=SERVICE+r'(new \YTNews\CampaignAdmin($c))->screen();')
    assert page.status == 200 and not page.location and not page.stderr
    return Document(page.body).forms


def post(site, fields, early=CORE, uid=1):
    reply = site.request('post', post=fields, early=early, uid=uid)
    assert (site.work/'approval-trial.json').read_text() == '[]'
    return reply


def events(site):
    """Read each recurring event from the real WordPress cron array without invoking the worker."""
    found = run(site, args(HOOK) + r"""
        $found=[];
        foreach (_get_cron_array() as $when=>$entries) {
            foreach ($entries[$args[0]]??[] as $entry) {
                if (($entry['interval']??null)!==60 || !is_string($entry['schedule']) ||
                    !array_is_list($entry['args']) || count($entry['args'])!==1)
                    throw new RuntimeException('unexpected simulation schedule');
                $found[]=[(int)$when,$entry['args'][0]];
            }
        }
        echo json_encode($found,JSON_THROW_ON_ERROR);
    """)
    assert all(re.fullmatch('[0-9a-f]{64}', token) for _, token in found)
    return found


def tick(site, token, *, fire=True, cron=True, early='', before=''):
    """Follow wp-cron.php's recurring event order. Use fire=False for a direct or replayed action."""
    setup = "define('DOING_CRON',true);" if cron else ''
    php = args(HOOK, token, fire) + r"""
        global $wpdb;
        [$hook,$token,$fire]=$args;
        if (is_admin() || get_current_user_id()!==0) throw new RuntimeException('anonymous cron expected');
        $switched=false;
        add_action('set_current_user',static function() use (&$switched) { $switched=true; }, -999);
        if ($fire) {
            $event=wp_get_scheduled_event($hook,[$token]);
            if (!$event || $event->timestamp>\YTNews\time())
                throw new RuntimeException('the event is not due');
            // Core itself still uses the host clock inside wp_reschedule_event.
            // Align only this recurrence with the fixture clock and remove the
            // filter before invoking any plugin callback or schedule changes.
            $clock=static function($next) use ($hook,$token,$event) {
                if ($next->hook===$hook && $next->args===[$token]) {
                    $now=\YTNews\time();
                    $next->timestamp=$now+$event->interval-(($now-$event->timestamp)%$event->interval);
                }
                return $next;
            };
            add_filter('schedule_event',$clock);
            $rescheduled=wp_reschedule_event($event->timestamp,$event->schedule,$hook,$event->args,true);
            remove_filter('schedule_event',$clock);
            if ($rescheduled!==true || wp_unschedule_event($event->timestamp,$hook,$event->args,true)!==true)
                throw new RuntimeException('could not roll the due WordPress event forward');
        }
    """ + before + r"""
        do_action_ref_array($hook,[$token]);
        if ($switched || get_current_user_id()!==0) throw new RuntimeException('unexpected account switch');
    """
    reply = site.request('cron', uid=0, early=setup+CORE+early, after=php)
    assert reply.status == 200 and not (reply.headers and reply.location) and not reply.body and not reply.stderr
    assert (site.work/'approval-trial.json').read_text() == '[]'


def redirected(reply, data):
    return (reply.status == 303 and param(reply.location, 'campaign') == data['campaign']
            and reply.location.endswith('#yt-news-delivery-queue'))


def start(site, data, fields=None):
    fields = fields or forms(site, data)[START]
    assert redirected(post(site, fields), data)
    active = view(site, data)
    scheduled, = events(site)
    assert active['state'] == 'running' and active['next'] == scheduled[0] == site.now + 60
    assert active['generation'] != fields['generation']
    return scheduled[1]


def guard_requests(site, data, other, fields):
    """A saved approval and knowledge of the request fields do not authorize a scheduler."""
    initial = view(site, data)
    assert initial['state'] == 'idle' and not initial['next'] and not events(site)
    original = rows(site, data)
    start_form = fields[START]
    assert start_form['action'] == START.replace('-', '_')
    assert start_form['generation'] == initial['generation']
    assert site.request('post', '/wp-admin/admin-post.php?'+urlencode(start_form), early=CORE).status == 403
    assert post(site, start_form, uid=0).status in (400, 403)
    for key, value in {'_wpnonce':'invalid', 'campaign':other['campaign'], 'digest':other['digest'],
                       'revision':'0'*64, 'generation':'a'*64}.items():
        assert post(site, start_form | {key:value}).status == 403, key
    check(initial == view(site, data) and original == rows(site, data) and not events(site),
          'A GET, anonymous submission and altered campaign, digest, revision, generation or nonce cannot opt in')

    for cap in (*approval['CAPS'], 'yt_news_operate_delivery', 'yt_news_setup_site'):
        deny = trial['DENY'].replace('CAP', cap)
        assert post(site, start_form, CORE+deny).status == 403, cap
    check(initial == view(site, data) and original == rows(site, data) and not events(site),
          'Opting into automatic processing requires configuration, operation and all approval permissions')


def exercise(site):
    data = prepared(site)
    other = another(site, data['lists'])
    # Set the isolated plugin clock ahead of the real Core clock so the recurrence
    # remains deterministic even when other WordPress tests are running alongside it.
    site.now = run(site, 'echo json_encode(time());') + 600
    initial = call(site, data, 'status')
    untouched = rows(site, other)
    before = cron_hooks(site)
    decisions = approval['approvals'](site)
    fields = forms(site, data)
    alternative = forms(site, other)[START]
    guard_requests(site, data, other, fields)
    token = start(site, data, fields[START])
    active = view(site, data)
    controls = forms(site, data)
    check(PAUSE in controls and not set(controls).intersection([START, MANUAL, RECHECK])
          and initial == call(site, data, 'status') and usage(site)['hour'] == 0,
          'Explicit start schedules one recurring minute event and leaves every reader untouched')
    private = run(site, r"""
        echo json_encode($wpdb->get_row($wpdb->prepare(
            'SELECT autoload,option_value FROM %i WHERE option_name=%s',$wpdb->options,'yt_news_newsletter_worker_v1'),
            ARRAY_N));
    """)
    check(private and private[0] in ('no', 'off') and not any(value in private[1] for value in
          ('@', '20000000-0000-4000-8000-', 'yt_news_unsubscribe', '<html', *approval['PROFILE'].values())),
          'The scheduler record keeps addresses, message content, personal links and reader IDs out of its state')
    check(view(site, other)['state'] == 'other' and START not in forms(site, other)
          and post(site, alternative).status == 409 and post(site, fields[START]).status == 409
          and events(site) == [[active['next'], token]],
          'A different mailing and a repeated start request cannot replace the active simulation')
    check(post(site, fields[MANUAL]).status == 409 and post(site, fields[RECHECK]).status == 409
          and not batch(site, data, initial)[0] and not call(site, data, 'check')
          and call(site, data, 'status') == initial,
          'Old forms and direct service calls cannot run a manual batch or change the active queue')

    pause = controls[PAUSE]
    assert post(site, pause | {'generation':'x'*64}).status == 403
    assert post(site, pause, CORE+trial['DENY'].replace('CAP','yt_news_operate_delivery')).status == 403
    assert events(site) == [[active['next'], token]]
    assert redirected(post(site, pause), data)
    paused = view(site, data)
    check(paused['state'] == 'paused' and paused['reason'] == 'manual' and not events(site)
          and paused['generation'] != active['generation'] and post(site, fields[START]).status == 409,
          'Pause requires authority, clears the event and invalidates the first start form')
    site.now += 60
    tick(site, token, fire=False)
    check(not events(site) and call(site, data, 'status') == initial and usage(site)['hour'] == 0,
          'An already dequeued callback cannot run a paused mailing')
    current = start(site, data)
    due = site.now + 60
    assert current != token and post(site, pause).status == 409
    site.now = due - 1
    tick(site, current, fire=False)
    site.now = due
    tick(site, token, fire=False)
    tick(site, current, fire=False, cron=False)
    check(call(site, data, 'status') == initial and events(site) == [[due, current]]
          and usage(site)['hour'] == 0,
          'Resume issues a fresh event and rejects early actions, stale callbacks and non-Cron requests')

    tick(site, current)
    first = call(site, data, 'status')
    stored = rows(site, data)
    check(first['simulated'] == first['attempted'] == 20 and first['held'] == 2
          and first['uncertain'] == first['skipped'] == 0 and usage(site)['hour'] == 20
          and events(site) == [[due+60, current]] and rows(site, other) == untouched,
          'An anonymous Cron action processes one batch of 20 without switching user or touching another mailing')
    tick(site, current, fire=False)
    check(rows(site, data) == stored and usage(site)['hour'] == 20
          and events(site) == [[due+60, current]],
          'A duplicate callback cannot start a second batch or consume another allowance')

    assert run(site, args('20000000-0000-4000-8000-000000000016')
               + 'echo json_encode($s->suppress($args[0])===true);')
    site.now += 60
    tick(site, current)
    final = rows(site, data)
    done = call(site, data, 'status')
    check(done['simulated'] == done['attempted'] == 21 and done['skipped'] == 1
          and not done['held'] and not done['uncertain'] and final[22]['state'] == 'skipped'
          and 1022 not in final and 2022 not in final and usage(site)['hour'] == 21
          and all(final[i] == row for i, row in stored.items() if i not in (0,21,22)),
          'A withdrawal between ticks is skipped before the next attempt and the first 20 results stay intact')
    check(view(site, data)['state'] == 'idle' and cron_hooks(site) == before and not events(site)
          and not set(forms(site, data)).intersection([START, PAUSE, MANUAL]),
          'The final batch removes its event and leaves no automatic or manual batch controls')
    site.now += 60
    tick(site, current, fire=False)
    check(rows(site, data) == final and rows(site, other) == untouched and cron_hooks(site) == before
          and decisions == approval['approvals'](site) and usage(site)['hour'] == 21,
          'Replaying a completed event cannot change either queue, the approval, the quota or the schedule')

    # A second mailing shares the site's rolling limits. Between ticks other
    # YT News actions can take all or part of the available attempts.
    second = call(site, other, 'status')
    token = start(site, other)
    site.now += 59
    rate['seed_window'](site, 20)
    site.now += 1
    tick(site, token)
    check(call(site, other, 'status') == second and usage(site)['hour'] == 41
          and view(site, other)['state'] == 'running' and events(site) == [[site.now+60, token]],
          'A full allowance leaves the next mailing active for a later opportunity without consuming a slot')
    site.now += 59
    rate['seed_window'](site, 2)
    site.now += 1
    tick(site, token)
    progress = call(site, other, 'status')
    check(progress['simulated'] == progress['attempted'] == 18 and progress['held'] == 4
          and not progress['uncertain'] and usage(site)['minute'] == 20
          and events(site) == [[site.now+60, token]],
          'A partially spent allowance limits the automatic batch to the 18 available slots')
    site.now += 60
    tick(site, token)
    end = call(site, other, 'status')
    check(end['simulated'] == end['attempted'] == 21 and end['skipped'] == 1
          and not end['held'] and not end['uncertain'] and usage(site)['hour'] == 64
          and cron_hooks(site) == before and rows(site, data) == final,
          'Automatic continuation finishes only the remaining eligible readers and removes its event')


def authorization(site):
    data = prepared(site)
    site.now = run(site, 'echo json_encode(time());') + 600
    entries = rows(site, data)
    token = start(site, data)
    site.now += 60
    tick(site, token, early=trial['DENY'].replace('CAP','yt_news_operate_delivery'))
    status = view(site, data)
    check(status['state'] == 'paused' and status['reason'] == 'blocked'
          and not events(site) and rows(site, data) == entries and not usage(site)['hour'],
          'A revoked operator permission pauses the run before its first attempt')
    token = start(site, data)
    site.now += 24*3600 + 61
    tick(site, token)
    status = view(site, data)
    check(status['state'] == 'paused' and status['reason'] == 'stale'
          and not events(site) and rows(site, data) == entries and not usage(site)['hour'],
          'A missed opportunity older than one day needs fresh operator review and cannot catch up automatically')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) != 2 or os.getenv('YT_NEWS_DISPOSABLE') != 'yes':
        raise SystemExit('YT_NEWS_DISPOSABLE=yes python3 tests/editor/newsletter-worker.py CANDIDATE.zip')
    for test in (exercise, authorization):
        with OptInSite(plugin=sys.argv[1]) as site:
            test(site)
