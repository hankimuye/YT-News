"""Upgrade a disposable site and exercise the private confirmation capture and visitor flow."""
import re
import sys
from pathlib import Path

# The local email.py is an unrelated editor fixture.
directory = str(Path(__file__).resolve().parent)
sys.path = [p for p in sys.path if str(Path(p).resolve()) != directory]
from email import policy
from email.parser import BytesParser
sys.path.insert(0, directory)

import roundtrip
from audience import Document, SERVICE, VERSION, run, submit
from harness import BASE
from rehearsal import args
from roundtrip import check, replace_existing
from worker import WorkerSite


FORM = 'yt-news-confirmation-capture'
VISITOR = BASE + '/wp-admin/admin-post.php?action=yt_news_fixture_confirmation'
PAGE = SERVICE + r'(new \YTNews\LocalConsentAdmin($local))->page();'
SEED = r"""
    foreach([[$f,'initialize'],[$s,'initialize'],[$p,'initialize'],[$local,'initialize'],
             [$local,'initialize_budget']] as [$obj,$method]){
        if($obj->$method()!==true)throw new RuntimeException('consent fixture setup');
    }
    $other=wp_insert_user(['user_login'=>'confirmation_admin','user_pass'=>wp_generate_password(),
                           'role'=>'administrator']);
    if(is_wp_error($other))throw new RuntimeException('second administrator');
    $cases=[];
    foreach(['old','manual','fresh','withdraw','removed','blocked','address','scope','expire','label'] as $name){
        $key=wp_generate_uuid4();
        if($f->create_list($name==='label'?'www.example.invalid':'Issue '.$name,'Test list',$key)!==true)throw new RuntimeException('fixture list');
        $list=(int)$wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE request_key=%s',
            $wpdb->prefix.'yt_news_lists',$key));
        $mail='confirmation-'.$name.'@example.invalid';
        if($p->publish($list,0,'I request only this test list.','Tuinclub',$name==='fresh'?'nl':'en')!==true
            || $s->create($mail)!==true)throw new RuntimeException('fixture scope');
        $id=$wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE email=%s',$wpdb->prefix.'yt_news_subscribers',$mail));
        if($s->membership($id,$list,false)!==true)throw new RuntimeException('fixture membership');
        $cases[$name]=[$id,$list];
    }
    echo json_encode([$other,$cases]);
"""


def state(site):
    """Compare only hashes to avoid retaining proof, address or receipt material in diagnostics."""
    return run(site, r"""
        $state=[];
        foreach(['local_consent','memberships','subscribers'] as $table){
            $rows=$wpdb->get_results($wpdb->prepare('SELECT * FROM %i ORDER BY 1,2',$wpdb->prefix.'yt_news_'.$table),ARRAY_A);
            if(!is_array($rows)||$wpdb->last_error!=='')throw new RuntimeException('fixture read');
            $state[]=hash('sha256',serialize($rows));
        }
        $state[]=hash('sha256',serialize(get_option('yt_news_test_receipts_v1',false)));
        echo json_encode($state);
    """)


def consent(site, case, post=None):
    path = '/wp-admin/admin.php?page=yt-news-local-consent&subscriber=' + case[0]
    page = site.request('admin', uri=path, post=post, after=PAGE)
    assert page.status == 200
    return Document(page.body)


def issue(site, case, manual=False):
    # The request form has no HTML id. Read the server-provided fields as a group.
    request = None
    for tag, attrs in consent(site, case).tags:
        if tag == 'form':
            request = {}
        if tag == 'input' and request is not None and 'name' in attrs:
            request[attrs['name']] = attrs.get('value', '')
        if tag == 'button' and attrs.get('name') == 'visitor_link' and request.get('list_id') == str(case[1]):
            assert request['op'] == 'request' and request['version'] == '1' and request['ack'] == 'yes'
            if not manual:
                request['visitor_link'] = attrs['value']
            return consent(site, case, request)
    raise AssertionError('Missing request control')


def link(page):
    links = [a['href'] for a in page.all('a') if a.get('href', '').startswith(VISITOR + '#')]
    assert len(links) == 1 and re.fullmatch('[A-Za-z0-9_-]{80,384}', links[0].split('#')[1])
    return links[0]


def review(site, token):
    response = site.request('post', uri=VISITOR, uid=0, post={'step':'preview', 'token':token})
    assert response.status == 200
    return [field['value'] for field in Document(response.body).all('input') if field.get('name') == 'review']


def refused(site, form, label, uid=1):
    before = state(site)
    reply = submit(site, form, uid)
    output = reply.body + str(reply.headers)
    check(reply.status == (409 if uid == 1 else 403) and 'content-disposition' not in reply.headers
          and 'MIME-Version:' not in output and form['token'] not in output
          and '@example.invalid' not in output and state(site) == before, label)


def visitor_flow(site, case, other):
    page = issue(site, case)
    original = link(page)
    form = page.forms[FORM]
    check(set(form) == {'action', 'token', 'issued', 'request', 'binding', '_wpnonce'}
          and form['action'] == 'yt_news_confirmation_capture' and form['token'] == original.split('#')[1]
          and [(f['method'].lower(),f['action']) for f in page.all('form') if f.get('id') == FORM]
          == [('post', BASE + '/wp-admin/admin-post.php')], 'A new visitor request offers a private signed POST')
    check(FORM not in consent(site, case).forms, 'Reloading the consent screen cannot recreate a private attachment')
    refused(site, form, 'A second administrator cannot use the original capture form', other)
    before = state(site)
    response = submit(site, form)
    check(response.status == 200 and 'no-store' in str(response.headers.get('cache-control'))
          and 'message/rfc822' in str(response.headers.get('content-type'))
          and 'yt-news-confirmation.eml' in str(response.headers.get('content-disposition')),
          'The private confirmation file is downloadable without a campaign or newsletter')
    message = BytesParser(policy=policy.default.clone(raise_on_defect=True)).parsebytes(response.body.encode('ascii'))
    check(message.get_content_type() == 'multipart/alternative'
          and message['X-YT-News-Test'] == 'capture-only' and message['X-YT-News-Purpose'] == 'confirmation'
          and [str(value) for value in message.get_all('To')] == ['confirmation-fresh@example.invalid']
          and all(name not in message for name in ('Cc','Bcc','List-Unsubscribe','List-Unsubscribe-Post')),
          'Only the pending synthetic address is nominated and no campaign controls appear')
    text, html = [p.get_content() for p in message.iter_parts()]
    check(text.count(original) == 1 and [a['href'] for a in Document(html).all('a')] == [original]
          and 'Aanmelding bekijken' in html and all(value in text for value in ('Tuinclub','Issue fresh')),
          'Both alternatives use the original link and the notice selects the Dutch message')
    after = state(site)
    check(before[:3] == after[:3] and before[3] != after[3], 'Download writes a receipt and leaves consent unchanged')
    check(site.request('post', uri=VISITOR, uid=0).status == 200 and state(site) == after,
          'Opening the visitor URL without its fragment cannot grant consent')
    token = form['token']
    views = review(site, token)
    check(len(views) == 1 and state(site) == after, 'Anonymous review displays the saved scope without a grant')
    choice = {'step':'confirm', 'confirm':'yes', 'token':token, 'review':views[0]}
    result = site.request('post', uri=VISITOR, uid=0, post=choice)
    confirmed = state(site)
    check(result.status == 200 and 'role="status"' in result.body and confirmed[1:] == after[1:]
          and run(site, args(*case) + r"""
            $rows=$wpdb->get_results($wpdb->prepare('SELECT list_id,version,kind,state,digest FROM %i
                WHERE subscriber_id=%s ORDER BY id',$wpdb->prefix.'yt_news_local_consent',$args[0]),ARRAY_A);
            echo json_encode(count($rows)===3 && $rows[1]['state']==='consumed' && $rows[1]['digest']===''
                && $rows[2]['kind']==='grant' && (int)$rows[2]['list_id']===$args[1] && (int)$rows[2]['version']===1);
          """), 'Only the explicit visitor choice consumes the intent and grants that one scope')
    repeat = site.request('post', uri=VISITOR, uid=0, post=choice)
    check('role="alert"' in repeat.body and state(site) == confirmed, 'A second confirmation cannot add another grant')
    refused(site, form, 'A receipt cannot reopen a consumed confirmation')


def changed_cases(site, cases):
    scenarios = [
        ('withdraw', "$local->action('withdraw',$id,$list,1)", 'A withdrawal revokes a pending file'),
        ('removed', '$s->membership($id,$list,true)', 'Removed membership stops capture'),
        ('blocked', '$s->suppress($id)', 'Site-wide suppression stops capture'),
        ('scope', "$p->publish($list,1,'A different notice.','Tuinclub','en')", 'A revised notice blocks the earlier request'),
        ('address', r"""$wpdb->update($wpdb->prefix.'yt_news_subscribers',
            ['email'=>$mail,'canonical_key'=>hash('sha256',$mail),'folded_key'=>hash('sha256',$mail)],['id'=>$id])""",
         'A changed mailbox cannot receive the earlier request'),
    ]
    for name, change, label in scenarios:
        case = cases[name]
        form = issue(site, case).forms[FORM]
        # A direct address change models an untrusted storage edit bypassing normal invalidation.
        assert run(site, args(*case) + "[$id,$list]=$args;$mail='changed@example.invalid';$r=" + change +
                   ";echo json_encode(!is_wp_error($r)&&($r===true||$r===1||is_array($r)));")
        refused(site, form, label)


def expiry(site, case):
    initial = issue(site, case).forms[FORM]
    site.now += 899
    check(submit(site, initial).status == 200, 'The signed download still works one second before its deadline')
    site.now += 1
    refused(site, initial, 'At exactly 15 minutes even a previously downloaded form expires')
    check(len(review(site, initial['token'])) == 1, 'The visitor intent outlives the download form')
    fresh = issue(site, case).forms[FORM]
    check(fresh['token'] != initial['token'] and not review(site, initial['token'])
          and len(review(site, fresh['token'])) == 1, 'A replacement request supersedes the former visitor link')
    site.now += 172799
    views = review(site, fresh['token'])
    check(len(views) == 1, 'Visitor review still works one second before 48 hours')
    site.now += 1
    before = state(site)
    attempt = site.request('post', uri=VISITOR, uid=0, post={
        'step':'confirm','confirm':'yes','token':fresh['token'],'review':views[0]})
    check('role="alert"' in attempt.body and not review(site, fresh['token']) and state(site) == before,
          'At 48 hours neither preview nor a previously reviewed form can confirm')


def main():
    assert __debug__ and len(sys.argv) == 3, 'confirmation-lifecycle.py CANDIDATE.zip ALPHA56.zip'
    with WorkerSite(plugin=sys.argv[2], theme='59') as site:
        other, cases = run(site, SEED)
        site.now = run(site, 'echo json_encode(time()+90);')
        old = issue(site, cases['old'])
        token = link(old).split('#')[1]
        before = state(site)
        check(site.request('admin', after=VERSION).body == '0.1.0-alpha.56' and FORM not in old.forms
              and len(review(site, token)) == 1, 'A visitor intent already exists on alpha.56')
        replace_existing(site, sys.argv[1])
        check(site.request('admin', after=VERSION).body == '0.1.0-alpha.101'
              and FORM not in consent(site, cases['old']).forms and len(review(site, token)) == 1
              and state(site) == before, 'Upgrade preserves the link without creating a capture')
        manual = issue(site, cases['manual'], manual=True)
        check(FORM not in manual.forms and any(i.get('id') == 'yt-local-token-capture' for i in manual.all('input')),
              'Manual token tests never offer a confirmation message')
        special = issue(site, cases['label'])
        check(FORM not in special.forms and 'needs plain text' in ' '.join(special.text)
              and len(review(site,link(special).split('#')[1])) == 1,
              'Link-like list names retain the visitor flow with an explanation instead of a broken download')
        visitor_flow(site, cases['fresh'], other)
        # Separate the next request series from the bounded ten-minute risk bucket.
        site.now += 601
        changed_cases(site, cases)
        expiry(site, cases['expire'])
        check(run(site,r"echo json_encode(get_option(\YTNews\Foundation::STATE)['dispatch_inhibited']===true);"),
              'Delivery remains inhibited throughout the confirmation lifecycle')


if __name__ == '__main__':
    try:
        main()
    except Exception as error:
        trace = error.__traceback__
        while trace.tb_next and trace.tb_next.tb_frame.f_code.co_filename == __file__:
            trace = trace.tb_next
        raise SystemExit(f'FAIL at confirmation-lifecycle.py:{trace.tb_lineno} ({type(error).__name__}) '
                         f'after {roundtrip.count} checks') from None
    print('Confirmation lifecycle checks:', roundtrip.count, 'passed, 0 failed')
