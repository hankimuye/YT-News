<?php
/** Save a linked mailing on the source build and verify its contents and approval on the candidate. */
declare(strict_types=1);
use YTNews\{Campaigns,Foundation,NewsletterDrafts,NewsletterLayout};

if (!defined('RC_ISOLATED') || !RC_ISOLATED || PHP_SAPI!=='cli' || function_exists('mail')
    || getenv('YT_NEWS_DISPOSABLE')!=='yes' || WP_HOME!=='https://rc1.example.org'
    || get_current_user_id()!==1 || !in_array($phase,['mailing_save','mailing_check','mailing_approval'],true)) exit(2);

$campaigns=new Campaigns($wpdb,$f);
$evidence=$work.'/mailing.json';
if ($phase==='mailing_save') {
    rc_check('Save the mailing on the expected source build',
        Foundation::build()===($upgrade?'0.1.0-alpha.131':'1.0.0-rc.1') && $campaigns->initialize()===true);
    $storyId=wp_insert_post(['post_type'=>'post','post_status'=>'publish','post_title'=>'Practice post']);
    $storyRule=['mode'=>'manual','ids'=>[$storyId],'columns'=>1];
    $storyPosts=YTNews\NewsletterArticles::resolve($storyRule);
    rc_check('Select a real public WordPress post for the practice review',is_array($storyPosts) && count($storyPosts)===1);
    $bulkLayout=NewsletterLayout::starter('5.0.59');
    $bulkLayout->children[]=YTNews\NewsletterArticles::section($storyPosts,$storyRule);
    $bulk=NewsletterDrafts::create('Bulk practice',$bulkLayout,'5.0.59');
    $copy=wp_generate_uuid4();
    $review=$campaigns->review($bulk['id']);
    rc_check('Create and rename a test mailing and its draft',
        $campaigns->prepare($copy,$bulk['id'],1,$review['artifact']->digest,'wordpress')===true
        && YTNews\RecordNames::rename('campaign',$copy,'initial','Practice mailing')==='saved'
        && YTNews\RecordNames::rename('newsletter',(string)$bulk['id'],'initial','Practice draft')==='saved');

    $savedMailing=$campaigns->find($copy);
    rc_check('Saved mailing has a durable article reference and a frozen digest',
        !empty($savedMailing['articles']) && $savedMailing['artifact']->digest===$review['artifact']->digest);
    file_put_contents($evidence,json_encode([$storyId,$copy,$bulk['id'],$review['artifact']->digest,
        $savedMailing['articles']],JSON_THROW_ON_ERROR));
    return;
}
[$storyId,$copy,$draftId,$digest,$refs]=json_decode(file_get_contents($evidence),true,flags:JSON_THROW_ON_ERROR);
$current=$campaigns->find($copy);
rc_check('RC1 retains the private draft, mailing digest, linked articles and original dispatch gate',
    Foundation::build()==='1.0.0-rc.1' && is_array(NewsletterDrafts::find($draftId))
    && !empty($current['articles']) && $current['articles']===$refs && Campaigns::checkArticles($current)===true
    && $current['artifact']->digest===$digest && get_option(Foundation::STATE)['dispatch_inhibited']===true);
$audience=new YTNews\CampaignAudience($wpdb,$f,$campaigns);
if ($phase==='mailing_check') {
    // The subscription journey checks that both approval and delivery counts stay at zero.
    rc_check('Initialize the empty rehearsal approval store before checking subscription eligibility',
        (new YTNews\CampaignApprovalStorage($wpdb))->initialize());
    rc_check('Optional audience and queue stores are recognized',
        $audience->initialize()===true && (new YTNews\CampaignApprovalStorage($wpdb,true))->initialize()
        && (new YTNews\NewsletterQueueStorage($wpdb))->initialize() && (new YTNews\RehearsalStorage($wpdb))->initialize());
    return;
}
$key=wp_generate_uuid4();
rc_check('Create a test list with one synthetic consent record',
    $p->save_list(0,'Test recipients','',$key,'Test digest','Editorial','en',false)===true);
$testList=(int)$wpdb->get_var($wpdb->prepare("SELECT id FROM {$prefix}lists WHERE request_key=%s",$key));
rc_check('Seed an eligible synthetic recipient', $testList>0
    && $s->create('reader@example.invalid',$first)===true && $s->membership($first,$testList,false)===true
    && is_array($consent->admit_legacy($first,$testList,1,'controller_record','TEST-FROZEN','2024-01-01 00:00:00',true)));
$aud=$audience->review($copy,[$testList]);
$saved=wp_generate_uuid4();
rc_check('Capture a fixture-only review',is_array($aud) && $aud['counts']['unique']===1
    && is_array($audience->capture($copy,[$testList],$saved,$aud['digest'])));
$approvals=new YTNews\CampaignApprovals($wpdb,$campaigns,$audience);
$intent=['campaign'=>$copy,'snapshot'=>$saved,'digest'=>$aud['digest'],'request_id'=>wp_generate_uuid4(),
    'local'=>'','zone'=>wp_timezone_string(),'offset'=>'','utc'=>''];
rc_check('Set up the rehearsal while its selected story is public', $approvals->initialize($copy,$saved));
wp_update_post(['ID'=>$storyId,'post_status'=>'private']);
rc_check('A private post blocks a new approval after preparation with no receipt or handoff',
    !$approvals->approve($intent,true,$articleIssue) && is_wp_error($articleIssue)
    && $approvals->history($copy)===null && $GLOBALS['rc_mail_attempts']===0);
wp_update_post(['ID'=>$storyId,'post_status'=>'publish']);
rc_check('Record local rehearsal approval without starting delivery',
    $approvals->approve($intent,true,$articleIssue) && $articleIssue===null);
wp_delete_post($storyId,true);
rc_check('The approved rehearsal stays readable without its source post',
    is_array($approvals->history($copy)) && $GLOBALS['rc_mail_attempts']===0);
