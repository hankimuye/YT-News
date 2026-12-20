"""Loopback qualification of the packaged adapter with WordPress's PHPMailer."""
import base64
import json
import os
from pathlib import Path
from runpy import run_path
import subprocess
import sys
import tempfile
import zipfile

HERE = Path(__file__).resolve().parent
message = run_path(str(HERE / 'wordpress-mail.py'))
inspect_message, check = message['inspect_message'], message['check']
from smtp_capture import Capture

CASES = {
    'ok': ('accepted', 'final'), 'missing_tls': ('blocked', 'tls'),
    'bad_cert': ('blocked', 'tls'), 'untrusted': ('blocked', 'tls'),
    'auth_fail': ('blocked', 'authentication'),
    'rcpt_temp': ('transient', 'recipient'), 'rcpt_perm': ('permanent', 'recipient'),
    'data_temp': ('transient', 'final'), 'data_perm': ('permanent', 'final'),
    'lost_reply': ('uncertain', 'final'), 'timeout': ('uncertain', 'final'),
}


def invoke(root, args):
    p = subprocess.run([os.environ['YT_NEWS_PHP'], '-d', 'disable_functions=mail,exec,system,fsockopen,curl_exec',
                        '-d', 'sendmail_path=/bin/false', '-d', 'allow_url_fopen=0', '-d', 'display_errors=stderr',
                        '-d', 'zend.exception_ignore_args=1', str(HERE / 'smtp-fixture.php'), root],
                       capture_output=True, input=json.dumps(args).encode(), timeout=10)
    if p.returncode or p.stderr:
        raise AssertionError('PHP fixture failed or emitted diagnostics, exit ' + str(p.returncode))
    return json.loads(p.stdout), p.stdout


def exercise(root, mode, case):
    label = mode + ' ' + case
    with Capture(mode, case) as server:
        args = dict(host='smtp.example.invalid', port=587 if mode == 'starttls' else 465,
                    to='reader+garden@example.invalid', username=server.username, password=server.password,
                    local=server.port, ca=server.ca)
        result, raw = invoke(root, args)
        status, stage = CASES[case]
        check(result['result'] == {'stage': stage, 'status': status}, label + ' reports ' + status + ' at ' + stage)
        check(result['unchanged'] and result['opens'] == server.connection_count == 1,
              label + ' one connection, no retry or WordPress fallback')
        check((not server.auth_count if stage == 'tls' else server.auth_count == 1 and server.encrypted)
              and len(server.messages) == int(stage == 'final'), label + ' TLS before login, expected DATA count')
        captured = b''.join(data for _, _, data in server.messages)
        check(all(value not in raw + captured for token in (server.username, server.password)
                  for value in (token.encode(), base64.b64encode(token.encode()))), label + ' no credential disclosure')
        if case == 'ok':
            sender, recipients, wire = server.messages[0]
            check(sender == result['from'] and recipients == [args['to']], label + ' one envelope recipient')
            inspect_message(result, wire)


def invalid(root):
    args = dict(host='smtp.example.invalid', port=587, to='reader@example.invalid',
                username='fixture', password='fixture', local=0, ca='')
    for label, change in [('unapproved host', {'host':'other.example.invalid'}),
                          ('host list', {'host':'smtp.example.invalid;other.example.invalid'}),
                          ('private IP', {'host':'127.0.0.1'}), ('plaintext port', {'port':25}),
                          ('missing password', {'password':''}), ('real address', {'to':'reader@example.org'}),
                          ('extra header', {'to':'a@example.invalid\r\nBcc: other@example.invalid'})]:
        result, _ = invoke(root, args | change)
        check(result['result'] == {'status':'blocked', 'stage':'configuration'}
              and result['unchanged'] and result['opens'] == 0, 'Reject ' + label + ' without opening a connection')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) != 2 or os.getenv('YT_NEWS_DISPOSABLE') != 'yes':
        raise SystemExit('YT_NEWS_DISPOSABLE=yes python3 tests/editor/smtp-mail.py CANDIDATE.zip')
    with tempfile.TemporaryDirectory() as root:
        with zipfile.ZipFile(sys.argv[1]) as plugin:
            plugin.extractall(root)
        invalid(root)
        for mode in ('starttls', 'implicit'):
            for case in CASES:
                if case != 'missing_tls' or mode == 'starttls':
                    exercise(root, mode, case)
