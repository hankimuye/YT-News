<?php
/** Disposable WordPress only. Run after the signup and first-notice assertions. */
declare(strict_types=1);

use YTNews\{AlphaCleanup,AlphaCleanupAdmin,Campaigns,ConsentTest,Foundation,NewsletterDrafts,NewsletterLayout,RetentionHold,VisitorContact};

if (!defined('RC_ISOLATED') || !RC_ISOLATED || PHP_SAPI!=='cli' || function_exists('mail')
    || getenv('YT_NEWS_DISPOSABLE')!=='yes' || $phase!=='cleanup') exit(2);

/** Keep the comparison entirely local, including the contact page and the Forms binding. */
function rc_cleanup_snapshot(): array {
    global $wpdb,$prefix;
    $result=[];
    foreach (['subscribers','memberships','purposes','lists','local_consent','legacy_fixture',
              'consent_test','privacy_requests','privacy_audit','request_budget','campaigns'] as $name) {
        $rows=$wpdb->get_results("SELECT * FROM `{$prefix}{$name}` ORDER BY 1,2",ARRAY_A);
        if (!is_array($rows) || $wpdb->last_error!=='') throw new RuntimeException('Cleanup table check');
        $result[$name]=$rows;
    }
    foreach (['posts'=>$wpdb->posts,'meta'=>$wpdb->postmeta] as $name=>$table) {
        $result[$name]=$wpdb->get_results("SELECT * FROM `$table` ORDER BY 1",ARRAY_A);
        if (!is_array($result[$name]) || $wpdb->last_error!=='') throw new RuntimeException('Cleanup post check');
    }
    $result['options']=$wpdb->get_results($wpdb->prepare(
        'SELECT option_name,option_value FROM %i WHERE option_name LIKE %s OR option_name LIKE %s ORDER BY option_name',
        $wpdb->options,$wpdb->esc_like('yt_news_').'%',$wpdb->esc_like('ytf_').'%'),ARRAY_A);
    if (!is_array($result['options']) || $wpdb->last_error!=='') throw new RuntimeException('Cleanup option check');
    return $result;
}

class RcCleanupResponse extends RuntimeException {}
function rc_cleanup_panel(bool $review): string {
    $_GET=$review?['alpha_cleanup'=>'review']:[];
    ob_start();
    AlphaCleanupAdmin::panel();
    $_GET=[];
    return ob_get_clean();
}

function rc_cleanup_route(array $fields,string $method='POST'): string {
    $fail=static fn()=>static function($message,$title,$opts){
        throw new RcCleanupResponse('rejected-'.($opts['response']??0));
    };
    $redirect=static function(string $location){
        parse_str((string)wp_parse_url($location,PHP_URL_QUERY),$args);
        throw new RcCleanupResponse($args['yt_news_result']??'unknown');
    };
    add_filter('wp_die_handler',$fail);
    add_filter('wp_redirect',$redirect);
    $_SERVER['REQUEST_METHOD']=$method;
    $_POST=$_REQUEST=wp_slash($fields);
    try {
        do_action('admin_post_yt_news_alpha_cleanup');
        throw new RuntimeException('Missing cleanup response');
    } catch (RcCleanupResponse $r) {
        return $r->getMessage();
    } finally {
        remove_filter('wp_die_handler',$fail);
        remove_filter('wp_redirect',$redirect);
        $_SERVER['REQUEST_METHOD']='GET';
        $_POST=$_REQUEST=[];
    }
}

$viewer=wp_insert_user(['user_login'=>'cleanup_viewer','role'=>'subscriber',
    'user_pass'=>wp_generate_password(32),'user_email'=>'viewer@example.invalid']);
rc_check('Cleanup handler registered for signed-in administrators',is_int($viewer)
    && has_action('admin_post_yt_news_alpha_cleanup') && !has_action('admin_post_nopriv_yt_news_alpha_cleanup'));
$campaigns=new Campaigns($wpdb,$f);
rc_check('Initialize isolated mailing storage',$campaigns->initialize()===true);
$before=rc_cleanup_snapshot();
$draft=NewsletterDrafts::create('Practice edition',NewsletterLayout::starter('5.0.59'),'5.0.59');
rc_check('Create private cleanup draft',is_array($draft) && $draft['revision']===1);
$review=$campaigns->review($draft['id']);
$campaign=wp_generate_uuid4();
rc_check('Save a mailing without approval or delivery',is_array($review)
    && $campaigns->prepare($campaign,$draft['id'],1,$review['artifact']->digest,'wordpress')===true);

$request=wp_generate_uuid4();
rc_check('Create the practice list',$f->create_list('Practice edition','',$request)===true);
$practice=(int)$wpdb->get_var($wpdb->prepare("SELECT id FROM {$prefix}lists WHERE request_key=%s",$request));
rc_check('Seed simulated and protected addresses', $practice>0
    && $p->publish($practice,0,'Send the practice edition.','Test','en')===true
    && $s->create('sample@example.invalid',$sample)===true && $s->membership($sample,$practice,false)===true
    && $s->create('suppressed@example.invalid',$blocked)===true && $s->suppress($blocked)===true
    && $s->create('pending@example.org',$pending)===true && $s->membership($pending,$list,false)===true
    && $s->create('owner-test@example.org',$inbox)===true);
$exercise=new ConsentTest($wpdb,$s,$p);
$ticket=$exercise->issue($sample,$practice,1);
rc_check('Seed simulated consent and legacy evidence before archiving',is_array($ticket)
    && $exercise->confirm($sample,$practice,1,$ticket['token'])===true
    && is_array($consent->admit_legacy($sample,$practice,1,'controller_record','TEST-CLEANUP','2024-01-01 00:00:00',true))
    && $f->archive_list($practice)===true);

$selection=[(string)$practice];
$mailings=[$campaign];
$drafts=[(string)$draft['id']];
$seed=rc_cleanup_snapshot();
$plan=AlphaCleanup::preview();
rc_check('Read-only preview includes the synthetic audience, archived list, saved mailing and draft',
    is_array($plan) && preg_match('/^[a-f0-9]{64}$/D',$plan['stamp'])===1 && $plan['tests']===1
    && isset($plan['lists'][$practice],$plan['campaigns'][$campaign],$plan['drafts'][$draft['id']])
    && !isset($plan['lists'][$list]) && ($plan['inboxes'][$inbox]??null)==='owner-test@example.org'
    && !isset($plan['inboxes'][$blocked]) && rc_cleanup_snapshot()===$seed);
$try=static fn(string $stamp,bool $ack=true)=>AlphaCleanup::apply($stamp,true,$selection,$mailings,$drafts,$ack);
wp_set_current_user($viewer);
rc_check('A subscriber cannot inspect or run cleanup',is_wp_error(AlphaCleanup::preview())
    && rc_cleanup_panel(true)==='' && is_wp_error($try($plan['stamp'])));
wp_set_current_user(1);
$nonce=wp_create_nonce('yt_news_alpha_cleanup');
$fields=['action'=>'yt_news_alpha_cleanup','stamp'=>$plan['stamp'],'tests'=>'yes','lists'=>$selection,
    'campaigns'=>$mailings,'drafts'=>$drafts,'ack'=>'yes'];
rc_check('GET and missing or unrelated nonces are rejected without writes',
    rc_cleanup_route($fields+['_wpnonce'=>$nonce],'GET')==='rejected-403'
    && rc_cleanup_route($fields)==='rejected-403'
    && rc_cleanup_route($fields+['_wpnonce'=>wp_create_nonce('yt_news_create_list')])==='rejected-403'
    && rc_cleanup_snapshot()===$seed);
rc_check('Cleanup requires confirmation and rejects protected targets',
    is_wp_error($try($plan['stamp'],false))
    && is_wp_error(AlphaCleanup::apply($plan['stamp'],true,[(string)$list],[],[],true))
    && is_wp_error(AlphaCleanup::apply($plan['stamp'],true,[],[],[],true,[$blocked]))
    && rc_cleanup_snapshot()===$seed);
rc_check('Archived lists and drafts cannot leave orphaned test rows or saved mailings',
    is_wp_error(AlphaCleanup::apply($plan['stamp'],false,$selection,[],[],true))
    && is_wp_error(AlphaCleanup::apply($plan['stamp'],false,[],[],$drafts,true))
    && rc_cleanup_snapshot()===$seed);

rc_check('A site retention hold prevents deletion',
    RetentionHold::change($wpdb,'active',RetentionHold::state($wpdb)['revision'],true)===true
    && is_wp_error($try($plan['stamp'])) && rc_cleanup_snapshot()['subscribers']===$seed['subscribers']
    && RetentionHold::change($wpdb,'inactive',RetentionHold::state($wpdb)['revision'],true)===true);
$prior=AlphaCleanup::preview();
rc_check('Adding a new synthetic address invalidates an old preview',is_array($prior)
    && $s->create('later@example.invalid',$later)===true && is_wp_error($try($prior['stamp'])));
rc_check('Place only the later test address on hold',
    RetentionHold::change_subject($wpdb,$later,true,RetentionHold::subjects($wpdb)['revision'],true)===true);
$ready=rc_cleanup_snapshot();
$plan=AlphaCleanup::preview();
rc_check('Held and suppressed test addresses are excluded',is_array($plan) && $plan['tests']===1
    && rc_cleanup_snapshot()===$ready);
$panel=rc_cleanup_panel(false);
$review=rc_cleanup_panel(true);
$html=new WP_HTML_Tag_Processor($review);
$controls=$checked=[];
while ($html->next_tag('INPUT')) {
    $name=(string)$html->get_attribute('name');
    $controls[$name][]=(string)$html->get_attribute('value');
    if ($html->get_attribute('checked')!==null) $checked[]=$name;
}
rc_check('Review displays the eligible choices, with only synthetic addresses checked',
    str_contains($panel,'alpha_cleanup=review') && !str_contains($panel,'<form')
    && ($controls['action'][0]??null)==='yt_news_alpha_cleanup'
    && in_array((string)$practice,$controls['lists[]']??[],true)
    && in_array($campaign,$controls['campaigns[]']??[],true)
    && in_array((string)$draft['id'],$controls['drafts[]']??[],true)
    && in_array($inbox,$controls['inboxes[]']??[],true)
    && $checked===['tests'] && ($controls['ack'][0]??null)==='yes'
    && rc_cleanup_snapshot()===$ready);

// Have the final list delete affect zero rows. No real database fault or exception is needed.
$intercepted=false;
$skip=static function(string $sql) use ($prefix,&$intercepted): string {
    if (str_starts_with(ltrim(strtoupper($sql)),'DELETE ') && str_contains($sql,$prefix.'lists')) {
        $intercepted=true;
        return 'SELECT 1 WHERE 0';
    }
    return $sql;
};
add_filter('query',$skip,PHP_INT_MAX);
try { $failed=$try($plan['stamp']); }
finally { remove_filter('query',$skip,PHP_INT_MAX); }
rc_check('A failed delete rolls back the entire cleanup',
    $intercepted && is_wp_error($failed) && rc_cleanup_snapshot()===$ready);
$fields['stamp']=$controls['stamp'][0];
$fields['_wpnonce']=$controls['_wpnonce'][0];
rc_check('Truncated or duplicate selections fail without partial cleanup',
    rc_cleanup_route(array_diff_key($fields,['ack'=>true]))==='cleanup_confirmation'
    && rc_cleanup_route(['lists'=>[(string)$practice,(string)$practice]]+$fields)==='cleanup_confirmation'
    && rc_cleanup_snapshot()===$ready);
rc_check('Confirmed cleanup completes through the real admin action',
    rc_cleanup_route($fields)==='alpha_cleaned');
$after=rc_cleanup_snapshot();
rc_check('Only the selected list and its practice records were removed',
    $after['lists']===$before['lists'] && $after['purposes']===$before['purposes']
    && $after['consent_test']===$before['consent_test'] && $after['local_consent']===$before['local_consent']
    && $after['legacy_fixture']===$before['legacy_fixture']
    && $after['memberships']===array_values(array_filter($ready['memberships'],static fn($r)=>$r['subscriber_id']!==$sample))
    && $after['subscribers']===array_values(array_filter($ready['subscribers'],static fn($r)=>$r['id']!==$sample)));
rc_check('Selected campaign and its private draft removed, WordPress pages, Forms and settings unchanged',
    $after['campaigns']===$before['campaigns'] && $after['posts']===$before['posts'] && $after['meta']===$before['meta']
    && $after['options']===$ready['options'] && $after['privacy_requests']===$ready['privacy_requests']
    && $after['request_budget']===$ready['request_budget'] && VisitorContact::status()==='ready');
rc_check('Replaying the confirmation fails without further writes',
    is_wp_error($try($plan['stamp'])) && rc_cleanup_snapshot()===$after);
$plan=AlphaCleanup::preview();
rc_check('An unverified test inbox requires its own selection',is_array($plan)
    && isset($plan['inboxes'][$inbox]) && is_array(AlphaCleanup::apply($plan['stamp'],false,[],[],[],true,[$inbox])));
$final=rc_cleanup_snapshot();
rc_check('Inbox selection preserves pending requests, suppression, holds, and mail inhibition',
    $final['subscribers']===array_values(array_filter($after['subscribers'],static fn($r)=>$r['id']!==$inbox))
    && $final['memberships']===$after['memberships'] && $final['local_consent']===$after['local_consent']
    && RetentionHold::subjects($wpdb)['ids']===[$later] && $GLOBALS['rc_mail_attempts']===0
    && get_option(Foundation::STATE)['dispatch_inhibited']===true);

// Exercise the final setup with every mailing table present. Keep the queue and transport idle.
$audience=new YTNews\CampaignAudience($wpdb,$f,$campaigns);
rc_check('Optional audience and queue stores are recognized',
    $audience->initialize()===true && (new YTNews\CampaignApprovalStorage($wpdb,true))->initialize()
    && (new YTNews\NewsletterQueueStorage($wpdb))->initialize() && (new YTNews\RehearsalStorage($wpdb))->initialize());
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
$receipt=YTNews\NewsletterSingleRecord::PREFIX.$copy;
rc_check('Add an opaque receipt to the disposable test site only',add_option($receipt,'reserved-test','',false));
$keep=AlphaCleanup::preview();
rc_check('Even an unreadable delivery receipt protects the mailing, its draft and linked subscriber',
    is_array($keep) && $keep['tests']===0 && !isset($keep['campaigns'][$copy]) && !isset($keep['drafts'][$bulk['id']])
    && get_option($receipt)==='reserved-test');
if (!delete_option($receipt)) throw new RuntimeException('Fixture receipt removal');
rc_check('Archive the test list',$f->archive_list($testList)===true);

// Insert the remaining 999 fictional identities into this process's private test prefix.
for ($offset=1;$offset<1000;$offset+=100) {
    $values=[];
    for ($i=$offset;$i<min($offset+100,1000);$i++) {
        $email='synthetic-'.$i.'@example.invalid';
        $hash=hash('sha256',$email);
        $values[]=$wpdb->prepare("(%s,%s,%s,%s,'unverified',UTC_TIMESTAMP(),UTC_TIMESTAMP())",wp_generate_uuid4(),$email,$hash,$hash);
    }
    if ($wpdb->query("INSERT INTO {$prefix}subscribers
        (id,email,canonical_key,folded_key,status,created_at,updated_at) VALUES ".implode(',',$values))!==count($values)) {
        throw new RuntimeException('Synthetic bulk seed');
    }
}
$batch=AlphaCleanup::preview();
rc_check('Review exactly 1000 unprotected test addresses and the renamed mailing',
    is_array($batch) && $batch['tests']===1000 && ($batch['campaigns'][$copy]??null)==='Practice mailing'
    && ($batch['drafts'][$bulk['id']]??null)==='Practice draft' && isset($batch['lists'][$testList]));
rc_check('A frozen audience cannot lose its linked subscriber or archived list',
    is_wp_error(AlphaCleanup::apply($batch['stamp'],true,[$testList],[],[],true)) && AlphaCleanup::preview()['stamp']===$batch['stamp']);
$clean=AlphaCleanup::apply($batch['stamp'],true,[$testList],[$copy],[$bulk['id']],true);
rc_check('One cleanup removes all 1000 test subscribers and the linked practice records',
    is_array($clean) && $clean['tests']===1000 && $clean['campaigns']===1 && $clean['lists']===1 && $clean['drafts']===1);
$end=rc_cleanup_snapshot();
rc_check('Bulk cleanup preserves protected rows, unrelated posts, mail settings and the audit journal',
    $end['subscribers']===$final['subscribers'] && $end['memberships']===$final['memberships']
    && $end['lists']===$final['lists'] && $end['purposes']===$final['purposes'] && $end['local_consent']===$final['local_consent']
    && $end['posts']===$final['posts'] && $end['meta']===$final['meta'] && count($end['privacy_audit'])===count($final['privacy_audit'])+1
    && $wpdb->get_var("SELECT COUNT(*) FROM {$prefix}audience_snapshots")==='0'
    && $wpdb->get_var("SELECT COUNT(*) FROM {$prefix}rehearsal_approvals")==='0'
    && !get_option('yt_news_record_name_v1_campaign_'.$copy) && !get_option('yt_news_record_name_v1_newsletter_'.$bulk['id'])
    && $GLOBALS['rc_mail_attempts']===0 && get_option(Foundation::STATE)['dispatch_inhibited']===true);
