"""Check the real WordPress mail pipeline with an in-memory capture on a disposable site."""
import base64
from pathlib import Path
import sys

# Exclude our own email.py while importing the standard library parser.
directory = Path(__file__).resolve().parent
sys.path = [p for p in sys.path if Path(p).resolve() != directory]
from email import policy
from email.parser import BytesParser
sys.path.insert(0, str(directory))

from audience import run
from campaigns import raw
from rehearsal import prepare
from roundtrip import check
from worker import WorkerSite


def inspect(result):
    check(bool(result['checks']), 'WordPress capture returned its safety checks')
    for label, passed in result['checks'].items():
        check(passed is True, label)

    inspect_message(result, base64.b64decode(result['wire'], validate=True))


def inspect_message(result, wire):
    msg = BytesParser(policy=policy.default.clone(raise_on_defect=True)).parsebytes(wire)
    check(len(msg.get_all('To', [])) == 1 and str(msg['To']) == result['to']
          and result['to'].lower().endswith('@example.invalid') and len(msg['To'].addresses) == 1
          and all(key not in msg for key in ('Cc', 'Bcc', 'List-Unsubscribe', 'List-Unsubscribe-Post')),
          'Exactly one synthetic recipient and no automatic unsubscribe headers')
    check(all(len(msg.get_all(key, [])) == 1 for key in ('From', 'Reply-To', 'Subject'))
          and len(msg['From'].addresses) == 1 and msg['From'].addresses[0].display_name == result['sender']
          and msg['From'].addresses[0].addr_spec == result['from'] and str(msg['Reply-To']) == result['reply']
          and str(msg['Subject']) == result['subject'], 'Decoded subject, sender and reply address match the preview')
    check(msg.get_all('Message-ID') == ['<' + result['id'] + '@example.invalid>']
          and msg.get_all('X-YT-News-Test') == ['capture-only'], 'Request identity and capture label are preserved')
    parts = list(msg.iter_parts())
    check(msg.get_content_type() == 'multipart/alternative'
          and [p.get_content_type() for p in parts] == ['text/plain', 'text/html']
          and all(p.get_content_charset() == 'utf-8' and not p.is_attachment() for p in parts),
          'Exactly two UTF-8 alternatives with no attachments')
    for fmt, part in zip(('text', 'html'), parts):
        body = part.get_payload(decode=True)
        check(body == base64.b64decode(result[fmt], validate=True),
              fmt + ' matches the approved preview byte for byte')
        marker = b'href="#yt-news-unsubscribe-%s"' if fmt == 'html' else b'(#yt-news-unsubscribe-%s)'
        check(all(body.count(marker % scope) == 1 for scope in (b'list', b'all')),
              fmt + ' keeps both unsubscribe links inactive')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) != 2:
        raise SystemExit('python3 tests/editor/wordpress-mail.py CANDIDATE.zip')
    fixture = Path(__file__).with_name('wordpress-mail-fixture.php').read_text().removeprefix('<?php')
    with WorkerSite(plugin=sys.argv[1]) as site:
        campaign = prepare(site)['cases']['first'][0]
        draft = int(raw(site, campaign)['draft_id'])
        script = f'$draft={draft};\n' + fixture
        inspect(run(site, script))

        def probe(mode, previous=None, code=script):
            fields = dict(probe=mode)
            if previous is not None:
                fields['expected'] = previous
            return site.request('admin', post=fields, after=code).json

        initial, count, calls = probe('original')
        profile = initial['profile']
        check(initial['status'] == 'captured' and count == calls == 1
              and probe('original', profile) == [initial, 1, 1],
              'The same mail configuration compares equal across different WordPress requests')
        blocked = dict(status='blocked', profile=None)
        check(probe('changed', profile) == [blocked, 0, 1],
              'A later request with a changed relay cannot use the original profile')
        check(probe('original', profile, script + '\n// Simulate a mail plugin update\n') == [blocked, 0, 0],
              'Changed mail plugin code invalidates the profile before its callback runs')
        check(probe('slow', profile) == [dict(status='uncertain', profile=None), 1, 1],
              'A WordPress hook that overruns the default 10 seconds leaves one uncertain attempt')
