"""M03b rehearsal: isolated WordPress + YOOtheme 5.0.59 only. No mail."""
import hashlib
import json
import sys
from pathlib import Path
from runpy import run_path
from harness import Site
from roundtrip import check, replace_existing, webstate

mail=run_path(str(Path(__file__).with_name('email.py')))
Document,VERSION=mail['Document'],mail['VERSION']
URL='/wp-admin/admin.php?page=yt-news-campaigns'
SERVICE=r'''global $wpdb;$f=new \YTNews\Foundation($wpdb);$c=new \YTNews\Campaigns($wpdb,$f);
$s=new \YTNews\Subscribers($wpdb,$f);$p=new \YTNews\PurposeImport($wpdb,$s);$local=new \YTNews\LocalConsent($wpdb,$s,$p);'''
AUDIENCE=SERVICE+r'$a=new \YTNews\CampaignAudience($wpdb,$f,$c);'
def run(site,php,uid=1,prior=False):
    return site.request('admin',after=(SERVICE if prior else AUDIENCE)+php,uid=uid).json
def screen(site,campaign,query='',uid=1):
    return site.request('admin',uri=URL+'&campaign='+campaign+query,uid=uid,
                        after=SERVICE+r'(new \YTNews\CampaignAdmin($c))->screen();')
def submit(site,form,uid=1):
    return site.request('post',post=form,uid=uid)
def rows(site):
    return run(site,r'echo json_encode($wpdb->get_results("SELECT * FROM ".$wpdb->prefix."yt_news_audience_snapshots ORDER BY id",ARRAY_A));')
def review(site,campaign,lists):
    page=screen(site,campaign,'&audience_review=1'+''.join('&lists%5B%5D='+str(i) for i in lists))
    form=Document(page.body).forms.get('yt-news-capture-audience')
    assert form, 'Audience review unavailable'
    check(not any(x in page.body for x in ('eligible@example.invalid','pending@example.invalid','held@example.invalid')), 'No rehearsal recipient address in screen')
    return form
def main():
    assert len(sys.argv)==3 and __debug__
    with Site(plugin=sys.argv[2],theme='59') as site:
        check(site.request('admin',after=VERSION).body=='0.1.0-alpha.47','Prior campaign build active')
        data=run(site,r'''
            foreach([[$f,'initialize'],[$s,'initialize'],[$p,'initialize'],[$local,'initialize'],[$local,'initialize_legacy'],[$local,'initialize_budget'],[$c,'initialize']] as [$obj,$method]){
              if($obj->$method()!==true)throw new RuntimeException('fixture init');
            }
            $lists=[];
            foreach(['First issue','Second issue'] as $name){
              $key=wp_generate_uuid4();if($f->create_list($name,'Fixture',$key)!==true)throw new RuntimeException('fixture list');
              $id=(int)$wpdb->get_var($wpdb->prepare("SELECT id FROM ".$wpdb->prefix."yt_news_lists WHERE request_key=%s",$key));
              if($p->publish($id,0,'I agree to receive this fixture newsletter.','Fixture','en')!==true)throw new RuntimeException('fixture purpose');
              $lists[]=$id;
            }
            $people=[];
            foreach(['eligible','pending','held','stale'] as $name){
              $email=$name.'@example.invalid';if($s->create($email)!==true)throw new RuntimeException('fixture identity');
              $id=$wpdb->get_var($wpdb->prepare("SELECT id FROM ".$wpdb->prefix."yt_news_subscribers WHERE email=%s",$email));$people[$name]=$id;
              foreach(($name==='eligible'?$lists:[$lists[0]]) as $list){
                if($s->membership($id,$list,false)!==true)throw new RuntimeException('fixture membership');
                if($name!=='pending'){
                  $r=$local->admit_legacy($id,$list,1,'controller_record','TEST-'.strtoupper($name).'-'.$list,gmdate('Y-m-d H:i:s',time()-3600),true);
                  if(is_wp_error($r))throw new RuntimeException('fixture evidence '.$r->get_error_code());
                }
              }
            }
            if(is_wp_error($local->action('hold',$people['held'],0,0,true,'',0,'complaint')))throw new RuntimeException('fixture hold');
            if(is_wp_error($local->action('withdraw',$people['stale'],$lists[0],1)))throw new RuntimeException('fixture withdrawal');
            $d=\YTNews\NewsletterDrafts::create('Audience issue',\YTNews\NewsletterLayout::sample('5.0.59'),'5.0.59');
            if(is_wp_error($d))throw new RuntimeException('fixture draft');
            $a=$c->review($d['id'])['artifact'];$cid=wp_generate_uuid4();
            if($c->prepare($cid,$a->draft,$a->revision,$a->digest,'wordpress')!==true)throw new RuntimeException('fixture campaign');
            echo json_encode(['campaign'=>$cid,'lists'=>$lists,'people'=>$people]);
        ''',prior=True)
        campaign=data['campaign']; lists=data['lists']
        before=webstate(site)
        replace_existing(site,sys.argv[1])
        check(site.request('admin',after=VERSION).body=='0.1.0-alpha.111','Candidate replacement active')
        check(run(site,r'echo json_encode(get_option(\YTNews\CampaignAudience::STATE,false));') is False,'No automatic snapshot initialization')
        initialization=Document(screen(site,campaign).body).forms['yt-news-init-audience']
        check(submit(site,dict(initialization,_wpnonce='invalid')).status==403,'Initialization nonce rejected')
        check(submit(site,initialization).status==303 and rows(site)==[],'Explicit initialization')
        check(submit(site,initialization).status==303 and rows(site)==[],'Initialization replay is idempotent')
        form=review(site,campaign,lists)
        check(rows(site)==[],'Review does not create candidate')
        expected=run(site,r'echo json_encode($a->review("'+campaign+'",'+json.dumps(lists)+r'));')
        check(expected['counts']=={'selected':5,'eligible_scopes':2,'unique':1,'duplicates':1,'excluded':3},'Correct fixture deduplication, pending, held and withdrawn exclusions')
        check('recipients' not in expected,'Aggregate service response has no identities')
        check(submit(site,dict(form,digest='0'*64)).status==403,'Digest forged nonce rejected')
        check(submit(site,form).status==303 and len(rows(site))==1,'Immutable snapshot captured')
        saved=rows(site)[0];payload=json.loads(saved['payload'])
        check(saved['digest']==hashlib.sha256(saved['payload'].encode()).hexdigest() and payload['counts']==expected['counts'],'Stored snapshot digest and counts match')
        check(payload['recipients'][0]['id']==data['people']['eligible'] and len(payload['recipients'][0]['origins'])==2,'Exact original qualifying origins')
        check(all('@example.invalid' not in saved['payload'] and data['people'][name] not in saved['payload'] for name in ('pending','held','stale')),'No plaintext or excluded identities stored')
        check(submit(site,form).status==303 and rows(site)==[saved],'Replay does not duplicate or mutate snapshot')
        stale=review(site,campaign,lists)
        check(run(site,r'echo json_encode(!is_wp_error($local->action("withdraw","'+data['people']['eligible']+'",'+str(lists[0])+r',1)));'),'One original scope withdrawn')
        check(submit(site,stale).status==409 and rows(site)==[saved],'Stale consent fence refuses capture')
        current=run(site,r'echo json_encode($a->review("'+campaign+'",'+json.dumps(lists)+r'));')
        check(current['counts']['unique']==1 and current['counts']['eligible_scopes']==1,'Remaining original scope qualifies for rehearsal')
        stale=review(site,campaign,lists)
        check(run(site,r'echo json_encode($p->publish('+str(lists[1])+r',1,"New notice","Fixture","en")===true);'),'Purpose changed')
        check(submit(site,stale).status==409 and rows(site)==[saved],'Purpose revision invalidates review')
        zero=run(site,r'echo json_encode($a->review("'+campaign+'",'+json.dumps(lists)+r'));')
        check(zero['counts']['unique']==0,'No current eligible scope after purpose change')
        uid=run(site,r'$u=wp_insert_user(["user_login"=>"audience_prep","user_pass"=>wp_generate_password(),"role"=>"subscriber"]);(new WP_User($u))->add_cap("yt_news_prepare_campaigns");echo json_encode($u);')
        check(screen(site,campaign,uid=uid).status==200 and screen(site,campaign,uid=0).status==403,'Delegated preparer and anonymous access gate')
        new=screen(site,campaign,'&audience_review=1'+''.join('&lists%5B%5D='+str(i) for i in lists),uid=uid)
        delegated=Document(new.body).forms['yt-news-capture-audience']
        check(submit(site,delegated,uid=uid).status==303 and len(rows(site))==2,'Delegated aggregate-only capture')
        check(submit(site,form,uid=0).status==400,'Anonymous capture denied')
        check(run(site,r'echo json_encode(get_option(\YTNews\Foundation::STATE)["dispatch_inhibited"]);') and webstate(site)==before,'Dispatch inhibited and ordinary theme state unchanged')
        # The M01 UI records pending associations separately from confirmed fixture evidence.
        def scenario(code):
            return run(site,r'''$ids='''+json.dumps(lists)+''';$cid="'''+campaign+'''";$who="'''+data['people']['eligible']+'''";$pending="'''+data['people']['pending']+'''";'''+code)
        check(scenario(r'''
          $r=$local->action('request',$pending,$ids[0],1,true);
          if(is_wp_error($r))throw new RuntimeException('fixture request failed');
          $before=$a->review($cid,$ids);
          $confirmed=$local->action('confirm',$pending,$ids[0],1,true,$r['token'],$r['intent']);
          $after=$a->review($cid,$ids);
          echo json_encode([$before['counts']['unique'],!is_wp_error($confirmed),$after['counts']['unique']]);
        ''')==[0,True,1],'Fresh ordinary local confirmation qualifies only after consuming the intent')
        check(scenario(r'''
          $ticket=$local->issue_confirmation($who,$ids[1],2,true);
          if(is_wp_error($ticket))throw new RuntimeException('visitor fixture request failed');
          wp_set_current_user(0);
          $notice=$local->preview_confirmation($ticket['confirmation_token']);
          $done=$local->redeem_confirmation($ticket['confirmation_token'],$notice['review']);
          wp_set_current_user(1);
          $report=$a->review($cid,$ids);
          echo json_encode([!is_wp_error($done),$report['counts']['unique']]);
        ''')==[True,2],'Fresh visitor consent for the updated purpose qualifies')
        check(scenario(r'''
          // Use a reserved example domain outside the permitted .invalid suffix.
          $table=$wpdb->prefix.'yt_news_subscribers';$value='outside@example.org';
          $wpdb->query($wpdb->prepare('UPDATE %i SET email=%s,canonical_key=%s,folded_key=%s WHERE id=%s',
              $table,$value,hash('sha256',$value),hash('sha256',$value),$pending));
          $bad=$a->review($cid,$ids);$value='pending@example.invalid';
          $wpdb->query($wpdb->prepare('UPDATE %i SET email=%s,canonical_key=%s,folded_key=%s WHERE id=%s',
              $table,$value,hash('sha256',$value),hash('sha256',$value),$pending));
          echo json_encode($bad['counts']['unique']===1&&$a->review($cid,$ids)['counts']['unique']===2);
        '''),'Address outside .invalid cannot qualify despite previously confirmed membership')
        check(scenario(r'''
          $bad=[];
          foreach([[],[$ids[0],$ids[0]],range(1,11),['1'],[0],[-1],[99999]] as $selection){
            $bad[]=is_wp_error($a->review($cid,$selection));
          }
          echo json_encode($bad);
        ''')==[True]*7,'Empty, duplicate, excessive, non-integer, invalid and missing scopes refused')
        check(scenario(r'''
          $r=$a->review($cid,$ids);
          echo json_encode($a->review($cid,array_reverse($ids))['digest']===$r['digest']);
        '''),'Selection order does not change the plan')
        check(scenario(r'''
          $table=$wpdb->prefix.'yt_news_local_consent';
          $q=$wpdb->prepare("UPDATE %i SET state=%s WHERE subscriber_id=%s AND kind='grant'",$table,'recorded ',$pending);
          $wpdb->query($q);$bad=$a->review($cid,$ids);
          $wpdb->query($wpdb->prepare("UPDATE %i SET state=%s WHERE subscriber_id=%s AND kind='grant'",$table,'recorded',$pending));
          echo json_encode(is_wp_error($bad)&&$a->review($cid,$ids)['counts']['unique']===2);
        '''),'Padded grant state cannot pass through database collation')
        check(scenario(r'''
          $members=$wpdb->prefix.'yt_news_memberships';
          for($i=0;$i<996;$i++){
            $now=gmdate('Y-m-d H:i:s');
            $wpdb->insert($members,['subscriber_id'=>wp_generate_uuid4(),'list_id'=>$ids[0],'status'=>'pending','created_at'=>$now,'updated_at'=>$now]);
          }
          $bad=$a->review($cid,$ids);
          $wpdb->query($wpdb->prepare('DELETE m FROM %i m LEFT JOIN %i s ON m.subscriber_id=s.id WHERE s.id IS NULL',$members,$wpdb->prefix.'yt_news_subscribers'));
          echo json_encode(!is_wp_error($bad)&&$bad['counts']['selected']===1001&&$bad['counts']['unique']===2&&$a->review($cid,$ids)['counts']['selected']===5);
        '''),'1,001 associations with 996 extra unmatched rows still produce two eligible recipients')
        check(scenario(r'''
          $r=$a->review($cid,$ids);$id=wp_generate_uuid4();
          $old=$wpdb->get_var('SELECT CONNECTION_ID()');$peer=new wpdb(DB_USER,DB_PASSWORD,DB_NAME,DB_HOST);
          $once=false;
          $inject=static function($sql)use($peer,$old,&$once,$wpdb){
             if(!$once&&str_starts_with($sql,"INSERT INTO `".$wpdb->prefix."yt_news_audience_snapshots`")){
               $once=true;
               if(!ctype_digit((string)$old)||$peer->query('KILL CONNECTION '.(int)$old)===false)throw new RuntimeException('fixture disconnect failed');
             }
             return $sql;
          };
          add_filter('query',$inject,5);$result=$a->capture($cid,$ids,$id,$r['digest']);remove_filter('query',$inject,5);$peer->close();
          echo json_encode($once&&is_wp_error($result)&&$wpdb->get_var('SELECT CONNECTION_ID()')!==$old&&$a->find($cid,$id)===null);
        '''),'Lost database session cannot replay a candidate write')
        mixed=review(site,campaign,lists)
        check(submit(site,mixed).status==303,'Two-person consent snapshot captured')
        def mixedrow():
            return next(r for r in rows(site) if r['id']==mixed['request_id'])
        original=mixedrow()
        check(all(hashlib.sha256((name+'@example.invalid').encode()).hexdigest() not in original['payload'] for name in ('eligible','pending')),'No reusable unkeyed mailbox fingerprints retained')
        check(scenario(r'''
          // Populate a private transaction and roll it back so only the real rehearsals remain.
          $table=$wpdb->prefix.'yt_news_audience_snapshots';
          $row=$wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE LOCATE(%s,payload)>0 LIMIT 1',$table,$pending),ARRAY_A);
          $session=(string)$wpdb->get_var('SELECT CONNECTION_ID()');
          $wpdb->query('START TRANSACTION');
          try{
            for($i=0;$i<1000;$i++){
              $row['id']=wp_generate_uuid4();
              if($wpdb->insert($table,$row)!==1)throw new RuntimeException('long history fixture');
            }
            $reader=new ReflectionMethod($s,'candidateHistory');
            $bounded=$reader->invoke($s,$pending)===null;
            $cleared=$reader->invoke($s,$pending,$session)===[];
            $left=$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE LOCATE(%s,payload)>0',$table,$pending));
          }finally{$wpdb->query('ROLLBACK');}
          echo json_encode($bounded&&$cleared&&(int)$left===0);
        ''') and mixedrow()==original,'Erasure streams 1001 snapshots beyond the private export limit')
        check(scenario(r'''
          $export=$s->privacy_export($pending);
          if(is_wp_error($export))throw new RuntimeException('export unavailable');
          echo json_encode([count($export['audience_rehearsals']),$export['audience_rehearsals'][0]['origins'],
            !str_contains(json_encode($export['audience_rehearsals']),$who)]);
        ''')==[1,[{'list_id':lists[0],'purpose_version':1}],True],'Personal export lists only the selected person’s own rehearsal origins')
        check(scenario(r'''
          $privacy=new \YTNews\PrivacyRequests($wpdb,$s);
          if($privacy->initialize()!==true||!\YTNews\AuditTrail::initialize($wpdb)||$s->initialize_markers()!==true)throw new RuntimeException('fixture privacy setup');
          if(is_wp_error($local->action('withdraw_all',$pending,0,0)))throw new RuntimeException('withdrawal failed');
          $current=$a->review($cid,$ids);
          echo json_encode([$current['counts']['unique'],$s->suppress($pending)===true]);
        ''')==[1,True],'Site-wide withdrawal removes the original confirmed identity')
        check(scenario(r'''
          $privacy=new \YTNews\PrivacyRequests($wpdb,$s);
          if(is_wp_error($privacy->action('create_erase',$pending)))throw new RuntimeException('fixture erase request');
          $rid=$privacy->inspect($pending)['rows'][0]['id'];update_option('fixture_erase_id',$rid);
          if(is_wp_error($privacy->action('verify_erase',$pending,$rid,true)))throw new RuntimeException('fixture verify');
          if(\YTNews\RetentionHold::change_subject($wpdb,$pending,true,'new',true)!==true)throw new RuntimeException('fixture hold');
          $blocked=$s->erase_synthetic($pending,$rid,true);
          $release=\YTNews\RetentionHold::change_subject($wpdb,$pending,false,\YTNews\RetentionHold::subjects($wpdb)['revision'],true);
          echo json_encode(is_wp_error($blocked)&&$blocked->get_error_code()==='subject_hold'&&$release===true);
        ''') and mixedrow()==original,'Retention hold prevents snapshot redaction and erasure')
        check(scenario(r'''
          $inject=static function($sql)use($wpdb){
            if(str_starts_with($sql,'INSERT INTO `'.$wpdb->prefix.'yt_news_privacy_audit`'))return 'INSERT INTO `missing_test_table` (id) VALUES (0)';
            return $sql;
          };
          add_filter('query',$inject,5);$r=$s->erase_synthetic($pending,get_option('fixture_erase_id'),true);remove_filter('query',$inject,5);
          echo json_encode(is_wp_error($r)&&$r->get_error_code()==='audit_unavailable');
        ''') and mixedrow()==original,'Journal failure rolls back snapshot changes')
        # Kill the transaction before the selected statement reaches MySQL.
        # Inspect committed data independently of wpdb's reconnected session.
        for stage in ('subscriber update','journal insert','commit'):
            check(scenario(r'$stage='+json.dumps(stage)+r''';
              $rid=get_option('fixture_erase_id');
              $old=$wpdb->get_var('SELECT CONNECTION_ID()');
              $peer=new wpdb(DB_USER,DB_PASSWORD,DB_NAME,DB_HOST);
              $state=static function()use($peer,$wpdb){
                $state=[];
                foreach(['subscribers','memberships','local_consent','legacy_fixture','privacy_requests','privacy_audit','audience_snapshots'] as $name){
                  $table=$wpdb->prefix.'yt_news_'.$name;
                  $state[$name]=$peer->get_results($peer->prepare('SELECT * FROM %i ORDER BY 1,2',$table),ARRAY_A);
                  if(!is_array($state[$name])||$peer->last_error!=='')throw new RuntimeException('fixture state read failed');
                }
                return $state;
              };
              $before=$state();$once=false;
              $inject=static function($sql)use($stage,$peer,$old,&$once,$wpdb){
                $statement=trim($sql);
                $hit=match($stage){
                  'subscriber update'=>str_starts_with($statement,'UPDATE `'.$wpdb->prefix.'yt_news_subscribers`'),
                  'journal insert'=>str_starts_with($statement,'INSERT INTO `'.$wpdb->prefix.'yt_news_privacy_audit`'),
                  'commit'=>$statement==='COMMIT',
                };
                if($hit&&!$once){
                  $once=true;
                  if(!ctype_digit((string)$old)||$peer->query('KILL CONNECTION '.(int)$old)===false)throw new RuntimeException('fixture erase disconnect failed');
                }
                return $sql;
              };
              add_filter('query',$inject,5);
              try{$r=$s->erase_synthetic($pending,$rid,true);}
              finally{remove_filter('query',$inject,5);}
              $new=$wpdb->get_var('SELECT CONNECTION_ID()');
              $unchanged=$state()===$before;$peer->close();
              echo json_encode($once&&is_wp_error($r)&&ctype_digit((string)$new)&&$new!==$old&&$unchanged);
            '''),'Lost session at '+stage+' rolls back erasure without partial replay or false success')
        check(scenario(r'''
          $r=$s->erase_synthetic($pending,get_option('fixture_erase_id'),true);
          if(is_wp_error($r))throw new RuntimeException($r->get_error_code());
          $self=$s->privacy_export($pending);$other=$s->privacy_export($who);
          $logged=$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE action='test_erasure'",$wpdb->prefix.'yt_news_privacy_audit'));
          echo json_encode([$self['audience_rehearsals'],count($other['audience_rehearsals']),$self['subscriber']['status'],(int)$logged]);
        ''')==[[],2,'erased',1],'Retry of verified erasure commits once and preserves the other person’s export')
        changed=mixedrow()
        check(data['people']['pending'] not in changed['payload'] and data['people']['eligible'] in changed['payload']
              and json.loads(changed['payload'])['mode']=='fixture-redacted','Erased recipient removed and affected candidate retired')
        check('Saved audience unavailable.' in screen(site,campaign,'&snapshot='+mixed['request_id']).body,'A redacted snapshot cannot be used for campaign review')
        check(scenario(r'''
          $first=$c->find($cid);$second=wp_generate_uuid4();
          $prepared=$c->prepare($second,(int)$first['draft_id'],(int)$first['draft_revision'],$first['artifact_digest'],$first['route_intent']);
          if($prepared!==true)throw new RuntimeException('second campaign');
          $saved=[];
          foreach([$cid,$second] as $key){
            $r=$a->review($key,$ids);$id=wp_generate_uuid4();
            if(is_wp_error($a->capture($key,$ids,$id,$r['digest'])))throw new RuntimeException('fixture capture');
            $saved[]=json_decode($wpdb->get_var($wpdb->prepare('SELECT payload FROM %i WHERE id=%s',$wpdb->prefix.'yt_news_audience_snapshots',$id)),true);
          }
          [$x,$y]=$saved;$one=$x['recipients'][0];$two=$y['recipients'][0];
          echo json_encode($one['id']===$two['id']&&$one['id']===$who&&$one['address']!==$two['address']
            &&$one['folded']!==$two['folded']&&$one['origins'][0]['proof']!==$two['origins'][0]['proof']
            &&$x['source_fence']!==$y['source_fence']&&$a->find($cid,$id)===null);
        '''),'Identical campaign copies use different fingerprints and cannot read each other’s saved audience')
        check(scenario(r'''
          $r=$a->review($cid,$ids);$id=wp_generate_uuid4();
          $peer=new wpdb(DB_USER,DB_PASSWORD,DB_NAME,DB_HOST);
          $changed=false;
          $inject=static function($sql)use($peer,$ids,&$changed,$wpdb){
             if(!$changed&&str_starts_with($sql,'INSERT INTO `'.$wpdb->prefix.'yt_news_audience_snapshots`')){
                 $changed=$peer->update($wpdb->prefix.'yt_news_lists',['title'=>'Concurrent list revision'],['id'=>$ids[1]])===1;
             }
             return $sql;
          };
          add_filter('query',$inject,5);
          try{$result=$a->capture($cid,$ids,$id,$r['digest']);}
          finally{remove_filter('query',$inject,5);$peer->close();}
          $old=$a->find($cid,$id);$fresh=$a->review($cid,$ids);
          $retry=$a->capture($cid,$ids,wp_generate_uuid4(),$r['digest']);
          echo json_encode($changed&&!is_wp_error($result)&&$old['digest']===$r['digest']&&$old['lists']===$r['lists']
            &&$fresh['digest']!==$r['digest']&&is_wp_error($retry)&&$retry->get_error_code()==='audience_stale');
        '''),'Concurrent edit keeps the original read consistent and forces a fresh review for the next capture')
        check(scenario(r'''
          $ok=$s->membership($who,$ids[1],true);
          $r=$a->review($cid,$ids);
          echo json_encode($ok===true&&$r['counts']['unique']===0);
        '''),'Removed membership cannot qualify through retained evidence')
        check(scenario(r'''
          $ok=$f->archive_list($ids[1]);echo json_encode($ok===true&&is_wp_error($a->review($cid,$ids)));
        '''),'An archived list cannot be selected for review')
        run(site,r'$wpdb->query($wpdb->prepare("UPDATE ".$wpdb->prefix."yt_news_audience_snapshots SET payload=CONCAT(payload,%s) WHERE id=%s"," ","'+saved['id']+r'"));echo json_encode(true);')
        check(run(site,r'echo json_encode($a->find("'+campaign+'","'+saved['id']+r'")===null);'),'Corrupt snapshot refused')
        print('M03b audience fixture checks complete')
if __name__=='__main__':main()
