"""Alpha 90 → 95. Disposable WordPress, reserved examples only, no mail or network."""
import json
from pathlib import Path
import re
from runpy import run_path
import sys
from uuid import uuid4

from approval import cron_hooks
from audience import Document, SERVICE, VERSION, rows, run, submit
from harness import Site
from rehearsal import args
from rename import newsletters
from roundtrip import check, param, replace_existing

flow = run_path(str(Path(__file__).with_name('newsletter-flow.py')))
capacity = run_path(str(Path(__file__).with_name('subscriber-capacity.py')))
DIR = '/wp-admin/admin.php?page=yt-news-subscribers'
CODE = r"""
    $code=static fn($value)=>is_wp_error($value)?$value->get_error_code():$value;
"""
ERR = r"""
    $consent=new \YTNews\ConsentTest($wpdb,$s,$p);
    $diagnostics=new \YTNews\DiagnosticsAdmin($wpdb,$f,$s,$p);
"""


def directory(site, query='', post=None):
    return site.request('admin', DIR+query, post=post,
        after=SERVICE+r'(new \YTNews\SubscriberAdmin($s))->page();').body


def form(site, action, query=''):
    forms = re.findall(r'<form\b[^>]*>(.*?)</form>', directory(site,query), re.S)
    part, = [h for h in forms if 'name="action" value="'+action+'"' in h]
    nonce, = re.findall('name="_wpnonce" value="([^"]+)"', part)
    return dict(action=action, _wpnonce=nonce)


def preview(site, target, cells):
    (site.work/'tmp'/'capacity.csv').write_text('email\n'+'\n'.join(cells)+'\n')
    return site.request('admin',early=capacity['UPLOAD'],after=SERVICE+args(target)+CODE+r"""
        echo json_encode($code($p->preview(H_ROOT.'/tmp/capacity.csv',$args[0],1)));
    """).json


def cases(site, zip_path):
    check(site.request(after=VERSION).body=='0.1.0-alpha.90','Alpha 90 is installed')
    draft, _, editor, target = flow['setup'](site)
    start = Document(newsletters(site,draft).body).forms[flow['FORM']]
    assert submit(site,start).status==303
    mailing = start['request_id']

    def review():
        return run(site,args(mailing,target)+r'echo json_encode($a->review($args[0],[$args[1]]));')

    initial, hooks = review(), cron_hooks(site)
    before = form(site,'yt_news_sub_create')
    old = preview(site,target,['prior@example.invalid','unverified@example.org'])
    check(initial['counts']['unique']==1 and initial['counts']['excluded']==1
          and old['rows'][1]['state']=='test_only','Previous rehearsal has one eligible, one pending and no real addresses')
    replace_existing(site,zip_path)
    check(site.request(after=VERSION).body=='0.1.0-alpha.118' and review()==initial,
          'In-place upgrade keeps the reviewed draft, the audience and its consent evidence')
    check(submit(site,before|{'yt_news_email':'early@example.org'}).status==403
          and capacity['commit'](site,old)=='import_preview',
          'Pre-upgrade forms and previews cannot store newly supported addresses')
    add = form(site,'yt_news_sub_create')
    mailbox = 'Reader+pilot@EXAMPLE.ORG'
    request = add|{'yt_news_email':mailbox}
    check(submit(site,request,uid=editor).status==403 and submit(site,request,uid=0).status in (400,403)
          and submit(site,request|{'_wpnonce':'no'}).status==403,
          'Anonymous, unauthorized and unsigned creation requests fail')
    for raw in ['reader','x@.org','a@example.org,b@example.org','a@example.org\r\nBcc: x@example.org',
                'person@127.0.0.1','x@example.local','x@example.test']:
        check(param(submit(site,add|{'yt_news_email':raw}).location,'yt_news_result')=='invalid_email',
              'Reject invalid, reserved or multiple mailbox input')
    response = submit(site,request)
    ident = param(response.location,'subscriber')
    check(param(response.location,'yt_news_result')=='sub_created' and 'Reader' not in response.location
          and '@' not in response.location and '%40' not in response.location,
          'Adding a real-format address opens its own profile through a private record ID')
    check(param(submit(site,request).location,'yt_news_result')=='subscriber_exists',
          'Posting twice creates only one record')
    member = form(site,'yt_news_sub_membership','&subscriber='+ident)
    reply = submit(site,member|{'yt_news_member_action':'add','yt_news_subscriber':ident,'yt_news_list':str(target)})
    check(param(reply.location,'yt_news_result')=='member_pending','The mailing list association starts pending')
    detail = run(site,args(ident)+r'echo json_encode($s->detail($args[0]));')
    check(detail['row']['status']=='unverified' and detail['row']['email']=='Reader+pilot@example.org'
          and [x['membership'] for x in detail['members']]==['pending'],
          'Normalize the domain, keep the local part and store no consent')
    check(run(site,args(ident,target)+CODE+ERR+r"""
        [$id,$list]=$args;
        if($consent->initialize()!==true)throw new RuntimeException('test storage');
        echo json_encode([is_wp_error($consent->issue($id,$list,1)),is_wp_error($consent->inspect($id)),
            is_wp_error($local->action('request',$id,$list,1,true)),is_wp_error($local->inspect($id)),
            is_wp_error($s->privacy_export($id))]);
    """)==[True]*5,'Consent simulators and the direct test export refuse even a known subscriber ID')
    check(review()==initial,'Adding a real list member leaves test totals and approval digest unchanged')
    check(run(site,CODE+r"""
        echo json_encode([$s->create('Local@bücher.org'),$code($s->create('Local@xn--bcher-kva.org')),
            count($s->search('Local@BÜCHER.org','',0,1,'real')['rows'])]);
    """)==[True,'subscriber_exists',1],'Unicode and ASCII domain spellings share one record and one search result')
    check(run(site,CODE+r"""
        echo json_encode([$s->create('Case@example.org'),$code($s->create('case@example.org')),
            count($s->search('case@example.org','review',0,1,'real')['rows'])]);
    """)==[True,'case_collision',1],'A different local-part case triggers review without a duplicate')
    check(run(site,r"""
        echo json_encode($s->create('blocked@example.org',$id)===true&&$s->suppress($id)===true);
    """),'Create a site-wide address block')
    cells=['reader2@example.org','mixed@example.invalid','reader2@EXAMPLE.ORG','Reader+pilot@example.org',
           'blocked@example.org','+formula@example.org','broken','conflict@example.org','CONFLICT@example.org']
    data = preview(site,target,cells)
    check([r['state'] for r in data['rows']]==['new','new','duplicate','existing','suppressed','invalid',
          'invalid','ambiguous','ambiguous'] and all(not r['email'] for r in data['rows'][2:]),
          'Mixed CSV preview separates new, conflicting, blocked and skipped addresses')
    check(capacity['commit'](site,data|{'payload':data['payload']+'x'})=='import_preview'
          and run(site,'echo json_encode($s->subscriber_count());')==6,'Preview and payload tampering write nothing')
    check(capacity['commit'](site,data)[:2]==['imported','imported']
          and capacity['commit'](site,data)[:2]==['existing','existing'],
          'Confirming a mixed CSV twice creates two unverified records exactly once')
    report=run(site,args(target)+r"""
        $result=[];foreach(['real','test',''] as $kind){
            $result[]=[count($s->search('','',0,1,$kind)['rows']),count($s->search('','',$args[0],1,$kind)['rows'])];
        }
        echo json_encode($result);
    """)
    check(report==[[5,2],[3,3],[8,5]],'Real and test filters combine with the mailing list and share the site limit')
    current = review()
    check(current['counts']['selected']==3 and current['counts']['unique']==1 and current['counts']['excluded']==2,
          'Only the new test address changes rehearsal totals')
    response = run(site,args(mailing,target,str(uuid4()),current['digest'])+r"""
        echo json_encode($a->capture($args[0],[$args[1]],$args[2],$args[3]));
    """)
    captured, = rows(site)
    check(response['counts']==current['counts'] and ident not in captured['payload'] and '@example.org' not in captured['payload'],
          'Saved recipient selection contains no real subscriber ID or address')
    summary=run(site,ERR+r"""
        if(!\YTNews\AuditTrail::initialize($wpdb))throw new RuntimeException('journal');
        $snapshot=(new \YTNews\Recovery($wpdb,$f,$s,$p))->checkpoint();
        $result=(new ReflectionMethod($diagnostics,'report'))->invoke($diagnostics);
        echo json_encode([is_wp_error($snapshot)?$snapshot->get_error_code():'unexpected',$result['checks']]);
    """)
    check(summary[0]=='recovery_storage' and summary[1]['test_consent_isolated']=='ready'
          and summary[1]['dispatch_inhibited']=='ready' and '@' not in json.dumps(summary),
          'The offline reset refuses mailing tables and diagnostics confirm isolation and the delivery lock')
    check(hooks==cron_hooks(site) and run(site,args(ident)+r"""
        $found=(int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE subscriber_id=%s',
            $wpdb->prefix.'yt_news_local_consent',$args[0]));
        echo json_encode([$found,get_option('yt_news_test_receipts_v1',[])]);
    """)==[0,[]],'Subscriber work schedules no confirmation and creates no consent or email attempt')


if __name__=='__main__':
    assert __debug__ and len(sys.argv)==3
    with Site(plugin=sys.argv[2]) as fixture:
        cases(fixture,sys.argv[1])

    # The developer-only reset is scoped to the original audience tables. Use a separate fresh install.
    with Site(plugin=sys.argv[1]) as fixture:
        flags=run(fixture,r'''
            foreach([$f,$s,$p] as $service){if($service->initialize()!==true)throw new RuntimeException('setup');}
            if(!\YTNews\AuditTrail::initialize($wpdb)||$s->create('old@example.invalid')!==true)throw new RuntimeException('journal');
            $recovery=new \YTNews\Recovery($wpdb,$f,$s,$p);
            $before=$recovery->checkpoint();
            if($s->create('pilot@example.org')!==true)throw new RuntimeException('create');
            $after=$recovery->checkpoint();
            echo json_encode([$before['fixture_reset_eligible'],$after['fixture_reset_eligible']]);
        ''')
        check(flags==[True,False],'One real address prevents resetting an otherwise disposable set of test records')
