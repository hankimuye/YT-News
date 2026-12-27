<?php
/** Continue the wizard template fixture on the same isolated site. Never dispatch a message. */
declare(strict_types=1);
use YTNews\{Campaigns,Foundation,NewsletterArticles as Articles,NewsletterCollections as Collections,NewsletterDrafts as Drafts,NewsletterLayout,
    NewsletterPreview as Preview,TemplateAdmin};
if (!defined('RC_ISOLATED') || !RC_ISOLATED || PHP_SAPI!=='cli' || function_exists('mail')
    || getenv('YT_NEWS_DISPOSABLE')!=='yes' || getenv('RC_WIZARD')!=='yes'
    || !str_starts_with($table_prefix,'wiz_') || WP_HOME!=='https://rc1.example.org'
    || $phase!=='wizard_templates' || !function_exists('rc_template_submit') || get_current_user_id()!==1) exit(2);

function rc_article_review(array $record): string {
    $_GET=['preview'=>(string)$record['id'],'review_articles'=>(string)$record['revision']];
    ob_start();
    try {
        Preview::screen();
        return ob_get_contents();
    } finally { ob_end_clean(); $_GET=[]; }
}

$refs=Articles::references($one['layout']);
rc_check('Stored selections keep the two original public posts after the source template was deleted',
    Articles::hasArticles($one['layout']) && array_column($refs,'id')===[$newer,$older]
    && array_column($refs,'url')===[get_permalink($newer),get_permalink($older)]
    && Articles::checkReferences($refs)===true);
$legacy=json_decode(wp_json_encode($one['layout']));
foreach ($legacy->children as $section) unset($section->props->yt_news_articles);
rc_check('Existing static issue links do not cause article guessing',
    !Articles::hasArticles($legacy) && Articles::references($legacy)===[] && Articles::checkReferences([])===true
    && NewsletterLayout::valid($legacy,$theme));
$current=Articles::refresh($two['layout']);
rc_check('No changes produces no action and no draft revision',is_array($current) && $current['changes']===[]
    && !rc_template_fields(rc_article_review($two),true) && Drafts::find($two['id'])==$two);

// Use a separate layout. These two native elements share a column but have independent post queries.
$postRule=['count'=>2,'offset'=>0,'order'=>'newest','category'=>$category,'tag'=>0,
    'image'=>true,'excerpt'=>true,'date'=>true,'link'=>true];
$grid=Collections::build('grid',$postRule);
$list=Collections::build('list',['tag'=>$tag,'order'=>'oldest','image'=>false]+$postRule);
rc_check('Grid shows public stories newest first, including the eligible featured image and original links',
    $grid instanceof stdClass && $grid->type==='grid' && $grid->props->grid_medium==='2'
    && array_column($grid->children,'type')===['grid_item','grid_item']
    && $grid->children[0]->props->title==='Newly published story'
    && $grid->children[0]->props->meta===get_the_date('',$added) && $grid->children[0]->props->content==='Summary 7'
    && !isset($grid->children[0]->props->image) && $grid->children[0]->props->link===get_permalink($added)
    && $grid->children[1]->props->title==='Archive choice' && $grid->children[1]->props->link===get_permalink($archive)
    && $grid->children[1]->props->image_alt==='Harbour at sunrise');
rc_check('List applies category and tag together and keeps the oldest public matches in order',
    $list instanceof stdClass && $list->type==='list' && array_column($list->children,'type')===['list_item','list_item']
    && str_contains($list->children[0]->props->content,'Oldest story')
    && str_contains($list->children[0]->props->content,get_the_date('',$older))
    && str_contains($list->children[0]->props->content,'Summary 1') && $list->children[0]->props->link===get_permalink($older)
    && str_contains($list->children[1]->props->content,'Recent story') && $list->children[1]->props->link===get_permalink($newer));
$titles=Collections::build('list',['order'=>'title','offset'=>1,'count'=>10,
    'image'=>false,'excerpt'=>false,'date'=>false,'link'=>false]+$postRule);
rc_check('Title order and offset skip the first public post and omit links, dates, excerpts and restricted stories',
    $titles instanceof stdClass && array_map(static fn($item)=>(array)$item->props,$titles->children)===[
        ['content'=>'Newly published story'],['content'=>'Oldest story'],['content'=>'Recent story']]);
rc_check('Invalid filters, unsupported elements and empty matches never create a partial collection',
    is_wp_error(Collections::build('list',$postRule)) && is_wp_error(Collections::build('gallery',$postRule))
    && is_wp_error(Collections::build('grid',['offset'=>100]+$postRule))
    && is_wp_error(Collections::build('grid',['count'=>11]+$postRule))
    && is_wp_error(Collections::build('grid',['image'=>1]+$postRule)));
$collection=NewsletterLayout::starter($theme);
$collection->children[0]->children[0]->children[0]->children=[$grid,$list];
$collectionSource=wp_json_encode($collection);
$collectionRefs=Articles::references($collection);
$originalReview=Articles::refresh($collection);
rc_check('Both collections survive a JSON round trip, expose ordered references and need no immediate refresh',
    NewsletterLayout::valid(json_decode($collectionSource),$theme) && Articles::hasArticles($collection)
    && array_column($collectionRefs,'id')===[$added,$archive,$older,$newer]
    && Articles::checkReferences($collectionRefs)===true && is_array($originalReview) && $originalReview['changes']===[]
    && $originalReview['layout']==$collection);
$collectionTemplate=['layout'=>$collection,'rules'=>[]]+$template;
$originalUse=TemplateAdmin::compose($collectionTemplate,[]);
$collectionRecord=['layout'=>$collection]+$one;
$staticMail=Preview::current($collectionRecord)['artifact'];
rc_check('Reusable Grid and List produce static email content without exposing editor metadata',
    is_array($originalUse) && $originalUse['layout']==$collection && $staticMail && count($staticMail->images)===1
    && array_reduce([$staticMail->html,$staticMail->text],static fn($ok,$body)=>$ok
        && str_contains($body,'Summary 7') && str_contains($body,'Summary 1') && str_contains($body,'Harbour at sunrise')
        && !str_contains($body,'yt_news_posts') && !str_contains($body,$grid->props->yt_news_posts)
        && !str_contains($body,$list->props->yt_news_posts),true));
foreach (['source','item','link'] as $fault) {
    $broken=json_decode($collectionSource);
    [$badGrid,$badList]=$broken->children[0]->children[0]->children[0]->children;
    if ($fault==='source') $badGrid->props->yt_news_posts='invalid!';
    if ($fault==='item') $badList->children[0]->props->content='Unrelated story';
    if ($fault==='link') $badGrid->children[0]->props->link=get_permalink($archive);
    rc_check('Damaged collection rejected before refresh or preview for '.$fault,
        !NewsletterLayout::valid($broken,$theme) && is_wp_error(Articles::refresh($broken))
        && !Preview::current(['layout'=>$broken]+$one)['artifact']);
}

$campaigns=new Campaigns($wpdb,$f);
$campaign=wp_generate_uuid4();
rc_check('Prepare a mailing with the original story pair', $campaigns->initialize()===true
    && $campaigns->prepare($campaign,$one['id'],$one['revision'],$before->digest,'wordpress')===true);
$frozen=$campaigns->find($campaign);
rc_check('Saved mailing checks the frozen article references independently of current post order',
    is_array($frozen) && Campaigns::checkArticles($frozen)===true && $frozen['artifact']->digest===$before->digest);

$review=rc_article_review($one);
$apply=rc_template_fields($review,true);
rc_check('Article review compares the original and new filtered selection without saving',
    ($apply['action']??'')==='yt_news_refresh_articles' && has_action('admin_post_yt_news_refresh_articles')
    && !has_action('admin_post_nopriv_yt_news_refresh_articles') && !empty($apply['digest']) && !empty($apply['_wpnonce'])
    && str_contains($review,'Oldest story') && str_contains($review,'Newly published story')
    && !str_contains($review,'Archive choice') && Drafts::find($one['id'])==$one);
rc_check('Refresh nonce binds the reviewed changes',rc_template_submit(['_wpnonce'=>'bad']+$apply,true)==='rejected-403'
    && rc_template_submit(['digest'=>str_repeat('0',64)]+$apply,true)==='rejected-403');
wp_set_current_user(0);
$anonymous=rc_template_submit($apply,true);
wp_set_current_user(1);
rc_check('Signed-out visitors cannot apply a valid administrator review',$anonymous==='rejected-403');

// Losing access to a previous match cannot be masked by a newer match.
wp_update_post(['ID'=>$older,'post_status'=>'private']);
rc_check('A private List source blocks a new proposal even if a replacement story now matches',
    is_wp_error(Articles::checkReferences($collectionRefs)) && is_wp_error(Articles::refresh($collection))
    && wp_json_encode($collection)===$collectionSource);
$refused=wp_generate_uuid4();
rc_check('A newly private post blocks refresh and preparation even if it would drop out of the latest selection',
    is_wp_error(Articles::checkReferences($refs)) && is_wp_error(Articles::refresh($one['layout']))
    && !rc_template_fields(rc_article_review($one),true) && rc_template_submit($apply,true)==='rejected-409'
    && is_wp_error($campaigns->prepare($refused,$one['id'],$one['revision'],$before->digest,'wordpress'))
    && $campaigns->find($refused)===null);
rc_check('A frozen mailing remains readable but fails the approval check after a post becomes private',
    is_wp_error(Campaigns::checkArticles($campaigns->find($campaign)))
    && $campaigns->find($campaign)['artifact']->digest===$before->digest);
wp_update_post(['ID'=>$older,'post_status'=>'publish']);
$block=static fn(bool $allow,int $id): bool => $allow && $id!==$newer;
add_filter('yt_news_article_public',$block,10,2);
rc_check('Site membership restrictions apply again at review and approval',
    is_wp_error(Articles::refresh($one['layout'])) && is_wp_error(Campaigns::checkArticles($frozen))
    && is_wp_error(Articles::refresh($collection)) && is_wp_error(Articles::checkReferences($collectionRefs)));
remove_filter('yt_news_article_public',$block);

// The stored mix predates the new post and the featured image. Preserve the handpicked archive choice.
$move=static fn(string $link,WP_Post $post): string => $post->ID===$archive ? home_url('/moved-article/') : $link;
add_filter('post_link',$move,10,2);
$updated=Articles::refresh($mixed['layout']);
rc_check('A changed public permalink needs explicit review and keeps the selected archive post',
    is_wp_error(Articles::checkReferences(Articles::references($mixed['layout']))) && is_array($updated)
    && array_column(Articles::references($updated['layout']),'id')===[$added,$newer,$archive]
    && Articles::checkReferences(Articles::references($updated['layout']))===true
    && str_contains(wp_json_encode($updated['layout']),'Harbour at sunrise')
    && $updated['layout']->children[0]==$source['layout']->children[0]);
remove_filter('post_link',$move);
$clash=TemplateAdmin::compose($template,[['count'=>1]+$latest,['ids'=>[$newer]]+$manual]);
wp_set_post_terms($added,[],'post_tag');
rc_check('A latest group colliding with a handpicked article requires review',
    is_array($clash) && is_wp_error(Articles::refresh($clash['layout'])));
wp_set_post_terms($added,[$tag],'post_tag');

wp_update_post(['ID'=>$added,'post_excerpt'=>'Changed after review']);
$collectionReview=Articles::refresh($collection);
$newUse=TemplateAdmin::compose($collectionTemplate,[]);
rc_check('Refreshing or reusing a dynamic template proposes just the revised Grid and leaves the source and prior render intact',
    is_array($collectionReview) && count($collectionReview['changes'])===1
    && str_contains($collectionReview['changes'][0]['before'],'Summary 7')
    && str_contains($collectionReview['changes'][0]['after'],'Changed after review')
    && $collectionReview['layout']->children[0]->children[0]->children[0]->children[1]==$list
    && is_array($newUse) && $newUse['layout']==$collectionReview['layout'] && $newUse['stamp']!==$originalUse['stamp']
    && wp_json_encode($collection)===$collectionSource && Preview::current($collectionRecord)['artifact']->digest===$staticMail->digest);
rc_check('Post changes after review invalidate the request without altering the draft',
    rc_template_submit($apply,true)==='rejected-409' && Drafts::find($one['id'])==$one);
$freshReview=rc_article_review($one);
$apply=rc_template_fields($freshReview,true);
rc_check('The new review shows the updated excerpt and applies exactly once',
    str_contains($freshReview,'Changed after review') && rc_template_submit($apply,true)==='refreshed'
    && rc_template_submit($apply,true)==='rejected-409');
$updated=Drafts::find($one['id']);
$mail=Preview::current($updated)['artifact'];
rc_check('Refresh saves a single new revision with matching HTML and text and preserves the introduction and settings',
    $updated['revision']===$one['revision']+1 && $updated['profile']===$one['profile']
    && $updated['layout']->children[0]==$one['layout']->children[0]
    && array_column(Articles::references($updated['layout']),'id')===[$added,$newer]
    && $mail && str_contains($mail->text,'Changed after review') && str_contains($mail->html,'Changed after review')
    && !str_contains($mail->text,'Oldest story') && !str_contains($mail->html,'yt_news_articles'));
rc_check('Refreshing a draft leaves saved mailings, other issues, consent and delivery untouched',
    $campaigns->find($campaign)['artifact_hash']===$frozen['artifact_hash'] && Drafts::find($two['id'])==$two
    && Drafts::find($sourceId)==$source && Drafts::count()===3 && $s->subscriber_count()===0
    && get_option(Foundation::STATE)['dispatch_inhibited']===true && $GLOBALS['rc_mail_attempts']===0);
