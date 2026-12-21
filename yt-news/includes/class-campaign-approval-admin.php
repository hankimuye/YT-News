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
        NewsletterPreview::headers();
        $cursor=CampaignAdmin::cursor($_POST);
        if(($_SERVER['REQUEST_METHOD']??'')!=='POST'||!CampaignApprovals::allowed()||self::post('action')!==$action
            ||$cursor===false||!wp_verify_nonce(self::post('_wpnonce'),CampaignAdmin::scope(self::nonce($action,$fields),$cursor))){
            self::fail(__('Permission denied.','yt-news'),403);
        }
        return $cursor;
    }
    private static function redirect(array $fields,array $cursor): never
    {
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
        self::redirect($fields,$cursor);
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
        if(!$this->approvals->approve($fields,$ack)){
            self::fail(__('Approval could not be confirmed. Reopen the mailing to check its status, recipients, images and time before trying again.','yt-news'),409);
        }
        self::redirect($fields,$cursor);
    }
    private static function when(array $time): string
    {
        return str_replace('T',' ',$time['local']).' '.$time['zone'].' (UTC'.$time['offset'].') · '.$time['utc'].' UTC';
    }
    public function status(string $id,array $cursor=[]): bool
    {
        if(get_option(CampaignApprovalStorage::STATE,false)===false){return false;}
        $saved=$this->approvals->history($id);
        if($saved===null){return false;}
        if($saved===false){
            echo '<p class="notice notice-warning inline">'.esc_html__('The rehearsal record is unavailable or its audience was retired. No work is scheduled.','yt-news').'</p>';
            return false;
        }
        $url=add_query_arg(['page'=>CampaignAdmin::SLUG,'campaign'=>$id,'snapshot'=>$saved['intent']['snapshot']]+$cursor,admin_url('admin.php'));
        echo '<section class="notice notice-info inline"><h2>'.esc_html__('Rehearsal approved','yt-news').'</h2><p>'
            .esc_html__('Recorded rehearsal time','yt-news').' · '.esc_html(self::when($saved['timing'])).'</p><p>'
            .'<a href="'.esc_url($url).'">'.esc_html__('Reviewed audience','yt-news').'</a> · '
            .esc_html__('Unique test recipients','yt-news').' ('.(int)$saved['unique'].')</p><p>'
            .esc_html__('You approved a rehearsal only. To change it, select recipients again from the newsletter preview.','yt-news').'</p>';
        if($saved['timing']['zone']!==wp_timezone_string()){
            echo '<p><strong>'.esc_html__('The site time zone has changed. The recorded UTC time stays the same.','yt-news').'</strong></p>';
        }
        echo '</section>';
        return true;
    }
    private static function timeForm(array $base,string $zone,string $local,array $choices): void
    {
        echo '<form id="yt-news-approval-time" method="get" action="'.esc_url(admin_url('admin.php')).'">';
        self::hidden(['page'=>CampaignAdmin::SLUG]+$base+['approval_review'=>'1']);
        echo '<p><label>'.esc_html__('Local rehearsal time','yt-news').' ('.esc_html($zone).') '
            .'<input type="datetime-local" name="local" step="60" value="'.esc_attr($local).'"></label></p>';
        if(count($choices)>1){
            echo '<p><label>'.esc_html__('This local time occurs twice. Choose the intended UTC offset.','yt-news').' '
                .'<select name="offset"><option value="">'.esc_html__('Choose an offset','yt-news').'</option>';
            foreach($choices as $v){echo '<option value="'.esc_attr($v['offset']).'">'.esc_html('UTC'.$v['offset'].' · '.$v['utc'].' UTC').'</option>';}
            echo '</select></label></p>';
        }
        echo '<p>'.esc_html__('Leave the time empty to use the moment of approval. No delivery will be scheduled.','yt-news').'</p>'
            .'<button class="button">'.esc_html__('Review rehearsal','yt-news').'</button></form>';
    }
    public function screen(array $campaign,string $id,array $cursor=[]): void
    {
        if(!CampaignApprovals::allowed()||!Campaigns::validId($id)){return;}
        $base=['campaign'=>$campaign['id'],'snapshot'=>$id];
        $s=$this->approvals->candidate($campaign['id'],$id);
        if(!$s){return;}
        if(!$s['counts']['unique']){
            echo '<p>'.esc_html__('No test recipients qualify. Save a new audience after confirming consent.','yt-news').'</p>';return;
        }
        if(!$this->approvals->ready()){
            if(Access::can(Access::SETUP)&&get_option(CampaignApprovalStorage::STATE,false)===false){
                echo '<form id="yt-news-init-approval" method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
                self::hidden(['action'=>self::INIT]+$base+$cursor);
                wp_nonce_field(CampaignAdmin::scope(self::nonce(self::INIT,$base),$cursor),'_wpnonce',false);
                echo '<button class="button">'.esc_html__('Initialize rehearsal approval storage','yt-news').'</button></form>';
            }else{echo '<p>'.esc_html__('Rehearsal approval storage is unavailable.','yt-news').'</p>';}
            return;
        }
        if($this->approvals->history($campaign['id'])!==null){return;}
        echo '<section style="max-width:980px;background:#fff;padding:20px;border:1px solid #dcdcde"><h2>'
            .esc_html__('Rehearsal approval','yt-news').'</h2>';
        $zone=wp_timezone_string();
        if(($_GET['approval_review']??null)!=='1'){
            self::timeForm($base+$cursor,$zone,'',[]);echo '</section>';return;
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
            $when=$local===''?__('At approval','yt-news').' ('.$zone.')':self::when($time);
            echo '<p><strong>'.esc_html($when).'</strong> · <a href="'.esc_url($change).'">'.esc_html__('Change rehearsal time','yt-news').'</a></p><p>'.esc_html__('Reply address','yt-news').' · '
                .esc_html($campaign['artifact']->profile['reply']).'</p><p>'
                .sprintf(esc_html__('Estimated one-minute batches at 20 recipients per minute (1,000 per hour maximum) — %d.','yt-news'),(int)ceil($s['counts']['unique']/20)).'</p>'
                .'<form id="yt-news-approve-rehearsal" method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
            self::hidden(['action'=>self::APPROVE]+$fields+$cursor);
            wp_nonce_field(CampaignAdmin::scope(self::nonce(self::APPROVE,$fields),$cursor),'_wpnonce',false);
            echo '<p><label><input type="checkbox" name="ack" required value="yes"> '
                .esc_html__('I reviewed the message, sender, warnings, audience, intended route and time. I approve this rehearsal only. No email will be sent.','yt-news')
                .'</label></p><button class="button button-primary">'.esc_html__('Approve rehearsal','yt-news').'</button></form>';
        }
        echo '</section>';
    }
}
