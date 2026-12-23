"""M03c. Upgrade disposable WordPress from alpha.48 or alpha.84 through alpha.90 to alpha.109 with YOOtheme 5.0.59."""
import calendar
import datetime
import hashlib
import json
import sys
from urllib.parse import urlencode
from zoneinfo import ZoneInfo

from audience import Document, VERSION, rows as snapshots, run, screen, submit
from harness import Site
from roundtrip import check, replace_existing, webstate, wp_image


INIT = 'yt-news-init-approval'
TIME = 'yt-news-approval-time'
APPROVE = 'yt-news-approve-rehearsal'
ZONE = 'Europe/Amsterdam'
INTENT_KEYS = ('campaign','snapshot','digest','request_id','local','zone','offset','utc')

# Exercise the actual .48 M01 confirmation and M03 capture services. A campaign
# for each change case keeps unrelated scope edits out of the test.
SEED = r"""
    update_option('timezone_string','Europe/Amsterdam');
    foreach([[$f,'initialize'],[$s,'initialize'],[$p,'initialize'],[$local,'initialize'],
             [$local,'initialize_budget'],[$c,'initialize'],[$a,'initialize']] as [$obj,$method]){
        if($obj->$method()!==true)throw new RuntimeException('initialization failed: '.$method);
    }
    $lists=[];$subjects=[];
    foreach(['first','second','withdraw','expand','zero'] as $name){
        $key=wp_generate_uuid4();
        if($f->create_list('Issue '.ucfirst($name),'Rehearsal',$key)!==true)throw new RuntimeException('list');
        $list=(int)$wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE request_key=%s',$wpdb->prefix.'yt_news_lists',$key));
        $lists[$name]=$list;
        if($p->publish($list,0,'I agree to receive this newsletter.','Fixture','en')!==true)throw new RuntimeException('notice');
        $email='approval-'.$name.'@example.invalid';
        if($s->create($email)!==true)throw new RuntimeException('subject');
        $id=$wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE email=%s',$wpdb->prefix.'yt_news_subscribers',$email));
        $subjects[$name]=$id;
        if($s->membership($id,$list,false)!==true)throw new RuntimeException('membership');
        if($name==='zero')continue;
        $req=$local->action('request',$id,$list,1,true);
        if(is_wp_error($req))throw new RuntimeException('consent request');
        $res=$local->action('confirm',$id,$list,1,true,$req['token'],$req['intent']);
        if(is_wp_error($res)||$res['state']!=='fixture_granted')throw new RuntimeException('confirmation');
    }
    $layout=\YTNews\NewsletterLayout::sample('5.0.59');
    $layout->children[0]->children[0]->children[0]->children[]=(object)['type'=>'image','props'=>(object)['image'=>'wp-content/uploads/2026/12/garden.png','image_alt'=>'Approval test']];
    $draft=\YTNews\NewsletterDrafts::create('Rehearsal issue',$layout,'5.0.59');
    if(is_wp_error($draft))throw new RuntimeException('draft');
    $artifact=$c->review($draft['id'])['artifact'];
    $cases=[];
    foreach(['first','second','withdraw','expand','zero'] as $name){
        $cid=wp_generate_uuid4();
        if($c->prepare($cid,$artifact->draft,$artifact->revision,$artifact->digest,'wordpress')!==true)throw new RuntimeException('campaign');
        $plans=[$name=>[$lists[$name]]];
        if($name==='first')$plans['competing']=[$lists['first'],$lists['second']];
        foreach($plans as $label=>$ids){
            $review=$a->review($cid,$ids);$snapshot=wp_generate_uuid4();
            if(is_wp_error($review)||$review['counts']['unique']!==($label==='zero'?0:count($ids)))throw new RuntimeException('review');
            if(is_wp_error($a->capture($cid,$ids,$snapshot,$review['digest'])))throw new RuntimeException('capture');
            $cases[$label]=[$cid,$snapshot];
        }
    }
    $users=[];
    foreach(['prepare','control','both'] as $name){
        $uid=wp_insert_user(['user_login'=>'fixture_'.$name,'user_pass'=>wp_generate_password(),'role'=>'subscriber']);
        if(is_wp_error($uid))throw new RuntimeException('fixture user');
        $user=new WP_User($uid);
        if($name!=='control')$user->add_cap('yt_news_prepare_campaigns');
        if($name!=='prepare')$user->add_cap('yt_news_control_campaigns');
        $users[$name]=$uid;
    }
    echo json_encode(compact('cases','lists','subjects','users'));
"""


def page(site, case, uid=1, local=None, offset=''):
    campaign, snapshot = case
    values = {'snapshot': snapshot}
    if local is not None:
        values.update(approval_review=1, local=local, offset=offset)
    return screen(site, campaign, '&'+urlencode(values), uid=uid)


def review(site, case, uid=1, local='', offset=''):
    response = page(site, case, uid=uid, local=local, offset=offset)
    doc = Document(response.body)
    form = doc.forms.get(APPROVE, {})
    required = {'action','campaign','snapshot','digest','request_id','local','zone','offset','utc','_wpnonce'}
    check(response.status == 200 and required <= form.keys() and form['campaign'] == case[0]
          and form['snapshot'] == case[1] and form['zone'] == ZONE and form['local'] == local
          and form['request_id'] and form['_wpnonce'], 'Review binds campaign, snapshot, request and time context')
    check(all('approval-'+k+'@example.invalid' not in response.body
              for k in ('first','second','withdraw','expand','zero','new')), 'No recipient mailbox in review')
    # Document collects unchecked controls too. Supply consent explicitly.
    form.pop('ack', None)
    return dict(form, ack='yes')


def saved(site):
    return run(site, r"""
        $rows=$wpdb->get_results($wpdb->prepare('SELECT * FROM %i ORDER BY campaign_id',
            $wpdb->prefix.'yt_news_rehearsal_approvals'),ARRAY_A);
        if(!is_array($rows)||$wpdb->last_error!=='')throw new RuntimeException('approval read');
        echo json_encode($rows);
    """)


def verify_record(row, form, actor):
    check(row['campaign_id'] == form['campaign'] and row['snapshot_id'] == form['snapshot']
          and row['request_id'] == form['request_id'] and int(row['actor_id']) == actor
          and row['approved_at'], 'Stored approval binds exact selection, request and actor')
    raw = row['payload']
    check(row['digest'] == hashlib.sha256(raw.encode()).hexdigest() and isinstance(json.loads(raw), dict),
          'Stored approval payload passes independent SHA-256 check')
    check('@example.invalid' not in raw and form['_wpnonce'] not in raw,
          'No plaintext mailboxes or approval nonce in the approval record')
    payload = json.loads(raw)
    check(payload['mode'] == 'local-rehearsal-v1' and payload['adapter'] == 'disabled-v1'
          and payload['route'] == 'wordpress' and payload['unique'] == 1
          and payload['actor'] == actor and payload['approved_at'] == row['approved_at']
          and payload['intent'] == {key:form[key] for key in INTENT_KEYS},
          'Rehearsal records the reviewed intent, count and route with the adapter disabled')
    timing = payload['timing']
    now = not form['local']
    utc = row['approved_at'] if now else form['utc']
    local = datetime.datetime.fromisoformat(utc+'+00:00').astimezone(ZoneInfo(ZONE))
    offset = local.strftime('%z')
    check(timing == {'when':'now' if now else 'later','local':local.strftime('%Y-%m-%dT%H:%M'),
                     'zone':ZONE,'offset':offset[:3]+':'+offset[3:],'utc':utc}
          and (now or (timing['offset'] == form['offset'] and timing['local'] == form['local'])),
          'Independent timezone conversion confirms the saved local, offset and UTC instant')


def failed_insert(site, form, list_id, scenario):
    # A separate connection observes committed rows and never points to an existing site.
    intent = {key:form[key] for key in INTENT_KEYS}
    args = json.dumps([intent, list_id, scenario], separators=(',',':'))
    return run(site, '$args=json_decode('+json.dumps(args)+',true);'+r"""
        [$intent,$list,$scenario]=$args;
        $service=new \YTNews\CampaignApprovals($wpdb,$c,$a);
        $peer=new wpdb(DB_USER,DB_PASSWORD,DB_NAME,DB_HOST);
        $peer->suppress_errors(true);
        $table=$wpdb->prefix.'yt_news_rehearsal_approvals';
        $lists=$wpdb->prefix.'yt_news_lists';
        $old=(string)$wpdb->get_var('SELECT CONNECTION_ID()');
        $title=$peer->get_var($peer->prepare('SELECT title FROM %i WHERE id=%d',$lists,$list));
        if(!ctype_digit($old)||!is_string($title)||$peer->query('SET SESSION innodb_lock_wait_timeout=1')===false){
            throw new RuntimeException('approval peer setup');
        }
        $hit=false;$blocked=false;
        $inject=static function($sql)use($scenario,$table,$peer,$list,$lists,$old,&$hit,&$blocked){
            if($hit||!str_starts_with(ltrim($sql),'INSERT INTO `'.$table.'`'))return $sql;
            $hit=true;
            if($scenario==='disconnect'){
                if($peer->query('KILL CONNECTION '.(int)$old)===false)throw new RuntimeException('approval disconnect');
                return $sql;
            }
            if($peer->query('START TRANSACTION')===false)throw new RuntimeException('peer transaction');
            try{
                $n=$peer->query($peer->prepare('UPDATE %i SET title=%s WHERE id=%d',$lists,'Concurrent title',$list));
                $blocked=$n===false&&stripos($peer->last_error,'lock wait timeout')!==false;
            }finally{$peer->query('ROLLBACK');}
            // Fail the parent transaction as well so this probe never publishes an approval.
            return 'INSERT INTO `missing_approval_fixture_table` (id) VALUES (0)';
        };
        add_filter('query',$inject,5);
        try{$approved=$service->approve($intent,true);}
        finally{remove_filter('query',$inject,5);}
        $now=(string)$wpdb->get_var('SELECT CONNECTION_ID()');
        $rows=$peer->get_var($peer->prepare('SELECT COUNT(*) FROM %i WHERE campaign_id=%s',$table,$intent['campaign']));
        $unchanged=$peer->get_var($peer->prepare('SELECT title FROM %i WHERE id=%d',$lists,$list))===$title;
        $peer->close();
        echo json_encode($hit&&$approved===false&&(string)$rows==='0'&&$unchanged&&ctype_digit($now)
            &&($scenario==='disconnect'?$old!==$now:($blocked&&$old===$now))
            &&$service->history($intent['campaign'])===null);
    """)


def history_rejects(site, case, scenario):
    # Keep damage inside an explicitly rolled-back transaction in the disposable site.
    args = json.dumps([*case, scenario], separators=(',',':'))
    return run(site, '$args=json_decode('+json.dumps(args)+',true);'+r"""
        [$cid,$snapshot,$scenario]=$args;
        $service=new \YTNews\CampaignApprovals($wpdb,$c,$a);
        $before=$service->history($cid);
        if(!is_array($before)||$wpdb->query('START TRANSACTION')===false)throw new RuntimeException('history precondition');
        try{
            if($scenario==='retired'){
                $table=$wpdb->prefix.'yt_news_audience_snapshots';
                $where=['id'=>$snapshot];
                $raw=$wpdb->get_var($wpdb->prepare('SELECT payload FROM %i WHERE id=%s',$table,$snapshot));
                $plan=json_decode($raw,true,24,JSON_THROW_ON_ERROR);
                $changed=\YTNews\CampaignAudiencePlan::redact($plan,$plan['recipients'][0]['id']);
            }else{
                $table=$wpdb->prefix.'yt_news_rehearsal_approvals';
                $where=['campaign_id'=>$cid];
                $beforeCopy=$before;$beforeCopy['adapter']='invalid-adapter';
                $changed=\YTNews\CampaignAudiencePlan::encode($beforeCopy);
            }
            // A recomputed checksum cannot make a damaged or retired decision valid.
            if(!is_string($changed)||$wpdb->update($table,['payload'=>$changed,'digest'=>hash('sha256',$changed)],$where)!==1){
                throw new RuntimeException('history fixture update');
            }
            $refused=$service->history($cid)===false;
        }finally{$wpdb->query('ROLLBACK');}
        echo json_encode($refused&&$service->history($cid)===$before);
    """)


def interrupted_newsletter_setup(site, campaign):
    """An incomplete real approval setup must leave an existing rehearsal accessible."""
    before = saved(site)
    assert run(site, r"""
        echo json_encode(add_option('yt_news_newsletter_approval_schema',
            ['version'=>0,'phase'=>'initializing'],'',false));
    """)
    try:
        response = screen(site, campaign)
        forms = Document(response.body).forms
        check(response.status == 200 and 'Rehearsal approved' in response.body
              and 'yt-news-queue-setup-stage' in forms and APPROVE not in forms
              and 'yt-news-approve-newsletter' not in forms and saved(site) == before,
              'Interrupted newsletter setup leaves the approved rehearsal and its queue controls available')
    finally:
        assert run(site, r"""echo json_encode(delete_option('yt_news_newsletter_approval_schema'));""")


def cron_hooks(site):
    return run(site, r"""
        $hooks=[];
        foreach(_get_cron_array() as $time=>$entries){
            foreach($entries as $hook=>$args){
                if(str_starts_with($hook,'yt_news_'))$hooks[]=[$hook,$time,count($args)];
            }
        }
        echo json_encode($hooks);
    """)


def main():
    if not __debug__ or len(sys.argv) != 3:
        raise SystemExit('python3 tests/editor/approval.py CANDIDATE.zip PRIOR.zip')
    with Site(plugin=sys.argv[2], theme='59') as site:
        check(site.request('admin', after=VERSION).body in ('0.1.0-alpha.48', '0.1.0-alpha.84', '0.1.0-alpha.85', '0.1.0-alpha.86', '0.1.0-alpha.87', '0.1.0-alpha.88', '0.1.0-alpha.89', '0.1.0-alpha.90'), 'Prior campaign and audience build active')
        wp_image(site)
        data = run(site, SEED)
        cases, users = data['cases'], data['users']
        main_case = cases['first']
        before, prior_rows, before_cron = webstate(site), snapshots(site), cron_hooks(site)
        check(len(prior_rows) == 6 and main_case[0] == cases['competing'][0]
              and main_case[1] != cases['competing'][1], 'Two eligible plans of one campaign, other independent cases')
        replace_existing(site, sys.argv[1])
        check(site.request('admin', after=VERSION).body == '0.1.0-alpha.109', 'In-place alpha.109 replacement')
        init = Document(page(site, main_case).body).forms[INIT]
        check(run(site, r"""echo json_encode($wpdb->get_var($wpdb->prepare(
            'SHOW TABLES LIKE %s',$wpdb->esc_like($wpdb->prefix.'yt_news_rehearsal_approvals')))===null);"""),
              'Visiting a prior campaign never initializes approval storage')
        check(INIT not in Document(page(site, main_case, users['both']).body).forms,
              'Control and prepare grants confer no setup UI')
        check(submit(site, dict(init, _wpnonce='bogus')).status == 403, 'Forged setup nonce refused')
        hold = "define('YT_NEWS_RESTORE_HOLD', true);"
        check(site.request('post', post=init, early=hold).status == 403, 'A restore hold blocks setup after review')
        check(submit(site, init).status == 303 and saved(site) == [], 'Explicit setup creates empty approval storage')
        check(submit(site, init).status == 303 and saved(site) == [], 'Repeated setup preserves storage')
        check(TIME in Document(page(site, main_case).body).forms, 'Eligible candidate offers time selection')
        check(page(site, main_case, uid=0).status == 403, 'Anonymous campaign screen denied')
        for role in ('prepare','control'):
            response = page(site, main_case, uid=users[role], local='')
            check(APPROVE not in Document(response.body).forms, role+' permission alone cannot obtain an approval form')
        check(APPROVE not in Document(page(site, cases['zero'], local='').body).forms,
              'Zero-eligible snapshot cannot be approved')
        check(APPROVE not in Document(page(site, [main_case[0], cases['second'][1]], local='').body).forms,
              'Snapshot from a different campaign refused')

        # In Amsterdam the last Sundays of March and October bound the DST season.
        year = max(2030, datetime.datetime.now(datetime.timezone.utc).year+1)
        def fold_time(month):
            day = max(w[calendar.SUNDAY] for w in calendar.Calendar().monthdayscalendar(year, month))
            return f'{year}-{month:02d}-{day:02d}T02:30'
        gap, overlap = fold_time(3), fold_time(10)
        for local, offset in [(gap, ''), (gap, '+01:00'), ('2020-01-01T10:00',''),
                              (f'{year}-02-31T09:00',''), (overlap,'+09:00')]:
            check(APPROVE not in Document(page(site, main_case, local=local, offset=offset).body).forms,
                  'Invalid, nonexistent, past or mismatched time rejected: '+local+' '+offset)
        check(Document(page(site,main_case,local=gap).body).forms[TIME]['local']==gap,
              'A nonexistent local time stays in the correction form instead of switching to immediate')
        ambiguous = Document(page(site, main_case, local=overlap).body)
        choices = {item.get('value') for item in ambiguous.all('option')}
        check(APPROVE not in ambiguous.forms and {'+01:00','+02:00'} <= choices, 'Autumn overlap requires explicit UTC offset')
        early = review(site, main_case, local=overlap, offset='+02:00')
        late = review(site, main_case, local=overlap, offset='+01:00')
        check(early['offset'] == '+02:00' and late['offset'] == '+01:00' and early['utc'] != late['utc'],
              'Repeated wall time resolves to two distinct UTC instants')
        check(saved(site) == [], 'All time reviews are read-only')
        check(site.request('post', post=late, early=hold).status == 403 and saved(site) == [],
              'A restore hold blocks an outstanding approval')
        without_ack = {key:value for key,value in late.items() if key != 'ack'}
        check(submit(site, without_ack).status == 422, 'Explicit acknowledgement required')
        check(submit(site, late, uid=0).status in (400,403), 'Anonymous approval POST denied')
        check(site.request('post', uri='/wp-admin/admin-post.php?'+urlencode(late)).status == 403,
              'GET cannot commit a valid signed approval')
        for key, value in [('_wpnonce','bogus'), ('digest','0'*64), ('snapshot',cases['competing'][1]),
                           ('offset',early['offset']), ('utc',early['utc']), ('request_id',early['request_id'])]:
            check(submit(site, dict(late, **{key:value})).status == 403, 'Tampered '+key+' denied')
        check(run(site, r"""update_option('timezone_string','UTC');echo json_encode(wp_timezone_string());""") == 'UTC'
              and submit(site, late).status == 409 and saved(site) == [], 'Timezone change between review and approval refused')
        check(run(site, r"""update_option('timezone_string','Europe/Amsterdam');echo json_encode(wp_timezone_string());""") == ZONE,
              'Restore test site timezone')

        # Use a still-valid PNG with different bytes. Restore before the successful approval.
        site.request('admin',after=r"""
            $file=WP_CONTENT_DIR.'/uploads/2026/12/garden.png';
            $png=file_get_contents($file);
            if(!copy($file,$file.'.fixture'))throw new RuntimeException('copy');
            $chunk="tEXtTitle\0Garden";
            $extra=pack('N',strlen($chunk)-4).$chunk.pack('N',crc32($chunk));
            file_put_contents($file,substr($png,0,-12).$extra.substr($png,-12));
        """)
        check(submit(site, late).status == 409 and saved(site) == [],
              'Changed image bytes between review and approval block publication')
        site.request('admin',after=r"""unlink(WP_CONTENT_DIR.'/uploads/2026/12/garden.png');""")
        check(submit(site, late).status == 409 and APPROVE not in Document(page(site, main_case, local='').body).forms
              and saved(site) == [], 'Missing image blocks fresh review and previously signed approval')
        site.request('admin',after=r"""
            $file=WP_CONTENT_DIR.'/uploads/2026/12/garden.png';
            if(!rename($file.'.fixture',$file))throw new RuntimeException('restore');
        """)
        removal = review(site, cases['withdraw'])
        check(run(site, r'''echo json_encode(!is_wp_error($local->action('withdraw',"'''+data['subjects']['withdraw']+
                  '",'+str(data['lists']['withdraw'])+''',1)));''') and submit(site, removal).status == 409 and saved(site) == [],
              'Withdrawal invalidates reviewed snapshot before approval')
        addition = review(site, cases['expand'])
        check(run(site, '$list='+str(data['lists']['expand'])+r""";
            $email='approval-new@example.invalid';
            if($s->create($email)!==true)throw new RuntimeException('new fixture identity');
            $id=$wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE email=%s',$wpdb->prefix.'yt_news_subscribers',$email));
            if($s->membership($id,$list,false)!==true)throw new RuntimeException('new fixture membership');
            $r=$local->action('request',$id,$list,1,true);
            if(is_wp_error($r))throw new RuntimeException('new fixture intent');
            $confirmed=$local->action('confirm',$id,$list,1,true,$r['token'],$r['intent']);
            echo json_encode(!is_wp_error($confirmed)&&$confirmed['state']==='fixture_granted');
        """) and submit(site, addition).status == 409 and saved(site) == [],
              'Newly confirmed member cannot enter a previously reviewed audience')
        check(snapshots(site) == prior_rows, 'Refused approvals leave all six frozen audiences untouched')

        # Remove permission after GET while retaining the same user and valid nonce.
        delegate = users['both']
        delegated = review(site, cases['second'], uid=delegate)
        for cap in ('yt_news_prepare_campaigns','yt_news_control_campaigns'):
            block = r"""add_filter('map_meta_cap',static function($caps,$cap){
                return $cap==='"""+cap+r"""'?['do_not_allow']:$caps;
            },100,2);"""
            check(site.request('post', uid=delegate, post=delegated, early=block).status == 403
                  and saved(site) == [], 'Recheck delegated '+cap+' at POST')
        competing = review(site, cases['competing'])
        scheduled = review(site, main_case, local=overlap, offset='+01:00')
        check(failed_insert(site, scheduled, data['lists']['first'], 'disconnect') and saved(site) == [],
              'Session lost before approval insert cannot replay on a reconnected session')
        check(failed_insert(site, scheduled, data['lists']['first'], 'contention') and saved(site) == [],
              'Peer list update times out while approval holds the selection lock and forced failure rolls back')
        check(submit(site, scheduled).status == 303, 'Administrator approves scheduled rehearsal')
        first_rows = saved(site)
        different = Document(page(site, cases['competing']).body)
        check('This selection was not approved.' in ''.join(different.text)
              and not any(key.startswith('yt-news-queue-') for key in different.forms)
              and APPROVE not in different.forms, 'An earlier selection cannot offer the approved queue')
        reopened = Document(screen(site, main_case[0]).body)
        check('yt-news-queue-setup-stage' in reopened.forms and 'yt-news-review-audience' not in reopened.forms,
              'An approved mailing reopens at the queue without offering a new selection')
        interrupted_newsletter_setup(site, main_case[0])
        check(len(first_rows) == 1, 'Exactly one approval for this campaign')
        verify_record(first_rows[0], scheduled, 1)
        check(submit(site, scheduled).status == 303 and saved(site) == first_rows,
              'Identical scheduled replay preserves the original approval')
        check(submit(site, competing).status == 409 and saved(site) == first_rows,
              'Second snapshot cannot replace an existing approval')
        check(submit(site, early).status == 409 and saved(site) == first_rows,
              'Previously reviewed alternate time cannot replace approval')
        check(submit(site, delegated, uid=delegate).status == 303, 'Delegated controller approves immediate rehearsal')
        after = saved(site)
        check(len(after) == 2 and first_rows[0] in after, 'Second campaign approval preserves the first')
        verify_record(next(r for r in after if r['campaign_id'] == cases['second'][0]), delegated, delegate)
        check(submit(site, delegated, uid=delegate).status == 303 and saved(site) == after,
              'Immediate approval replay preserves its original instant')
        check(history_rejects(site, main_case, 'corrupt') and saved(site) == after,
              'History rejects altered approval semantics even with a recomputed checksum')
        check(history_rejects(site, main_case, 'retired') and saved(site) == after,
              'History rejects an approval backed by a retired audience')
        check('Rehearsal approved' in page(site, main_case).body and APPROVE not in Document(page(site, main_case, local='').body).forms,
              'Reopening a decided campaign shows its historical decision and no new approval control')
        check(run(site, r"echo json_encode(update_option('timezone_string','UTC'));") and
              'The site time zone has changed.' in page(site,main_case).body and saved(site)==after,
              'A later change of site time zone leaves the original approval time untouched')
        run(site, r"echo json_encode(update_option('timezone_string','Europe/Amsterdam'));")
        check(snapshots(site) == prior_rows and webstate(site) == before, 'Frozen audiences and ordinary website remain unchanged')
        check(run(site, r"""echo json_encode(get_option(\YTNews\Foundation::STATE)['dispatch_inhibited']);""")
              and cron_hooks(site) == before_cron, 'No dispatch activation or scheduler registration')
        print('M03c approval checks complete')


if __name__ == '__main__':
    main()
