"""Private .eml from the one-time approval page. Only the disposable recorder can receive mail."""
import json
from pathlib import Path
from runpy import run_path
import sys

trial = run_path(str(Path(__file__).with_name('wordpress-trial.py')))
from audience import Document, run
from roundtrip import check
from worker import WorkerSite

DOWNLOAD = 'yt-news-review-download'
state = trial['state']


def review(site):
    form = trial['forms'](site)[trial['FORM']] | trial['IDENTITY']
    confirmation, page = trial['review_page'](site, form)
    download = Document(page.body).forms[DOWNLOAD]
    assert download['action'] == 'yt_news_wordpress_trial' and download['step'] == 'download'
    assert 'approve' not in download and len({row['_wpnonce'] for row in (form, download, confirmation)}) == 3
    assert {k: v for k, v in download.items() if k not in ('step', '_wpnonce')} == {
        k: v for k, v in confirmation.items() if k not in ('step', '_wpnonce', 'approve')}
    return form, download, confirmation


def request(site, fields, early='', case='normal'):
    reply = site.request('post', post=fields,
                         early=f"define('TRIAL_CASE','{case}');" + trial['FIXTURE'] + early)
    assert json.loads((site.work / 'trial.json').read_text()) == [], 'The download called a mailer'
    assert not any(v in str(reply.headers) for v in trial['IDENTITY'].values())
    return reply


def reject(site, fields, label, statuses=(403,), **kwargs):
    before = state(site)
    reply = request(site, fields, **kwargs)
    check(reply.status in statuses and 'content-disposition' not in reply.headers
          and 'message/rfc822' not in str(reply.headers) and 'MIME-Version:' not in reply.body
          and not any(v in reply.body for v in trial['IDENTITY'].values()) and state(site) == before,
          label + ' returns no attachment, makes no handoff and leaves the allowance intact')


def activity(site):
    return run(site, r'echo json_encode(\YTNews\RehearsalBudget::testActivity($wpdb));')


def inspect(reply, fields):
    check(reply.status == 200 and 'no-store' in str(reply.headers.get('cache-control'))
          and 'message/rfc822' in str(reply.headers.get('content-type'))
          and 'sandbox' in str(reply.headers.get('content-security-policy'))
          and 'attachment; filename="yt-news-test-preview.eml"' in str(reply.headers.get('content-disposition')),
          'The private attachment uses a fixed filename and cannot be cached')
    msg = trial['BytesParser'](policy=trial['policy'].default.clone(raise_on_defect=True)).parsebytes(
        reply.body.encode('ascii'))
    check(msg.get_all('To') == [fields['mailbox']] and len(msg['To'].addresses) == 1
          and len(msg.get_all('From', [])) == len(msg['From'].addresses) == 1
          and msg['From'].addresses[0].display_name == fields['sender']
          and msg['From'].addresses[0].addr_spec == fields['from']
          and msg.get_all('Reply-To') == [fields['from']]
          and msg.get_all('Subject') == ['[YT News test] This week in the garden']
          and not any(h in msg for h in ('Cc', 'Bcc', 'Resent-To', 'List-Unsubscribe', 'List-Unsubscribe-Post')),
          'The file preserves the reviewed sender, reply address, subject and only one recipient')
    parts = list(msg.iter_parts())
    check(msg.get_all('X-YT-News-Test') == ['capture-only'] and len(msg.get_all('Message-ID', [])) == 1
          and msg.get_content_type() == 'multipart/alternative'
          and [p.get_content_type() for p in parts] == ['text/plain', 'text/html']
          and all(p.get_content_charset() == 'utf-8' and not p.is_attachment() for p in parts)
          and all(fields[key] not in p.get_content() for p in parts
                  for key in ('_wpnonce', 'mailbox', 'mail_path', 'transport', 'request')),
          'Both private UTF-8 alternatives exclude recipient details and approval fields')
    return msg


def exercise(site):
    site.now = run(site, 'echo json_encode(time());')
    before = state(site)
    original, download, confirm = review(site)
    check(state(site) == before and not before[1], 'The review offers independent signatures without using a slot')
    reject(site, download | {'_wpnonce': original['_wpnonce']}, 'Review signature used to download')
    reject(site, download | {'_wpnonce': confirm['_wpnonce']}, 'Send signature used to download')
    reject(site, confirm | {'_wpnonce': download['_wpnonce']}, 'Download signature used to send')
    reject(site, download | {'approve': '1'}, 'Approval flag added to a download')
    reject(site, download | {'step': 'review'}, 'Download submitted as a review')
    for key, value in [('from', 'different@example.org'), ('sender', 'New sender'),
                       ('mailbox', 'different@example.net'), ('mailbox', ['reader@example.net']),
                       ('mail_path', 'a' * 64), ('transport', 'b' * 64), ('issued', str(site.now - 1)),
                       ('request', '00000000-0000-4000-8000-000000000001'), ('revision', 'f' * 64),
                       ('bcc', 'extra@example.net')]:
        reject(site, download | {key: value}, 'Changed ' + key, (403, 409))
    for cap in ('yt_news_setup_site', 'yt_news_manage_transport_secrets', 'yt_news_test_transport'):
        reject(site, download, 'Revoked ' + cap, early=trial['DENY'].replace('CAP', cap))
    reject(site, download, 'Restore hold', (409, 503), early=trial['HOLD'])
    reject(site, download, 'Failed receipt write', (503,), case='reserve')
    reply = request(site, download)
    copy = inspect(reply, download)
    saved = state(site)
    check(saved[0] == before[0] and len(saved[1]) == 1 and len(saved[1][0]) == 3
          and saved[1][0][0] != confirm['request'] and activity(site)['entries'] == [],
          'One private download uses one independent slot and creates no delivery result')
    site.now += 1
    check(request(site, download).body == reply.body and state(site) == saved,
          'Downloading again gives the same bytes and reuses the original receipt')
    reject(site, download | {'mailbox': 'another@example.net'}, 'Changed recipient on replay', (403, 409))
    outcome, calls, _ = trial['post'](site, confirm)
    assert outcome == 'test_accepted' and len(calls) == 1
    sent = trial['inspect'](calls[0], confirm)
    check(copy['Message-ID'] != sent['Message-ID']
          and all(copy.get_all(h) == sent.get_all(h) for h in ('To', 'Reply-To', 'Subject'))
          and [p.get_payload(decode=True) for p in copy.iter_parts()] ==
              [p.get_payload(decode=True) for p in sent.iter_parts()],
          'An approved handoff uses a different message ID but preserves both downloaded bodies byte for byte')
    after = state(site)
    check(after[0] == before[0] and after[1][:-1] == saved[1] and after[1][-1][0] == confirm['request']
          and after[1][-1][3] == 'test_accepted' and request(site, download).body == reply.body
          and trial['post'](site, confirm)[:2] == ('test_accepted', []) and state(site) == after,
          'Approval uses a second slot and neither replay duplicates the message or its result')
    for _ in range(3):
        assert request(site, review(site)[1]).status == 200
    fresh = review(site)[1]
    full = state(site)
    reject(site, fresh, 'Sixth new request in one minute', (429,))
    check(len(full[1]) == 5 and request(site, download).body == reply.body and state(site) == full,
          'The earlier copy stays downloadable at the minute limit')
    # Model 45 older downloads, one a minute. Only the oldest leaves the window in one second.
    site.now += 60
    assert run(site, r"""
        $key='yt_news_test_receipts_v1';
        $rows=json_decode(substr(get_option($key),65),true);
        $older=[];
        for ($i=0; $i<45; ++$i) {
            $older[]=[wp_generate_uuid4(),\YTNews\time()-3599+$i*60,hash('sha256','older-'.$i)];
        }
        $json=json_encode(array_merge($older,$rows));
        // Keep the existing receipt row's exact autoload marker, as the reservation writer does.
        echo json_encode(1 === $wpdb->update($wpdb->options, ['option_value'=>hash('sha256',$json).'.'.$json],
            ['option_name'=>$key, 'autoload'=>'no']));
    """)
    report = activity(site)
    check(report['hour'] == 50 and report['minute'] == 0
          and [r['result'] for r in report['entries']] == ['accepted'],
          'The shared allowance counts fifty slots but reports just the approved handoff')
    reject(site, fresh, 'Hourly limit despite an empty minute', (429,))
    check(request(site, download).body == reply.body and activity(site) == report,
          'The earlier copy remains available at the hourly limit')
    site.now += 1
    check(request(site, fresh).status == 200 and activity(site)['minute'] == 1,
          'The next download can use a slot as soon as the oldest receipt expires')
    site.now = int(download['issued']) + 900
    reject(site, download, 'Expired review even on replay', (409,))


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) != 2:
        raise SystemExit('python3 tests/editor/review-download.py CANDIDATE.zip')
    with WorkerSite(plugin=sys.argv[1]) as site:
        exercise(site)
