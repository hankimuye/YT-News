<?php
declare(strict_types=1);
namespace YTNews;
if (!defined('ABSPATH')) { exit; }

final class CampaignApprovalAdmin
{
    private const INIT='yt_news_init_rehearsal_approvals';
    private const APPROVE='yt_news_approve_rehearsal';
    private const FIELDS=['campaign','snapshot','digest','request_id','local','zone','offset','utc'];

    public function __construct(private CampaignApprovals $approvals){}
    public function register(): void
    {
        add_action('admin_post_'.self::INIT,[$this,'initialize']);
        add_action('admin_post_'.self::APPROVE,[$this,'approve']);
    }
    private static function post(string $key): string
    {
        return is_string($_POST[$key]??null)?wp_unslash($_POST[$key]):'';
    }
    private static function hidden(array $values): void
    {
        foreach($values as $k=>$v){echo '<input type="hidden" name="'.esc_attr($k).'" value="'.esc_attr($v).'">';}
    }
    private static function fail(string $message,int $status): never
    {
        NewsletterPreview::headers();
        wp_die(esc_html($message),'',['response'=>$status,'back_link'=>true]);exit;
    }
    private static function nonce(string $action,array $fields): string
    {
        return $action.'|'.hash('sha256',serialize($fields));
    }
    private static function authorize(string $action,array $fields): array
    {
        global $wpdb;
        NewsletterPreview::headers();
        $cursor=CampaignAdmin::cursor($_POST);
        if(($_SERVER['REQUEST_METHOD']??'')!=='POST'||!CampaignApprovals::allowed()||self::post('action')!==$action
            ||!RestoreGuard::open($wpdb)||$cursor===false||!wp_verify_nonce(self::post('_wpnonce'),CampaignAdmin::scope(self::nonce($action,$fields),$cursor))){
            self::fail(__('Permission denied.','yt-news'),403);
        }
        return $cursor;
    }
    private static function redirect(array $fields,array $cursor, bool $review = false): never
    {
        if ($review) { $cursor += ['approval_review'=>'1', 'local'=>'']; }
        $url=add_query_arg(['page'=>CampaignAdmin::SLUG,'campaign'=>$fields['campaign'],'snapshot'=>$fields['snapshot']]+$cursor,admin_url('admin.php'));
        if(!wp_safe_redirect($url,303)){self::fail(__('Permission denied.','yt-news'),403);}
        exit;
    }
    public function initialize(): never
    {
        $fields=['campaign'=>self::post('campaign'),'snapshot'=>self::post('snapshot')];
        $cursor=self::authorize(self::INIT,$fields);
        if(!Access::can(Access::SETUP)){self::fail(__('Permission denied.','yt-news'),403);}
        if(!$this->approvals->initialize(...array_values($fields))){self::fail(__('Rehearsal approval storage is unavailable.','yt-news'),422);}
        self::redirect($fields,$cursor,true);
    }
    public function approve(): never
    {
        $fields=[];
        foreach(self::FIELDS as $name){
            if(!is_string($_POST[$name]??null)||strlen($_POST[$name])>100){self::fail(__('Permission denied.','yt-news'),403);}
            $fields[$name]=self::post($name);
        }
        $cursor=self::authorize(self::APPROVE,$fields);
        $ack=self::post('ack')==='yes';
        if(!$ack){self::fail(__('Confirm the rehearsal before approving it.','yt-news'),422);}
        $articleIssue = null;
        if(!$this->approvals->approve($fields,$ack,$articleIssue)){
            if ($articleIssue) { self::fail($articleIssue->get_error_message(),409); }
            self::fail(__('Approval could not be confirmed. Reopen the mailing to check its status, recipients, images and time before trying again.','yt-news'),409);
        }
        self::redirect($fields,$cursor);
    }
    private static function when(array $time): string
    {
        $zone = $time['zone'];
        if ($zone === 'UTC' || $zone === '+00:00') { return $time['utc'] . ' UTC'; }
        $label = $zone === $time['offset'] ? 'UTC' . $zone : $zone . ' (UTC' . $time['offset'] . ')';
        return str_replace('T', ' ', $time['local']) . ' ' . $label . ' · ' . $time['utc'] . ' UTC';
    }
    /** A missing table is normal on a fresh site. Only verified decisions expose queue actions. */
    public function decision(string $id): array|false|null
    {
        return get_option(CampaignApprovalStorage::STATE, false) === false ? null : $this->approvals->history($id);
    }
    public function status(string $id, array|false $saved, array $cursor): void
    {
        if($saved===false){
            echo '<p class="notice notice-warning inline">'.esc_html__('The rehearsal record is unavailable or its audience was retired. No work is scheduled.','yt-news').'</p>';
            return;
        }
        $url=add_query_arg(['page'=>CampaignAdmin::SLUG,'campaign'=>$id,'snapshot'=>$saved['intent']['snapshot']]+$cursor,admin_url('admin.php'));
        echo '<section class="notice notice-info inline ytn-decision"><h2>'.esc_html__('Rehearsal approved','yt-news').'</h2><p>'
            .esc_html__('Recorded rehearsal time','yt-news').' · '.esc_html(self::when($saved['timing'])).'</p><p>'
            .'<a href="'.esc_url($url).'">'.esc_html__('Reviewed selection','yt-news').'</a> · '
            .esc_html__('Unique test recipients','yt-news').' ('.(int)$saved['unique'].')</p><p>'
            .esc_html__('You approved a rehearsal only. To change it, select recipients again from the newsletter preview.','yt-news').'</p>';
        if($saved['timing']['zone']!==wp_timezone_string()){
            echo '<p><strong>'.esc_html__('The site time zone has changed. The recorded UTC time stays the same.','yt-news').'</strong></p>';
        }
        echo '</section>';
    }
    private static function zoneLabel(string $zone): string
    {
        if ($zone === '+00:00') { return 'UTC'; }
        return str_starts_with($zone, '+') || str_starts_with($zone, '-') ? 'UTC' . $zone : $zone;
    }

    private static function timeForm(array $base,string $zone,string $local,array $choices): void
    {
        echo '<form id="yt-news-approval-time" method="get" action="'.esc_url(admin_url('admin.php')).'">';
        self::hidden(['page'=>CampaignAdmin::SLUG]+$base+['approval_review'=>'1']);
        echo '<p><label>'.esc_html__('Local rehearsal time','yt-news').' ('.esc_html(self::zoneLabel($zone)).') '
            .'<input type="datetime-local" name="local" step="60" value="'.esc_attr($local).'"></label></p>';
        if(count($choices)>1){
            echo '<p><label>'.esc_html__('This local time occurs twice. Choose the intended UTC offset.','yt-news').' '
                .'<select name="offset"><option value="">'.esc_html__('Choose an offset','yt-news').'</option>';
            foreach($choices as $v){echo '<option value="'.esc_attr($v['offset']).'">'.esc_html('UTC'.$v['offset'].' · '.$v['utc'].' UTC').'</option>';}
            echo '</select></label></p>';
        }
        echo '<p>'.esc_html__('Leave the time empty to use the moment of approval. No delivery will be scheduled.','yt-news').'</p>'
            .'<button class="button button-primary">'.esc_html__('Review rehearsal','yt-news').'</button></form>';
    }
    public function screen(array $campaign, array $selection, array $cursor): void
    {
        global $wpdb;
        if (!$selection['counts']['unique']) {
            echo '<p>' . esc_html__('No test recipients qualify. Check their consent for the selected lists before starting a rehearsal.', 'yt-news') . '</p>';
            return;
        }
        if (!CampaignApprovals::allowed()) {
            echo '<p>' . esc_html__('Your selection is saved. A user with approval access can rehearse this mailing.', 'yt-news') . '</p>';
            return;
        }
        if (!RestoreGuard::open($wpdb)) {
            echo '<p>' . esc_html__('Rehearsals are unavailable during a restore hold.', 'yt-news') . '</p>';
            return;
        }
        echo '<section class="ytn-rehearse" aria-labelledby="yt-news-rehearse-heading">'
            . '<h2 id="yt-news-rehearse-heading">' . esc_html__('Rehearse', 'yt-news') . '</h2><p>'
            . esc_html__('This is a simulation. No one will receive an email.', 'yt-news') . '</p>';
        $base = ['campaign'=>$campaign['id'], 'snapshot'=>$selection['id']];
        if (($check = Campaigns::checkArticles($campaign)) !== true) {
            echo '<p role="alert">'.esc_html($check->get_error_message()).'</p>';
        } elseif (!$this->approvals->ready()) {
            if (Access::can(Access::SETUP) && get_option(CampaignApprovalStorage::STATE, false) === false) {
                echo '<p>' . esc_html__('Set up rehearsals once for this site. You can check the details and choose a time before approving.', 'yt-news') . '</p>'
                    . '<form id="yt-news-init-approval" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
                self::hidden(['action'=>self::INIT]+$base+$cursor);
                wp_nonce_field(CampaignAdmin::scope(self::nonce(self::INIT,$base),$cursor),'_wpnonce',false);
                echo '<button class="button button-primary">' . esc_html__('Set up and review rehearsal', 'yt-news') . '</button></form>';
            } else {
                echo '<p>' . esc_html__('Ask an administrator to finish setting up rehearsals.', 'yt-news') . '</p>';
            }
        } else {
            $this->review($campaign, $selection, $base, $cursor);
        }
        echo '</section>';
    }

    private function review(array $campaign, array $s, array $base, array $cursor): void
    {
        $zone=wp_timezone_string();
        if(($_GET['approval_review']??null)!=='1'){
            self::timeForm($base+$cursor,$zone,'',[]);return;
        }
        $local=is_string($_GET['local']??null)?wp_unslash($_GET['local']):'invalid';
        $offset=is_string($_GET['offset']??'')?wp_unslash($_GET['offset']??''):'invalid';
        $choices=CampaignTime::options($local,$zone);
        $time=$local===''&&$offset===''?['local'=>'','zone'=>$zone,'offset'=>'','utc'=>'']
            :CampaignTime::resolve($local,$zone,$offset,gmdate('Y-m-d H:i:s'));
        if(!$time){
            if(count($choices)<2||$offset!==''){echo '<p>'.esc_html__('Choose a valid future time in the site time zone.','yt-news').'</p>';}
            self::timeForm($base+$cursor,$zone,strlen($local)<=16?$local:'',$choices);
        }elseif(!$this->approvals->current($campaign,$s)){
            echo '<p>'.esc_html__('The recipients or images changed or could not be verified. Review the mailing again.','yt-news').'</p>';
        }else{
            $fields=$base+['digest'=>$s['digest'],'request_id'=>wp_generate_uuid4()]+$time;
            $change=add_query_arg(['page'=>CampaignAdmin::SLUG]+$base+$cursor,admin_url('admin.php'));
            $zoneLabel = self::zoneLabel($zone);
            $when=$local===''?__('At approval','yt-news').' ('.$zoneLabel.')':self::when($time);
            echo '<p><strong>'.esc_html($when).'</strong> · <a href="'.esc_url($change).'">'.esc_html__('Change rehearsal time','yt-news').'</a></p><p>'.esc_html__('Reply address','yt-news').' · '
                .esc_html($campaign['artifact']->profile['reply']).'</p><p>'
                .esc_html__('Unique test recipients','yt-news').' ('.(int)$s['counts']['unique'].') · '
                .sprintf(esc_html__('Estimated batches of up to %1$d recipients — %2$d.', 'yt-news'), RehearsalLedger::BATCH,
                    (int)ceil($s['counts']['unique'] / RehearsalLedger::BATCH)).'</p>'
                .'<p>'.esc_html__('Approval saves your decision. You choose when to add the rehearsal to the queue.', 'yt-news').'</p>'
                .'<form id="yt-news-approve-rehearsal" method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
            self::hidden(['action'=>self::APPROVE]+$fields+$cursor);
            wp_nonce_field(CampaignAdmin::scope(self::nonce(self::APPROVE,$fields),$cursor),'_wpnonce',false);
            echo '<p><label><input type="checkbox" name="ack" required value="yes"> '
                .esc_html__('I checked the message, sender, warnings, recipients, mail method and time. I approve this rehearsal only.','yt-news')
                .'</label></p><button class="button button-primary">'.esc_html__('Approve rehearsal','yt-news').'</button></form>';
        }
    }
}
