"""Saved real selections, consent changes and privacy in disposable WordPress. Local recorders only."""
from hashlib import sha256
import json
import os
from pathlib import Path
import re
from runpy import run_path
import sys
from uuid import uuid4

from audience import AUDIENCE, Document, rows, run, screen, submit
from opt_in_site import OptInSite, trial
from rehearsal import args
from roundtrip import check

fixture = run_path(str(Path(__file__).with_name('recipient-review.py')))
review = fixture['service']
storage = fixture['storage']
privacy = fixture['withdrawal']['privacy']


def call(site, method, *values, early=''):
    assert method in ('saveSubscribers', 'checkSubscribers', 'recentSubscribers')
    code = AUDIENCE + args(*values) + '$result=$a->'+method+r"""(...$args);
        echo json_encode(is_wp_error($result)?$result->get_error_code():$result,JSON_THROW_ON_ERROR);
    """
    return site.request('admin', after=code, early=early).json


def save(site, campaign, lists, digest, request=None, early=''):
    return call(site, 'saveSubscribers', campaign, lists, request or str(uuid4()), digest, early=early)


def compare(site, campaign, request, early=''):
    return call(site, 'checkSubscribers', campaign, request, early=early)


def only_selection_changed(before, after):
    """Include the cron, mail and dispatch checks of the review fixture."""
    def other_tables(state):
        return {k:v for k,v in state[0][0].items() if not k.endswith('_yt_news_audience_snapshots')}
    return (before[0][0] != after[0][0] and other_tables(before)==other_tables(after)
            and before[0][1:]==after[0][1:] and before[1:]==after[1:])


def selection(site, data):
    campaign,lists = data['campaign'],data['lists']
    request = str(uuid4())
    current = review(site,campaign,lists)
    digest = current['digest']
    check(re.fullmatch('[a-f0-9]{64}',digest)
          and review(site,campaign,lists[::-1],'excluded')['digest']==digest
          and review(site,campaign,lists[:1])['digest']!=digest,
          'The review covers all pages and origins regardless of filter or list order')

    # Deliberately use a second copy of the exact same draft, revision and route.
    other,fixture_id,fixture_digest = run(site,args(campaign,lists)+r"""
        [$campaign,$ids]=$args;
        $mailing=$c->find($campaign);
        $copy=wp_generate_uuid4();
        $art=$mailing['artifact'];
        if ($c->prepare($copy,$art->draft,$art->revision,$art->digest,'wordpress')!==true) {
            throw new RuntimeException('second mailing');
        }
        $test=$a->review($campaign,$ids);
        $snap=wp_generate_uuid4();
        if (is_wp_error($a->capture($campaign,$ids,$snap,$test['digest']))) throw new RuntimeException('test snapshot');
        echo json_encode([$copy,$snap,$test['digest']]);
    """)
    before = storage(site)
    check(review(site,other,lists)['digest']!=digest
          and isinstance(save(site,other,lists,digest),str)
          and isinstance(save(site,campaign,lists[:1],digest),str)
          and isinstance(save(site,campaign,lists,'0'*64),str)
          and isinstance(save(site,campaign,lists,digest,'invalid'),str),
          'Another newsletter copy, changed lists, a fabricated digest and an invalid request cannot save this selection')
    check(isinstance(save(site,campaign,lists,fixture_digest),str)
          and isinstance(save(site,campaign,lists,digest,fixture_id),str)
          and isinstance(compare(site,campaign,fixture_id),str)
          and call(site,'recentSubscribers',campaign)==[],
          'A rehearsal digest or request cannot authorize or reopen a subscriber selection')
    # A missing insert must not be reported as a successful save.
    fail_insert = r"""
        add_filter('query',static function($sql){
            global $wpdb;
            return str_starts_with(ltrim($sql),'INSERT INTO `'.$wpdb->prefix.'yt_news_audience_snapshots`')
                ?'SELECT 1 WHERE 0=1':$sql;
        });
    """
    check(isinstance(save(site,campaign,lists,digest,request,fail_insert),str) and storage(site)==before,
          'Rejected saves and a failed snapshot insert leave all storage, mail and cron unchanged')

    saved = save(site,campaign,lists[::-1],digest,request)
    check(saved['id']==request and saved['mode']=='subscriber-selection'
          and saved['digest']==digest and saved['counts']['unique']==1
          and only_selection_changed(before,storage(site)),
          'Saving one eligible reader changes only the snapshot table with dispatch still disabled')
    records = {row['id']:row for row in rows(site)}
    raw = records[request]['payload']
    payload = json.loads(raw)
    person, = payload['recipients']
    check(set(records)=={fixture_id,request} and payload['mode']=='subscriber-selection'
          and records[request]['campaign_id']==campaign and records[request]['created_by']=='1'
          and records[request]['digest']==sha256(raw.encode()).hexdigest()==digest
          and person['id']==data['first']['id'] and [o['list'] for o in person['origins']]==lists,
          'The saved record binds the newsletter, reviewer and both original list permissions to one unique identity')
    check('@' not in raw and not any(data[k]['id'] in raw for k in ('fresh','pending','test'))
          and not any(token in raw for token in data['tokens'])
          and sha256(data['first']['email'].encode()).hexdigest() not in raw,
          'No mailbox, unkeyed address digest, withdrawal token or excluded identity is saved')

    baseline = storage(site)
    replay = save(site,campaign,lists,digest,request)
    result = compare(site,campaign,request)
    recent = call(site,'recentSubscribers',campaign)
    check(replay['id']==request and replay['digest']==digest
          and isinstance(save(site,campaign,lists[:1],digest,request),str)
          and isinstance(compare(site,other,request),str) and storage(site)==baseline,
          'An identical retry is idempotent and a conflicting retry or cross-mailing lookup is refused')
    check(result['unchanged'] is True and result['remaining']==1
          and result['removed']==result['added']==result['changed']==0
          and result['saved']['digest']==digest and [r['id'] for r in recent]==[request]
          and not any(value in json.dumps([saved,result,recent]) for value in (data['first']['id'],'@','"recipients"')),
          'An immediate recheck reports one unchanged recipient and aggregate summaries reveal no recipient details')
    check(run(site,args(campaign,request,digest,fixture_id,lists)+r"""
        [$cid,$id,$digest,$fixture,$ids]=$args;
        $approve=new \YTNews\CampaignApprovals($wpdb,$c,$a);
        echo json_encode($a->find($cid,$id)===null && $a->frozenPair($cid,$id)===null
            && $a->rehearsalEligibility($cid,$id,$digest,[0])===null
            && array_column($a->recent($cid),'id')===[$fixture]
            && $approve->candidate($cid,$id)===null && !$approve->initialize($cid,$id)
            && is_wp_error($a->capture($cid,$ids,$id,$digest)));
    """) and storage(site)==baseline,
          'A real selection cannot enter rehearsal review, approval setup or queue eligibility')
    for cap in ('yt_news_prepare_campaigns','yt_news_manage_audience','yt_news_review_consent','restore hold'):
        denied = trial['HOLD'] if cap=='restore hold' else trial['DENY'].replace('CAP',cap)
        check(isinstance(save(site,campaign,lists,digest,early=denied),str)
              and isinstance(compare(site,campaign,request,denied),str)
              and call(site,'recentSubscribers',campaign,early=denied)==[],
              ('A restore hold' if cap=='restore hold' else 'Revoking '+cap)+' prevents saves, checks and history access')
    check(storage(site)==baseline,'All access denials leave saved selections, scheduled work and local mail unchanged')
    return request,digest


def changes(site, data, request, digest):
    campaign,lists = data['campaign'],data['lists']
    cursor = str(uuid4())
    form = Document(screen(site,campaign,fixture['query'](lists)+'&older='+cursor).body).forms['yt-news-save-subscribers']
    baseline = storage(site)
    statuses = {key:submit(site,form | {key:value}).status for key,value in {
        '_wpnonce':'','digest':'0'*64,'request_id':str(uuid4()),'older':str(uuid4()),
        'selection':str(lists[0]),'action':'yt_news_capture_audience_snapshot'}.items()}
    assert form['older']==cursor and form['digest']==digest, 'Cursor or reviewed digest changed'
    assert set(statuses.values())=={403}, statuses
    check(storage(site)==baseline,
          'The signed form protects the exact mailing selection, return page and request, including the rehearsal boundary')
    check(all(screen(site,campaign,'&subscriber_selection='+request+extra).status==403
              for extra in ('&snapshot='+request,'&subscriber_review=1','&approval_review=1','&lists[]=1'))
          and storage(site)==baseline,
          'Saved subscriber checks reject mixed rehearsal, approval and current-review links')
    fixture['unsubscribe'](site,data['tokens'][0],'list')
    before = storage(site)
    check(submit(site,form).status==409 and storage(site)==before,
          'A withdrawal between review and the signed POST refuses the save without modifying any records')
    one = compare(site,campaign,request)
    check(one['unchanged'] is False and one['changed']==1 and one['added']==one['removed']==0
          and save(site,campaign,lists,digest)=='audience_stale' and storage(site)==before,
          'Losing one of two permissions blocks an old review even when the recipient count is unchanged')
    next_digest = review(site,campaign,lists)['digest']
    single = save(site,campaign,lists,next_digest)
    check(next_digest!=digest and compare(site,campaign,single['id'])['unchanged'] is True,
          'A new selection can use the remaining permission after a list-specific withdrawal')

    fixture['confirm'](site,data['fresh'])
    before = storage(site)
    joined = compare(site,campaign,single['id'])
    check(joined['unchanged'] is False and joined['added']==joined['remaining']==1
          and joined['removed']==joined['changed']==0 and joined['saved']['counts']['unique']==1
          and save(site,campaign,lists,next_digest)=='audience_stale' and storage(site)==before,
          'A later confirmation is counted separately and cannot silently expand the saved selection')
    both = save(site,campaign,lists,review(site,campaign,lists)['digest'])
    assert both['counts']['unique']==2
    fixture['unsubscribe'](site,data['tokens'][1],'all')
    before = storage(site)
    fewer = compare(site,campaign,both['id'])
    check(fewer['unchanged'] is False and fewer['remaining']==fewer['removed']==1
          and fewer['added']==fewer['changed']==0 and fewer['saved']['counts']['unique']==2,
          'A global unsubscribe excludes the original reader on recheck without editing the saved record')
    swapped = compare(site,campaign,single['id'])
    check(swapped['unchanged'] is False and swapped['remaining']==0 and swapped['removed']==swapped['added']==1
          and swapped['saved']['counts']['unique']==1 and save(site,campaign,lists,next_digest)=='audience_stale'
          and storage(site)==before,
          'Equal totals cannot hide a different recipient taking the place of a withdrawn subscriber')
    fresh = save(site,campaign,lists,review(site,campaign,lists)['digest'])
    return both['id'],fresh['id']


def export(site, identity):
    def action(op,**updates):
        return privacy['post'](site,privacy['form'](site,identity,op),**updates)
    assert action('create')=='request_created' and action('verify',ack='yes')=='request_verified'
    result = site.request('post',post=privacy['form'](site,identity,'consume'))
    assert result.status==200 and result.json['delivery_eligible'] is False
    return result.json


def privacy_checks(site, data, shared, latest):
    campaign,lists = data['campaign'],data['lists']
    first,other = data['first'],data['fresh']
    assert run(site,privacy['PRIVACY']+r"""
        echo json_encode($privacy->initialize()===true && \YTNews\AuditTrail::initialize($wpdb)
            && $s->initialize_markers()===true);
    """)
    history = export(site,first['id'])
    own = history['newsletter_selections']
    check(len(own)==3 and all(e['rehearsal_only'] is False for e in own)
          and sorted([o['list_id'] for o in e['origins']] for e in own)==sorted([lists,lists[1:],lists[1:]])
          and not any(s in json.dumps(history) for s in (other['email'],other['id'],shared))
          and not re.search('[a-f0-9]{64}',json.dumps(history)),
          'A verified download contains only this subscriber’s selection history and no internal fingerprints')
    def action(op,**updates):
        return privacy['post'](site,privacy['form'](site,first['id'],op),**updates)
    assert action('create_erase')=='erase_created' and action('verify_erase',ack='yes')=='erase_verified'
    assert action('apply_erase',ack='yes')=='subscriber_erased'
    records = {r['id']:r['payload'] for r in rows(site)}
    check(first['id'] not in json.dumps(records) and other['id'] in records[shared]
          and isinstance(compare(site,campaign,shared),str)
          and [r['id'] for r in call(site,'recentSubscribers',campaign)]==[latest],
          'Verified erasure retires only affected selections and removes the erased identity from every snapshot')
    preserved = export(site,other['id'])
    check(len(preserved['newsletter_selections'])==2 and first['id'] not in json.dumps(preserved)
          and all(e['rehearsal_only'] is False and e['origins']==[{'list_id':lists[1],'purpose_version':1}]
                  for e in preserved['newsletter_selections']),
          'The other reader can still export both original entries after an erasure in the shared selection')

    assert run(site,args(lists[1])+r"""
        echo json_encode($p->publish($args[0],1,'The newsletter now covers other topics.','The Garden Club','en')===true);
    """)
    changed = compare(site,campaign,latest)
    empty = review(site,campaign,lists)
    check(changed['unchanged'] is False and changed['removed']==1 and changed['remaining']==0
          and empty['counts']['unique']==0 and empty['digest'] is None
          and isinstance(save(site,campaign,lists,'0'*64),str),
          'A revised consent notice invalidates the last permission and prevents saving an empty selection')
    assert run(site,args(lists[1])+r"""echo json_encode($f->archive_list($args[0])===true);""")
    check(isinstance(compare(site,campaign,latest),str),
          'An archived list blocks rechecking the saved selection instead of silently narrowing it')


def capacity(site):
    campaign,lists,extra = run(site,fixture['BULK'])
    too_many = review(site,campaign,lists)
    check(too_many['counts']['unique']==1001 and too_many['digest'] is None
          and isinstance(save(site,campaign,lists,'0'*64),str) and rows(site)==[],
          'A 1,001-person review cannot be saved or truncated to the first thousand')
    assert run(site,args(extra)+r'echo json_encode($s->suppress($args[0])===true);')
    limit = review(site,campaign,lists,'eligible',40)
    saved = save(site,campaign,lists,limit['digest'])
    record, = rows(site)
    readers = json.loads(record['payload'])['recipients']
    check(saved['counts']['unique']==1000 and len({r['id'] for r in readers})==len(readers)==1000
          and all(len(r['origins'])==2 for r in readers) and compare(site,campaign,saved['id'])['unchanged'] is True,
          'The last page saves all 1,000 recipients and both origins each across 50,000 memberships')
    assert run(site,args(saved['id'])+r"""
        echo json_encode($wpdb->update($wpdb->prefix.'yt_news_audience_snapshots',
            ['digest'=>str_repeat('0',64)],['id'=>$args[0]])===1);
    """)
    check(isinstance(compare(site,campaign,saved['id']),str) and call(site,'recentSubscribers',campaign)==[],
          'A corrupt saved digest cannot qualify for a recheck or appear in the selection history')
    assert run(site,args(saved['id'])+r"""
        $table=$wpdb->prefix.'yt_news_audience_snapshots';
        $payload=$wpdb->get_var($wpdb->prepare('SELECT payload FROM %i WHERE id=%s',$table,$args[0]));
        $plan=json_decode($payload,true,32,JSON_THROW_ON_ERROR);
        $plan['source_fence']=str_repeat('0',64);
        $payload=\YTNews\CampaignAudiencePlan::encode($plan);
        echo json_encode($wpdb->update($table,['payload'=>$payload,'digest'=>hash('sha256',$payload)],
            ['id'=>$args[0]])===1);
    """)
    check(isinstance(compare(site,campaign,saved['id']),str) and call(site,'recentSubscribers',campaign)==[],
          'A damaged selection seal rules out an otherwise well-formed record with a matching file checksum')


def full_overlap(site):
    """The maximum-sized private selection may have ten independent grants per person."""
    campaign,lists,extra = run(site,'$allLists=true;'+fixture['BULK'])
    assert run(site,args(extra)+r"""
        $table=$wpdb->prefix.'yt_news_subscribers';
        echo json_encode($wpdb->update($table,['status'=>'review'],['id'=>$args[0]])===1);
    """)
    last = review(site,campaign,lists,'eligible',40)
    check(last['counts']==dict(selected=50000,unique=1000,duplicates=9000,excluded=4000)
          and len(last['rows'])==25 and last['digest'],
          'The last page covers all 1,000 people with 10,000 individual list permissions')
    receipt = save(site,campaign,lists,last['digest'])
    record, = rows(site)
    people = json.loads(record['payload'])['recipients']
    print('Maximum selection bytes',len(record['payload'].encode()))
    check(len(people)==1000 and all([o['list'] for o in r['origins']]==lists for r in people)
          and compare(site,campaign,receipt['id'])['unchanged'] is True,
          'The full selection round-trips with every permission and one row per reader')
    assert run(site,args(extra)+r"""
        $table=$wpdb->prefix.'yt_news_subscribers';
        echo json_encode($wpdb->update($table,['status'=>'unverified'],['id'=>$args[0]])===1);
    """)
    current = compare(site,campaign,receipt['id'])
    check(current['unchanged'] is False and current['added']==1 and current['remaining']==1000
          and current['removed']==current['changed']==0 and rows(site)==[record],
          'A later 1,001st qualifying person stays outside the saved selection without displacing anyone')
    assert run(site,args(people[0]['id'])+r"""echo json_encode($s->suppress($args[0])===true);""")
    current = compare(site,campaign,receipt['id'])
    check(current['unchanged'] is False and current['remaining']==999 and current['removed']==current['added']==1
          and rows(site)==[record],
          'A late suppression excludes an original reader despite ten grants and a possible replacement')


def from_94(site,zipfile):
    """Test the immediate upgrade with a saved newsletter, a rehearsal group and two current list permissions."""
    assert site.request(after=fixture['VERSION']).body=='0.1.0-alpha.94'
    data=fixture['setup'](site)
    campaign,lists=data['campaign'],data['lists']
    prior=review(site,campaign,lists)
    test_id=run(site,args(campaign,lists)+r"""
        [$cid,$lists]=$args;
        $id=wp_generate_uuid4();
        $test=$a->review($cid,$lists);
        if(is_wp_error($a->capture($cid,$lists,$id,$test['digest']))) throw new RuntimeException('fixture capture');
        echo json_encode($id);
    """)
    before=storage(site)
    fixture['replace_existing'](site,zipfile)
    assert site.request(after=fixture['VERSION']).body=='0.1.0-alpha.112'
    now=review(site,campaign,lists)
    check(now.pop('digest') and now==prior and storage(site)==before,
          'Replacing Alpha 94 preserves the entire subscriber review, mailing, mail log and rehearsal records')
    saved=save(site,campaign,lists,review(site,campaign,lists)['digest'])
    current=compare(site,campaign,saved['id'])
    check(current['unchanged'] and saved['counts']['unique']==1 and saved['counts']['duplicates']==1
          and run(site,args(campaign,test_id)+r"""
              echo json_encode(array_column($a->recent($args[0]),'id')===[$args[1]]);
          """) and storage(site)[1:]==before[1:],
          'The upgraded mailing keeps its rehearsal and saves both existing permissions without a new confirmation')
    fixture['unsubscribe'](site,data['tokens'][0],'all')
    current=compare(site,campaign,saved['id'])
    check(not current['unchanged'] and current['removed']==1 and current['remaining']==0,
          'An unsubscribe link issued by Alpha 94 removes the reader from current eligibility after the upgrade')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) not in (2,3) or os.getenv('YT_NEWS_DISPOSABLE')!='yes':
        raise SystemExit('YT_NEWS_DISPOSABLE=yes python3 tests/editor/subscriber-selection.py CANDIDATE.zip [ALPHA94.zip | --full-overlap]')
    if len(sys.argv)==3 and sys.argv[2]!='--full-overlap':
        with OptInSite(plugin=sys.argv[2]) as site:
            from_94(site,sys.argv[1])
        sys.exit(0)
    if sys.argv[2:]:
        with OptInSite(plugin=sys.argv[1]) as site:
            full_overlap(site)
        sys.exit(0)
    with OptInSite(plugin=sys.argv[1]) as site:
        data = fixture['setup'](site)
        request,digest = selection(site,data)
        shared,latest = changes(site,data,request,digest)
        privacy_checks(site,data,shared,latest)
    with OptInSite(plugin=sys.argv[1]) as site:
        capacity(site)
