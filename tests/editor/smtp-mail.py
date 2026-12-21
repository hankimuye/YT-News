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

# Only literal fixture data. The PHP interceptor maps the expected URI to loopback.
IPV4, IPV6 = '93.184.216.34', '2606:2800:0220:0001:0248:1893:25C8:1946'
DEADLINES = {
    'slow_tls': ('blocked', 'tls'),
    'cumulative': ('uncertain', 'final'), 'slow_rcpt': ('blocked', 'recipient'),
    'partial_final': ('uncertain', 'final'), 'slow_quit': ('accepted', 'final'),
}
CASES = {
    'split_reply': ('accepted', 'final'), 'full_budget': ('uncertain', 'final'),
    'ok': ('accepted', 'final'), 'missing_tls': ('blocked', 'tls'),
    'bad_cert': ('blocked', 'tls'), 'untrusted': ('blocked', 'tls'),
    'auth_fail': ('blocked', 'authentication'),
    'rcpt_temp': ('transient', 'recipient'), 'rcpt_perm': ('permanent', 'recipient'),
    'data_temp': ('transient', 'final'), 'data_perm': ('permanent', 'final'),
    'lost_reply': ('uncertain', 'final'), 'timeout': ('uncertain', 'final'),
    **DEADLINES,
}


def invoke(root, args):
    p = subprocess.run([os.environ['YT_NEWS_PHP'], '-d',
                        'disable_functions=mail,exec,system,fsockopen,curl_exec,dns_get_record,gethostbyname,gethostbynamel',
                        '-d', 'sendmail_path=/bin/false', '-d', 'allow_url_fopen=0', '-d', 'display_errors=stderr',
                        '-d', 'zend.exception_ignore_args=1', str(HERE / 'smtp-fixture.php'), root],
                       capture_output=True, input=json.dumps(args).encode(), timeout=14)
    if p.returncode or p.stderr:
        raise AssertionError('PHP fixture failed or emitted diagnostics, exit ' + str(p.returncode))
    return json.loads(p.stdout), p.stdout


def exercise(root, mode, case):
    label = mode + ' ' + case
    with Capture(mode, case) as server:
        args = dict(host='smtp.example.invalid', port=587 if mode == 'starttls' else 465,
                    to='reader+garden@example.invalid', username=server.username, password=server.password,
                    local=server.port, ca=server.ca, answers=[IPV4, IPV6] if mode == 'starttls' else [IPV6, IPV4])
        if case in DEADLINES:
            args['budget_ms'] = 1200
        result, raw = invoke(root, args)
        if case in DEADLINES:
            elapsed = result['elapsed_ms']
            check(1100 <= elapsed <= 1500, f'{label} respects one 1200 ms budget ({elapsed:.0f} ms)')
        if case == 'slow_tls':
            check(server.handshake_seen, label + ' started the TLS handshake')
        if case == 'full_budget':
            elapsed = result['elapsed_ms']
            check(9800 <= elapsed <= 10500, f'{label} stops after the default 10 s ({elapsed:.0f} ms)')
        status, stage = CASES[case]
        check(result['result'] == {'stage': stage, 'status': status}, label + ' reports ' + status + ' at ' + stage)
        check(result['unchanged'] and result['lookups'] == result['opens'] == server.connection_count == 1,
              label + ' one lookup and connection, no retry or WordPress fallback')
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
                          ('URL with user information', {'host':'user@smtp.example.invalid'}),
                          ('host with port', {'host':'smtp.example.invalid:587'}),
                          ('host list', {'host':'smtp.example.invalid;other.example.invalid'}),
                          ('private IP', {'host':'127.0.0.1'}), ('plaintext port', {'port':25}),
                          ('missing password', {'password':''}), ('real address', {'to':'reader@example.org'}),
                          ('zero budget', {'budget_ms':0}), ('excessive budget', {'budget_ms':10001}),
                          ('extra header', {'to':'a@example.invalid\r\nBcc: other@example.invalid'})]:
        result, _ = invoke(root, args | change)
        check(result['result'] == {'status':'blocked', 'stage':'configuration'}
              and result['unchanged'] and result['lookups'] == result['opens'] == 0, 'Reject ' + label + ' before lookup')

    rejected = {
        'no addresses': [], 'invalid answer type': [False], 'name instead of IP': ['smtp.example.invalid'],
        'IPv4 loopback': ['127.0.0.1'], 'private IPv4': ['10.0.0.1'], 'link-local IPv4': ['169.254.169.254'],
        'IPv4 multicast': ['224.0.0.1'], 'IPv6 loopback': ['::1'], 'private IPv6': ['fd00::1'],
        'legacy relay': ['192.88.99.1'], 'shared address space': ['100.64.0.1'],
        'translated address': ['64:ff9b::a00:1'], '6to4 address': ['2002:7f00:1::1'],
        'IPv6 documentation address': ['3fff:123::1'], 'IPv6 scope ID': ['fe80::1%lo'],
        'link-local IPv6': ['fe80::1'], 'IPv6 multicast': ['ff02::1'], 'mapped IPv4': ['::ffff:127.0.0.1'],
        'mixed IPv4 and private IPv6': [IPV4, 'fd00::1'], 'mixed IPv6 and private IPv4': [IPV6, '192.168.1.1'],
    }
    cases = {label: dict(answers=values) for label, values in rejected.items()}
    cases.update({'resolver exception': dict(lookup_error=True), 'late answer': dict(lookup_late=True, budget_ms=100)})
    for label, change in cases.items():
        result, raw = invoke(root, args | change)
        check(result['result'] == {'status':'blocked', 'stage':'resolution'} and result['lookups'] == 1
              and result['opens'] == 0 and result['unchanged'] and b'Private resolver diagnostic' not in raw,
              'Reject ' + label + ' without connecting')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) != 2 or os.getenv('YT_NEWS_DISPOSABLE') != 'yes':
        raise SystemExit('YT_NEWS_DISPOSABLE=yes python3 tests/editor/smtp-mail.py CANDIDATE.zip')
    with tempfile.TemporaryDirectory() as root:
        with zipfile.ZipFile(sys.argv[1]) as plugin:
            plugin.extractall(root)
        invalid(root)
        for mode in ('starttls', 'implicit'):
            for case in CASES:
                if case not in ('missing_tls', 'full_budget') or mode == 'starttls':
                    exercise(root, mode, case)
