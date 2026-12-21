"""Submit the Settings test to a dedicated SMTP capture while WordPress sockets stay disabled."""
import base64
from concurrent.futures import ThreadPoolExecutor
import json
import os
from pathlib import Path
from runpy import run_path
import secrets
import sys
from tempfile import TemporaryDirectory
import time

smtp = run_path(str(Path(__file__).with_name('smtp-mail.py')))
from audience import Document, run
from harness import Site
from roundtrip import check, param
from smtp_capture import Capture

# Each site uses a private directory. The temporary login stays encrypted across this boundary.
BRIDGE = r"""
add_action('admin_post_yt_news_delivery_test', static function () {
    \YTNews\DeliverySettings::test(static function ($settings, $mail, $to, $id, $issued) {
        global $wpdb;
        $dir = getenv('YT_NEWS_CAPTURE_DIR');
        if (PHP_SAPI !== 'cli' || !defined('H_ROOT') || getenv('YT_NEWS_DISPOSABLE') !== 'yes'
            || function_exists('mail') || function_exists('stream_socket_client') || !$dir
            || $settings['route'] !== 'smtp' || is_file("$dir/request")) { exit(125); }
        $request = ['sample'=>$mail, 'to'=>$to, 'id'=>$id, 'issued'=>$issued, 'profile'=>$settings['smtp'],
            'site'=>site_url('/'), 'blog'=>(int)get_current_blog_id(), 'prefix'=>$wpdb->prefix];
        file_put_contents("$dir/request.tmp", json_encode($request, JSON_THROW_ON_ERROR));
        rename("$dir/request.tmp", "$dir/request");
        $until = hrtime(true) + 16_000_000_000;
        while (!is_file("$dir/result")) {
            if (hrtime(true) >= $until) { exit(124); }
            usleep(10000);
        }
        return json_decode(file_get_contents("$dir/result"), true, 4, JSON_THROW_ON_ERROR);
    });
}, 9);
"""


def forms(site):
    page = site.request('admin', '/wp-admin/admin.php?page=yt-news-settings',
                        after=r'\YTNews\VisitorContact::settings();')
    assert page.status == 200
    return Document(page.body).forms


def receipts(site):
    value = run(site, "echo json_encode(get_option('yt_news_test_receipts_v1',''));")
    assert '@' not in value
    return json.loads(value[65:]) if value else []


def exercise(site, port, case, expected):
    label = f'SMTP {port} {case} '
    with Capture('starttls' if port == 587 else 'implicit', case) as server, TemporaryDirectory(dir=site.work/'tmp') as tmp:
        folder = Path(tmp)
        site.env['YT_NEWS_CAPTURE_DIR'] = tmp
        key = site.env['YT_NEWS_SMTP_KEY'] = base64.b64encode(secrets.token_bytes(32)).decode()
        save = forms(site)['yt-news-delivery']
        save.update(route='smtp', port=str(port), username=server.username, password=server.password)
        assert param(site.request('post', post=save).location, 'delivery_result') == 'saved'
        button = forms(site)['yt-news-delivery-test'] | dict(mailbox='test+garden@example.invalid')
        before = receipts(site)

        def post():
            reply = site.request('post', post=button, early=BRIDGE)
            assert reply.status == 303 and button['mailbox'] not in str(reply.headers)
            return param(reply.location, 'delivery_result')

        # Use the existing loopback-only process. Return just the SMTP stage and status to WordPress.
        with ThreadPoolExecutor(1) as pool:
            first = pool.submit(post)
            while not (folder/'request').exists():
                if first.done():
                    raise AssertionError('No SMTP capture for ' + first.result())
                time.sleep(0.01)
            request = json.loads((folder/'request').read_bytes())
            assert request['profile']['port'] == port
            args = dict(**request, port=port, key=key, host='smtp.example.invalid', local=server.port,
                        ca=server.ca, answers=[smtp['IPV4' if port == 587 else 'IPV6']])
            result, raw = smtp['invoke'](site.work/'wp-content/plugins', args)
            try:
                # The original PHP process has committed its slot but is still waiting for the result.
                if port == 587 and case == 'ok':
                    check(post() == 'test_uncertain' and not first.done(),
                          label + 'a second WordPress process cannot repeat the pending attempt')
            finally:
                (folder/'result.tmp').write_text(json.dumps(result['result']))
                (folder/'result.tmp').rename(folder/'result')
            check(first.result() == expected, label + 'Settings reports the capture outcome')

        after = receipts(site)
        check(len(after) == len(before) + 1 and after[-1][0] == button['request'] and after[-1][3] == expected
              and post() == expected and receipts(site) == after,
              label + 'repeating the POST reuses one receipt and never invokes the mailer again')
        status, stage = smtp['CASES'][case]
        check(result['result'] == dict(status=status, stage=stage) and result['unchanged']
              and server.encrypted and result['opens'] == result['lookups'] == server.connection_count == server.auth_count == 1
              and len(server.messages) == int(stage == 'final'), label + 'one TLS attempt without retry or fallback')
        check(all(value.encode() not in raw + (folder/'request').read_bytes() for value in (key, server.username, server.password)),
              label + 'no plaintext login or key in the capture request or result')
        if server.messages:
            sender, recipients, wire = server.messages[0]
            sample = request['sample']
            check(sender == sample['profile']['from'] and recipients == [button['mailbox']]
                  and request['id'] == button['request'] and request['issued'] == int(button['issued']),
                  label + 'preserves the single nominated mailbox, request and issue time')
            bodies = {k: base64.b64encode(sample[k].encode()).decode() for k in ('text', 'html')}
            smtp['inspect_message'](sample['profile'] | bodies | dict(to=button['mailbox'], id=button['request']), wire)


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) != 2 or os.getenv('YT_NEWS_DISPOSABLE') != 'yes':
        raise SystemExit('Use a disposable site and supply the candidate ZIP')
    with Site(plugin=sys.argv[1]) as site:
        exercise(site, 587, 'ok', 'test_smtp')
        exercise(site, 465, 'ok', 'test_smtp')
        exercise(site, 587, 'lost_reply', 'test_uncertain')
        exercise(site, 465, 'rcpt_perm', 'test_failed')
