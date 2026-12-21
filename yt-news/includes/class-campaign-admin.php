<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/** Ordinary private WordPress admin; preparation, one-time tests and private rehearsals. */
final class CampaignAdmin
{
    const SLUG='yt-news-campaigns';
    const INITIALIZE='yt_news_initialize_campaigns';
    const PREPARE='yt_news_prepare_campaign';
    private CampaignAudienceAdmin $audience;
    private CampaignApprovalAdmin $approval;
    private RehearsalAdmin $queue;
    public function __construct(private Campaigns $campaigns,?CampaignAudience $audience=null){
        global $wpdb;
        $audience??=new CampaignAudience($wpdb,new Foundation($wpdb),$campaigns);
        $this->audience=new CampaignAudienceAdmin($audience);
        $approvals=new CampaignApprovals($wpdb,$campaigns,$audience);
        $this->approval=new CampaignApprovalAdmin($approvals);
        $this->queue=new RehearsalAdmin(new RehearsalQueue($wpdb,$campaigns,$audience,$approvals));
    }
    public function register(): void
    {
        add_action('admin_menu',[$this,'menu'],13);
        add_action('admin_post_'.self::INITIALIZE,[$this,'initialize']);
        add_action('admin_post_'.self::PREPARE,[$this,'prepare']);
        add_action('admin_post_'.DeliveryTest::CAMPAIGN,[$this,'downloadTest']);
        $this->audience->register();
        $this->approval->register();
        $this->queue->register();
    }
    public function menu(): void
    {
        $title=__('Campaigns','yt-news');
        $hook=add_submenu_page('yt-news',$title,$title,Access::PREPARE,self::SLUG,[$this,'screen'],2);
        if($hook){add_action('load-'.$hook,[NewsletterPreview::class,'headers']);}
    }
    private static function url(array $query=[]): string
    {
        return add_query_arg(['page'=>self::SLUG]+$query,admin_url('admin.php'));
    }
    public static function reviewUrl(string $id, array $cursor = []): string
    {
        return self::url(['campaign'=>$id] + $cursor);
    }

    public static function cursor(array $input): array|false
    {
        $cursor=array_intersect_key($input,['older'=>true,'newer'=>true]);
        if(!$cursor){return [];}
        $id=reset($cursor);
        return count($cursor)===1&&is_string($id)&&Campaigns::validId($id)?$cursor:false;
    }
    /** Bind the optional list position without changing existing unpaged actions. */
    public static function scope(string $nonce,array $cursor): string
    {
        return $cursor ? $nonce.'|'.http_build_query($cursor) : $nonce;
    }
    private static function deny(): never
    {
        NewsletterPreview::headers();
        wp_die(esc_html__('Permission denied.','yt-news'),'', ['response'=>403]);exit;
    }
    private static function field(string $name): string
    {
        return is_string($_POST[$name]??null)?wp_unslash($_POST[$name]):'';
    }
    private static function positive(string $v): int
    {
        return (string)(int)$v===$v&&(int)$v>0?(int)$v:0;
    }
    private static function literal(string $v): string
    {
        return htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE|ENT_HTML5,'UTF-8',true);
    }
    private static function post(string $action, string $nonce): void
    {
        NewsletterPreview::headers();
        if(($_SERVER['REQUEST_METHOD']??'')!=='POST'||!is_ssl()||!Access::can(Access::PREPARE)
            ||self::field('action')!==$action||!wp_verify_nonce(self::field('_wpnonce'),$nonce)){self::deny();}
    }
    private static function redirect(array $query): never
    {
        if(!wp_safe_redirect(self::url($query),303)){self::deny();}
        exit;
    }
    private static function fail(\WP_Error $e): never
    {
        $status=in_array($e->get_error_code(),['campaign_stale','campaign_conflict'],true)?409:422;
        wp_die(esc_html($e->get_error_message()),'', ['response'=>$status,'back_link'=>true]);exit;
    }
    public function initialize(): never
    {
        self::post(self::INITIALIZE,self::INITIALIZE);
        if(!Access::can(Access::SETUP)){self::deny();}
        $r=$this->campaigns->initialize();
        if(is_wp_error($r)){self::fail($r);}
        self::redirect([]);
    }
    private static function nonce(string $id,int $draft,int $revision,string $digest): string
    {
        return implode('|',[self::PREPARE,$id,$draft,$revision,$digest]);
    }
    public function prepare(): never
    {
        $id=self::field('request_id');$draft=self::positive(self::field('draft'));
        $revision=self::positive(self::field('revision'));$digest=self::field('digest');
        if(!Campaigns::validId($id)||$draft<1||$revision<1||!preg_match('/\A[a-f0-9]{64}\z/',$digest)){self::deny();}
        self::post(self::PREPARE,self::nonce($id,$draft,$revision,$digest));
        $r=$this->campaigns->prepare($id,$draft,$revision,$digest,self::field('route'));
        if(is_wp_error($r)){self::fail($r);}
        self::redirect(['campaign'=>$id]);
    }
    private static function route(string $route): string
    {
        return match($route){'wordpress'=>__('WordPress mail','yt-news'),'smtp'=>__('Dedicated SMTP','yt-news'),default=>__('Unavailable','yt-news')};
    }
    public function downloadTest(): never
    {
        NewsletterPreview::headers();
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !Access::can(Access::TEST)
            || !Campaigns::canPrepare()) { self::deny(); }
        $campaign = $this->campaigns->find(self::field('campaign'));
        if (!$campaign || !($settings = DeliverySettings::forCampaign($campaign))) { self::deny(); }
        $result = DeliveryTest::capture($settings, $campaign['artifact']);
        if (is_int($result)) { TestCapture::stop($result, true); }
        TestCapture::attachment($result, $campaign['artifact']->draft, $campaign['artifact']->revision);
    }
    public function screen(): void
    {
        if(($_SERVER['REQUEST_METHOD']??'')!=='GET'||!Access::can(Access::PREPARE)||!is_ssl()||is_multisite()){self::deny();}
        echo '<div class="wrap"><h1>'.esc_html__('Campaigns','yt-news').'</h1>';
        RecordNameAdmin::notice('campaign');
        echo '<p>'.esc_html__('Campaigns are private. Rehearsals never email subscribers.','yt-news').'</p>';
        if(!$this->campaigns->readiness()){
            echo '<div class="notice notice-warning inline"><p>'.esc_html__('Campaign storage is not ready. Existing newsletter and audience records are unchanged.','yt-news').'</p></div>';
            if(Access::can(Access::SETUP)&&Campaigns::canPrepare()&&get_option(Campaigns::STATE,false)===false){
                echo '<form id="yt-news-initialize-campaigns" method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="'.self::INITIALIZE.'">';
                wp_nonce_field(self::INITIALIZE,'_wpnonce',false);
                echo '<button class="button button-primary">'.esc_html__('Initialize campaign storage','yt-news').'</button></form>';
            }
            echo '</div>';return;
        }
        $cursor=self::cursor($_GET);
        if($cursor===false){self::back();echo '</div>';return;}
        if(isset($_GET['campaign'])){
            $id=is_string($_GET['campaign'])?$_GET['campaign']:'';
            self::back($cursor,$id);
            $r=$this->campaigns->find($id);
            if(!$r){echo '<p>'.esc_html__('Campaign draft unavailable.','yt-news').'</p></div>';return;}
            $name=RecordNames::read('campaign',$id,$r['subject']);
            echo '<h2 style="overflow-wrap:anywhere"><bdi>'.self::literal($name['name']).'</bdi></h2>'
                .'<p>'.esc_html__('Prepared campaign draft','yt-news').' <bdi dir="ltr">#'.esc_html(substr($id,0,8)).'</bdi></p>';
            RecordNameAdmin::form('campaign',$id,$name['name'],$name['version'],true,$cursor);
            echo '<p>'.esc_html__('Stored content is independent of later newsletter edits. Audience candidates are reviewed separately.','yt-news').'</p>';
            echo '<p>'.esc_html__('Intended delivery route','yt-news').' — <strong>'.esc_html(self::route($r['route_intent'])).'</strong></p>';
            DeliverySettings::campaignTrial($r, $cursor);
            DeliveryTest::campaignForm($r);
            self::artifact($r['artifact'],false);
            $approved=$this->approval->status($id,$cursor);
            $this->queue->screen($id,$approved);
            $this->audience->screen($id,$cursor);
            if(is_string($_GET['snapshot']??null)){$this->approval->screen($r,$_GET['snapshot'],$cursor);}
            echo '</div>';return;
        }
        if(isset($_GET['draft'])){
            self::back();
            $id=is_string($_GET['draft'])?self::positive($_GET['draft']):0;
            $r=$this->campaigns->review($id);
            if(is_wp_error($r)){echo '<p>'.esc_html($r->get_error_message()).'</p></div>';return;}
            $a=$r['artifact'];
            echo '<h2 style="overflow-wrap:anywhere"><bdi>'.self::literal($r['title']).'</bdi> <small dir="ltr">#'.(int)$id.'</small></h2>';
            self::artifact($a,true);
            $request=wp_generate_uuid4();
            echo '<form id="yt-news-prepare-campaign" method="post" action="'.esc_url(admin_url('admin-post.php')).'">'
                .'<input type="hidden" name="action" value="'.self::PREPARE.'"><input type="hidden" name="request_id" value="'.esc_attr($request).'">'
                .'<input type="hidden" name="draft" value="'.$a->draft.'"><input type="hidden" name="revision" value="'.$a->revision.'">'
                .'<input type="hidden" name="digest" value="'.esc_attr($a->digest).'">';
            wp_nonce_field(self::nonce($request,$a->draft,$a->revision,$a->digest),'_wpnonce',false);
            echo '<p><label for="yt-campaign-route">'.esc_html__('Intended delivery route','yt-news').'</label> <select name="route" id="yt-campaign-route" required>'
                .'<option value="">'.esc_html__('Choose a route','yt-news').'</option>';
            $default = DeliverySettings::campaignDefault();
            foreach(['wordpress','smtp'] as $route){
                echo '<option value="'.$route.'"'.selected($default,$route,false).'>'.esc_html(self::route($route)).'</option>';
            }
            echo '</select></p><p>'.esc_html__('This campaign keeps the selected mail method for test emails. Creating the campaign sends nothing.','yt-news').'</p>'
                .'<button class="button button-primary">'.esc_html__('Create private campaign draft','yt-news').'</button></form></div>';
            return;
        }
        echo '<h2>'.esc_html__('Prepare a campaign','yt-news').'</h2>';
        $drafts=NewsletterDrafts::campaignRecent();
        if($drafts){
            echo '<form method="get" action="'.esc_url(admin_url('admin.php')).'"><input type="hidden" name="page" value="'.self::SLUG.'">'
                .'<label for="yt-campaign-source">'.esc_html__('Saved newsletter','yt-news').'</label> <select id="yt-campaign-source" name="draft" style="max-width:min(100%,400px)">';
            foreach($drafts as $d){
                echo '<option value="'.(int)$d['id'].'">#'.(int)$d['id'].' — '.self::literal($d['title']).' — '.sprintf(esc_html__('Revision %d','yt-news'),$d['revision']).'</option>';
            }
            echo '</select> <button class="button button-primary">'.esc_html__('Review newsletter','yt-news').'</button></form>';
        }else{echo '<p>'.esc_html__('No saved newsletters are available.','yt-news').'</p>';}
        echo '<h2>'.esc_html__('Private campaign drafts','yt-news').'</h2>';
        $page=$this->campaigns->page($cursor);
        if(!$page){self::back();echo '</div>';return;}
        $rows=$page['rows'];
        if(!$rows){echo '<p>'.esc_html__('Your prepared campaigns will appear here.','yt-news').'</p></div>';return;}
        $this->queue->interruptionNotice();
        $summaries=$this->queue->summaries(array_column($rows,'id'));
        $revision=__('Revision','yt-news');
        $route=__('Intended delivery route','yt-news');
        $saved=__('Saved (UTC)','yt-news');
        NewsletterAdmin::tableHeader([__('Campaign name','yt-news'),$revision,$route,$saved,__('Action','yt-news')]);
        foreach($rows as $r){
            if($r['state']!=='draft'||!Campaigns::validId($r['id'])){continue;}
            $id=$r['id'];
            $name=RecordNames::read('campaign',$id,$r['subject']);
            echo '<tr role="row" id="yt-news-campaign-'.esc_attr($id).'"><th scope="row" role="rowheader"><strong><bdi>'
                .self::literal($name['name']).'</bdi></strong><br><small dir="ltr">#'.esc_html(substr($id,0,8)).'</small>';
            RecordNameAdmin::form('campaign',$id,$name['name'],$name['version'],false,$cursor);
            echo '<div class="description">'.esc_html__('Subject','yt-news').' — <bdi>'.self::literal($r['subject']).'</bdi></div></th>';
            NewsletterAdmin::tableField($revision,(string)(int)$r['draft_revision']);
            NewsletterAdmin::tableField($route,self::route($r['route_intent']));
            NewsletterAdmin::tableField($saved,$r['created_at']);
            echo '<td role="cell"><a class="button" href="'.esc_url(self::url(['campaign'=>$id]+$cursor)).'">'
                .esc_html__('Review campaign draft','yt-news').'</a>';
            if(array_key_exists($id,$summaries)){RehearsalAdmin::summary($id,$summaries[$id]);}
            echo '</td></tr>';
        }
        echo '</tbody></table>';
        if($page['newer']||$page['older']){
            echo '<nav style="display:flex;gap:12px;flex-wrap:wrap;margin-top:12px" aria-label="'.esc_attr__('Private campaign drafts','yt-news').'">';
            if($page['newer']){
                echo '<a class="button" href="'.esc_url(self::url(['newer'=>$rows[0]['id']])).'">'.esc_html__('Newer campaigns','yt-news').'</a>';
            }
            if($page['older']){
                echo '<a class="button" href="'.esc_url(self::url(['older'=>$rows[array_key_last($rows)]['id']])).'">'.esc_html__('Older campaigns','yt-news').'</a>';
            }
            echo '</nav>';
        }
        echo '</div>';
    }
    private static function back(array $cursor=[],string $id=''): void
    {
        $target=Campaigns::validId($id)?'#yt-news-campaign-'.$id:'';
        echo '<p><a href="'.esc_url(self::url($cursor).$target).'">'.esc_html__('Back to campaigns','yt-news').'</a></p>';
    }
    /** Both reviews use the exact artifact; frozen review intentionally does not load mutable images. */
    private static function artifact(EmailArtifact $a,bool $liveImages): void
    {
        echo '<section style="max-width:980px;background:white;padding:20px;margin-bottom:16px;border:1px solid #dcdcde">'
            .'<h3 style="overflow-wrap:anywhere">'.esc_html__('Subject','yt-news').' — <bdi>'.self::literal($a->profile['subject']).'</bdi></h3><p>'.esc_html__('From','yt-news').' '
            .self::literal($a->profile['sender']).' &lt;'.self::literal($a->profile['from']).'&gt; — '
            .sprintf(esc_html__('Revision %d','yt-news'),$a->revision).'</p>';
        foreach($a->warnings as $warning){echo '<p class="notice notice-warning inline">'.self::literal($warning).'</p>';}
        if(!$liveImages&&$a->images){echo '<p>'.esc_html__('Images are not loaded in this frozen review because public image files may change. The original image references and fingerprints are retained.','yt-news').'</p>';}
        echo '<iframe sandbox="" referrerpolicy="no-referrer" title="'.esc_attr__('HTML email preview','yt-news')
            .'" width="100%" height="480" style="border:1px solid #dcdcde" srcdoc="'.self::literal(NewsletterPreview::sandbox($a,$liveImages)).'"></iframe>'
            .'<details><summary>'.esc_html__('Plain text','yt-news').'</summary><pre id="yt-news-plain" style="white-space:pre-wrap;overflow-wrap:anywhere" dir="'.esc_attr($a->profile['dir']).'">'
            .self::literal($a->text).'</pre></details><p><small>'.esc_html__('Artifact digest','yt-news').': <code>'.esc_html($a->digest).'</code></small></p></section>';
    }
}
