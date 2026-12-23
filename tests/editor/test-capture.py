"""M03g. Capture a saved preview in a disposable WordPress site with mail blocked."""
import json
import re
import sys
from pathlib import Path
from urllib.parse import urlencode

# Keep this directory's email.py fixture out of the standard library import.
directory = str(Path(__file__).resolve().parent)
sys.path = [p for p in sys.path if str(Path(p).resolve()) != directory]
from email import policy
from email.parser import BytesParser
sys.path.insert(0, directory)

import roundtrip
from approval import cron_hooks
from audience import Document, VERSION, run, submit
from campaigns import raw
from harness import BASE
from rehearsal import apply, args, forms, journal, prepare, status
from rename import newsletters
from roundtrip import check, replace_existing, webstate
from worker import WorkerSite


FORM = 'yt-news-test-capture'
TESTER = 'yt_news_test_transport'
NOMINEE = 'garden+reader@example.invalid'
SUBJECT = 'Een tuin aan zee — vóór de zomer 🌿'
SENDER = 'Tuinclub IJsselmeer • Édith'
BUSY = r"""
    add_action('admin_init',static function() {
        global $wpdb;
        $peer=new wpdb(DB_USER,DB_PASSWORD,DB_NAME,DB_HOST);
        $peer->set_prefix($wpdb->prefix);
        $keys=new \YTNews\SuppressionKeys($peer);
        if(!$keys->acquire())throw new RuntimeException('fixture lock');
        register_shutdown_function(static function()use($keys){$keys->release();});
    });
"""


def snapshot(site):
    # No addresses, private keys, messages or tokens in the test output.
    tables = run(site, r"""
        $tables=$wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s',$wpdb->esc_like($wpdb->prefix.'yt_news_').'%'));
        $hashes=[];
        foreach($tables as $name){
            $rows=$wpdb->get_results($wpdb->prepare('SELECT * FROM %i',$name),ARRAY_A);
            if(!is_array($rows)||$wpdb->last_error!=='')throw new RuntimeException('read table');
            $values=array_map('serialize',$rows);
            sort($values,SORT_STRING);
            $hashes[$name]=hash('sha256',serialize($values));
        }
        if(count($hashes)<5)throw new RuntimeException('missing fixture tables');
        echo json_encode($hashes);
    """)
    return tables, cron_hooks(site), webstate(site)


def receipts(site):
    return run(site, r"""
        $row=$wpdb->get_row($wpdb->prepare("SELECT autoload,option_value FROM %i WHERE option_name=%s",
            $wpdb->options,'yt_news_test_receipts_v1'),ARRAY_A);
        if($wpdb->last_error!=='')throw new RuntimeException('receipt lookup');
        echo json_encode($row);
    """)


def opening(site, draft, uid=1):
    return Document(newsletters(site, draft, uid).body).forms[FORM]


def denied(response, code, label):
    check(response.status == code and 'content-disposition' not in response.headers
          and 'MIME-Version:' not in response.body and NOMINEE not in response.body, label)


def restricted(site, draft, editor, transport, form):
    page = newsletters(site, draft, editor)
    controls = Document(page.body).forms
    check(page.status == 200 and 'yt-news-download' in controls and FORM not in controls,
          'Newsletter editors retain ordinary downloads without test permission')
    denied(newsletters(site, draft, transport), 403, 'Test permission alone cannot open newsletter previews')
    for cap in (TESTER, 'yt_news_edit_newsletters'):
        remove = "add_filter('map_meta_cap',static fn($caps,$cap)=>$cap==='" + cap + "'?['do_not_allow']:$caps,100,2);"
        denied(site.request('post', post=form, early=remove), 403, 'Recheck ' + cap + ' on submit')
    check(submit(site, form, editor).status == 403 and submit(site, form, 0).status in (400,403),
          'A signed capture cannot be transferred or used anonymously')
    denied(site.request('post', uri='/wp-admin/admin-post.php?' + urlencode(form)), 403, 'Reject GET')
    for field, value in [('_wpnonce','invalid'), ('draft','99999'), ('revision','22'),
                         ('request','3c2ff8a5-05aa-44db-978c-c1fee1a31d97'), ('issued',str(site.now - 1)),
                         ('digest','0'*64), ('request',[form['request']]), ('_wpnonce',[form['_wpnonce']]),
                         ('digest',[form['digest']]), ('cc','two@example.invalid'), ('route','wordpress')]:
        denied(submit(site, dict(form, **{field:value})), 403, 'Reject changed ' + field + ' (' + type(value).__name__ + ')')
    for label, mailbox in [('empty',''), ('other domain','test@example.org'), ('other fixture','test@other.invalid'),
                           ('multiple',NOMINEE+',two@example.invalid'), ('line break',NOMINEE+'\r\nBcc: two@example.invalid'),
                           ('display name','Test <'+NOMINEE+'>'), ('array',[NOMINEE])]:
        denied(submit(site, dict(form, mailbox=mailbox)), 422, 'Reject mailbox with ' + label)
    site.now += 900
    denied(submit(site, form), 409, 'A form expires at exactly 15 minutes')
    site.now -= 901
    denied(submit(site, form), 409, 'Future form cannot capture a preview')
    site.now += 1
    denied(site.request('post', post=form, early=BUSY), 503, 'A competing site lock blocks the capture')
    check(receipts(site) is None, 'No reservation on preview, failed checks or lock contention')


def inspect(site, form, download, response):
    content = response.body.encode('ascii')
    disposition = response.headers.get('content-disposition', [])
    check(response.status == 200 and len(disposition) == 1
          and re.fullmatch(r'content-disposition:\s*attachment;\s*filename="?[-_a-z0-9.]+\.eml"?', disposition[0], re.I)
          and 'message/rfc822' in str(response.headers.get('content-type'))
          and 'no-store' in str(response.headers.get('cache-control'))
          and 'nosniff' in str(response.headers.get('x-content-type-options')), 'Private .eml with a safe filename')
    check(content.endswith(b'\r\n') and not re.search(br'(?<!\r)\n|\r(?!\n)', content)
          and max(map(len,content.split(b'\r\n'))) <= 998, 'ASCII wire format with bounded CRLF lines')
    msg = BytesParser(policy=policy.default.clone(raise_on_defect=True)).parsebytes(content)
    check(msg.get_content_type() == 'multipart/alternative' and msg['X-YT-News-Test'] == 'capture-only'
          and msg['Message-ID'] and msg['Date'] and msg['MIME-Version'] == '1.0', 'Marked local test with MIME headers')
    check(len(msg.get_all('To')) == 1 and str(msg['To']) == NOMINEE
          and all(field not in msg for field in ['Cc','Bcc','List-Unsubscribe','List-Unsubscribe-Post']),
          'Exactly one nominated synthetic mailbox and no delivery or unsubscribe headers')
    check(str(msg['Subject']) == SUBJECT and msg['From'].addresses[0].display_name == SENDER
          and msg['From'].addresses[0].addr_spec == 'news@example.invalid'
          and str(msg['Reply-To']) == 'reply@example.invalid', 'Decoded UTF-8 subject, sender and reply match saved settings')
    parts = list(msg.iter_parts())
    check([p.get_content_type() for p in parts] == ['text/plain','text/html'] and all(
          p.get_content_charset() == 'utf-8' and p['Content-Transfer-Encoding'] == 'base64' for p in parts),
          'Only the UTF-8 text and HTML alternatives are present')
    for fmt, part in zip(('text','html'), parts):
        expected = submit(site, dict(download, format=fmt))
        body = part.get_payload(decode=True)
        image = b'garden.png' if fmt == 'html' else b'Approval test'
        check(expected.status == 200 and body == expected.body.encode() and image in body
              and all(body.count(b'#yt-news-unsubscribe-'+scope) == 1 for scope in (b'list',b'all')),
              fmt + ' exactly matches the saved export, image and inert links')
        check(all(value.encode() not in body for value in (NOMINEE,form['_wpnonce'],form['digest'],
              form['request'],'/wp-admin/','admin@example.invalid','approval-first@example.invalid')),
              fmt + ' contains no nomination, private request or subscriber information')


def full_hour(site, draft, start, original):
    # Eight successful captures so far, one of them in the current minute.
    # Exercise the actual forms and durable writes without waiting a real hour.
    keys = set()
    for number in range(42):
        if number % 5 == 4:
            site.now += 60
        form = opening(site,draft)
        if submit(site,form).status != 200:
            raise AssertionError('Capture denied before the hourly limit')
        keys.add(form['request'])
    record = receipts(site)
    rows = json.loads(record['option_value'][65:])
    check(len(rows) == 50 and len(keys) == 42 and keys <= {r[0] for r in rows},
          'All 50 distinct successful requests have receipts in the rolling hour')
    site.now = start + 3599
    retry = opening(site,draft)
    denied(submit(site,retry),429,'The hourly limit still applies after 3599 seconds')
    check(receipts(site) == record, 'The blocked 51st request cannot replace an earlier receipt')
    site.now += 1
    check(submit(site,retry).status == 200, 'Only the first slot expires at exactly one hour')
    rows = json.loads(receipts(site)['option_value'][65:])
    check(len(rows) == 50 and original not in {r[0] for r in rows} and rows[-1][0] == retry['request'],
          'The rolling window drops the expired receipt and retains the newest one')
    denied(submit(site,opening(site,draft)),429,'The second slot still belongs to the following second')


def main():
    assert __debug__ and len(sys.argv) == 3, 'test-capture.py CANDIDATE.zip ALPHA55.zip'
    with WorkerSite(plugin=sys.argv[2],theme='59') as site:
        data = prepare(site)
        bulk = data['cases']['bulk'][0]
        source = int(raw(site, bulk)['draft_id'])
        draft, editor, transport, both = run(site, args(source, SUBJECT, SENDER)+r"""
            $original=\YTNews\NewsletterDrafts::find($args[0]);
            $d=\YTNews\NewsletterDrafts::create('Internal title',$original['layout'],$original['theme']);
            $p=$d['profile'];$p['subject']=$args[1];$p['sender']=$args[2];
            $saved=\YTNews\NewsletterDrafts::saveProfile($d['id'],$d['revision'],$p);
            if(is_wp_error($saved))throw new RuntimeException('save profile');
            $ids=[$saved['id']];
            foreach(['editor','transport','both'] as $role){
                $uid=wp_insert_user(['user_login'=>'capture_'.$role,'user_pass'=>wp_generate_password(),'role'=>'subscriber']);
                if(is_wp_error($uid))throw new RuntimeException('fixture account');
                $user=new WP_User($uid);
                if($role!=='transport'){$user->add_cap('edit_theme_options');$user->add_cap('yt_news_edit_newsletters');}
                if($role!=='editor')$user->add_cap('yt_news_test_transport');
                $ids[]=$uid;
            }
            echo json_encode($ids);
        """)
        prior = Document(newsletters(site,draft).body).forms
        check(site.request('admin',after=VERSION).body == '0.1.0-alpha.55' and FORM not in prior,
              'Saved an illustrated preview on alpha.55 before queue setup')
        replace_existing(site,sys.argv[1])
        site.now = run(site,'echo json_encode(time()+90);')
        start = site.now
        page = Document(newsletters(site,draft).body)
        form = page.forms[FORM]
        download = page.forms['yt-news-download']
        check(site.request('admin',after=VERSION).body == '0.1.0-alpha.113'
              and prior['yt-news-download']['digest'] == form['digest'] == download['digest']
              and form['draft'] == str(draft) and form['revision'] == '2' and form['issued'] == str(site.now),
              'Upgrade preserves the exact saved preview and binds the capture to its revision')
        check(form['action'] == 'yt_news_test_capture' and form['mailbox'] == 'preview@example.invalid'
              and re.fullmatch('[a-f0-9-]{36}',form['request']) and form['_wpnonce']
              and [(f['method'].lower(),f['action']) for f in page.all('form') if f.get('id') == FORM]
                  == [('post',BASE+'/wp-admin/admin-post.php')], 'Explicit signed POST with a fictional default')
        form = dict(form,mailbox=NOMINEE)
        before = snapshot(site)
        restricted(site,draft,editor,transport,form)
        first = submit(site,form)
        inspect(site,form,download,first)
        record = receipts(site)
        check(record and record['autoload'] in ('no','off') and all(value not in record['option_value']
              for value in ('@',NOMINEE.split('@')[0],form['_wpnonce'],SUBJECT,'MIME-Version','garden.png')),
              'Non-autoloaded receipt contains no message, mailbox or nonce')
        site.now += 1
        check(submit(site,form).body == first.body and receipts(site) == record,
              'Double submission after a clock change returns identical bytes with no second reservation')
        denied(submit(site,dict(form,mailbox='different@example.invalid')),409,'Changing the nominee requires a new request')
        check(snapshot(site) == before and receipts(site) == record,
              'No subscriber, consent, campaign, queue, scheduling or website changes before queue setup')

        check(submit(site,forms(site,bulk)['init']).status == 303 and apply(site,bulk,'stage',0) == 'ok'
              and status(site,bulk)['capacity'] == 19, 'Campaign staging accounts for the earlier offline capture')
        before = snapshot(site)
        delegated = opening(site,draft,both)
        check(submit(site,delegated,both).status == 200 and snapshot(site) == before
              and forms(site,bulk)['run']['limit'] == '18', 'A delegated tester consumes one shared slot without changing queue data')
        pending = opening(site,draft)
        check(submit(site,forms(site,bulk)['run']).status == 303 and int(journal(site)[-1]['units']) == 18,
              'A campaign batch honors both prior captures')
        record = receipts(site)
        denied(submit(site,pending),429,'Campaign usage can exhaust the shared capture budget')
        check(submit(site,form).body == first.body and receipts(site) == record,
              'A replay at full capacity cannot double charge')
        site.now += 60
        before = snapshot(site)
        for i in range(5):
            current = pending if i == 0 else opening(site,draft)
            check(submit(site,current).status == 200, 'Capture after minute renewal ' + str(i+1))
        extra = opening(site,draft,both)
        record = receipts(site)
        denied(submit(site,extra,both),429,'The sixth capture is blocked across different operators')
        check(receipts(site) == record and snapshot(site) == before and status(site,bulk)['capacity'] == 15,
              'Local rate denial preserves other work and leaves 15 available campaign slots')
        site.now += 60
        check(submit(site,extra,both).status == 200, 'A previously limited signed request can succeed in the next minute')

        full_hour(site,draft,start,form['request'])
        site.now += 1
        form = opening(site,draft)
        check(submit(site,form).status == 200, 'A fresh request can use the second released slot')
        record = receipts(site)
        image = site.work/'wp-content/uploads/2026/12/garden.png'
        png = image.read_bytes()
        site.request('admin',after=r"""
            $file=WP_CONTENT_DIR.'/uploads/2026/12/garden.png';$png=file_get_contents($file);
            $chunk="tEXtTitle\0Changed";$extra=pack('N',strlen($chunk)-4).$chunk.pack('N',crc32($chunk));
            file_put_contents($file,substr($png,0,-12).$extra.substr($png,-12));
        """)
        denied(submit(site,form),409,'An existing receipt cannot bypass changed image bytes')
        image.write_bytes(png)
        check(run(site,args(draft)+r"""
            $d=\YTNews\NewsletterDrafts::find($args[0]);$p=$d['profile'];$p['subject']='Changed';
            echo json_encode(!is_wp_error(\YTNews\NewsletterDrafts::saveProfile($d['id'],$d['revision'],$p)));
        """), 'An explicit new profile revision succeeds')
        denied(submit(site,form),409,'A receipt cannot bypass a new saved revision')
        check(receipts(site) == record, 'Stale previews consume no slots')
        fresh = opening(site,draft)
        check(run(site,r"""
            echo json_encode($wpdb->update($wpdb->options,['option_value'=>'broken'],['option_name'=>'yt_news_test_receipts_v1']));
        """) == 1, 'Inject damaged receipt data in the fixture')
        denied(submit(site,fresh),503,'Unreadable receipts block new captures')
        check(receipts(site)['option_value'] == 'broken' and 'run' not in forms(site,bulk)
              and run(site,r"""echo json_encode(get_option(\YTNews\Foundation::STATE)['dispatch_inhibited']);"""),
              'Both workflows preserve damaged evidence and delivery stays inhibited')


if __name__ == '__main__':
    try:
        main()
    except Exception as error:
        trace = error.__traceback__
        while trace.tb_next and trace.tb_next.tb_frame.f_code.co_filename == __file__:
            trace = trace.tb_next
        raise SystemExit(f'FAIL at test-capture.py:{trace.tb_lineno} ({type(error).__name__}) after {roundtrip.count} checks') from None
    print('M03g capture checks:', roundtrip.count, 'passed, 0 failed')
