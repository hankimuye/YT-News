"""Storage-level checks, including a real two-connection write conflict."""
import sys
from harness import Site
after=r"""use YTNews\NewsletterDrafts as D;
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
 $raw=$wpdb->get_var("SELECT meta_value FROM $wpdb->postmeta WHERE post_id=$id AND meta_key='_yt_news_draft_history_v1'");
 $rows=explode("\n",$raw);
 ok(count($rows)===100 && json_decode($rows[0])->title==='Nieuws% ABC e&apos; 💌' && json_decode($rows[2])->layout==layout('contender'),'earlier records remain unmodified');
 $wpdb->insert($wpdb->postmeta,['post_id'=>$id,'meta_key'=>'_yt_news_draft_history_v1','meta_value'=>$raw]);
 ok(!D::find($id)&&err(D::save($id,100,layout(),$v),'draft_unavailable'),'duplicate metadata blocked');
 """)
