"""Final approval on an isolated WordPress site. Addresses belong to reserved example domains."""
from hashlib import sha256
import json
import os
from pathlib import Path
from runpy import run_path
import sys
from urllib.parse import unquote_plus, urlencode
from uuid import uuid4

from audience import AUDIENCE, Document, SERVICE, URL, run
from opt_in_site import OptInSite, trial, CORE as RECORDER
from rehearsal import args
from roundtrip import check, param

CORE = RECORDER.replace('/trial.json','/approval-trial.json')
selection = run_path(str(Path(__file__).with_name('subscriber-selection.py')))
fixture = selection['fixture']
storage = fixture['storage']
PROFILE = {'sender':'Garden Club','from':'editor@example.org','reply':'reply@example.org',
           'contact':'help@example.org','subject':'Garden newsletter'}


def save(site, campaign, lists, expected=1):
    digest=selection['review'](site,campaign,lists)['digest']
    result=selection['save'](site,campaign,lists,digest)
    assert result['counts']['unique']==expected
    return result['id']


def mailing(site):
    return run(site,args(PROFILE)+r"""
        $draft=\YTNews\NewsletterDrafts::create('Saved garden issue',\YTNews\NewsletterLayout::sample('5.0.59'),'5.0.59');
        if (is_wp_error($draft)) throw new RuntimeException('approval draft');
        $profile=array_replace($draft['profile'],$args[0]);
        $draft=\YTNews\NewsletterDrafts::saveProfile($draft['id'],$draft['revision'],$profile);
        if (is_wp_error($draft)) throw new RuntimeException('approval sender');
        $mail=$c->review($draft['id'])['artifact'];
        $cid=wp_generate_uuid4();
        if ($c->prepare($cid,$mail->draft,$mail->revision,$mail->digest,'wordpress')!==true) {
            throw new RuntimeException('approval mailing');
        }
        echo json_encode([$cid,$draft['id']]);
    """)


def setup(site):
    """Two active permissions for one person, two pending subscribers and a separate rehearsal member."""
    data=fixture['setup'](site)
    campaign,draft=mailing(site)
    return data | {'placeholder':data['campaign'],'profile':PROFILE,'campaign':campaign,
                   'draft':draft,'selection':save(site,campaign,data['lists'])}


INIT='yt-news-init-newsletter-approvals'
APPROVE='yt-news-approve-newsletter'
TABLE='yt_news_newsletter_approvals'
CAPS=('yt_news_prepare_campaigns','yt_news_manage_audience','yt_news_review_consent','yt_news_control_campaigns')


def page(site,data,early=CORE,*,final=True,extra=None):
    query={'campaign':data['campaign'],'subscriber_selection':data['selection']}
    if final:
        query['newsletter_review']='1'
    return site.request('admin',URL+'&'+urlencode(query | (extra or {})),early=early,
                        after=SERVICE+r'(new \YTNews\CampaignAdmin($c))->screen();')


def post(site,fields,early=CORE):
    response=site.request('post',post=fields,early=early)
    if CORE in early:
        assert (site.work/'approval-trial.json').read_text()=='[]', 'Mail was attempted during approval'
    return response


def posted_to_review(response,data):
    return response.status==303 and all(param(response.location,key)==value for key,value in
        [('campaign',data['campaign']),('subscriber_selection',data['selection']),('newsletter_review','1')])


def approvals(site):
    return run(site,r"""
        $rows=$wpdb->get_results($wpdb->prepare('SELECT * FROM %i ORDER BY campaign_id',
            $wpdb->prefix.'yt_news_newsletter_approvals'),ARRAY_A);
        if (!is_array($rows) || $wpdb->last_error!=='') throw new RuntimeException('receipt read');
        echo json_encode($rows);
    """)


def private(data):
    return [data[key][field] for key in ('first','pending','fresh','test') for field in ('id','email')]+data['tokens']


def receipt(body,current):
    doc=Document(body)
    return APPROVE not in doc.forms and any(t.get('id')=='yt-news-newsletter-receipt'
        and t.get('data-current')==('yes' if current else 'no') for _,t in doc.tags)


def form(site,data,early=CORE):
    response=page(site,data,early)
    assert response.status==200
    fields=Document(response.body).forms[APPROVE]
    assert fields['action']=='yt_news_approve_newsletter'
    assert fields['campaign']==data['campaign'] and fields['subscriber_selection']==data['selection']
    assert fields['request_id'] and fields['digest'] and fields['_wpnonce']
    return fields | {'ack':'yes'}


def initialize(site,data,early=CORE,verify=False):
    first=page(site,data,early)
    fields=Document(first.body).forms[INIT]
    assert fields['action']=='yt_news_init_newsletter_approvals'
    if verify:
        before=storage(site)
        denied=trial['DENY'].replace('CAP','yt_news_setup_site')
        check(post(site,fields | {'_wpnonce':''}).status==403
              and post(site,fields,early+denied).status==403 and before==storage(site),
              'Only an authorized, signed setup can create newsletter approval storage')
    response=post(site,fields,early)
    check(posted_to_review(response,data) and approvals(site)==[],
          'Setup opens the same newsletter review with no approval recorded')


def review(site,data):
    other=data['placeholder']
    fake=save(site,other,data['lists'])
    test=run(site,args(data['campaign'],data['lists'])+r"""
        [$cid,$ids]=$args;
        $plan=$a->review($cid,$ids);
        $id=wp_generate_uuid4();
        if (is_wp_error($a->capture($cid,$ids,$id,$plan['digest']))) throw new RuntimeException('rehearsal');
        echo json_encode($id);
    """)
    before=storage(site)
    current=Document(page(site,data,final=False).body)
    links=[a['href'] for a in current.all('a') if 'data-final-review' in a]
    check(len(links)==1 and param(links[0],'newsletter_review')=='1'
          and param(links[0],'subscriber_selection')==data['selection'] and param(links[0],'campaign')==data['campaign'],
          'The unchanged selection opens its own final review')
    for candidate in [data | {'campaign':other,'selection':fake}, data | {'selection':test}, data | {'campaign':other}]:
        invalid=Document(page(site,candidate).body)
        assert APPROVE not in invalid.forms and INIT not in invalid.forms
    check(before==storage(site),
          'A placeholder sender, a rehearsal group and a selection from another mailing cannot reach approval')
    initialize(site,data,verify=True)
    before=storage(site)
    response=page(site,data)
    doc=Document(response.body)
    text=''.join(doc.text)
    check(all(v in text for v in PROFILE.values()) and all(data[k]['title'] in text for k in ('first','second'))
          and len(doc.all('iframe'))==1 and doc.all('iframe')[0].get('sandbox')==''
          and 'This week in the garden' in doc.all('iframe')[0]['srcdoc'] and 'This week in the garden' in text,
          'The review shows the subject, complete sender, lists and both versions of the saved newsletter')
    fields=doc.forms[APPROVE]
    check(all(item not in unquote_plus(response.body+str(response.headers)) for item in private(data))
          and all(item not in json.dumps(fields) for item in PROFILE.values())
          and 'yt-news-approve-rehearsal' not in doc.forms and not any('queue' in key for key in doc.forms)
          and before==storage(site),
          'The final review is read-only, keeps recipients private and provides no rehearsal or queue action')
    return test


def guards(site,data,test):
    fields=form(site,data)
    before=storage(site)
    check(post(site,{k:v for k,v in fields.items() if k!='ack'}).status==422 and not approvals(site),
          'An explicit acknowledgment is required')
    for key,value in {'campaign':data['placeholder'],'subscriber_selection':test,'request_id':str(uuid4()),
                      'digest':'0'*64,'_wpnonce':'','action':'yt_news_approve_rehearsal'}.items():
        assert post(site,fields | {key:value}).status==403,key
    check(before==storage(site),'The signed request binds the action, mailing, subscriber selection and review fingerprint')
    for cap in CAPS:
        blocked=CORE+trial['DENY'].replace('CAP',cap)
        check(post(site,fields,blocked).status==403 and APPROVE not in Document(page(site,data,blocked).body).forms,
              'Revoking '+cap+' prevents final review and approval')
    check(post(site,fields,CORE+trial['HOLD']).status in (403,409)
          and post(site,fields,CORE+trial['HOOKS'][0]).status==409
          and before==storage(site),
          'A restore hold or a changed WordPress mail route blocks a previously reviewed approval')
    # The second database connection tries to update a grant while the original request is recording its decision.
    probe=args(data['first']['id'],data['lists'][0])+r"""
        add_filter('query',static function ($sql) use ($args) {
            global $wpdb;
            if (!str_starts_with(ltrim($sql),'INSERT INTO `'.$wpdb->prefix.'yt_news_newsletter_approvals`')) return $sql;
            $peer=new wpdb(DB_USER,DB_PASSWORD,DB_NAME,DB_HOST);
            $peer->suppress_errors(true);
            $peer->query('SET SESSION innodb_lock_wait_timeout=1');
            $peer->query('START TRANSACTION');
            try {
                $n=$peer->query($peer->prepare("UPDATE %i SET digest=%s WHERE subscriber_id=%s AND list_id=%d AND kind='grant'",
                    $wpdb->prefix.'yt_news_local_consent',str_repeat('0',64),$args[0],$args[1]));
                if ($n===false && stripos($peer->last_error,'lock wait timeout')!==false) {
                    file_put_contents(H_ROOT.'/approval-grant-locked','yes');
                }
            } finally { $peer->query('ROLLBACK'); $peer->close(); }
            return 'SELECT 1 WHERE 0=1';
        },5);
    """
    check(post(site,fields,CORE+probe).status==409 and (site.work/'approval-grant-locked').read_text()=='yes'
          and not approvals(site) and before==storage(site),
          'The grant is locked through the decision and a failed insert leaves no approval or queued work')


def changes(site,data):
    fields=form(site,data)
    fixture['unsubscribe'](site,data['tokens'][0],'list')
    before=storage(site)
    check(post(site,fields).status==409 and not approvals(site) and before==storage(site)
          and APPROVE not in Document(page(site,data).body).forms,
          'An unsubscribe after review blocks approval even if another permission still qualifies the same reader')
    data['selection']=save(site,data['campaign'],data['lists'])
    fields=form(site,data)
    fixture['unsubscribe'](site,data['tokens'][1],'all')
    before=storage(site)
    check(post(site,fields).status==409 and before==storage(site),
          'A global withdrawal immediately before submission blocks approval')
    token=fixture['confirm'](site,data['fresh'])
    before=storage(site)
    check(post(site,fields).status==409 and before==storage(site) and not approvals(site),
          'A replacement at the original count cannot be substituted into the reviewed newsletter')
    data['selection']=save(site,data['campaign'],data['lists'])
    return token


def accept(site,data,token):
    fields=form(site,data)
    competing=form(site,data)
    before=storage(site)
    response=post(site,fields)
    after=storage(site)
    check(posted_to_review(response,data) and all(v not in unquote_plus(response.location) for v in private(data))
          and before[1:]==after[1:] and before[0][1:]==after[0][1:]
          and [k for k in after[0][0] if after[0][0][k]!=before[0][0].get(k)]==[
              next(k for k in after[0][0] if k.endswith(TABLE))],
          'Approval changes only the decision table, with no email attempt, cron event or queue entry')
    row,=approvals(site)
    payload=json.loads(row['payload'])
    check(row['campaign_id']==data['campaign'] and row['snapshot_id']==data['selection']
          and row['request_id']==fields['request_id'] and int(row['actor_id'])==1 and row['approved_at']
          and row['digest']==sha256(row['payload'].encode()).hexdigest()
          and payload['mode']=='newsletter-approval-v1' and payload['count']==1 and payload['revision']==2
          and payload['actor']==1 and payload['seal'] and all(payload[k]==fields[k] for k in
              ('campaign','subscriber_selection','request_id','digest')),
          'A single signed receipt binds the reviewed revision, selection, count and approver')
    check(all(v not in row['payload'] for v in [*private(data),*PROFILE.values(),token,fields['_wpnonce']]),
          'The approval stores no mailbox, newsletter content, subscriber identity, unsubscribe token or nonce')
    check(posted_to_review(post(site,fields),data) and approvals(site)==[row] and storage(site)==after,
          'Resubmitting the same approval returns the original receipt')
    if competing['request_id']!=fields['request_id']:
        check(post(site,competing).status==409 and approvals(site)==[row] and storage(site)==after,
              'A second open review cannot replace the existing approval')
    listing=site.request('admin',URL+'&campaign='+data['campaign'],early=CORE,
                         after=SERVICE+r'(new \YTNews\CampaignAdmin($c))->screen();')
    check(receipt(page(site,data).body,True) and receipt(listing.body,True) and storage(site)==after,
          'The same current approval reopens from the saved mailing and final review')
    check(run(site,args(data['campaign'],data['selection'])+r"""
        [$cid,$id]=$args;
        $rehearsal=new \YTNews\CampaignApprovals($wpdb,$c,$a);
        echo json_encode($a->find($cid,$id)===null && $rehearsal->candidate($cid,$id)===null
            && !$rehearsal->initialize($cid,$id) && $a->frozenPair($cid,$id)===null);
    """) and storage(site)==after,
          'Real approval cannot initialize the rehearsal workflow or release recipients to its queue')
    check(run(site,args(data['campaign'])+r"""
        $service=new \YTNews\NewsletterApprovals($wpdb,$c,$a);
        $table=$wpdb->prefix.'yt_news_newsletter_approvals';
        if (!is_array($service->history($args[0])) || $wpdb->query('START TRANSACTION')===false) {
            throw new RuntimeException('receipt check');
        }
        try {
            $raw=$wpdb->get_var($wpdb->prepare('SELECT payload FROM %i WHERE campaign_id=%s FOR UPDATE',$table,$args[0]));
            $receipt=json_decode($raw,true,8,JSON_THROW_ON_ERROR);
            $receipt['count']++;
            $modified=\YTNews\CampaignAudiencePlan::encode($receipt);
            $written=$wpdb->update($table,['payload'=>$modified,'digest'=>hash('sha256',$modified)],['campaign_id'=>$args[0]]);
            $refused=$written===1 && $service->history($args[0])===false;
        } finally { $wpdb->query('ROLLBACK'); }
        echo json_encode($refused && is_array($service->history($args[0])));
    """) and approvals(site)==[row],
          'Changing a receipt count and recalculating the checksum cannot recreate its keyed approval')
    fixture['unsubscribe'](site,token,'all')
    changed=storage(site)
    check(receipt(page(site,data).body,False) and approvals(site)==[row] and storage(site)==changed,
          'A withdrawal after approval invalidates current eligibility while preserving the original receipt')


def plugin(site,archive):
    smtp=run_path(str(Path(__file__).with_name('wp-mail-smtp-trial.py')))
    data=setup(site)
    site.now=None
    smtp['load'](site,Path(archive))
    early=smtp['FIXTURE']
    initialize(site,data,early)
    body=page(site,data,early).body
    fields=form(site,data,early)
    check(all(v in body for v in (smtp['FROM'],smtp['NAME'],PROFILE['reply'],PROFILE['contact']))
          and all(v not in body for v in ('offline-user','offline-password',*private(data))),
          'Final review shows the WP Mail SMTP forced sender and the saved reply and contact addresses privately')
    changed=early.replace("'WPMS_MAIL_FROM', 'garden@example.org'", "'WPMS_MAIL_FROM', 'changed@example.org'")
    assert changed!=early
    check(post(site,fields,changed).status==409 and approvals(site)==[] and not smtp['captures'](site),
          'Changing a forced From address after review invalidates approval without contacting SMTP')
    check(posted_to_review(post(site,fields,early),data) and len(approvals(site))==1 and not smtp['captures'](site),
          'Approving the exact WP Mail SMTP profile records a receipt without an SMTP handoff')

    def copies(context):
        return site.request('admin',early=context,after=AUDIENCE+args(data['campaign'],fields['digest'])+r"""
            $service=new \YTNews\NewsletterApprovals($wpdb,$c,$a);
            $copies=[];
            $out=$service->checkMessages($args[0],$args[1],static function ($mail) use (&$copies) {
                $copies[]=[$mail->sender,$mail->from,$mail->reply,
                    str_contains($mail->text,'Garden Club (editor@example.org)'),
                    str_contains($mail->html,'help@example.org')];
                return true;
            });
            echo json_encode([$out,$copies]);
        """).json
    check(copies(early)==[{'count':1,'permissions':2,'links':2},[[smtp['NAME'],smtp['FROM'],PROFILE['reply'],True,True]]]
          and not smtp['captures'](site),
          'A checked newsletter uses the forced WordPress sender while preserving the approved reply address and footer')
    check(copies(changed)==[None,[]] and not smtp['captures'](site),
          'Changing a forced From address after approval prevents individual preparation')

    def queue(context,action):
        return site.request('admin',early=context,after=AUDIENCE+args(data['campaign'],fields['digest'])+r"""
            $queue=(new \YTNews\NewsletterApprovals($wpdb,$c,$a))->queue();
            if ('ACTION'==='simulate') $args[]=$queue->status($args[0])['revision'];
            echo json_encode($queue->ACTION(...$args));
        """.replace('ACTION',action)).json
    check(queue(early,'initialize') and queue(early,'prepare') and queue(early,'check')
          and not smtp['captures'](site),
          'WP Mail SMTP can remain active throughout queue setup, preparation and consent checks')
    check(not queue(changed,'check') and not smtp['captures'](site),
          'A changed forced sender blocks a later queue check before any SMTP handoff')

    check(not queue(changed,'simulate') and queue(early,'simulate') and not smtp['captures'](site),
          'A simulated batch respects WP Mail SMTP sender overrides without starting a transport')


def overlap_fixture(site):
    bulk=fixture['BULK']
    for original,replacement in [
        ('if ($i!==1 && $i%5!==0) continue;', 'if ($i>1000) continue;'),
        ('foreach (($i===1?[$lists[0]]:$origins) as $list)', 'foreach ($lists as $list)'),
        ('echo json_encode([$cid,$lists,$identity(1)]);', 'echo json_encode([$cid,$lists,$identity(1000)]);'),
    ]:
        assert bulk.count(original)==1
        bulk=bulk.replace(original,replacement)
    _,lists,last=run(site,bulk)
    assert run(site,r"""
        $page=wp_insert_post(['post_type'=>'page','post_status'=>'publish','post_title'=>'Contact',
            'post_content'=>'Get help with subscriptions.']);
        update_option(\YTNews\VisitorContact::OPTION,$page,false);
        echo json_encode(\YTNews\VisitorContact::status()==='ready');
    """)
    return lists,last


def full_overlap(site):
    """The first ten 100-person batches each have 3,000 events, spanning several locking reads."""
    lists,last=overlap_fixture(site)
    campaigns=[]
    for _ in range(2):
        campaign,_draft=mailing(site)
        ident=save(site,campaign,lists,expected=1000)
        campaigns.append({'campaign':campaign,'selection':ident})
    first,second=campaigns
    counts=selection['compare'](site,first['campaign'],first['selection'])['saved']['counts']
    check(counts['unique']==1000 and counts['eligible_scopes']==10000 and counts['selected']==50000,
          'The approval fixture has 1,000 readers with 10 permissions each across 50,000 memberships')
    initialize(site,first)
    fields=form(site,first)
    pending=form(site,second)
    hooks=fixture['cron_hooks'](site)
    assert posted_to_review(post(site,fields),first)
    record,=approvals(site)
    check(json.loads(record['payload'])['count']==1000 and receipt(page(site,first).body,True)
          and fixture['cron_hooks'](site)==hooks,
          'Approval locks all 30,000 events in pages and records the full selection without scheduling')
    assert run(site,args(last)+r"""echo json_encode($s->suppress($args[0])===true);""")
    check(post(site,pending).status==409 and receipt(page(site,first).body,False)
          and approvals(site)==[record] and fixture['cron_hooks'](site)==hooks,
          'Suppressing the last reader invalidates the first receipt and blocks approval of the second mailing')


if __name__=='__main__':
    if not __debug__ or len(sys.argv) not in (2,3) or os.getenv('YT_NEWS_DISPOSABLE')!='yes':
        raise SystemExit('YT_NEWS_DISPOSABLE=yes python3 tests/editor/newsletter-approval.py CANDIDATE.zip [WPMS.zip | --full-overlap]')
    if sys.argv[2:]==['--full-overlap']:
        with OptInSite(plugin=sys.argv[1]) as site:
            full_overlap(site)
        sys.exit(0)
    with OptInSite(plugin=sys.argv[1]) as site:
        data=setup(site)
        test=review(site,data)
        guards(site,data,test)
        token=changes(site,data)
        accept(site,data,token)
    if len(sys.argv)==3:
        with OptInSite(plugin=sys.argv[1]) as site:
            plugin(site,sys.argv[2])
