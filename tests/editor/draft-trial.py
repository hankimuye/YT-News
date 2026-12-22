"""One reviewed draft on disposable WordPress. Reuse the local-only mail recorder."""
import json
from pathlib import Path
from runpy import run_path
import sys

trial = run_path(str(Path(__file__).with_name('wordpress-trial.py')))
from audience import Document, run
from campaigns import state as campaign_state
from rehearsal import args
from rename import NEWSLETTERS, draft_state
from roundtrip import check, param, wp_image
from worker import WorkerSite

FORM, FIXTURE, IDENTITY = trial['FORM'], trial['FIXTURE'], trial['IDENTITY']
post, state = trial['post'], trial['state']
BINDING = ('draft', 'draft_revision', 'draft_digest')
SUBJECT = 'Harbour notes — winter edition'
HEADLINE = 'At the lighthouse'
COPY = 'The first ferry sails at dawn.'


def setup(site):
    wp_image(site)
    return run(site, args(SUBJECT, HEADLINE, COPY) + r"""
        if ($f->initialize() !== true) throw new RuntimeException('Initialization failed');
        $layout = \YTNews\NewsletterLayout::sample('5.0.59');
        $section = $layout->children[0];
        $section->children = [$section->children[0]];
        $column = $section->children[0]->children[0];
        $column->children[0]->props->content = $args[1];
        $column->children[1]->props->content = '<p>'.$args[2].'</p>';
        $column->children[] = (object) ['type'=>'image', 'props'=>(object) [
            'image'=>'wp-content/uploads/2026/12/garden.png', 'image_alt'=>'Harbour view',
        ]];
        $draft = \YTNews\NewsletterDrafts::create('Private working title', $layout, '5.0.59');
        $profile = $draft['profile'];
        $profile['subject'] = $args[0];
        $saved = \YTNews\NewsletterDrafts::saveProfile($draft['id'], $draft['revision'], $profile);
        $other = \YTNews\NewsletterDrafts::create('Second draft', $layout, '5.0.59');
        $uid = wp_insert_user(['user_login'=>'draft_editor', 'user_pass'=>wp_generate_password(), 'role'=>'subscriber']);
        $user = new WP_User($uid);
        foreach (['edit_theme_options','yt_news_edit_newsletters','yt_news_test_transport'] as $cap) $user->add_cap($cap);
        echo json_encode([$saved['id'], $other['id'], $uid]);
    """)


def preview(site, draft, uid=1, early=''):
    reply = site.request('admin', NEWSLETTERS + '&preview=' + str(draft), uid=uid, early=FIXTURE + early,
                         after=r'\YTNews\NewsletterAdmin::screen();')
    assert reply.status == 200
    return Document(reply.body).forms


def inspect(call, approval, reviewed):
    trial['inspect'](call, approval)
    wire = ('To: ' + call['to'] + '\r\nSubject: ' + call['subject'] + '\r\n'
            + call['headers'] + call['body']).encode()
    msg = trial['BytesParser'](policy=trial['policy'].default.clone(raise_on_defect=True)).parsebytes(wire)
    plain, html = [part.get_content() for part in msg.iter_parts()]
    check(str(msg['Subject']) == '[YT News test] ' + SUBJECT
          and plain.strip().replace('\r\n', '\n') in reviewed.replace('\r\n', '\n'),
          'The private working title stays out of the subject and the text matches the review')
    check('garden.png' in html and 'Harbour view' in plain and all(
        HEADLINE in body and COPY in body and 'This week in the garden' not in body
        and all(value not in body for value in (approval['_wpnonce'], approval['draft_digest'], 'news@example.invalid'))
        for body in (plain, html)), 'The saved copy and image survive both alternatives with no private form data')


def exercise(site):
    site.now = run(site, 'echo json_encode(time());')
    draft, other, editor = setup(site)
    controls = preview(site, draft)
    form = controls[FORM] | IDENTITY
    download = controls['yt-news-download']
    check(form['draft'] == str(draft) and form['draft_revision'] == download['revision'] == '2'
          and form['draft_digest'] == download['digest'] and 'yt-news-test-capture' in controls,
          'The trial starts from the same saved revision and media as the private download')
    delegated = preview(site, draft, editor)
    check(FORM not in delegated and 'yt-news-test-capture' in delegated and FORM not in preview(site, draft, early=trial['HOLD']),
          'A delegated tester retains offline downloads only and a restore hold hides the trial')
    before = state(site)
    original, campaign = draft_state(site, draft), campaign_state(site)
    approval, calls, page = post(site, form)
    document = Document(page.body)
    reviewed = ''.join(document.text)
    preview_html = trial['review_html'](document)
    check('[YT News test] ' + SUBJECT in preview_html.text and HEADLINE in preview_html.text
          and COPY in preview_html.text and 'Image — Harbour view' in preview_html.text
          and 'garden.png' not in document.all('iframe')[0]['srcdoc'],
          'The HTML review shows the saved draft and image description without loading or embedding the image')
    check(not calls and approval['step'] == 'confirm' and approval['request'] == form['request']
          and all(approval[k] == form[k] for k in BINDING)
          and '[YT News test] ' + SUBJECT in reviewed and COPY in reviewed
          and any(i.get('name') == 'approve' and 'required' in i and 'checked' not in i for i in document.all('input')),
          'Review displays the specific draft, makes no handoff and requires a separate unchecked approval')

    def blocked(label, fields, early=''):
        result, calls, _ = post(site, fields, early=early)
        check(result in ('denied', 'test_stale', 'test_trial_blocked') and not calls, label + ' prevents handoff')

    for row in (form, approval):
        blocked('Removing the draft binding at ' + row['step'], {k: v for k, v in row.items() if k not in BINDING})
        blocked('Swapping the draft at ' + row['step'], row | {'draft': str(other)})
    sample = trial['forms'](site)[FORM] | IDENTITY
    blocked('Reusing the sample form for a draft', sample | {k: form[k] for k in BINDING})
    blocked('Reusing a download signature', form | {'_wpnonce': controls['yt-news-test-capture']['_wpnonce']})
    blocked('Missing approval', {k: v for k, v in approval.items() if k != 'approve'})
    blocked('Revoked newsletter access', approval, trial['DENY'].replace('CAP', 'yt_news_edit_newsletters'))
    blocked('Modified recipient', approval | {'mailbox': 'second@example.net'})
    blocked('Modified test copy', approval | {'trial_digest': '0' * 64})
    blocked('Modified draft digest', approval | {'draft_digest': '0' * 64})
    blocked('Submitted message body', approval | {'html': '<p>Replacement</p>'})
    reply = site.request('post', post=approval, uid=editor, early=FIXTURE)
    check(reply.status == 403 and not json.loads((site.work / 'trial.json').read_text()) and state(site) == before,
          'A signed approval cannot be transferred and no denied submission consumes a slot')

    result, calls, response = post(site, approval)
    check(result == 'test_accepted' and len(calls) == 1 and param(response.location, 'preview') == str(draft)
          and param(response.location, 'page') == 'yt-news-newsletters',
          'Approval hands one message to the local recorder and returns to the same draft')
    inspect(calls[0], approval, reviewed)
    after = state(site)
    check(after[0] == before[0] and len(after[1]) == 1 and post(site, approval)[:2] == ('test_accepted', [])
          and state(site) == after and draft_state(site, draft) == original and campaign_state(site) == campaign,
          'Repeat approval only reads the receipt and leaves the saved draft, settings and campaign state unchanged')

    def follow(url):
        reply = site.request('admin', url.split('#')[0], early=FIXTURE, after=r'\YTNews\NewsletterAdmin::screen();')
        assert reply.status == 200 and IDENTITY['mailbox'] not in reply.body
        return reply.body

    notice = 'id="yt-news-delivery-result"'
    check(notice not in follow(NEWSLETTERS + '&preview=' + str(other) + '&delivery_result=test_accepted')
          and 'accepted one test email' in (message := follow(response.location)) and notice not in follow(response.location),
          'An acceptance notice appears only once and only on the matching draft')
    check('id="yt-news-email-results-link"' in message and 'page=yt-news-activity#yt-news-email-results' in message,
          'The draft notice links to recent email tests without identifying the draft')
    pending = preview(site, draft)[FORM] | IDENTITY
    approved, page = trial['review_page'](site, pending)
    file_form = Document(page.body).forms['yt-news-review-download']

    def unavailable_file(label, fields, status=409):
        response = site.request('post', post=fields, early=FIXTURE)
        check(response.status == status and 'content-disposition' not in response.headers
              and not any(value in response.body for value in (COPY, IDENTITY['mailbox'], 'MIME-Version:'))
              and state(site) == after and (site.work / 'trial.json').read_text() == '[]',
              label + ' prevents download without a slot or message')

    unavailable_file('Changed test digest', file_form | {'trial_digest': '0' * 64}, 403)
    unavailable_file('Substituting a second draft', file_form | {'draft': str(other)}, 403)
    image = site.work / 'wp-content/uploads/2026/12/garden.png'
    original_png = image.read_bytes()
    site.request('admin', after=r"""
        $file = WP_CONTENT_DIR.'/uploads/2026/12/garden.png';
        $png = file_get_contents($file);
        $chunk = "tEXtTitle\0Changed";
        $extra = pack('N', strlen($chunk)-4).$chunk.pack('N', crc32($chunk));
        file_put_contents($file, substr($png, 0, -12).$extra.substr($png, -12));
    """)
    blocked('Changed image bytes', approved)
    unavailable_file('Changed image bytes', file_form)
    image.unlink()
    blocked('Missing image', approved)
    unavailable_file('Missing image', file_form)
    image.write_bytes(original_png)
    long_subject = 'A' * 159 + 'é'
    assert run(site, args(draft, long_subject) + r"""
        $d = \YTNews\NewsletterDrafts::find($args[0]);
        $p = $d['profile'];
        $p['subject'] = $args[1];
        echo json_encode(!is_wp_error(\YTNews\NewsletterDrafts::saveProfile($d['id'], $d['revision'], $p)));
    """)
    blocked('A new revision before review', pending)
    blocked('A new revision after review', approved)
    unavailable_file('A new revision after review', file_form)
    deleted, calls, page = post(site, preview(site, draft)[FORM] | IDENTITY)
    check(not calls and deleted['step'] == 'confirm' and '[YT News test] ' + long_subject in page.body,
          'A 160-character saved subject retains its final character after adding the test prefix')
    assert run(site, args(draft) + r'echo json_encode((bool)wp_delete_post($args[0], true));')
    unavailable_file('Deleting the draft', Document(page.body).forms['yt-news-review-download'])
    result, calls, response = post(site, deleted)
    check(result == 'test_stale' and not calls and 'preview=' not in response.location
          and 'draft is no longer available' in follow(response.location)
          and notice not in follow(response.location),
          'A deleted draft returns to Drafts with a one-time notice and no handoff')
    check(state(site) == after, 'Stale content and missing media consume no additional slots')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) != 2:
        raise SystemExit('python3 tests/editor/draft-trial.py CANDIDATE.zip')
    with WorkerSite(plugin=sys.argv[1]) as site:
        exercise(site)
