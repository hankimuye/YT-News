<?php
/** Exercise the signed Easy preview and review with the journey's one confirmed reader. */
declare(strict_types=1);
use YTNews\{CampaignAdmin,CampaignAudience,Campaigns,InterfaceMode,NewsletterApprovals,NewsletterDrafts,
    NewsletterLayout,NewsletterSingle};

if (!defined('RC_ISOLATED') || !RC_ISOLATED || PHP_SAPI!=='cli' || getenv('YT_NEWS_DISPOSABLE')!=='yes'
    || WP_HOME!=='https://rc1.example.org' || get_current_user_id()!==1 || InterfaceMode::advanced()
    || !in_array($phase,['journey_eligible','journey_excluded'],true)
    || !isset($GLOBALS['rc_mail_hooks']) || isset($GLOBALS['rc_recipient']) || !(new ReflectionFunction('mail'))->isUserDefined()) exit(2);

// Read the actual controls, including the clicked submit button. Never invent a nonce or an approval.
function rc_easy_form(string $html,string $id): array {
    $tags=new WP_HTML_Tag_Processor($html);
    while ($tags->next_tag('FORM')) {
        if ($tags->get_attribute('id')!==$id) continue;
        if ($tags->get_attribute('method')!=='post' || $tags->get_attribute('action')!==admin_url('admin-post.php')) break;
        $fields=$choices=$button=[];
        while ($tags->next_tag(['tag_closers'=>'visit'])) {
            $tag=$tags->get_tag();
            if ($tag==='FORM') {
                if (!$tags->is_tag_closer()) throw new RuntimeException('Nested Easy form');
                return [$fields,$choices,$button];
            }
            if ($tags->is_tag_closer() || !in_array($tag,['INPUT','BUTTON'],true)) continue;
            $name=$tags->get_attribute('name');
            $value=(string)$tags->get_attribute('value');
            if ($name==='lists[]' && $tags->get_attribute('type')==='checkbox' && $tags->get_attribute('checked')===null)
                $choices[]=$value;
            elseif ($tag==='BUTTON') {
                if ($name) $button[$name]=$value;
            } elseif ($name && $tags->get_attribute('type')==='hidden' && !isset($fields[$name])) $fields[$name]=$value;
            else throw new RuntimeException('Unexpected Easy control');
        }
    }
    throw new RuntimeException('Missing Easy form');
}

final class RcEasyReply extends RuntimeException {}
add_filter('wp_die_handler',static fn()=>static function($message,$title,$args) {
    throw new RcEasyReply('',(int)($args['response']??0));
});
add_filter('wp_redirect',static function(string $location,int $status) {
    if ($status!==303 || !str_starts_with($location,admin_url('admin.php').'?')) throw new RuntimeException('Unexpected redirect');
    throw new RcEasyReply($location,$status);
},10,2);
function rc_easy_submit(array $post): int|array {
    if (!in_array($post['action']??null,['yt_news_review_lists','yt_news_prepare_selection_delivery'],true))
        throw new RuntimeException('Unexpected action');
    $_GET=[];
    $_SERVER['REQUEST_METHOD']='POST';
    $_REQUEST=$_POST=wp_slash($post);
    try { do_action('admin_post_'.$post['action']); }
    catch (RcEasyReply $r) {
        if ($r->getCode()!==303) return $r->getCode();
        parse_str((string)wp_parse_url($r->getMessage(),PHP_URL_QUERY),$query);
        return $query;
    }
    throw new RuntimeException('Missing Easy response');
}

(static function () use ($wpdb,$prefix,$work,$eligible,$f,$list) {
    $campaigns=new Campaigns($wpdb,$f);
    $audience=new CampaignAudience($wpdb,$f,$campaigns);
    $approvals=new NewsletterApprovals($wpdb,$campaigns,$audience);
    $state=$work.'/easy-review.json';
    if ($eligible) {
        rc_check('Easy list review is a signed administrator action with no public handler',
            NewsletterSingle::allowed() && has_action('admin_post_yt_news_review_lists')
            && !has_action('admin_post_nopriv_yt_news_review_lists')
            && $wpdb->get_var("SELECT COUNT(*) FROM {$prefix}audience_snapshots")==='0');
        $draft=NewsletterDrafts::create('Weekly edition',NewsletterLayout::starter('5.0.59'),'5.0.59');
        $profile=array_replace($draft['profile'],['from'=>'sender@example.org','reply'=>'reply@example.org','contact'=>'editor@example.org']);
        $saved=NewsletterDrafts::saveProfile($draft['id'],$draft['revision'],$profile);
        rc_check('Prepare a private draft with a reviewable sender and footer',is_array($saved));
        $artifact=$campaigns->review($draft['id'])['artifact'];
        ob_start();
        CampaignAdmin::nextStep($artifact);
        $html=ob_get_clean();
        rc_check('Draft preview offers active lists without exposing a subscriber address',
            str_contains($html,'id="yt-news-review-lists"') && !str_contains($html,'reader@example.org'));
        [$fields,$options,$button]=rc_easy_form($html,'yt-news-review-lists');
        $campaign=$fields['request_id'];
        $selection=$fields['selection_id'];
        rc_check('Inline chooser is bound to the saved draft and offers the confirmed list',
            $fields['action']==='yt_news_review_lists' && $fields['digest']===$artifact->digest
            && $fields['draft']===(string)$draft['id'] && $fields['revision']===(string)$saved['revision']
            && in_array((string)$list,$options,true) && Campaigns::validId($campaign) && Campaigns::validId($selection));
        $post=$fields+$button+['lists'=>[(string)$list]];
        rc_check('Invalid nonce and substituted selection identifier cannot create a mailing',
            rc_easy_submit(['_wpnonce'=>'broken']+$post)===403
            && rc_easy_submit(['selection_id'=>wp_generate_uuid4()]+$post)===403
            && !$campaigns->find($campaign) && $wpdb->get_var("SELECT COUNT(*) FROM {$prefix}audience_snapshots")==='0');
        rc_check('Empty, duplicate, excessive and unlisted choices do not freeze an issue',
            rc_easy_submit($fields)===422
            && rc_easy_submit(['lists'=>[(string)$list,(string)$list]]+$post)===422
            && rc_easy_submit(['lists'=>array_map('strval',range(1,11))]+$post)===422
            && rc_easy_submit(['lists'=>[(string)(max(array_map('intval',$options))+1)]]+$post)===409
            && !$campaigns->find($campaign));
        $query=rc_easy_submit($post);
        $expected=['page'=>CampaignAdmin::SLUG,'campaign'=>$campaign,'subscriber_selection'=>$selection,'newsletter_review'=>'1'];
        rc_check('One list submission leads directly to the private review',is_array($query) && $query==$expected);
        $again=rc_easy_submit($post);
        rc_check('Retry uses the same frozen issue and selection',is_array($again) && $again==$expected
            && $campaigns->find($campaign)['artifact_digest']===$artifact->digest
            && $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$prefix}campaigns WHERE draft_id=%d",$draft['id']))==='1');
        $view=$approvals->review($campaign,$selection);
        rc_check('The selection matches the current grant and effective sender',is_array($view)
            && $view['saved']['counts']['unique']===1 && array_column($view['saved']['lists'],'id')===[$list]
            && $view['route']['from']==='sender@example.org');
        $_SERVER['REQUEST_METHOD']='GET';
        $_POST=[];
        $_REQUEST=$_GET=$query;
        ob_start();
        (new CampaignAdmin($campaigns,$audience))->screen();
        $html=ob_get_clean();
        rc_check('The final review shows the saved issue, sender and list with a route to subscriber details',
            str_contains($html,'Weekly edition') && str_contains($html,'sender@example.org')
            && str_contains($html,'Één nieuwsbrief') && str_contains($html,'subscriber_review=1'));
        [$review,,$approval]=rc_easy_form($html,'yt-news-prepare-selection-delivery');
        rc_check('Only the explicit approval button can continue to delivery checks',
            $review['action']==='yt_news_prepare_selection_delivery' && $review['selection_count']==='1'
            && $review['approval']==='new' && !isset($review['ack']) && $approval===['ack'=>'yes']
            && in_array(rc_easy_submit($review),[403,422],true));
        file_put_contents($state,json_encode([$campaign,$selection,$review+$approval],JSON_THROW_ON_ERROR));
    } else {
        [$campaign,$selection,$approved]=json_decode(file_get_contents($state),true,flags:JSON_THROW_ON_ERROR);
        $check=$audience->checkSubscribers($campaign,$selection);
        rc_check('Explicit withdrawal blocks reopening the stored Easy review',
            is_array($check) && !$check['unchanged'] && $check['removed']===1
            && $approvals->review($campaign,$selection)==='selection');
        rc_check('The original signed review cannot approve the withdrawn reader',rc_easy_submit($approved)===409);
    }
    rc_check('The Easy path leaves exactly its own snapshot, no approval and no handoff',
        $wpdb->get_var("SELECT COUNT(*) FROM {$prefix}audience_snapshots")==='1'
        && $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$prefix}audience_snapshots WHERE id=%s AND campaign_id=%s",
            $selection,$campaign))==='1' && $approvals->history($campaign)===null
        && $GLOBALS['rc_mail_hooks']===0 && $GLOBALS['rc_envelopes']===0 && $GLOBALS['rc_mail_attempts']===0);
})();
