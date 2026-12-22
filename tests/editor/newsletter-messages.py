"""Private in-memory newsletter preparation on disposable WordPress. Never print messages or links."""
import json
import os
from pathlib import Path
import re
from runpy import run_path
import sys
from urllib.parse import unquote_plus
from uuid import uuid4

from audience import AUDIENCE, Document, VERSION, run
from opt_in_site import OptInSite, UNSUBSCRIBE, seed, trial
from rehearsal import args
from roundtrip import check, param, replace_existing

approval = run_path(str(Path(__file__).with_name('newsletter-approval.py')))
fixture = approval['fixture']
withdrawal = fixture['withdrawal']
CORE = approval['CORE']
FORM = 'yt-news-check-messages'
SERVICE = r"""$service=new \YTNews\NewsletterApprovals($wpdb,$c,$a);"""
LINK = re.compile(re.escape(UNSUBSCRIBE) + r'#([A-Za-z0-9_-]{80,256})')


def option_proof(site, *, exclude_budget=False):
    """A successful attempt may change the one shared allowance. All other options stay covered."""
    return run(site, args(exclude_budget) + r"""
        $options=$wpdb->get_results("SELECT option_name,option_value FROM {$wpdb->options}
            WHERE option_name LIKE '%yt_news%'".
            ($args[0] ? " AND option_name <> 'yt_news_delivery_budget_v1'" : "")." ORDER BY option_name",ARRAY_N);
        if (!is_array($options) || $wpdb->last_error!=='') throw new RuntimeException('fixture options');
        echo json_encode(hash('sha256',serialize($options)));
    """)


def state(site):
    """Cover both the plugin tables and WordPress options including temporary records."""
    return approval['storage'](site),option_proof(site)


def approve(site,data):
    result=approval['post'](site,approval['form'](site,data))
    assert approval['posted_to_review'](result,data)
    row,=approval['approvals'](site)
    return json.loads(row['payload'])['digest']


def collect(site,campaign,digest,early=''):
    # Only this in-process inspection of fictitious subscribers extracts the two alternatives.
    # An admin response must never include any of these values.
    reply=site.request('admin',early=CORE+early,after=AUDIENCE+SERVICE+args(campaign,digest)+r"""
        $messages=[];
        $inspect=static function(\YTNews\NewsletterMessage $m) use (&$messages): bool {
            $diagnostic=print_r($m,true).json_encode($m,JSON_THROW_ON_ERROR);
            $protected=!str_contains($diagnostic,$m->to) && !str_contains($diagnostic,'yt_news_unsubscribe');
            try { serialize($m); $protected=false; } catch (\LogicException $ok) {}
            $messages[]=['to'=>$m->to,'sender'=>$m->sender,'from'=>$m->from,'reply'=>$m->reply,
                'subject'=>$m->subject,'html'=>$m->html,'text'=>$m->text,'protected'=>$protected];
            return true;
        };
        $counts=$service->checkMessages($args[0],$args[1],$inspect);
        echo json_encode([$counts,$messages],JSON_THROW_ON_ERROR);
    """)
    assert reply.status==200 and not reply.stderr and not reply.location
    return reply.json


def guards(site,data,form):
    before=state(site)
    campaign,digest=data['campaign'],form['digest']
    for key,value in [('_wpnonce',''),('digest','0'*64),('campaign',str(uuid4()))]:
        assert approval['post'](site,form | {key:value}).status==403
    check(collect(site,campaign,'0'*64)==[None,[]]
          and collect(site,data['placeholder'],digest)==[None,[]],
          'A different mailing, digest or invalid signed request cannot prepare messages')
    for cap in approval['CAPS']:
        denied=trial['DENY'].replace('CAP',cap)
        assert approval['post'](site,form,CORE+denied).status==403
        assert collect(site,campaign,digest,denied)==[None,[]]
    check(state(site)==before,'Preparation requires all four newsletter permissions, including on direct calls')
    check(collect(site,campaign,digest,trial['HOLD'])==[None,[]]
          and collect(site,campaign,digest,trial['HOOKS'][0])==[None,[]] and state(site)==before,
          'A restore hold or changed WordPress mail setup stops preparation before any recipient is exposed')
    foreign=r"""
        add_filter('admin_url',static fn($url)=>str_contains($url,'action=yt_news_unsubscribe')
            ? 'https://other.example.org/wp-admin/admin-post.php?action=yt_news_unsubscribe' : $url);
    """
    check(collect(site,campaign,digest,foreign)==[None,[]] and state(site)==before,
          'A substituted unsubscribe endpoint outside this site stops preparation')


def boundaries(site,data):
    """The renderer must reject mismatched list links even if the withdrawal token itself is valid."""
    first,second,other=(data[k] for k in ('first','second','fresh'))
    arguments=args(data['campaign'],data['selection'],first['id'],first['email'],other['id'],
                   first['list'],second['list'],first['title'],second['title'])
    result=site.request('admin',early=CORE,after=AUDIENCE+SERVICE+arguments+r"""
        [$campaign,$selection,$id,$to,$other,$aId,$bId,$aTitle,$bTitle]=$args;
        $view=$service->review($campaign,$selection);
        $mail=$view['parent']['artifact'];
        $route=$view['route'];
        $issuer=(new \YTNews\Withdrawal($wpdb))->newsletterLinks();
        $titles=[$aId=>$aTitle,$bId=>$bTitle];
        $links=$issuer($id,$titles);
        $prepare=static fn($list,$who,$email,$artifact,$sender,$scopes=null)=>
            \YTNews\NewsletterMessage::prepare($artifact,$email,$sender,$list,$who,$issuer,$scopes??$titles);
        $swapped=['list'=>$links['all'],'all'=>$links['list']];
        $redirected=$links;
        $redirected['list']='https://external.example.org/#'.explode('#',$links['list'])[1];
        $badTitle=$titles;
        $badTitle[$aId]='Garden <b>News</b>';
        $unsafe=$prepare($links,$id,$to,$mail,$route,$badTitle);
        $altered=static fn($html,$text)=>new \YTNews\EmailArtifact($mail->draft,$mail->revision,$mail->theme,
            $mail->profile,$mail->images,$html,$text,$mail->warnings);
        $oversized=str_replace('Water the roots before',str_repeat('x',102401),$mail->html);
        echo json_encode([
            $prepare($links,$id,$to,$mail,$route)!==null,
            $prepare($links,$other,$to,$mail,$route)===null && $prepare($swapped,$id,$to,$mail,$route)===null
                && $prepare($redirected,$id,$to,$mail,$route)===null
                && $prepare(['list'=>$links['list']],$id,$to,$mail,$route)===null
                && $prepare(['all'=>$links['all']],$id,$to,$mail,$route)===null
                && $prepare($links,$id,$to,$mail,$route,[$aId=>$aTitle])===null,
            $prepare($links,$id,'practice@example.invalid',$mail,$route)===null
                && $prepare($links,$id,$to.",other@example.org",$mail,$route)===null
                && $prepare($links,$id,$to,$mail,array_replace($route,['from'=>"sender@example.org\r\n"]))===null
                && $unsafe===null,
            $prepare($links,$id,$to,$altered($mail->html.'x',$mail->text),$route)===null
                && $prepare($links,$id,$to,$altered($mail->html,$mail->text.'x'),$route)===null
                && $oversized!==$mail->html && $prepare($links,$id,$to,$altered($oversized,$mail->text),$route)===null,
        ]);
    """).json
    good,identities,addresses,content=result
    check(good and identities,'A missing, swapped, cross-recipient or off-site link is refused before rendering')
    check(good and addresses,'Test inboxes, multiple recipients, malformed senders and list markup cannot enter a prepared email')
    check(good and content,'A damaged HTML or text footer and an oversized personalized message cannot pass')


def links(message,data,origins):
    profile=data['profile']
    html,text=message['html'],message['text']
    doc=Document(html)
    hrefs=[a['href'] for a in doc.all('a') if 'href' in a]
    assert all(message[k]==profile[k] for k in ('sender','from','reply','subject'))
    assert 'https://example.org/' in hrefs and 'https://example.org/' in text
    assert len(html.encode())<=102400 and len(text.encode())<=524288
    for body in (html,text):
        assert not any(v in body for v in [*approval['private'](data),'#yt-news-unsubscribe-',
                       'Preview only.', 'Unsubscribe links are inactive.', 'Alleen een voorbeeld.', '[YT News test]'])
    for body in (''.join(doc.text),text):
        assert all(profile[k] in body for k in ('sender','from','contact')) and 'Water the roots before' in body
    addresses=[a for a in hrefs if UNSUBSCRIBE in a]
    assert len(addresses)==2 and len(set(addresses))==2 and all(LINK.fullmatch(a) for a in addresses)
    tokens=LINK.findall(text)
    assert tokens==[LINK.fullmatch(a)[1] for a in addresses]
    labels=(['Afmelden voor deze lijst' if len(origins)==1 else 'Afmelden voor deze lijsten',
             'Afmelden voor alle lijsten'] if profile.get('lang')=='nl' else
            ['Unsubscribe from this list' if len(origins)==1 else 'Unsubscribe from these lists',
             'Unsubscribe from all lists'])
    lines=text.splitlines()
    for url,label in zip(addresses,labels):
        index=lines.index(url)
        assert index>0 and lines[index-1]==label and label in doc.text
    return dict(zip(('list','all'),tokens))


def choices(site,token,scope,titles=(),excluded=()):
    doc=withdrawal['page'](site,{'step':'preview','token':token})
    text=''.join(doc.text)
    assert all(title in text for title in titles) and all(title not in text for title in excluded)
    assert token not in text
    assert [el.get('value') for el in doc.all('button') if el.get('name')=='scope']==[scope]
    form=doc.forms['withdrawal']
    assert form['token']==token and form['review'] and form['step']=='withdraw'
    return form


def exercise(site):
    data=approval['setup'](site)
    data['tokens'].append(fixture['confirm'](site,data['fresh']))
    # A third confirmed membership is deliberately outside this newsletter.
    outside=seed(site,data['first']['email'],ident=data['first']['id']) | {'title':'Book reviews'}
    assert run(site,args(outside['list'],outside['title'])+r'''
        $row=$f->list_detail($args[0]);
        echo json_encode($f->edit_list($args[0],$args[1],'Fixture',$f->list_revision($row),true)===true);
    ''')
    data['tokens'].append(fixture['confirm'](site,outside))
    campaign=data['campaign']
    data['selection']=approval['save'](site,campaign,data['lists'],expected=2)
    approval['initialize'](site,data)
    check(FORM not in Document(approval['page'](site,data).body).forms
          and collect(site,campaign,approval['form'](site,data)['digest'])==[None,[]],
          'A saved selection and review digest alone cannot release a newsletter for preparation')
    digest=approve(site,data)
    form=Document(approval['page'](site,data).body).forms[FORM]
    assert form['campaign']==campaign and form['digest']==digest and form['_wpnonce']
    guards(site,data,form)
    before=state(site)
    boundaries(site,data)
    counts,messages=collect(site,campaign,digest)
    first,second,fresh=(data[k] for k in ('first','second','fresh'))
    by_address={m['to']:m for m in messages}
    check(counts=={'count':2,'permissions':3,'links':4} and len(messages)==2 and set(by_address)=={first['email'],fresh['email']},
          'Two readers with three permissions get one message each, excluding pending and rehearsal recipients')
    check(all(m['protected'] for m in messages),'Debug and JSON output hide message details and PHP serialization is blocked')
    both=links(by_address[first['email']],data,[first,second])
    one=links(by_address[fresh['email']],data,[fresh])
    tokens=[*both.values(),*one.values()]
    check(len(set(tokens))==4 and all(outside['title'] not in m['html']+m['text'] for m in messages),
          'HTML and plain text preserve the article, From line and footer, with two matching, scoped links per reader')
    response=approval['post'](site,form)
    assert response.status==303 and param(response.location,'campaign')==campaign and param(response.location,'message_check')
    ticket=param(response.location,'message_check')
    def reopen(value):
        return approval['page'](site,data,final=False,extra={'message_check':value})
    screen=reopen(ticket)
    public=unquote_plus(json.dumps(form)+str(response.headers)+response.body+screen.body+str(screen.headers))
    check(screen.status==200 and approval['receipt'](screen.body,True)
          and all(v not in public for v in [*approval['private'](data),*tokens,UNSUBSCRIBE]),
          'The signed admin check returns to the current receipt without recipient details or private links')
    def status(page):
        return [t for _,t in Document(page.body).tags if t.get('id')=='yt-news-message-result']
    visible,=status(screen)
    assert visible['data-count']=='2' and visible['data-permissions']=='3' and visible['data-links']=='4'
    tampered=reopen(ticket[:-1]+('A' if ticket[-1]!='A' else 'B'))
    site.now+=601
    try:
        expired=reopen(ticket)
    finally:
        site.now-=601
    check(all(approval['receipt'](p.body,True) and not status(p) for p in (tampered,expired)),
          'A tampered or expired check result disappears after ten minutes without changing the approval')
    check(state(site)==before,'Checking messages changes no records, plugin options, schedule or local mail recorder')

    leave=choices(site,both['list'],'list',[first['title'],second['title']],[outside['title']])
    all_lists=choices(site,both['all'],'all')
    other=choices(site,one['list'],'list',[fresh['title']],[first['title'],outside['title']])
    choices(site,one['all'],'all')
    for invalid in [leave | {'scope':'all'},all_lists | {'scope':'list'},
                    other | {'scope':'list','review':leave['review']},
                    leave | {'scope':'list','review':all_lists['review']}]:
        assert not withdrawal['succeeded'](withdrawal['page'](site,invalid))
    check(state(site)==before,
          'Each link only previews its own action and rejects scope changes and cross-reader confirmation fields')
    interrupt=r"""
        add_filter('query',static function($sql) {
            static $seen=0;
            if (str_starts_with($sql,'INSERT INTO ') && str_contains($sql,"'withdraw','recorded'") && ++$seen===2) {
                return 'SELECT 1 WHERE 0=1';
            }
            return $sql;
        });
    """
    interrupted=withdrawal['page'](site,leave | {'scope':'list'},early=interrupt)
    check(not withdrawal['succeeded'](interrupted) and state(site)==before,
          'An interrupted second list withdrawal rolls back both lists and all evidence')
    snapshot=withdrawal['snapshot']
    untouched=snapshot(site,fresh)
    assert withdrawal['succeeded'](withdrawal['page'](site,leave | {'scope':'list'}))
    left=snapshot(site,first)
    check(sorted(withdrawal['withdrawals'](left))==[('withdraw',i) for i in sorted(data['lists'])]
          and left['members']=={str(first['list']):'removed',str(second['list']):'removed',str(outside['list']):'pending'}
          and snapshot(site,fresh)==untouched and left['status']=='unverified',
          'One confirmation removes both contributing lists while preserving an unrelated subscription and another reader')
    check(withdrawal['succeeded'](withdrawal['page'](site,leave | {'scope':'list'}))
          and snapshot(site,first)==left, 'Repeating the list action records no duplicate withdrawals')
    changed=state(site)
    stale=approval['page'](site,data).body
    check(approval['receipt'](stale,False) and FORM not in Document(stale).forms
          and collect(site,campaign,digest)==[None,[]] and approval['post'](site,form).status==409
          and state(site)==changed,
          'A withdrawal from the contributing lists blocks the whole stale check, including an open form')
    assert withdrawal['succeeded'](withdrawal['page'](site,all_lists | {'scope':'all'}))
    stopped=snapshot(site,first)
    check(stopped['status']=='suppressed' and set(stopped['members'].values())=={'removed'}
          and withdrawal['withdrawals'](stopped)[-1]==('withdraw_all',0) and snapshot(site,fresh)==untouched,
          'The global link still works and ends the unrelated subscription without affecting another reader')
    check(withdrawal['succeeded'](withdrawal['page'](site,all_lists | {'scope':'all'}))
          and snapshot(site,first)==stopped,'Repeating the global action preserves the original suppression')
    assert withdrawal['succeeded'](withdrawal['page'](site,other | {'scope':'list'}))
    check(withdrawal['withdrawals'](snapshot(site,fresh))==[('withdraw',fresh['list'])],
          'The other reader can still act independently on the same list')


def upgrade(site,candidate):
    assert site.request(after=VERSION).body=='0.1.0-alpha.96'
    approval['PROFILE'].update(lang='nl',sender='Roos & Lelie',subject='Tuinpost – één')
    data=approval['setup'](site)
    approval['initialize'](site,data)
    digest=approve(site,data)
    before=state(site)
    replace_existing(site,candidate)
    assert site.request(after=VERSION).body=='0.1.0-alpha.103'
    screen=approval['page'](site,data).body
    check(approval['receipt'](screen,True) and FORM in Document(screen).forms and before==state(site),
          'An Alpha 96 approval reopens in place with no new decision, table or scheduled job')
    counts,messages=collect(site,data['campaign'],digest)
    message,=messages
    tokens=links(message,data,[data['first'],data['second']])
    check(counts=={'count':1,'permissions':2,'links':2} and len(tokens)==2 and before==state(site),
          'The upgraded Dutch issue keeps its subject, accented text, sender and Dutch unsubscribe labels')
    # Use the original private opt-out during preparation, before the final permission check.
    result=site.request('admin',early=CORE,after=AUDIENCE+SERVICE+args(data['campaign'],digest,data['tokens'][0])+r"""
        [$campaign,$digest,$token]=$args;
        $off=new \YTNews\Withdrawal($wpdb);
        $review=$off->preview($token);
        if (!is_array($review)) throw new RuntimeException('fixture opt-out preview');
        $changed=false;
        $check=$service->checkMessages($campaign,$digest,static function($message) use ($off,$token,$review,&$changed) {
            $changed=$off->withdraw($token,$review['review'],'list')===true;
            return true;
        });
        echo json_encode([$changed,$check]);
    """).json
    current=withdrawal['snapshot'](site,data['first'])
    check(result==[True,None] and withdrawal['withdrawals'](current)==[('withdraw',data['first']['list'])]
          and current['members'][str(data['second']['list'])]=='pending'
          and collect(site,data['campaign'],digest)==[None,[]],
          'An earlier link removes one permission during preparation and blocks the result even at the same reader count')
    fixture['unsubscribe'](site,data['tokens'][1],'all')
    check(withdrawal['snapshot'](site,data['first'])['status']=='suppressed'
          and collect(site,data['campaign'],digest)==[None,[]],
          'An Alpha 96 confirmation link still supports site-wide withdrawal after upgrade')


def capacity(site):
    """Use the verified selection fixture with ten grants each for the first 1,000 readers."""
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
    campaign,_=approval['mailing'](site)
    data={'campaign':campaign,'selection':approval['save'](site,campaign,lists,expected=1000)}
    approval['initialize'](site,data)
    digest=approve(site,data)
    hooks=fixture['cron_hooks'](site)
    # Stream each message to assertions and keep only fingerprints in PHP. Never return the large batch.
    result=site.request('admin',early=CORE,after=AUDIENCE+SERVICE+args(campaign,digest,UNSUBSCRIBE)+r"""
        $seen=$links=[];
        $valid=true;
        $pattern='~'.preg_quote($args[2],'~').'#([A-Za-z0-9_-]{80,256})~';
        $inspect=static function(\YTNews\NewsletterMessage $m) use (&$seen,&$links,&$valid,$pattern): bool {
            if (!preg_match('/^person-(\d{4})@example\.org$/D',$m->to,$number)
                || (int)$number[1]<1 || (int)$number[1]>1000 || isset($seen[$number[1]])) {
                return $valid=false;
            }
            $seen[$number[1]]=true;
            preg_match_all($pattern,$m->text,$text);
            preg_match_all($pattern,$m->html,$html);
            $tokens=array_unique($text[1]);
            if (count($tokens)!==2 || array_diff($tokens,$html[1]) || array_diff($html[1],$tokens)
                || str_contains($m->html.$m->text,'#yt-news-unsubscribe-')) return $valid=false;
            foreach ($tokens as $token) $links[hash('sha256',$token)]=true;
            return true;
        };
        $start=hrtime(true);
        $queries=$wpdb->num_queries;
        $result=$service->checkMessages($args[0],$args[1],$inspect);
        $metrics=[round((hrtime(true)-$start)/1e6),$wpdb->num_queries-$queries,memory_get_peak_usage(true)];
        echo json_encode([$result,$valid,count($seen),count($links),$metrics],JSON_THROW_ON_ERROR);
    """).json
    counts,valid,people,links_checked,metrics=result
    print('1,000 prepared newsletters [ms, queries, peak PHP bytes]',metrics,flush=True)
    check(counts=={'count':1000,'permissions':10000,'links':2000} and valid and people==1000 and links_checked==2000
          and hooks==fixture['cron_hooks'](site) and (site.work/'approval-trial.json').read_text()=='[]',
          'At capacity, 10,000 permissions produce 2,000 distinct matching private links for 1,000 readers without sending')
    assert run(site,args(last)+r"""echo json_encode($s->suppress($args[0])===true);""")
    check(collect(site,campaign,digest)==[None,[]] and hooks==fixture['cron_hooks'](site),
          'A late suppression on the last reader prevents even the first message from being prepared')


if __name__=='__main__':
    if not __debug__ or len(sys.argv) not in (2,3) or os.getenv('YT_NEWS_DISPOSABLE')!='yes':
        raise SystemExit('YT_NEWS_DISPOSABLE=yes python3 tests/editor/newsletter-messages.py CANDIDATE.zip [ALPHA96.zip | --full-overlap]')
    if len(sys.argv)==2:
        with OptInSite(plugin=sys.argv[1]) as site:
            exercise(site)
    elif sys.argv[2]=='--full-overlap':
        with OptInSite(plugin=sys.argv[1]) as site:
            capacity(site)
    else:
        with OptInSite(plugin=sys.argv[2]) as site:
            upgrade(site,sys.argv[1])
