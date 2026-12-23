"""List and global unsubscribe, disposable WordPress only. No external recipients or connections."""
import json
import os
from pathlib import Path
from runpy import run_path
import sys

from audience import Document, VERSION, run
from opt_in_site import (CORE, PLUGIN, UNSUBSCRIBE, OptInSite, link, message, request_link,
                         request_unsubscribe_link, review, screen, seed, send, setup, smtp, trial, unsubscribe_link)
from rehearsal import args
from roundtrip import check, replace_existing

HERE = Path(__file__).resolve().parent
opt = run_path(str(HERE / 'opt-in.py'))
privacy = run_path(str(HERE / 'subscriber-privacy.py'))


def snapshot(site, data):
    return run(site, args(data['id']) + r"""
        $profile=$s->detail($args[0]);
        $history=$wpdb->get_results($wpdb->prepare(
            'SELECT * FROM %i WHERE subscriber_id=%s ORDER BY id',
            $wpdb->prefix.'yt_news_local_consent',$args[0]),ARRAY_A);
        if (is_wp_error($profile) || !is_array($history) || $wpdb->last_error!=='') {
            throw new RuntimeException('withdrawal read');
        }
        echo json_encode(['status'=>$profile['row']['status'],
            'members'=>(object)array_column($profile['members'],'membership','list_id'),
            'events'=>$history,'inhibited'=>get_option(\YTNews\Foundation::STATE)['dispatch_inhibited']]);
    """)


def withdrawals(state):
    return [(e['kind'],int(e['list_id'])) for e in state['events']
            if e['source']=='double_opt_in' and e['state']=='recorded' and e['kind'] in ('withdraw','withdraw_all')]


def page(site, fields=None, uid=0, early=''):
    reply = site.request('post', UNSUBSCRIBE, post=fields, uid=uid, early=early)
    assert reply.status in (200,400,403,409,422,503)
    assert 'no-store' in str(reply.headers.get('cache-control')) and not reply.location
    assert '@example.org' not in reply.body and '%40example.org' not in reply.body
    if fields:
        assert fields['token'] not in str(reply.headers)
    return Document(reply.body)


def review_link(site, token, uid=0, early=''):
    doc = page(site, {'token':token, 'step':'preview'}, uid, early)
    form = doc.forms['withdrawal']
    assert form['step']=='withdraw' and form['token']==token and form['review']
    assert token not in ''.join(doc.text) and not any(token in el.get('href','') for el in doc.all('a'))
    return form


def succeeded(doc):
    return any(el.get('role')=='status' for _,el in doc.tags) and 'withdrawal' not in doc.forms


def get_links(site, data, fixture=CORE):
    call = send(site,review(site,data,fixture),fixture)
    confirm = link(call).split('#')[1]
    leave = unsubscribe_link(call).split('#')[1]
    mail = message(call)
    check(confirm!=leave and not mail.get_all('List-Unsubscribe-Post') and not mail.get_all('List-Unsubscribe')
          and all(data['email'] not in part.get_content() and data['id'] not in part.get_content()
                  for part in mail.iter_parts()),
          'Both alternatives have matching, private confirmation and withdrawal links without one-click headers')
    return confirm,leave


def upgrade(site, candidate):
    data = setup(site)
    assert site.request(after=VERSION).body=='0.1.0-alpha.92'
    token = request_link(site,data).split('#')[1]
    code = opt['preview'](site,data,token)
    old = seed(site,'older@example.org')
    active = request_link(site,old).split('#')[1]
    opt['visitor'](site,active,opt['preview'](site,old,active))
    prior = snapshot(site,old)
    assert prior['events'][-1]['kind']=='grant'
    before = snapshot(site,data)
    replace_existing(site,candidate)
    check(site.request(after=VERSION).body=='0.1.0-alpha.114' and snapshot(site,data)==before,
          'The Alpha 92 pending record survives an in-place upgrade without a new attempt')
    start = screen(site,old).forms['yt-news-unsubscribe-'+str(old['list'])]
    staff = Document(site.request('post',post=start).body).forms['withdrawal']
    check(prior==snapshot(site,old) and succeeded(page(site,staff | {'scope':'list'},uid=1))
          and withdrawals(snapshot(site,old))==[('withdraw',old['list'])],
          'A subscriber confirmed in Alpha 92 can leave with administrator assistance and no new confirmation')
    success = opt['visitor'](site,token,code)
    urls = [a['href'] for a in success.all('a') if a.get('href','').startswith(UNSUBSCRIBE+'#')]
    check(len(urls)==1 and token not in urls[0] and any(e['kind']=='grant' for e in snapshot(site,data)['events']),
          'A confirmation started in Alpha 92 can complete and offers a separate unsubscribe link')
    form = review_link(site,urls[0].split('#')[1])
    check(succeeded(page(site,form | {'scope':'list'}))
          and withdrawals(snapshot(site,data))==[('withdraw',data['list'])],
          'The link offered on the upgraded confirmation page withdraws that list')


def scopes(site):
    data = setup(site)
    other = seed(site,data['email'],locale='nl_NL',ident=data['id'])
    unrelated = seed(site,'unrelated@example.org')
    confirm,leave = get_links(site,data)
    confirm_other,leave_other = get_links(site,other)
    foreign = request_unsubscribe_link(site,unrelated).split('#')[1]
    start = snapshot(site,data)
    separate = snapshot(site,unrelated)
    entry = page(site)
    check(not entry.all('button') or all(b.get('name')!='scope' for b in entry.all('button')),
          'A GET does not offer a blind one-click action')
    form = review_link(site,leave)
    another = review_link(site,leave_other,uid=1)
    check(snapshot(site,data)==start and form['review']!=another['review'],
          'Logged-in and anonymous previews are read-only and bound to the list')
    bad = ('A' if leave[0]!='A' else 'B')+leave[1:]
    for token in (bad,confirm):
        error = page(site,dict(step='preview',token=token))
        assert 'withdrawal' not in error.forms and data['title'] not in ''.join(error.text)
    for invalid in [form, form | {'scope':'unknown'}, form | {'scope':'list','token':bad},
                    form | {'scope':'all','review':'wrong'}, another | {'scope':'all','review':form['review']},
                    form | {'scope':'list','token':foreign}]:
        assert not succeeded(page(site,invalid))
    check(snapshot(site,data)==start and snapshot(site,unrelated)==separate,
          'Invalid codes, missing choices and stale or cross-recipient review fields leave every subscriber unchanged')
    check(run(site,args(data['id'],data['list'],leave)+r"""
        echo json_encode(is_wp_error($local->issue_unsubscribe($args[0],$args[1]))
            && is_wp_error($local->redeem_unsubscribe($args[2],'all'))
            && is_wp_error((new \YTNews\OptIn($wpdb))->preview($args[2])));
    """), 'A withdrawal link cannot confirm a subscription or enter the test workflow')
    fixture = seed(site,'practice@example.invalid')
    synthetic = run(site,args(fixture['id'],fixture['list'])+r"""
        echo json_encode($local->issue_unsubscribe($args[0],$args[1])['unsubscribe_token']);
    """)
    check('withdrawal' not in page(site,dict(step='preview',token=synthetic)).forms,
          'A rehearsal link cannot open the real withdrawal page')

    opt['visitor'](site,confirm,opt['preview'](site,data,confirm))
    code = opt['preview'](site,other,confirm_other)
    granted = snapshot(site,data)
    assert any(e['kind']=='grant' and int(e['list_id'])==data['list'] for e in granted['events'])
    form = review_link(site,leave)
    check(succeeded(page(site,form | {'scope':'list'})),
          'A subscriber can leave a confirmed list without an account')
    one = snapshot(site,data)
    check(one['status']=='unverified' and one['members']=={str(data['list']):'removed',str(other['list']):'pending'}
          and withdrawals(one)==[('withdraw',data['list'])] and one['inhibited']
          and [e for e in granted['events'] if int(e['list_id'])==other['list']]==
              [e for e in one['events'] if int(e['list_id'])==other['list']],
          'The first withdrawal leaves another pending membership and its proof unchanged')
    check(succeeded(page(site,form | {'scope':'list'})) and snapshot(site,data)==one,
          'A repeated list withdrawal succeeds without duplicate evidence or changes')
    check(run(site,args(data['id'],data['list'])+r"""
        echo json_encode(is_wp_error($s->membership($args[0],$args[1],false)));
    """) and 'yt-news-opt-in-'+str(data['list']) not in screen(site,data).forms,
          'Reassigning the list cannot reinstate the withdrawn subscription')
    opt['visitor'](site,confirm_other,code)
    check(any(e['kind']=='grant' and int(e['list_id'])==other['list'] for e in snapshot(site,data)['events']),
          'A different list can still be confirmed after a list-only withdrawal')
    third = seed(site,data['email'],ident=data['id'])
    pending = request_link(site,third).split('#')[1]
    pending_code = opt['preview'](site,third,pending)
    all_form = review_link(site,leave,uid=1)
    check(succeeded(page(site,all_form | {'scope':'all'},uid=1)),
          'A previously withdrawn list still offers site-wide withdrawal to a logged-in recipient')
    all_lists = snapshot(site,data)
    check(all_lists['status']=='suppressed' and len(all_lists['members'])==3
          and set(all_lists['members'].values())=={'removed'}
          and withdrawals(all_lists)==[('withdraw',data['list']),('withdraw_all',0)]
          and all(e['state']!='pending' and not e['digest'] for e in all_lists['events'] if e['kind']=='intent')
          and leave not in json.dumps(all_lists) and all_lists['inhibited'],
          'Site-wide withdrawal suppresses confirmed and pending lists and clears remaining proof digests')
    opt['invalid'](site,third,pending,pending_code,'An older confirmation cannot undo site-wide withdrawal')
    check(succeeded(page(site,all_form | {'scope':'all'})) and succeeded(page(site,all_form | {'scope':'list'}))
          and snapshot(site,data)==all_lists
          and snapshot(site,unrelated)==separate,
          'Site-wide replay is idempotent and a separate mailbox remains untouched')
    check(run(site,args(data['id'],unrelated['list'],data['email'])+r"""
        echo json_encode(is_wp_error($s->membership($args[0],$args[1],false))
            && is_wp_error($s->create($args[2])));
    """), 'Neither a new association nor duplicate admission can silently restore site-wide consent')


def boundaries(site):
    data = setup(site)
    confirm,token = get_links(site,data)
    code = opt['preview'](site,data,confirm)
    hold = trial['HOLD']
    check(succeeded(page(site,review_link(site,token,early=hold) | {'scope':'list'},early=hold)),
          'Withdrawal remains available during a restore hold')
    opt['invalid'](site,data,confirm,code,'List withdrawal cancels an unconsumed confirmation')
    data = seed(site,'renamed@example.org')
    token = request_unsubscribe_link(site,data).split('#')[1]
    form = review_link(site,token)
    assert run(site,args(data['list'])+r"""
        $list=$f->list_detail($args[0]);
        echo json_encode($f->edit_list($args[0],'Updated title','Fixture',$f->list_revision($list),true)===true);
    """)
    before = snapshot(site,data)
    check(not succeeded(page(site,form | {'scope':'list'})) and snapshot(site,data)==before,
          'A title change invalidates a prior review without withdrawing the reader')
    check(succeeded(page(site,review_link(site,token) | {'scope':'list'})),
          'The original private link offers a fresh review after a title change')
    for index,change in enumerate(('$f->archive_list($args[1])','$s->membership($args[0],$args[1],true)')):
        data = seed(site,'history'+str(index)+'@example.org')
        token = request_unsubscribe_link(site,data).split('#')[1]
        assert run(site,args(data['id'],data['list'])+'echo json_encode('+change+'===true);')
        site.now += 60*86400
        form = review_link(site,token)
        check(succeeded(page(site,form | {'scope':'all'})) and snapshot(site,data)['status']=='suppressed',
              'A two-month-old link still supports global withdrawal after '+('list archive','membership removal')[index])
    who = data['id']
    assert run(site,privacy['PRIVACY']+r"""
        echo json_encode($privacy->initialize()===true && \YTNews\AuditTrail::initialize($wpdb)
            && $s->initialize_markers()===true);
    """)
    def action(op,**updates):
        return privacy['post'](site,privacy['form'](site,who,op),**updates)
    assert action('create_erase')=='erase_created' and action('verify_erase',ack='yes')=='erase_verified'
    assert action('apply_erase',ack='yes')=='subscriber_erased'
    check('withdrawal' not in page(site,dict(step='preview',token=token)).forms
          and not succeeded(page(site,form | {'scope':'all'})) and not snapshot(site,data)['events'],
          'Verified erasure removes withdrawal history and invalidates the old link and review')
    orphan = seed(site,'orphan@example.org')
    token = request_unsubscribe_link(site,orphan).split('#')[1]
    # Corrupt only the final isolated fixture to model an old link whose original list is gone.
    assert run(site,args(orphan['id'],orphan['list'])+r"""
        echo json_encode($wpdb->delete($wpdb->prefix.'yt_news_memberships',
           ['subscriber_id'=>$args[0],'list_id'=>$args[1]])===1
           && $wpdb->delete($wpdb->prefix.'yt_news_lists',['id'=>$args[1]])===1);
    """)
    doc = page(site,dict(step='preview',token=token))
    check([b.get('value') for b in doc.all('button') if b.get('name')=='scope']==['all']
          and succeeded(page(site,doc.forms['withdrawal'] | {'scope':'all'}))
          and snapshot(site,orphan)['status']=='suppressed',
          'A missing list and association cannot prevent site-wide withdrawal')


def plugin(site, archive):
    data = setup(site)
    site.now = None
    smtp['load'](site,archive)
    confirm,token = get_links(site,data,PLUGIN)
    opt['visitor'](site,confirm,opt['preview'](site,data,confirm))
    form = review_link(site,token)
    check(succeeded(page(site,form | {'scope':'all'})) and len(smtp['captures'](site))==1
          and snapshot(site,data)['status']=='suppressed',
          'WP Mail SMTP Lite carries the link and the withdrawal sends no follow-up message')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) not in (3,4) or os.getenv('YT_NEWS_DISPOSABLE')!='yes':
        raise SystemExit('python3 tests/editor/withdrawal.py CANDIDATE.zip wp-mail-smtp.4.11.0.zip [ALPHA92.zip]')
    if len(sys.argv)==4:
        with OptInSite(plugin=sys.argv[3]) as site:
            upgrade(site,sys.argv[1])
    with OptInSite(plugin=sys.argv[1]) as site:
        scopes(site)
    with OptInSite(plugin=sys.argv[1]) as site:
        boundaries(site)
    with OptInSite(plugin=sys.argv[1]) as site:
        plugin(site,Path(sys.argv[2]))
