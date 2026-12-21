"""Follow the signed newsletter workflow in disposable WordPress without sending mail."""
import json
import os
from pathlib import Path
from runpy import run_path
import sys
from urllib.parse import urlencode
from uuid import uuid4

from approval import cron_hooks
from audience import Document, review, rows as snapshots, run, screen, submit
from campaigns import count, raw, state
from harness import BASE, Site
from rehearsal import args
from rename import NEWSLETTERS, draft_state, newsletters
from roundtrip import check, param

HERE = Path(__file__).resolve().parent
FORM = 'yt-news-select-recipients'


def setup(site):
    """Create one newsletter with an image and a list with confirmed and pending members."""
    draft, other, editor = run_path(str(HERE / 'draft-trial.py'))['setup'](site)
    list_id = run(site, r"""
        foreach ([$s->initialize(), $p->initialize(), $local->initialize(), $local->initialize_budget()] as $ok) {
            if ($ok !== true) throw new RuntimeException('consent setup');
        }
        $key = wp_generate_uuid4();
        if ($f->create_list('Harbour readers','Fixture',$key) !== true) throw new RuntimeException('list');
        $list = (int)$wpdb->get_var($wpdb->prepare("SELECT id FROM %i WHERE request_key=%s",
            $wpdb->prefix.'yt_news_lists', $key));
        if ($p->publish($list,0,'I agree to receive Harbour notes.','Fixture','en') !== true) {
            throw new RuntimeException('consent notice');
        }
        foreach (['eligible','pending'] as $name) {
            $email = $name.'@example.invalid';
            if ($s->create($email) !== true) throw new RuntimeException('subscriber');
            $id = $wpdb->get_var($wpdb->prepare("SELECT id FROM %i WHERE email=%s",
                $wpdb->prefix.'yt_news_subscribers', $email));
            if ($s->membership($id,$list,false) !== true) throw new RuntimeException('membership');
            if ($name === 'pending') continue;
            $request = $local->action('request',$id,$list,1,true);
            if (is_wp_error($request)) throw new RuntimeException('request');
            $result = $local->action('confirm',$id,$list,1,true,$request['token'],$request['intent']);
            if (is_wp_error($result) || $result['state'] !== 'fixture_granted') throw new RuntimeException('confirmation');
        }
        echo json_encode($list);
    """)
    return draft, other, editor, list_id


def exercise(site):
    draft, other, editor, list_id = setup(site)
    original, hooks = draft_state(site, draft), cron_hooks(site)
    preview = Document(newsletters(site, draft).body)
    controls = [f for f in preview.all('form') if f.get('id') == FORM]
    fields = preview.forms[FORM]
    download = preview.forms['yt-news-download']
    check(len(controls) == 1 and controls[0]['method'].lower() == 'post'
          and controls[0]['action'] == BASE + '/wp-admin/admin-post.php'
          and fields['action'] == 'yt_news_select_recipients' and fields['draft'] == str(draft)
          and fields['digest'] == download['digest'] and fields['revision'] == download['revision']
          and fields['route'] == 'wordpress' and fields['setup'] == '1' and fields['_wpnonce'],
          'First use offers one signed action for exactly the newsletter and images shown in preview')
    check(FORM not in Document(newsletters(site, draft, editor).body).forms,
          'An editor without preparation access gets no recipient action')
    check(site.request('post', '/wp-admin/admin-post.php?' + urlencode(fields)).status == 403
          and submit(site, fields, uid=0).status in (400, 403) and submit(site, fields, uid=editor).status == 403,
          'A link, anonymous visitor or another editor cannot use the signed action')
    for cap in ('yt_news_edit_newsletters', 'yt_news_prepare_campaigns', 'yt_news_setup_site'):
        deny = "add_filter('map_meta_cap', static fn($caps,$cap)=>$cap==='" + cap + "'?['do_not_allow']:$caps,99,2);"
        check(site.request('post', post=fields, early=deny).status == 403,
              'First use rechecks ' + cap + ' after the preview')
    for key, value in (('_wpnonce', download['_wpnonce']), ('draft', str(other)), ('revision', '9'),
                       ('request_id', str(uuid4())), ('digest', '0' * 64), ('route', 'smtp'), ('setup', '0'),
                       ('lists', [str(list_id)])):
        check(submit(site, fields | {key: value}).status == 403, 'Changed or extra field rejected before setup — ' + key)
    check(site.request('post', post=fields, early="define('YT_NEWS_RESTORE_HOLD',true);").status == 403,
          'A restore hold stops an outstanding setup request')
    image = site.work / 'wp-content/uploads/2026/12/garden.png'
    png = image.read_bytes()
    image.unlink()
    check(submit(site, fields).status == 409, 'A missing reviewed image prevents first-use initialization')
    image.write_bytes(png)
    check(state(site) == [False, None, True], 'Preview and denied requests leave mailing storage absent')

    response = submit(site, fields)
    mailing = fields['request_id']
    check(response.status == 303 and param(response.location, 'page') == 'yt-news-campaigns'
          and param(response.location, 'campaign') == mailing and fields['_wpnonce'] not in response.location,
          'Selecting recipients goes straight to the saved copy without an intermediate creation screen')
    saved = raw(site, mailing)
    check(saved['route_intent'] == 'wordpress' and saved['artifact_digest'] == download['digest']
          and saved['subject'] == 'Harbour notes — winter edition' and 'garden.png' in saved['artifact']
          and draft_state(site, draft) == original,
          'One private copy preserves the reviewed content and mail method without editing the draft')
    repeat = submit(site, fields)
    check(repeat.status == 303 and repeat.location == response.location and count(site) == 1,
          'Double submission of the first-use form returns to the same copy')

    choices = Document(screen(site, mailing).body)
    check('yt-news-init-audience' not in choices.forms,
          'A single approved setup covers the mailing and recipient selection when consent is ready')
    check('yt-news-review-audience' in choices.forms and 'Harbour readers' in ''.join(choices.text)
          and any(i.get('name') == 'lists[]' and i.get('value') == str(list_id) for i in choices.all('input')),
          'The newsletter offers the active list with its published notice')
    capture = review(site, mailing, [list_id])
    check(capture['campaign'] == mailing and snapshots(site) == [], 'Review alone saves no recipients')
    response = submit(site, capture)
    selected, = snapshots(site)
    totals = json.loads(selected['payload'])['counts']
    check(response.status == 303 and param(response.location, 'snapshot') == selected['id']
          and selected['campaign_id'] == mailing and totals['unique'] == 1 and totals['excluded'] == 1,
          'Saving recipients includes the confirmed test member and excludes the pending member')

    current = Document(newsletters(site, draft).body).forms[FORM]
    check(current['setup'] == '0' and current['request_id'] != mailing and count(site) == 1,
          'Returning to preview skips setup and creates no second copy')
    image.unlink()
    check(submit(site, current).status == 409, 'A missing reviewed image prevents creating a new copy')
    image.write_bytes(png)
    assert run(site, args(draft) + r"""
        $record = \YTNews\NewsletterDrafts::find($args[0]);
        $profile = $record['profile'];
        $profile['subject'] = 'Updated after preview';
        echo json_encode(!is_wp_error(\YTNews\NewsletterDrafts::saveProfile($record['id'],$record['revision'],$profile)));
    """)
    check(submit(site, current).status == 409 and count(site) == 1 and raw(site, mailing) == saved,
          'An intervening edit requires a fresh preview and leaves the earlier copy intact')

    old_route = Document(newsletters(site, draft).body).forms[FORM]
    smtp = run_path(str(HERE / 'smtp-trial-settings.py'))
    early = smtp['EARLY']
    settings = site.request('admin', '/wp-admin/admin.php?page=yt-news-settings', early=early,
                            after=r'\YTNews\VisitorContact::settings();')
    change = Document(settings.body).forms[smtp['SETTINGS']] | dict(route='smtp', host=smtp['HOST'], port='587',
                                                                   username=smtp['USER'], password=smtp['PASSWORD'])
    assert param(site.request('post', post=change, early=early).location, 'delivery_result') == 'saved'
    check(site.request('post', post=old_route, early=early).status == 409 and count(site) == 1,
          'Changing the default mail method before continuing requires a fresh preview')
    refreshed = site.request('admin', NEWSLETTERS + '&preview=' + str(draft), early=early,
                             after=r'\YTNews\NewsletterAdmin::screen();')
    fresh = Document(refreshed.body).forms[FORM]
    response = site.request('post', post=fresh, early=early)
    second = raw(site, fresh['request_id'])
    check(fresh['route'] == 'smtp' and response.status == 303 and second['route_intent'] == 'smtp'
          and second['subject'] == 'Updated after preview' and count(site) == 2,
          'A fresh preview uses dedicated SMTP and the latest newsletter revision')
    check(raw(site, mailing) == saved and snapshots(site) == [selected] and state(site)[2] and cron_hooks(site) == hooks
          and not (site.work / 'attempts').exists() and run(site, "echo json_encode(!get_option('yt_news_test_receipts_v1'));"),
          'Earlier mailings and recipients stay intact, with no email test, SMTP attempt, schedule or subscriber delivery')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) != 2 or os.getenv('YT_NEWS_DISPOSABLE') != 'yes':
        raise SystemExit('YT_NEWS_DISPOSABLE=yes python3 tests/editor/newsletter-flow.py CANDIDATE.zip')
    with Site(plugin=sys.argv[1]) as site:
        exercise(site)
