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
    private const SELECT='yt_news_select_recipients';
    private const REVIEW_LISTS='yt_news_review_lists';
    private CampaignAudience $selections;
    private CampaignAudienceAdmin $audience;
    private CampaignApprovalAdmin $approval;
    private NewsletterApprovalAdmin $newsletter;
    private NewsletterDispatchAdmin $dispatch;
    private RehearsalAdmin $queue;
    public function __construct(private Campaigns $campaigns,?CampaignAudience $audience=null){
        global $wpdb;
        $audience??=new CampaignAudience($wpdb,new Foundation($wpdb),$campaigns);
        $this->selections = $audience;
        $this->audience=new CampaignAudienceAdmin($audience);
        $approvals=new CampaignApprovals($wpdb,$campaigns,$audience);
        $this->approval=new CampaignApprovalAdmin($approvals);
        $service=new NewsletterApprovals($wpdb,$campaigns,$audience);
        $this->newsletter=new NewsletterApprovalAdmin($service);
        $this->dispatch=new NewsletterDispatchAdmin($service);
        $this->queue=new RehearsalAdmin(new RehearsalQueue($wpdb,$campaigns,$audience,$approvals));
    }
    public function register(): void
    {
        add_action('admin_menu',[$this,'menu'],13);
        add_action('admin_post_'.self::INITIALIZE,[$this,'initialize']);
        add_action('admin_post_'.self::PREPARE,[$this,'prepare']);
        add_action('admin_post_'.self::SELECT,[$this,'selectRecipients']);
        add_action('admin_post_'.self::REVIEW_LISTS,[$this,'reviewLists']);
        add_action('admin_post_'.DeliveryTest::CAMPAIGN,[$this,'downloadTest']);
        $this->audience->register();
        $this->approval->register();
        $this->newsletter->register();
        $this->dispatch->register();
        $this->queue->register();
    }
    public function menu(): void
    {
        $title=self::historyLabel();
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

    public static function historyLabel(): string
    {
        return InterfaceMode::advanced() ? __('Campaigns','yt-news') : __('Saved mailings','yt-news');
    }

    /** A link to the existing read-only review. Only the signed form creates a copy. */
    public static function draftLink(int $id): void
    {
        echo '<a class="button" data-new-campaign href="'.esc_url(self::url(['draft'=>$id])).'">'
            .esc_html__('Create campaign','yt-news').'</a>';
    }

    public static function cursor(array $input): array|false
    {
        $cursor=array_intersect_key($input,['older'=>true,'newer'=>true]);
        if ($cursor) {
            $id=reset($cursor);
            if (count($cursor)!==1 || !is_string($id) || !Campaigns::validId($id)) { return false; }
        }
        // Saved-copy tests sign their return location on review, download and confirmation.
        // Preserve the selection across a test without passing any subscriber details.
        if (isset($input['campaign_digest'], $input['subscriber_selection']) && !isset($input['page'])
            && ($input['action'] ?? WordPressTrial::ACTION) === WordPressTrial::ACTION) {
            $selection=$input['subscriber_selection'];
            if (!is_string($selection) || !Campaigns::validId($selection)) { return false; }
            $cursor['subscriber_selection']=$selection;
        }
        return $cursor;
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
        $draft=self::positive(self::field('draft'));
        self::post(self::INITIALIZE,self::INITIALIZE.($draft ? '|'.$draft : ''));
        if(!Access::can(Access::SETUP)){self::deny();}
        $r=$this->campaigns->initialize();
        if(is_wp_error($r)){self::fail($r);}
        self::redirect($draft ? ['draft'=>$draft] : []);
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

    /** A preview is read-only. Only the explicit next step saves the reviewed copy. */
    public static function nextStep(EmailArtifact $mail): void
    {
        global $wpdb;
        if (!Campaigns::canPrepare() || !NewsletterEditor::allowed()) { return; }
        $route = DeliverySettings::campaignDefault();
        $foundation = new Foundation($wpdb);
        $store = new Campaigns($wpdb, $foundation);
        $first = get_option(Campaigns::STATE, false) === false;
        $setup = $first || (Access::can(Access::SETUP) && get_option(CampaignAudience::STATE, false) === false
            && (new CampaignAudience($wpdb, $foundation, $store))->consentReady());
        if ($route === '' || !RestoreGuard::open($wpdb)
            || ($first ? !Access::can(Access::SETUP) : !$store->readiness())) {
            echo '<p class="notice notice-warning inline">' . esc_html__(
                'Recipient selection is unavailable. Ask an administrator to check setup, the mail method and any restore hold.', 'yt-news'
            ) . '</p>';
            return;
        }
        $fields = [
            'action'=>self::SELECT, 'request_id'=>wp_generate_uuid4(), 'draft'=>(string)$mail->draft,
            'revision'=>(string)$mail->revision, 'digest'=>$mail->digest, 'route'=>$route, 'setup'=>$setup ? '1' : '0',
        ];
        $easy = !InterfaceMode::advanced() && NewsletterSingle::allowed();
        if ($easy) {
            $choices=(new CampaignAudience($wpdb,$foundation,$store))->previewChoices();
            if ($choices) { self::listForm($fields,$choices); }
            else {
                echo '<p class="notice notice-warning inline">'.esc_html__('No lists are available yet. Create a mailing list with its consent notice or add a notice to an existing list.', 'yt-news')
                    .' <a href="'.esc_url(admin_url('admin.php?page=yt-news-lists')).'">'.esc_html__('Mailing lists','yt-news').'</a></p>';
            }
            echo '<details class="ytn-more-options"><summary>'.esc_html__('Other recipient options','yt-news').'</summary>';
        }
        echo '<form id="yt-news-select-recipients" class="ytn-next" method="post" action="'
            . esc_url(admin_url('admin-post.php')) . '">';
        foreach ($fields as $key=>$value) {
            echo '<input type="hidden" name="' . esc_attr($key) . '" value="' . esc_attr($value) . '">';
        }
        wp_nonce_field(self::selectionNonce($fields), '_wpnonce', false);
        echo '<div><strong>' . esc_html(self::route($route)) . '</strong><p id="ytn-copy-note">'
            . esc_html__('Continuing saves a private copy of this revision. No email will be sent.', 'yt-news')
            . '</p></div><button class="button button-primary" type="submit" aria-describedby="ytn-copy-note">'
            . ($setup ? esc_html__('Set up and select recipients', 'yt-news') : esc_html__('Select recipients', 'yt-news'))
            . '</button></form>';
        if ($easy) { echo '</details>'; }
        if (InterfaceMode::advanced()) {
            echo '<p>'.esc_html__('To choose a different delivery method for this copy, use Create campaign.', 'yt-news').' ';
            self::draftLink($mail->draft);
            echo '</p>';
        }
    }

    private static function listForm(array $fields,array $choices): void
    {
        $fields['action']=self::REVIEW_LISTS;
        $fields['selection_id']=wp_generate_uuid4();
        $fields['choices_digest']=hash('sha256',serialize($choices));
        echo '<form id="yt-news-review-lists" class="ytn-list-picker" method="post" action="'
            .esc_url(admin_url('admin-post.php')).'">';
        foreach ($fields as $name=>$value) {
            echo '<input type="hidden" name="'.esc_attr($name).'" value="'.esc_attr($value).'">';
        }
        wp_nonce_field(self::selectionNonce($fields),'_wpnonce',false);
        echo '<fieldset><legend>'.esc_html__('Recipients','yt-news').'</legend>'
            .'<p>'.esc_html__('Choose up to 10 mailing lists. Each person counts once, up to 1,000 recipients.', 'yt-news').'</p>'
            .'<div class="ytn-list-choices">';
        foreach ($choices as $list) {
            echo '<label><input type="checkbox" name="lists[]" value="'.(int)$list['id'].'"'
                .(count($choices)===1?' required':'').'><bdi>'.esc_html($list['title']).'</bdi></label>';
        }
        echo '</div></fieldset><div class="ytn-list-action"><button class="button button-primary" type="submit">'
            .esc_html__('Review and send','yt-news').'</button><span>'
            .esc_html__('You’ll see who qualifies before you confirm delivery.','yt-news').'</span></div></form>';
    }

    private static function selectionNonce(array $fields): string
    {
        $parts=[$fields['action'], $fields['request_id'], $fields['draft'], $fields['revision'],
            $fields['digest'], $fields['route'], $fields['setup']];
        if ($fields['action']===self::REVIEW_LISTS) {
            $parts[]=$fields['selection_id'];
            $parts[]=$fields['choices_digest'];
        }
        return implode('|',$parts);
    }

    public function selectRecipients(): never
    {
        $this->prepareSelection(false);
    }

    public function reviewLists(): never
    {
        $this->prepareSelection(true);
    }

    /** Both preview actions can freeze a copy. Neither can approve, queue or send one. */
    private function prepareSelection(bool $easy): never
    {
        global $wpdb;
        NewsletterPreview::headers();
        $keys = ['action','request_id','draft','revision','digest','route','setup','_wpnonce'];
        if ($easy) {
            if (InterfaceMode::advanced() || !NewsletterSingle::allowed() || !SubscriberReview::allowed()) { self::deny(); }
            array_push($keys,'selection_id','choices_digest');
        }
        if (array_diff(array_keys($_POST), $easy ? [...$keys,'lists'] : $keys) || array_diff($keys, array_keys($_POST))
            || !NewsletterEditor::allowed() || !Campaigns::canPrepare() || !RestoreGuard::open($wpdb)) { self::deny(); }
        $fields = [];
        foreach ($keys as $key) { $fields[$key] = self::field($key); }
        $draft = self::positive($fields['draft']);
        $revision = self::positive($fields['revision']);
        $id = $fields['request_id'];
        $setup = $fields['setup'] === '1';
        if (!$draft || !$revision || !Campaigns::validId($id) || !CampaignAudiencePlan::hex($fields['digest'])
            || !in_array($fields['setup'], ['0','1'], true) || ($setup && !Access::can(Access::SETUP))
            || !in_array($fields['route'], ['wordpress','smtp'], true)) { self::deny(); }
        self::post($easy ? self::REVIEW_LISTS : self::SELECT, self::selectionNonce($fields));
        if ($easy) {
            if (!Campaigns::validId($fields['selection_id']) || !CampaignAudiencePlan::hex($fields['choices_digest'])) { self::deny(); }
            $ids=CampaignAudienceAdmin::selection($_POST['lists']??null);
            if (!$ids) {
                wp_die(esc_html__('Choose between 1 and 10 mailing lists.','yt-news'),'', ['response'=>422,'back_link'=>true]);
            }
            $choices=$this->selections->previewChoices();
            if (!hash_equals($fields['choices_digest'],hash('sha256',serialize($choices)))
                || array_diff($ids,array_column($choices,'id'))) {
                wp_die(esc_html__('The mailing lists have changed. Reopen the preview and choose your lists again.','yt-news'),
                    '', ['response'=>409,'back_link'=>true]);
            }
        }
        if ($fields['route'] !== DeliverySettings::campaignDefault()) {
            wp_die(esc_html__('The mail method changed. Reopen the preview to check it before selecting recipients.', 'yt-news'),
                '', ['response'=>409,'back_link'=>true]);
        }
        if ($setup && (get_option(Campaigns::STATE, false) === false || get_option(CampaignAudience::STATE, false) === false)) {
            // Do not initialize storage for an obsolete preview.
            $source = NewsletterDrafts::campaignSource($draft);
            $mail = $source ? NewsletterPreview::current($source['record'])['artifact'] : null;
            if (!$mail || $mail->revision !== $revision || !hash_equals($fields['digest'], $mail->digest)) {
                wp_die(esc_html__('The newsletter or its images changed. Review the current revision again.', 'yt-news'),
                    '', ['response'=>409,'back_link'=>true]);
            }
            $check = Campaigns::checkDraftArticles($source['record']['layout']);
            if ($check !== true) { self::fail($check); }
            if (get_option(Campaigns::STATE, false) === false) {
                $result = $this->campaigns->initialize();
                if (is_wp_error($result)) { self::fail($result); }
            }
            if (get_option(CampaignAudience::STATE, false) === false && $this->selections->consentReady()) {
                $result = $this->selections->initialize();
                if (is_wp_error($result)) { self::fail($result); }
            }
        }
        $result = $this->campaigns->prepare($id, $draft, $revision, $fields['digest'], $fields['route']);
        if (is_wp_error($result)) { self::fail($result); }
        if ($easy) {
            $review=$this->selections->subscribers($id,$ids);
            if (is_wp_error($review)) { self::fail($review); }
            if (!$review['digest'] || !$review['counts']['unique'] || $review['over_limit']) {
                // Explain exclusions or the limit using the existing, private recipient view.
                self::redirect(['campaign'=>$id,'subscriber_review'=>'1','lists'=>$ids]);
            }
            $saved=$this->selections->saveSubscribers($id,$ids,$fields['selection_id'],$review['digest']);
            if (is_wp_error($saved)) { self::fail($saved); }
            self::redirect(['campaign'=>$id,'subscriber_selection'=>$saved['id'],'newsletter_review'=>'1']);
        }
        self::redirect(['campaign'=>$id]);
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
        $savedSubscribers = isset($_GET['subscriber_selection']);
        $final = isset($_GET['newsletter_review']);
        if ($final && (!$savedSubscribers || $_GET['newsletter_review']!=='1' || !NewsletterApprovals::allowed())) { self::deny(); }
        $subscribers = isset($_GET['subscriber_review']) || $savedSubscribers;
        $validSubscriberPage = $savedSubscribers
            ? is_string($_GET['subscriber_selection']) && Campaigns::validId($_GET['subscriber_selection'])
                && !array_intersect(['lists','subscriber_review','recipient_filter','recipient_page'],array_keys($_GET))
            : ($_GET['subscriber_review']??null)==='1';
        if ($subscribers && (!$validSubscriberPage || !isset($_GET['campaign'])
            || !SubscriberReview::allowed() || array_intersect(['snapshot','audience_review','approval_review','draft'],array_keys($_GET)))) {
            self::deny();
        }
        $advanced=InterfaceMode::advanced();
        $heading=match (true) {
            isset($_GET['campaign']) => $advanced ? __('Campaign','yt-news') : __('Newsletter','yt-news'),
            $advanced && isset($_GET['draft']) => __('New campaign','yt-news'),
            default => self::historyLabel(),
        };
        echo '<div class="wrap"><h1>' . esc_html($heading) . '</h1>';
        RecordNameAdmin::notice('campaign');
        if (!isset($_GET['campaign']) && !isset($_GET['draft']) && ($listCursor=self::cursor($_GET))!==false) {
            NewsletterApprovalAdmin::savedMailings($listCursor);
        }
        if (!isset($_GET['campaign']) && !isset($_GET['draft']) && ($advanced || Access::can(Access::NEWSLETTERS))) {
            echo '<p>' . ($advanced
                ? esc_html__('A campaign keeps a copy of your newsletter and its delivery method. Later edits to the draft leave this copy unchanged. Easy mode lists the same campaigns under Saved mailings.', 'yt-news')
                : esc_html__('Each mailing keeps the version you chose for your recipients. Later edits stay in Drafts.', 'yt-news'));
            if (Access::can(Access::NEWSLETTERS)) {
                echo ' <a href="' . esc_url(NewsletterAdmin::url()) . '">' . esc_html__('Go to drafts', 'yt-news') . '</a>';
            }
            echo '</p>';
        }
        if(!$this->campaigns->readiness()){
            echo '<div class="notice notice-warning inline"><p>'.($advanced
                ? esc_html__('Campaign storage is not ready. Existing newsletters and recipients are unchanged.','yt-news')
                : esc_html__('Storage for saved mailings is not ready. Existing newsletters and recipients are unchanged.','yt-news')).'</p></div>';
            if(Access::can(Access::SETUP)&&Campaigns::canPrepare()&&get_option(Campaigns::STATE,false)===false){
                $draft=$advanced && is_string($_GET['draft']??null) ? self::positive($_GET['draft']) : 0;
                echo '<form id="yt-news-initialize-campaigns" method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="'.self::INITIALIZE.'">';
                if ($draft) { echo '<input type="hidden" name="draft" value="'.$draft.'">'; }
                wp_nonce_field(self::INITIALIZE.($draft ? '|'.$draft : ''),'_wpnonce',false);
                echo '<button class="button button-primary">'.($advanced
                    ? esc_html__('Set up campaigns','yt-news') : esc_html__('Set up saved mailings','yt-news')).'</button></form>';
            }
            echo '</div>';return;
        }
        $cursor=self::cursor($_GET);
        if($cursor===false){self::back();echo '</div>';return;}
        if(isset($_GET['campaign'])){
            $id=is_string($_GET['campaign'])?$_GET['campaign']:'';
            $r=$this->campaigns->find($id);
            if(!$r){self::back($cursor);echo '<p>'.esc_html__('Mailing unavailable.','yt-news').'</p></div>';return;}
            global $wpdb;
            $decision = $this->approval->decision($id);
            $approved = is_array($decision);
            // Preserve controls for an existing rehearsal if the separate newsletter table needs repair.
            $closed = !$approved && !NewsletterApprovals::open($wpdb,$id);
            $snapshot = is_string($_GET['snapshot'] ?? null) ? $_GET['snapshot'] : '';
            $selection = Campaigns::validId($snapshot) ? $this->selections->find($id, $snapshot) : null;
            $rehearse = $approved || ($selection && $selection['counts']['unique'] > 0 && Access::can(Access::CONTROL));
            $rehearsal = $approved || isset($_GET['snapshot']) || ($_GET['audience_review'] ?? null) === '1';
            $guided = !$rehearsal && NewsletterSingle::allowed();
            $step = ($closed || $final || $rehearse) ? 4 : ($guided && !$savedSubscribers ? 2 : 3);
            NewsletterAdmin::steps($step, $closed || $subscribers || $guided);
            if (!$final || $advanced || $closed || !$guided) {
                $name=RecordNames::read('campaign',$id,$r['subject']);
                echo '<div class="ytn-mailing-heading"><h2><bdi>'.self::literal($name['name']).'</bdi></h2>';
                if (!$subscribers && !$closed) { RecordNameAdmin::form('campaign',$id,$name['name'],$name['version'],true,$cursor); }
                echo '</div><p>';
                if ($name['name'] !== $r['subject']) {
                    echo esc_html__('Subject', 'yt-news') . ' — <bdi>' . self::literal($r['subject']) . '</bdi><br>';
                }
                echo sprintf(esc_html__('Revision %d', 'yt-news'), $r['artifact']->revision)
                    . ' · ' . esc_html(self::route($r['route_intent'])) . ' · <bdi dir="ltr">#'
                    . esc_html(substr($id,0,8)) . '</bdi></p>';
            }
            if ($closed) {
                $this->newsletter->receipt($id,$cursor);
                self::back($cursor,$id);
                echo '</div>';
                return;
            }
            if ($subscribers) {
                if ($decision===null && $final) {
                    $this->newsletter->review($id,$_GET['subscriber_selection'],$cursor);
                } elseif ($decision===null && $savedSubscribers) {
                    $this->audience->savedSubscribers($id,$_GET['subscriber_selection'],$cursor,$r);
                } elseif ($decision===null) { $this->audience->subscriberReview($id,$cursor); }
                else { echo '<p>' . esc_html__('Open an unapproved mailing to review subscribers.', 'yt-news') . '</p>'; }
                self::back($cursor,$id);
                echo '</div>';
                return;
            }
            $review = !$approved && $rehearse && ($_GET['approval_review'] ?? null) === '1';
            if ($decision !== null) {
                $this->approval->status($id, $decision, $cursor);
            }
            if ($approved) {
                // Only the approved selection can drive the queue. Old links may show a different one.
                if (isset($_GET['snapshot']) && $snapshot !== $decision['intent']['snapshot']) {
                    echo '<p class="notice notice-warning inline">' . esc_html__(
                        'This selection was not approved. Open the reviewed selection above to manage the rehearsal.', 'yt-news'
                    ) . '</p>';
                } else {
                    $this->queue->screen($id, true);
                }
            }
            if (!$approved || isset($_GET['snapshot'])) {
                $this->audience->screen($id, $cursor, $selection, $approved);
            }
            if ($review) { self::savedEmail($r['artifact'], true); }
            if ($selection && $decision === null) {
                $this->approval->screen($r, $selection, $cursor);
            }
            if (!$review) {
                self::savedEmail($r['artifact'], false);
                DeliverySettings::campaignTrial($r, $cursor);
                DeliveryTest::campaignForm($r);
            }
            if ($decision === false || ($decision === null && !$selection)) {
                $this->queue->screen($id, false);
            }
            self::back($cursor,$id);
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
            echo '<p class="ytn-campaign-route"><label for="yt-campaign-route">'.esc_html__('Delivery method','yt-news').'</label> <select name="route" id="yt-campaign-route" required>'
                .'<option value="">'.esc_html__('Choose a mail method','yt-news').'</option>';
            $default = DeliverySettings::campaignDefault();
            foreach(['wordpress','smtp'] as $route){
                echo '<option value="'.$route.'"'.selected($default,$route,false).'>'.esc_html(self::route($route)).'</option>';
            }
            echo '</select></p><p>'.($advanced
                ? esc_html__('Creating a campaign saves this version and delivery method. You can rename the campaign and select recipients next. No email will be sent.','yt-news')
                : esc_html__('This copy keeps the selected mail method for test emails. Selecting recipients sends nothing.','yt-news')).'</p>'
                .'<button class="button button-primary">'.($advanced
                    ? esc_html__('Create campaign','yt-news') : esc_html__('Select recipients','yt-news')).'</button></form></div>';
            return;
        }
        if ($advanced) {
            echo '<details class="ytn-saved" id="yt-news-new-campaign" open><summary>'
                . esc_html__('New campaign', 'yt-news') . '</summary>';
        } else {
            echo '<details class="ytn-saved"' . (Access::can(Access::NEWSLETTERS) ? '' : ' open')
                . '><summary>' . esc_html__('Choose a newsletter and mail method', 'yt-news') . '</summary>';
        }
        $drafts=NewsletterDrafts::campaignRecent();
        if($drafts){
            echo '<form method="get" action="'.esc_url(admin_url('admin.php')).'"><input type="hidden" name="page" value="'.self::SLUG.'">'
                .'<label for="yt-campaign-source">'.esc_html__('Saved newsletter','yt-news').'</label> <select id="yt-campaign-source" name="draft" style="max-width:min(100%,400px)">';
            foreach($drafts as $d){
                echo '<option value="'.(int)$d['id'].'">#'.(int)$d['id'].' — '.self::literal($d['title']).' — '.sprintf(esc_html__('Revision %d','yt-news'),$d['revision']).'</option>';
            }
            echo '</select> <button class="button button-primary">'.esc_html__('Review newsletter','yt-news').'</button></form>';
        }else{echo '<p>'.esc_html__('No saved newsletters are available.','yt-news').'</p>';}
        echo '</details>';
        $page=$this->campaigns->page($cursor);
        if(!$page){self::back();echo '</div>';return;}
        $rows=$page['rows'];
        if(!$rows){
            echo '<p>'.($advanced ? esc_html__('No campaigns yet.','yt-news')
                : esc_html__('No saved mailings yet. Select recipients from a newsletter preview to save a copy here.','yt-news')).'</p></div>';
            return;
        }
        $this->queue->interruptionNotice();
        $ids=array_column($rows,'id');
        $summaries=$this->queue->summaries($ids);
        global $wpdb;
        $deliveries=NewsletterDeliveryHistory::forCampaigns($wpdb,$ids);
        if ($deliveries===false && NewsletterDeliveryHistory::allowed() && RestoreGuard::open($wpdb)) {
            echo '<p role="alert">'.esc_html__('Delivery history is unavailable. Check the mail log before taking further action.', 'yt-news').'</p>';
        }
        $revision=__('Revision','yt-news');
        $route=__('Delivery method','yt-news');
        $saved=__('Saved (UTC)','yt-news');
        NewsletterAdmin::tableHeader([RecordNameAdmin::label('campaign'),$revision,$route,$saved,__('Action','yt-news')]);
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
                .($advanced ? esc_html__('Open campaign','yt-news') : esc_html__('Open mailing','yt-news')).'</a>';
            if(isset($deliveries[$id])){NewsletterDeliveryReports::badge($deliveries[$id]['state']??$deliveries[$id]['status']);}
            if(array_key_exists($id,$summaries)){RehearsalAdmin::summary($id,$summaries[$id]);}
            echo '</td></tr>';
        }
        echo '</tbody></table>';
        if($page['newer']||$page['older']){
            echo '<nav style="display:flex;gap:12px;flex-wrap:wrap;margin-top:12px" aria-label="'.esc_attr(self::historyLabel()).'">';
            if($page['newer']){
                echo '<a class="button" href="'.esc_url(self::url(['newer'=>$rows[0]['id']])).'">'.($advanced
                    ? esc_html__('Newer campaigns','yt-news') : esc_html__('Newer mailings','yt-news')).'</a>';
            }
            if($page['older']){
                echo '<a class="button" href="'.esc_url(self::url(['older'=>$rows[array_key_last($rows)]['id']])).'">'.($advanced
                    ? esc_html__('Older campaigns','yt-news') : esc_html__('Older mailings','yt-news')).'</a>';
            }
            echo '</nav>';
        }
        echo '</div>';
    }
    private static function back(array $cursor=[],string $id=''): void
    {
        $target=Campaigns::validId($id)?'#yt-news-campaign-'.$id:'';
        echo '<p><a href="'.esc_url(self::url($cursor).$target).'">'.(InterfaceMode::advanced()
            ? esc_html__('Back to campaigns','yt-news') : esc_html__('Back to saved mailings','yt-news')).'</a></p>';
    }
    /** Both reviews use the exact artifact; frozen review intentionally does not load mutable images. */
    private static function savedEmail(EmailArtifact $mail, bool $open): void
    {
        echo '<details class="ytn-saved"' . ($open ? ' open' : '') . '><summary>'
            . esc_html__('View saved email', 'yt-news') . '</summary>';
        self::artifact($mail, false);
        echo '</details>';
    }

    private static function artifact(EmailArtifact $a,bool $liveImages): void
    {
        echo '<section style="max-width:980px;background:white;padding:20px;margin-bottom:16px;border:1px solid #dcdcde">'
            .'<h3 style="overflow-wrap:anywhere">'.esc_html__('Subject','yt-news').' — <bdi>'.self::literal($a->profile['subject']).'</bdi></h3><p>'.esc_html__('From','yt-news').' '
            .self::literal($a->profile['sender']).' &lt;'.self::literal($a->profile['from']).'&gt; — '
            .sprintf(esc_html__('Revision %d','yt-news'),$a->revision).'</p>';
        foreach($a->warnings as $warning){echo '<p class="notice notice-warning inline">'.self::literal($warning).'</p>';}
        if(!$liveImages&&$a->images){echo '<p>'.esc_html__('Saved previews show image descriptions because the original files can change.','yt-news').'</p>';}
        echo '<iframe sandbox="" referrerpolicy="no-referrer" title="'.esc_attr__('HTML email preview','yt-news')
            .'" width="100%" height="480" style="border:1px solid #dcdcde" srcdoc="'.self::literal(NewsletterPreview::sandbox($a,$liveImages)).'"></iframe>'
            .'<details><summary>'.esc_html__('Plain text','yt-news').'</summary><pre id="yt-news-plain" style="white-space:pre-wrap;overflow-wrap:anywhere" dir="'.esc_attr($a->profile['dir']).'">'
            .self::literal($a->text).'</pre></details><details><summary>'.esc_html__('Technical details','yt-news').'</summary>'
            .'<p><small>'.esc_html__('Artifact digest','yt-news').' · <code>'.esc_html($a->digest).'</code></small></p></details></section>';
    }
}
