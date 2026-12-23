"""Private subscriber review before saving a selection. Use the isolated WordPress harness with local mail recorders."""
import json
import os
from pathlib import Path
from runpy import run_path
import sys
from urllib.parse import unquote, urlencode
from uuid import uuid4

from approval import cron_hooks
from audience import AUDIENCE, Document, SERVICE, URL, VERSION, rows, run, screen, submit
from opt_in_site import OptInSite, request_link, seed, setup as setup_consent, trial
from rehearsal import args
from roundtrip import check, replace_existing

withdrawal = run_path(str(Path(__file__).with_name('withdrawal.py')))
opt = withdrawal['opt']


def add(site, list_id, email):
    ident = run(site, args(list_id,email)+r"""
        if ($s->create($args[1],$id)!==true || $s->membership($id,$args[0],false)!==true) {
            throw new RuntimeException('fixture membership');
        }
        echo json_encode($id);
    """)
    return {'list':list_id, 'email':email, 'id':ident}


def confirm(site, data):
    proof,leave = withdrawal['get_links'](site,data)
    result = opt['visitor'](site,proof,opt['preview'](site,data,proof))
    assert any(el.get('role')=='status' for _,el in result.tags)
    return leave


def unsubscribe(site, token, scope):
    fields = withdrawal['review_link'](site,token)
    assert withdrawal['succeeded'](withdrawal['page'](site,fields | {'scope':scope}))


def setup(site):
    """Two genuine confirmations for one reserved mailbox alongside a separate rehearsal member."""
    first = setup_consent(site)
    second = seed(site,first['email'],locale='nl_NL',ident=first['id'])
    lists = [first['list'],second['list']]
    test = add(site,lists[0],'test@example.invalid')
    campaign = run(site,args(test['id'],lists[0])+r"""
        if ($c->initialize()!==true || $a->initialize()!==true) throw new RuntimeException('mailing setup');
        [$id,$list]=$args;
        $req=$local->action('request',$id,$list,1,true);
        if (is_wp_error($req)) throw new RuntimeException('fixture request');
        $res=$local->action('confirm',$id,$list,1,true,$req['token'],$req['intent']);
        if (is_wp_error($res) || $res['state']!=='fixture_granted') throw new RuntimeException('fixture grant');
        $draft=\YTNews\NewsletterDrafts::create('Garden edition',\YTNews\NewsletterLayout::sample('5.0.59'),'5.0.59');
        if (is_wp_error($draft)) throw new RuntimeException('draft');
        $artifact=$c->review($draft['id'])['artifact'];
        $cid=wp_generate_uuid4();
        if ($c->prepare($cid,$artifact->draft,$artifact->revision,$artifact->digest,'wordpress')!==true) {
            throw new RuntimeException('mailing');
        }
        echo json_encode($cid);
    """)
    tokens = [confirm(site,first),confirm(site,second)]
    pending = first | add(site,lists[0],'pending@example.org')
    request_link(site,pending)
    fresh = second | add(site,lists[1],'new@example.org')
    return dict(campaign=campaign,lists=lists,first=first,second=second,test=test,tokens=tokens,pending=pending,fresh=fresh)


def query(lists):
    return '&'+urlencode({'subscriber_review':'1','lists[]':lists},doseq=True)


def service(site, campaign, lists, which='all', page=1, early=''):
    payload = args(campaign,lists,which,page)+r"""
        $result=$a->subscribers(...$args);
        echo json_encode(is_wp_error($result)?$result->get_error_code():$result,JSON_THROW_ON_ERROR);
    """
    return site.request('admin',after=AUDIENCE+payload,early=early).json


def by_email(result):
    entries = {row['email']:row for row in result['rows']}
    assert len(entries)==len(result['rows'])
    return entries


def reason(result, data):
    return by_email(result)[data['email']]['reasons'][str(data['list'])]


def storage(site):
    """Compare the private tables and scheduled hooks without copying addresses or proof values into output."""
    state = run(site,r"""
        $tables=$wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s',$wpdb->esc_like($wpdb->prefix.'yt_news_').'%'));
        if (!$tables || $wpdb->last_error!=='') throw new RuntimeException('fixture tables');
        $checks=[];
        foreach ($tables as $table) {
            $records=$wpdb->get_results($wpdb->prepare('SELECT * FROM %i',$table),ARRAY_A);
            if (!is_array($records) || $wpdb->last_error!=='') throw new RuntimeException('fixture read');
            $entries=array_map('serialize',$records);
            sort($entries,SORT_STRING);
            $checks[$table]=hash('sha256',serialize($entries));
        }
        ksort($checks);
        if (!get_option(\YTNews\Foundation::STATE)['dispatch_inhibited']) throw new RuntimeException('dispatch');
        echo json_encode([$checks,get_option('yt_news_test_receipts_v1',[])]);
    """)
    return state,cron_hooks(site),(site.work/'trial.json').read_bytes()


def review_checks(site, data):
    campaign,lists = data['campaign'],data['lists']
    first,second,pending,fresh = (data[key] for key in ('first','second','pending','fresh'))
    checks = storage(site)
    result = service(site,campaign,lists)
    check(result['counts'].items() >= dict(unique=1,selected=4,duplicates=1,excluded=2).items()
          and not result['over_limit'] and result['page']==result['pages']==1,
          'Four real memberships yield one eligible person, one overlap and two excluded people')
    check(reason(result,first)==reason(result,second)=='confirmed'
          and reason(result,pending)=='pending' and reason(result,fresh)=='unconfirmed',
          'The review distinguishes two current grants, an unanswered request and an address added without consent')
    chosen = service(site,campaign,lists,'eligible')
    other = service(site,campaign,lists,'excluded')
    check(set(by_email(chosen))=={first['email']} and set(by_email(other))=={pending['email'],fresh['email']}
          and chosen['counts']==other['counts']==result['counts']
          and all(row['eligible']==(row['email']==first['email']) for row in result['rows']),
          'Eligible and excluded filters partition the same people while preserving the original totals')
    one = service(site,campaign,[lists[1]])
    check(set(by_email(one))=={second['email'],fresh['email']} and one['counts']['duplicates']==0
          and all(set(row['reasons'])=={str(lists[1])} for row in one['rows']),
          'Reviewing a single list reveals no membership on an unselected list')

    response = screen(site,campaign,query(lists))
    doc = Document(response.body)
    addresses = set(by_email(result))
    save = doc.forms.get('yt-news-save-subscribers', {})
    urls = [unquote(tag.get(key,'')) for _,tag in doc.tags for key in ('href','action','src')]
    check(response.status==200 and any(t.get('id')=='yt-news-subscriber-review' for _,t in doc.tags)
          and sorted(t['data-eligible'] for _,t in doc.tags if 'data-eligible' in t)==['no','no','yes']
          and all(email in ''.join(doc.text) for email in addresses)
          and len(doc.all('form'))==1 and doc.all('form')[0].get('method','').lower()=='post'
          and save.get('action')=='yt_news_save_subscribers' and save.get('campaign')==campaign
          and save.get('selection')==','.join(map(str,sorted(lists)))
          and all(save.get(key) for key in ('request_id','digest','_wpnonce'))
          and all(email not in json.dumps(save) for email in addresses),
          'The private review offers only a signed save for these lists, without addresses in the form or an approval action')
    check(data['test']['email'] not in response.body and data['test']['email'] not in json.dumps(result)
          and all(token not in response.body and token not in json.dumps(result) for token in data['tokens'])
          and all(email not in ''.join(urls) and email not in str(response.headers) for email in addresses),
          'Test addresses and withdrawal credentials stay private and navigation contains no subscriber emails')
    for cap in ('yt_news_prepare_campaigns','yt_news_manage_audience','yt_news_review_consent'):
        deny = trial['DENY'].replace('CAP',cap)
        reply = site.request('admin',URL+'&campaign='+campaign+query(lists),early=deny,
                             after=SERVICE+r'(new \YTNews\CampaignAdmin($c))->screen();')
        check(isinstance(service(site,campaign,lists,early=deny),str)
              and all(email not in reply.body for email in addresses)
              and 'data-eligible=' not in reply.body, 'Revoking '+cap+' prevents direct and screen access')
    anonymous = screen(site,campaign,query(lists),uid=0)
    check(anonymous.status==403 and all(email not in anonymous.body for email in addresses),
          'An anonymous request reveals no private selection')

    check(isinstance(service(site,campaign,lists,early=trial['HOLD']),str),
          'A restore hold prevents review of a potentially stale subscriber database')
    for conflicting in ('audience_review','approval_review','snapshot','draft'):
        mixed = screen(site,campaign,query(lists)+'&'+conflicting+'=1')
        assert mixed.status==403 and all(email not in mixed.body for email in addresses)
    check(isinstance(service(site,campaign,lists,page=0),str) and isinstance(service(site,campaign,lists,page=201),str),
          'Rehearsal parameters cannot be mixed into private reviews and out-of-range pages are refused')

    invalid = [[],[lists[0],lists[0]],[0],['01'],[9999999],list(range(1,12))]
    refused = run(site,args(campaign,invalid)+r"""
        $out=[];
        foreach ($args[1] as $set) $out[]=is_wp_error($a->subscribers($args[0],$set));
        echo json_encode($out);
    """)
    check(all(refused) and isinstance(service(site,str(uuid4()),lists),str)
          and isinstance(service(site,campaign,lists,'unknown'),str),
          'Invalid or missing lists, duplicate IDs, excess lists, unknown mailings and unknown filters fail closed')
    for bad in (query([]),query([lists[0]]*2),query(['01']),query([9999999]),
                '&subscriber_review=1&lists='+str(lists[0]),'&subscriber_review=1&lists[0][]='+str(lists[0])):
        body = screen(site,campaign,bad).body
        assert 'data-eligible=' not in body and all(email not in body for email in addresses)
    check(storage(site)==checks and rows(site)==[],
          'Reviews and refused requests leave plugin records, snapshots, scheduled work and local mail unchanged')

    # A rehearsal still sees only its own verified test address, even on these exact lists.
    synthetic = run(site,args(campaign,lists)+r"""echo json_encode($a->review(...$args));""")
    legacy = screen(site,campaign,query(lists).replace('subscriber_review','audience_review'))
    capture = Document(legacy.body).forms['yt-news-capture-audience']
    check(synthetic['counts']['unique']==synthetic['counts']['selected']==1 and capture['digest']==synthetic['digest']
          and all(email not in legacy.body for email in addresses) and submit(site,capture).status==303,
          'The separate rehearsal review remains aggregate-only and saves just the test recipient')
    snapshot, = rows(site)
    saved = json.loads(snapshot['payload'])
    check(saved['mode']=='fixture-only' and [r['id'] for r in saved['recipients']]==[data['test']['id']]
          and all(e not in snapshot['payload'] for e in addresses | {first['id'],pending['id'],fresh['id']}),
          'No real address or subscriber identity enters the saved rehearsal snapshot')
    return synthetic,snapshot


def changes(site,data,original):
    campaign,lists = data['campaign'],data['lists']
    first,second,pending,fresh = (data[key] for key in ('first','second','pending','fresh'))
    site.now += 48*3600
    elapsed = service(site,campaign,lists)
    check(reason(elapsed,pending)=='expired' and reason(elapsed,first)=='confirmed' and elapsed['counts']['unique']==1,
          'At 48 hours the pending proof expires while confirmed subscriptions remain valid')
    unsubscribe(site,data['tokens'][0],'list')
    remaining = service(site,campaign,lists)
    check(reason(remaining,first)=='withdrawn' and reason(remaining,second)=='confirmed'
          and remaining['counts']['unique']==1 and remaining['counts']['duplicates']==0
          and not by_email(service(site,campaign,[lists[0]],'eligible')),
          'Leaving one list removes only that origin and the other confirmed list still qualifies')
    unsubscribe(site,data['tokens'][1],'all')
    stopped = service(site,campaign,lists)
    check(stopped['counts']['unique']==0 and stopped['counts']['excluded']==3
          and reason(stopped,first)==reason(stopped,second)=='withdrawn_all',
          'Site-wide withdrawal overrides every earlier grant in the next review')
    confirm(site,fresh)
    check(reason(service(site,campaign,lists),fresh)=='confirmed',
          'A later valid confirmation appears in a new review')
    saved,raw = original
    check(run(site,args(campaign,lists)+r'echo json_encode($a->review(...$args));')==saved and rows(site)==[raw],
          'Changing real subscriptions leaves the saved rehearsal and its current review digest untouched')

    assert run(site,args(lists[1])+r"""
        $list=$f->list_detail($args[0]);
        echo json_encode($f->edit_list($args[0],'Renamed newsletter','Fixture',$f->list_revision($list),true)===true);
    """)
    renamed = service(site,campaign,lists)
    check(reason(renamed,fresh)=='confirmed' and renamed['lists'][str(lists[1])]=='Renamed newsletter'
          and reason(renamed,second)=='withdrawn_all',
          'Renaming a list preserves a new grant and never reverses an earlier withdrawal')
    assert run(site,args(fresh['id'],pending['id'],lists[0])+r"""
        echo json_encode($s->suppress($args[0])===true && $s->membership($args[1],$args[2],true)===true);
    """)
    blocked = service(site,campaign,lists)
    check(reason(blocked,fresh)=='blocked' and reason(blocked,pending)=='removed' and blocked['counts']['unique']==0,
          'A suppressed address and a removed association have separate explanations')
    current = run(site,args(campaign,lists)+r'echo json_encode($a->review(...$args));')
    check(current['digest']!=saved['digest'] and current['counts']==saved['counts'] and rows(site)==[raw],
          'A shared list rename requires a new rehearsal review without changing the saved copy')

    revised = first | add(site,lists[0],'revised@example.org')
    confirm(site,revised)
    assert run(site,args(lists[0])+r"""
        echo json_encode($p->publish($args[0],1,'The newsletter now covers other topics.','The Garden Club','en')===true);
    """)
    changed = service(site,campaign,lists)
    check(reason(changed,revised)=='changed' and changed['counts']['unique']==0,
          'Consent given under an older notice cannot qualify for a new purpose')
    assert run(site,args(lists[0])+r"""echo json_encode($f->archive_list($args[0])===true);""")
    check(isinstance(service(site,campaign,lists),str)
          and 'data-eligible=' not in screen(site,campaign,query(lists)).body,
          'An archived list invalidates the combination instead of silently narrowing it')


# Exercise the exact limits without requesting thousands of emails. The independent small fixture
# above verifies real setup, approval, handoff, confirmation and withdrawal through their HTTP routes.
BULK = r"""
    if (getenv('YT_NEWS_DISPOSABLE')!=='yes' || DB_NAME!=='yt_news' || DB_HOST!=='127.0.0.1:35078'
        || !preg_match('/^ytcore_[a-f0-9]{12}_$/D',$wpdb->prefix)) throw new RuntimeException('fixture only');
    foreach ([$f,$s,$p,$local,$c] as $obj) {
        if ($obj->initialize()!==true) throw new RuntimeException('fixture storage');
    }
    if ($local->initialize_budget()!==true || $a->initialize()!==true) throw new RuntimeException('fixture review');
    $prefix=$wpdb->prefix.'yt_news_';
    $lists=[];
    $proofs=[];
    $opt=new \YTNews\OptIn($wpdb);
    $signature=new ReflectionMethod($opt,'signature');
    for ($i=1;$i<=10;$i++) {
        $key=wp_generate_uuid4();
        $title='Garden issue '.$i;
        $notice='I would like to receive issue '.$i.'.';
        $controller='Garden Club';
        $locale='en';
        if ($f->create_list($title,'Fixture',$key)!==true) throw new RuntimeException('list');
        $list=(int)$wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE request_key=%s',$prefix.'lists',$key));
        if ($p->publish($list,0,$notice,$controller,$locale)!==true) throw new RuntimeException('notice');
        $lists[]=$list;
        $view=compact('title','controller','notice','locale','list')+['version'=>1];
        $proofs[$list]=$signature->invoke($opt,['notice',$view]);
    }
    $now=gmdate('Y-m-d H:i:s');
    $later=gmdate('Y-m-d H:i:s',time()+\YTNews\LocalConsent::TTL);
    $identity=static fn(int $i):string=>sprintf('20000000-0000-4000-8000-%012x',$i);
    for ($start=1;$start<=5000;$start+=250) {
        $people=[];
        for ($i=$start;$i<$start+250;$i++) {
            $mail=sprintf('person-%04d@example.org',$i);
            $hash=hash('sha256',$mail);
            $people[]=$wpdb->prepare('(%s,%s,%s,%s,%s,%s,%s)',$identity($i),$mail,$hash,$hash,'unverified',$now,$now);
        }
        if ($wpdb->query("INSERT INTO {$prefix}subscribers
            (id,email,canonical_key,folded_key,status,created_at,updated_at) VALUES ".implode(',',$people))!==250) {
            throw new RuntimeException('bulk subscribers');
        }
    }
    $members=$wpdb->query("INSERT INTO {$prefix}memberships (subscriber_id,list_id,status,created_at,updated_at)
        SELECT s.id,l.id,'pending',s.created_at,s.updated_at FROM {$prefix}subscribers s CROSS JOIN {$prefix}lists l");
    if ($members!==50000) throw new RuntimeException('bulk memberships');
    $insert=static function(array $events)use($wpdb,$prefix):void{
        $n=$wpdb->query("INSERT INTO {$prefix}local_consent
            (id,subscriber_id,list_id,version,kind,state,source,generation,ref_id,actor_id,digest,created_at,expires_at)
            VALUES ".implode(',',$events));
        if ($n!==count($events)) throw new RuntimeException('bulk consent');
    };
    $events=[];
    $next=1;
    // Every fifth person has two qualifying origins. One extra recipient has only one.
    for ($i=1;$i<=5000;$i++) {
        if ($i!==1 && $i%5!==0) continue;
        $id=$identity($i);
        $origins=($allLists??false) ? $lists : [$lists[0],$lists[9]];
        foreach (($i===1?[$lists[0]]:$origins) as $list) {
            $ref=$next;
            $events[]=$wpdb->prepare("(%d,%s,%d,1,'intent','consumed','double_opt_in',0,0,1,'',%s,%s)",
                $next++,$id,$list,$now,$later);
            $events[]=$wpdb->prepare("(%d,%s,%d,1,'dispatch','accepted','double_opt_in',0,%d,1,%s,%s,NULL)",
                $next++,$id,$list,$ref,hash('sha256',$id.'|'.$list),$now);
            $events[]=$wpdb->prepare("(%d,%s,%d,1,'grant','recorded','double_opt_in',0,%d,0,%s,%s,NULL)",
                $next++,$id,$list,$ref,$proofs[$list],$now);
            if (count($events)>=300) { $insert($events); $events=[]; }
        }
    }
    if ($events) $insert($events);
    $draft=\YTNews\NewsletterDrafts::create('At capacity',\YTNews\NewsletterLayout::sample('5.0.59'),'5.0.59');
    $artifact=$c->review($draft['id'])['artifact'];
    $cid=wp_generate_uuid4();
    if ($c->prepare($cid,$artifact->draft,$artifact->revision,$artifact->digest,'wordpress')!==true) {
        throw new RuntimeException('mailing');
    }
    echo json_encode([$cid,$lists,$identity(1)]);
"""


def capacity(site):
    campaign,lists,extra = run(site,BULK)
    result,metrics = run(site,args(campaign,lists)+r"""
        $q=$wpdb->num_queries; $start=hrtime(true);
        $review=$a->subscribers($args[0],$args[1],'eligible',41);
        $metrics=[round((hrtime(true)-$start)/1e6),$wpdb->num_queries-$q,memory_get_peak_usage(true)];
        echo json_encode([$review,$metrics]);
    """)
    print('50,000 memberships [ms, queries, peak PHP bytes]',metrics,flush=True)
    check(result['counts'].items() >= dict(unique=1001,duplicates=1000,selected=50000,excluded=3999).items()
          and result['over_limit'] and result['page']==result['pages']==41 and len(result['rows'])==1,
          'A ten-list selection flags all 1,001 distinct recipients without dropping the excess address')
    warning = screen(site,campaign,query(lists)+'&recipient_filter=eligible&recipient_page=41')
    doc = Document(warning.body)
    check('More than 1,000 subscribers qualify' in ''.join(doc.text)
          and 'Page 41 of 41' in ''.join(doc.text) and 'person-5000@example.org' in ''.join(doc.text)
          and sum(t.get('data-eligible')=='yes' for _,t in doc.tags)==1 and not doc.all('form'),
          'The private page explains the limit and still shows the last person')
    assert run(site,args(extra)+r'echo json_encode($s->suppress($args[0])===true);')
    last = service(site,campaign,lists,'eligible',40)
    check(last['counts'].items() >= dict(unique=1000,duplicates=1000,selected=50000,excluded=4000).items()
          and not last['over_limit'] and last['page']==last['pages']==40 and len(last['rows'])==25,
          'Exactly 1,000 recipients fit after suppression and duplicate origins cost no additional slot')
    check(all(len(row['reasons'])==10 and list(row['reasons'].values()).count('confirmed')==2
              for row in last['rows']) and rows(site)==[],
          'The final page explains all ten origins per person without persisting an audience')

    # Damage two pieces of test evidence after the capacity checks. Neither can grant permission.
    assert run(site,args(lists[0])+r"""
        $table=$wpdb->prefix.'yt_news_local_consent';
        $one=$wpdb->update($table,['digest'=>str_repeat('0',64)],
            ['subscriber_id'=>sprintf('20000000-0000-4000-8000-%012x',5),'list_id'=>$args[0],'kind'=>'grant']);
        $two=$wpdb->update($table,['ref_id'=>1],
            ['subscriber_id'=>sprintf('20000000-0000-4000-8000-%012x',10),'list_id'=>$args[0],'kind'=>'dispatch']);
        echo json_encode($one===1 && $two===1 && $s->initialize_markers()===true);
    """)
    damaged = service(site,campaign,[lists[0]])
    check(damaged['counts']['unique']==998 and all(
          by_email(damaged)[email]['reasons'][str(lists[0])]=='invalid'
          for email in ('person-0005@example.org','person-0010@example.org')),
          'An inconsistent notice digest or an unrelated confirmation record cannot authorize a recipient')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) not in (2,3) or os.getenv('YT_NEWS_DISPOSABLE')!='yes':
        raise SystemExit('YT_NEWS_DISPOSABLE=yes python3 tests/editor/recipient-review.py CANDIDATE.zip [ALPHA93.zip]')
    with OptInSite(plugin=sys.argv[-1]) as site:
        data = setup(site)
        if len(sys.argv)==3:
            assert site.request(after=VERSION).body=='0.1.0-alpha.93'
            before = storage(site)
            replace_existing(site,sys.argv[1])
            check(site.request(after=VERSION).body=='0.1.0-alpha.117' and before==storage(site),
                  'Upgrading Alpha 93 preserves the saved newsletter and existing subscriptions without mail')
        changes(site,data,review_checks(site,data))
    with OptInSite(plugin=sys.argv[1]) as site:
        capacity(site)
