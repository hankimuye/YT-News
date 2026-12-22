"""Approval on a disposable site with an encrypted dedicated SMTP profile. DNS and sockets are stubbed."""
import json
import os
from pathlib import Path
from runpy import run_path
import secrets
import sys

from audience import AUDIENCE, Document, run
from opt_in_site import OptInSite
from rehearsal import args
from roundtrip import check, param

HERE=Path(__file__).resolve().parent
approval=run_path(str(HERE/'newsletter-approval.py'))
smtp=run_path(str(HERE/'smtp-trial-settings.py'))
EARLY=smtp['EARLY']
HOST=smtp['HOST']
NEW_PASSWORD=secrets.token_hex(12)
PRIVATE=(smtp['USER'],smtp['PASSWORD'],NEW_PASSWORD,smtp['KEY'])


def settings(site,password):
    reply=site.request('admin','/wp-admin/admin.php?page=yt-news-settings',early=EARLY,
                       after=r'\YTNews\VisitorContact::settings();')
    assert reply.status==200 and all(v not in reply.body for v in PRIVATE)
    fields=Document(reply.body).forms[smtp['SETTINGS']]
    update=fields | dict(route='smtp',port='587',host=HOST,username=smtp['USER'],password=password)
    saved=site.request('post',early=EARLY,post=update)
    assert saved.status==303 and param(saved.location,'delivery_result')=='saved'
    assert all(v not in saved.body+str(saved.headers) for v in PRIVATE)


def exercise(site):
    data=approval['setup'](site)
    # The opt-in fixture installs a namespaced clock. The SMTP fixture provides global DNS and socket stubs.
    site.now=None
    settings(site,smtp['PASSWORD'])
    data['campaign']=run(site,args(data['draft'])+r"""
        $artifact=$c->review($args[0])['artifact'];
        $id=wp_generate_uuid4();
        if ($c->prepare($id,$artifact->draft,$artifact->revision,$artifact->digest,'smtp')!==true) {
            throw new RuntimeException('dedicated approval mailing');
        }
        echo json_encode($id);
    """)
    data['selection']=approval['save'](site,data['campaign'],data['lists'])
    approval['initialize'](site,data,EARLY)
    response=approval['page'](site,data,EARLY)
    old=approval['form'](site,data,EARLY)
    check('Dedicated SMTP' in response.body and HOST+':587' in response.body
          and all(v not in response.body+str(response.headers) for v in (*PRIVATE,*approval['private'](data)))
          and HOST not in json.dumps(old) and not (site.work/'attempts').exists(),
          'The dedicated SMTP review shows the relay without exposing credentials, transferring recipient data or connecting')

    # Preserve only the first protected settings record in this disposable database, never a cleartext password.
    assert run(site,r"""
        $old=get_option('yt_news_delivery_v1');
        echo json_encode($old['route']==='smtp' && add_option('fixture_reviewed_delivery',$old,'',false));
    """)
    settings(site,NEW_PASSWORD)
    fresh=approval['form'](site,data,EARLY)
    before=approval['storage'](site)
    check(old['digest']!=fresh['digest'] and approval['post'](site,old,EARLY).status==409
          and not approval['approvals'](site) and before==approval['storage'](site),
          'A replacement login at the same host and port invalidates the previously reviewed decision')

    stale=EARLY+r"""
        add_filter('pre_option_yt_news_delivery_v1',static fn()=>get_option('fixture_reviewed_delivery'));
    """
    assert site.request('admin',early=stale,after=r"""
        global $wpdb;
        $visible=get_option('yt_news_delivery_v1');
        $record=$wpdb->get_var($wpdb->prepare('SELECT option_value FROM %i WHERE option_name=%s',
            $wpdb->options,'yt_news_delivery_v1'));
        $current=maybe_unserialize($record);
        echo json_encode($visible===get_option('fixture_reviewed_delivery') && $current['smtp']!==$visible['smtp']
            && $current['smtp']['host']===$visible['smtp']['host'] && $current['smtp']['port']===$visible['smtp']['port']);
    """).json
    check(approval['post'](site,old,stale).status==409 and not approval['approvals'](site)
          and before==approval['storage'](site) and not (site.work/'attempts').exists(),
          'A cached copy of the old credentials cannot authorize approval against a newer database record')

    result=approval['post'](site,fresh,EARLY)
    assert approval['posted_to_review'](result,data)
    record,=approval['approvals'](site)
    after=approval['storage'](site)
    check(json.loads(record['payload'])['digest']==fresh['digest']
          and all(v not in record['payload']+str(result.headers) for v in (*PRIVATE,HOST))
          and approval['receipt'](approval['page'](site,data,EARLY).body,True)
          and not (site.work/'attempts').exists() and after[1:]==before[1:] and after[0][1:]==before[0][1:],
          'The freshly reviewed SMTP profile records one current approval with no login in the receipt, lookup, socket or scheduled mail')
    def messages(early):
        return site.request('admin',early=early,after=AUDIENCE+args(data['campaign'],fresh['digest'])+r"""
            $service=new \YTNews\NewsletterApprovals($wpdb,$c,$a);
            $copies=0;
            $out=$service->checkMessages($args[0],$args[1],static function ($mail) use (&$copies) {
                $copies++;
                return true;
            });
            echo json_encode([$out,$copies]);
        """).json
    check(messages(EARLY)==[{'count':1,'permissions':2,'links':2},1] and after==approval['storage'](site)
          and not (site.work/'attempts').exists(),
          'The dedicated SMTP check prepares a private copy without looking up or connecting to the relay')

    def queue(early,action):
        return site.request('admin',early=early,after=AUDIENCE+args(data['campaign'],fresh['digest'])+r"""
            $queue=(new \YTNews\NewsletterApprovals($wpdb,$c,$a))->queue();
            if ('ACTION'==='simulate') $args[]=$queue->status($args[0])['revision'];
            echo json_encode($queue->ACTION(...$args));
        """.replace('ACTION',action)).json
    check(queue(EARLY,'initialize') and queue(EARLY,'prepare') and queue(EARLY,'check')
          and not (site.work/'attempts').exists(),
          'A dedicated SMTP newsletter can be held and rechecked without contacting the relay')
    assert run(site,r"""echo json_encode(update_option('fixture_reviewed_delivery',get_option('yt_news_delivery_v1')));""")
    settings(site,secrets.token_hex(12))
    check(not queue(EARLY,'simulate') and not queue(stale,'simulate') and not (site.work/'attempts').exists(),
          'A stale dedicated SMTP account blocks a batch without contacting the relay')
    check(not queue(EARLY,'check') and not queue(stale,'check') and not (site.work/'attempts').exists(),
          'A changed SMTP account blocks queue checks even when the previous settings are cached')
    check(messages(EARLY)==[None,0] and messages(stale)==[None,0] and not (site.work/'attempts').exists(),
          'A changed SMTP password blocks preparation even if a cached approval still appears current')
    check(approval['receipt'](approval['page'](site,data,EARLY).body,False)
          and approval['approvals'](site)==[record] and not (site.work/'attempts').exists(),
          'A later dedicated SMTP login change makes the receipt historical without modifying it')

    # Restore the exact approved encrypted option in the disposable site only.
    assert run(site,r"""echo json_encode(update_option('yt_news_delivery_v1',get_option('fixture_reviewed_delivery')));""")
    check(queue(EARLY,'simulate') and not (site.work/'attempts').exists()
          and approval['approvals'](site)==[record],
          'The approved dedicated SMTP queue completes its pending simulation without any relay request')


if __name__=='__main__':
    if not __debug__ or len(sys.argv)!=2 or os.getenv('YT_NEWS_DISPOSABLE')!='yes':
        raise SystemExit('YT_NEWS_DISPOSABLE=yes python3 tests/editor/newsletter-approval-smtp.py CANDIDATE.zip')
    with OptInSite(plugin=sys.argv[1]) as site:
        exercise(site)
