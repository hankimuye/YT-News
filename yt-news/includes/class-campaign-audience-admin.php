<?php
declare(strict_types=1);
namespace YTNews;
if (!defined('ABSPATH')) { exit; }

/** Aggregate-only audience preparation UI. No approval or delivery controls. */
final class CampaignAudienceAdmin
{
    const INITIALIZE='yt_news_initialize_audience_snapshots';
    const CAPTURE='yt_news_capture_audience_snapshot';
    public function __construct(private CampaignAudience $audience){}
    public function register(): void {
        add_action('admin_post_'.self::INITIALIZE,[$this,'initialize']);
        add_action('admin_post_'.self::CAPTURE,[$this,'capture']);
    }
    private static function field(string $name): string {return is_string($_POST[$name]??null)?wp_unslash($_POST[$name]):'';}
    private static function nonce(string $campaign,string $id,string $selection,string $digest): string {
        return implode('|',[self::CAPTURE,$campaign,$id,$selection,$digest]);
    }
    private static function url(string $campaign,array $extra=[]): string {
        return add_query_arg(['page'=>CampaignAdmin::SLUG,'campaign'=>$campaign]+$extra,admin_url('admin.php'));
    }
    private static function deny(): never {
        NewsletterPreview::headers();wp_die(esc_html__('Permission denied.','yt-news'),'', ['response'=>403]);exit;
    }
    private static function post(string $action,string $nonce): array {
        NewsletterPreview::headers();
        $cursor=CampaignAdmin::cursor($_POST);
        if(($_SERVER['REQUEST_METHOD']??'')!=='POST'||!Campaigns::canPrepare()||self::field('action')!==$action
            ||$cursor===false||!wp_verify_nonce(self::field('_wpnonce'),CampaignAdmin::scope($nonce,$cursor))){self::deny();}
        return $cursor;
    }
    private static function hidden(array $fields): void {
        foreach($fields as $name=>$value){
            echo '<input type="hidden" name="'.esc_attr($name).'" value="'.esc_attr($value).'">';
        }
    }
    private static function failure(\WP_Error $e): never {
        wp_die(esc_html($e->get_error_message()),'', ['response'=>in_array($e->get_error_code(),['audience_stale','audience_conflict'],true)?409:422,'back_link'=>true]);exit;
    }
    private static function redirect(string $campaign,array $extra=[]): never {
        if(!wp_safe_redirect(self::url($campaign,$extra),303)){self::deny();}exit;
    }
    private static function selection(mixed $v): ?array {
        if(!is_array($v)||!array_is_list($v)||count($v)>CampaignAudiencePlan::MAX_LISTS){return null;}
        $out=[];foreach($v as $id){if(!is_string($id)||(string)(int)$id!==$id||(int)$id<1){return null;}$out[]=(int)$id;}
        return CampaignAudiencePlan::ids($out);
    }
    public function initialize(): never {
        $campaign=self::field('campaign');
        if(!Campaigns::validId($campaign)){self::deny();}
        $cursor=self::post(self::INITIALIZE,self::INITIALIZE.'|'.$campaign);
        if(!Access::can(Access::SETUP)){self::deny();}
        $r=$this->audience->initialize();if(is_wp_error($r)){self::failure($r);}self::redirect($campaign,$cursor);
    }
    public function capture(): never {
        $campaign=self::field('campaign');$id=self::field('request_id');$selection=self::field('selection');$digest=self::field('digest');
        if(!Campaigns::validId($campaign)||!Campaigns::validId($id)||!CampaignAudiencePlan::hex($digest)||strlen($selection)>200){self::deny();}
        $ids=self::selection(explode(',',$selection));
        if(!$ids||implode(',',$ids)!==$selection){self::deny();}
        $cursor=self::post(self::CAPTURE,self::nonce($campaign,$id,$selection,$digest));
        $r=$this->audience->capture($campaign,$ids,$id,$digest);if(is_wp_error($r)){self::failure($r);}
        self::redirect($campaign,['snapshot'=>$id]+$cursor);
    }
    public function screen(string $campaign,array $cursor=[]): void {
        if(!Campaigns::canPrepare()||!Campaigns::validId($campaign)){return;}
        echo '<section style="max-width:980px;background:white;padding:20px;margin-bottom:16px;border:1px solid #dcdcde"><h2>'.esc_html__('Audience rehearsal','yt-news').'</h2><p>'
            .esc_html__('Only .invalid test addresses with confirmed local consent or reviewed legacy evidence can qualify. Saving an audience never approves or sends a campaign.','yt-news').'</p>';
        if(!$this->audience->readiness()){
            if(!$this->audience->consentReady()){
                echo '<p>'.esc_html__('Initialize subscriber, purpose and local consent storage before preparing an audience.','yt-news').'</p>';
            }else{
                echo '<p>'.esc_html__('Audience snapshot storage is not ready.','yt-news').'</p>';
                if(Access::can(Access::SETUP)&&get_option(CampaignAudience::STATE,false)===false){
                    echo '<form id="yt-news-init-audience" method="post" action="'.esc_url(admin_url('admin-post.php')).'">'
                        .'<input type="hidden" name="action" value="'.self::INITIALIZE.'"><input type="hidden" name="campaign" value="'.esc_attr($campaign).'">';
                    self::hidden($cursor);
                    wp_nonce_field(CampaignAdmin::scope(self::INITIALIZE.'|'.$campaign,$cursor),'_wpnonce',false);
                    echo '<button class="button">'.esc_html__('Initialize audience snapshot storage','yt-news').'</button></form>';
                }
            }
            echo '</section>';return;
        }
        if(isset($_GET['snapshot'])){
            $id=is_string($_GET['snapshot'])?$_GET['snapshot']:'';
            $r=$this->audience->find($campaign,$id);
            if(!$r){echo '<p>'.esc_html__('Saved audience unavailable.','yt-news').'</p>';}
            else{echo '<h3>'.esc_html__('Saved audience candidate','yt-news').'</h3>';self::summary($r);
                echo '<p>'.esc_html__('Historical counts shown here do not establish current eligibility. Consent must be rechecked before any future approval.','yt-news').'</p>';}
            echo '<p><a href="'.esc_url(self::url($campaign,$cursor)).'">'.esc_html__('Choose lists again','yt-news').'</a></p></section>';return;
        }
        if(isset($_GET['audience_review'])&&$_GET['audience_review']==='1'){
            $ids=self::selection($_GET['lists']??null);
            $r=$ids?$this->audience->review($campaign,$ids):null;
            if(!$r||is_wp_error($r)){
                echo '<p>'.esc_html($r?$r->get_error_message():__('Choose up to 10 lists with no more than 1,000 unique eligible recipients.','yt-news')).'</p>';
            }else{
                echo '<h3>'.esc_html__('Review audience candidate','yt-news').'</h3>';self::summary($r);
                if($r['counts']['unique']===0){echo '<p class="notice notice-warning inline">'.esc_html__('No test recipients qualify. This candidate cannot be approved for delivery.','yt-news').'</p>';}
                $request=wp_generate_uuid4();$selected=implode(',',$ids);
                echo '<form id="yt-news-capture-audience" method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
                self::hidden(['action'=>self::CAPTURE,'campaign'=>$campaign,'request_id'=>$request,'selection'=>$selected,'digest'=>$r['digest']]+$cursor);
                wp_nonce_field(CampaignAdmin::scope(self::nonce($campaign,$request,$selected,$r['digest']),$cursor),'_wpnonce',false);
                echo '<button class="button button-primary">'.esc_html__('Save audience candidate','yt-news').'</button></form>';
            }
            echo '<p><a href="'.esc_url(self::url($campaign,$cursor)).'">'.esc_html__('Choose lists again','yt-news').'</a></p></section>';return;
        }
        $choices=$this->audience->choices();
        if($choices){
            echo '<form id="yt-news-review-audience" method="get" action="'.esc_url(admin_url('admin.php')).'">';
            self::hidden(['page'=>CampaignAdmin::SLUG,'campaign'=>$campaign,'audience_review'=>'1']+$cursor);
            echo '<fieldset><legend>'
                .esc_html__('Choose up to 10 active lists. Each eligible subscriber counts once toward the limit of 1,000 recipients.','yt-news').'</legend>';
            foreach($choices as $l){
                echo '<p><label><input type="checkbox" name="lists[]" value="'.(int)$l['id'].'"> '.esc_html($l['title']).' — '
                    .sprintf(esc_html__('Purpose version %d','yt-news'),(int)$l['purpose_version']).'</label></p>';
            }
            echo '</fieldset><button class="button">'.esc_html__('Review selected audience','yt-news').'</button></form>';
        }else{echo '<p>'.esc_html__('No active lists with published consent notices are available.','yt-news').'</p>';}
        $recent=$this->audience->recent($campaign);
        if($recent){
            echo '<h3>'.esc_html__('Saved audience candidates','yt-news').'</h3><ul>';
            foreach($recent as $r){echo '<li><a href="'.esc_url(self::url($campaign,['snapshot'=>$r['id']]+$cursor)).'">'.esc_html($r['date']).' — '
                .esc_html__('Unique test recipients','yt-news').' ('.(int)$r['counts']['unique'].')'.'</a></li>';}echo '</ul>';
        }
        echo '</section>';
    }
    private static function summary(array $r): void {
        echo '<ul>';foreach($r['lists'] as $l){echo '<li>'.esc_html($l['title']).' — '.sprintf(esc_html__('Purpose version %d','yt-news'),$l['version']).'</li>';}echo '</ul><dl>';
        $labels=['selected'=>__('Selected memberships','yt-news'),'eligible_scopes'=>__('Eligible test memberships','yt-news'),
            'unique'=>__('Unique test recipients','yt-news'),'duplicates'=>__('Duplicate eligible memberships removed','yt-news'),'excluded'=>__('Excluded or unresolved memberships','yt-news')];
        foreach($labels as $k=>$label){echo '<dt>'.esc_html($label).'</dt><dd>'.(int)$r['counts'][$k].'</dd>';}echo '</dl><p><small>'
            .esc_html__('Audience digest','yt-news').': <code>'.esc_html($r['digest']).'</code></small></p>';
    }
}
