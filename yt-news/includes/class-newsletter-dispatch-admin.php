<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/** Admin-only handoff from a private recipient review to the background worker. */
final class NewsletterDispatchAdmin
{
    private const SCHEDULE='yt_news_schedule_dispatch';
    private const CONTROL='yt_news_control_dispatch';

    public function __construct(private NewsletterApprovals $approvals) {}

    public function register(): void
    {
        foreach ([self::SCHEDULE,self::CONTROL] as $action) {
            add_action('admin_post_'.$action,fn()=>$this->submit($action));
        }
    }

    private static function scope(string $action,array $fields,array $cursor): string
    {
        ksort($fields,SORT_STRING);
        return CampaignAdmin::scope($action.'|'.hash('sha256',serialize($fields)),$cursor);
    }

    private static function form(string $id,string $action,array $fields,array $cursor): void
    {
        echo '<form id="'.esc_attr($id).'" method="post" autocomplete="off" action="'.esc_url(admin_url('admin-post.php')).'">';
        foreach (['action'=>$action]+$fields+$cursor as $name=>$value) {
            echo '<input type="hidden" name="'.esc_attr($name).'" value="'.esc_attr($value).'">';
        }
        wp_nonce_field(self::scope($action,$fields,$cursor),'_wpnonce',false);
    }

    /** A different nonce and an independent, initially unchecked confirmation for all reviewed recipients. */
    public static function scheduleForm(array $fields,array $cursor,int $count): void
    {
        $zone=wp_timezone_string();
        echo '<details class="ytn-dispatch"><summary>'.esc_html__('Send in the background or schedule for later','yt-news').'</summary>'
            .'<p>'.esc_html__('Choose this option to close the page after confirmation. WordPress processes the mailing in batches. On quiet sites delivery can start later than requested.','yt-news').'</p>';
        self::form('yt-news-schedule-dispatch',self::SCHEDULE,$fields+['zone'=>$zone],$cursor);
        echo '<label for="ytn-dispatch-when">'.esc_html__('When to start','yt-news').'</label>'
            .'<select id="ytn-dispatch-when" name="when" required>'
            .'<option value="">'.esc_html__('Choose a start time','yt-news').'</option>'
            .'<option value="now">'.esc_html__('As soon as WordPress runs the next batch','yt-news').'</option>'
            .'<option value="later">'.esc_html__('On the date and time below','yt-news').'</option></select>'
            .'<label for="ytn-dispatch-local">'.sprintf(esc_html__('Date and time for a later start (%s)','yt-news'),esc_html($zone)).'</label>'
            .'<input type="datetime-local" id="ytn-dispatch-local" name="local" step="60" aria-describedby="ytn-dispatch-time-hint">'
            .'<p id="ytn-dispatch-time-hint">'.esc_html__('Leave the date empty for the next batch. For a later start, use the site time zone and avoid times that repeat when clocks change.','yt-news').'</p>'
            .'<label><input type="checkbox" name="ack" value="yes" required><span>'
            .($count===1 ? esc_html__('I authorize WordPress to send this newsletter to the reviewed subscriber in the background.','yt-news')
                : sprintf(esc_html__('I authorize WordPress to send this newsletter to all %d reviewed subscribers in the background.','yt-news'),$count))
            .'</span></label><button type="submit">'.esc_html__('Queue newsletter','yt-news').'</button></form></details>';
    }

    private static function deny(): never
    {
        wp_die(esc_html__('Permission denied.','yt-news'),'',['response'=>403]);
        exit;
    }

    private static function stop(string $id,array $cursor,string $message,int $code=409): never
    {
        wp_die(esc_html($message).' <a href="'.esc_url(CampaignAdmin::reviewUrl($id,$cursor).'#yt-news-newsletter-receipt').'">'
            .esc_html__('Open mailing','yt-news').'</a>','',['response'=>$code]);
        exit;
    }

    /** Resolve against the same zone as the review. Never normalize a gap or pick a side of a fold. */
    private static function due(array $fields,array $cursor): int
    {
        $now=time();
        if ($fields['zone']!==wp_timezone_string() || $now<(int)$fields['issued'] || $now-(int)$fields['issued']>600) {
            self::stop($fields['campaign'],$cursor,__('The review expired or the site time zone changed. Review the recipients again.','yt-news'));
        }
        $local=wp_unslash($_POST['local']);
        if ($_POST['when']==='now' && $local==='') { return 0; }
        if ($_POST['when']==='later' && strlen($local)===16) {
            $choice=CampaignTime::resolve($local,$fields['zone'],'',gmdate('Y-m-d H:i:s',$now));
            if ($choice) {
                $date=new \DateTimeImmutable($choice['utc'],new \DateTimeZone('UTC'));
                return $date->getTimestamp();
            }
        }
        self::stop($fields['campaign'],$cursor,__('Choose a valid future date and time in the site time zone, or leave the date empty and choose the next batch. Times that repeat or do not exist during a clock change are unavailable.','yt-news'),422);
    }

    private function submit(string $action): never
    {
        global $wpdb;
        NewsletterPreview::headers();
        $schedule=$action===self::SCHEDULE;
        $cursor=CampaignAdmin::cursor($_POST);
        $names=$schedule ? ['campaign','digest','request','issued','binding','zone'] : ['campaign','digest','generation','operation'];
        $fields=[];
        foreach ($names as $name) {
            if (!is_string($_POST[$name]??null)) { self::deny(); }
            $fields[$name]=wp_unslash($_POST[$name]);
        }
        $ack=$schedule || $fields['operation']!=='pause';
        $id=$fields['campaign'];
        if (($_SERVER['REQUEST_METHOD']??'')!=='POST' || ($_POST['action']??null)!==$action || $cursor===false
            || !NewsletterSingle::allowed() || !NewsletterApprovals::allowed() || !NewsletterApprovals::canOperate()
            || !RestoreGuard::open($wpdb) || !Campaigns::validId($id) || !CampaignAudiencePlan::hex($fields['digest'])
            || array_diff(array_keys($_POST),['action','_wpnonce',...$names,...array_keys($cursor),
                ...($schedule?['when','local']:[]),...($ack?['ack']:[])])
            || ($ack && ($_POST['ack']??null)!=='yes')
            || ($schedule
                ? (!Campaigns::validId($fields['request']) || !preg_match('/\A[0-9]{10}\z/',$fields['issued'])
                    || (!CampaignAudiencePlan::hex($fields['binding']) && !NewsletterSingle::validGroupBinding($fields['binding']))
                    || !is_string($_POST['local']??null) || !in_array($_POST['when']??null,['now','later'],true))
                : (!CampaignAudiencePlan::hex($fields['generation']) || !in_array($fields['operation'],['pause','resume','cancel'],true)))
            || !is_string($_POST['_wpnonce']??null)
            || !wp_verify_nonce(wp_unslash($_POST['_wpnonce']),self::scope($action,$fields,$cursor))) { self::deny(); }
        $receipt=$this->approvals->history($id);
        $ok=is_array($receipt) && hash_equals($receipt['digest'],$fields['digest']) && ($schedule
            ? NewsletterDispatch::schedule($receipt,$fields['request'],(int)$fields['issued'],$fields['binding'],self::due($fields,$cursor))
            : NewsletterDispatch::control($receipt,$fields['generation'],$fields['operation']));
        if (!$ok || !wp_safe_redirect(CampaignAdmin::reviewUrl($id,$cursor).'#yt-news-single-delivery',303)) {
            self::stop($id,$cursor,__('Reopen this mailing to check the latest delivery status, approval and WordPress scheduler before continuing.','yt-news'));
        }
        exit;
    }

    private static function controlForm(array $receipt,array $row,array $cursor,string $operation): void
    {
        $fields=['campaign'=>$receipt['campaign'],'digest'=>$receipt['digest'],'generation'=>$row['generation'],'operation'=>$operation];
        self::form('yt-news-dispatch-'.$operation,self::CONTROL,$fields,$cursor);
        if ($operation!=='pause') {
            echo '<label><input type="checkbox" name="ack" value="yes" required> '
                .($operation==='resume' ? esc_html__('Resume background sending for the remaining recipients.','yt-news')
                    : esc_html__('Permanently cancel the remaining copies.','yt-news')).'</label>';
        }
        $label=match ($operation) {
            'pause'=>__('Pause delivery','yt-news'),
            'resume'=>__('Resume delivery','yt-news'),
            'cancel'=>__('Cancel remaining delivery','yt-news'),
        };
        echo '<button type="submit" class="button">'.esc_html($label).'</button></form>';
    }

    /** Use the same result summary in the mailing and in Reports. No subscriber lookup is needed. */
    public static function results(array $row): void
    {
        $state=$row['state'];
        $counts=array_count_values($row['results']);
        $total=count($row['results']);
        $accepted=$counts['accepted']??0;
        $label=match ($state) {
            'queued'=>$row['reason']==='claim' ? __('Processing','yt-news') : __('Queued','yt-news'),
            'paused'=>__('Paused','yt-news'),
            'cancelled'=>__('Cancelled','yt-news'),
            'complete'=>__('Completed','yt-news'),
            default=>__('On hold','yt-news'),
        };
        echo '<p role="status"><strong>'.esc_html($label).'</strong> · '
            .sprintf(esc_html__('%1$d of %2$d accepted by the mail service','yt-news'),$accepted,$total).'</p>';
        echo '<p>'.sprintf(esc_html__('Original start time %s','yt-news'),
            esc_html(wp_date('j M Y, H:i:s \U\T\CP',$row['scheduled'],wp_timezone()))).'</p>';
        if ($state==='queued' && time()-$row['due']>300) {
            echo '<p role="alert">'.esc_html__('The scheduled check is more than five minutes late. Check the WordPress scheduler before taking further action.','yt-news').'</p>';
        }
        if ($state==='queued' && $row['reason']!=='claim') {
            echo '<p>'.sprintf(esc_html__('Next WordPress check due %s. A quiet site can run it later.','yt-news'),
                esc_html(wp_date('j M Y, H:i:s \U\T\CP',$row['due'],wp_timezone()))).'</p>';
        }
        if (!empty($counts['skipped'])) {
            echo '<p>'.sprintf(esc_html__('Skipped after checking eligibility (%d)','yt-news'),$counts['skipped']).'</p>';
        }
        $note=match ($state) {
            'cancelled'=>__('No further copies will be attempted. Copies already accepted cannot be recalled.','yt-news'),
            'complete'=>__('Check individual results below. Acceptance by the mail service does not confirm inbox delivery.','yt-news'),
            'held'=>__('Delivery stopped. Check the mail log and individual results before taking further action. There is no automatic retry.','yt-news'),
            default=>match ($row['reason']) {
                'retry'=>__('A temporary failure occurred before the mail service accepted a copy. The next attempt will respect the retry delay.','yt-news'),
                'limit'=>__('Waiting for the site sending limit to allow another batch.','yt-news'),
                'stale'=>__('WordPress missed the scheduled run. Review the mailing before resuming.','yt-news'),
                'blocked'=>__('Check the mailing, sender and delivery settings before continuing.','yt-news'),
                'interrupted','uncertain'=>__('Check the mail log for an interrupted attempt. A copy with an uncertain outcome will not be retried.','yt-news'),
                default=>'',
            },
        };
        if ($note!=='') { echo '<p>'.esc_html($note).'</p>'; }
        echo '<details class="ytn-batch-progress"><summary>'.esc_html__('Show individual results','yt-news').'</summary>'
            .'<p>'.esc_html__('Recipients are numbered in the order you confirmed.','yt-news').'</p><ol class="ytn-group-results">';
        foreach ($row['results'] as $i=>$status) {
            echo '<li data-recipient-status="'.esc_attr($status).'"><span>'
                .sprintf(esc_html__('Recipient %d','yt-news'),$i+1).'</span>';
            NewsletterDeliveryReports::badge($status);
            echo '</li>';
        }
        echo '</ol></details>';
    }

    public static function panel(array $receipt,array $cursor,bool $current): void
    {
        global $wpdb;
        if (!NewsletterSingle::allowed()) { return; }
        $guard=RestoreGuard::status($wpdb);
        $row=NewsletterSingleRecord::read($wpdb,$receipt);
        if ($guard['state']!=='open' || ($row['status']??null)!=='dispatch') { return; }
        echo '<section id="yt-news-single-delivery" class="ytn-single" tabindex="-1" data-single-status="dispatch" data-dispatch-state="'
            .esc_attr($row['state']).'"><h3>'.esc_html__('Background delivery','yt-news').'</h3>';
        self::results($row);
        if ($current) { NewsletterGroupDelivery::lookupForm($receipt,$row,$guard['revision'],$cursor); }
        if (in_array($row['state'],['queued','paused'],true)) {
            if ($row['state']==='queued' && !NewsletterDispatch::scheduled($receipt['campaign'],$row)) {
                echo '<p role="alert">'.esc_html__('The scheduled event is missing. Pause and resume delivery to register it again.','yt-news').'</p>';
            }
            echo '<p>'.esc_html__('A copy in progress may still finish. You cannot recall copies already accepted.','yt-news').'</p>'
                .'<div class="ytn-queue-actions">';
            if ($row['state']==='queued') {
                self::controlForm($receipt,$row,$cursor,'pause');
            } elseif ($row['actor']===get_current_user_id()) {
                self::controlForm($receipt,$row,$cursor,'resume');
            } else {
                echo '<p>'.esc_html__('Only the original sender can resume this mailing.','yt-news').'</p>';
            }
            echo '<a class="button" href="'.esc_url(CampaignAdmin::reviewUrl($receipt['campaign'],$cursor).'#yt-news-single-delivery').'">'
                .esc_html__('Refresh progress','yt-news').'</a></div>'
                .'<details class="ytn-batch-progress"><summary>'.esc_html__('Cancel remaining delivery','yt-news').'</summary>';
            self::controlForm($receipt,$row,$cursor,'cancel');
            echo '</details>';
        }
        NewsletterDeliveryReports::link();
        echo '</section>';
    }
}
