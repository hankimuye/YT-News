"""Compare the private download and two isolated captures of a pending visitor request."""
import base64
from pathlib import Path
from runpy import run_path
import sys

HERE = Path(__file__).resolve().parent
notice = run_path(str(HERE / 'confirmation-notice.py'))
flow = notice['flow']
smtp = run_path(str(HERE / 'smtp-mail.py'))
from audience import SERVICE, run, submit
from roundtrip import check
from smtp_capture import Capture
from worker import WorkerSite

WP = SERVICE + (HERE / 'wordpress-mail-fixture.php').read_text().removeprefix('<?php')
parser = flow['BytesParser'](policy=flow['policy'].default.clone(raise_on_defect=True))
OTHER = 'other@example.invalid'


def inspect(label, wire, original, url, to):
    msg = parser.parsebytes(wire)
    check(msg.get_all('To') == [to] and len(msg['To'].addresses) == 1
          and all(key not in msg for key in ('Cc', 'Bcc', 'Reply-To', 'List-Unsubscribe', 'List-Unsubscribe-Post'))
          and msg.get_all('X-YT-News-Purpose') == ['confirmation'] and msg.get_all('X-YT-News-Test') == ['capture-only']
          and all(msg.get_all(key) == [original[key]] for key in ('Subject', 'From', 'Message-ID', 'Date')),
          label + ' has the original recipient, sender, subject and request identity')
    parts = list(msg.iter_parts())
    check(msg.get_content_type() == 'multipart/alternative'
          and [p.get_content_type() for p in parts] == ['text/plain', 'text/html']
          and all(p.get_content_charset() == 'utf-8' and not p.is_attachment()
                  and p.get_content().count(url) == 1 for p in parts)
          and [p.get_payload(decode=True) for p in parts] == [p.get_payload(decode=True) for p in original.iter_parts()],
          label + ' preserves the private link and both UTF-8 alternatives byte for byte')


def exercise(site, case, name, locale, port):
    page = flow['issue'](site, case)
    form, url = page.forms[flow['FORM']], flow['link'](page)
    to = 'confirmation-' + name + '@example.invalid'
    download = submit(site, form)
    assert download.status == 200
    original = parser.parsebytes(download.body.encode('ascii'))
    before = flow['state'](site)

    def wordpress(fields, destination):
        return site.request('admin', post=dict(confirmation=fields, to=destination), after=WP).json

    bad = wordpress(form | {'binding': '0' * 64}, to)
    wrong = wordpress(form, OTHER)
    check(bad['status'] == 'unavailable' and bad['source'] is None and wrong['status'] == 'blocked'
          and all(r['calls'] == 0 and not r['wire'] for r in (wrong, bad)),
          locale + ' WordPress rejects a changed binding or mailbox before mail hooks')
    wp = wordpress(form, to)
    check(wp['source']['locale'] == locale and wp['status'] == 'captured'
          and wp['calls'] == len(wp['wire']) == 1 and wp['to'] == [to],
          locale + ' WordPress captures one confirmation for the pending address')
    inspect(locale + ' WordPress', base64.b64decode(wp['wire'][0], validate=True), original, url, to)

    # The runner passes the verified source by stdin only. WordPress still cannot open sockets.
    root = site.work / 'wp-content/plugins'
    mode = 'starttls' if port == 587 else 'implicit'

    def attempt(server, recipient):
        return smtp['invoke'](root, dict(
            confirmation=wp['source'], url=url, id=form['request'], to=recipient, host='smtp.example.invalid',
            port=port, local=server.port, ca=server.ca, username=server.username, password=server.password,
            answers=[smtp['IPV4' if port == 587 else 'IPV6']]))

    with Capture(mode, 'rcpt_perm') as server:
        rejected, raw = attempt(server, to)
        check(rejected['result'] == {'stage': 'recipient', 'status': 'permanent'} and rejected['unchanged']
              and server.connection_count == 1 and not server.messages and form['token'].encode() not in raw,
              locale + ' SMTP recipient rejection stops before message content without a retry or fallback')

    with Capture(mode, 'ok') as server:
        wrong, _ = attempt(server, OTHER)
        check(wrong['result']['status'] == 'blocked' and wrong['unchanged']
              and wrong['opens'] == wrong['lookups'] == server.connection_count == 0,
              locale + ' SMTP rejects a different fictional mailbox before lookup')
        result, raw = attempt(server, to)
        check(result['result'] == {'stage': 'final', 'status': 'accepted'} and result['unchanged']
              and form['token'].encode() not in raw and server.encrypted
              and server.connection_count == server.auth_count == len(server.messages) == 1
              and server.messages[0][:2] == ('confirmation@example.invalid', [to]),
              locale + ' SMTP captures one confirmation over TLS without a WordPress fallback')
        inspect(locale + ' SMTP', server.messages[0][2], original, url, to)

    token = url.split('#')[1]
    check(len(flow['review'](site, token)) == 1 and flow['state'](site) == before
          and notice['events'](site, case)[-1]['state'] == 'pending' and notice['proof'](site, case) is False,
          locale + ' both captures and visitor review leave consent pending and add no receipts')
    notice['confirm'](site, token)
    check(notice['proof'](site, case) is True and wordpress(form, to)['status'] == 'unavailable',
          locale + ' explicit confirmation grants eligibility and prevents another capture')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) != 2:
        raise SystemExit('python3 tests/editor/confirmation-mail.py CANDIDATE.zip')
    with WorkerSite(plugin=sys.argv[1]) as site:
        _, cases = run(site, flow['SEED'])
        exercise(site, cases['old'], 'old', 'en', 587)
        exercise(site, cases['fresh'], 'fresh', 'nl', 465)
