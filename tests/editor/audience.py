"""M03b candidate: isolated WordPress + YOOtheme 5.0.59 only. No mail."""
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
        check(site.request('admin',after=VERSION).body=='0.1.0-alpha.48','Candidate replacement active')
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
        run(site,r'$wpdb->query($wpdb->prepare("UPDATE ".$wpdb->prefix."yt_news_audience_snapshots SET payload=CONCAT(payload,%s) WHERE id=%s"," ","'+saved['id']+r'"));echo json_encode(true);')
        check(run(site,r'echo json_encode($a->find("'+campaign+'","'+saved['id']+r'")===null);'),'Corrupt snapshot refused')
        print('M03b audience fixture checks complete')
if __name__=='__main__':main()
