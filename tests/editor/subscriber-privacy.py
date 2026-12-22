"""Real-address privacy operations using reserved example.org mailboxes in the offline WP fixture."""
import re
import sys

from audience import Document, SERVICE, run
from harness import Site
from rehearsal import args
from roundtrip import check, param

PRIVACY = r"""
    $privacy=new \YTNews\PrivacyRequests($wpdb,$s);
    $err=static fn($value)=>is_wp_error($value)?$value->get_error_code():$value;
"""
SETUP = PRIVACY+r"""
    foreach([$f,$s,$p,$privacy] as $service){
        if($service->initialize()!==true)throw new RuntimeException('setup');
    }
    if(!\YTNews\AuditTrail::initialize($wpdb))throw new RuntimeException('journal');
    $key=wp_generate_uuid4();
    if($f->create_list('Private letters','Fixture',$key)!==true)throw new RuntimeException('list');
    $list=(int)$wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE request_key=%s',$wpdb->prefix.'yt_news_lists',$key));
    if($s->create('Reader@example.org',$id)!==true||$s->membership($id,$list,false)!==true
        ||$s->create('fixture@example.invalid',$test)!==true)throw new RuntimeException('profiles');
    echo json_encode([$id,$test]);
"""


def page(site, key, uid=1):
    return site.request('admin', uri='/wp-admin/admin.php?page=yt-news-privacy&subscriber='+key, uid=uid,
                        after=SERVICE+PRIVACY+r'(new \YTNews\PrivacyAdmin($privacy,$s))->page();')


def form(site, key, name):
    for html in re.findall(r'<form\b.*?</form>', page(site,key).body, re.S):
        data = Document(html.replace('<form ', '<form id="request" ', 1)).forms['request']
        if data.get('op') == name:
            return {k: v for k, v in data.items() if k not in ('submit','_wp_http_referer','ack')}
    raise AssertionError('Missing privacy form '+name)


def post(site, fields, **updates):
    reply = site.request('post', post=dict(fields, **updates))
    return param(reply.location, 'yt_news_result')


def main(site):
    who, test = run(site, SETUP)

    def case(code, *values):
        return run(site, PRIVACY+args(who,test,*values)+'[$who,$test]=$args;'+code)

    detail = site.request('admin',uri='/wp-admin/admin.php?page=yt-news-subscribers&view=privacy&subscriber='+who,
                          after=SERVICE+r'(new \YTNews\SubscriberAdmin($s))->page();')
    check('Open privacy requests' in detail.body and 'yt_news_sub_export' not in detail.body,
          'The privacy tab offers the request workflow without a direct development download')
    check(case(r"""
        echo json_encode([is_wp_error($s->privacy_export($who)),
            is_wp_error($s->privacy_export($who,hash('sha256','Reader@example.org'))),
            $s->privacy_export($test)['subscriber']['email']]);
    """) == [True,True,'fixture@example.invalid'], 'A guessed digest cannot open the test-only export for a real profile')
    check(page(site,who,uid=0).status==403, 'An unauthenticated visitor cannot access privacy requests')
    create = form(site,who,'create')
    check(site.request('post',post=dict(create,subscriber=test)).status==403,
          'A request form cannot target a different subscriber')
    check(post(site,create)=='request_created' and 'Record verification' in page(site,who).body,
          'An administrator can open a request for an ordinary mailbox')
    verify = form(site,who,'verify')
    check(post(site,verify)=='request_verify' and case(r"""
        echo json_encode($err($s->verified_export($who,$args[2])));
    """,verify['request'])=='request_verify', 'Export requires an explicit external identity check')
    check(post(site,verify,ack='yes')=='request_verified',
          'Administrator verification enables the private download')
    consume = form(site,who,'consume')
    check(case(r"""
        $owner=wp_insert_user(['user_login'=>'privacy91','user_pass'=>wp_generate_password(),'role'=>'administrator']);
        if(is_wp_error($owner))throw new RuntimeException('second user');
        wp_set_current_user($owner);
        echo json_encode(is_wp_error($s->verified_export($who,$args[2])));
    """,consume['request']), 'Another administrator cannot use the verified request')
    downloaded = site.request('post',post=consume)
    check(downloaded.status==200 and 'no-store' in downloaded.headers['cache-control'][-1]
          and 'yt-news-subscriber.json' in downloaded.headers['content-disposition'][-1],
          'The export downloads as a private JSON attachment')
    data=downloaded.json
    check(data['subscriber']['email']=='Reader@example.org'
          and data['list_associations'][0]['association']=='pending'
          and not data['delivery_eligible'] and not data['consent_evidence']
          and data['privacy_requests'][0]['status']=='consumed'
          and not re.search('[a-f0-9]{64}',downloaded.body)
          and not any(s in downloaded.body for s in ('fixture@','_key','owner_id','token','rehearsal')),
          'The file contains one profile, pending lists and request history without matching keys or other identities')
    check(post(site,consume)=='request_unavailable', 'The verified download cannot be replayed')
    check(case(r"""echo json_encode($err($privacy->action('create_erase',$who)));""")=='erase_blocked',
          'An unblocked address cannot be erased')
    check(post(site,form(site,who,'create_rectify'))=='rectify_created'
          and post(site,form(site,who,'verify_rectify'),ack='yes')=='rectify_verified',
          'An unverified profile supports a separate correction request')
    correction=form(site,who,'apply_rectify')
    check(post(site,correction,ack='yes',corrected_email='oops@example.invalid')=='rectify_address'
          and case(r"""
            $privacy->action('create_rectify',$test);
            $rid=$privacy->inspect($test)['rows'][0]['id'];
            $privacy->action('verify_rectify',$test,$rid,true);
            echo json_encode($err($privacy->rectify($test,$rid,'oops@example.org',true)));
          """)=='rectify_address', 'Corrections cannot cross the ordinary and rehearsal boundary in either direction')
    corrected=site.request('post',post=dict(correction,ack='yes',corrected_email='corrected@example.org'))
    target=param(corrected.location,'subscriber')
    check(param(corrected.location,'yt_news_result')=='rectified' and target!=who and case(r"""
        $new=$s->detail($args[2]);
        echo json_encode([$s->detail($who)['row']['status'],$new['row']['status'],$new['members']]);
    """,target)==['suppressed','unverified',[]], 'Correction blocks the original and transfers no list or approval')
    check(post(site,create)=='request_created' and post(site,form(site,who,'verify'),ack='yes')=='request_verified',
          'The blocked address can still request an export')
    pending=form(site,who,'consume')
    check(post(site,form(site,who,'create_erase'))=='erase_created'
          and post(site,form(site,who,'verify_erase'),ack='yes')=='erase_verified',
          'A blocked subscriber requires a newly verified erasure request')
    check(case(r"""
        $rows=$privacy->inspect($who)['rows'];
        $rid=array_values(array_filter($rows,fn($r)=>$r['kind']==='erase'))[0]['id'];
        echo json_encode([$err($s->erase_synthetic($who,$rid,true)),$err($s->erase_verified($who,$rid,true)),
            $s->initialize_markers()===true]);
    """)==['privacy_test_only','marker_storage',True], 'The test-only route and missing key both prevent removal')
    erase=form(site,who,'apply_erase')
    check(post(site,erase)=='not_ready', 'Permanent removal requires a separate confirmation')
    check(post(site,form(site,who,'subject_hold_enable'),ack='yes')=='subject_hold_enabled'
          and post(site,erase,ack='yes')=='subject_hold'
          and post(site,form(site,who,'subject_hold_release'),ack='yes')=='subject_hold_released',
          'An individual retention hold blocks a previously authorized erasure')
    check(case(r"""
        $fail=static fn($sql)=>str_starts_with($sql,'INSERT INTO `'.$wpdb->prefix.'yt_news_privacy_audit`')
            ?'SELECT 1 WHERE 0=1':$sql;
        add_filter('query',$fail);
        $result=$s->erase_verified($who,$args[2],true);
        remove_filter('query',$fail);
        echo json_encode([$err($result),$s->detail($who)['row']['status'],count($s->detail($who)['members'])]);
    """,erase['request'])==['audit_unavailable','suppressed',1],
          'Journal write failure preserves the blocked address, list and verified request')
    check(post(site,erase,ack='yes')=='subscriber_erased' and post(site,erase,ack='yes')=='request_unavailable',
          'Verified erasure succeeds once after the hold is released')
    check(post(site,pending)=='request_subject' and case(r"""
        $table=$wpdb->prefix.'yt_news_privacy_requests';
        $open=$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE subscriber_id=%s AND
            (subject_key<>'' OR status IN ('pending','verified'))",$table,$who));
        $removed=$s->detail($who);
        echo json_encode([(int)$open,$removed['row']['status'],$removed['row']['email'],$removed['members'],
            $err($s->create('READER@example.org')),$s->detail($args[2])['row']['status']]);
    """,target)==[0,'erased','',[],'subscriber_suppressed','unverified'],
          'Erasure retires outstanding requests and memberships, prevents re-entry and preserves the corrected address')
    check(case(r"""
        $records=\YTNews\AuditTrail::recent($wpdb);
        $labels=array_column($records,'action');
        echo json_encode(in_array('subscriber_correction',$labels,true)&&in_array('subscriber_erasure',$labels,true)
            &&!str_contains(json_encode($records),'@')&&!str_contains(json_encode($records),$who)
            &&get_option(\YTNews\Foundation::STATE)['dispatch_inhibited']===true);
    """), 'Journal events distinguish subscriber operations with no address, profile ID or permission to send')


if __name__ == '__main__':
    with Site(plugin=sys.argv[1]) as site:
        main(site)
