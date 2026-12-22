"""Confirm one private newsletter through isolated mail recorders. All network transports are disabled."""
import json
import os
from pathlib import Path
from runpy import run_path
import sys

from audience import AUDIENCE, run
from opt_in_site import OptInSite
from rehearsal import args
from roundtrip import check

HERE = Path(__file__).resolve().parent
single = run_path(str(HERE/'newsletter-single.py'))
routes = run_path(str(HERE/'newsletter-worker-routes.py'))
approval, worker, wpms, dedicated = (routes[key] for key in ('approval', 'worker', 'wpms', 'dedicated'))
PROFILE = approval['PROFILE']
CONFIRMED = "($_POST['action'] ?? '') === 'yt_news_send_single' && ($_POST['ack'] ?? '') === 'yes'"


def prepare(site, data, sender, address, method):
    expected = (sender, address, PROFILE['reply'], method)
    original = routes['prepare'](site, data, expected)
    assert routes['complete'](site, data, original)
    fields = single['readiness'](site, data)
    return single['review'](site, fields, data['first']['email'], expected=expected+(PROFILE['subject'],))


def outside_confirmation(site, data, fields):
    """A real approved message plus the signed form's request ID is insufficient without the live operation."""
    reply = site.request('admin', early=worker['CORE'], after=AUDIENCE+args(
        data['campaign'], data['selection'], fields['request'])+r"""
        [$id,$selection,$request]=$args;
        $service=new \YTNews\NewsletterApprovals($wpdb,$c,$a);
        $view=$service->review($id,$selection);
        $route=$view['route']+['campaign'=>$id,'settings_revision'=>$view['settings_revision']];
        $calls=[];
        $counts=$service->checkMessages($id,$view['digest'],static function ($copy) use ($route,$request,&$calls) {
            $calls[]=\YTNews\WordPressTrial::sendNewsletter($copy,$route,$request);
        });
        echo json_encode([$counts['count'],$calls],JSON_THROW_ON_ERROR);
    """)
    return reply.status == 200 and reply.json == [1, ['blocked']] and single['record'](site, data) is None


def send(site, data, fields, status):
    reply = site.request('post', post=fields, early=site.route)
    assert single['redirected'](reply, data)
    assert not any(v in reply.body + str(reply.headers) for v in
                   (*dedicated['PRIVATE'], 'offline-user', 'offline-password', 'action=yt_news_unsubscribe'))
    record = single['record'](site, data)
    assert record and record['status'] == status and record['request'] == fields['request']
    assert site.request('post', post=fields, early=site.route).status == 409
    assert record == single['record'](site, data)


def inspect(call, data, fields, name, address):
    """Check both the SMTP envelope and the decoded content sent to the in-process recorder."""
    wire = call['wire']
    assert all(value not in wire for value in (*dedicated['PRIVATE'], 'offline-password', 'offline-user'))
    message = wpms['BytesParser'](policy=wpms['policy'].default.clone(raise_on_defect=True)).parsebytes(wire.encode())
    assert call['from'] == address and call['to'] == [data['first']['email']] == message.get_all('To')
    assert all(k not in message for k in ('Cc', 'Bcc', 'Resent-To', 'X-YT-News-Test'))
    assert message.get_all('Subject') == [PROFILE['subject']] and message.get_all('Reply-To') == [PROFILE['reply']]
    assert message.get_all('Message-ID') == ['<' + fields['request'] + '@' + address.split('@')[1] + '>']
    origin, = message.get_all('From')
    sender, = origin.addresses
    assert sender.display_name == name and sender.addr_spec == address
    parts = list(message.iter_parts())
    assert message.get_content_type() == 'multipart/alternative'
    assert [p.get_content_type() for p in parts] == ['text/plain', 'text/html']
    assert all(p.get_content_charset() == 'utf-8' and not p.is_attachment() for p in parts)
    # A site's forced sender changes the envelope. The approved footer remains intact.
    copy = PROFILE | {'text':parts[0].get_content(), 'html':parts[1].get_content()}
    tokens = single['messages']['links'](copy, data, data['lists'])
    return set(tokens) == {'list', 'all'} and len(set(tokens.values())) == 2


def plugin(site, archive):
    data = approval['setup'](site)
    site.now = None
    wpms['load'](site, archive)
    site.route = wpms['FIXTURE'].removeprefix('<?php')
    fields = prepare(site, data, wpms['NAME'], wpms['FROM'], 'WP Mail SMTP')
    check(outside_confirmation(site, data, fields),
          'A prepared message and genuine request ID cannot dispatch without the active confirmation')
    changed = site.route.replace("'WPMS_MAIL_FROM', 'garden@example.org'", "'WPMS_MAIL_FROM', 'changed@example.org'")
    assert changed != site.route
    assert site.request('post', post=fields, early=changed).status == 409
    check(not wpms['captures'](site) and single['record'](site, data) is None,
          'Changing the WP Mail SMTP forced sender after review stops confirmation before any handoff')
    send(site, data, fields, 'accepted')
    call, = wpms['captures'](site)
    check(inspect(call, data, fields, wpms['NAME'], wpms['FROM']),
          'WP Mail SMTP accepts one exact newsletter with its forced identity, original reply address and both private links')


class HookSite(OptInSite):
    """During inspection WordPress may configure an empty mailer, never a recipient or a body."""
    route = None

    def request(self, *params, early='', **kwargs):
        if self.route is None or worker['CORE'] not in early:
            return super().request(*params, early=early, **kwargs)
        audit = routes['AUDIT'].replace(",'phpmailer_init'", '')
        reply = super().request(*params, early=early.replace(worker['CORE'], self.route+audit), **kwargs)
        assert (self.work/'approval-trial.json').read_text() == '[]'
        assert not (self.work/'other-mail.jsonl').exists()
        return reply


def hooks(site, extra=False, *, withdraw=False):
    data = approval['setup'](site)
    # Keep hook file hashes stable while the isolated WordPress clock advances.
    recorder = (HERE/'other-mail-fixture.php').read_text().replace(
        "($_POST['step'] ?? '') !== 'confirm' || ($_POST['approve'] ?? '') !== '1'", '!('+CONFIRMED+')')
    assert CONFIRMED in recorder
    (site.work/'other-smtp.php').write_text(recorder+r"""
        add_filter('wp_mail',static function($args) {
            if ($args['message']!==$args['subject'] || str_contains(serialize($args),'yt_news_unsubscribe')) exit(120);
            file_put_contents(H_ROOT.'/hook-calls','mail ',FILE_APPEND);
            return $args;
        });
        add_action('phpmailer_init',static function($mailer) {
            if ($mailer->Body!=='' && $mailer->Body!==$mailer->Subject || $mailer->AltBody!=='') exit(121);
            if ($mailer->getToAddresses() && file_exists(H_ROOT.'/extra')) $mailer->addBCC('other@example.org');
            // Empty configuration probes must pass. Withdraw only while WordPress handles the chosen recipient.
            if ($mailer->getToAddresses() && defined('HOOK_WITHDRAW')) {
                global $wpdb;
                if ($mailer->Body!==$mailer->Subject || $mailer->Subject==='') exit(116);
                $service=new \YTNews\Withdrawal($wpdb);
                $review=$service->preview(HOOK_WITHDRAW);
                if (!is_array($review) || $service->withdraw(HOOK_WITHDRAW,$review['review'],'list')!==true) exit(115);
            }
            $mailer->isSMTP();
            $mailer->Host=SMTP_HOST;
            $mailer->Port=SMTP_PORT;
            $mailer->SMTPAuth=SMTP_AUTH;
            $mailer->SMTPSecure=SMTP_SEC;
            $mailer->Username=SMTP_USER;
            $mailer->Password=SMTP_PASS;
        });
    """)
    site.route = "require H_ROOT.'/other-smtp.php';"
    fields = prepare(site, data, PROFILE['sender'], PROFILE['from'], 'smtp.example.org:587')
    if extra:
        (site.work/'extra').touch()
    if withdraw:
        site.route += "define('HOOK_WITHDRAW',"+json.dumps(data['tokens'][0])+");"
    send(site, data, fields, 'stopped' if withdraw else 'blocked' if extra else 'accepted')
    assert (site.work/'hook-calls').read_text() == 'mail '
    capture = site.work/'other-mail.jsonl'
    if withdraw:
        service = single['messages']['withdrawal']
        events = service['withdrawals'](service['snapshot'](site, data['first']))
        check(events == [('withdraw', data['first']['list'])] and not capture.exists(),
              'Withdrawal in phpmailer_init stops the selected copy before SMTP despite a second active list')
    elif extra:
        check(not capture.exists(), 'An extra Bcc inserted during final handoff stops the message without a retry')
    else:
        call, = [json.loads(row) for row in capture.read_text().splitlines()]
        check(inspect(call, data, fields, PROFILE['sender'], PROFILE['from']),
              'A compatible WordPress SMTP hook sees no private links in wp_mail arguments and hands off one two-part copy')


# No socket, network or real TLS here. Script the server replies in a memory stream
# and capture only the final SMTP envelope and DATA, never the authentication exchange.
MEMORY = r"""<?php
namespace YTNews;
function fixture_stream() {
    $stream=fopen('php://memory','w+b');
    $replies=['220 ready','250-fixture','250 STARTTLS','220 start','250-fixture','250 AUTH LOGIN',
        '334 user','334 pass','235 ok','250 sender','250 recipient','354 data',FINAL_REPLY,'221 bye'];
    \fwrite($stream,implode("\r\n",$replies)."\r\n");
    rewind($stream);
    return $GLOBALS['test_stream']=$stream;
}
function stream_socket_enable_crypto($stream,$enable,$methods) {
    return $stream===$GLOBALS['test_stream'] && $enable===true;
}
function stream_get_meta_data($stream) {
    if ($stream!==$GLOBALS['test_stream']) exit(119);
    return ['crypto'=>['protocol'=>'TLSv1.3']];
}
function fwrite($stream,$bytes) {
    static $mail=['from'=>'','to'=>[],'wire'=>''], $data=false;
    if ($stream!==($GLOBALS['test_stream']??null)) return \fwrite($stream,$bytes);
    if ($data && $bytes===".\r\n") {
        file_put_contents(H_ROOT.'/relay.jsonl',json_encode($mail,JSON_THROW_ON_ERROR)."\n",FILE_APPEND);
        $data=false;
    } elseif ($data) {
        $mail['wire'].=$bytes;
    } elseif (preg_match('/^MAIL FROM:<([^>]+)>/',$bytes,$m)) {
        if ($mail['from']!=='') exit(118);
        $mail['from']=$m[1];
    } elseif (preg_match('/^RCPT TO:<([^>]+)>/',$bytes,$m)) {
        $mail['to'][]=$m[1];
    } elseif ($bytes==="DATA\r\n") {
        $data=true;
    }
    return strlen($bytes);
}
"""


def relay(site, reject=False):
    data = approval['setup'](site)
    site.now = None
    dedicated['settings'](site, dedicated['smtp']['PASSWORD'])
    data['campaign'] = run(site, args(data['draft'])+r"""
        $a=$c->review($args[0])['artifact'];
        $id=wp_generate_uuid4();
        if ($c->prepare($id,$a->draft,$a->revision,$a->digest,'smtp')!==true) exit(117);
        echo json_encode($id);
    """)
    data['selection'] = approval['save'](site, data['campaign'], data['lists'])
    (site.work/'relay.php').write_text(MEMORY.replace('FINAL_REPLY', "'550 refused'" if reject else "'250 accepted'"))
    stub = dedicated['EARLY'].replace("($_POST['step'] ?? '') !== 'confirm'", '!('+CONFIRMED+')')
    assert CONFIRMED in stub and stub.count('return false;') == 1
    site.route = "require H_ROOT.'/relay.php';" + stub.replace('return false;', r'return \YTNews\fixture_stream();')
    fields = prepare(site, data, PROFILE['sender'], PROFILE['from'], 'Dedicated SMTP')
    if not reject:
        assert run(site, r"""echo json_encode(add_option('fixture_saved',get_option('yt_news_delivery_v1'),'',false));""")
        dedicated['settings'](site, dedicated['NEW_PASSWORD'])
        assert site.request('post', post=fields, early=site.route).status == 409
        check(not (site.work/'attempts').exists() and single['record'](site, data) is None,
              'A new dedicated login after review prevents even a simulated DNS lookup')
        assert run(site, r"""echo json_encode(update_option('yt_news_delivery_v1',get_option('fixture_saved')));""")
    send(site, data, fields, 'rejected' if reject else 'accepted')
    assert (site.work/'attempts').read_text() == 'lookup connect '
    call, = [json.loads(row) for row in (site.work/'relay.jsonl').read_text().splitlines()]
    check(inspect(call, data, fields, PROFILE['sender'], PROFILE['from']),
          'Dedicated SMTP records one '+('rejection' if reject else 'acceptance')+' after DATA with no fallback or replay')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) != 3 or os.getenv('YT_NEWS_DISPOSABLE') != 'yes':
        raise SystemExit('python3 tests/editor/newsletter-single-routes.py CANDIDATE.zip WP_MAIL_SMTP.zip')
    with routes['RouteSite'](plugin=sys.argv[1]) as site:
        plugin(site, Path(sys.argv[2]))
    for negative in (False, True):
        with HookSite(plugin=sys.argv[1]) as site:
            hooks(site, negative)
        with routes['RouteSite'](plugin=sys.argv[1]) as site:
            relay(site, negative)
    with HookSite(plugin=sys.argv[1]) as site:
        hooks(site, withdraw=True)
