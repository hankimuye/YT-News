"""Upgrade the saved test profile and exercise both approval steps. DNS and sockets are local stubs."""
import base64
from pathlib import Path
from runpy import run_path
import secrets
import sys
import harness
from harness import Site
from audience import Document, VERSION
from campaigns import SCREEN, SERVICE, URL
from roundtrip import check, param, replace_existing

harness.DENY += ',dns_get_record'
SETTINGS = 'yt-news-delivery'
FORM = 'yt-news-wordpress-trial'
CONFIRM = 'yt-news-wordpress-confirm'
HOST = 'smtp.example.org'
USER, PASSWORD = secrets.token_hex(10), secrets.token_hex(12)
KEY = base64.b64encode(secrets.token_bytes(32)).decode()
EARLY = "define('YT_NEWS_SMTP_KEY','" + KEY + "');" + """
if (PHP_SAPI !== 'cli' || getenv('YT_NEWS_DISPOSABLE') !== 'yes' || !defined('H_ROOT')
    || function_exists('mail') || function_exists('dns_get_record') || function_exists('stream_socket_client')) { exit(126); }
if (!function_exists('dns_get_record')) {
    function dns_get_record($name, $type) {
        if (H_PHASE !== 'post' || ($_POST['step'] ?? '') !== 'confirm' || $name !== 'smtp.example.org.') { exit(125); }
        file_put_contents(H_ROOT.'/attempts', 'lookup ', FILE_APPEND);
        return [['type'=>'A','ip'=>'93.184.216.34']];
    }
}
if (!function_exists('stream_socket_client')) {
    function stream_socket_client($uri, &$code, &$reason, $timeout, $flags, $ctx) {
        if ($uri !== 'tcp://93.184.216.34:587' || stream_context_get_options($ctx)['ssl']['peer_name'] !== 'smtp.example.org') { exit(124); }
        file_put_contents(H_ROOT.'/attempts', 'connect ', FILE_APPEND);
        return false;
    }
}
add_filter('pre_wp_mail',static function () {exit(123);});
"""


def exercise(site, zipfile):
    preview = run_path(str(Path(__file__).with_name('wp-mail-smtp-trial.py')))['reviewed_eml']
    log = site.work / 'attempts'
    def read():
        return log.read_text() if log.exists() else ''
    def forms():
        reply = site.request('admin','/wp-admin/admin.php?page=yt-news-settings',early=EARLY,
                             after=r'\YTNews\VisitorContact::settings();')
        assert reply.status == 200 and all(s not in reply.body for s in (KEY, USER, PASSWORD))
        return Document(reply.body).forms
    def post(data, extra='', *, with_download=False):
        reply = site.request('post',post=data,early=EARLY+extra)
        assert all(s not in str(reply.headers)+reply.body for s in (KEY,USER,PASSWORD))
        if reply.status == 200:
            assert 'Dedicated SMTP' in reply.body and HOST+':587' in reply.body
            if 'campaign' in data:
                assert '[YT News test] December issue' in reply.body and 'Winter timetable' in reply.body
                assert all(data[k] in reply.body for k in ('sender', 'from', 'mailbox'))
            doc = Document(reply.body)
            frame, = doc.all('iframe')
            html = Document(frame['srcdoc'])
            assert frame['sandbox'] == '' and data['sender'] in html.text and html.text.count(data['from']) == 2
            assert not any(s in frame['srcdoc'] for s in (data['mailbox'], HOST, USER, PASSWORD))
            assert all('href' not in a for a in html.all('a'))
            if with_download:
                return doc.forms[CONFIRM], doc.forms['yt-news-review-download']
            return doc.forms[CONFIRM]
        assert reply.status in (403,303)
        if reply.status == 303 and 'campaign' in data:
            assert param(reply.location, 'page') == 'yt-news-campaigns'
            assert param(reply.location, 'campaign') == data['campaign']
        return 'denied' if reply.status == 403 else param(reply.location,'delivery_result')
    auth = dict(username=USER, password=PASSWORD)
    previous = site.request(after=VERSION).body
    assert previous.startswith('0.1.0-alpha.77') or previous in ('0.1.0-alpha.86', '0.1.0-alpha.87', '0.1.0-alpha.88', '0.1.0-alpha.89', '0.1.0-alpha.90')
    assert post(forms()[SETTINGS] | auth | dict(route='smtp',port='587')) == 'saved'
    replace_existing(site,zipfile)
    first = forms()
    check(site.request(after=VERSION).body == '0.1.0-alpha.114' and FORM not in first and first[SETTINGS]['route']=='smtp',
          'Upgrade preserves an offline SMTP login without granting it a real send')
    check(post(first[SETTINGS] | dict(host=HOST)) == 'invalid', 'A new host requires new credentials')
    check(post(first[SETTINGS] | auth | dict(host=' SMTP.Example.Org ')) == 'saved', 'A real hostname is normalized at save')
    f = forms()
    setting = f[SETTINGS]
    check(setting['host']==HOST and not setting['username'] and not setting['password'] and FORM in f and not read(),
          'Settings show the host and one-time test without login data or any DNS lookup')
    check(post(setting | dict(host='another.example.org'))=='invalid'
          and post({k:v for k,v in setting.items() if k!='host'} | auth)=='invalid',
          'Saved credentials cannot follow a changed or missing hostname')
    draft = f[FORM] | dict(sender='Garden',mailbox='reader@example.net', **{'from':'news@example.org'})
    approval, download = post(draft, with_download=True)
    check(approval['step']=='confirm' and not read(), 'Review identifies the exact host and port without starting a connection')
    subject, bodies = preview(site, download, approval, EARLY, (USER, PASSWORD, KEY, HOST))
    check(subject == '[YT News test] This week in the garden' and not read()
          and all('Water the roots before the sun gets hot.' in body for body in bodies),
          'The dedicated SMTP sample downloads with the reviewed sender and no DNS lookup or connection')
    check(post(approval | dict(approve='0'))=='denied' and post(approval | dict(mailbox='new@example.net'))=='denied'
          and post(approval | dict(host='other.example.org'))=='denied' and not read(),
          'Missing approval, changed recipient and forged host are refused')
    check(post(approval,"define('YT_NEWS_RESTORE_HOLD',true);")=='test_trial_blocked' and not read(),
          'Restore hold blocks an earlier approval')
    check(post(approval)=='test_trial_blocked' and read()=='lookup connect ',
          'One confirmed attempt reaches only the selected relay and stops on connection failure')
    check(post(approval)=='test_trial_blocked' and read()=='lookup connect ', 'A failed attempt is not repeated')
    saved = site.request(early=EARLY, after=r'''
        global $wpdb;
        if ((new \YTNews\Foundation($wpdb))->initialize() !== true) throw new RuntimeException('Setup failed');
        $layout = \YTNews\NewsletterLayout::starter('5.0.59');
        $layout->children[0]->children[0]->children[0]->children[0]->props->content = 'Winter timetable';
        $draft = \YTNews\NewsletterDrafts::create('December issue', $layout, '5.0.59');
        if (is_wp_error($draft)) throw new RuntimeException('Draft setup failed');
        echo json_encode($draft['id']);
    ''').json
    page = site.request('admin', '/wp-admin/admin.php?page=yt-news-newsletters&preview=' + str(saved),
                        early=EARLY, after=r'\YTNews\NewsletterAdmin::screen();')
    fields = Document(page.body).forms[FORM] | dict(sender='Library', mailbox='reader@example.net',
                                                   **{'from':'news@example.org'})
    reviewed = post(fields)
    check(reviewed['draft'] == str(saved) and reviewed['step'] == 'confirm' and read() == 'lookup connect ',
          'The dedicated SMTP draft review uses the selected relay without connecting')
    check(post(reviewed) == post(reviewed) == 'test_trial_blocked' and read() == 'lookup connect ' * 2,
          'The approved draft makes one simulated connection with no WordPress fallback or repeat')
    cid = site.request(early=EARLY, after=SERVICE + '$draft=' + str(int(saved)) + r''';
        if ($c->initialize() !== true) throw new RuntimeException('Campaign setup failed');
        $a = $c->review($draft)['artifact'];
        $id = wp_generate_uuid4();
        if ($c->prepare($id, $draft, $a->revision, $a->digest, 'smtp') !== true) {
            throw new RuntimeException('SMTP campaign preparation failed');
        }
        $profile = $a->profile;
        $profile['subject'] = 'Later draft';
        if (is_wp_error(\YTNews\NewsletterDrafts::saveProfile($draft, $a->revision, $profile))) {
            throw new RuntimeException('Draft edit failed');
        }
        echo json_encode($id);
    ''').json
    check(post(setting | dict(route='wordpress'))=='saved' and post(approval)=='test_stale'
          and post(reviewed)=='test_stale' and read()=='lookup connect ' * 2,
          'Changing the saved method invalidates the previous approval')
    page = site.request('admin', URL + '&campaign=' + cid, early=EARLY, after=SCREEN)
    test = Document(page.body).forms[FORM] | {k: fields[k] for k in ('sender', 'from', 'mailbox')}
    assert page.status == 200 and test['campaign'] == cid and test['campaign_digest'] and 'draft' not in test
    campaign, download = post(test, with_download=True)
    check(campaign['step'] == 'confirm' and campaign['campaign'] == cid and read() == 'lookup connect ' * 2,
          'The SMTP campaign review preserves its saved content and relay after WordPress becomes the default')
    subject, bodies = preview(site, download, campaign, EARLY, (USER, PASSWORD, KEY, HOST))
    check(subject == '[YT News test] December issue' and read() == 'lookup connect ' * 2
          and all('Winter timetable' in body and 'Later draft' not in body for body in bodies),
          'The private SMTP file preserves the original mailing and sender after changing the default method')
    check(post(campaign) == 'test_trial_blocked' and read() == 'lookup connect ' * 3,
          'The approved campaign reaches its dedicated SMTP stub once and never falls back to WordPress')
    check(post(campaign) == 'test_trial_blocked' and read() == 'lookup connect ' * 3,
          'A repeated campaign approval cannot retry the refused dedicated connection')
    pending = Document(site.request('admin', URL + '&campaign=' + cid, early=EARLY, after=SCREEN).body).forms[FORM]
    prior = post(pending | {k: fields[k] for k in ('sender', 'from', 'mailbox')})
    assert post(forms()[SETTINGS] | dict(username=USER, password=secrets.token_hex(12))) == 'saved'
    check(post(prior) in ('test_stale', 'test_trial_blocked', 'denied') and read() == 'lookup connect ' * 3,
          'Replacing the saved SMTP login invalidates a campaign approval before any DNS lookup')


if __name__ == '__main__':
    if len(sys.argv)!=3 or not __debug__:
        raise SystemExit('smtp-trial-settings.py CANDIDATE.zip PRIOR.zip')
    with Site(plugin=sys.argv[2]) as site:
        exercise(site,sys.argv[1])
