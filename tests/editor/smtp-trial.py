"""Exercise the packaged dedicated SMTP test with synthetic DNS and a loopback-only TLS receiver."""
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
BytesParser, policy, check = message['BytesParser'], message['policy'], message['check']
from smtp_capture import Capture

HOST = 'smtp.example.org'
PRECHECK = ('legacy', 'host_changed', 'port_changed', 'new_login', 'invalid_host', 'wrong_route')
NO_SOCKET = ('resolver_error', 'private_answer', 'incomplete_answer')


def invoke(root, args):
    disabled = ('mail,exec,system,curl_exec,dns_get_record,gethostbyname,gethostbynamel,'
                'stream_socket_client,pfsockopen,socket_connect')
    proc = subprocess.run([os.environ['YT_NEWS_PHP'], '-d', 'disable_functions=' + disabled,
                           '-d', 'sendmail_path=/bin/false', '-d', 'allow_url_fopen=0', '-d', 'display_errors=stderr',
                           '-d', 'zend.exception_ignore_args=1', str(HERE / 'smtp-trial-fixture.php'), root],
                          capture_output=True, input=json.dumps(args).encode(), timeout=14)
    if proc.returncode or proc.stderr:
        raise AssertionError(f'CLI fixture failed or emitted diagnostics in {args["case"]}, exit {proc.returncode}')
    return json.loads(proc.stdout), proc.stdout


def inspect(result, sender, recipients, wire):
    msg = BytesParser(policy=policy.default.clone(raise_on_defect=True)).parsebytes(wire)
    check(sender == 'garden+news@example.org' and recipients == ['reader@example.net']
          and msg.get_all('To') == recipients and not any(k in msg for k in ('Cc', 'Bcc', 'List-Unsubscribe', 'Resent-To'))
          and msg.get_all('X-YT-News-Test') == ['single-recipient']
          and msg.get_all('Message-ID') == ['<' + result['id'] + '@example.org>'],
          'The dedicated SMTP envelope and headers contain only the approved recipient and request')
    check(str(msg['Subject']).startswith('[YT News test]') and len(msg['From'].addresses) == 1
          and msg['From'].addresses[0].display_name == 'Renée de Wit'
          and msg['From'].addresses[0].addr_spec == sender and msg.get_all('Reply-To') == [sender],
          'The reviewed sender, reply address and test subject reach the capture')
    parts = list(msg.iter_parts())
    check(msg.get_content_type() == 'multipart/alternative'
          and [p.get_content_type() for p in parts] == ['text/plain', 'text/html']
          and all(p.get_content_charset() == 'utf-8' and not p.is_attachment()
                  and p.get_payload(decode=True) == base64.b64decode(result[k], validate=True)
                  for p, k in zip(parts, ('text', 'html'))),
          'The approved UTF-8 test bodies match exactly without attachments')


def failures(root):
    for case in PRECHECK + NO_SOCKET + ('offline',):
        result, _ = invoke(root, dict(case=case, port=587, username='fixture', password='fixture', local=0))
        check(result['result'] == 'test_failed' and result['unchanged']
              and result['lookups'] == int(case not in PRECHECK) and result['opens'] == int(case == 'offline'),
              'Dedicated SMTP stops without fallback for ' + case)


def exercise(root, port, case, source='sample'):
    label = f'Dedicated SMTP {port} {source} {case} '
    mode = 'starttls' if port == 587 else 'implicit'
    with Capture(mode, case, host=HOST) as server:
        args = dict(case=case, port=port, source=source, username=server.username, password=server.password,
                    local=server.port, ca=server.ca)
        result, raw = invoke(root, args)
        expected = {'ok':'test_accepted', 'lost_reply':'test_uncertain'}.get(case, 'test_failed')
        check(result['result'] == expected and result['unchanged']
              and result['opens'] == result['lookups'] == server.connection_count == 1,
              label + 'reports ' + expected + ' after one attempt with no fallback')
        no_login = case in ('missing_tls', 'bad_cert', 'untrusted')
        check((not server.auth_count if no_login else server.auth_count == 1 and server.encrypted)
              and len(server.messages) == int(case in ('ok', 'data_perm', 'lost_reply')),
              label + 'authenticates only after verified TLS and never retries DATA')
        captured = b''.join(data for _, _, data in server.messages)
        check(all(value not in raw + captured for token in (server.username, server.password)
                  for value in (token.encode(), base64.b64encode(token.encode()))),
              label + 'no credentials in the message or result')
        if case == 'ok':
            inspect(result, *server.messages[0])
            if source == 'campaign':
                msg = BytesParser(policy=policy.default).parsebytes(server.messages[0][2])
                check(str(msg['Subject']) == '[YT News test] Winterpost — editie één'
                      and all('After the snow' in part.get_content() and 'Eenmalige testmail' in part.get_content()
                              for part in msg.iter_parts()),
                      label + 'preserves the saved campaign subject, article and Dutch test notice in both versions')
            elif source == 'draft':
                msg = BytesParser(policy=policy.default).parsebytes(server.messages[0][2])
                check(str(msg['Subject']) == '[YT News test] Winter reading list'
                      and all('After the snow' in part.get_content() for part in msg.iter_parts()),
                      label + 'preserves the approved draft subject and content in both versions')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) != 2 or os.getenv('YT_NEWS_DISPOSABLE') != 'yes':
        raise SystemExit('YT_NEWS_DISPOSABLE=yes python3 tests/editor/smtp-trial.py CANDIDATE.zip')
    with tempfile.TemporaryDirectory() as root:
        with zipfile.ZipFile(sys.argv[1]) as plugin:
            plugin.extractall(root)
        failures(root)
        for port in (587, 465):
            exercise(root, port, 'ok', source='draft')
            exercise(root, port, 'ok', source='campaign')
            for case in ('ok', 'bad_cert', 'untrusted', 'auth_fail', 'rcpt_temp', 'data_perm', 'lost_reply'):
                exercise(root, port, case)
        exercise(root, 587, 'missing_tls')
