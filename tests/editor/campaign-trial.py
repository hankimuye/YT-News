"""Exercise saved campaign tests on disposable WordPress using a local mail recorder."""
import json
from pathlib import Path
from runpy import run_path
import sys

HERE = Path(__file__).resolve().parent
draft = run_path(str(HERE / 'draft-trial.py'))
trial = draft['trial']
offline = run_path(str(HERE / 'campaign-test.py'))
from approval import cron_hooks, saved as decisions
from audience import Document, rows as snapshots, run
from campaigns import SCREEN, URL, VERSION, raw, state as campaign_state
from rehearsal import QUEUE, apply, args, journal, prepare, status
from roundtrip import check, param, replace_existing
from worker import WorkerSite

FORM, FIXTURE, IDENTITY = trial['FORM'], trial['FIXTURE'], trial['IDENTITY']
post, state = trial['post'], trial['state']
BINDING = ('campaign', 'campaign_digest')


def controls(site, campaign, uid=1, early=''):
    reply = site.request('admin', URL + '&campaign=' + campaign, uid=uid, early=FIXTURE + early, after=SCREEN)
    assert reply.status == 200 and IDENTITY['mailbox'] not in reply.body
    return Document(reply.body).forms


def setup(site):
    source, _, editor = draft['setup'](site)
    campaigns = run(site, args(source, editor) + r"""
        if ($c->initialize() !== true) throw new RuntimeException('Campaign setup failed');
        (new WP_User($args[1]))->add_cap('yt_news_prepare_campaigns');
        $mail = $c->review($args[0])['artifact'];
        $ids = [];
        foreach (['wordpress','wordpress','smtp'] as $method) {
            $ids[] = $id = wp_generate_uuid4();
            if ($c->prepare($id,$mail->draft,$mail->revision,$mail->digest,$method) !== true) {
                throw new RuntimeException('Campaign capture failed');
            }
        }
        echo json_encode($ids);
    """)
    return source, editor, campaigns


def inspect(call, approval, saved, review):
    trial['inspect'](call, approval)
    wire = ('To: ' + call['to'] + '\r\nSubject: ' + call['subject'] + '\r\n'
            + call['headers'] + call['body']).encode()
    message = trial['BytesParser'](policy=trial['policy'].default.clone(raise_on_defect=True)).parsebytes(wire)
    plain, html = [part.get_payload(decode=True).decode('utf-8') for part in message.iter_parts()]
    # Compare the original article bytes independently of the test subject and temporary footer.
    before_footer = '<tr><td align="center" style="border-top:1px solid #D4DDE5;'
    original_html = saved['html'][saved['html'].index('<body '):saved['html'].rindex(before_footer)]
    original_text = saved['text'][:saved['text'].rindex('-' * 32)]
    check(str(message['Subject']) == '[YT News test] ' + saved['profile']['subject']
          and plain.strip().replace('\r\n', '\n') in review.replace('\r\n', '\n'),
          'The marked campaign subject and text match the approved copy')
    check(html[html.index('<body '):html.rindex(before_footer)] == original_html
          and plain[:plain.rindex('-' * 32)].replace('\r\n', '\n') == original_text
          and 'garden.png' in html and 'Harbour view' in plain and draft['COPY'] in plain
          and all(literal not in body for literal in ('Later issue', 'Later headline', approval['_wpnonce'],
                                                     approval['campaign_digest']) for body in (plain, html)),
          'Both captured articles retain the original campaign text, layout and image after editing and deleting the draft')


def exercise(site, upgrade=None):
    site.now = run(site, 'echo json_encode(time());')
    source, editor, ids = setup(site)
    first, twin, smtp = ids
    rows = {cid: raw(site, cid) for cid in ids}
    assert rows[first]['artifact'] == rows[twin]['artifact']
    if upgrade:
        version = site.request('admin', after=VERSION).body
        check(version in ('0.1.0-alpha.82', '0.1.0-alpha.83', '0.1.0-alpha.84', '0.1.0-alpha.85', '0.1.0-alpha.86', '0.1.0-alpha.87', '0.1.0-alpha.88', '0.1.0-alpha.89', '0.1.0-alpha.90')
              and (FORM in controls(site, first)) == (version != '0.1.0-alpha.82'),
              'The prior installation stored all three mailings and exposes the correct test controls')
        replace_existing(site, upgrade)
        check(site.request('admin', after=VERSION).body == '0.1.0-alpha.100'
              and all(raw(site, cid) == row for cid, row in rows.items()),
              'Alpha 96 opens all three existing campaigns without modifying them')
    prepare = site.request('admin', URL + '&draft=' + str(source), early=FIXTURE, after=SCREEN)
    check(prepare.status == 200 and 'keeps the selected mail method for test emails' in prepare.body,
          'Campaign preparation explains the effect of the saved method before creation')
    forms = controls(site, first + '&older=' + twin)
    form = forms[FORM] | IDENTITY
    download = forms[offline['FORM']]
    check(form['campaign'] == first and form['campaign_digest'] and download['campaign'] == first
          and not set(draft['BINDING']).intersection(form) and 'route' not in form,
          'One campaign offers a separate test and download without a list or audience')
    check(FORM not in controls(site, smtp), 'A campaign without its dedicated SMTP login cannot use WordPress mail')
    delegated = controls(site, first, uid=editor)
    check(FORM not in delegated and offline['FORM'] in delegated and FORM not in controls(site, first, early=trial['HOLD']),
          'Delegated testers keep the offline download and a restore hold hides the one-time test')
    before = state(site)
    draft_form = draft['preview'](site, source)[FORM] | IDENTITY
    sample = trial['forms'](site)[FORM] | IDENTITY
    assert run(site, args(source) + r"""
        $d = \YTNews\NewsletterDrafts::find($args[0]);
        $profile = $d['profile'];
        $profile['subject'] = 'Later issue';
        $next = \YTNews\NewsletterDrafts::saveProfile($d['id'],$d['revision'],$profile);
        $layout = $d['layout'];
        $layout->children[0]->children[0]->children[0]->children[0]->props->content = 'Later headline';
        $saved = \YTNews\NewsletterDrafts::save($d['id'],$next['revision'],$layout,$d['theme']);
        echo json_encode(!is_wp_error($saved));
    """)
    approval, calls, page = post(site, form)
    doc = Document(page.body)
    review = ''.join(doc.text)
    preview_html = trial['review_html'](doc)
    check('[YT News test] ' + draft['SUBJECT'] in preview_html.text and draft['HEADLINE'] in preview_html.text
          and draft['COPY'] in preview_html.text and 'Image — Harbour view' in preview_html.text
          and all(value not in ''.join(preview_html.text) for value in ('Later issue', 'Later headline', 'news@example.invalid')),
          'The HTML review keeps the frozen subject, article and image description with the temporary sender')
    check(not calls and approval['step'] == 'confirm' and approval['request'] == form['request']
          and all(approval[key] == form[key] for key in BINDING)
          and draft['SUBJECT'] in review and draft['COPY'] in review and 'Later issue' not in review
          and any(i.get('name') == 'approve' and 'required' in i and 'checked' not in i for i in doc.all('input')),
          'Review uses the prepared campaign after the source changes and requires fresh explicit approval')

    def blocked(label, fields, early=''):
        result, calls, _ = post(site, fields, early=early)
        check(result in ('denied', 'test_stale', 'test_trial_blocked') and not calls, label + ' prevents handoff')

    for fields in (form, approval):
        blocked('Swapping an identical campaign at ' + fields['step'], fields | {'campaign': twin})
        blocked('Stripping the campaign at ' + fields['step'], {k: v for k, v in fields.items() if k not in BINDING})
    for name, other in [('draft', draft_form), ('sample', sample), ('download', download)]:
        blocked('Using the ' + name + ' signature', form | {'_wpnonce': other['_wpnonce']})
    blocked('Mixing draft and campaign fields', approval | {key: draft_form[key] for key in draft['BINDING']})
    blocked('Removing approval', {k: v for k, v in approval.items() if k != 'approve'})
    blocked('Changing the recipient', approval | {'mailbox': 'other@example.net'})
    blocked('Changing the campaign digest', approval | {'campaign_digest': '0' * 64})
    blocked('Changing the campaign list position', approval | {'older': smtp})
    blocked('Submitting a recipient list', approval | {'lists': '1,2'})
    blocked('Overriding the saved mail method', approval | {'route': 'smtp'})
    for cap in ('yt_news_prepare_campaigns', 'yt_news_test_transport'):
        blocked('Revoking ' + cap, approval, trial['DENY'].replace('CAP', cap))
    blocked('Placing a restore hold', approval, trial['HOLD'])

    def follow(url):
        response = site.request('admin', url.split('#')[0], early=FIXTURE, after=SCREEN)
        assert response.status == 200 and IDENTITY['mailbox'] not in response.body
        return response.body

    notice = 'id="yt-news-delivery-result"'
    image = site.work / 'wp-content/uploads/2026/12/garden.png'
    png = image.read_bytes()
    image.unlink()
    missing = site.request('post', post=doc.forms['yt-news-review-download'], early=FIXTURE)
    check(missing.status == 409 and 'content-disposition' not in missing.headers
          and (site.work / 'trial.json').read_text() == '[]' and state(site) == before,
          'Removing an image blocks the reviewed file without consuming a test slot')
    result, calls, response = post(site, approval)
    check(result == 'test_campaign_media' and not calls and param(response.location, 'campaign') == first,
          'Removing a reviewed image gives a campaign-specific error without handoff')
    check('A mailing image changed or is missing' in follow(response.location) and notice not in follow(response.location),
          'The missing image explanation appears once on the saved campaign')
    image.write_bytes(png)
    check(state(site) == before, 'Rejected attempts consume no test slots')
    assert run(site, args(source) + r'echo json_encode((bool)wp_delete_post($args[0], true));')
    result, calls, reply = post(site, approval)
    check(result == 'test_accepted' and len(calls) == 1 and param(reply.location, 'campaign') == first
          and param(reply.location, 'page') == 'yt-news-campaigns' and param(reply.location, 'older') == twin,
          'The approved copy reaches only the recorder and returns to the campaign and original list position')
    check(notice not in follow(reply.location.replace(first, twin)) and 'accepted one test email' in (message := follow(reply.location))
          and notice not in follow(reply.location), 'Only the reviewed campaign shows the acceptance notice, once')
    check('id="yt-news-email-results-link"' in message and 'page=yt-news-activity#yt-news-email-results' in message,
          'The saved mailing notice links to recent email tests without a mailing ID')
    inspect(calls[0], approval, json.loads(rows[first]['artifact']), review)
    after = state(site)
    check(post(site, approval)[:2] == ('test_accepted', []) and len(after[1]) == 1 and state(site) == after
          and before[0] == after[0] and all(raw(site, cid) == row for cid, row in rows.items())
          and campaign_state(site)[2], 'Replay preserves the receipt, unchanged records and campaign delivery block')

    # A missing original draft must neither block a fresh review nor excuse a damaged campaign.
    fresh = trial['review'](site, controls(site, first)[FORM] | IDENTITY)
    assert run(site, args(first) + r"""
        $table = $wpdb->prefix.'yt_news_campaigns';
        $changed = $wpdb->query($wpdb->prepare("UPDATE %i SET artifact=CONCAT(artifact,' ') WHERE id=%s",$table,$args[0]));
        echo json_encode($changed === 1 && !$c->find($args[0]));
    """)
    blocked('Damaging the saved campaign after review', fresh)
    check(state(site) == after, 'A damaged campaign leaves prior test history intact')


def queued(site):
    campaign = prepare(site)['cases']['first'][0]
    assert run(site, QUEUE + args(campaign) + 'echo json_encode($queue->initialize($args[0]));')
    assert apply(site, campaign, 'stage', 0) == 'ok' and status(site, campaign)['pending'] == 1

    def records():
        return (raw(site, campaign), snapshots(site), decisions(site), journal(site), cron_hooks(site))

    before = records()
    approval, page = trial['review_page'](site, controls(site, campaign)[FORM] | IDENTITY)
    attachment = site.request('post', post=Document(page.body).forms['yt-news-review-download'], early=FIXTURE)
    check(attachment.status == 200 and 'message/rfc822' in str(attachment.headers.get('content-type'))
          and (site.work / 'trial.json').read_text() == '[]' and records() == before and campaign_state(site)[2],
          'Downloading a queued mailing leaves recipients, approval, queue, schedule and delivery block unchanged')
    result, calls, _ = post(site, approval)
    check(result == 'test_accepted' and len(calls) == 1 and calls[0]['to'] == IDENTITY['mailbox']
          and records() == before and campaign_state(site)[2],
          'A test of a queued rehearsal leaves its audience, approval, queue, schedule and delivery block intact')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) not in (2, 3):
        raise SystemExit('python3 tests/editor/campaign-trial.py CANDIDATE.zip [PRIOR.zip]')
    with WorkerSite(plugin=sys.argv[-1]) as site:
        exercise(site, sys.argv[1] if len(sys.argv) == 3 else None)
    with WorkerSite(plugin=sys.argv[1]) as site:
        queued(site)
