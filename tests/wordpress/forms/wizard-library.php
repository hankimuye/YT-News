<?php
/** Signed editor AJAX contracts on the disposable wizard site, without the theme's JavaScript. */
declare(strict_types=1);
use YTNews\{Foundation,NewsletterArticles,NewsletterDrafts,NewsletterEditor,NewsletterEditorLibrary,NewsletterLayout,
    NewsletterMedia,NewsletterRenderer,NewsletterTemplates};
if (!defined('RC_ISOLATED') || !RC_ISOLATED || PHP_SAPI!=='cli' || function_exists('mail')
    || getenv('YT_NEWS_DISPOSABLE')!=='yes' || getenv('RC_WIZARD')!=='yes'
    || !str_starts_with($table_prefix,'wiz_') || WP_HOME!=='https://rc1.example.org'
    || $phase!=='wizard_library' || !is_admin() || !wp_doing_ajax()) exit(2);
ini_set('display_errors','stderr');

class RcLibraryReply extends RuntimeException {}

/** Capture the two WP termination paths. JSON sets status_header, denials pass a response to wp_die. */
function rc_library_request(array $query, string $method='GET', ?string $token=null): array {
    $status=200;
    $capture=static function($line,$code) use (&$status) {
        $status=(int)$code;
        return $line;
    };
    $die=static function() use (&$status) {
        return static function($message,$title,$args) use (&$status) {
            throw new RcLibraryReply('',(int)($args['response']??$status));
        };
    };
    $_SERVER['REQUEST_METHOD']=$method;
    $_SERVER['HTTP_X_XSRF_TOKEN']=$token??wp_create_nonce();
    $_SERVER['CONTENT_TYPE']='application/json';
    $_GET=$_REQUEST=wp_slash($query);
    $_POST=[];
    add_filter('status_header',$capture,10,2);
    add_filter('wp_die_ajax_handler',$die,PHP_INT_MAX);
    ob_start();
    try {
        NewsletterEditor::route();
        do_action('wp_ajax_yt_news_builder');
        throw new RuntimeException('Editor did not return an AJAX response');
    } catch (RcLibraryReply $reply) {
        $body=ob_get_contents();
        return [$reply->getCode(),$body===''?null:json_decode($body,false,32,JSON_THROW_ON_ERROR)];
    } finally {
        ob_end_clean();
        remove_filter('status_header',$capture);
        remove_filter('wp_die_ajax_handler',$die,PHP_INT_MAX);
        $_GET=$_REQUEST=$_POST=[];
        unset($_SERVER['HTTP_X_XSRF_TOKEN'],$_SERVER['CONTENT_TYPE']);
        $_SERVER['REQUEST_METHOD']='GET';
    }
}

function rc_library_get(array $query): object {
    [$status,$body]=rc_library_request($query);
    if ($status!==200 || !$body instanceof stdClass) throw new RuntimeException('Expected an editor JSON object');
    return $body;
}

function rc_library_denied(array $query, string $method='GET', ?string $token=null): bool {
    [$status,$body]=rc_library_request($query,$method,$token);
    return $status>=400 && $status<500 && $body===null;
}

wp_set_current_user(1);
$sourceId=(int)$wpdb->get_var("SELECT MIN(ID) FROM {$wpdb->posts} WHERE post_type='yt_news_draft'");
$source=NewsletterDrafts::find($sourceId);
rc_check('Editor AJAX is authenticated and bound to the existing private wizard draft',
    has_action('wp_ajax_yt_news_builder') && !has_action('wp_ajax_nopriv_yt_news_builder')
    && is_array($source) && get_post_status($sourceId)==='private' && NewsletterTemplates::all()===[]);
$theme=$source['theme'];
$count=NewsletterDrafts::count();
$ticket=$sourceId.'.'.$source['revision'].'.'.bin2hex(random_bytes(16));
$signed=['action'=>'yt_news_builder','yt_news_editor'=>$ticket,
    'yt_news_guard'=>wp_create_nonce('yt_news_draft_'.$ticket.'_save')];
$library=['yootheme'=>'builder/library']+$signed;
$articles=['yootheme'=>'yt-news/articles']+$signed;
$search=['q'=>'Archive choice']+$articles;

$fields=new ReflectionMethod(NewsletterEditor::class,'fields');
$section=$fields->invoke(null,['name'=>'section','fields'=>[]]);
$column=$fields->invoke(null,['name'=>'column','fields'=>[]]);
rc_check('Only the section presents the article control in its default fieldset',
    ($section['fields']['yt_news_article']['type']??'')==='yt-news-article'
    && ($section['fieldset']['default']['fields']??null)===['yt_news_article']
    && !isset($column['fields']['yt_news_article']));
ob_start();
NewsletterEditorLibrary::assets(add_query_arg($signed,admin_url('admin-ajax.php')));
$markup=ob_get_clean();
$tags=new WP_HTML_Tag_Processor($markup);
$config=null;
while ($tags->next_tag('SCRIPT')) {
    if ($tags->get_attribute('id')!=='yt-news-articles-config') continue;
    if ($config!==null || $tags->get_attribute('type')!=='application/json') throw new RuntimeException('Invalid editor config tag');
    $config=json_decode($tags->get_modifiable_text(),true,16,JSON_THROW_ON_ERROR);
}
$url=$config['url']??'';
parse_str((string)wp_parse_url($url,PHP_URL_QUERY),$args);
rc_check('Picker settings contain the signed local endpoint and labels without preloading post content',
    str_starts_with($url,admin_url('admin-ajax.php').'?') && $args==$articles
    && wp_verify_nonce($config['nonce']??'') && !empty($config['labels']['insert']) && !empty($config['labels']['search'])
    && !preg_match('/Archive choice|Private story|Protected story|Summary 1|Harbour at sunrise/i',$markup));
rc_check('Save Layout has a separate signed destination and localized draft feedback',
    ($config['templateUrl']??'')===add_query_arg('yootheme','yt-news/template',$url)
    && !empty($config['template']['save']) && !empty($config['template']['conflict'])
    && !empty($config['template']['invalid']) && substr_count($markup,'/assets/editor-template.js')===1);
rc_check('An empty private library is a JSON object',(array)rc_library_get($library)===[]);

$posts=$wpdb->get_results("SELECT ID,post_title FROM {$wpdb->posts} WHERE post_type='post'");
$ids=array_map('intval',array_column($posts,'ID','post_title'));
$archive=$ids['Archive choice'];
$old=$ids['Oldest story'];
$rule=['mode'=>'manual','ids'=>[$old],'category'=>0,'tag'=>0,'count'=>1,'columns'=>1,'heading'=>'Past issues',
    'position'=>1,'date'=>true,'image'=>false,'excerpt'=>true,'button'=>true,'label'=>'Read more'];
$base=NewsletterTemplates::save('Simple edition',$source['layout'],$theme,[]);
$weekly=NewsletterTemplates::save('Weekly collection',$source['layout'],$theme,[$rule]);
$blocked=NewsletterTemplates::save('Unavailable collection',$source['layout'],$theme,[['ids'=>[$ids['Private story']]]+$rule]);
rc_check('Saved a plain layout, a usable selection and one with an unavailable article',
    is_array($base) && is_array($weekly) && is_array($blocked));
$baseKey='yt-news-template-'.$base['id'];
$weeklyKey='yt-news-template-'.$weekly['id'];
$entries=rc_library_get($library);
rc_check('My Layouts exposes only complete private templates under stable identifiers',
    count((array)$entries)===2 && isset($entries->$baseKey,$entries->$weeklyKey)
    && $entries->$baseKey->children==$source['layout']->children);
foreach ([$baseKey=>$base,$weeklyKey=>$weekly] as $key=>$template) {
    $node=$entries->$key;
    rc_check('Library entry is a named layout with no private rule or revision data',
        preg_match('/^yt-news-template-[a-f0-9]{32}$/D',$key)===1 && is_string($node->name??null)
        && str_contains($node->name,$template['name']) && $node->version===$theme
        && NewsletterLayout::valid($node,$theme) && NewsletterMedia::issue($node)==='');
}
$layout=clone $entries->$weeklyKey;
unset($layout->name);
rc_check('Article rules resolve into editable native sections before selection',count($layout->children)===2
    && str_contains(wp_json_encode($layout),'Oldest story') && str_contains(wp_json_encode($layout),'Summary 1'));
rc_check('Save and delete cannot mutate a template through the builder',
    rc_library_denied(['id'=>$weeklyKey]+$library,'POST') && rc_library_denied(['id'=>$weeklyKey]+$library,'DELETE')
    && NewsletterTemplates::find($weekly['id'])==$weekly && rc_library_get($library)==$entries);

[$status,$results]=rc_library_request(['q'=>'Archive choice']+$args,'GET',$config['nonce']);
rc_check('Search returns just the matching public post ID and title via the rendered picker credentials',
    $status===200 && isset($results->items) && count($results->items)===1
    && $results->items[0]->id===$archive && $results->items[0]->title==='Archive choice'
    && count((array)$results->items[0])===2 && count((array)$results)===1);
$flags=['image'=>'1','date'=>'1','excerpt'=>'1','button'=>'1'];
$pick=['id'=>(string)$archive]+$flags+$articles;
$recent=array_column(rc_library_get(['q'=>'']+$articles)->items,'id');
rc_check('Blank search lists recent public articles in order',
    in_array($archive,$recent,true) && in_array($old,$recent,true)
    && array_search($archive,$recent,true)<array_search($old,$recent,true)
    && !array_intersect($recent,[$ids['Private story'],$ids['Draft story'],$ids['Protected story']]));
foreach (['Private story','Draft story','Protected story'] as $title) {
    rc_check('Unavailable post excluded from search and insertion for '.$title,
        rc_library_get(['q'=>$title]+$articles)->items===[]
        && rc_library_denied(['id'=>(string)$ids[$title]]+$pick));
}
$deny=static fn(bool $allow,int $id): bool => $allow && $id!==$archive;
add_filter('yt_news_article_public',$deny,10,2);
rc_check('Site visibility veto applies again at insertion time',
    rc_library_get($search)->items===[] && rc_library_denied($pick));
remove_filter('yt_news_article_public',$deny);
foreach ([['q'=>['Archive']]+$articles,['q'=>str_repeat('x',257)]+$articles,['q'=>'Archive']+$pick,
          ['q'=>"Archive\nchoice"]+$articles,['id'=>(string)$archive]+$articles,
          ['id'=>'0']+$pick,['id'=>['1']]+$pick,['id'=>(string)$sourceId]+$pick,
          ['image'=>'2']+$pick,['date'=>['0']]+$pick] as $i=>$bad) {
    rc_check('Malformed or unsuitable article request rejected '.($i+1),rc_library_denied($bad));
}
foreach ([$library,$search,$pick] as $i=>$request) {
    rc_check('Editor ticket and XSRF header both required '.($i+1),
        rc_library_denied(['yt_news_guard'=>'bad']+$request)
        && rc_library_denied(['yt_news_guard'=>wp_create_nonce('yt_news_draft_'.$ticket)]+$request)
        && rc_library_denied($request,'GET','bad'));
}
rc_check('Article endpoint is read only',rc_library_denied($search,'POST') && rc_library_denied($pick,'DELETE'));
$revoke=static function(array $caps): array { unset($caps['edit_theme_options']); return $caps; };
add_filter('user_has_cap',$revoke);
rc_check('Valid credentials stop working when the administrator loses editing access',
    rc_library_denied($library) && rc_library_denied($search) && rc_library_denied($pick));
remove_filter('user_has_cap',$revoke);
wp_set_current_user(0);
rc_check('Signed-out visitors cannot use the editor routes',rc_library_denied($library) && rc_library_denied($search));
wp_set_current_user(1);

$missing=rc_library_get(['id'=>(string)$old]+$pick);
rc_check('A requested but absent featured image is reported without replacing the article',
    $missing->missingImage===true && str_contains(wp_json_encode($missing->section),'Oldest story'));
wp_update_post(['ID'=>$archive,'post_excerpt'=>'A day by the sea']);
$minimal=rc_library_get(array_fill_keys(array_keys($flags),'0')+$pick);
$items=$minimal->section->children[0]->children[0]->children;
rc_check('Turning off all optional parts keeps only a linked headline',
    $minimal->missingImage===false && count($items)===1 && $items[0]->type==='headline'
    && $items[0]->props->link===get_permalink($archive));
$full=rc_library_get($pick);
$section=$full->section;
$items=$section->children[0]->children[0]->children;
rc_check('Full insert returns one ordinary section with a qualified photo, date, excerpt and button',
    count((array)$full)===2 && $full->missingImage===false && $section->type==='section'
    && !property_exists($section,'version') && !property_exists($section,'name')
    && array_column($items,'type')===['image','headline','text','text','button']
    && $items[0]->props->image_alt==='Harbour at sunrise' && $items[1]->props->link===get_permalink($archive)
    && str_contains($items[2]->props->content,get_the_date('',$archive))
    && str_contains($items[3]->props->content,'A day by the sea')
    && $items[4]->children[0]->props->link===get_permalink($archive));
$layout->children[]=$section;
$media=NewsletterMedia::inspect($layout);
rc_check('The selected template and extra article validate together before a draft save',
    NewsletterLayout::valid($layout,$theme) && $media['issue']==='' && count($media['images'])===1
    && NewsletterDrafts::find($sourceId)==$source);
$saved=NewsletterDrafts::save($sourceId,$source['revision'],$layout,$theme,hash('sha256',$ticket));
rc_check('Save appends one private draft revision',is_array($saved) && $saved['revision']===$source['revision']+1
    && $saved==NewsletterDrafts::find($sourceId) && get_post_status($sourceId)==='private');
$refs=NewsletterArticles::references($saved['layout']);
rc_check('Library and picker both retain article references on save',
    array_column($refs,'id')===[$old,$archive] && NewsletterArticles::checkReferences($refs)===true);
$before=NewsletterRenderer::render($saved,$media['images'])['artifact'];
rc_check('HTML and plain text contain both articles, excerpts, alt text and original links',
    $before instanceof YTNews\EmailArtifact
    && array_reduce(['Oldest story','Summary 1','Archive choice','A day by the sea','Harbour at sunrise',
        get_permalink($old),get_permalink($archive)],static fn(bool $ok,string $copy): bool =>
        $ok && str_contains(html_entity_decode($before->html,ENT_QUOTES|ENT_HTML5,'UTF-8'),$copy)
            && str_contains($before->text,$copy),true));
wp_update_post(['ID'=>$old,'post_status'=>'draft']);
wp_update_post(['ID'=>$archive,'post_excerpt'=>'A different day']);
$after=NewsletterRenderer::render(NewsletterDrafts::find($sourceId),$media['images'])['artifact'];
rc_check('The same editor sees fresh availability but an existing issue stays unchanged',
    array_keys((array)rc_library_get($library))===[$baseKey]
    && str_contains(wp_json_encode(rc_library_get($pick)->section),'A different day')
    && $after && $after->digest===$before->digest);
rc_check('Removing an article from publication blocks approval and refresh without altering the saved email',
    is_wp_error(NewsletterArticles::checkReferences($refs)) && is_wp_error(NewsletterArticles::refresh($saved['layout']))
    && NewsletterDrafts::find($sourceId)==$saved);
$stale=$sourceId.'.'.$source['revision'].'.'.bin2hex(random_bytes(16));
$other=['yt_news_editor'=>$stale,'yt_news_guard'=>wp_create_nonce('yt_news_draft_'.$stale.'_save')];
rc_check('A different editor with a stale signed revision must reopen the draft',
    rc_library_request($other+$library)[0]===409 && rc_library_request($other+$search)[0]===409);
foreach ([$blocked,$weekly,$base] as $template) {
    if (!NewsletterTemplates::remove($template['id'],$template['revision'])) throw new RuntimeException('Fixture template cleanup failed');
}
rc_check('No extra drafts, template records, subscribers or delivery activity remain',
    NewsletterTemplates::all()===[] && NewsletterDrafts::count()===$count && $s->subscriber_count()===0
    && get_option(Foundation::STATE)['dispatch_inhibited']===true && $GLOBALS['rc_mail_attempts']===0);
