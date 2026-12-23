"""One real-format opt-in, disposable WordPress only. Native mail and sockets are disabled."""
import json
from pathlib import Path
import sys
from uuid import uuid4

from approval import cron_hooks
from audience import Document, VERSION, run
from opt_in_site import (CORE, PLUGIN, PROFILE, UNSUBSCRIBE, VISITOR, OptInSite, link, message, post, request_form,
                         request_link, review, screen, seed, send, setup, smtp, trial, unsubscribe_link)
from rehearsal import args
from roundtrip import check, param, replace_existing


def events(site, data):
    return run(site, args(data['id']) + r"""
        $rows=$wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE subscriber_id=%s ORDER BY id',
            $wpdb->prefix.'yt_news_local_consent',$args[0]),ARRAY_A);
        if (!is_array($rows) || $wpdb->last_error!=='') throw new RuntimeException('consent read');
        echo json_encode($rows);
    """)


def visitor(site, token, review_code=None, **changes):
    values = {'step': 'preview', 'token': token}
    if review_code is not None:
        values.update(step='confirm', review=review_code, confirm='yes')
    response = site.request('post', VISITOR, uid=0, post=values | changes)
    assert response.status in (200, 400, 403, 409, 422)
    assert token not in str(response.headers) and UNSUBSCRIBE not in str(response.headers)
    assert '@example.org' not in response.body
    if 'role="status"' not in response.body:
        assert UNSUBSCRIBE not in response.body
    return Document(response.body)


def preview(site, data, token):
    page = visitor(site, token)
    text = ''.join(page.text)
    assert all(data[k] in text for k in ('title','controller','notice'))
    inputs = {el['name']: el.get('value') for el in page.all('input') if 'name' in el}
    assert inputs['token'] == token and inputs['step'] == 'confirm' and inputs['review']
    return inputs['review']


def denied(site, form, label, fixture=CORE, uid=1):
    reply, calls = post(site, form, fixture, uid)
    refused = reply.status in (400,403,409,422,503)
    if reply.status == 303:
        refused = param(reply.location,'optin') in ('limited','blocked','changed','unavailable','expired')
    check(refused and not calls, label)


def invalid(site, data, token, code, label):
    before = events(site,data)
    page = visitor(site, token)
    visitor(site,token,code)
    check(not any(el.get('name') == 'review' for el in page.all('input')) and data['notice'] not in ''.join(page.text)
          and events(site,data)==before, label)


def inspect(call, data, sender, address):
    email = message(call)
    to = data['email']
    check(email.get_all('To') == [to] and call['to'] in (to,[to])
          and not any(h in email for h in ('Cc','Bcc','Resent-To','X-YT-News-Test','List-Unsubscribe','List-Unsubscribe-Post')),
          'Only the requested inbox receives the transactional message')
    source, = email['From'].addresses
    check(source.display_name == sender and source.addr_spec == address and '[YT News test]' not in str(email['Subject']),
          'The approved sender reaches the recorder without a test subject')
    parts = list(email.iter_parts())
    url = link(call)
    leave = unsubscribe_link(call)
    check(url.split('#')[1] != leave.split('#')[1]
          and [a.get('href') for a in Document(parts[1].get_content()).all('a')] == [url, leave]
          and all(p.get_content().count(url)==p.get_content().count(leave)==1 for p in parts)
          and all(url not in value and leave not in value for _,value in email.raw_items()),
          'Confirmation and unsubscribe use separate, matching private links in text and HTML only')
    check(email.get_content_type() == 'multipart/alternative'
          and all(p.get_content_charset() == 'utf-8' and not p.is_attachment()
                  and '48' in p.get_content() and data['title'] in p.get_content()
                  and to not in p.get_content() and 'offline-password' not in p.get_content()
                  and '#yt-news-unsubscribe' not in p.get_content() for p in parts),
          'Both UTF-8 alternatives state the list, deadline and same private confirmation link')
    return url.split('#')[1]


def exercise(site, data):
    initial = cron_hooks(site)
    another = seed(site,data['email'],locale='nl_NL',ident=data['id'])
    example = seed(site,'example@example.invalid')
    check(not any(k.startswith('yt-news-opt-in-') for k in screen(site,example).forms),
          'A test subscriber has no real confirmation form')
    start = request_form(site,data)
    approved = review(site,data,fields=start)
    check(not events(site,data) and 'mailbox' not in start and 'mailbox' not in approved,
          'Review is read-only and the recipient is fixed by the stored record')
    denied(site, approved, 'Anonymous submission refused', uid=0)
    denied(site, approved, 'Revoked consent permission refused', CORE + trial['DENY'].replace('CAP','yt_news_review_consent'))
    denied(site, approved, 'Restore hold prevents handoff', CORE + trial['HOLD'])
    denied(site, approved, 'A preemptive mail callback prevents handoff', CORE + trial['HOOKS'][0])
    denied(site, {k:v for k,v in approved.items() if k != 'approve'}, 'Approval cannot be omitted')
    for key, value in [('_wpnonce',start['_wpnonce']),('subscriber',example['id']),('list',str(another['list'])),
                       ('version','2'),('request',str(uuid4())),('sender','Different name'),('from','other@example.org'),
                       ('mailbox','other@example.org'),('bcc','another@example.org')]:
        denied(site, approved | {key:value}, 'Tampered '+key+' never reaches the recorder')
    denied(site, start | {'from':'invalid@example.invalid'}, 'Test sender rejected for real consent')
    check(events(site,data)==[], 'Denied actions spend no confirmation intent')
    site.now += 900
    denied(site, approved, 'Approval expires after fifteen minutes')
    approved = review(site,data)
    result = send(site,approved)
    token = inspect(result,data,PROFILE['sender'],PROFILE['from'])
    history = events(site,data)
    check(all(row['source']=='double_opt_in' and int(row['list_id'])==data['list'] for row in history)
          and sum(row['kind']=='intent' for row in history)==1 and not any(row['kind']=='grant' for row in history)
          and token not in json.dumps(history) and unsubscribe_link(result).split('#')[1] not in json.dumps(history)
          and '@' not in json.dumps(history),
          'One real intent stores no reusable token, email address or grant')
    repeat, calls = post(site,approved)
    check(repeat.status in (303,403,409) and not calls and events(site,data)==history,
          'A repeated approval produces no second attempt')
    page = site.request('post',VISITOR,uid=0)
    check(page.status==200 and 'no-store' in str(page.headers['cache-control']) and token not in page.body
          and data['title'] not in page.body and events(site,data)==history, 'An anonymous link scanner cannot grant consent')
    code = preview(site,data,token)
    visitor(site,token,code,confirm='')
    visitor(site,token,'wrong')
    bad = ('A' if token[0]!='A' else 'B') + token[1:]
    invalid(site,data,bad,code,'An altered token discloses no subscription and cannot grant consent')
    check(history==events(site,data), 'Preview, a missing click and stale review data leave consent pending')
    denied_fixture = run(site,args(data['id'],data['list'],token) + r"""
        [$id,$list,$token]=$args;
        echo json_encode(is_wp_error($local->issue_confirmation($id,$list,1,true))
            && is_wp_error($local->preview_confirmation($token))
            && is_wp_error($local->redeem_confirmation($token,'invalid')));
    """)
    check(denied_fixture and events(site,data)==history, 'The fixture workflow cannot issue or consume real confirmation links')
    visitor(site,token,code)
    grant, = [r for r in events(site,data) if r['kind']=='grant']
    check(int(grant['version'])==1 and int(grant['list_id'])==data['list'] and grant['source']=='double_opt_in',
          'An explicit click records one grant for the requested list and notice version only')
    invalid(site,data,token,code,'Reopening or replaying a used link cannot create another grant')
    overview = screen(site,data)
    check('Confirmed' in ''.join(overview.text) and 'yt-news-opt-in-'+str(data['list']) not in overview.forms
          and 'yt-news-opt-in-'+str(another['list']) in overview.forms,
          'The profile displays confirmed consent only on the correct list')
    check(initial==cron_hooks(site) and run(site,args(data['id'])+r"""
        $details=$s->detail($args[0]);
        $report=(new ReflectionMethod(\YTNews\DiagnosticsAdmin::class,'report'))->invoke(
            new \YTNews\DiagnosticsAdmin($wpdb,$f,$s,$p));
        echo json_encode([$details['row']['status'],$report['checks']['test_consent_isolated'],
            get_option(\YTNews\Foundation::STATE)['dispatch_inhibited'],is_wp_error($s->privacy_export($args[0]))]);
    """)==['unverified','ready',True,True],
          'The grant leaves global identity, test isolation, subscriber dispatch and test export restrictions intact')


def changed(site):
    data = seed(site,'notice@example.org')
    form = review(site,data)
    update = args(data['list']) + r"""
        echo json_encode($p->publish($args[0],1,'I agree to the new notice.','The Garden Club','en')===true);
    """
    assert run(site,update)
    denied(site,form,'A changed consent notice invalidates approval before handoff')
    for name, change in (
        ('notice', r"""$p->publish($args[1],1,'New edition.','The Garden Club','en')"""),
        ('membership', '$s->membership($args[0],$args[1],true)'),
        ('site-wide suppression', '$s->suppress($args[0])'),
    ):
        data = seed(site,name.split('-')[0]+'-after@example.org')
        token = request_link(site,data).split('#')[1]
        code = preview(site,data,token)
        assert run(site,args(data['id'],data['list'])+'echo json_encode('+change+'===true);')
        invalid(site,data,token,code,'Invalidated after a change to '+name)


def limited(site, data, expected, label):
    key = 'yt-news-opt-in-'+str(data['list'])
    old = events(site,data)
    if key in screen(site,data).forms:
        fields = request_form(site,data)
        reply, calls = post(site,fields)
        assert not calls
        if reply.status == 200:
            denied(site, review(site,data,fields=fields), 'A rate-limited approval reaches no mailer')
        else:
            assert reply.status in (303,409,422)
    check(events(site,data)==old and sum(e['kind']=='intent' for e in old)==expected, label)


def limits(site):
    data = seed(site,'limits@example.org')
    first = request_link(site,data).split('#')[1]
    code = preview(site,data,first)
    site.now += 899
    limited(site,data,1,'The per-list cooldown keeps the original intent intact')
    site.now += 1
    second = request_link(site,data).split('#')[1]
    check(second != first,'After 15 minutes the operator may request a new link')
    invalid(site,data,first,code,'A replacement supersedes the earlier link')
    next_list = seed(site,data['email'],locale='nl_NL',ident=data['id'])
    request_link(site,next_list)
    site.now += 901
    limited(site,data,3,'Three requests across lists exhaust the rolling mailbox allowance')
    site.now += 24*3600
    token = request_link(site,data).split('#')[1]
    site.now += 48*3600-1
    code = preview(site,data,token)
    site.now += 1
    invalid(site,data,token,code,'The private confirmation link expires at exactly 48 hours')


def plugin(site, archive):
    data = setup(site)
    site.now = None
    smtp['load'](site,archive)
    form = review(site,data,PLUGIN)
    denied(site,form,'A WP Mail SMTP hold blocks an existing approval',PLUGIN+"define('WPMS_DO_NOT_SEND', true);")
    call = send(site,form,PLUGIN)
    token = inspect(call,data,smtp['NAME'],smtp['FROM'])
    code = preview(site,data,token)
    visitor(site,token,code)
    check(len(smtp['captures'](site))==1 and sum(e['kind']=='grant' for e in events(site,data))==1,
          'WP Mail SMTP Lite hands off one clickable message and accepting it sends no further email')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) not in (3,4):
        raise SystemExit('python3 tests/editor/opt-in.py CANDIDATE.zip wp-mail-smtp.4.11.0.zip [ALPHA91.zip]')
    with OptInSite(plugin=sys.argv[3] if len(sys.argv)==4 else sys.argv[1]) as site:
        data = setup(site)
        if len(sys.argv)==4:
            assert site.request(after=VERSION).body=='0.1.0-alpha.91'
            replace_existing(site,sys.argv[1])
            check(site.request(after=VERSION).body=='0.1.0-alpha.113' and events(site,data)==[],
                  'An upgrade to Alpha 96 preserves a pending Alpha 91 subscriber without requesting confirmation')
        exercise(site,data)
        changed(site)
        limits(site)
    with OptInSite(plugin=sys.argv[1]) as site:
        plugin(site,Path(sys.argv[2]))
