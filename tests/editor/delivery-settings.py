"""Exercise the administrator's delivery settings with disposable keys and credentials."""
import base64
import hashlib
import secrets
import sys
from urllib.parse import parse_qs, urlsplit

from audience import Document, SERVICE, run
from campaigns import raw, SCREEN, URL
from rehearsal import prepare
from roundtrip import check
from worker import WorkerSite

FORM = 'yt-news-delivery'
PAGE = '/wp-admin/admin.php?page=yt-news-settings'
READ = r'\YTNews\VisitorContact::settings();'
OPTION = r"""
    $name='yt_news_delivery_v1';
    $row=$wpdb->get_row($wpdb->prepare("SELECT autoload,option_value FROM %i WHERE option_name=%s",$wpdb->options,$name),ARRAY_A);
    echo json_encode([$row,get_option($name,null)],JSON_THROW_ON_ERROR);
"""


def exercise(site):
    seed = prepare(site)
    campaign = seed['cases']['first'][0]
    draft = int(raw(site, campaign)['draft_id'])
    delegate = seed['users']['both']
    first, second = [base64.b64encode(secrets.token_bytes(32)).decode() for _ in range(2)]
    old, new = ["define('YT_NEWS_SMTP_KEY','" + key + "');" for key in (first, second)]
    rotate = new + "define('YT_NEWS_SMTP_PREVIOUS_KEY','" + first + "');"
    user, secret = secrets.token_hex(16), secrets.token_hex(20)
    credentials = dict(username=user, password=" \\'&<" + secret + ">  ")

    def private(value):
        if any(token in str(value) for token in (first, second, user, secret)):
            raise AssertionError('Sensitive value exposed')

    def page(keys=old):
        reply = site.request('admin', PAGE, early=keys, after=READ)
        private(reply.body)
        private(reply.headers)
        assert reply.status == 200
        return Document(reply.body).forms

    def post(form, keys=old, uid=1):
        reply = site.request('post', post=form, early=keys, uid=uid)
        private(reply.body)
        private(reply.headers)
        if reply.status == 403:
            return 'denied'
        assert reply.status == 303
        return parse_qs(urlsplit(reply.location).query)['delivery_result'][0]

    def stored():
        row, state = run(site, OPTION)
        private(row)
        if row:
            assert row['autoload'] in ('no', 'off')
        return state

    def integrity(keys):
        # Independent check of the exact test login after WordPress unslashing and key rotation.
        expected = hashlib.sha256((user + '\0' + credentials['password']).encode()).hexdigest()
        code = r"""
            global $wpdb;
            $e=get_option('yt_news_delivery_v1')['smtp'];
            $context=implode("\0",['yt_news_delivery_v1', site_url('/'), (string)get_current_blog_id(),
                $wpdb->prefix,'smtp.example.invalid',(string)$e['port'],$e['key']]);
            $value=openssl_decrypt(base64_decode($e['ciphertext']),'aes-256-gcm',base64_decode(YT_NEWS_SMTP_KEY),
                OPENSSL_RAW_DATA,base64_decode($e['nonce']),base64_decode($e['tag']),$context);
            echo json_encode(is_string($value) && hash('sha256',$value)==='EXPECTED');
        """
        return site.request('admin', early=keys, after=code.replace('EXPECTED', expected)).json is True

    def proposed(keys):
        reply = site.request('admin', URL + '&draft=' + str(draft), early=keys, after=SCREEN)
        private(reply.body)
        return Document(reply.body).forms['yt-news-prepare-campaign']['route']

    check(page('')[FORM]['route'] == 'wordpress', 'WordPress needs no SMTP key')
    form = page()[FORM]
    manager = run(site, r'''
        $id=wp_insert_user(['user_login'=>'configuration_only', 'user_pass'=>wp_generate_password(), 'role'=>'subscriber']);
        (new WP_User($id))->add_cap('manage_options');
        echo json_encode($id);
    ''')
    restricted = site.request('admin', PAGE, early=old, after=READ, uid=manager)
    check(restricted.status == 200 and FORM not in Document(restricted.body).forms
          and post(form, uid=manager) == 'denied', 'Configuration permission alone cannot manage SMTP credentials')
    check(site.request('admin', PAGE, early=old, after=READ, uid=delegate).status == 403
          and post(form, uid=delegate) == 'denied', 'Campaign operators cannot view or save delivery settings')
    check(post(form | {'_wpnonce':'invalid'}) == 'denied', 'Invalid nonce denied')
    check(site.request('post', uri='/wp-admin/admin-post.php?action=' + form['action'], early=old).status == 403,
          'GET cannot save settings')
    save = form | credentials | dict(route='smtp', port='587')
    before = stored()
    for name, changes in [('unapproved host', dict(host='127.0.0.1')), ('port', dict(port='25')),
                          ('route', dict(route='other')), ('missing password', dict(password=''))]:
        check(post(save | changes) in ('invalid', 'denied') and stored() == before, 'Reject ' + name)
    check(post(save, '') in ('unavailable', 'denied', 'invalid') and stored() == before, 'No plaintext fallback')
    check(post(save) == 'saved', 'Administrator stores the test credentials')
    state = stored()
    profile = state['smtp']
    check(integrity(old), 'Encryption preserves all password characters and surrounding spaces')
    report = site.request('admin', early=old, after=SERVICE + r'(new \YTNews\DiagnosticsAdmin($wpdb,$f,$s,$p))->page();')
    private(report.body)
    check(report.status == 200 and 'yt-news-diagnostic-details' in report.body
          and profile['ciphertext'] not in report.body, 'Diagnostics contain no login or encrypted record')
    damaged = site.request('admin', early=old, after=r'''
        $record=get_option('yt_news_delivery_v1')['smtp'];
        $states=[];
        foreach (['tag','nonce','ciphertext','key','port','version'] as $field) {
            $r=$record;
            if ($field==='port') { $r[$field]=465; }
            elseif ($field==='version') { $r[$field]=2; }
            else { $r[$field][0]=$r[$field][0]==='A'?'B':'A'; }
            $states[]=\YTNews\SmtpCredentials::state($r);
        }
        echo json_encode($states);
    ''').json
    check(damaged == ['locked'] * 6, 'A damaged envelope or changed port cannot authorize credential use')
    check(FORM not in page(old + "define('YT_NEWS_RESTORE_HOLD',true);") and post(page()[FORM],
          old + "define('YT_NEWS_RESTORE_HOLD',true);") == 'unavailable' and stored() == state,
          'An explicit restore hold prevents credential changes')
    check(state['route'] == 'smtp' and all(profile[k] for k in ('key','nonce','tag','ciphertext'))
          and int(profile['port']) == 587, 'Only the protected credential record is stored without autoload')
    check(post(save) in ('stale', 'denied') and stored() == state, 'Reject a stale settings form')
    check(proposed(old) == 'smtp' and raw(site, campaign)['route_intent'] == 'wordpress',
          'Only new campaign drafts inherit the SMTP default')
    form = page()[FORM]
    check(not form.get('username') and not form.get('password') and post(form) == 'saved'
          and stored()['smtp'] == profile, 'Blank credentials retain the existing login without echoing it')
    check(post(page()[FORM] | dict(port='465')) == 'invalid' and stored()['smtp'] == profile,
          'Changing ports requires fresh credentials')
    check(post(page()[FORM] | credentials | dict(port='465')) == 'saved', 'Administrator replaces credentials')
    changed = stored()['smtp']
    check(changed['nonce'] != profile['nonce'] and changed['ciphertext'] != profile['ciphertext']
          and int(changed['port']) == 465, 'Replacement uses a fresh nonce and ciphertext')
    for label, keys in [('missing', ''), ('wrong', new)]:
        check(FORM + '-rotate' not in page(keys) and stored()['smtp'] == changed,
              'A ' + label + ' key never silently replaces the credential')
    check(post(page(rotate)[FORM + '-rotate'], rotate) == 'rotated', 'Explicit key rotation succeeds')
    migrated = stored()['smtp']
    check(integrity(new), 'Rotation preserves the exact original login under the new key')
    check(migrated['key'] != changed['key'] and migrated['nonce'] != changed['nonce']
          and post(page(new)[FORM], new) == 'saved', 'The new key works without the former key')
    check(post(page('')[FORM + '-remove'], '') == 'removed' and not (stored() or {}).get('smtp')
          and page('')[FORM]['route'] == 'wordpress', 'Administrator can forget a login after losing the key')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) != 2:
        raise SystemExit('python3 tests/editor/delivery-settings.py CANDIDATE.zip')
    with WorkerSite(plugin=sys.argv[1]) as site:
        exercise(site)
