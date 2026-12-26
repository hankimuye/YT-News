<?php
/** Private newsletter templates and public post snapshots on the disposable wizard site. */
declare(strict_types=1);
use YTNews\{Foundation,NewsletterAdmin,NewsletterArticles,NewsletterDrafts,NewsletterLayout,
    NewsletterRenderer,NewsletterTemplates,TemplateAdmin};
if (!defined('RC_ISOLATED') || !RC_ISOLATED || PHP_SAPI!=='cli' || function_exists('mail')
    || getenv('YT_NEWS_DISPOSABLE')!=='yes' || getenv('RC_WIZARD')!=='yes'
    || !str_starts_with($table_prefix,'wiz_') || WP_HOME!=='https://rc1.example.org'
    || $phase!=='wizard_templates') exit(2);
ini_set('display_errors','stderr');

function rc_template_screen(string $screen, array $query): string {
    global $work;
    $_GET=['page'=>'yt-news-newsletters','templates'=>$screen]+$query;
    ob_start();
    NewsletterAdmin::screen();
    $html=ob_get_clean();
    $_GET=[];
    if (getenv('RC_LIST_BROWSER')==='yes') file_put_contents($work.'/template-'.$screen.'.html',$html);
    return $html;
}

function rc_template_fields(string $html, bool $refresh=false): array {
    $tags=new WP_HTML_Tag_Processor($html);
    if (!($refresh ? $tags->next_tag('FORM') && $tags->get_attribute('id')==='yt-news-refresh-articles'
            : $tags->next_tag(['tag_name'=>'FORM','class_name'=>'ytn-template-form']))
        || strtolower((string)$tags->get_attribute('method'))!=='post'
        || $tags->get_attribute('action')!==admin_url('admin-post.php')) return [];
    $fields=[];
    while ($tags->next_tag(['tag_closers'=>'visit'])) {
        if ($tags->get_tag()==='FORM') break;
        if ($tags->get_tag()!=='INPUT' || $tags->get_attribute('type')!=='hidden') continue;
        $key=$tags->get_attribute('name');
        if (is_string($key) && !str_contains($key,'[')) $fields[$key]=(string)$tags->get_attribute('value');
    }
    return $fields;
}

class RcTemplateReply extends RuntimeException {}
function rc_template_submit(array $fields, bool $refresh=false): string {
    $die=static fn()=>static function($message,$title,$opts){
        throw new RcTemplateReply('rejected-'.($opts['response']??0));
    };
    $redirect=static function(string $url,int $status) use ($refresh,$fields) {
        if (!str_starts_with($url,WP_HOME.'/') || !in_array($status,[302,303],true)) {
            throw new RuntimeException('Unexpected template redirect');
        }
        parse_str((string)wp_parse_url($url,PHP_URL_QUERY),$args);
        if ($refresh) {
            $ok=$status===303 && ($args['preview']??null)===$fields['draft']
                && ($args['refreshed']??null)===(string)((int)$fields['revision']+1);
            throw new RcTemplateReply($ok?'refreshed':'other');
        }
        if (isset($args['yt_news_editor'],$args['yt_news_guard'])) throw new RcTemplateReply('editor');
        if ($url===NewsletterAdmin::url()) throw new RcTemplateReply('newsletters');
        throw new RcTemplateReply(in_array($args['templates']??'',['use','library'],true)?'saved':'other');
    };
    add_filter('wp_die_handler',$die);
    add_filter('wp_redirect',$redirect,10,2);
    $_SERVER['REQUEST_METHOD']='POST';
    $_REQUEST=$_POST=wp_slash($fields);
    try {
        do_action($refresh?'admin_post_yt_news_refresh_articles':'admin_post_yt_news_template');
        return 'none';
    } catch (RcTemplateReply $r) {
        return $r->getMessage();
    } finally {
        remove_filter('wp_die_handler',$die);
        remove_filter('wp_redirect',$redirect);
        $_SERVER['REQUEST_METHOD']='GET';
        $_GET=$_POST=$_REQUEST=[];
    }
}

$sourceId=(int)$wpdb->get_var("SELECT ID FROM {$wpdb->posts} WHERE post_type='yt_news_draft'");
$source=NewsletterDrafts::find($sourceId);
rc_check('Templates start empty alongside the private wizard draft',NewsletterTemplates::all()===[] && is_array($source)
    && NewsletterDrafts::count()===1 && has_action('admin_post_yt_news_template') && !has_action('admin_post_nopriv_yt_news_template'));
$theme=$source['theme'];
$category=(int)wp_insert_term('Weekly selection','category')['term_id'];
$tag=(int)wp_insert_term('Editor choice','post_tag')['term_id'];
$article=static function(string $title,int $day,string $status='publish',string $password='',bool $tagged=true) use($category,$tag): int {
    $postId=wp_insert_post(['post_type'=>'post','post_status'=>$status,'post_title'=>$title,
        'post_excerpt'=>'Summary '.$day,'post_content'=>'<p>Article body</p>','post_password'=>$password,
        'post_date'=>sprintf('2020-05-%02d 12:00:00',$day),'post_category'=>[$category]],true);
    if (is_wp_error($postId) || !$postId || ($tagged && is_wp_error(wp_set_post_terms($postId,[$tag],'post_tag')))) {
        throw new RuntimeException('Synthetic article creation failed');
    }
    return $postId;
};
$older=$article('Oldest story',1);
$newer=$article('Recent story',2);
$archive=$article('Archive choice',3,'publish','',false);
$hidden=[$article('Private story',4,'private'),$article('Draft story',5,'draft'),$article('Protected story',6,'publish','test')];
$latest=['mode'=>'latest','ids'=>[],'category'=>$category,'tag'=>$tag,'count'=>2,'columns'=>2,'heading'=>'News',
    'position'=>1,'date'=>true,'image'=>true,'excerpt'=>true,'button'=>true,'label'=>'Read more'];
$manual=['mode'=>'manual','ids'=>[$older,$archive],'category'=>0,'tag'=>0,'columns'=>1,'heading'=>'Archive']+$latest;
$posts=NewsletterArticles::resolve($latest);
rc_check('Latest eligible stories match category and tag in descending date order',
    is_array($posts) && array_column($posts,'id')===[$newer,$older]);
$picks=NewsletterArticles::resolve($manual);
rc_check('Handpicked archive stories keep the selected order',is_array($picks) && array_column($picks,'id')===[$older,$archive]);
foreach ($hidden as $index=>$id) {
    $denied=NewsletterArticles::resolve(['ids'=>[$id]]+$manual);
    rc_check('Private, draft or password-protected content unavailable '.($index+1),is_wp_error($denied) || $denied===[]);
}

$fields=rc_template_fields(rc_template_screen('save',['draft'=>(string)$sourceId]));
rc_check('Save template form uses a private administrator action',($fields['action']??'')==='yt_news_template' && !empty($fields['_wpnonce']));
$wire=['ids'=>'']+$latest;
$wire=array_map('strval',$wire);
$request=['name'=>'Weekly issue','task'=>'save','rules'=>[$wire]]+$fields;
rc_check('Invalid template nonce is rejected before saving',rc_template_submit(['_wpnonce'=>'bad']+$request)==='rejected-403'
    && NewsletterTemplates::all()===[]);
rc_check('Template saved through the newsletter screen',rc_template_submit($request)==='saved' && count(NewsletterTemplates::all())===1);
$template=array_values(NewsletterTemplates::all())[0];
$key=$template['id'];
$revision=$template['revision'];
$template=NewsletterTemplates::find($key);
$use=rc_template_fields(rc_template_screen('use',['template'=>$key]));
rc_check('Saved layout and selection rules reopen independently',
    is_array($template) && $template['name']==='Weekly issue' && $template['theme']===$theme && count($template['rules'])===1
    && !empty($use['_wpnonce']) && !empty($use['stamp']));
$create=['task'=>'create','title'=>'Second weekly issue','rules'=>[$wire]]+$use;
wp_set_current_user(0);
rc_check('Signed-out visitors cannot read a private template or submit its review',
    NewsletterTemplates::all()===[] && NewsletterTemplates::find($key)===null && rc_template_submit($create)==='rejected-403');
wp_set_current_user(1);
$mixed=TemplateAdmin::compose($template,[$latest,['ids'=>[$archive]]+$manual]);
rc_check('One issue can contain a recent selection and a handpicked archive entry',
    is_array($mixed) && $mixed['groups'][1][0]['id']===$archive && count($mixed['layout']->children)===3);
rc_check('Duplicate selections across groups require review',is_wp_error(TemplateAdmin::compose($template,[$latest,$manual])));
$first=TemplateAdmin::compose($template,$template['rules']);
rc_check('First review produces an editable email layout',is_array($first) && $use['stamp']===$first['stamp']
    && NewsletterLayout::issue($first['layout'],$theme)==='');
$one=NewsletterDrafts::create('First weekly issue',$first['layout'],$theme);
rc_check('Using a template creates an independent private issue',is_array($one) && $one['id']!==$sourceId && get_post_status($one['id'])==='private');
$before=NewsletterRenderer::render($one,[])['artifact'];
rc_check('Email rendering accepts this two-column issue',$before instanceof YTNews\EmailArtifact);
rc_check('Short excerpts stay intact in both message formats',str_contains($before->text,'Summary 2') && str_contains($before->html,'Summary 2'));
rc_check('Original permalink retained in the HTML issue',str_contains(html_entity_decode($before->html,ENT_QUOTES|ENT_HTML5,'UTF-8'),'href="'.get_permalink($newer).'"'));
rc_check('Both message formats include ordered stories, excerpts and original links',$before
    && str_contains($before->text,'Recent story') && str_contains($before->text,'Oldest story')
    && strpos($before->text,'Recent story')<strpos($before->text,'Oldest story')
    && str_contains($before->html,'Summary 2')
    && str_contains(html_entity_decode($before->html,ENT_QUOTES|ENT_HTML5,'UTF-8'),'href="'.get_permalink($newer).'"')
    && str_contains($before->text,get_permalink($older)) && !str_contains($before->text,'Protected story'));

$added=$article('Newly published story',7);
rc_check('A stale review cannot create a draft after another article is published',
    rc_template_submit($create)==='rejected-409' && NewsletterDrafts::count()===2);
$second=TemplateAdmin::compose(NewsletterTemplates::find($key),$template['rules']);
rc_check('New matching post changes the review and never rewrites the saved issue',is_array($second)
    && $first['stamp']!==$second['stamp'] && NewsletterRenderer::render(NewsletterDrafts::find($one['id']),[])['artifact']->digest===$before->digest);
$fresh=['task'=>'create','title'=>'Second weekly issue','rules'=>[$wire]]+rc_template_fields(rc_template_screen('use',['template'=>$key]));
rc_check('Reviewed articles create a private draft through the administrator action',
    in_array(rc_template_submit($fresh),['editor','newsletters'],true) && NewsletterDrafts::count()===3);
rc_check('Replaying creation cannot duplicate an issue',rc_template_submit($fresh)==='rejected-409' && NewsletterDrafts::count()===3);
$two=NewsletterDrafts::find((int)$wpdb->get_var("SELECT MAX(ID) FROM {$wpdb->posts} WHERE post_type='yt_news_draft'"));
rc_check('Second issue has its own identity and the latest posts',is_array($two) && $two['id']!==$one['id'] && NewsletterDrafts::count()===3
    && $two['title']==='Second weekly issue' && get_post_status($two['id'])==='private'
    && str_contains(NewsletterRenderer::render($two,[])['artifact']->text,'Newly published story')
    && !str_contains(NewsletterRenderer::render($two,[])['artifact']->text,'Oldest story'));
$changed=NewsletterTemplates::save('Revised weekly issue',$source['layout'],$theme,[$manual],$key,$revision);
rc_check('Template update preserves identity and changes revision',is_array($changed) && $changed['id']===$key
    && $changed['revision']!==$revision && count(NewsletterTemplates::all())===1);
rc_check('An old template revision cannot overwrite or delete the current one',
    is_wp_error(NewsletterTemplates::save('Stale edit',$source['layout'],$theme,[$latest],$key,$revision))
    && !NewsletterTemplates::remove($key,$revision) && NewsletterTemplates::find($key)['name']==='Revised weekly issue');
rc_check('Deleting the template preserves both issues and their source',NewsletterTemplates::remove($key,$changed['revision'])
    && NewsletterTemplates::find($key)===null && NewsletterTemplates::all()===[]
    && $source==NewsletterDrafts::find($sourceId) && $one==NewsletterDrafts::find($one['id']) && $two==NewsletterDrafts::find($two['id']));
rc_check('Template workflow leaves subscriber and delivery state alone',$s->subscriber_count()===0
    && get_option(Foundation::STATE)['dispatch_inhibited']===true && $GLOBALS['rc_mail_attempts']===0);

// Use a disposable Media Library attachment to exercise the real image path.
rc_check('Title lookup omits protected posts and finds the archive article',
    array_keys(NewsletterArticles::search('Archive choice'))===[$archive] && !NewsletterArticles::search('Protected story'));
$deny=static fn(bool $public,int $id): bool => $id!==$archive && $public;
add_filter('yt_news_article_public',$deny,10,2);
rc_check('A membership filter can veto an otherwise published post',
    is_wp_error(NewsletterArticles::resolve(['ids'=>[$archive]]+$manual)) && !NewsletterArticles::search('Archive choice'));
remove_filter('yt_news_article_public',$deny,10);
wp_update_post(['ID'=>$archive,'post_excerpt'=>str_repeat('Zeeën en eilanden. ',25)]);
$long=NewsletterArticles::resolve(['ids'=>[$archive]]+$manual);
rc_check('Long Unicode excerpts end on a word boundary within 240 characters',
    is_array($long) && str_ends_with($long[0]['excerpt'],'…') && mb_strlen($long[0]['excerpt'])<=240
    && mb_strlen($long[0]['excerpt'])>200);
wp_update_post(['ID'=>$archive,'post_excerpt'=>'','post_content'=>'[archive_private]']);
$empty=NewsletterArticles::resolve(['ids'=>[$archive]]+$manual);
rc_check('Shortcode-only content is never used as a fallback excerpt',is_array($empty) && $empty[0]['excerpt']==='');
$chunk=static fn(string $tag,string $data): string => pack('N',strlen($data)).$tag.$data.pack('N',crc32($tag.$data));
$bytes="\x89PNG\r\n\x1a\n".$chunk('IHDR',pack('NNCCCCC',48,32,8,2,0,0,0))
    .$chunk('IDAT',gzcompress(str_repeat("\x00".str_repeat("\x32\x65\xa4",48),32))).$chunk('IEND','');
$upload=wp_upload_bits('weekly-article.png',null,$bytes);
rc_check('Disposable featured image created in the isolated uploads directory',!$upload['error'] && is_file($upload['file']));
$photo=wp_insert_attachment(['post_mime_type'=>'image/png','post_title'=>'Weekly image','post_status'=>'inherit'],$upload['file'],$archive);
update_post_meta($photo,'_wp_attachment_metadata',['file'=>_wp_relative_upload_path($upload['file']),'width'=>48,'height'=>32]);
update_post_meta($photo,'_wp_attachment_image_alt','Harbour at sunrise');
update_post_meta($archive,'_thumbnail_id',$photo);
$picture=NewsletterArticles::resolve(['ids'=>[$archive]]+$manual);
rc_check('A qualified featured image includes alt text and a link to the original post',
    is_array($picture) && ($picture[0]['image']->props->image_alt??'')==='Harbour at sunrise'
    && $picture[0]['image']->props->link===get_permalink($archive));
$withImage=TemplateAdmin::compose($template,[['ids'=>[$archive]]+$manual]);
$assets=is_array($withImage)?YTNews\NewsletterMedia::inspect($withImage['layout'])['images']:[];
$demo=$one;
$demo['layout']=$withImage['layout']??null;
$rendered=NewsletterRenderer::render($demo,$assets)['artifact'];
rc_check('Email image and plain text fallback both survive article rendering',count($assets)===1 && $rendered
    && str_contains($rendered->html,'Harbour at sunrise') && str_contains($rendered->text,'Harbour at sunrise'));

require __DIR__.'/article-refresh.php';
