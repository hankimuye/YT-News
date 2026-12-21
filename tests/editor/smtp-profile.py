"""Use the encrypted login saved by WordPress against a loopback-only SMTP capture."""
import base64
import os
from pathlib import Path
from runpy import run_path
import secrets
import sys

smtp = run_path(str(Path(__file__).with_name('smtp-mail.py')))
from audience import Document, run
from harness import Site
from roundtrip import check
from smtp_capture import Capture


def exercise(site, server, port):
    label = f'SMTP {port} '
    key, wrong = [base64.b64encode(secrets.token_bytes(32)).decode() for _ in range(2)]
    early = f"define('YT_NEWS_SMTP_KEY','{key}');"
    page = site.request('admin', '/wp-admin/admin.php?page=yt-news-settings', early=early,
                        after=r'\YTNews\VisitorContact::settings();')
    form = Document(page.body).forms['yt-news-delivery']
    form.update(route='smtp', port=str(port), username=server.username, password=server.password)
    saved = site.request('post', post=form, early=early)
    assert saved.status == 303 and 'delivery_result=saved' in saved.location
    settings = run(site, """echo json_encode([
        'profile'=>get_option('yt_news_delivery_v1')['smtp'], 'site'=>site_url('/'),
        'prefix'=>$wpdb->prefix, 'blog'=>(int)get_current_blog_id()]);""")
    profile = settings['profile']
    private = (server.username, server.password, key, wrong)
    check(profile['port'] == port and all(s not in str((settings, saved.headers, saved.body)) for s in private),
          label + 'WordPress saves the test login without exposing either field or key')

    # WordPress keeps sockets disabled. Only the separate CLI fixture can reach the capture.
    root = site.work / 'wp-content/plugins'
    args = dict(**settings, key=key, host='smtp.example.invalid', port=port, to='reader@example.invalid',
                local=server.port, ca=server.ca, answers=[smtp['IPV4' if port == 587 else 'IPV6']])
    cipher = bytearray(base64.b64decode(profile['ciphertext']))
    cipher[0] ^= 1
    modified = profile | {'ciphertext': base64.b64encode(cipher).decode()}
    for reason, changes in [('missing key', dict(key='')), ('wrong key', dict(key=wrong)),
                            ('changed ciphertext', dict(profile=modified)), ('different site', dict(site='https://other.invalid/')),
                            ('wrong port', dict(port=465 if port == 587 else 587))]:
        result, raw = smtp['invoke'](root, args | changes)
        check(result['result'] == {'stage': 'configuration', 'status': 'blocked'} and result['unchanged']
              and result['lookups'] == result['opens'] == server.connection_count == 0
              and all(s.encode() not in raw for s in private), label + 'rejects ' + reason + ' before lookup')

    result, raw = smtp['invoke'](root, args)
    check(result['result'] == {'stage': 'final', 'status': 'accepted'} and result['unchanged']
          and result['lookups'] == result['opens'] == server.connection_count == server.auth_count == 1
          and server.encrypted and len(server.messages) == 1, label + 'authenticates once using the saved login')
    _, recipients, wire = server.messages[0]
    check(recipients == [args['to']] and all(s.encode() not in raw + wire for s in private),
          label + 'one fictional recipient and no credentials in the message or result')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) != 2 or os.getenv('YT_NEWS_DISPOSABLE') != 'yes':
        raise SystemExit('Use a disposable installation and supply the candidate ZIP')
    with Site(plugin=sys.argv[1]) as site:
        for mode, port in [('starttls', 587), ('implicit', 465)]:
            with Capture(mode, 'ok') as server:
                exercise(site, server, port)
