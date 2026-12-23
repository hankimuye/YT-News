"""Rehearse a confirmation on a fresh site without creating a campaign or enabling cron."""
from pathlib import Path
from runpy import run_path
import sys
from tempfile import TemporaryDirectory

flow = run_path(str(Path(__file__).with_name('confirmation-lifecycle.py')))
privacy = run_path(str(Path(__file__).with_name('subscriber-capacity.py')))
import roundtrip
from audience import Document, VERSION, run
from rehearsal import args
from roundtrip import check
from worker import WorkerSite

VISITOR = flow['VISITOR']
CONTROL = 'yt-news-simulate-notice-'
DENY_TEST = """
    add_filter('map_meta_cap',static fn($caps,$cap)=>
        $cap==='yt_news_test_transport'?['do_not_allow']:$caps,100,2);
"""


def page(site, case, post=None, early=''):
    uri = '/wp-admin/admin.php?page=yt-news-local-consent&subscriber=' + case[0]
    return site.request('admin', uri=uri, post=post, after=flow['PAGE'], early=early)


def request(site, case):
    fields = {}
    for tag, attrs in flow['consent'](site, case).tags:
        if tag == 'form':
            fields = {}
        if tag == 'input' and 'name' in attrs:
            fields[attrs['name']] = attrs.get('value','')
        if tag == 'button' and attrs.get('name') == 'visitor_link' and attrs.get('value') == 'queue':
            assert fields['op']=='request' and fields['list_id']==str(case[1]) and fields['ack']=='yes'
            return dict(fields,visitor_link='queue')
    raise AssertionError('No signed opt-in control')


def events(site, case):
    return run(site,args(*case)+r"""
        [$id,$list]=$args;
        $rows=$wpdb->get_results($wpdb->prepare(
            "SELECT id,kind,state,ref_id FROM %i WHERE subscriber_id=%s AND list_id=%d ORDER BY id",
            $wpdb->prefix.'yt_news_local_consent',$id,$list),ARRAY_A);
        if(!is_array($rows)||$wpdb->last_error!=='')throw new RuntimeException('consent read');
        echo json_encode($rows);
    """)


def proof(site, case):
    return run(site,args(*case)+r"""
        $proof=$local->campaignFixtureEvidence($args[0],$args[1],1);
        echo json_encode($proof['eligible']??null);
    """)


def queued(site, case):
    response = page(site, case, request(site, case))
    assert response.status == 200
    view = Document(response.body)
    token = flow['link'](view).split('#')[1]
    assert flow['FORM'] not in view.forms and 'Test confirmation queued.' in response.body
    rows = events(site,case)
    intent = rows[-2]['id']
    assert [r['kind'] for r in rows[-3:]] == ['assert','intent','notice']
    assert rows[-1]['state']=='queued' and rows[-1]['ref_id']==intent
    form = view.forms[CONTROL + intent]
    assert form['intent']==intent and form['op']=='simulate_notice' and '_wpnonce' in form
    return form,token


def snapshot(site):
    # The per-peer admission bucket records failed requests by design.
    site_budget = run(site,r"""
        $times=$wpdb->get_var($wpdb->prepare('SELECT timestamps FROM %i WHERE bucket=0',
            $wpdb->prefix.'yt_news_request_budget'));
        echo json_encode(hash('sha256',$times));
    """)
    return flow['state'](site),site_budget


def confirm(site, token):
    review, = flow['review'](site, token)
    response = site.request('post',uri=VISITOR,uid=0,
                            post=dict(step='confirm',confirm='yes',token=token,review=review))
    assert response.status==200 and 'role="status"' in response.body


def controls(site, case):
    fields = request(site,case)
    before = snapshot(site)
    denied = page(site,case,dict(fields,ack=''))
    check(VISITOR+'#' not in denied.body and snapshot(site)==before,
          'A simulated confirmation requires explicit agreement to the original notice')
    # Force the third insert to affect zero rows. The assertion, intent and
    # site admission must all roll back, and no private link may escape.
    failure = page(site,case,fields,r"""
        add_filter('query',static function($sql){
            if(str_starts_with($sql,'INSERT INTO')&&str_contains($sql,'yt_news_local_consent')
               && str_contains($sql,"'notice'"))return 'SELECT 1 WHERE FALSE';
            return $sql;
        });
    """)
    check(VISITOR+'#' not in failure.body and snapshot(site)==before and not events(site,case),
          'A failed notification write rolls back the entire request and site reservation')
    denied = page(site,case,fields,DENY_TEST)
    check(denied.status==403 and VISITOR+'#' not in denied.body and snapshot(site)==before,
          'The queue button cannot bypass the test permission')
    form,token = queued(site,case)
    fresh = page(site,case)
    check(CONTROL+form['intent'] in Document(fresh.body).forms and token not in fresh.body
          and token not in str(form) and proof(site,case) is False,
          'The manual action survives a reload without restoring the visitor secret or granting consent')
    before = snapshot(site)
    forged = site.request('admin', uri='/wp-admin/admin.php?page=yt-news-local-consent&subscriber='
                          +case[0]+'&yt_news_result=notice_simulated',after=flow['PAGE'])
    check('Confirmation simulated.' not in forged.body and snapshot(site)==before,
          'A query parameter cannot announce or execute a successful simulation')
    replay = page(site,case,fields)
    check(VISITOR+'#' not in replay.body and snapshot(site)==before,
          'A duplicate request within the cooldown cannot append another notification')
    for key in ('_wpnonce','intent'):
        response = page(site,case,dict(form,**{key:form[key]+'1'}))
        check(response.status in (400,403) and snapshot(site)==before,'Reject altered manual control '+key)
    check(page(site,case,form,DENY_TEST).status==403 and snapshot(site)==before,
          'A revoked test permission stops the signed action')
    page(site,case,form,r"""
        add_filter('query',static function($sql){
            if(str_starts_with($sql,'UPDATE')&&str_contains($sql,'yt_news_local_consent')
               && str_contains($sql,"'simulated'"))return 'SELECT 1 WHERE FALSE';
            return $sql;
        });
    """)
    check(snapshot(site)==before,'A failed completion write rolls back the shared test receipt')
    result = page(site,case,form)
    after = snapshot(site)
    rows = events(site,case)
    check(result.status==200 and 'Confirmation simulated.' in result.body
          and CONTROL+form['intent'] not in Document(result.body).forms
          and token not in result.body and rows[-1]['state']=='simulated' and rows[-2]['state']=='pending'
          and len(rows)==3 and after[0][3]!=before[0][3] and proof(site,case) is False,
          'One simulation uses one test receipt and leaves the original intent pending')
    page(site,case,form)
    check(snapshot(site)==after,'Replaying a completed simulation has no effect')
    confirm(site,token)
    check(proof(site,case) is True and [r['kind'] for r in events(site,case)].count('grant')==1,
          'Only explicit visitor confirmation grants the original campaign scope')


def skip(site,case,form,label):
    before = flow['state'](site)[3]
    page(site,case,form)
    matching = [r for r in events(site,case) if r['kind']=='notice' and r['ref_id']==form['intent']]
    check(len(matching)==1 and matching[0]['state']=='skipped' and flow['state'](site)[3]==before,label)


def lifecycle(site, cases):
    case = cases['manual']
    form,token = queued(site,case)
    confirm(site,token)
    skip(site,case,form,'Early visitor confirmation prevents a later attempt')
    check(proof(site,case) is True,'Skipping a consumed request leaves the visitor grant valid')
    scenarios = [
        ('withdraw',"$local->action('withdraw',$id,$list,1)",'Withdrawal'),
        ('blocked','$s->suppress($id)','Suppression'),
        ('removed','$s->membership($id,$list,true)','Membership removal'),
        ('scope',"$p->publish($list,1,'A different notice.','Tuinclub','en')",'Revised notice'),
        ('address',r"""$wpdb->update($wpdb->prefix.'yt_news_subscribers',
            ['email'=>$mail,'canonical_key'=>hash('sha256',$mail),'folded_key'=>hash('sha256',$mail)],['id'=>$id])""",
         'Mailbox replacement'),
    ]
    for name,change,label in scenarios:
        case = cases[name]
        form,_ = queued(site,case)
        assert run(site,args(*case)+"[$id,$list]=$args;$mail='changed@example.invalid';$r="+change+
                   ";echo json_encode(!is_wp_error($r)&&($r===true||$r===1||is_array($r)));")
        skip(site,case,form,label+' prevents simulation without charging a slot')

    site.now += 601
    case = cases['expire']
    old,token = queued(site,case)
    site.now += 900
    current,new_token = queued(site,case)
    skip(site,case,old,'A new request supersedes only the earlier notification')
    check(not flow['review'](site,token) and len(flow['review'](site,new_token))==1
          and events(site,case)[-1]['state']=='queued','The replacement remains available')
    site.now += 172800
    skip(site,case,current,'Exactly 48 hours after issuance the notification has expired')
    check(not flow['review'](site,new_token),'Expiry leaves no visitor confirmation or automatic replacement')


def erase(site, case):
    form,token = queued(site,case)
    check(run(site,args(*case)+r"""
        $export=$s->privacy_export($args[0]);
        $rows=$export['local_fixture_events'];
        $last=end($rows);
        echo json_encode($last['kind']==='notice' && $last['state']==='queued'
            && !isset($last['digest']) && !$export['delivery_eligible'] && !$export['consent_evidence']);
    """),'Private export includes the pending job without proof material or consent')
    check(run(site,args(*case)+privacy['PRIVACY']+r"""
        if($privacy->initialize()!==true||!\YTNews\AuditTrail::initialize($wpdb)||$s->initialize_markers()!==true)
            throw new RuntimeException('privacy setup');
        if($s->suppress($args[0])!==true)throw new RuntimeException('privacy suppression');
        [$id,$rid]=$verify('confirmation-old@example.invalid','erase');
        echo json_encode($s->erase_synthetic($id,$rid,true)===true);
    """) and not events(site,case),'Verified erasure removes the pending job with its intent')
    before = snapshot(site)
    page(site,case,form)
    check(not flow['review'](site,token) and snapshot(site)==before,
          'An erased request cannot be simulated or confirmed from an old form')


def main():
    if not __debug__ or len(sys.argv)!=2:
        raise SystemExit('python3 tests/editor/confirmation-notice.py CANDIDATE.zip')
    config = WorkerSite(plugin=sys.argv[1],theme='59')
    with TemporaryDirectory(dir=config.work.parent) as scratch, privacy['rooted'](config,scratch) as site:
        check(site.request('admin',after=VERSION).body=='0.1.0-alpha.116','Install the candidate on a fresh site')
        _,cases = run(site,flow['SEED'])
        site.now = run(site,'echo json_encode(time()+90);')
        flow['issue'](site,cases['old'])
        check([r['kind'] for r in events(site,cases['old'])]==['assert','intent'],
              'The ordinary visitor button creates only a link')
        controls(site,cases['fresh'])
        site.now += 601
        before = snapshot(site)
        invalid = page(site,cases['label'],request(site,cases['label']))
        check(VISITOR+'#' not in invalid.body and snapshot(site)==before and not events(site,cases['label']),
              'An unsafe message label cannot leave a partial request or consume a site reservation')
        lifecycle(site,cases)
        erase(site,cases['old'])


if __name__=='__main__':
    try:
        main()
    except Exception as error:
        trace = error.__traceback__
        while trace.tb_next and trace.tb_next.tb_frame.f_code.co_filename == __file__:
            trace = trace.tb_next
        raise SystemExit(f'FAIL at confirmation-notice.py:{trace.tb_lineno} ({type(error).__name__}) '
                         f'after {roundtrip.count} checks') from None
