"""Storage-level checks, including a real two-connection write conflict."""
import sys
from harness import Site
after=r"""use YTNews\NewsletterDrafts as D;
use YTNews\NewsletterProfile as P;
function ok($x,$label){if(!$x){throw new RuntimeException("FAIL ".$label);}echo 'PASS '.$label."\n";}
function err($v,$e){return is_wp_error($v)&&$v->get_error_code()===$e;}
function layout($value='test'){return (object)['type'=>'layout','children'=>[(object)['type'=>'headline','props'=>(object)['content'=>$value]]]];}
"""
if not __debug__: raise RuntimeError('Assertions must be enabled')
with Site(plugin=sys.argv[1]) as site:
 site.request('admin',after=r'global $wpdb;(new \YTNews\Foundation($wpdb))->initialize();')
 def test(t,uid=1):
  result=site.request('admin',after=after+t,uid=uid)
  assert result.status==200,result.status
  print(result.body.strip(),flush=True)
 test(r"""
 $type=get_post_type_object(D::TYPE);
 ok($type && !$type->public && !$type->publicly_queryable && !$type->show_ui && !$type->show_in_rest && !$type->query_var && !$type->rewrite && !$type->can_export && $type->exclude_from_search,'opaque type registered');
 ok(!get_all_post_type_supports(D::TYPE),'no core post support');
 ok(!in_array(D::TYPE,get_post_types(['public'=>true]),true),'not listed');
 ok(!D::find(1)&&D::recent()===[],'non-news posts ignored');
 $version='5.0.59';
 foreach(['',' ','<b>dummy</b>',"d\ne",str_repeat('a',161)] as $v)ok(err(D::create($v,layout(),$version),'title_invalid'),'invalid title');
 ok(err(D::create('sample',layout(str_repeat('x',524288)),$version),'layout_invalid'),'over budget rejected');
 $r=D::create('  Nieuws% ABC e&apos; 💌  ',layout('Café \\ %s 🤓 <p>Hi</p>'),$version);
 if(is_wp_error($r))throw new RuntimeException($r->get_error_code());
 $id=$r['id'];update_option('fixture_draft',$id);
 $post=get_post($id);
 ok($post->post_type===D::TYPE&&$post->post_content===''&&$post->post_title==='YT News'&&$post->post_status==='private'&&!$post->post_excerpt,'WordPress post does not contain actual content or title');
 ok(!current_user_can('edit_post',$id)&&!current_user_can('read_post',$id)&&!current_user_can('delete_post',$id),'core editor denied even for administrator');
 ok(!current_user_can('edit_post_meta',$id,'_yt_news_draft_history_v1'),'post meta edit denied');
 ok(get_post_meta($id,'_yt_news_draft_history_v1',true)===''&&get_post_meta($id)===[]&&get_post_meta($id,'',true)===[],'generic metadata readers shielded');
 ok($r['revision']===1&&$r['author']===1&&$r['editor']===''&&$r['title']==='Nieuws% ABC e&apos; 💌','create first revision');
 ok($r['profile_version']===1&&$r['profile']===P::defaults($r['title'],get_locale()),'R09 synthetic settings frozen at creation');
 ok(D::find($id)==$r && D::recent()==[$r],'round trip escaped content');
 ok(err(D::save(1,1,layout(),$version),'draft_unavailable'),'cannot write to unrelated page');
 ok(err(D::save($id,1,layout(),$version,str_repeat('A',64)),'layout_invalid'),'invalid editor key rejected');
 $new=D::save($id,1,layout('next layout'),$version,str_repeat('c',64));
 if(is_wp_error($new))throw new RuntimeException($new->get_error_code());
 ok($new['revision']===2&&$new['editor']===str_repeat('c',64)&&D::find($id)==$new,'successful atomic update');
 ok(err(D::save($id,1,layout(),$version),'stale_revision')&&D::find($id)==$new,'stale denied');
 $other=D::create('latest',layout(),$version);
 ok(D::recent()==[$other,$new],'most recent first');
 """)
 test(r"""
 $id=get_option('fixture_draft');
 ok(!D::find($id)&&D::recent()===[],'anonymous list and lookup denied');
 ok(err(D::create('news',layout(),'5.0.59'),'forbidden')&&err(D::save($id,2,layout(),'5.0.59'),'forbidden'),'anonymous writes denied');
 ok(err(D::saveProfile($id,2,P::defaults('news')),'forbidden'),'R02 anonymous settings changes denied');
 ok(!get_post_meta($id,'_yt_news_draft_history_v1')&&!get_post_meta($id),'anonymous generic metadata shielded');
 """,uid=0)
 test(r"""
 $id=get_option('fixture_draft');
 $v='5.0.59';
 $latest=D::find($id);
 ok($latest['revision']===2&&$latest['editor']===str_repeat('c',64),'survives reopening');
 // A real competing connection updates between the primary read and SQL commit.
 $other=new wpdb(DB_USER,DB_PASSWORD,DB_NAME,DB_HOST);
 $other->set_prefix($wpdb->prefix);
 $did=false;
 add_filter('query',function($q)use(&$did,$other,$id){
   global $wpdb;
   if(!$did&&str_starts_with($q,"UPDATE `$wpdb->postmeta` m INNER JOIN")){
    $did=true;
    $wpdb1=$wpdb;$wpdb=$other;
    try{$result=D::save($id,2,layout('contender'),'5.0.59',str_repeat('b',64));ok(!is_wp_error($result),'second connection committed');}
    finally{$wpdb=$wpdb1;}
   }
   return $q;
 });
 $actual=D::save($id,2,layout('stale writer'),$v);
 ok($did && err($actual,'stale_revision') && D::find($id)['layout']==layout('contender'),'competing writer protected');
 $r=null;
 for($rev=3;$rev<100;$rev++){
  $r=D::save($id,$rev,layout("value $rev"),$v);
  if(is_wp_error($r))throw new RuntimeException($r->get_error_code());
 }
 ok(err(D::save($id,100,layout(),$v),'history_full') && D::find($id)==$r,'bounded revision count preserves earlier records');
 ok(err(D::saveProfile($id,100,P::defaults('news')),'history_full')&&D::find($id)==$r,'R19 settings use the shared revision limit');
 $raw=$wpdb->get_var("SELECT meta_value FROM $wpdb->postmeta WHERE post_id=$id AND meta_key='_yt_news_draft_history_v1'");
 $rows=explode("\n",$raw);
 ok(count($rows)===100 && json_decode($rows[0])->title==='Nieuws% ABC e&apos; 💌' && json_decode($rows[2])->layout==layout('contender'),'earlier records remain unmodified');
 $wpdb->insert($wpdb->postmeta,['post_id'=>$id,'meta_key'=>'_yt_news_draft_history_v1','meta_value'=>$raw]);
 ok(!D::find($id)&&err(D::save($id,100,layout(),$v),'draft_unavailable'),'duplicate metadata blocked');
 """)
 test(r"""
 $nl=static fn()=>'nl_NL';
 add_filter('locale',$nl);
 $new=D::create('Lentebrief',layout('original'),'5.0.59');
 remove_filter('locale',$nl);
 $id=$new['id'];
 ok(D::find($id)['profile']===P::defaults('Lentebrief','nl'),'R09 site language changes leave the stored profile alone');
 $layout=D::save($id,1,layout('native edit'),'5.0.59',str_repeat('c',64));
 ok($layout['profile']===$new['profile'],'R09 builder save preserves initial settings');
 $profile=array_replace($new['profile'],['subject'=>'Garden & grove 💌','sender'=>'Studio','lang'=>'en','dir'=>'rtl',
     'from'=>'news+test@studio.invalid','reply'=>'team@studio.invalid','contact'=>'contact@studio.invalid',
     'width'=>540,'gap'=>0,'padding'=>48,'accent'=>'#232363','font'=>'Georgia']);
 ok(err(D::saveProfile(1,1,$profile),'draft_unavailable'),'R02 newsletter settings cannot alter an unrelated post');
 ok(err(D::saveProfile($id,2,['width'=>'540']+$profile),'profile_invalid')&&D::find($id)==$layout,'R09 invalid settings append nothing');
 $settings=D::saveProfile($id,2,array_reverse($profile,true));
 ok($settings['revision']===3&&$settings['editor']===''&&$settings['layout']==$layout['layout']&&$settings['theme']===$layout['theme']
   &&$settings['profile']===$profile&&D::find($id)==$settings,'R09 settings save preserves the layout and invalidates the editing ticket');
 ok(err(D::saveProfile($id,2,$new['profile']),'stale_revision')&&err(D::save($id,2,layout(),'5.0.59',str_repeat('c',64)),'stale_revision')
   &&D::find($id)==$settings,'R09 stale profile and builder saves rejected');
 $edit=D::save($id,3,layout('final edit'),'5.0.59',str_repeat('d',64));
 ok($edit['revision']===4&&$edit['profile']===$profile&&D::find($id)==$edit,'R09 subsequent builder edits retain all customized values');

 // Force a real interleaving between settings validation and the atomic append.
 $other=new wpdb(DB_USER,DB_PASSWORD,DB_NAME,DB_HOST);
 $other->set_prefix($wpdb->prefix);
 $did=false;
 add_filter('query',function($q)use(&$did,$other,$id){
   global $wpdb;
   if(!$did&&str_starts_with($q,"UPDATE `$wpdb->postmeta` m INNER JOIN")){
     $did=true;
     $first=$wpdb;$wpdb=$other;
     try{$v=D::save($id,4,layout('concurrent edit'),'5.0.59',str_repeat('e',64));ok(!is_wp_error($v),'R09 concurrent builder committed');}
     finally{$wpdb=$first;}
   }
   return $q;
 });
 $result=D::saveProfile($id,4,$new['profile']);
 $current=D::find($id);
 ok($did&&err($result,'stale_revision')&&$current['revision']===5&&$current['profile']===$profile
   &&$current['layout']==layout('concurrent edit'),'R09 profile cannot overwrite a concurrent builder commit');
 $rows=explode("\n",$wpdb->get_var("SELECT meta_value FROM $wpdb->postmeta WHERE post_id=$id AND meta_key='_yt_news_draft_history_v1'"));
 ok(count($rows)===5&&(array)json_decode($rows[1])->profile===$new['profile']&&(array)json_decode($rows[2])->profile===$profile,
     'R09 previous revision retains its own frozen settings');
 """)
 test(r"""
 // Simulate a pre-profile history and exercise the real database read and append path.
 $legacy=D::create('Older issue',layout(),'5.0.59');
 $id=$legacy['id'];
 $where=['post_id'=>$id,'meta_key'=>'_yt_news_draft_history_v1'];
 $get=static function()use($id){global $wpdb;return $wpdb->get_var("SELECT meta_value FROM $wpdb->postmeta WHERE post_id=$id AND meta_key='_yt_news_draft_history_v1'");};
 $set=static function($data)use($where){global $wpdb;$wpdb->update($wpdb->postmeta,['meta_value'=>$data],$where);};
 unset($legacy['profile'],$legacy['profile_version']);
 $raw=json_encode($legacy);
 $set($raw);
 add_filter('locale',static fn()=>'nl_NL');
 ok(D::find($id)['profile']===P::defaults('Older issue')&&$get()===$raw,'R09 legacy defaults are stable and read-only');
 $current=D::save($id,1,layout('next'),'5.0.59');
 $history=$get();
 ok($current['profile']===P::defaults('Older issue')&&str_starts_with($history,$raw."\n")&&D::find($id)==$current,
    'R09 first legacy edit freezes the profile without rewriting history');
 $after=D::saveProfile($id,2,P::defaults('Changed','nl'));
 ok($after['revision']===3&&str_starts_with($get(),$history."\n")&&D::find($id)==$after,'R09 legacy profile is editable');
 foreach (['bad contrast'=>['profile'=>['accent'=>'#FFFFFF']+$current['profile']],
    'null profile'=>['profile'=>null],'unknown version'=>['profile_version'=>2]] as $label=>$bad) {
   $set($raw."\n".json_encode($bad+$current));
   ok(D::find($id)===null&&err(D::saveProfile($id,2,P::defaults('test')),'draft_unavailable'),'R09 damaged history blocked '.$label);
 }
 unset($after['profile'],$after['profile_version']);
 $set($history."\n".json_encode($after));
 ok(D::find($id)===null,'R09 missing settings after upgrade cannot reset a profile');
 """)
