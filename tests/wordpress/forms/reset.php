<?php
/** Disposable WordPress only, after confirmation, withdrawal and selective cleanup. */
declare(strict_types=1);

use YTNews\{AlphaReset,AlphaResetAdmin,FormsSignup,Foundation,NewsletterDrafts,NewsletterLayout,
    NewsletterTemplates,OptIn,PrivacyRequests,RecordNames,RetentionHold,SmtpCredentials,VisitorContact};
use function YTForms\{newsletter_options,newsletter_active_plan,newsletter_authorize,newsletter_review};

if (!defined('RC_ISOLATED') || !RC_ISOLATED || PHP_SAPI!=='cli' || function_exists('mail')
    || getenv('YT_NEWS_DISPOSABLE')!=='yes' || $phase!=='reset' || WP_HOME!=='https://rc1.example.org') exit(2);

/** Keep snapshots in memory. Compare original content including otherwise invisible option changes. */
function rc_reset_snapshot(): array {
    global $wpdb,$prefix;
    $result=[];
    $read=static function(string $sql) use ($wpdb) {
        $rows=$wpdb->get_results($sql,ARRAY_A);
        if (!is_array($rows) || $wpdb->last_error!=='') throw new RuntimeException('Reset comparison failed');
        sort($rows);
        return $rows;
    };
    foreach (['lists','purposes','subscribers','memberships','consent_test','legacy_fixture','local_consent',
              'campaigns','audience_snapshots','newsletter_approvals','newsletter_queue','rehearsal_approvals',
              'rehearsal_queue','privacy_requests','privacy_audit','request_budget'] as $name) {
        $result[$name]=$read("SELECT * FROM {$prefix}{$name}");
    }
    $result['posts']=$read("SELECT * FROM {$wpdb->posts}");
    $result['meta']=$read("SELECT * FROM {$wpdb->postmeta}");
    foreach (['yt_news_','ytf_'] as $key) {
        $result[$key]=array_column($read($wpdb->prepare(
            'SELECT option_name,option_value FROM %i WHERE option_name LIKE %s',
            $wpdb->options,$wpdb->esc_like($key).'%')),'option_value','option_name');
    }
    return $result;
}

function rc_reset_panel(bool $review): string {
    $_GET=$review?['alpha_reset'=>'review']:[];
    ob_start();
    AlphaResetAdmin::panel();
    $_GET=[];
    return ob_get_clean();
}

function rc_reset_fields(): array {
    $panel=rc_reset_panel(true);
    if (getenv('RC_LIST_BROWSER')==='yes') file_put_contents(getcwd().'/reset.html',$panel);
    $tags=new WP_HTML_Tag_Processor($panel);
    if (!$tags->next_tag('FORM') || $tags->get_attribute('method')!=='post'
        || $tags->get_attribute('action')!==admin_url('admin-post.php')) throw new RuntimeException('Missing reset form');
    $fields=[];
    while ($tags->next_tag('INPUT')) {
        $name=$tags->get_attribute('name');
        if (isset($fields[$name]) || $tags->get_attribute('checked')!==null) throw new RuntimeException('Unsafe defaults');
        $fields[$name]=(string)$tags->get_attribute('value');
    }
    if (($fields['action']??'')!=='yt_news_alpha_reset' || ($fields['ack']??'')!=='yes'
        || ($fields['phrase']??null)!=='' || empty($fields['_wpnonce']) || empty($fields['stamp'])
        || str_contains($panel,'reader@example.org')) throw new RuntimeException('Invalid reset form');
    return ['phrase'=>'RESET YT NEWS']+$fields;
}

class RcResetReply extends RuntimeException {}
function rc_reset_post(array $fields,string $method='POST'): string {
    $fail=static fn()=>static function($message,$title,$opts){
        throw new RcResetReply('rejected-'.($opts['response']??0));
    };
    $redirect=static function(string $location,int $status) {
        parse_str((string)wp_parse_url($location,PHP_URL_QUERY),$args);
        if ($status!==303 || ($args['page']??'')!=='yt-news-tools') throw new RuntimeException('Wrong reset redirect');
        throw new RcResetReply($args['yt_news_result']??'unknown');
    };
    add_filter('wp_die_handler',$fail);
    add_filter('wp_redirect',$redirect,10,2);
    $_SERVER['REQUEST_METHOD']=$method;
    $_POST=$_REQUEST=wp_slash($fields);
    try {
        do_action('admin_post_yt_news_alpha_reset');
        throw new RuntimeException('Missing reset response');
    } catch (RcResetReply $r) {
        return $r->getMessage();
    } finally {
        remove_filter('wp_die_handler',$fail);
        remove_filter('wp_redirect',$redirect);
        $_SERVER['REQUEST_METHOD']='GET';
        $_POST=$_REQUEST=[];
    }
}

$viewer=get_user_by('login','cleanup_viewer');
$panel=rc_reset_panel(false);
rc_check('Administrator maintenance opens a review link only', $viewer instanceof WP_User
    && has_action('admin_post_yt_news_alpha_reset') && !has_action('admin_post_nopriv_yt_news_alpha_reset')
    && str_contains($panel,'alpha_reset=review') && !str_contains($panel,'<form'));
$held=RetentionHold::subjects($wpdb);
rc_check('An individual preservation hold prevents full reset',count($held['ids'])===1
    && is_wp_error(AlphaReset::preview()) && !str_contains(rc_reset_panel(true),'<form'));
rc_check('Explicitly release the synthetic hold and verify that a site hold also blocks reset',
    RetentionHold::change_subject($wpdb,$held['ids'][0],false,$held['revision'],true)===true
    && RetentionHold::change($wpdb,'active',RetentionHold::state($wpdb)['revision'],true)===true
    && is_wp_error(AlphaReset::preview())
    && RetentionHold::change($wpdb,'inactive',RetentionHold::state($wpdb)['revision'],true)===true);

$campaign=file_get_contents($work.'/campaign');
$binding=newsletter_review($page,$key);
rc_check('Reauthorize the original form for the list that will be removed',
    isset($binding['review']) && newsletter_authorize($page,$key,$binding['review'])
    && (newsletter_active_plan($page,$key)['notice']['list']??null)===$list);
$draft=(int)$wpdb->get_var("SELECT ID FROM {$wpdb->posts} WHERE post_type='yt_news_draft'");
$subject=(string)$wpdb->get_var("SELECT id FROM {$prefix}subscribers WHERE email='reader@example.org'");
$privacy=new PrivacyRequests($wpdb,$s);
rc_check('Seed closed privacy history, saved names and cached private draft',
    is_array($privacy->action('create',$subject))
    && is_array($privacy->action('cancel',$subject,$privacy->inspect($subject)['rows'][0]['id']))
    && RecordNames::rename('campaign',$campaign,'initial','Temporary campaign')==='saved'
    && RecordNames::rename('newsletter',(string)$draft,'initial','Temporary draft')==='saved'
    && get_post($draft)->post_type===NewsletterDrafts::TYPE);
if (!defined('YT_NEWS_SMTP_KEY')) define('YT_NEWS_SMTP_KEY',base64_encode(random_bytes(32)));
$delivery=['route'=>'wordpress','smtp'=>SmtpCredentials::seal(587,'fixture',bin2hex(random_bytes(24))),
    'revision'=>wp_generate_uuid4()];
rc_check('Seed a sealed offline credential without opening a connection',
    is_array($delivery['smtp']) && SmtpCredentials::state($delivery['smtp'])==='saved'
    && update_option('yt_news_delivery_v1',$delivery,false));

// Active reservations and unrelated WordPress data must stop a full reset as well.
$ids=['campaign_id'=>$campaign,'generation'=>1];
$reservation=$ids+['request_id'=>wp_generate_uuid4(),'actor_id'=>1,'action'=>'run','occurred_at'=>gmdate('Y-m-d H:i:s'),
    'units'=>1,'digest'=>str_repeat('c',64),'payload'=>'{}'];
rc_check('Seed a private rehearsal reservation and an inactive simulation',
    $wpdb->insert($prefix.'rehearsal_queue',$reservation)===1 &&
    $wpdb->insert($prefix.'newsletter_queue',['campaign_id'=>$campaign,'ordinal'=>1,'state'=>'paused','scope_mask'=>0,
        'checked_at'=>gmdate('Y-m-d H:i:s'),'seal'=>str_repeat('a',64)])===1);
$recent=AlphaReset::preview();
rc_check('A rehearsal inside the rolling hour keeps its reservation',
    is_wp_error($recent) && $recent->get_error_code()==='reset_recent'
    && $wpdb->update($prefix.'rehearsal_queue',['occurred_at'=>gmdate('Y-m-d H:i:s',time()-7200)],$ids)===1);
$foreign=['post_id'=>$draft,'meta_key'=>'other_plugin_note','meta_value'=>'keep'];
rc_check('Unrelated metadata on a draft prevents removal',
    $wpdb->insert($wpdb->postmeta,$foreign)===1 && is_wp_error(AlphaReset::preview())
    && $wpdb->delete($wpdb->postmeta,$foreign)===1);
$receipt=YTNews\NewsletterSingleRecord::PREFIX.$campaign;
rc_check('An unreadable delivery receipt cannot be silently discarded',
    add_option($receipt,'unknown-test-receipt','',false) && is_wp_error(AlphaReset::preview())
    && get_option($receipt)==='unknown-test-receipt' && delete_option($receipt));
$badKey=NewsletterTemplates::PREFIX.bin2hex(random_bytes(16));
rc_check('Invalid template data blocks reset without deleting the option',
    add_option($badKey,'unknown-test-template','',false) && is_wp_error(AlphaReset::preview())
    && get_option($badKey)==='unknown-test-template' && delete_option($badKey));
$basePlan=AlphaReset::preview();
$design=NewsletterLayout::starter('5.0.59');
$template=NewsletterTemplates::save('Private reset fixture',$design,'5.0.59',[]);
rc_check('A reusable design adds a separate reviewed count and leaves history unchanged',
    is_array($basePlan) && $basePlan['counts']['templates']===0 && is_array($template)
    && NewsletterTemplates::find($template['id'])==$template
    && ($withTemplate=AlphaReset::preview()) && is_array($withTemplate)
    && $withTemplate['counts']['templates']===1 && $withTemplate['counts']['history']===$basePlan['counts']['history']
    && $withTemplate['stamp']!==$basePlan['stamp'] && !str_contains(rc_reset_panel(true),$template['name']));
$templateKey=NewsletterTemplates::PREFIX.$template['id'];
rc_check('Template data is not autoloaded and can be found before the reset',
    $wpdb->get_var($wpdb->prepare('SELECT autoload FROM %i WHERE option_name=%s',$wpdb->options,$templateKey))==='no'
    && get_option($templateKey)!==false);

// Top up the original audience to exactly 1,000, including protected records.
$existing=$s->subscriber_count();
if (!$existing || $existing>=1000) throw new RuntimeException('Unexpected starting audience');
for ($offset=$existing;$offset<1000;$offset+=100) {
    $values=[];
    for ($i=$offset;$i<min($offset+100,1000);$i++) {
        $email='reset-'.$i.'@example.invalid';
        $hash=hash('sha256',$email);
        $values[]=$wpdb->prepare("(%s,%s,%s,%s,'unverified',UTC_TIMESTAMP(),UTC_TIMESTAMP())",wp_generate_uuid4(),$email,$hash,$hash);
    }
    if ($wpdb->query("INSERT INTO {$prefix}subscribers
        (id,email,canonical_key,folded_key,status,created_at,updated_at) VALUES ".implode(',',$values))!==count($values))
        throw new RuntimeException('Synthetic reset seed');
}
$before=rc_reset_snapshot();
$plan=AlphaReset::preview();
rc_check('Full review counts active and archived lists, all 1000 subscribers, saved mailing, draft and history',
    is_array($plan) && $plan['counts']['lists']===count($before['lists'])
    && in_array('active',array_column($before['lists'],'status'),true)
    && in_array('archived',array_column($before['lists'],'status'),true)
    && $plan['counts']['subscribers']===1000 && $plan['counts']['drafts']===1 && $plan['counts']['templates']===1
    && $plan['counts']['campaigns']===1 && $plan['counts']['history']>0
    && in_array('suppressed',array_column($before['subscribers'],'status'),true)
    && in_array('grant',array_column($before['local_consent'],'kind'),true)
    && in_array('withdraw',array_column($before['local_consent'],'kind'),true));
$fields=rc_reset_fields();
rc_check('Review renders a stamp-bound nonce with empty confirmation controls and makes no changes',
    $fields['stamp']===$plan['stamp'] && wp_verify_nonce($fields['_wpnonce'],'yt_news_alpha_reset|'.$plan['stamp'])
    && rc_reset_snapshot()===$before);
wp_set_current_user($viewer->ID);
rc_check('A subscriber cannot inspect or delete private templates',
    NewsletterTemplates::all()===[] && NewsletterTemplates::find($template['id'])===null
    && !NewsletterTemplates::remove($template['id'],$template['revision']));
rc_check('A subscriber cannot inspect or confirm a reset',rc_reset_panel(true)===''
    && is_wp_error(AlphaReset::preview()) && rc_reset_post($fields)==='rejected-403'
    && is_wp_error(AlphaReset::apply($fields['stamp'],true,'RESET YT NEWS')));
wp_set_current_user(1);
rc_check('GET, missing nonce and tampered review are rejected without writes',
    rc_reset_post($fields,'GET')==='rejected-403'
    && rc_reset_post(array_diff_key($fields,['_wpnonce'=>1]))==='rejected-403'
    && rc_reset_post(['stamp'=>str_repeat('a',64)]+$fields)==='rejected-403'
    && rc_reset_snapshot()===$before);
rc_check('Reset needs the backup acknowledgement and exact phrase',
    rc_reset_post(array_diff_key($fields,['ack'=>1]))==='reset_confirmation'
    && rc_reset_post(['phrase'=>'RESET']+$fields)==='reset_confirmation'
    && is_wp_error(AlphaReset::apply($fields['stamp'],false,'RESET YT NEWS'))
    && is_wp_error(AlphaReset::apply($fields['stamp'],true,''))
    && rc_reset_snapshot()===$before);

$sent=['kind'=>'dispatch','state'=>'accepted','subscriber_id'=>$subject];
rc_check('An in-flight confirmation blocks reset, even after review',
    $wpdb->update($prefix.'local_consent',['state'=>'sending'],$sent)===1
    && is_wp_error(AlphaReset::preview()) && rc_reset_post($fields)!=='alpha_reset_done'
    && $wpdb->update($prefix.'local_consent',['state'=>'accepted'],['kind'=>'dispatch','state'=>'sending','subscriber_id'=>$subject])===1
    && rc_reset_snapshot()===$before);
$changedTemplate=NewsletterTemplates::save('Edited reset fixture',$design,'5.0.59',[],$template['id'],$template['revision']);
rc_check('An edited template invalidates the previous reset and its stale revision cannot be deleted',
    is_array($changedTemplate) && $changedTemplate['revision']!==$template['revision']
    && !NewsletterTemplates::remove($template['id'],$template['revision'])
    && rc_reset_post($fields)==='reset_changed' && NewsletterTemplates::find($template['id'])==$changedTemplate);
$fields=rc_reset_fields();
$current=$f->list_detail($list);
rc_check('A same-count change invalidates a reviewed reset',
    $f->edit_list($list,$current['title'],'Changed since review',Foundation::list_revision($current),true)===true
    && rc_reset_post($fields)==='reset_changed' && $s->subscriber_count()===1000);
$fields=rc_reset_fields();
$ready=rc_reset_snapshot();
$skip=static function(string $sql) use ($prefix,&$intercepted): string {
    if (str_starts_with(ltrim(strtoupper($sql)),'DELETE ') && str_contains($sql,$prefix.'lists')) {
        $intercepted=true;
        return 'SELECT 1 WHERE 0';
    }
    return $sql;
};
$intercepted=false;
add_filter('query',$skip,PHP_INT_MAX);
try { $failed=rc_reset_post($fields); }
finally { remove_filter('query',$skip,PHP_INT_MAX); }
rc_check('A zero-row list deletion rolls back every table, draft and option',
    $intercepted && $failed!=='alpha_reset_done' && rc_reset_snapshot()===$ready
    && NewsletterTemplates::find($template['id'])==$changedTemplate && get_option($templateKey)!==false);
rc_check('The reviewed administrator action resets all test records',rc_reset_post($fields)==='alpha_reset_done');
$after=rc_reset_snapshot();
rc_check('Full reset clears the reviewed template and its cached value',
    NewsletterTemplates::all()===[] && NewsletterTemplates::find($template['id'])===null
    && !isset($after['yt_news_'][$templateKey]) && get_option($templateKey)===false);
$empty=['subscribers','memberships','lists','purposes','local_consent','legacy_fixture','consent_test',
    'campaigns','audience_snapshots','newsletter_approvals','newsletter_queue','rehearsal_approvals',
    'rehearsal_queue','privacy_requests'];
rc_check('The full reset clears audience, consent, withdrawals, saved mailings and historical records',
    array_filter(array_intersect_key($after,array_flip($empty)))===[] && count($after['privacy_audit'])<=1
    && NewsletterDrafts::count()===0 && get_post($draft)===null
    && !get_option('yt_news_record_name_v1_campaign_'.$campaign)
    && !get_option('yt_news_record_name_v1_newsletter_'.$draft));
rc_check('All unrelated WordPress posts, metadata and Forms options stay intact',
    $after['posts']===array_values(array_filter($ready['posts'],static fn($r)=>(int)$r['ID']!==$draft))
    && $after['meta']===array_values(array_filter($ready['meta'],static fn($r)=>(int)$r['post_id']!==$draft))
    && $ready['ytf_'] && $after['ytf_']===$ready['ytf_']);
rc_check('Mail and contact settings, request limits and dispatch inhibition survive',
    $after['yt_news_']['yt_news_delivery_v1']===serialize($delivery)
    && get_option('yt_news_delivery_v1')===$delivery && VisitorContact::status()==='ready'
    && $after['yt_news_']['yt_news_delivery_budget_v1']===$ready['yt_news_']['yt_news_delivery_budget_v1']
    && $ready['request_budget'] && $ready['request_budget']===$after['request_budget']
    && get_option(Foundation::STATE)['dispatch_inhibited']===true && $GLOBALS['rc_mail_attempts']===0);
rc_check('Replayed reset cannot change the empty database',
    rc_reset_post($fields)!=='alpha_reset_done' && rc_reset_snapshot()===$after && newsletter_options()===[]);
$cleared=AlphaReset::preview();
rc_check('An enabled journal keeps exactly one aggregate event and the review shows no remaining work',
    count($after['privacy_audit'])===1 && $after['privacy_audit'][0]['action']==='fixture_reset'
    && is_array($cleared) && array_sum($cleared['counts'])===0 && !str_contains(rc_reset_panel(true),'<form'));
$maxList=max(array_map('intval',array_column($before['lists'],'id')));
rc_check('A fresh list can immediately use the same name and notice',
    $p->save_list(0,'Één nieuwsbrief','Test',wp_generate_uuid4(),'Ik ontvang deze testbrief.','Test','nl',false)===true);
$catalog=FormsSignup::catalog();
rc_check('New list gets a higher ID, starts empty and is available for a new Forms binding',
    count($catalog)===1 && $catalog[0]['list']>$maxList && $catalog[0]['version']===1
    && count(newsletter_options())===1 && (new OptIn($wpdb))->readiness()==='ready'
    && rc_counts()===[0,0,0] && rc_reset_post($fields)!=='alpha_reset_done' && FormsSignup::catalog()===$catalog);
rc_check('An old form cannot start subscribing people to a recreated list with the same name',
    newsletter_active_plan($page,$key)===null && newsletter_review($page,$key)===null);
