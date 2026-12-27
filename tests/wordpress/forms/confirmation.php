<?php
/** Follow automatic or legacy confirmation into both anonymous WordPress visitor actions. */
declare(strict_types=1);

use YTNews\{Campaigns,CampaignAudience,Foundation,NewsletterDrafts,NewsletterLayout,OptInAdmin,OptIn,Subscribers};

if (!defined('RC_ISOLATED') || !RC_ISOLATED || PHP_SAPI!=='cli' || getenv('YT_NEWS_DISPOSABLE')!=='yes'
    || (function_exists('mail') && !(new ReflectionFunction('mail'))->isUserDefined())) exit(2);

$id=(string)$wpdb->get_var("SELECT id FROM {$prefix}subscribers WHERE email='reader@example.org' AND status='unverified'");
if (!Subscribers::valid_id($id) || is_user_logged_in()===$guest) throw new RuntimeException('Unexpected fixture identity');

// Compare protected records and other lists, including another pending membership for this same reader.
function rc_others(): string {
    global $wpdb,$prefix,$id,$list;
    $rows=[];
    foreach (['subscribers','memberships','local_consent','lists','purposes'] as $table) {
        $filter=in_array($table,['memberships','local_consent'],true)
            ? $wpdb->prepare(' WHERE subscriber_id<>%s OR list_id<>%d',$id,$list) : '';
        $rows[$table]=$wpdb->get_results("SELECT * FROM {$prefix}{$table}{$filter}",ARRAY_A);
        if (!is_array($rows[$table]) || $wpdb->last_error!=='') throw new RuntimeException('Fixture query failed');
        sort($rows[$table]);
    }
    return hash('sha256',serialize($rows));
}

function rc_events(): array {
    global $wpdb,$prefix,$id,$list;
    $rows=$wpdb->get_col($wpdb->prepare(
        "SELECT CONCAT(kind,':',state) FROM {$prefix}local_consent
         WHERE subscriber_id=%s AND list_id=%d AND source='double_opt_in' ORDER BY id",$id,$list));
    if ($wpdb->last_error!=='') throw new RuntimeException('Fixture event query failed');
    return $rows;
}

function rc_audience(string $expected): bool {
    global $wpdb,$f,$list,$work;
    $campaigns=new Campaigns($wpdb,$f);
    $audience=new CampaignAudience($wpdb,$f,$campaigns);
    $view=$audience->subscribers(file_get_contents($work.'/campaign'),[$list]);
    if (!is_array($view)) return false;
    $row=array_column($view['rows'],null,'email')['reader@example.org']??[];
    return ($row['reasons'][$list]??null)===$expected && $row['eligible']===($expected==='confirmed')
        && $view['counts']['unique']===($expected==='confirmed'?1:0);
}

// Read controls from the rendered response. No synthesized code, review binding or nonce.
function rc_inputs(string $html,string $action,string $formId=''): array {
    $tags=new WP_HTML_Tag_Processor($html);
    while ($tags->next_tag('FORM')) {
        if ($formId!=='' && $tags->get_attribute('id')!==$formId) continue;
        if ($tags->get_attribute('method')!=='post' || $tags->get_attribute('action')!==$action) break;
        $fields=[];
        while ($tags->next_tag() && $tags->get_tag()!=='FORM') {
            if ($tags->get_tag()!=='INPUT') continue;
            $name=$tags->get_attribute('name');
            if (!$name || isset($fields[$name])) throw new RuntimeException('Ambiguous control');
            if ($tags->get_attribute('type')==='checkbox') {
                if ($name!=='approve' || $tags->get_attribute('checked')!==null
                    || $tags->get_attribute('required')===null || $tags->get_attribute('value')!=='yes')
                    throw new RuntimeException('Unsafe approval');
                continue;
            }
            $fields[$name]=(string)$tags->get_attribute('value');
        }
        return $fields;
    }
    throw new RuntimeException('Missing action form');
}

// These WordPress endpoints end with exit. Inspect the nested buffer before core flushes at shutdown.
function rc_page(string $hook,callable $check): never {
    if (!has_action($hook)) throw new RuntimeException('Missing handler');
    ob_start();
    add_action('shutdown',static function () use ($check) {
        $html=ob_get_clean();
        rc_check('Action returns a complete private page',str_starts_with($html,'<!doctype html>') && str_ends_with($html,'</html>'));
        $check($html);
        rc_done();
    },-100);
    do_action($hook);
    throw new RuntimeException('Handler returned unexpectedly');
}

$queued=['intent:queued','dispatch:queued'];
$sent=['intent:handed_off','dispatch:released','intent:pending','dispatch:accepted'];
$granted=['intent:handed_off','dispatch:released','intent:consumed','dispatch:accepted','grant:recorded'];
$withdrawn=[...$granted,'withdraw:recorded'];
$endpoint=admin_url('admin-post.php');
if ($phase==='journey_prepare') {
    $other=(int)$wpdb->get_var("SELECT id FROM {$prefix}lists WHERE status='active' AND purpose_version>0 AND id<>".(int)$list." ORDER BY id LIMIT 1");
    rc_check('Add independent pending membership for the same reader',$other>0 && $s->membership($id,$other,false)===true);
    $campaigns=new Campaigns($wpdb,$f);
    $draft=NewsletterDrafts::create('Read-only audience check',NewsletterLayout::starter('5.0.59'),'5.0.59');
    $review=$campaigns->review($draft['id']);
    $campaign=wp_generate_uuid4();
    rc_check('Prepare a private mailing for eligibility checks without approving delivery',
        is_array($review) && $campaigns->prepare($campaign,$draft['id'],1,$review['artifact']->digest,'wordpress')===true);
    file_put_contents($work.'/campaign',$campaign);
    file_put_contents($work.'/others',rc_others());
    rc_check('The pending reader remains ineligible after form revocation, reactivation and release checks',
        rc_events()===($upgrade?$queued:$sent) && rc_audience('pending')
        && (OptInAdmin::states($id)[$list]??'')===($upgrade?'queued':'awaiting'));
    rc_check('An intercepting mail plugin blocks native delivery review',
        !YTNews\WordPressMail::nativePath($reason) && $reason==='hook:pre_wp_mail');
    rc_done();
}

if ($phase==='journey_review') {
    rc_check('Native review uses core WordPress with an inert final transport',
        OptIn::allowed() && (new OptIn($wpdb))->readiness()==='ready' && YTNews\WordPressMail::nativePath()!==null
        && !has_action('admin_post_nopriv_yt_news_opt_in') && function_exists('mail'));
    ob_start();
    OptInAdmin::panel($s->detail($id),OptInAdmin::states($id));
    $fields=rc_inputs(ob_get_clean(),$endpoint,'yt-news-opt-in-'.$list);
    rc_check('Rendered subscriber review identifies the current notice without accepting a recipient',
        $fields['step']==='review' && $fields['subscriber']===$id && $fields['list']===(string)$list
        && $fields['version']==='1' && $fields['action']==='yt_news_opt_in' && !isset($fields['to']));
    $fields['from']='sender@example.org';
    $_POST=$_REQUEST=wp_slash($fields);
    $_SERVER['REQUEST_METHOD']='POST';
    rc_page('admin_post_yt_news_opt_in',static function(string $html) use ($work,$queued,$endpoint) {
        $approval=rc_inputs($html,$endpoint,'yt-news-opt-in-approve');
        rc_check('Review shows the sole recipient, effective sender, route, list and exact Dutch notice',
            str_contains($html,'reader@example.org') && str_contains($html,'sender@example.org')
            && str_contains($html,'WordPress mail') && str_contains($html,'Één nieuwsbrief')
            && str_contains($html,'Ik ontvang deze testbrief.') && str_contains($html,'name="approve"')
            && $approval['step']==='send' && !isset($approval['approve']) && !isset($approval['to']));
        rc_check('Review alone does not grant consent or reach mail',
            rc_events()===$queued && $GLOBALS['rc_mail_hooks']===0 && !file_exists($work.'/confirmation.eml'));
        file_put_contents($work.'/approval',json_encode($approval,JSON_THROW_ON_ERROR));
    });
}

if (in_array($phase,['journey_deny','journey_send','journey_repeat'],true)) {
    $fields=json_decode(file_get_contents($work.'/approval'),true,flags:JSON_THROW_ON_ERROR);
    class RcOptInReply extends RuntimeException {}
    add_filter('wp_die_handler',static fn()=>static function($message,$title,$opts){
        throw new RcOptInReply('rejected-'.($opts['response']??0));
    });
    add_filter('wp_redirect',static function(string $location,int $status) use ($id) {
        parse_str((string)wp_parse_url($location,PHP_URL_QUERY),$args);
        if ($status!==303 || ($args['subscriber']??'')!==$id) throw new RuntimeException('Wrong redirect');
        throw new RcOptInReply($args['optin']??'');
    },10,2);
    $submit=static function(array $input) {
        $_POST=$_REQUEST=wp_slash($input);
        $_SERVER['REQUEST_METHOD']='POST';
        try { do_action('admin_post_yt_news_opt_in'); }
        catch (RcOptInReply $r) { return $r->getMessage(); }
        throw new RuntimeException('Missing reply');
    };
    $approved=$fields+['approve'=>'yes'];
    if ($phase==='journey_deny') {
        rc_check('Missing approval, changed sender and substituted recipient all fail closed',
            $submit($fields)==='rejected-403' && $submit(['from'=>'other@example.org']+$approved)==='rejected-403'
            && $submit($approved+['to'=>'other@example.org'])==='rejected-403'
            && rc_events()===$queued && $GLOBALS['rc_mail_hooks']===0);
        rc_done();
    }
    $reply=$submit($approved);
    if ($phase==='journey_send') {
        rc_check('Approved request reaches the private mail recorder exactly once',
            $reply==='accepted' && $GLOBALS['rc_mail_hooks']===1 && is_file($work.'/confirmation.eml'));
        rc_check('Accepted handoff is pending and ineligible until explicit confirmation',
            rc_events()===$sent && (OptInAdmin::states($id)[$list]??'')==='awaiting' && rc_audience('pending'));
    } else {
        rc_check('Reusing the approval cannot issue a second message',
            in_array($reply,['changed','repeated'],true) && $GLOBALS['rc_mail_hooks']===0 && rc_events()===$sent);
    }
    rc_done();
}

if ($guest) {
    [, $type,$step]=explode('_',$phase);
    $confirm=$type==='confirm';
    $action=$confirm?'yt_news_confirm_subscription':'yt_news_unsubscribe';
    $url=$endpoint.'?action='.$action;
    $code=file_get_contents($work.'/'.$type.'.code');
    $_SERVER['REQUEST_URI']='/wp-admin/admin-post.php?action='.$action;
    $_SERVER['REQUEST_METHOD']=$step==='entry'?'GET':'POST';
    $_GET=['action'=>$action];
    if ($step==='entry') {
        $_POST=[];
    } elseif ($step==='preview') {
        $inputs=rc_inputs(file_get_contents($work.'/'.$type.'-entry.html'),$url);
        if ($inputs!==['step'=>'preview','token'=>'']) throw new RuntimeException('Invalid entry defaults');
        $_POST=['token'=>$code]+$inputs;
    } else {
        $_POST=rc_inputs(file_get_contents($work.'/'.$type.'.html'),$url);
        if ($_POST['token']!==$code || $_POST['step']!==$type || empty($_POST['review']))
            throw new RuntimeException('Invalid decision form');
        if ($step!=='implicit') $_POST+=($confirm?['confirm'=>'yes']:['scope'=>'list']);
    }
    $_REQUEST=$_POST+$_GET;
    if ($designed && $step==='entry' && $confirm) {
        $original = [$_POST,$_GET,$_REQUEST,$GLOBALS['shortcode_tags']];
        $safe = true;
        foreach (['none','disabled','zero','double','code','hidden','link','form','script','missing','noise','throw','twice'] as $test_layout) {
            ob_start();
            $sentLayout = YTNews\SubscriptionLayout::show('yt-news-confirm','Test','<h1>Test</h1><footer></footer>','SampleNonce');
            $safe = ob_get_clean()==='' && !$sentLayout && $safe && YTNews\SubscriptionLayout::slot([])===''
                && [$_POST,$_GET,$_REQUEST,$GLOBALS['shortcode_tags']]===$original;
        }
        unset($test_layout);
        // Emit no output until the actual handler has sent its headers.
        if (!$safe) throw new RuntimeException('Unexpected design or leaked state');
    }
    rc_page('admin_post_nopriv_'.$action,static function(string $html) use (
        $work,$confirm,$type,$step,$code,$sent,$granted,$withdrawn,$designed
    ) {
        if ($designed) {
            $state = match ($step) {
                'entry','preview'=>$confirm?'confirm':'unsubscribe',
                'accept'=>$confirm?'confirmed':'unsubscribed',
                'replay'=>$confirm?'invalid':'unsubscribed',
                default=>'invalid',
            };
            // A nonce can contain YTN. Only the complete slot marker from SubscriptionLayout is a leak.
            rc_check('Private visitor layout for '.$type.' '.$step.' selects '.$state,
                str_contains($html,'Édition yt-news-'.$state.'</div>') && str_contains($html,'uk-h3')
                && str_contains($html,'/css/theme.css?v=') && str_contains($html,'background-color:#f0f3ff')
                && !str_contains($html,'offsite.example.org') && !str_contains($html,'unwanted')
                && !str_contains($html,'display:none"') && !str_contains($html,'Sample newsletter')
                && preg_match('/YTN[0-9a-f]{48}/',$html)===0 && substr_count($html,'class="yt-news-subscription ')===1);
            if ($confirm && $step==='entry') rc_check('Thirteen invalid designs preserve the fallback and request state',true);
            if ($step==='preview') rc_check('Protected action receives only the configured button style',
                str_contains($html,'uk-button-secondary') && substr_count($html,$code)===1);
        } else {
            rc_check('Without a matching template the standalone response is intact',
                !str_contains($html,'yt-news-layout') && !str_contains($html,'rel="stylesheet"'));
        }
        $before=$confirm?$sent:$granted;
        if ($step==='entry') {
            rc_check($type.' link alone shows a code form without changing consent',
                str_contains($html,'id="preview"') && !str_contains($html,$code) && rc_events()===$before);
            file_put_contents($work.'/'.$type.'-entry.html',$html);
        } elseif ($step==='preview') {
            rc_check($type.' preview shows the selected list and choices without changing consent',
                str_contains($html,'Één nieuwsbrief') && !str_contains($html,'reader@example.org')
                && ($confirm ? str_contains($html,'Ik ontvang deze testbrief.') && str_contains($html,'Consent notice version 1')
                    : str_contains($html,'name="scope" value="list"') && str_contains($html,'name="scope" value="all"'))
                && rc_events()===$before);
            file_put_contents($work.'/'.$type.'.html',$html);
        } elseif ($step==='implicit') {
            rc_check($type.' requires an explicit button choice',str_contains($html,'role="alert"') && rc_events()===$before);
        } elseif ($confirm && $step!=='accept') {
            rc_check('Used confirmation cannot grant consent again, including after withdrawal',
                str_contains($html,'role="alert"') && rc_events()===($step==='after'?$withdrawn:$granted));
        } elseif ($confirm) {
            rc_check('Explicit confirmation consumes the proof and records exactly one grant',
                str_contains($html,'>Subscription confirmed</h1>') && rc_events()===$granted);
        } else {
            rc_check('List-only withdrawal is idempotent and keeps historical evidence',
                str_contains($html,'You have unsubscribed from this list.') && rc_events()===$withdrawn);
        }
        rc_check($type.' leaves other memberships, suppressions and notices unchanged',
            hash_equals(file_get_contents($work.'/others'),rc_others()));
    });
}

if ($phase==='journey_eligible' || $phase==='journey_excluded') {
    $eligible=$phase==='journey_eligible';
    $row=$wpdb->get_var($wpdb->prepare("SELECT status FROM {$prefix}memberships WHERE subscriber_id=%s AND list_id=%d",$id,$list));
    rc_check($eligible?'Audience review admits exactly the confirmed reader':'Withdrawal removes eligibility despite the prior grant',
        $row===($eligible?'pending':'removed') && rc_audience($eligible?'confirmed':'withdrawn')
        && (OptInAdmin::states($id)[$list]??null)===($eligible?'confirmed':null)
        && rc_events()===($eligible?$granted:$withdrawn));
    if ($eligible && !$upgrade) {
        // Audience review sets its own transaction isolation. Save and restore only the
        // disposable reader's automatic receipt outside that read-only transaction.
        $receipt=$wpdb->get_row($wpdb->prepare(
            "SELECT id,digest FROM {$prefix}local_consent WHERE subscriber_id=%s AND list_id=%d
             AND source='double_opt_in' AND kind='dispatch' AND state='accepted' AND actor_id=0",$id,$list),ARRAY_A);
        rc_check('The automatic dispatch has a delivery receipt',
            $receipt && preg_match('/\A[a-f0-9]{64}\z/',$receipt['digest'])===1);
        rc_check('Remove only the automatic dispatch proof from the disposable reader',
            $wpdb->update($prefix.'local_consent',['digest'=>''],$receipt)===1);
        try {
            rc_check('Missing automatic delivery evidence removes eligibility from a confirmed signup',rc_audience('invalid'));
        } finally {
            rc_check('Restore the original automatic delivery proof',
                $wpdb->update($prefix.'local_consent',['digest'=>$receipt['digest']],['id'=>$receipt['id'],'digest'=>''])===1);
        }
        rc_check('Intact automatic and visitor records restore eligibility',rc_audience('confirmed'));
    }
    require __DIR__.'/easy-send.php';
    rc_check('No snapshot for the eligibility probe, no approval, queue or changes to protected records',
        get_option(Foundation::STATE)['dispatch_inhibited']===true
        && $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$prefix}audience_snapshots WHERE campaign_id=%s",
            file_get_contents($work.'/campaign')))==='0'
        && $wpdb->get_var("SELECT COUNT(*) FROM {$prefix}newsletter_approvals")==='0'
        && $wpdb->get_var("SELECT COUNT(*) FROM {$prefix}rehearsal_approvals")==='0'
        && $wpdb->get_var("SELECT COUNT(*) FROM {$prefix}newsletter_queue")==='0'
        && hash_equals(file_get_contents($work.'/others'),rc_others()));
    rc_done();
}
