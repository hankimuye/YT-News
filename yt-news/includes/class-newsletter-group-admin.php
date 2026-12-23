<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/** Private, local checks for a small subset of an approved newsletter. No delivery action. */
final class NewsletterGroupAdmin
{
    private const REVIEW='yt_news_review_group';
    private const CHECK='yt_news_check_group';
    private const LIFETIME=600;

    public function __construct(private NewsletterApprovals $approvals) {}

    public function register(): void
    {
        add_action('admin_post_'.self::REVIEW,fn()=>$this->submit(false));
        add_action('admin_post_'.self::CHECK,fn()=>$this->submit(true));
    }

    private static function scope(string $action,array $fields,array $cursor): string
    {
        ksort($fields,SORT_STRING);
        return CampaignAdmin::scope($action.'|'.hash('sha256',serialize($fields)),$cursor);
    }

    private static function form(string $action,array $fields,array $cursor): void
    {
        echo '<form id="'.esc_attr(str_replace('_','-',$action)).'" method="post" autocomplete="off" action="'
            .esc_url(admin_url('admin-post.php')).'">';
        foreach (['action'=>$action]+$fields+$cursor as $name=>$value) {
            echo '<input type="hidden" name="'.esc_attr($name).'" value="'.esc_attr($value).'">';
        }
        wp_nonce_field(self::scope($action,$fields,$cursor),'_wpnonce',false);
    }

    public static function panel(array $receipt,array $cursor): void
    {
        global $wpdb;
        if ($receipt['count']<2 || !NewsletterSingle::allowed()) { return; }
        $guard=RestoreGuard::status($wpdb);
        if ($guard['state']!=='open') { return; }
        echo '<section class="ytn-group" id="yt-news-group" aria-labelledby="ytn-group-title">'
            .'<h3 id="ytn-group-title">'.esc_html__('Check a small group','yt-news').'</h3>'
            .'<p id="ytn-group-note">'.esc_html__('Enter two to five different addresses from the approved selection, one per line. This simulation sends no email.','yt-news').'</p>';
        self::form(self::REVIEW,['campaign'=>$receipt['campaign'],'digest'=>$receipt['digest'],'guard'=>$guard['revision']],$cursor);
        echo '<label for="ytn-group-emails">'.esc_html__('Subscriber email addresses','yt-news').'</label>'
            .'<textarea id="ytn-group-emails" name="emails" dir="ltr" rows="4" maxlength="1400" required '
            .'aria-describedby="ytn-group-note" autocapitalize="none" autocomplete="off" spellcheck="false"></textarea>'
            .'<button type="submit" class="button">'.esc_html__('Review group','yt-news').'</button></form></section>';
    }

    private static function back(array $fields,array $cursor): string
    {
        return '<a href="'.esc_url(CampaignAdmin::reviewUrl($fields['campaign'],['advanced'=>'1']+$cursor).'#yt-news-group').'">'
            .(InterfaceMode::advanced() ? esc_html__('Back to campaign','yt-news') : esc_html__('Back to mailing','yt-news')).'</a>';
    }

    private static function deny(): never
    {
        wp_die(esc_html__('Permission denied.','yt-news'),'',['response'=>403]);
        exit;
    }

    private static function stop(array $fields,array $cursor,string $reason=''): never
    {
        $message=match ($reason) {
            'input'=>__('Enter two to five different email addresses, one per line.','yt-news'),
            'selection'=>__('Check that every address belongs to a confirmed subscriber in this selection.','yt-news'),
            'worker'=>__('Wait for automatic checks to finish or pause them before checking a group.','yt-news'),
            'history'=>__('Check the delivery queue for skipped or interrupted checks before continuing.','yt-news'),
            'expired'=>__('This review expired. Review the group again.','yt-news'),
            default=>__('This check is no longer available. Reopen the mailing to review consent, settings and progress.','yt-news'),
        };
        wp_die(esc_html($message).' '.self::back($fields,$cursor),'',['response'=>$reason==='input'?422:409]);
        exit;
    }

    private static function input(bool $check): array
    {
        global $wpdb;
        $action=$check?self::CHECK:self::REVIEW;
        $cursor=CampaignAdmin::cursor($_POST);
        $names=['campaign','digest','guard'];
        if ($check) { array_push($names,'request','issued','revision','generation','binding'); }
        $fields=[];
        foreach ($names as $name) {
            if (!is_string($_POST[$name]??null)) { self::deny(); }
            $fields[$name]=wp_unslash($_POST[$name]);
        }
        if (($_SERVER['REQUEST_METHOD']??'')!=='POST' || ($_POST['action']??null)!==$action || $cursor===false
            || !NewsletterSingle::allowed() || !NewsletterApprovals::allowed() || !NewsletterApprovals::canOperate()
            || !RestoreGuard::open($wpdb) || !Campaigns::validId($fields['campaign'])
            || !CampaignAudiencePlan::hex($fields['digest']) || !CampaignAudiencePlan::hex($fields['guard'])
            || array_diff(array_keys($_POST),[...$names,...($check?[]:['emails']),...array_keys($cursor),'action','_wpnonce'])
            || ($check && (!Campaigns::validId($fields['request']) || !preg_match('/\A[0-9]{10}\z/',$fields['issued'])
                || !preg_match('/\A[a-f0-9]{64}(?:\.[a-f0-9]{64}){1,4}\z/',$fields['binding'])
                || !CampaignAudiencePlan::hex($fields['generation'])
                || ($fields['revision']!=='empty' && !CampaignAudiencePlan::hex($fields['revision']))))
            || !is_string($_POST['_wpnonce']??null)
            || !wp_verify_nonce(wp_unslash($_POST['_wpnonce']),self::scope($action,$fields,$cursor))) { self::deny(); }
        if (!$check) { $fields+=['request'=>wp_generate_uuid4(),'issued'=>(string)time()]; }
        return [$fields,$cursor];
    }

    private static function addresses(array $fields,array $cursor): array
    {
        $raw=is_string($_POST['emails']??null)?wp_unslash($_POST['emails']):'';
        if (strlen($raw)>5600) { self::stop($fields,$cursor,'input'); }
        $result=[];
        foreach (preg_split('/\r\n|\r|\n/',$raw) as $line) {
            if (trim($line,' ')==='') { continue; }
            $email=Subscribers::canonical($line);
            if (count($result)>=5 || !is_string($email) || !NewsletterProfile::mailAddress($email)
                || isset($result[$email])) { self::stop($fields,$cursor,'input'); }
            $result[$email]=true;
        }
        if (count($result)<2) { self::stop($fields,$cursor,'input'); }
        return array_keys($result);
    }

    /** Recreate the same ordinals as the approved queue. No address or ordinal is posted for execution. */
    private static function select(#[\SensitiveParameter] array $view,string $approval,array &$fields,array $cursor): array
    {
        $check=isset($fields['binding']);
        $wanted=$check?explode('.',$fields['binding']):self::addresses($fields,$cursor);
        $key=hash_hmac('sha256',serialize(['yt-news-group-v1',get_current_blog_id(),get_current_user_id(),
            wp_get_session_token(),$fields['campaign'],$fields['digest'],$fields['guard'],$fields['request'],
            $fields['issued'],$fields['generation'],$approval]),wp_salt('auth'),true);
        $people=iterator_to_array($view['recipients']);
        if (count($people)!==$view['saved']['counts']['unique']) { self::stop($fields,$cursor); }
        ksort($people,SORT_STRING);
        $positions=$tags=$addresses=[];
        $position=0;
        foreach ($people as $subscriber=>[$address,$titles]) {
            ++$position;
            $tag=hash_hmac('sha256',serialize([$position,$subscriber,$address,$titles]),$key);
            $index=array_search($check?$tag:$address,$wanted,true);
            if ($index===false) { continue; }
            if (isset($positions[$index]) || !NewsletterProfile::mailAddress($address)) { self::stop($fields,$cursor); }
            $positions[$index]=$position;
            $tags[$index]=$tag;
            $addresses[$index]=$address;
        }
        if (count($positions)!==count($wanted)) { self::stop($fields,$cursor,'selection'); }
        ksort($tags);
        ksort($addresses);
        $fields['binding']=implode('.',$tags);
        ksort($positions);
        return [array_values($positions),array_values($addresses)];
    }

    private static function current(array $fields,array $cursor): void
    {
        global $wpdb;
        $age=time()-(int)$fields['issued'];
        if ($age<0 || $age>self::LIFETIME) { self::stop($fields,$cursor,'expired'); }
        if (!NewsletterSingle::allowed() || !NewsletterApprovals::canOperate()
            || RestoreGuard::status($wpdb)!==['state'=>'open','revision'=>$fields['guard']]
            || NewsletterWorker::view($fields['campaign'])['generation']!==$fields['generation']) {
            self::stop($fields,$cursor);
        }
    }

    private static function status(NewsletterQueue $queue,array $positions,array $fields,array $cursor): ?array
    {
        $status=$queue->groupStatus($fields['campaign'],$fields['digest'],$positions);
        if ($status===false || ($status && ($status['skipped'] || $status['uncertain'] || $status['closed']
            || $status['attempted']!==$status['simulated']))) { self::stop($fields,$cursor,'history'); }
        return $status;
    }

    public function submit(bool $check): never
    {
        $started=hrtime(true);
        NewsletterPreview::headers();
        [$fields,$cursor]=self::input($check);
        $id=$fields['campaign'];
        $digest=$fields['digest'];
        $auto=NewsletterWorker::view($id);
        if (!in_array($auto['state'],['idle','paused'],true)) { self::stop($fields,$cursor,'worker'); }
        $fields+=['generation'=>$auto['generation']];
        self::current($fields,$cursor);
        $receipt=$this->approvals->history($id);
        if (!is_array($receipt) || $receipt['count']<2 || !hash_equals($digest,$receipt['digest'])
            || (new NewsletterSingle($this->approvals))->status($receipt)!=='available'
            || !($view=$this->approvals->singleView($receipt))) { self::stop($fields,$cursor); }
        [$positions,$addresses]=self::select($view,$receipt['request_id'],$fields,$cursor);
        $subject=$view['parent']['artifact']->profile['subject'];
        unset($view);
        $queue=$this->approvals->queue();
        $status=self::status($queue,$positions,$fields,$cursor);
        $revision=$status['revision']??'empty';
        $allowance=$queue->allowance();
        if (!$allowance || ($check && $fields['revision']!==$revision)) { self::stop($fields,$cursor); }
        self::current($fields,$cursor);
        if ($check && !$allowance['wait']) {
            if ($status===null) {
                if (($queue->needsSetup() && !$queue->initialize($id,$digest)) || !$queue->prepareGroup($id,$digest)) {
                    self::stop($fields,$cursor);
                }
                $status=self::status($queue,$positions,$fields,$cursor);
                if (!$status || $status['held']!==$receipt['count'] || $status['attempted']) { self::stop($fields,$cursor); }
            }
        }
        // A first-time setup may already have scanned the entire audience several times.
        // Commit preparation on its own when needed. A continuation always sees a queue.
        $setupPause=$revision==='empty' && $status!==null && hrtime(true)-$started>=NewsletterQueue::GROUP_STEP_SECONDS*1e9;
        if ($check && !$allowance['wait'] && !$setupPause) {
            self::current($fields,$cursor);
            $ok=$queue->simulateGroup($id,$digest,$status['revision'],$positions);
            $status=self::status($queue,$positions,$fields,$cursor);
            if ((!$ok && !$queue->throttled()) || !$status || !($allowance=$queue->allowance())) {
                self::stop($fields,$cursor);
            }
        }
        self::current($fields,$cursor);
        $fields['revision']=$status['revision']??'empty';
        $members=[];
        foreach ($positions as $i=>$position) {
            $members[$addresses[$i]]=in_array($position,$status['checked_positions']??[],true);
        }
        self::screen($fields,$cursor,$check,$members,$subject,$allowance['wait']);
    }

    private static function screen(array $fields,array $cursor,bool $check,#[\SensitiveParameter] array $members,
        string $subject,int $wait): never
    {
        $total=count($members);
        $checked=count(array_filter($members));
        $done=$total===$checked;
        $title=$done?__('Group checked','yt-news'):($check?__('Group check paused','yt-news'):__('Review group','yt-news'));
        header('Content-Type: text/html; charset=UTF-8');
        header('X-Frame-Options: DENY');
        header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; frame-ancestors 'none'; base-uri 'none'; form-action 'self'");
        echo '<!doctype html><html '.get_language_attributes().'><head><meta charset="utf-8">'
            .'<meta name="viewport" content="width=device-width,initial-scale=1"><title>'.esc_html($title).' · YT News</title>';
        NewsletterSingleAdmin::styles();
        echo '<style>.notice{padding:12px 16px;border-inline-start:4px solid #2271b1;background:#f0f6fc}'
            .'.done{border-color:#008a20;background:#edfaef}ul{list-style:none;padding:0;margin:0 0 20px}'
            .'li{border-bottom:1px solid #dcdcde;padding:8px 0}h2{font-size:1rem;margin:1.25rem 0 .25rem}'
            .'li{display:flex;justify-content:space-between;flex-wrap:wrap;align-items:center;gap:4px 12px}'
            .'li small{font-weight:600;color:#50575e}li[data-checked="yes"] small{color:#00652e}'
            .'progress{width:100%;accent-color:#008a20}main>a{display:inline-block}</style></head><body>'
            .'<main data-group-checked="'.$checked.'" data-group-total="'.$total.'"><strong>YT News</strong><h1>'
            .esc_html($title).'</h1><p class="notice'.($done?' done':'').'">'
            .esc_html__('Simulation only. No email is sent or scheduled.','yt-news').'</p>'
            .'<h2>'.esc_html__('Subject','yt-news').'</h2><bdi>'.NewsletterPreview::literal($subject).'</bdi>';
        if (!$check) {
            echo '<h2>'.esc_html__('Subscriber email addresses','yt-news').'</h2><ul>';
            foreach ($members as $address=>$complete) {
                echo '<li data-checked="'.($complete?'yes':'no').'"><bdi>'.NewsletterPreview::literal($address).'</bdi>'
                    .'<small>'.($complete?esc_html__('Already checked','yt-news'):esc_html__('To check','yt-news')).'</small></li>';
            }
            echo '</ul>';
        }
        echo '<p role="status" id="progress">'.sprintf(esc_html__('%1$d of %2$d subscribers checked.','yt-news'),$checked,$total).'</p>'
            .'<progress aria-labelledby="progress" value="'.$checked.'" max="'.$total.'"></progress>';
        if ($done) {
            echo '<p>'.esc_html__('These checks count toward the full newsletter. You can continue with the remaining subscribers from the mailing.','yt-news').'</p>'
                .self::back($fields,$cursor);
        } else {
            if ($fields['revision']==='empty') {
                echo '<p>'.esc_html__('The first check prepares the full selection. Only this group enters the simulation.','yt-news').'</p>';
            }
            echo '<p>'.esc_html__('Each new check uses one slot from the site’s sending limit. Subscribers already checked are skipped.','yt-news').'</p>';
            if ($check && !$wait) {
                echo '<p>'.esc_html__('YT News saved your progress. Choose Continue group check to run the next part.','yt-news').'</p>';
            }
            if ($wait) {
                echo '<p>'.sprintf(esc_html__('The site has reached its limit. Continue after %s.','yt-news'),
                    esc_html(wp_date('j M Y, H:i:s \U\T\CP',time()+$wait,wp_timezone()))).'</p>';
            }
            echo '<p>'.esc_html__('This review lasts ten minutes. If it expires, enter the same addresses again to pick up where you left off.','yt-news').'</p>';
            self::form(self::CHECK,$fields,$cursor);
            echo '<div><button type="submit">'.($check?esc_html__('Continue group check','yt-news'):esc_html__('Check group','yt-news'))
                .'</button>'.self::back($fields,$cursor).'</div></form>';
        }
        echo '</main></body></html>';
        exit;
    }
}
