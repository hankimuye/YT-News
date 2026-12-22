"""One disposable WordPress site. No external recipients, sockets or native mail."""
from pathlib import Path
from runpy import run_path
import re
import sys

from audience import run
from opt_in_site import CORE, VISITOR, OptInSite, link, post, request_link, review, screen, seed
from rehearsal import args
from roundtrip import check, param

checks = run_path(str(Path(__file__).with_name('opt-in.py')))
privacy = run_path(str(Path(__file__).with_name('subscriber-privacy.py')))
events, preview, visitor = (checks[key] for key in ('events','preview','visitor'))


def exercise(site):
    site.now = run(site, 'echo json_encode(time());')
    assert run(site, privacy['PRIVACY'] + r"""
        foreach ([$f,$s,$p,$privacy] as $service) {
            if ($service->initialize()!==true) throw new RuntimeException('fixture storage');
        }
        echo json_encode((bool)\YTNews\AuditTrail::initialize($wpdb));
    """)
    data = seed(site, 'private@example.org')
    who = data['id']
    config = screen(site,data).forms['yt-news-opt-in-setup']
    reply,calls = post(site,config)
    check(not calls and param(reply.location,'optin')=='ready' and events(site,data)==[],
          'One-time setup creates consent storage and limits without mail or consent')
    check('yt-news-opt-in-'+str(data['list']) not in screen(site,data).forms,
          'Set a public contact page before requesting consent')
    assert run(site,r"""
        $page=wp_insert_post(['post_type'=>'page','post_status'=>'publish','post_title'=>'Contact']);
        echo json_encode(update_option(\YTNews\VisitorContact::OPTION,$page,false));
    """)
    approval = review(site,data)
    lose_attempt = r"""
        add_filter('query',static fn($sql)=>str_starts_with($sql,'INSERT INTO `'.$GLOBALS['wpdb']->prefix.'yt_news_local_consent`')
            && str_contains($sql,"'dispatch'")?'SELECT 1 WHERE 0=1':$sql);
    """
    failed,calls = post(site,approval,CORE+lose_attempt)
    check(not calls and param(failed.location,'optin')=='blocked' and events(site,data)==[],
          'Failed attempt reservation rolls back the intent before mail')
    lose_result = r"""
        add_filter('query',static fn($sql)=>str_starts_with($sql,'UPDATE `'.$GLOBALS['wpdb']->prefix.'yt_news_local_consent`')
            && str_contains($sql,"SET state='accepted'")?'SELECT 1 WHERE 0=1':$sql);
    """
    approval = review(site,data)
    reply,calls = post(site,approval,CORE+lose_result)
    check(len(calls)==1 and param(reply.location,'optin')=='uncertain' and events(site,data)[1]['state']=='sending',
          'A lost result after handoff leaves one uncertain attempt')
    token = link(calls[0]).split('#')[1]
    repeat,again = post(site,approval)
    check(not again and param(repeat.location,'optin')=='repeated' and len(events(site,data))==2,
          'Repeating an interrupted approval cannot contact the mailer')
    code = preview(site,data,token)
    lose_grant = r"""
        add_filter('query',static fn($sql)=>str_starts_with($sql,'INSERT INTO `'.$GLOBALS['wpdb']->prefix.'yt_news_local_consent`')
            && str_contains($sql,"'grant'")?'SELECT 1 WHERE 0=1':$sql);
    """
    result = site.request('post',VISITOR,uid=0,early=lose_grant,
                          post=dict(step='confirm',confirm='yes',token=token,review=code))
    check('role="alert"' in result.body and events(site,data)[0]['state']=='pending' and preview(site,data,token)==code,
          'A failed consent insert rolls back consumption of the private proof')
    visitor(site,token,code)
    check([e['state'] for e in events(site,data)]==['consumed','sending','recorded'],
          'The person who received the message can confirm after an interrupted receipt')
    form = lambda op: privacy['form'](site,who,op)
    action = lambda op,**updates: privacy['post'](site,form(op),**updates)
    assert action('create')=='request_created' and action('verify',ack='yes')=='request_verified'
    file = site.request('post',post=form('consume'))
    check(file.status==200 and [e['kind'] for e in file.json['consent_evidence']]==['intent','dispatch','grant']
          and token not in file.body and not re.search('[a-f0-9]{64}',file.body) and 'digest' not in file.body.split('scope')[0]
          and file.json['delivery_eligible'] is False,
          'A verified export includes consent history without reusable proofs or authorization to mail')
    assert run(site,args(who)+r"""echo json_encode($s->suppress($args[0])===true && $s->initialize_markers()===true);""")
    assert action('create_erase')=='erase_created' and action('verify_erase',ack='yes')=='erase_verified'
    check(action('apply_erase',ack='yes')=='subscriber_erased' and not events(site,data),
          'Verified erasure removes all confirmation records for this address')
    checks['invalid'](site,data,token,code,'Erasure leaves the original link unusable')
    later=seed(site,'later@example.org')
    request_link(site,later)
    site.now += 172800
    count=run(site,privacy['PRIVACY']+r"""echo json_encode($privacy->close_expired_consent());""")
    record=events(site,later)[0]
    check(count==1 and record['state']=='expired' and not record['digest'],
          'Housekeeping clears expired real proof digests')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv)!=2:
        raise SystemExit('python3 tests/editor/opt-in-recovery.py CANDIDATE.zip')
    with OptInSite(plugin=sys.argv[1]) as site:
        exercise(site)
