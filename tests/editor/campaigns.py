"""M03a campaign preparation in isolated WordPress with YOOtheme 5.0.59."""
import hashlib
import json
import sys
from pathlib import Path
from harness import Site
from roundtrip import check, replace_existing, wp_image, webstate
from runpy import run_path
_mail = run_path(str(Path(__file__).with_name("email.py")))
Document, VERSION = _mail["Document"], _mail["VERSION"]

URL='/wp-admin/admin.php?page=yt-news-campaigns'
SERVICE=r'global $wpdb;$c=new \YTNews\Campaigns($wpdb,new \YTNews\Foundation($wpdb));'
SCREEN=SERVICE+r'(new \YTNews\CampaignAdmin($c))->screen();'
TABLE=r'$wpdb->prefix."yt_news_campaigns"'
def run(s, php, uid=1):
    return s.request('admin',after=SERVICE+php,uid=uid).json
def screen(s, query='', uid=1):
    return s.request('admin',uri=URL+query,after=SCREEN,uid=uid)
def state(s):
    return run(s,r'echo json_encode([get_option(\YTNews\Campaigns::STATE,false),$wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s",$wpdb->esc_like($wpdb->prefix."yt_news_campaigns"))),get_option(\YTNews\Foundation::STATE)["dispatch_inhibited"]]);')
def count(s):
    return run(s,r'echo json_encode((int)$wpdb->get_var("SELECT COUNT(*) FROM ".$wpdb->prefix."yt_news_campaigns"));')
def review(s,draft,uid=1):
    r=screen(s,'&draft='+str(draft),uid=uid)
    d=Document(r.body)
    assert r.status==200, r.status
    form=d.forms.get('yt-news-prepare-campaign')
    if not form: raise RuntimeError('No review form')
    check(len(d.all('iframe'))==1 and d.all('iframe')[0].get('sandbox')=='' and d.plain,'Read-only HTML and text review')
    return dict(form,route='wordpress')
def raw(s, request_id):
    return run(s,r'$r=$wpdb->get_row($wpdb->prepare("SELECT * FROM ".$wpdb->prefix."yt_news_campaigns WHERE id=%s",'+json.dumps(request_id)+r'),ARRAY_A);echo json_encode($r);')
def submit(s,form,**kw):
    return s.request('post',post=form,**kw)
def main():
    assert len(sys.argv)==3 and __debug__
    with Site(plugin=sys.argv[2],theme='59') as s:
        r=s.request('admin',after=r'global $wpdb;$f=new \YTNews\Foundation($wpdb);$f->initialize();echo json_encode($f->readiness()["ready"]);')
        check(r.json and s.request('admin',after=VERSION).body=='0.1.0-alpha.46','Accepted alpha.46 foundation initialized')
        aid,src=wp_image(s)
        draft=s.request('admin',after=r'''
            $layout=\YTNews\NewsletterLayout::sample('5.0.59');
            $layout->children[0]->children[0]->children[0]->children[]=(object)['type'=>'image','props'=>(object)['image'=>'wp-content/uploads/2026/12/garden.png','image_alt'=>'Garden fixture']];
            $d=\YTNews\NewsletterDrafts::create('Frozen garden issue',$layout,'5.0.59');
            echo json_encode(is_wp_error($d)?$d->get_error_message():$d['id']);
        ''').json
        check(isinstance(draft,int),'Saved newsletter with a real uploaded image in prior build')
        before=webstate(s)
        replace_existing(s,sys.argv[1])
        check(s.request('admin',after=VERSION).body=='0.1.0-alpha.59','Candidate replacement active')
        check(state(s)==[False,None,True],'No campaign storage automatically created; dispatch inhibited')
        init=Document(screen(s).body).forms['yt-news-initialize-campaigns']
        check(state(s)==[False,None,True],'Visiting page is non-mutating')
        check(s.request('post',uri='/wp-admin/admin-post.php?action=yt_news_initialize_campaigns').status==403,'Initialization by GET rejected')
        check(submit(s,dict(init,_wpnonce='wrong')).status==403,'Invalid initialization nonce rejected')
        check(submit(s,init).status==303,'Explicit initialization succeeds')
        check(state(s)[0]=={'version':1,'phase':'ready'} and count(s)==0,'Verified empty campaign table')
        check(submit(s,init).status==303 and count(s)==0,'Reinitialization is idempotent')
        check('Frozen garden issue' in screen(s).body,'Saved private source available for selection')
        form=review(s,draft)
        check(count(s)==0,'Review does not persist campaign')
        check(submit(s,dict(form,digest='0'*64)).status==403,'Tampered digest invalidates nonce')
        check(submit(s,dict(form,route='mailchimp')).status==422 and count(s)==0,'Unsupported provider route rejected')
        expected=run(s,r'$r=$c->review('+str(draft)+r');$a=$r["artifact"];echo json_encode([$a->digest,hash("sha256",$a->html),hash("sha256",$a->text),$a->images]);')
        go=submit(s,form)
        check(go.status==303 and 'campaign='+form['request_id'] in go.location,'Capture redirects to private campaign')
        row=raw(s,form['request_id']); p=json.loads(row['artifact'])
        check(row['state']=='draft' and row['route_intent']=='wordpress' and row['subject']=='Frozen garden issue' and int(row['draft_id'])==draft and int(row['draft_revision'])==1,'Only a draft with exact source and route intent')
        check(row['artifact_hash']==hashlib.sha256(row['artifact'].encode()).hexdigest() and row['artifact_digest']==expected[0] and p['images']==expected[3] and len(p['images'])==1,'Stored envelope and image fingerprint verified')
        manifest=r'$images=$c->find("'+form['request_id']+r'")["artifact"]->images;'
        revalidate=manifest+r'echo json_encode(\YTNews\NewsletterMedia::unchanged($images));'
        check(run(s,revalidate) is True,'Original public image matches frozen manifest')
        check(run(s,manifest+r'''
            $out=[];
            foreach(['attachment_id'=>0,'width'=>'16','url'=>'https://other.example.invalid/photo.png','sha256'=>str_repeat('0',64)] as $key=>$value){
                $changed=$images;
                $changed[0][$key]=$value;
                $out[]=\YTNews\NewsletterMedia::unchanged($changed);
            }
            echo json_encode($out);
        ''')==[False]*4,'Altered attachment ID, dimensions, URL or digest cannot qualify')
        check([hashlib.sha256(p[key].encode()).hexdigest() for key in ('html','text')]==expected[1:3],'Canonical HTML and text bytes preserved exactly')
        check(submit(s,form).status==303 and count(s)==1,'Identical replay creates no duplicates')
        check(submit(s,dict(form,route='smtp')).status==409 and count(s)==1,'Conflicting replay rejected')
        frozen=Document(screen(s,'&campaign='+form['request_id']).body)
        check(''.join(frozen.plain)==p['text'].replace('\r\n','\n') or ''.join(frozen.plain)==p['text'],'Frozen plain text exactly preserved')
        csp=Document(frozen.all('iframe')[0]['srcdoc'])
        check(any("default-src 'none'" in m.get('content','') and 'img-src' not in m.get('content','') for m in csp.all('meta')),'Frozen HTML prevents external image requests')
        stale=review(s,draft)
        # Add a new revision after review, preserving the original private artifact.
        changed=run(s,r'$d=\YTNews\NewsletterDrafts::find('+str(draft)+r');$p=$d["profile"];$p["subject"]="Revised issue";$r=\YTNews\NewsletterDrafts::saveProfile($d["id"],$d["revision"],$p);echo json_encode(!is_wp_error($r));')
        check(changed,'Source profile revised')
        check(submit(s,stale).status==409 and count(s)==1,'Stale source revision rejected')
        check(raw(s,form['request_id'])==row,'Previous campaign is unchanged by source edits')
        # A concurrent write arrives immediately before the conditional INSERT.
        racing=review(s,draft)
        race=r'''
          add_filter('query',static function($q){
            global $wpdb;
            static $once=false;
            if(!$once&&str_starts_with($q,"INSERT INTO `".$wpdb->prefix."yt_news_campaigns`")){
              $once=true;
              $d=\YTNews\NewsletterDrafts::find( DRAFT );
              $p=$d['profile'];$p['subject']='Racing revision';
              if(is_wp_error(\YTNews\NewsletterDrafts::saveProfile($d['id'],$d['revision'],$p)))throw new RuntimeException('fixture append');
            }
            return $q;
          });
        '''.replace('DRAFT',str(draft))
        check(submit(s,racing,early=race).status==409 and count(s)==1,'Compare-and-insert rejects a competing source edit')
        # No delegated newsletter write or setup privilege.
        uid=run(s,r'$u=wp_insert_user(["user_login"=>"campaign_fixture","user_pass"=>wp_generate_password(),"user_email"=>"campaign@example.invalid","role"=>"subscriber"]);$user=new WP_User($u);$user->add_cap("yt_news_prepare_campaigns");echo json_encode($u);')
        check(run(s,r'echo json_encode([\YTNews\Access::can(\YTNews\Access::PREPARE),\YTNews\Access::can(\YTNews\Access::NEWSLETTERS),\YTNews\Access::can(\YTNews\Access::SETUP)]);',uid)==[True,False,False],'Delegated preparer has separate capabilities')
        new=review(s,draft,uid)
        check(submit(s,dict(init,_wpnonce=run(s,r'echo json_encode(wp_create_nonce("yt_news_initialize_campaigns"));',uid)),uid=uid).status==403,'Delegated preparer cannot initialize storage')
        check(submit(s,dict(new,route='smtp'),uid=uid).status==303 and count(s)==2,'Delegated preparer may capture direct-route intent')
        check(screen(s,uid=0).status==403 and submit(s,form,uid=0).status==400,'Anonymous review and preparation denied')
        # Change only the image bytes without changing the saved draft revision.
        asset=review(s,draft)
        s.request('admin',after=r"""
            $file=WP_CONTENT_DIR.'/uploads/2026/12/garden.png';
            $png=file_get_contents($file);
            $chunk="tEXtTitle\0Garden";
            $extra=pack('N',strlen($chunk)-4).$chunk.pack('N',crc32($chunk));
            file_put_contents($file,substr($png,0,-12).$extra.substr($png,-12));
        """)
        check(run(s,revalidate) is False,'Changed image bytes invalidate the frozen image manifest')
        check(submit(s,asset).status==409 and count(s)==2,'Changed image bytes invalidate the review')
        s.request('admin',after=r"unlink(WP_CONTENT_DIR.'/uploads/2026/12/garden.png');")
        check(run(s,revalidate) is False,'Missing upload fails frozen image revalidation')
        check(submit(s,asset).status==409 and raw(s,form['request_id'])==row,'Missing original blocks preparation, not frozen review')
        check(run(s,r'wp_delete_post('+str(draft)+r',true);echo json_encode($c->find("'+form['request_id']+r'")!==null);'),'Stored artifact remains independently readable after source deletion')
        # Corrupt only disposable test data and verify it is held rather than silently regenerated.
        check(run(s,r'$id="'+form['request_id']+r'";$wpdb->query($wpdb->prepare("UPDATE ".$wpdb->prefix."yt_news_campaigns SET artifact=CONCAT(artifact,%s) WHERE id=%s"," ",$id));echo json_encode($c->find($id)===null);'),'Envelope corruption detected')
        check('Campaign draft unavailable' in screen(s,'&campaign='+form['request_id']).body,'Corrupted campaign is not displayed')
        check(state(s)[2] and webstate(s)==before,'Dispatch remains inhibited and theme/site settings unchanged')
        check(run(s,r'update_option(\YTNews\Campaigns::STATE,["version"=>99,"phase"=>"ready"]);echo json_encode(!$c->readiness());'),'Unknown campaign schema held')
        print('M03a campaign preparation complete')
if __name__=='__main__':main()
