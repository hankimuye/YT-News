<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/** Final review and private receipt. Delivery has its own separate review and consent checks. */
final class NewsletterApprovalAdmin
{
    private const INIT='yt_news_init_newsletter_approvals';
    private const CHECK='yt_news_check_messages';
    private const READINESS='yt_news_check_delivery_readiness';
    private const APPROVE='yt_news_approve_newsletter';
    private const INIT_QUEUE='yt_news_init_newsletter_queue';
    private const PREPARE_QUEUE='yt_news_prepare_newsletter_queue';
    private const CHECK_QUEUE='yt_news_check_newsletter_queue';
    private const SIMULATE='yt_news_simulate_newsletter_batch';
    private const CLOSE_ATTEMPTS='yt_news_close_newsletter_attempts';
    private const START='yt_news_start_newsletter_simulation';
    private const PAUSE='yt_news_pause_newsletter_simulation';
    private const STOP_FROM_LIST='yt_news_pause_saved_simulation';

    public function __construct(private NewsletterApprovals $approvals) {}

    public function register(): void
    {
        (new NewsletterSingleAdmin($this->approvals))->register();
        (new NewsletterGuided($this->approvals))->register();
        (new NewsletterGroupAdmin($this->approvals))->register();
        (new NewsletterGroupDelivery($this->approvals))->register();
        add_action('admin_post_'.self::CHECK,[$this,'check']);
        add_action('admin_post_'.self::READINESS,[$this,'requestReadiness']);
        add_action('admin_post_'.self::INIT,fn()=>$this->submit(true));
        add_action('admin_post_'.self::APPROVE,fn()=>$this->submit(false));
        foreach ([self::INIT_QUEUE,self::PREPARE_QUEUE,self::CHECK_QUEUE,self::SIMULATE,self::CLOSE_ATTEMPTS,
            self::START,self::PAUSE,self::STOP_FROM_LIST] as $action) {
            add_action('admin_post_'.$action,fn()=>$this->submitQueue($action));
        }
    }

    private static function stop(string $message,int $status): never
    {
        wp_die(esc_html($message),'',['response'=>$status,'back_link'=>true]);
        exit;
    }

    private static function nonce(string $action,array $fields,array $cursor): string
    {
        return CampaignAdmin::scope(implode('|',[$action,...array_values($fields)]),$cursor);
    }

    private function submit(bool $setup): never
    {
        global $wpdb;
        NewsletterPreview::headers();
        $action=$setup ? self::INIT : self::APPROVE;
        $cursor=CampaignAdmin::cursor($_POST);
        $fields=[];
        $names=['campaign','subscriber_selection'];
        if (!$setup) { array_push($names,'request_id','digest'); }
        foreach ($names as $key) {
            $fields[$key]=is_string($_POST[$key]??null) ? wp_unslash($_POST[$key]) : '';
        }
        if (($_SERVER['REQUEST_METHOD']??'')!=='POST' || ($_POST['action']??null)!==$action
            || !NewsletterApprovals::allowed() || ($setup && !Access::can(Access::SETUP))
            || !RestoreGuard::open($wpdb) || $cursor===false || !Campaigns::validId($fields['campaign'])
            || !Campaigns::validId($fields['subscriber_selection']) || (!$setup && (!Campaigns::validId($fields['request_id'])
                || !CampaignAudiencePlan::hex($fields['digest'])))
            || !is_string($_POST['_wpnonce']??null)
            || !wp_verify_nonce(wp_unslash($_POST['_wpnonce']),self::nonce($action,$fields,$cursor))) {
            self::stop(__('Permission denied.','yt-news'),403);
        }
        $campaign=$fields['campaign'];
        $id=$fields['subscriber_selection'];
        if ($setup) {
            if (!$this->approvals->initialize($campaign,$id)) {
                self::stop(__('Newsletter approvals could not be set up. Reopen the selection and check the site setup.','yt-news'),409);
            }
        } else {
            if (($_POST['ack']??null)!=='yes') {
                self::stop(__('Confirm that you have checked the newsletter, sender and recipients.','yt-news'),422);
            }
            $articleIssue = null;
            if (!$this->approvals->approve($campaign,$id,$fields['request_id'],$fields['digest'],true,$articleIssue)) {
                if ($articleIssue) { self::stop($articleIssue->get_error_message(),409); }
                self::stop(__('Approval could not be confirmed. Reopen the saved mailing to check its status and review any changes. Nothing was sent.','yt-news'),409);
            }
        }
        $url=CampaignAdmin::reviewUrl($campaign,['subscriber_selection'=>$id,'newsletter_review'=>'1']+$cursor);
        if (!wp_safe_redirect($url,303)) { self::stop(__('Permission denied.','yt-news'),403); }
        exit;
    }

    private static function form(bool $setup,array $view,array $cursor): void
    {
        $action=$setup ? self::INIT : self::APPROVE;
        $id=$setup ? 'yt-news-init-newsletter-approvals' : 'yt-news-approve-newsletter';
        $fields=['campaign'=>$view['parent']['id'],'subscriber_selection'=>$view['saved']['id']];
        if (!$setup) { $fields+=['request_id'=>wp_generate_uuid4(),'digest'=>$view['digest']]; }
        echo '<form id="'.esc_attr($id).'" class="ytn-decision" method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
        foreach (['action'=>$action]+$fields+$cursor as $name=>$value) {
            echo '<input type="hidden" name="'.esc_attr($name).'" value="'.esc_attr($value).'">';
        }
        wp_nonce_field(self::nonce($action,$fields,$cursor),'_wpnonce',false);
        if ($setup) {
            echo '<p>'.esc_html__('Set up a private record of approvals once for this site. You will return here to review the newsletter.','yt-news').'</p>';
        } else {
            echo '<label><input type="checkbox" name="ack" value="yes" required> <span>'
                .esc_html__('I have checked the message, sender and recipients. I approve this newsletter.','yt-news').'</span></label>'
                .'<p>'.esc_html__('Approval records this version and checks consent again. It does not send or schedule email.','yt-news').'</p>';
        }
        echo '<button type="submit" class="button button-primary">'.($setup
            ? esc_html__('Set up newsletter approvals','yt-news') : esc_html__('Approve newsletter','yt-news')).'</button></form>';
    }

    public static function blocked(string $reason): string
    {
        return match ($reason) {
            'sender'=>__('Open the draft’s email settings and enter real sender, reply and contact addresses. Then select recipients from the updated preview.','yt-news'),
            'contact'=>__('Choose a published contact page under Settings → Contact before approval.','yt-news'),
            'images'=>__('A newsletter image changed. Check the draft and select recipients from the updated preview.','yt-news'),
            'selection'=>__('The saved recipients or their consent have changed. Check the selection and review current subscribers.','yt-news'),
            'route'=>__('The sender or mail method could not be verified. Check Settings → Email delivery and your mail plugin.','yt-news'),
            default=>__('Newsletter approval is unavailable. Check your permissions and site setup.','yt-news'),
        };
    }

    /** The message is the exact frozen copy. The From line here reflects any mail plugin override. */
    private static function overview(array $view,?array $easyCursor=null): void
    {
        $mail=$view['parent']['artifact'];
        $profile=$mail->profile;
        $route=$view['route'];
        $group=$view['saved'];
        echo '<h3 class="ytn-final-subject"><bdi>'.NewsletterPreview::literal($profile['subject']).'</bdi></h3>'
            .'<div class="ytn-final-grid"><div data-newsletter-sender><dl>';
        foreach ([
            [__('From','yt-news'),$route['sender'].' <'.$route['from'].'>'],
            [__('Reply to','yt-news'),$profile['reply']],
            [__('Footer contact','yt-news'),$profile['contact']],
            [__('Delivery method','yt-news'),$route['label']],
        ] as [$label,$value]) {
            echo '<dt>'.esc_html($label).'</dt><dd><bdi>'.NewsletterPreview::literal($value).'</bdi></dd>';
        }
        echo '</dl>';
        if ($profile['sender']!==$route['sender'] || $profile['from']!==$route['from']) {
            echo '<p>'.esc_html__('Your mail setup overrides the sender saved in the draft. The From line above shows the sender you are approving.','yt-news').'</p>';
        }
        echo '</div><div data-newsletter-recipients>'.esc_html__('Eligible subscribers','yt-news')
            .' <strong data-recipient-count>'.(int)$group['counts']['unique'].'</strong><ul>';
        foreach ($group['lists'] as $list) { echo '<li><bdi>'.NewsletterPreview::literal($list['title']).'</bdi></li>'; }
        echo '</ul>';
        if ($easyCursor!==null) {
            if (isset($view['counts'])) {
                echo '<p>'.esc_html__('Excluded subscribers','yt-news').' <strong>'.(int)$view['counts']['excluded'].'</strong><br>'
                    .esc_html__('Duplicate entries removed','yt-news').' <strong>'.(int)$view['counts']['duplicates'].'</strong></p>';
            }
            $query=['subscriber_review'=>'1','lists'=>array_column($group['lists'],'id'),'return_to_review'=>$group['id']]+$easyCursor;
            echo '<a href="'.esc_url(CampaignAdmin::reviewUrl($view['parent']['id'],$query)).'">'
                .esc_html__('View subscribers','yt-news').'</a>';
        } else {
            echo '<p>'.esc_html__('Each subscriber counts once. The saved selection still matches current consent.','yt-news').'</p>';
        }
        echo '</div></div>';
        foreach ($mail->warnings as $warning) { echo '<p>'.NewsletterPreview::literal($warning).'</p>'; }
        if ($easyCursor!==null) { echo '<details><summary>'.esc_html__('Preview email','yt-news').'</summary>'; }
        if ($mail->images) { echo '<p>'.esc_html__('Saved previews show image descriptions because the original files can change.','yt-news').'</p>'; }
        echo '<iframe sandbox="" referrerpolicy="no-referrer" title="'.esc_attr__('HTML email preview','yt-news')
            .'" width="100%" height="420" srcdoc="'.NewsletterPreview::literal(NewsletterPreview::sandbox($mail,false)).'"></iframe>'
            .'<details><summary>'.esc_html__('Plain text','yt-news').'</summary><pre id="yt-news-plain" dir="'.esc_attr($profile['dir']).'">'
            .NewsletterPreview::literal($mail->text).'</pre></details>';
        if ($easyCursor!==null) { echo '</details>'; }
    }

    public function review(string $campaign,string $id,array $cursor): void
    {
        $view=$this->approvals->review($campaign,$id);
        $guided=NewsletterSingle::allowed();
        $easy=$guided && !InterfaceMode::advanced();
        $change=$easy && is_array($view);
        $back=$change ? ['lists'=>array_column($view['saved']['lists'],'id')] : ['subscriber_selection'=>$id];
        echo '<section id="yt-news-final-review" class="ytn-review ytn-final" aria-labelledby="ytn-final-heading"><div class="ytn-review-head">'
            .'<h2 id="ytn-final-heading">'.esc_html__('Review and send','yt-news').'</h2>'
            .'<a class="button" href="'.esc_url(CampaignAdmin::reviewUrl($campaign,$back+$cursor)).'">'
            .($change ? esc_html__('Change lists','yt-news') : esc_html__('Back to recipients','yt-news')).'</a></div>';
        if (is_string($view)) {
            echo '<p role="alert">'.esc_html(self::blocked($view)).'</p>';
        } elseif (($check = Campaigns::checkArticles($view['parent'])) !== true) {
            echo '<p role="alert">'.esc_html($check->get_error_message()).'</p>';
        } else {
            self::overview($view,$easy ? $cursor : null);
            if ($guided) {
                (new NewsletterGuided($this->approvals))->form($view,$cursor,null,$easy);
                echo '<details class="ytn-advanced"'.(InterfaceMode::advanced()?' open':'').'><summary>'
                    .esc_html__('Advanced checks','yt-news').'</summary>';
            }
            if ($guided && $view['saved']['counts']['unique']>=2) {
                echo '<p>'.esc_html__('To check a small group without sending, approve the newsletter here. Then open Advanced checks on the approved mailing.','yt-news').'</p>';
            }
            if ($this->approvals->ready()) { self::form(false,$view,$cursor); }
            elseif ($this->approvals->needsSetup() && Access::can(Access::SETUP)) { self::form(true,$view,$cursor); }
            else { echo '<p role="alert">'.esc_html__('Ask an administrator to set up newsletter approvals.','yt-news').'</p>'; }
            if ($guided) { echo '</details>'; }
        }
        echo '</section>';
    }

    /** Keep the result private to this administrator, session and exact decision for ten minutes. */
    private static function resultKey(array $fields,int $when): string
    {
        return self::nonce('yt_news_message_result',$fields,[]).'|'.$when;
    }

    private static function checked(array $fields): bool
    {
        $value=$_GET['message_check']??'';
        if (!is_string($value) || !preg_match('/\A([0-9]{10})-([a-zA-Z0-9]{10})\z/',$value,$parts)) { return false; }
        $when=(int)$parts[1];
        $age=time()-$when;
        return $age>=0 && $age<=600 && wp_verify_nonce($parts[2],self::resultKey($fields,$when))!==false;
    }

    /** A receipt form is valid for just one operation on this approved copy. */
    private static function receiptPost(string $action): array
    {
        global $wpdb;
        NewsletterPreview::headers();
        $cursor=CampaignAdmin::cursor($_POST);
        $fields=[];
        $names=['campaign','digest'];
        // Pausing must survive progress made since the screen opened.
        $versioned=in_array($action,[self::SIMULATE,self::CLOSE_ATTEMPTS,self::START],true);
        $automatic=in_array($action,[self::START,self::PAUSE,self::STOP_FROM_LIST],true);
        if ($versioned) { $names[]='revision'; }
        if ($automatic) { $names[]='generation'; }
        foreach ($names as $name) {
            $fields[$name]=is_string($_POST[$name]??null) ? wp_unslash($_POST[$name]) : '';
        }
        if (($_SERVER['REQUEST_METHOD']??'')!=='POST' || ($_POST['action']??null)!==$action
            || ($action===self::INIT_QUEUE && !Access::can(Access::SETUP))
            || (($versioned || $automatic || $action===self::READINESS) && !Access::can(Access::OPERATE))
            || ($versioned && !CampaignAudiencePlan::hex($fields['revision']))
            || ($automatic && !CampaignAudiencePlan::hex($fields['generation']))
            || ($action===self::START && !RehearsalWorker::canManage())
            || !NewsletterApprovals::allowed() || !RestoreGuard::open($wpdb) || $cursor===false
            || !Campaigns::validId($fields['campaign']) || !CampaignAudiencePlan::hex($fields['digest'])
            || !is_string($_POST['_wpnonce']??null)
            || !wp_verify_nonce(wp_unslash($_POST['_wpnonce']),self::nonce($action,$fields,$cursor))) {
            self::stop(__('Permission denied.','yt-news'),403);
        }
        return [$fields,$cursor];
    }

    /** The redirect carries permission to recheck this mailing, never a cached result. */
    public function requestReadiness(): never
    {
        [$fields,$cursor]=self::receiptPost(self::READINESS);
        $decision=$this->approvals->history($fields['campaign']);
        if (!is_array($decision) || !hash_equals($decision['digest'],$fields['digest'])) {
            self::stop(__('Reopen the saved mailing to check its current approval.','yt-news'),409);
        }
        $when=time();
        $key=self::nonce('yt_news_readiness_result',$fields,$cursor).'|'.$when;
        $url=CampaignAdmin::reviewUrl($fields['campaign'],['readiness_check'=>$when.'-'.wp_create_nonce($key)]+$cursor);
        if (!wp_safe_redirect($url.'#yt-news-delivery-readiness',303)) {
            self::stop(__('Permission denied.','yt-news'),403);
        }
        exit;
    }

    private function readiness(array $decision,array $cursor,bool $current,bool $available): void
    {
        if (!Access::can(Access::OPERATE)) { return; }
        $fields=['campaign'=>$decision['campaign'],'digest'=>$decision['digest']];
        $value=$_GET['readiness_check']??null;
        $report=null;
        if (is_string($value) && preg_match('/\A([0-9]{10})-([a-zA-Z0-9]{10})\z/',$value,$parts)) {
            $when=(int)$parts[1];
            $age=time()-$when;
            $key=self::nonce('yt_news_readiness_result',$fields,$cursor).'|'.$when;
            if ($age>=0 && $age<=600 && wp_verify_nonce($parts[2],$key)!==false) {
                $report=NewsletterReadiness::inspect($this->approvals,$decision);
            }
        }
        NewsletterReadinessAdmin::panel($report,$value!==null,static function() use ($fields,$cursor): void {
            self::receiptForm(self::READINESS,__('Check delivery readiness','yt-news'),$fields,$cursor);
        });
        if ($available && $current && ($report['passed']??false)) {
            (new NewsletterSingleAdmin($this->approvals))->panel($decision,$cursor,true);
        }
    }

    public function check(): never
    {
        [$fields,$cursor]=self::receiptPost(self::CHECK);
        if (!$this->approvals->checkMessages($fields['campaign'],$fields['digest'])) {
            self::stop(__('The individual emails could not be verified. Check the approval, sender and recipients. If the newsletter is close to 100 KiB, shorten it and try a new mailing. Nothing was sent.','yt-news'),409);
        }
        $when=time();
        $result=$when.'-'.wp_create_nonce(self::resultKey($fields,$when));
        $url=CampaignAdmin::reviewUrl($fields['campaign'],['message_check'=>$result]+$cursor);
        if (!wp_safe_redirect($url.'#yt-news-message-result',303)) { self::stop(__('Permission denied.','yt-news'),403); }
        exit;
    }

    private function submitQueue(string $action): never
    {
        [$fields,$cursor]=self::receiptPost($action);
        $queue=$this->approvals->queue();
        $campaign=$fields['campaign'];
        $digest=$fields['digest'];
        $ok=match ($action) {
            self::INIT_QUEUE=>$queue->initialize($campaign,$digest),
            self::PREPARE_QUEUE=>$queue->prepare($campaign,$digest),
            self::CHECK_QUEUE=>$queue->check($campaign,$digest),
            self::SIMULATE=>$queue->simulate($campaign,$digest,$fields['revision']),
            self::START=>NewsletterWorker::start($campaign,$digest,$fields['revision'],$fields['generation']),
            self::PAUSE,self::STOP_FROM_LIST=>NewsletterWorker::pause($campaign,$fields['generation']),
            self::CLOSE_ATTEMPTS=>$queue->closeUncertain($campaign,$digest,$fields['revision']),
        };
        // A form may have been opened before a different mailing used the last slot.
        if (!$ok && !($action===self::SIMULATE && $queue->throttled())) {
            self::stop(match ($action) {
                self::START=>__('Could not start automatic simulation. Reopen the mailing to check the queue and WP-Cron status.','yt-news'),
                self::PAUSE,self::STOP_FROM_LIST=>__('Could not confirm the pause. A batch may still be running. Reopen the mailing to check progress.','yt-news'),
                self::INIT_QUEUE=>__('Could not set up the delivery queue. Reopen the mailing and check the site setup.','yt-news'),
                self::PREPARE_QUEUE=>__('Could not prepare the queue. Reopen the mailing and check the approval and individual emails. Nothing was sent.','yt-news'),
                self::CHECK_QUEUE=>__('Could not verify the queue. Check the sender, delivery method and saved selection. The last counts may be out of date. Nothing was sent.','yt-news'),
                self::SIMULATE=>__('YT News could not confirm the whole batch. Reopen the mailing and check the totals for uncertain attempts. If the problem continues, check the sender, delivery method and saved selection. No email was sent.','yt-news'),
                self::CLOSE_ATTEMPTS=>__('YT News could not confirm that the uncertain attempts were closed. Reopen the mailing and check the totals. No email was sent.','yt-news'),
            },409);
        }
        $url=$action===self::STOP_FROM_LIST
            ? add_query_arg(['page'=>CampaignAdmin::SLUG]+$cursor,admin_url('admin.php'))
            : CampaignAdmin::reviewUrl($campaign,$cursor).'#yt-news-delivery-queue';
        if (!wp_safe_redirect($url,303)) { self::stop(__('Permission denied.','yt-news'),403); }
        exit;
    }

    /** Provide an independent stop control even if the active mailing no longer loads. */
    public static function savedMailings(array $cursor): void
    {
        $fields=NewsletterWorker::activeMailing();
        if (!$fields) { return; }
        $url=CampaignAdmin::reviewUrl($fields['campaign'],$cursor).'#yt-news-delivery-queue';
        echo '<div class="notice notice-info inline"><p>'
            .esc_html__('Automatic simulation is on.','yt-news').' <a href="'.esc_url($url).'">'
            .esc_html__('View progress','yt-news').'</a></p>';
        self::receiptForm(self::STOP_FROM_LIST,__('Pause automatic simulation','yt-news'),$fields,$cursor);
        echo '</div>';
    }

    private static function receiptForm(string $action,string $label,array $fields,array $cursor): void
    {
        echo '<form id="'.esc_attr(str_replace('_','-',$action)).'" method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
        foreach (['action'=>$action]+$fields+$cursor as $name=>$value) {
            echo '<input type="hidden" name="'.esc_attr($name).'" value="'.esc_attr($value).'">';
        }
        wp_nonce_field(self::nonce($action,$fields,$cursor),'_wpnonce',false);
        $secondary=in_array($action,[self::CHECK,self::CHECK_QUEUE,self::START,self::READINESS],true);
        echo '<button type="submit" class="button'.($secondary?'':' button-primary').'">'.esc_html($label).'</button></form>';
    }

    private static function checkForm(array $decision,array $view,array $cursor): void
    {
        $fields=['campaign'=>$decision['campaign'],'digest'=>$decision['digest']];
        $checked=self::checked($fields);
        echo '<div class="ytn-check-status ytn-copy-check" role="status"';
        if ($checked) {
            $count=$decision['count'];
            $permissions=$view['saved']['counts']['eligible_scopes'];
            echo ' id="yt-news-message-result" tabindex="-1" data-count="'.$count.'" data-permissions="'.$permissions.'" data-links="'.(2*$count).'">'
                .'<strong>'.esc_html__('Check complete','yt-news').'</strong>'
                .'<dl><div><dt>'.esc_html__('Emails checked','yt-news').'</dt><dd>'.$count.'</dd></div>'
                .'<div><dt>'.esc_html__('Personal unsubscribe links','yt-news').'</dt><dd>'.(2*$count).'</dd></div></dl>'
                .'<p>'.esc_html__('Both HTML and plain text passed. The private copies were discarded. This check leaves the queue unchanged.','yt-news').'</p>';
        } else {
            echo '><strong>'.esc_html__('Approved. Approval alone sends no email.','yt-news').'</strong>'
                .'<p>'.esc_html__('Check one email per reader with two private links to leave the lists used for this newsletter or all newsletters. The preview keeps both links inactive.','yt-news').'</p>';
        }
        self::receiptForm(self::CHECK,__('Check individual emails','yt-news'),$fields,$cursor);
        echo '</div>';
    }

    private static function refreshUrl(string $campaign,array $cursor): string
    {
        $url=CampaignAdmin::reviewUrl($campaign,$cursor);
        // Alternate the harmless flag so refresh always loads the current state, even at this anchor.
        if (!isset($_GET['yt_news_refresh'])) { $url=add_query_arg('yt_news_refresh','1',$url); }
        return $url.'#yt-news-delivery-queue';
    }

    /** Show the current window without reserving an attempt or polling the server. */
    private static function ratePanel(NewsletterQueue $queue,string $campaign,array $cursor): ?bool
    {
        $state=$queue->allowance();
        if ($state===null) {
            echo '<p role="alert">'.esc_html__('YT News could not verify the sending limit. Ask an administrator to check the site configuration and database.','yt-news').'</p>';
            return null;
        }
        /* translators: 1 and 2 are used attempts and minute limit, 3 and 4 are used attempts and hour limit. */
        echo '<p data-delivery-usage>'.sprintf(esc_html__('Across all YT News mailings, tests and confirmations, this site used %1$d of %2$d attempts in the last minute and %3$d of %4$d in the last hour.','yt-news'),
            $state['minute'],DeliveryBudget::minuteLimit(),$state['hour'],DeliveryBudget::hourLimit()).'</p>';
        if (!$state['wait']) { return true; }
        $when=wp_date('j M Y, H:i:s \U\T\CP',time()+$state['wait'],wp_timezone());
        echo '<p role="status" data-delivery-wait="'.(int)$state['wait'].'"><strong>'
            .esc_html__('Sending limit reached for this site.','yt-news').'</strong> '
            .sprintf(esc_html__('Try again at %s or later. Refresh to see whether you can continue.','yt-news'),esc_html($when))
            .'</p><p><a data-delivery-refresh href="'.esc_url(self::refreshUrl($campaign,$cursor)).'">'
            .esc_html__('Refresh availability','yt-news').'</a></p>';
        return false;
    }

    /** Scheduling is a separate opt-in for this mailing. Viewing progress never starts a batch. */
    private static function automaticPanel(array $auto,array $fields,array $cursor,?string $revision): void
    {
        $state=$auto['state'];
        $reason=$auto['reason'];
        $next=(int)$auto['next'];
        $running=$state==='running';
        $canStart=$revision!==null && in_array($state,['idle','paused'],true) && RehearsalWorker::canManage();
        if (!$running && !$canStart && !in_array($state,['blocked','other','paused'],true)) { return; }
        echo '<div data-newsletter-automatic="'.esc_attr($state).'" data-automatic-reason="'.esc_attr($reason)
            .'" data-automatic-next="'.$next.'">';
        if ($running) {
            echo '<p role="status"><strong>'.esc_html__('Automatic simulation is on.','yt-news').'</strong> ';
            if ($reason==='missing') {
                echo esc_html__('The scheduled check is missing. Pause the simulation, check WP-Cron and then resume.','yt-news');
            } elseif ($reason==='interrupted') {
                echo esc_html__('The last batch may still be running. Refresh progress before making changes.','yt-news');
            } else {
                if ($reason==='waiting') {
                    echo esc_html__('YT News will continue when the shared sending limit allows.','yt-news').' ';
                }
                if ($next>0) {
                    $when=esc_html(wp_date('j M Y, H:i:s \U\T\CP',$next,wp_timezone()));
                    echo match ($reason) {
                        'late'=>sprintf(esc_html__('WP-Cron was due at %s. Check whether the site is receiving visits.','yt-news'),$when),
                        'waiting'=>sprintf(esc_html__('The next batch can start at %s or later.','yt-news'),$when),
                        default=>sprintf(esc_html__('Next check planned for %s.','yt-news'),$when),
                    };
                }
            }
            echo '</p><p>'.esc_html__('WP-Cron runs at most one batch per minute. A quiet site may take longer. No email goes out.','yt-news').'</p>'
                .'<div class="ytn-queue-actions">';
            if (Access::can(Access::OPERATE)) {
                self::receiptForm(self::PAUSE,__('Pause automatic simulation','yt-news'),$fields+['generation'=>$auto['generation']],$cursor);
            }
            echo '<a class="button" data-automatic-refresh href="'.esc_url(self::refreshUrl($fields['campaign'],$cursor)).'">'
                .esc_html__('Refresh progress','yt-news').'</a></div>';
        } elseif ($state==='other') {
            echo '<p>'.esc_html__('Another mailing is running automatically. You can still check this queue and simulate a batch manually.','yt-news').'</p>';
        } elseif ($state==='blocked') {
            echo '<p role="alert">'.esc_html__('Queue controls are unavailable. Ask an administrator to check the site configuration and database.','yt-news').'</p>';
        } elseif ($state==='paused') {
            $why=match ($reason) {
                'interrupted'=>__('A batch was interrupted. Review the totals before continuing.','yt-news'),
                'blocked'=>__('Check permissions, the mail setup and the queue before resuming.','yt-news'),
                'changed'=>__('The mailing or queue changed. Review it before continuing.','yt-news'),
                'stale'=>__('The schedule is out of date. Check the queue before resuming.','yt-news'),
                'missing'=>__('The scheduled check is missing. Check WP-Cron before resuming.','yt-news'),
                default=>__('Completed results are saved.','yt-news'),
            };
            echo '<p role="status"><strong>'.esc_html__('Automatic simulation paused.','yt-news').'</strong> '.esc_html($why).'</p>';
        }
        if ($canStart) {
            echo '<p>'.esc_html__('Let WP-Cron check the remaining readers in this mailing, up to one batch per minute. You can close this page. No email will be sent.','yt-news').'</p>';
            self::receiptForm(self::START,$state==='paused' ? __('Resume automatic simulation','yt-news')
                : __('Start automatic simulation','yt-news'),$fields+['revision'=>$revision,'generation'=>$auto['generation']],$cursor);
        }
        echo '</div>';
    }

    /** A saved queue stays visible after withdrawals. Reading totals never refreshes them. */
    private function queuePanel(array $decision,bool $current,array $cursor): void
    {
        $queue=$this->approvals->queue();
        $fields=['campaign'=>$decision['campaign'],'digest'=>$decision['digest']];
        $setup=$queue->needsSetup();
        $status=$setup ? null : $queue->status($decision['campaign']);
        $auto=NewsletterWorker::view($decision['campaign']);
        $running=$auto['state']==='running';
        $blocked=$auto['state']==='blocked';
        if (!$current && $status===null && !$running) { return; }
        echo '<section id="yt-news-delivery-queue" class="ytn-queue-summary" tabindex="-1" aria-labelledby="yt-news-queue-heading"';
        if (is_array($status)) {
            $uncertain=(int)($status['uncertain']??0);
            $closed=(int)($status['closed']??0);
            $attempted=(int)($status['attempted']??0);
            echo ' data-count="'.(int)$status['count'].'" data-held="'.(int)$status['held'].'" data-skipped="'.(int)$status['skipped']
                .'" data-uncertain="'.$uncertain.'" data-closed="'.$closed.'" data-attempted="'.$attempted
                .'" data-simulated="'.(int)$status['simulated'].'" data-checked-at="'.esc_attr($status['checked_at']).'"';
        }
        echo '><h3 id="yt-news-queue-heading">'.esc_html__('Delivery queue','yt-news').'</h3>';
        if ($status===false || ($running && $status===null)) {
            echo '<p role="alert">'.esc_html__('Queue status unavailable. Ask an administrator to check the site setup.','yt-news').'</p>';
            if ($running) { self::automaticPanel($auto,$fields,$cursor,null); }
        } elseif ($blocked && $status===null) {
            self::automaticPanel($auto,$fields,$cursor,null);
        } elseif ($setup) {
            if (Access::can(Access::SETUP)) {
                echo '<p>'.esc_html__('Set up queue storage once for this site. You can then prepare this mailing without sending it.','yt-news').'</p>';
                self::receiptForm(self::INIT_QUEUE,__('Set up delivery queue','yt-news'),$fields,$cursor);
            } else {
                echo '<p>'.esc_html__('Ask an administrator to set up the delivery queue.','yt-news').'</p>';
            }
        } elseif ($status===null) {
            echo '<p>'.esc_html__('YT News checks every email and saves one entry per reader, even across several lists. All entries stay on hold. Nothing will go out automatically.','yt-news').'</p>';
            self::receiptForm(self::PREPARE_QUEUE,__('Prepare delivery queue','yt-news'),$fields,$cursor);
        } else {
            $waiting=$status['held']>0;
            $operator=Access::can(Access::OPERATE);
            $simulate=$waiting && !$uncertain && $operator;
            echo '<p>'.sprintf(esc_html__('Queue updated on %s UTC','yt-news'),esc_html($status['checked_at'])).'</p>'
                .'<dl class="ytn-totals"><div><dt>'.esc_html__('Total','yt-news').'</dt><dd>'.(int)$status['count'].'</dd></div>'
                .'<div><dt>'.esc_html__('Held','yt-news').'</dt><dd>'.(int)$status['held'].'</dd></div>'
                .'<div><dt>'.esc_html__('Simulated','yt-news').'</dt><dd>'.(int)$status['simulated'].'</dd></div>'
                .'<div><dt>'.esc_html__('Skipped','yt-news').'</dt><dd>'.(int)$status['skipped'].'</dd></div>';
            if ($uncertain) {
                echo '<div><dt>'.esc_html__('Uncertain','yt-news').'</dt><dd>'.$uncertain.'</dd></div>';
            }
            if ($closed) {
                echo '<div><dt>'.esc_html__('Closed','yt-news').'</dt><dd>'.$closed.'</dd></div>';
            }
            echo '</dl>';
            if ($attempted) {
                echo '<p>'.($attempted===1
                    ? esc_html__('YT News recorded a simulation attempt for one reader.','yt-news')
                    : sprintf(esc_html__('YT News recorded a simulation attempt for %d readers.','yt-news'),$attempted)).'</p>';
            }
            if ($running || $blocked) {
                if ($running && $uncertain) {
                    echo '<p role="alert">'.esc_html__('An attempt has no recorded result yet. If the batch has stopped, pause automatic simulation to review it.','yt-news').'</p>';
                }
                self::automaticPanel($auto,$fields,$cursor,null);
                echo '</section>';
                return;
            }
            if ($uncertain) {
                echo '<p role="alert"><strong>'.esc_html__('Simulation paused.','yt-news').'</strong> '
                    .esc_html__('YT News has no result for the attempts marked Uncertain. If a batch is still running, wait for it to finish and reopen the mailing. No email was sent.','yt-news').'</p>';
                echo '<p>'.($operator
                    ? esc_html__('Choose Close without retry to move all uncertain attempts to Closed permanently. This keeps earlier results and leaves waiting readers in the queue.','yt-news')
                    : esc_html__('Ask someone with permission to run batches to close the uncertain attempts without retrying them.','yt-news')).'</p>';
            } elseif (!$waiting) {
                echo '<p role="status" data-simulation-complete><strong>'
                    .esc_html__('Queue complete. The simulation sent no email.','yt-news').'</strong></p>';
            } elseif ($simulate) {
                $simulate=self::ratePanel($queue,$decision['campaign'],$cursor);
                echo '<p>'.esc_html__('Each batch covers up to 20 readers on hold. YT News checks consent again for each reader and skips anyone who no longer qualifies. No email goes out.','yt-news').'</p>';
            } else {
                echo '<p>'.esc_html__('You can check consent for readers on hold. Only users with permission to run batches can start a simulation.','yt-news').'</p>';
            }
            echo '<div class="ytn-queue-actions">';
            if ($uncertain && $operator) {
                self::receiptForm(self::CLOSE_ATTEMPTS,__('Close without retry','yt-news'),$fields+['revision'=>$status['revision']],$cursor);
            } elseif ($simulate) {
                self::receiptForm(self::SIMULATE,__('Simulate next batch','yt-news'),$fields+['revision'=>$status['revision']],$cursor);
            }
            self::receiptForm(self::CHECK_QUEUE,__('Check queue','yt-news'),$fields,$cursor);
            echo '</div>';
            if ($waiting && !$uncertain && $operator && $simulate!==null) {
                self::automaticPanel($auto,$fields,$cursor,$status['revision']);
            }
        }
        echo '</section>';
    }

    /** Show the historical decision even if the group has since changed or was retired by an erasure. */
    public function receipt(string $campaign,array $cursor=[]): void
    {
        $decision=$this->approvals->history($campaign);
        if (!$decision) { echo '<p role="alert">'.esc_html(self::blocked('access')).'</p>'; return; }
        $view=$this->approvals->review($campaign,$decision['subscriber_selection']);
        $current=is_array($view) && hash_equals($view['digest'],$decision['digest']);
        echo '<section id="yt-news-newsletter-receipt" class="ytn-review ytn-final" data-current="'.($current?'yes':'no').'">'
            .'<h2>'.esc_html__('Newsletter approval','yt-news').'</h2><p>'
            .sprintf(esc_html__('Approved on %1$s UTC · Recipients %2$d · Revision %3$d','yt-news'),
                esc_html($decision['date']),$decision['count'],$decision['revision']).'</p>';
        $guided=NewsletterSingle::allowed();
        $status=$guided ? (new NewsletterSingle($this->approvals))->status($decision) : null;
        $available=$status==='available';
        if ($status==='dispatch' && class_exists(NewsletterDispatchAdmin::class)) {
            NewsletterDispatchAdmin::panel($decision,$cursor,$current);
        } elseif ($status==='group') {
            NewsletterGroupDelivery::panel($decision,$cursor,$current);
        } elseif ($guided && !$available) {
            (new NewsletterSingleAdmin($this->approvals))->panel($decision,$cursor,false);
        } elseif ($current && $available) {
            echo '<h2>'.esc_html__('Review and send','yt-news').'</h2>';
            (new NewsletterGuided($this->approvals))->form($view,$cursor,$decision);
        }
        if (!$current) {
            echo '<div class="ytn-check-status" role="status"><strong>'
                .esc_html__('This approval is no longer current.','yt-news').'</strong></div>';
            if (is_string($view)) { echo '<p>'.esc_html(self::blocked($view)).'</p>'; }
            echo '<p>'.esc_html__('To prepare a new mailing, open the draft and select recipients again.','yt-news').'</p>';
        }
        if ($current) { self::overview($view); }
        $expanded=InterfaceMode::advanced() || isset($_GET['readiness_check']) || isset($_GET['message_check']) || isset($_GET['advanced']);
        echo '<details class="ytn-advanced" id="yt-news-advanced"'.($expanded?' open':'').'><summary>'
            .esc_html__('Advanced checks','yt-news').'</summary>';
        if ($current && $available) { NewsletterGroupAdmin::panel($decision,$cursor); }
        if ($current) { self::checkForm($decision,$view,$cursor); }
        $this->readiness($decision,$cursor,$current,$available);
        $this->queuePanel($decision,$current,$cursor);
        echo '</details>';
        echo '</section>';
    }
}
