<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/** Resume the existing preparation services. This controller can only reach a private review. */
final class NewsletterGuided
{
    private const START='yt_news_prepare_delivery';
    private const NEXT='yt_news_continue_delivery';
    private const GROUP='yt_news_prepare_group_delivery';
    private const MORE='yt_news_continue_group_delivery';
    private const SAVED='yt_news_prepare_selection_delivery';
    private const MAX_AGE=7200;

    public function __construct(private NewsletterApprovals $approvals) {}

    public function register(): void
    {
        foreach ([self::START,self::NEXT,self::GROUP,self::MORE,self::SAVED] as $action) {
            add_action('admin_post_'.$action,fn()=>$this->submit($action));
        }
    }

    private static function scope(string $action,array $fields,array $cursor): string
    {
        ksort($fields,SORT_STRING);
        return CampaignAdmin::scope($action.'|'.hash('sha256',serialize($fields)),$cursor);
    }

    private static function open(string $action,array $fields,array $cursor): void
    {
        echo '<form id="'.esc_attr(str_replace('_','-',$action)).'" method="post" autocomplete="off" action="'
            .esc_url(admin_url('admin-post.php')).'">';
        foreach (['action'=>$action]+$fields+$cursor as $name=>$value) {
            echo '<input type="hidden" name="'.esc_attr($name).'" value="'.esc_attr($value).'">';
        }
        wp_nonce_field(self::scope($action,$fields,$cursor),'_wpnonce',false);
    }

    private static function approvalBox(?array $receipt): void
    {
        if (!$receipt) {
            echo '<label class="ytn-guided-ack"><input type="checkbox" name="ack" value="yes" required> <span>'
                .esc_html__('I approve this version, sender and subscriber selection.','yt-news').'</span></label>';
        }
    }

    /** A GET never creates an approval, installs a table, starts work or reserves capacity. */
    public function form(array $view,array $cursor,?array $receipt=null,bool $easy=false): void
    {
        global $wpdb;
        if (!NewsletterSingle::allowed()) { return; }
        $guard=RestoreGuard::status($wpdb);
        if ($guard['state']!=='open') { return; }
        $fields=['campaign'=>$view['parent']['id'],'subscriber_selection'=>$view['saved']['id'],
            'request_id'=>wp_generate_uuid4(),'digest'=>$view['digest'],'approval'=>$receipt['request_id']??'new',
            'started'=>(string)time(),'guard'=>$guard['revision']];
        $count=$view['saved']['counts']['unique'];
        $whole=$count>0 && $count<=NewsletterSingle::GROUP_LIMIT;
        if ($whole) {
            echo '<section class="ytn-guided" id="yt-news-saved-delivery" aria-labelledby="ytn-selection-title">'
                .'<h3 id="ytn-selection-title">'.($easy ? esc_html__('Ready to continue?','yt-news') : ($count===1
                    ? esc_html__('Use the saved subscriber','yt-news')
                    : sprintf(esc_html__('Use all %d saved subscribers','yt-news'),$count))).'</h3>'
                .'<p>'.($easy && !$receipt
                    ? esc_html__('Approve this newsletter, sender and audience. You’ll confirm the addresses on the next screen before anything is sent.','yt-news')
                    : esc_html__('Check the saved addresses on the next screen. No email goes out until you confirm.','yt-news')).'</p>';
            if ($count>NewsletterSingle::SHORT_GROUP) {
                echo '<p>'.esc_html__('Leave this page open. At the default limits, checking and sending to 1,000 subscribers takes about two hours. You confirm delivery after the checks.','yt-news').'</p>';
            }
            self::open(self::SAVED,$fields+['selection_count'=>(string)$count],$cursor);
            if ($easy && !$receipt) {
                // Only an intentional button submission supplies the required explicit approval.
                echo '<button type="submit" class="button button-primary" name="ack" value="yes">'
                    .esc_html__('Approve and continue','yt-news').'</button>';
            } else {
                self::approvalBox($receipt);
                echo '<button type="submit" class="button button-primary">'.esc_html__('Review saved selection','yt-news').'</button>';
            }
            echo '</form></section>';
            $fields['request_id']=wp_generate_uuid4();
        } elseif ($count>NewsletterSingle::GROUP_LIMIT) {
            echo '<p class="ytn-scope">'.sprintf(esc_html__('This selection has %d subscribers. Choose one subscriber or enter a group of up to 1,000 below.','yt-news'),$count).'</p>';
        }
        if ($whole && $easy && $count===1) { return; }
        if ($whole) {
            echo '<details class="ytn-guided ytn-group-send" id="yt-news-guided"><summary>'
                .($count===1 ? esc_html__('Enter the address manually','yt-news') : esc_html__('Choose one subscriber','yt-news')).'</summary>';
        } else {
            echo '<section class="ytn-guided" id="yt-news-guided" aria-labelledby="ytn-guided-title">'
                .'<h3 id="ytn-guided-title">'.esc_html__('Choose one subscriber','yt-news').'</h3>';
        }
        echo '<p id="ytn-guided-note">'.esc_html__('Enter the exact email address of one confirmed subscriber in this selection. Only this person can receive the newsletter.','yt-news').'</p>';
        self::open(self::START,$fields,$cursor);
        echo '<label for="ytn-guided-email">'.esc_html__('Subscriber email address','yt-news').'</label>'
            .'<input id="ytn-guided-email" name="email" type="email" dir="ltr" maxlength="254" autocomplete="off" '
            .'autocapitalize="none" spellcheck="false" aria-describedby="ytn-guided-note" required>';
        self::approvalBox($receipt);
        echo '<p>'.esc_html__('YT News will check the newsletter and consent automatically. You decide whether to send on the next screen.','yt-news').'</p>'
            .'<button type="submit" class="button'.($whole?'':' button-primary').'">'.esc_html__('Continue to confirmation','yt-news').'</button>'
            .'</form>'.($whole?'</details>':'</section>');
        if ($view['saved']['counts']['unique']<2) { return; }
        echo '<details class="ytn-guided ytn-group-send" id="yt-news-group-delivery"><summary>'
            .esc_html__('Send to a small group','yt-news').'</summary>'
            .'<p id="ytn-delivery-note">'.esc_html__('Enter 2 to 1,000 confirmed addresses in the order you want to send. Check the whole group before you confirm. The first send fixes the group.','yt-news').'</p>';
        $fields['request_id']=wp_generate_uuid4();
        self::open(self::GROUP,$fields,$cursor);
        echo '<label for="ytn-delivery-emails">'.esc_html__('Subscriber email addresses, one per line','yt-news').'</label>'
            .'<textarea id="ytn-delivery-emails" name="emails" dir="ltr" rows="6" required maxlength="'.(NewsletterSingle::GROUP_LIMIT*NewsletterProfile::GROUP_LINE_BYTES).'" '
            .'aria-describedby="ytn-delivery-note" autocapitalize="none" autocomplete="off" spellcheck="false"></textarea>';
        self::approvalBox($receipt);
        echo '<p>'.esc_html__('Check the addresses on the next screen. No newsletter goes out until you confirm.','yt-news').'</p>'
            .'<button type="submit" class="button">'.esc_html__('Review group delivery','yt-news').'</button></form></details>';
    }

    private static function stop(string $message,array $fields,array $cursor,int $status=409): never
    {
        $back=CampaignAdmin::reviewUrl($fields['campaign'],['subscriber_selection'=>$fields['subscriber_selection'],
            'newsletter_review'=>'1']+$cursor);
        wp_die(esc_html($message).' <a href="'.esc_url($back).'">'.esc_html__('Review and send','yt-news').'</a>',
            '',['response'=>$status]);
        exit;
    }

    private static function deny(): never
    {
        wp_die(esc_html__('Permission denied.','yt-news'),'',['response'=>403]);
        exit;
    }

    private static function input(string $action,bool $next,bool $group): array
    {
        global $wpdb;
        NewsletterPreview::headers();
        $saved=$action===self::SAVED || ($next && array_key_exists('selection_count',$_POST));
        $cursor=CampaignAdmin::cursor($_POST);
        $names=['campaign','subscriber_selection','request_id','digest','approval','started','guard'];
        if ($saved) { $names[]='selection_count'; }
        if ($next) { array_push($names,'choice','revision','generation'); }
        $fields=[];
        foreach ($names as $name) {
            if (!is_string($_POST[$name]??null)) { self::deny(); }
            $fields[$name]=wp_unslash($_POST[$name]);
        }
        $new=$fields['approval']==='new';
        $extra=$next || $saved ? [] : [$group?'emails':'email'];
        if (!$next && $new) { $extra[]='ack'; }
        if (($_SERVER['REQUEST_METHOD']??'')!=='POST' || ($_POST['action']??null)!==$action
            || !NewsletterSingle::allowed() || !NewsletterApprovals::allowed() || !NewsletterApprovals::canOperate()
            || !RestoreGuard::open($wpdb) || $cursor===false
            || array_diff(array_keys($_POST),[...$names,...$extra,...array_keys($cursor),'action','_wpnonce'])
            || !Campaigns::validId($fields['campaign']) || !Campaigns::validId($fields['subscriber_selection'])
            || !Campaigns::validId($fields['request_id']) || !CampaignAudiencePlan::hex($fields['digest'])
            || ($saved && (!preg_match('/\A[1-9][0-9]{0,3}\z/',$fields['selection_count'])
                || (int)$fields['selection_count']>NewsletterSingle::GROUP_LIMIT
                || ($next && $group!==((int)$fields['selection_count']>1))))
            || (!$new && !Campaigns::validId($fields['approval'])) || !CampaignAudiencePlan::hex($fields['guard'])
            || !preg_match('/\A[0-9]{10}\z/',$fields['started']) || !is_string($_POST['_wpnonce']??null)
            || ($next && ($new || ($group
                ? !NewsletterSingle::validGroupBinding($fields['choice'])
                : !CampaignAudiencePlan::hex($fields['choice']))
                || !CampaignAudiencePlan::hex($fields['revision']) || !CampaignAudiencePlan::hex($fields['generation'])))
            || !wp_verify_nonce(wp_unslash($_POST['_wpnonce']),self::scope($action,$fields,$cursor))) { self::deny(); }
        $age=time()-(int)$fields['started'];
        if ($age<0 || $age>self::MAX_AGE || RestoreGuard::status($wpdb)['revision']!==$fields['guard']) {
            self::stop(__('This review expired. Reopen the newsletter to continue.','yt-news'),$fields,$cursor);
        }
        if ($new && ($_POST['ack']??null)!=='yes') {
            self::stop(__('Check the newsletter, sender and selection before continuing.','yt-news'),$fields,$cursor,422);
        }
        return [$fields,$cursor];
    }

    /** Continuations carry only a private reference to the original choice. Never store an address. */
    private static function choice(array $fields,#[\SensitiveParameter] string $email): string
    {
        return hash_hmac('sha256',serialize(['yt-news-review-recipient-v1',get_current_blog_id(),get_current_user_id(),
            wp_get_session_token(),$fields['request_id'],$fields['digest'],$fields['guard'],$email]),wp_salt('auth'));
    }

    /** Use the same alphabetical order as subscriber review. Never truncate or silently skip a reader. */
    private static function savedAddresses(#[\SensitiveParameter] array $view,int $count): ?array
    {
        if ($count!==$view['saved']['counts']['unique'] || $count<1 || $count>NewsletterSingle::GROUP_LIMIT) {
            return null;
        }
        $addresses=[];
        foreach ($view['recipients'] as [$email]) {
            if (count($addresses)>=$count || !is_string($email) || Subscribers::canonical($email)!==$email
                || !NewsletterProfile::mailAddress($email) || isset($addresses[strtolower($email)])) { return null; }
            $addresses[strtolower($email)]=$email;
        }
        if (count($addresses)!==$count) { return null; }
        ksort($addresses,SORT_STRING);
        return array_values($addresses);
    }

    private function submit(string $action): never
    {
        $next=$action===self::MORE || $action===self::NEXT;
        $group=$action===self::GROUP || $action===self::MORE;
        [$fields,$cursor]=self::input($action,$next,$group);
        if ($action===self::GROUP) {
            $emails=NewsletterProfile::groupAddresses(wp_unslash($_POST['emails']??''),NewsletterSingle::GROUP_LIMIT);
            if (!$emails) {
                self::stop(__('Enter 2 to 1,000 different email addresses, one per line.','yt-news'),$fields,$cursor,422);
            }
            $fields['choice']=implode('.',array_map(static fn($email)=>self::choice($fields,$email),$emails));
            unset($emails);
        } elseif ($action===self::START) {
            $email=is_string($_POST['email']??null) ? Subscribers::canonical(wp_unslash($_POST['email'])) : null;
            if (!is_string($email) || !NewsletterProfile::mailAddress($email)) {
                self::stop(__('Enter one valid subscriber email address.','yt-news'),$fields,$cursor,422);
            }
            $fields['choice']=self::choice($fields,$email);
            unset($email);
        }
        $id=$fields['campaign'];
        $selection=$fields['subscriber_selection'];
        $digest=$fields['digest'];
        $single=new NewsletterSingle($this->approvals);
        $receipt=$this->approvals->history($id);
        $changed=__('This mailing has changed or already used its delivery attempt. Reopen it to see the current status.','yt-news');
        if ($fields['approval']==='new' ? $receipt!==null :
            (!is_array($receipt) || $receipt['request_id']!==$fields['approval']
                || $receipt['subscriber_selection']!==$selection || $receipt['digest']!==$digest
                || $single->status($receipt)!=='available')) {
            self::stop($changed,$fields,$cursor);
        }

        // Validate current consent and all intended readers before even first-use setup.
        $view=$this->approvals->recipientView($id,$selection);
        if (is_string($view)) { self::stop(NewsletterApprovalAdmin::blocked($view),$fields,$cursor); }
        if (!hash_equals($view['digest'],$digest)) {
            self::stop(__('The sender, delivery settings or newsletter changed. Review the latest version before continuing.','yt-news'),$fields,$cursor);
        }
        if (isset($fields['selection_count'])) {
            $count=(int)$fields['selection_count'];
            $addresses=self::savedAddresses($view,$count);
            if (!$addresses || ($receipt && $receipt['count']!==$count)) {
                self::stop(__('The full selection could not be verified. Review the saved subscribers and their addresses before continuing.','yt-news'),$fields,$cursor);
            }
            $choice=implode('.',array_map(static fn($email)=>self::choice($fields,$email),$addresses));
            if ($next && !hash_equals($fields['choice'],$choice)) { self::stop($changed,$fields,$cursor); }
            $fields['choice']=$choice;
        } else {
            $choices=explode('.',$fields['choice']);
            $addresses=[];
            $indexes=array_flip($choices);
            foreach ($view['recipients'] as [$email]) {
                $index=$indexes[self::choice($fields,$email)]??null;
                if ($index===null) { continue; }
                if (isset($addresses[$index])) { self::stop($changed,$fields,$cursor); }
                $addresses[$index]=$email;
            }
            if (count($addresses)!==count($choices)) {
                self::stop($group ? __('Check that every address belongs to a confirmed subscriber in this selection.','yt-news')
                    : __('This address is outside the confirmed selection. Check the address and the selected lists.','yt-news'),$fields,$cursor);
            }
            ksort($addresses);
        }
        unset($view,$email);
        $auto=NewsletterWorker::view($id);
        if (!in_array($auto['state'],['idle','paused'],true)) {
            $reason=match($auto['state']) {
                'running'=>__('This newsletter is already being checked. Wait for it to finish or pause it under Advanced checks.','yt-news'),
                'other'=>(InterfaceMode::advanced() ? __('Another newsletter is being checked. Wait for it to finish or pause it under Campaigns.','yt-news') : __('Another newsletter is being checked. Wait for it to finish or pause it under Saved mailings.','yt-news')),
                default=>__('YT News could not verify ongoing checks. Check the installation under Tools.','yt-news'),
            };
            self::stop($reason,$fields,$cursor);
        }
        if ($next && !hash_equals($fields['generation'],$auto['generation'])) { self::stop($changed,$fields,$cursor); }
        if (!$receipt) {
            $articleIssue = null;
            if (($this->approvals->needsSetup() && !$this->approvals->initialize($id,$selection))
                || !$this->approvals->approve($id,$selection,$fields['request_id'],$digest,true,$articleIssue)
                || !is_array($receipt=$this->approvals->history($id)) || $receipt['request_id']!==$fields['request_id']
                || $receipt['digest']!==$digest || $receipt['subscriber_selection']!==$selection) {
                if (isset($articleIssue)) { self::stop($articleIssue->get_error_message(),$fields,$cursor); }
                self::stop(__('The approval could not be saved. Reopen the newsletter and check the selection.','yt-news'),$fields,$cursor);
            }
            $fields['approval']=$receipt['request_id'];
        }
        if ($single->status($receipt)!=='available') { self::stop($changed,$fields,$cursor); }
        $queue=$this->approvals->queue();
        $status=$queue->status($id);
        if ($next && (!is_array($status) || $status['revision']!==$fields['revision'])) {
            self::stop(__('Checks have moved on since this page opened. Reopen the mailing to continue.','yt-news'),$fields,$cursor);
        }
        if ($status===null) {
            if (($queue->needsSetup() && !$queue->initialize($id,$digest)) || !$queue->prepare($id,$digest)) {
                self::stop(__('YT News could not prepare the emails. Check the contact page, email settings and unsubscribe links under Advanced checks.','yt-news'),$fields,$cursor);
            }
            $status=$queue->status($id);
        }
        $fields['generation']=$auto['generation'];
        $this->advance($queue,$status,$fields,$cursor,$receipt,$addresses);
    }

    private static function checkProgress(array|false|null $status,array $fields,array $cursor): void
    {
        if (!is_array($status) || $status['uncertain'] || $status['skipped'] || $status['closed']
            || $status['attempted']!==$status['simulated']) {
            self::stop(__('The earlier checks are incomplete or a subscriber is no longer eligible. Review the results under Advanced checks and select recipients again from the draft.','yt-news'),$fields,$cursor);
        }
    }

    /** Advance at most one bounded batch per POST. Only the explicit next screen can offer delivery. */
    private function advance(NewsletterQueue $queue,array|false|null $status,array $fields,array $cursor,array $receipt,
        #[\SensitiveParameter] array $addresses): never
    {
        global $wpdb;
        self::checkProgress($status,$fields,$cursor);
        $allowance=$queue->allowance();
        if ($status['held'] && ($allowance['wait']??null)===0) {
            $ok=$queue->simulate($fields['campaign'],$fields['digest'],$status['revision']);
            if (!$ok && !$queue->throttled()) {
                self::stop(__('Checks paused. Reopen the mailing to continue from the last completed check.','yt-news'),$fields,$cursor);
            }
            $status=$queue->status($fields['campaign']);
            self::checkProgress($status,$fields,$cursor);
            $allowance=$queue->allowance();
        }
        if (!$allowance || !NewsletterSingle::allowed() || RestoreGuard::status($wpdb)['revision']!==$fields['guard']
            || NewsletterWorker::view($fields['campaign'])['generation']!==$fields['generation']) {
            self::stop(__('The site’s sending limits or permissions changed. Check the mailing again.','yt-news'),$fields,$cursor);
        }
        if ($status['held'] || $allowance['wait']>0) {
            $fields['revision']=$status['revision'];
            self::progress($fields,$cursor,$status,$allowance['wait'],count($addresses)>1);
        }
        // The same private confirmation service repeats all seven checks and binds this exact recipient.
        if (count($addresses)>1) {
            (new NewsletterGroupDelivery($this->approvals))->confirm($receipt,$addresses,$cursor);
        }
        (new NewsletterSingleAdmin($this->approvals))->confirmRecipient($receipt,$addresses[0],$cursor);
    }

    /** No mail action or recipient field exists on this page. Closing the tab stops further work. */
    private static function progress(array $fields,array $cursor,array $status,int $wait,bool $group): never
    {
        $nonce=base64_encode(random_bytes(18));
        header('Content-Type: text/html; charset=UTF-8');
        header('X-Frame-Options: DENY');
        header("Content-Security-Policy: default-src 'none'; script-src 'nonce-$nonce'; style-src 'unsafe-inline'; frame-ancestors 'none'; base-uri 'none'; form-action 'self'");
        $title=esc_html__('Checking your newsletter','yt-news');
        echo '<!doctype html><html '.get_language_attributes().'><head><meta charset="utf-8">'
            .'<meta name="viewport" content="width=device-width,initial-scale=1"><title>'.$title.' · YT News</title>';
        NewsletterSingleAdmin::styles();
        echo '</head><body><main><strong>YT News</strong><h1>'.$title.'</h1>'
            .'<p role="status">'.sprintf(esc_html__('%1$d of %2$d subscribers checked.','yt-news'),$status['simulated'],$status['count']).'</p>'
            .'<progress style="width:100%" max="'.(int)$status['count'].'" value="'.(int)$status['simulated'].'"></progress>';
        if ($wait>0) {
            echo '<p>'.sprintf(esc_html__('The site has reached its sending limit. Checks will resume automatically at %s.','yt-news'),
                esc_html(wp_date('j M Y, H:i:s \U\T\CP',time()+$wait,wp_timezone()))).'</p>';
        }
        echo '<p>'.(InterfaceMode::advanced() ? esc_html__('Keep this page open. Nothing will be sent until you confirm delivery. You can leave and resume from Campaigns.','yt-news') : esc_html__('Keep this page open. Nothing will be sent until you confirm delivery. You can leave and resume from Saved mailings.','yt-news')).'</p>';
        $action=$group?self::MORE:self::NEXT;
        self::open($action,$fields,$cursor);
        echo '<div><button type="submit">'.esc_html__('Continue checks','yt-news').'</button>'
            .'<a href="'.esc_url(CampaignAdmin::reviewUrl($fields['campaign'],$cursor)).'">'.esc_html__('Back without sending','yt-news').'</a></div>'
            .'</form></main><script nonce="'.esc_attr($nonce).'">const form=document.getElementById("'.str_replace('_','-',$action).'");'
            .'form.querySelector("button").hidden=true;const timer=setTimeout(()=>form.requestSubmit(),'.(int)(max(1,$wait)*1000).');'
            .'window.addEventListener("pagehide",()=>clearTimeout(timer));</script></body></html>';
        exit;
    }
}
