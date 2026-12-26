<?php
/** Continue the wizard template fixture on the same isolated site. Never dispatch a message. */
declare(strict_types=1);
use YTNews\{Campaigns,Foundation,NewsletterArticles as Articles,NewsletterDrafts as Drafts,NewsletterLayout,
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
    is_wp_error(Articles::refresh($one['layout'])) && is_wp_error(Campaigns::checkArticles($frozen)));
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
