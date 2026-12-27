<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/** Explicit group confirmation and private results. Simulation forms cannot submit these actions. */
final class NewsletterGroupDelivery
{
    private const SEND='yt_news_send_group';
    private const RESUME='yt_news_review_group_remainder';
    private const LOOKUP='yt_news_group_results';

    public function __construct(private NewsletterApprovals $approvals) {}

    public function register(): void
    {
        foreach ([self::SEND,self::RESUME,self::LOOKUP] as $action) {
            add_action('admin_post_'.$action,fn()=>$this->submit($action));
        }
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

    private static function deny(): never
    {
        wp_die(esc_html__('Permission denied.','yt-news'),'',['response'=>403]);
        exit;
    }

    private static function stop(string $id,array $cursor): never
    {
        wp_die(esc_html__('Reopen this mailing to check the latest results, subscriber consent and sending limits before continuing.','yt-news')
            .' <a href="'.esc_url(CampaignAdmin::reviewUrl($id,$cursor).'#yt-news-newsletter-receipt').'">'
            .esc_html__('Open mailing','yt-news').'</a>','',['response'=>409]);
        exit;
    }

    private static function state(array $receipt,array $row,string $guard): string
    {
        return hash_hmac('sha256',serialize([$receipt,$row,$guard]),wp_salt('auth'));
    }

    private function submit(string $action): never
    {
        global $wpdb;
        NewsletterPreview::headers();
        $cursor=CampaignAdmin::cursor($_POST);
        $send=$action===self::SEND;
        $run=$send && isset($_POST['run']);
        $names=$send?['campaign','digest','request','issued','binding']:['campaign','state'];
        if ($run) { $names[]='run'; }
        $fields=[];
        foreach ($names as $name) {
            if (!is_string($_POST[$name]??null)) { self::deny(); }
            $fields[$name]=wp_unslash($_POST[$name]);
        }
        $id=$fields['campaign'];
        if (($_SERVER['REQUEST_METHOD']??'')!=='POST' || ($_POST['action']??null)!==$action || $cursor===false
            || !NewsletterSingle::allowed() || !NewsletterApprovals::allowed() || !NewsletterApprovals::canOperate()
            || !RestoreGuard::open($wpdb) || !Campaigns::validId($id)
            || ($run && $fields['run']!=='yes')
            || array_diff(array_keys($_POST),['action','_wpnonce',...$names,...array_keys($cursor),...($send?['ack']:[])])
            || ($send && (($_POST['ack']??null)!=='yes' || !CampaignAudiencePlan::hex($fields['digest'])
                || !Campaigns::validId($fields['request']) || !preg_match('/\A[0-9]{10}\z/',$fields['issued'])
                || !NewsletterSingle::validGroupBinding($fields['binding'])))
            || !is_string($_POST['_wpnonce']??null)
            || !wp_verify_nonce(wp_unslash($_POST['_wpnonce']),self::scope($action,$fields,$cursor))) { self::deny(); }
        $receipt=$this->approvals->history($id);
        if (!is_array($receipt)) { self::stop($id,$cursor); }
        if (!$send) {
            $row=NewsletterSingleRecord::read($wpdb,$receipt);
            $guard=RestoreGuard::status($wpdb);
            if (!in_array($row['status']??null,$action===self::LOOKUP?['group','dispatch']:['group'],true) || $guard['state']!=='open'
                || !hash_equals(self::state($receipt,$row,$guard['revision']),$fields['state'])) { self::stop($id,$cursor); }
            if ($action===self::LOOKUP) { $this->lookup($receipt,$row,$guard,$cursor); }
            if (!NewsletterSingleRecord::resumable($row) || $row['actor']!==get_current_user_id()) { self::stop($id,$cursor); }
            $this->confirm($receipt,null,$cursor);
        }
        if (!hash_equals($receipt['digest'],$fields['digest'])) { self::stop($id,$cursor); }
        $result=(new NewsletterSingle($this->approvals))->deliverGroup(
            $receipt,$fields['request'],(int)$fields['issued'],$fields['binding'],$run);
        if (!$result) { self::stop($id,$cursor); }
        if ($run) {
            if ($result['next']!==null) {
                $fields['binding']=$result['next'];
                $result['nonce']=wp_create_nonce(self::scope(self::SEND,$fields,$cursor));
            }
            wp_send_json($result);
        }
        if (!wp_safe_redirect(CampaignAdmin::reviewUrl($id,$cursor).'#yt-news-single-delivery',303)) {
            self::stop($id,$cursor);
        }
        exit;
    }

    /** Address resolution requires a separate POST bound to the current signed results. */
    public static function lookupForm(array $receipt,array $row,string $guard,array $cursor): void
    {
        self::form(self::LOOKUP,['campaign'=>$receipt['campaign'],'state'=>self::state($receipt,$row,$guard)],$cursor);
        echo '<button class="button" type="submit">'.esc_html__('View recipients and results','yt-news').'</button></form>';
    }

    public static function panel(array $receipt,array $cursor,bool $current): void
    {
        global $wpdb;
        if (!NewsletterSingle::allowed()) { return; }
        $guard=RestoreGuard::status($wpdb);
        $row=NewsletterSingleRecord::read($wpdb,$receipt);
        if ($guard['state']!=='open' || ($row['status']??null)!=='group') { return; }
        echo '<section id="yt-news-single-delivery" class="ytn-single" tabindex="-1" data-single-status="group">'
            .'<h3>'.esc_html__('Group delivery','yt-news').'</h3>';
        self::results($row['results']);
        if ($current) { self::lookupForm($receipt,$row,$guard['revision'],$cursor); }
        if (!$current && NewsletterSingleRecord::resumable($row)) {
            echo '<p>'.esc_html__('The original approval is no longer current. You cannot send the remaining copies.','yt-news').'</p>';
        }
        if ($current && NewsletterSingleRecord::resumable($row) && $row['actor']===get_current_user_id()) {
            $wait=DeliveryBudget::status($wpdb)['wait']??null;
            if ($wait===0) {
                $fields=['campaign'=>$receipt['campaign'],'state'=>self::state($receipt,$row,$guard['revision'])];
                self::form(self::RESUME,$fields,$cursor);
                echo '<button class="button button-primary" type="submit">'.esc_html__('Review remaining recipients','yt-news').'</button></form>';
            } elseif ($wait!==null) {
                echo '<p>'.sprintf(esc_html__('The site has reached its limit. Continue after %s.','yt-news'),
                    esc_html(wp_date('j M Y, H:i:s \U\T\CP',time()+$wait,wp_timezone()))).'</p>'
                    .'<a class="button" href="'.esc_url(CampaignAdmin::reviewUrl($receipt['campaign'],$cursor).'#yt-news-single-delivery').'">'
                    .esc_html__('Refresh availability','yt-news').'</a>';
            }
        }
        NewsletterDeliveryReports::link();
        echo '</section>';
    }

    /** Report and normal admin views never need to resolve a mailbox. */
    public static function results(array $results): void
    {
        $large=count($results)>NewsletterSingle::BATCH_LIMIT;
        if ($large) {
            $counts=array_count_values($results);
            echo '<p><strong>'.sprintf(esc_html__('%1$d of %2$d accepted by the mail service','yt-news'),
                $counts['accepted']??0,count($results)).'</strong></p>'
                .'<details class="ytn-batch-progress"><summary>'.esc_html__('Show individual results','yt-news').'</summary>';
        }
        echo '<p>'.esc_html__('Recipients are numbered in the order you confirmed. Acceptance by the mail service does not confirm inbox delivery.','yt-news').'</p>'
            .'<ol class="ytn-group-results">';
        foreach ($results as $index=>$status) {
            echo '<li data-recipient-status="'.esc_attr($status).'"><span>'
                .sprintf(esc_html__('Recipient %d','yt-news'),$index+1).'</span>';
            NewsletterDeliveryReports::badge($status);
            echo '</li>';
        }
        echo '</ol>';
        if ($large) { echo '</details>'; }
        if (in_array('pending',$results,true)) {
            echo '<p role="status">'.esc_html__('A result is pending. Reopen this mailing later. If it stays pending, check the mail log. YT News will never repeat the attempt.','yt-news').'</p>';
        } elseif (array_diff($results,['accepted','waiting'])) {
            echo '<p role="status">'.esc_html__('Group delivery stopped. Check the mail log. YT News will not retry any recipient or send the remaining copies.','yt-news').'</p>';
        } elseif (in_array('waiting',$results,true)) {
            echo '<p>'.esc_html__('Some copies are still waiting. If the delivery page is open, check its progress before reviewing the remaining recipients.','yt-news').'</p>';
        }
    }

    private static function page(string $title,string $nonce=''): void
    {
        NewsletterPreview::headers();
        header('Content-Type: text/html; charset=UTF-8');
        header('X-Frame-Options: DENY');
        $script=$nonce!=='' ? "script-src 'nonce-$nonce'; connect-src 'self'; " : '';
        header("Content-Security-Policy: default-src 'none'; ".$script."style-src 'unsafe-inline'; frame-ancestors 'none'; base-uri 'none'; form-action 'self'");
        echo '<!doctype html><html '.get_language_attributes().'><head><meta charset="utf-8">'
            .'<meta name="viewport" content="width=device-width,initial-scale=1"><title>'.esc_html($title).' · YT News</title>';
        NewsletterSingleAdmin::styles();
        echo '<style>ol{padding-inline-start:3.2rem}li{padding:8px 0;border-bottom:1px solid #dcdcde}'
            .'li small,li span{display:block;font-weight:600;color:#185938}main>a{display:inline-block}
            #ytn-review ol{max-height:20rem;max-height:min(20rem,50vh);overflow:auto;padding-inline:3.75rem 4px;border:1px solid #c3c4c7}
            #ytn-review li:focus{outline:2px solid #2271b1;outline-offset:-2px}
            #ytn-review a[href="#ytn-first-waiting"]{display:inline-block;padding-inline:0}
            li[data-batch=now]{background:#eef6ff;border-inline-start:3px solid #2271b1;padding-inline:10px}
            li[data-batch=now] small{color:#135e96}li[data-batch=later] small{color:#50575e}
            [hidden]{display:none!important}progress{width:100%;height:18px;accent-color:#135e96}
            #ytn-run a{display:inline-block}button:disabled{background:#50575e;cursor:default}</style></head>'
            .'<body><main><strong>YT News</strong><h1>'.esc_html($title).'</h1>';
    }

    /** Show addresses privately only while the signed selection can still be matched in full. */
    private function lookup(array $receipt,array $row,array $guard,array $cursor): never
    {
        global $wpdb;
        $id=$receipt['campaign'];
        $actor=get_current_user_id();
        $view=$this->approvals->singleView($receipt);
        if (!$view) { self::stop($id,$cursor); }
        $people=iterator_to_array($view['recipients']);
        ksort($people,SORT_STRING);
        $addresses=array_values(array_column($people,0));
        if (count($addresses)!==$receipt['count'] || $actor!==get_current_user_id() || !NewsletterSingle::allowed()
            || RestoreGuard::status($wpdb)!==$guard || NewsletterSingleRecord::read($wpdb,$receipt)!==$row) { self::stop($id,$cursor); }
        self::page(__('Recipients and results','yt-news'));
        echo '<ol>';
        foreach ($row['positions'] as $index=>$position) {
            echo '<li><bdi>'.NewsletterPreview::literal($addresses[$position-1]).'</bdi>';
            NewsletterDeliveryReports::badge($row['results'][$index]);
            echo '</li>';
        }
        echo '</ol><a href="'.esc_url(CampaignAdmin::reviewUrl($id,$cursor).'#yt-news-single-delivery').'">'
            .esc_html__('Back to mailing','yt-news').'</a></main></body></html>';
        exit;
    }

    public function confirm(array $receipt,#[\SensitiveParameter] ?array $emails,array $cursor): never
    {
        $request=wp_generate_uuid4();
        $issued=time();
        $review=(new NewsletterSingle($this->approvals))->reviewGroup($receipt,$emails,$request,$issued);
        if (!$review) { self::stop($receipt['campaign'],$cursor); }
        $fields=['campaign'=>$receipt['campaign'],'digest'=>$receipt['digest'],'request'=>$request,
            'issued'=>(string)$issued,'binding'=>$review['binding']];
        $count=count($review['batch']);
        $later=count(array_keys($review['results'],'waiting',true))-$count;
        $nonce=$later>0 ? base64_encode(random_bytes(18)) : '';
        self::page($emails===null ? __('Review remaining recipients','yt-news') : __('Review group delivery','yt-news'),$nonce);
        echo '<div id="ytn-review"><p class="warning">'.esc_html__('This sends a real newsletter. Each recipient gets a separate email with personal unsubscribe links. You cannot undo a send.','yt-news').'</p><dl>';
        foreach ([
            [__('Subject','yt-news'),$review['subject']],
            [__('From','yt-news'),$review['sender'].' <'.$review['from'].'>'],
            [__('Reply to','yt-news'),$review['reply']],
            [__('Delivery method','yt-news'),$review['method']],
        ] as [$label,$value]) {
            echo '<dt>'.esc_html($label).'</dt><dd><bdi>'.NewsletterPreview::literal($value).'</bdi></dd>';
        }
        $total=count($review['addresses']);
        $remaining=$count+$later;
        echo '</dl><h2 id="ytn-recipients">'.esc_html__('Recipients','yt-news').' ('.$total.')</h2>';
        if ($remaining<$total) {
            echo '<a href="#ytn-first-waiting">'.esc_html__('Review remaining recipients','yt-news')
                .' ('.$remaining.')</a>';
        }
        if ($later>0) {
            echo '<p><strong id="ytn-scope">'.sprintf(esc_html__('This confirmation covers %1$d of the %2$d remaining recipients.','yt-news'),
                $count,$count+$later).'</strong></p>';
        }
        if ($count+$later>DeliveryBudget::minuteLimit()) {
            echo '<p>'.esc_html__('This group exceeds the site’s per-minute limit. If you send from this page, keep it open until delivery finishes.','yt-news').'</p>';
        }
        echo '<ol tabindex="0" aria-labelledby="ytn-recipients">';
        foreach ($review['addresses'] as $index=>$address) {
            $state=$review['results'][$index]==='accepted' ? 'accepted'
                : (in_array($index,$review['batch'],true) ? 'now' : 'later');
            $label=match($state) {
                'accepted'=>esc_html__('Already accepted. No second copy.','yt-news'),
                'now'=>esc_html__('Selected for this send','yt-news'),
                'later'=>esc_html__('Waiting for a later confirmation','yt-news'),
            };
            $target=$remaining<$total && $index===$review['batch'][0] ? ' id="ytn-first-waiting" tabindex="-1"' : '';
            echo '<li data-batch="'.$state.'"'.$target.'><bdi>'.NewsletterPreview::literal($address).'</bdi><small>'.$label.'</small></li>';
        }
        echo '</ol><p>'.(count($review['addresses'])>NewsletterSingle::SHORT_GROUP && $later>0
            ? esc_html__('Confirm within ten minutes. Automatic delivery can run for up to two hours. After ten minutes without progress, reopen the mailing to review the remaining copies.','yt-news')
            : esc_html__('This confirmation expires in ten minutes. If delivery pauses, reopen the mailing to check progress.','yt-news')).'</p>';
        self::form(self::SEND,$fields,$cursor);
        echo '<label><input type="checkbox" name="ack" value="yes" required><span>'
            .esc_html__('I checked the recipients selected for this send and want to send their copies now.','yt-news').'</span></label>'
            .'<div><button type="submit">'.($count===1 ? esc_html__('Send to one remaining subscriber','yt-news')
                : sprintf(esc_html__('Send newsletter to %d subscribers','yt-news'),$count)).'</button>'
            .'<a href="'.esc_url(CampaignAdmin::reviewUrl($receipt['campaign'],$cursor).'#yt-news-newsletter-receipt').'">'
            .esc_html__('Back without sending','yt-news').'</a></div></form>';
        if ($emails!==null && class_exists(NewsletterDispatchAdmin::class)) {
            NewsletterDispatchAdmin::scheduleForm($fields,$cursor,count($review['addresses']));
        }
        echo '</div>';
        if ($later>0) {
            self::progress($fields,$cursor,$nonce,count($review['addresses']),$count+$later);
        }
        echo '</main></body></html>';
        exit;
    }

    /** The fallback form always confirms one batch. Only the enhanced review offers the full count. */
    private static function progress(array $fields,array $cursor,string $nonce,int $total,int $remaining): void
    {
        $asset=__DIR__.'/../assets/group-delivery.js';
        $script=is_readable($asset) ? file_get_contents($asset) : false;
        if (!$script) { return; }
        $fields['run']='yes';
        $labels=[
            'nonce'=>wp_create_nonce(self::scope(self::SEND,$fields,$cursor)),
            'scope'=>__('One confirmation covers all selected recipients. Keep this page open. YT News sends up to five copies at a time and checks consent before each email.','yt-news'),
            'send'=>sprintf(__('Send newsletter to %d subscribers','yt-news'),$remaining),
            'title'=>__('Group delivery','yt-news'),
            'count'=>__('%1$d of %2$d accepted by the mail service','yt-news'),
            'sending'=>__('Sending the current batch…','yt-news'),
            'next'=>__('The next batch will start automatically.','yt-news'),
            'wait'=>__('Site limit reached. Delivery will continue automatically at %s.','yt-news'),
            'pausing'=>__('Pausing after the current batch finishes…','yt-news'),
            'paused'=>__('Delivery paused. Open the mailing to review the remaining recipients before sending again.','yt-news'),
            'complete'=>__('The mail service accepted every copy. Inbox delivery is unconfirmed.','yt-news'),
            'stopped'=>__('Delivery stopped. Open the mailing and check the mail log before taking further action. No automatic retry will take place.','yt-news'),
        ];
        echo '<section hidden id="ytn-run" tabindex="-1"';
        foreach ($labels as $name=>$text) {
            echo ' data-'.$name.'="'.esc_attr($text).'"';
        }
        echo '><p id="ytn-count" aria-live="polite"></p><progress aria-labelledby="ytn-count" max="'.$total.'" value="'.($total-$remaining).'"></progress>'
            .'<p role="status" aria-live="polite" aria-atomic="true"></p>'
            .'<p id="ytn-note">'.esc_html__('Pausing or closing this page stops the next batch. The current batch can still finish.','yt-news').'</p>'
            .'<button type="button">'.esc_html__('Pause delivery','yt-news').'</button>'
            .'<a hidden href="'.esc_url(CampaignAdmin::reviewUrl($fields['campaign'],$cursor).'#yt-news-single-delivery').'">'
            .esc_html__('Open mailing','yt-news').'</a></section>'
            .'<script nonce="'.esc_attr($nonce).'">'.$script.'</script>';
    }
}
