<?php
/** Prepare and verify real editor POSTs using only the isolated wizard site's synthetic data. */
declare(strict_types=1);
use YTNews\{Foundation,NewsletterArticles,NewsletterDrafts,NewsletterEditor,NewsletterLayout,NewsletterMedia,NewsletterRenderer,NewsletterTemplates};
if (!defined('RC_ISOLATED') || !RC_ISOLATED || PHP_SAPI!=='cli' || function_exists('mail')
    || getenv('YT_NEWS_DISPOSABLE')!=='yes' || getenv('RC_WIZARD')!=='yes' || !$stub
    || !str_starts_with($table_prefix,'wiz_') || WP_HOME!=='https://rc1.example.org'
    || get_current_user_id()!==1 || !NewsletterEditor::allowed()) exit(2);

function rc_editor_store(string $name, array $data): void {
    global $work;
    $path=$work.'/'.$name.'.json';
    if (file_put_contents($path,json_encode($data,JSON_THROW_ON_ERROR))===false || !chmod($path,0600))
        throw new RuntimeException('Could not store private editor state');
}

function rc_editor_session(array $record): void {
    // Issue an actual WordPress cookie pair. Both nonces use the same newly created session.
    $expires=time()+600;
    $token=WP_Session_Tokens::get_instance(1)->create($expires);
    $auth=wp_generate_auth_cookie(1,$expires,'secure_auth',$token);
    $logged=wp_generate_auth_cookie(1,$expires,'logged_in',$token);
    $_COOKIE[LOGGED_IN_COOKIE]=$logged;
    $ticket=$record['id'].'.'.$record['revision'].'.'.bin2hex(random_bytes(16));
    rc_editor_store('editor-session',[
        'cookie'=>SECURE_AUTH_COOKIE.'='.$auth.'; '.LOGGED_IN_COOKIE.'='.$logged,
        'nonce'=>wp_create_nonce(), 'ticket'=>$ticket, 'guard'=>wp_create_nonce('yt_news_draft_'.$ticket.'_save'),
        'id'=>$record['id'], 'collision'=>(new ReflectionMethod(NewsletterEditor::class,'collision'))->invoke(null,$record),
    ]);
}

if ($phase==='wizard_editor_prepare') {
    $draft=NewsletterDrafts::find((int)$wpdb->get_var("SELECT MAX(ID) FROM {$wpdb->posts} WHERE post_type='yt_news_draft'"));
    $recent=(int)$wpdb->get_var("SELECT ID FROM {$wpdb->posts} WHERE post_type='post' AND post_title='Recent story'");
    $archive=(int)$wpdb->get_var("SELECT ID FROM {$wpdb->posts} WHERE post_type='post' AND post_title='Archive choice'");
    rc_check('Editor starts with a disposable private draft and two distinct public stories',
        $draft && get_post_status($draft['id'])==='private' && NewsletterTemplates::all()===[]
        && $recent && $archive && $recent!==$archive && get_post_status($recent)==='publish' && get_post_status($archive)==='publish');
    $rule=['mode'=>'manual','ids'=>[$recent],'position'=>1,'columns'=>1,'heading'=>'Editor selection',
        'image'=>false,'excerpt'=>true,'date'=>true,'button'=>true,'label'=>'Read more'];
    $seed=NewsletterTemplates::save('Editor base',NewsletterLayout::sample($draft['theme']),$draft['theme'],[$rule]);
    rc_check('Seed template has one public selection',is_array($seed));
    rc_editor_store('editor-state',['id'=>$draft['id'],'revision'=>$draft['revision'],'original'=>hash('sha256',serialize($draft)),
        'count'=>NewsletterDrafts::count(),'seed'=>$seed['id'],'seedRevision'=>$seed['revision'],
        'recent'=>get_permalink($recent),'archive'=>get_permalink($archive)]);
    rc_editor_session($draft);
    return;
}

$state=json_decode(file_get_contents($work.'/editor-state.json'),true,32,JSON_THROW_ON_ERROR);
$draft=NewsletterDrafts::find($state['id']);
$expected=json_decode(file_get_contents($work.'/editor-expected.json'),false,32,JSON_THROW_ON_ERROR);
$seed=NewsletterTemplates::find($state['seed']);
$template=NewsletterTemplates::find($expected->id);
rc_check('Only the original template and one new rule-free static layout are stored',
    count(NewsletterTemplates::all())===2 && $seed && $seed['revision']===$state['seedRevision']
    && $template && $template['name']==='Morning archive' && $template['rules']===[]
    && $template['layout']==$expected->template && $template['theme']===$draft['theme']);
$media=NewsletterMedia::inspect($expected->draft);
rc_check('The edited design contains one qualified local image and ordinary newsletter sections',
    NewsletterLayout::valid($expected->draft,$draft['theme']) && $media['issue']==='' && count($media['images'])===1
    && count($expected->draft->children)===3);
if ($phase==='wizard_editor_review') {
    rc_check('Saving a layout in the editor does not save the active draft',
        hash('sha256',serialize($draft))===$state['original'] && NewsletterDrafts::count()===$state['count']);
    $preview=$draft;
    $preview['layout']=$expected->draft;
    $preview['revision']+=2;
    $artifact=NewsletterRenderer::render($preview,$media['images'])['artifact'];
    rc_check('Edited design can be rendered before the page request',$artifact instanceof YTNews\EmailArtifact);
    rc_editor_store('editor-state',$state+['images'=>$media['images'],'digest'=>$artifact->digest,
        'templateRevision'=>$template['revision']]);
    rc_editor_session($draft);
    return;
}

rc_check('A new WordPress request reopens the second revision with the edited headline',
    $phase==='wizard_editor_reopen' && $draft['revision']===$state['revision']+2
    && $draft['layout']==$expected->draft && get_post_status($draft['id'])==='private'
    && $template['revision']===$state['templateRevision'] && $template['layout']!=$draft['layout']);
$refs=NewsletterArticles::references($draft['layout']);
$review=NewsletterArticles::refresh($draft['layout']);
rc_check('Opening a new editor session preserves links and manual edits when the sources have not changed',
    array_column($refs,'url')===[$state['recent'],$state['archive']] && NewsletterArticles::checkReferences($refs)===true
    && is_array($review) && $review['changes']===[] && $review['layout']==$draft['layout']);
wp_update_post(['ID'=>$refs[1]['id'],'post_excerpt'=>'New archive summary']);
$review=NewsletterArticles::refresh($draft['layout']);
rc_check('Refresh shows the edited heading alongside the proposed replacement without changing the saved copy',
    is_array($review) && count($review['changes'])===1
    && str_contains(implode(' ',array_column($review['changes'],'before')),'Edited harbour edition')
    && str_contains(implode(' ',array_column($review['changes'],'after')),'Archive choice')
    && str_contains(implode(' ',array_column($review['changes'],'after')),'New archive summary')
    && NewsletterDrafts::find($draft['id'])==$draft);
$reloaded=NewsletterMedia::inspect($draft['layout']);
rc_check('Reopening independently resolves the same full-size media and digest',
    $reloaded['issue']==='' && $reloaded['images']===$state['images'] && NewsletterMedia::unchanged($state['images']));
$artifact=NewsletterRenderer::render($draft,$reloaded['images'])['artifact'];
rc_check('Saved HTML and plain text match the reviewed versions including both articles and the new headline',
    $artifact && $artifact->digest===$state['digest']
    && array_reduce(['Recent story','Summary 2','Edited harbour edition','Harbour at sunrise',$state['recent'],$state['archive']],
        static fn(bool $ok,string $piece): bool => $ok && str_contains($artifact->text,$piece)
        && str_contains(html_entity_decode($artifact->html,ENT_QUOTES|ENT_HTML5,'UTF-8'),$piece),true)
    && !str_contains($artifact->text,'Archive choice') && !str_contains($artifact->html,'Archive choice'));
WP_Session_Tokens::get_instance(1)->destroy_all();
rc_check('Loopback sessions and template fixtures cleared with subscribers and delivery untouched',
    NewsletterTemplates::remove($template['id'],$template['revision'])
    && NewsletterTemplates::remove($seed['id'],$seed['revision']) && NewsletterTemplates::all()===[]
    && NewsletterDrafts::count()===$state['count'] && $s->subscriber_count()===0
    && get_option(Foundation::STATE)['dispatch_inhibited']===true && $GLOBALS['rc_mail_attempts']===0);
