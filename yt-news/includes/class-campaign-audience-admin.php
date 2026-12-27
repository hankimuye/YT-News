<?php
declare(strict_types=1);
namespace YTNews;
if (!defined('ABSPATH')) { exit; }

/** Only the private subscriber review can show addresses. Rehearsals use aggregate counts. */
final class CampaignAudienceAdmin
{
    const INITIALIZE='yt_news_initialize_audience_snapshots';
    const SAVE='yt_news_save_subscribers';
    const CAPTURE='yt_news_capture_audience_snapshot';
    public function __construct(private CampaignAudience $audience){}
    public function register(): void {
        add_action('admin_post_'.self::INITIALIZE,[$this,'initialize']);
        add_action('admin_post_'.self::SAVE,[$this,'saveSubscribers']);
        add_action('admin_post_'.self::CAPTURE,[$this,'capture']);
    }
    private static function field(string $name): string {return is_string($_POST[$name]??null)?wp_unslash($_POST[$name]):'';}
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
    public static function selection(mixed $v): ?array {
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
    public function capture(): never { $this->save(false); }
    public function saveSubscribers(): never { $this->save(true); }
    private function save(bool $real): never {
        if ($real && !SubscriberReview::allowed()) { self::deny(); }
        $action=$real ? self::SAVE : self::CAPTURE;
        $campaign=self::field('campaign');$id=self::field('request_id');$selection=self::field('selection');$digest=self::field('digest');
        if(!Campaigns::validId($campaign)||!Campaigns::validId($id)||!CampaignAudiencePlan::hex($digest)||strlen($selection)>200){self::deny();}
        $ids=self::selection(explode(',',$selection));
        if(!$ids||implode(',',$ids)!==$selection){self::deny();}
        $cursor=self::post($action,implode('|',[$action,$campaign,$id,$selection,$digest]));
        $r=$real ? $this->audience->saveSubscribers($campaign,$ids,$id,$digest)
            : $this->audience->capture($campaign,$ids,$id,$digest);
        if(is_wp_error($r)){self::failure($r);}
        $extra=[($real?'subscriber_selection':'snapshot')=>$id];
        if ($real && !InterfaceMode::advanced() && NewsletterSingle::allowed()) { $extra['newsletter_review']='1'; }
        self::redirect($campaign,$extra+$cursor);
    }
    public function screen(string $campaign, array $cursor, ?array $selection, bool $approved): void
    {
        if (!Campaigns::canPrepare() || !Campaigns::validId($campaign)) { return; }
        $saved = isset($_GET['snapshot']);
        $review = ($_GET['audience_review'] ?? null) === '1';
        $heading = match (true) {
            $saved => __('Saved recipients', 'yt-news'),
            $review => __('Review test recipients', 'yt-news'),
            default => __('Select recipients', 'yt-news'),
        };
        echo '<section id="yt-news-recipients" aria-labelledby="yt-news-recipients-heading"'
            . ' style="max-width:980px;box-sizing:border-box;background:white;padding:16px;margin:16px 0;border:1px solid #dcdcde;border-radius:6px;overflow-wrap:anywhere">'
            . '<h2 id="yt-news-recipients-heading" style="margin-top:0">' . esc_html($heading) . '</h2><p>'
            . (!$saved && !$review && SubscriberReview::allowed()
                ? esc_html__('Choose your lists, then select Review subscribers. No email will be sent.', 'yt-news')
                : esc_html__('This rehearsal uses only fictional .invalid addresses with verified consent. No email will be sent.', 'yt-news')) . '</p>';
        if (!$this->audience->readiness()) {
            $this->setup($campaign, $cursor);
        } elseif ($saved || $review) {
            if ($saved) {
                if ($selection) {
                    self::summary($selection);
                    if (!$approved) {
                        echo '<p>' . esc_html__('These counts reflect the selection when you saved it. Consent must be checked again before approval.', 'yt-news') . '</p>';
                    }
                } else {
                    echo '<p>' . esc_html__('Saved audience unavailable.', 'yt-news') . '</p>';
                }
            } else {
                $this->review($campaign, $cursor);
            }
            if (!$approved) {
                echo '<p><a class="button" href="' . esc_url(self::url($campaign, $cursor)) . '">'
                    . esc_html__('Change lists', 'yt-news') . '</a></p>';
            }
        } else {
            $this->choose($campaign, $cursor);
        }
        echo '</section>';
    }

    private function setup(string $campaign, array $cursor): void
    {
        if (!$this->audience->consentReady()) {
            echo '<p>' . esc_html__('An administrator needs to finish setting up subscriber records, consent notices and local consent first.', 'yt-news') . '</p>';
        } elseif (Access::can(Access::SETUP) && get_option(CampaignAudience::STATE, false) === false) {
            echo '<p>' . esc_html__('Set up storage once so you can save recipient selections for your newsletters.', 'yt-news') . '</p>'
                . '<form id="yt-news-init-audience" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
            self::hidden(['action'=>self::INITIALIZE, 'campaign'=>$campaign] + $cursor);
            wp_nonce_field(CampaignAdmin::scope(self::INITIALIZE . '|' . $campaign, $cursor), '_wpnonce', false);
            echo '<button class="button button-primary">' . esc_html__('Set up recipient selection', 'yt-news') . '</button></form>';
        } else {
            echo '<p>' . esc_html__('Recipient selection is unavailable. Ask an administrator to check the setup.', 'yt-news') . '</p>';
        }
    }

    private function choose(string $campaign, array $cursor): void
    {
        $choices = $this->audience->choices();
        if ($choices) {
            echo '<form id="yt-news-review-audience" method="get" action="' . esc_url(admin_url('admin.php')) . '">';
            self::hidden(['page'=>CampaignAdmin::SLUG, 'campaign'=>$campaign] + $cursor);
            $previous = self::selection($_GET['lists'] ?? null) ?? [];
            echo '<fieldset style="min-width:0;margin-bottom:12px"><legend style="max-width:100%">'
                . esc_html__('Choose up to 10 mailing lists. Each person counts once, up to 1,000 recipients.', 'yt-news') . '</legend>';
            foreach ($choices as $list) {
                echo '<label style="display:flex;align-items:center;gap:10px;min-height:44px;padding:4px 0;border-bottom:1px solid #dcdcde">'
                    . '<input style="flex:none;margin:0" type="checkbox" name="lists[]" value="' . (int)$list['id'] . '"'
                    . (in_array((int)$list['id'],$previous,true) ? ' checked' : '') . '>'
                    . '<span style="min-width:0"><strong><bdi>' . esc_html($list['title']) . '</bdi></strong><br><span class="description">'
                    . sprintf(esc_html__('Consent notice version %d', 'yt-news'), (int)$list['purpose_version']) . '</span></span></label>';
            }
            echo '</fieldset><div class="ytn-review-actions">';
            if (SubscriberReview::allowed()) {
                echo '<button name="subscriber_review" value="1" class="button button-primary">'
                    . esc_html__('Review subscribers', 'yt-news') . '</button>';
            }
            echo '<button name="audience_review" value="1" class="button">'
                . esc_html__('Review test recipients', 'yt-news') . '</button></div></form>';
            if (InterfaceMode::advanced() && SubscriberReview::allowed()) {
                echo '<p class="description">' . esc_html__('Choose Review subscribers for real recipients or Review test recipients for a rehearsal with fictional .invalid addresses.', 'yt-news') . '</p>';
            }
        } else {
            echo '<p>' . esc_html__('No lists are available yet. Create a mailing list with its consent notice or add a notice to an existing list.', 'yt-news') . '</p>';
            if (Access::can(Access::AUDIENCE)) {
                echo '<a class="button" href="' . esc_url(admin_url('admin.php?page=yt-news-lists')) . '">'
                    . esc_html__('Mailing lists', 'yt-news') . '</a> ';
            }
        }
        $selections = $this->audience->recentSubscribers($campaign);
        if ($selections) {
            echo '<h3>' . esc_html__('Saved subscriber selections','yt-news') . '</h3><ul>';
            foreach ($selections as $r) {
                echo '<li><a data-subscriber-selection style="display:block;padding:12px 0" href="'
                    . esc_url(self::url($campaign, ['subscriber_selection'=>$r['id']] + $cursor)) . '"><bdi>'
                    . esc_html(implode(', ',array_column($r['lists'],'title'))) . '</bdi> (' . (int)$r['counts']['unique']
                    . ')<br>' . esc_html($r['date']) . ' UTC</a></li>';
            }
            echo '</ul>';
        }
        $recent = $this->audience->recent($campaign);
        if ($recent) {
            echo '<h3>' . esc_html__('Previous selections', 'yt-news') . '</h3><ul>';
            foreach ($recent as $r) {
                echo '<li><a style="display:block;padding:12px 0" href="' . esc_url(self::url($campaign, ['snapshot'=>$r['id']] + $cursor)) . '">'
                    . esc_html($r['date']) . ' UTC · ' . esc_html__('Unique test recipients', 'yt-news') . ' (' . (int)$r['counts']['unique'] . ')'
                    . '<br><bdi>' . esc_html(implode(', ', array_column($r['lists'], 'title'))) . '</bdi></a></li>';
            }
            echo '</ul>';
        }
    }

    private function saveForm(string $campaign,array $ids,array $cursor,string $digest): void
    {
        $request=wp_generate_uuid4();
        $selected=implode(',',$ids);
        $nonce=implode('|',[self::SAVE,$campaign,$request,$selected,$digest]);
        echo '<form class="ytn-selection-form" id="yt-news-save-subscribers" method="post" action="'
            . esc_url(admin_url('admin-post.php')) . '">';
        self::hidden(['action'=>self::SAVE,'campaign'=>$campaign,'request_id'=>$request,
            'selection'=>$selected,'digest'=>$digest]+$cursor);
        wp_nonce_field(CampaignAdmin::scope($nonce,$cursor),'_wpnonce',false);
        echo '<button class="button button-primary">' . esc_html__('Save selection','yt-news') . '</button>'
            . '<span>' . esc_html__('This saves all eligible subscribers across every page and filter. No email will be sent.', 'yt-news')
            . '</span></form>';
    }

    /** Reopening a saved selection is always a read-only comparison with the current records. */
    public function savedSubscribers(string $campaign,string $id,array $cursor,array $mailing): void
    {
        $result=$this->audience->checkSubscribers($campaign,$id);
        $valid=!is_wp_error($result);
        $status=$valid ? ($result['unchanged']?'unchanged':'changed') : 'unavailable';
        $ids=$valid ? array_column($result['saved']['lists'],'id') : [];
        $picker=self::url($campaign,$cursor+($ids?['lists'=>$ids]:[]));
        $guided=NewsletterSingle::allowed();
        if ($guided && $valid && ($result['unchanged'] || isset($_GET['delivery_result']))) {
            DeliverySettings::campaignTrial($mailing,$cursor+['subscriber_selection'=>$id]);
        }
        echo '<section id="yt-news-saved-subscribers" data-status="' . esc_attr($status) . '" class="ytn-review" aria-labelledby="ytn-saved-heading">'
            . '<div class="ytn-review-head"><h2 id="ytn-saved-heading">' . esc_html__('Saved subscriber selection','yt-news') . '</h2>'
            . '<a class="button" data-change-lists href="' . esc_url($picker) . '">' . esc_html__('Change lists','yt-news') . '</a></div>';
        if (!$valid) {
            echo '<p role="alert">' . esc_html__('This selection could not be checked. Return to the lists and review the current subscribers.', 'yt-news') . '</p></section>';
            return;
        }
        $saved=$result['saved'];
        echo '<p class="ytn-scope"><strong><bdi>' . esc_html(implode(', ',array_column($saved['lists'],'title'))) . '</bdi></strong> · '
            . esc_html($saved['date']) . ' UTC</p><p>' . esc_html__(
                'Opening this selection checks current consent and unsubscribes. This check sends no email.', 'yt-news') . '</p>';
        echo '<div class="ytn-check-status" role="status"><strong>'
            . ($result['unchanged'] ? esc_html__('The saved selection still matches.', 'yt-news')
                : esc_html__('The selection has changed. Review it again before approval.', 'yt-news')) . '</strong>';
        if ($result['listsChanged']) {
            echo '<br>' . esc_html__('A list name or consent notice has changed.', 'yt-news');
        }
        echo '</div>';
        $final=$result['unchanged'] && NewsletterApprovals::allowed();
        if ($final) {
            if ($guided) {
                echo '<p>'.($saved['counts']['unique']<=NewsletterSingle::GROUP_LIMIT
                    ? esc_html__('You can review the entire saved selection without entering email addresses again.', 'yt-news')
                    : esc_html__('Choose up to 1,000 confirmed subscribers. Review the whole group before sending.', 'yt-news')).'</p>';
            }
            echo '<div class="ytn-review-actions"><a class="button button-primary" data-final-review href="'
                . esc_url(self::url($campaign,$cursor+['subscriber_selection'=>$id,'newsletter_review'=>'1'])) . '">'
                . ($guided ? esc_html__('Review and send','yt-news') : esc_html__('Final review','yt-news')) . '</a></div>';
        }
        echo '<dl class="ytn-selection-counts">';
        foreach (['saved'=>__('Originally selected','yt-news'),'remaining'=>__('Still eligible','yt-news'),
            'changed'=>__('Of these, consent changed','yt-news'),'removed'=>__('No longer eligible','yt-news'),
            'added'=>__('Newly eligible outside this selection','yt-news')] as $key=>$label) {
            echo '<div><dt>' . esc_html($label) . '</dt><dd id="ytn-' . esc_attr($key) . '-count">'
                . (int)($key==='saved' ? $saved['counts']['unique'] : $result[$key]) . '</dd></div>';
        }
        echo '</dl><p>' . esc_html__('New subscribers stay outside this selection. To include them, review the current subscribers and save a new selection.', 'yt-news')
            . '</p><div class="ytn-review-actions">';
        echo '<a class="button' . ($final?'':' button-primary') . '" data-review-current href="'
            . esc_url(self::url($campaign,$cursor+['subscriber_review'=>'1','lists'=>$ids])) . '">'
            . esc_html__('Review current subscribers','yt-news') . '</a><a class="button" data-recheck href="'
            . esc_url(self::url($campaign,$cursor+['subscriber_selection'=>$id])) . '">'
            . esc_html__('Check again','yt-news') . '</a></div></section>';
    }

    /** Navigation only carries list IDs and display choices. Saving needs a signed POST. */
    public function subscriberReview(string $campaign, array $cursor): void
    {
        $ids = self::selection($_GET['lists'] ?? null);
        $filter = $_GET['recipient_filter'] ?? 'all';
        $page = $_GET['recipient_page'] ?? '1';
        $valid = $ids && is_string($filter) && is_string($page) && preg_match('/^[1-9][0-9]{0,2}$/D',$page);
        $result = $valid ? $this->audience->subscribers($campaign,$ids,$filter,(int)$page) : null;
        $picker = self::url($campaign, $cursor + ($ids ? ['lists'=>$ids] : []));
        echo '<section id="yt-news-subscriber-review" class="ytn-review" aria-labelledby="ytn-review-heading">'
            . '<div class="ytn-review-head"><h2 id="ytn-review-heading">' . esc_html__('Subscriber review','yt-news') . '</h2>'
            . '<a class="button" data-change-lists href="' . esc_url($picker) . '">' . esc_html__('Change lists','yt-news') . '</a></div>';
        if (!$result || is_wp_error($result)) {
            echo '<p role="alert">' . esc_html($result ? $result->get_error_message()
                : __('Choose between 1 and 10 mailing lists.', 'yt-news')) . '</p></section>';
            return;
        }
        $query = $cursor + ['subscriber_review'=>'1','lists'=>$ids];
        $return=$_GET['return_to_review']??null;
        if (is_string($return) && Campaigns::validId($return) && NewsletterSingle::allowed()) {
            $query['return_to_review']=$return;
            echo '<p><a class="button button-primary" href="'.esc_url(self::url($campaign,
                ['subscriber_selection'=>$return,'newsletter_review'=>'1']+$cursor)).'">'
                .esc_html__('Back to review','yt-news').'</a></p>';
        }
        $counts = $result['counts'];
        $total = $counts['unique']+$counts['excluded'];
        echo '<p class="ytn-scope"><strong>' . esc_html__('Selected lists','yt-news') . '</strong> · <bdi>'
            . esc_html(implode(', ', $result['lists'])) . '</bdi></p>'
            . '<p>' . esc_html__('Only confirmed subscribers count. This review sends nothing. Refresh to check the latest subscriptions.', 'yt-news') . '</p>';
        echo '<dl class="ytn-totals">';
        foreach (['unique'=>__('Eligible subscribers','yt-news'), 'excluded'=>__('Excluded subscribers','yt-news'),
            'duplicates'=>__('Duplicate entries removed','yt-news')] as $key=>$label) {
            echo '<div><dt>' . esc_html($label) . '</dt><dd' . ($key==='unique'?' id="ytn-eligible-count"':'') . '>'
                . (int)$counts[$key] . '</dd></div>';
        }
        echo '</dl>';
        if ($result['over_limit']) {
            echo '<p role="alert" class="notice notice-warning inline">' . esc_html__(
                'More than 1,000 subscribers qualify. Choose fewer lists. No one has been dropped to fit the limit.', 'yt-news') . '</p>';
        } elseif (!$counts['unique']) {
            echo '<p class="notice notice-info inline">' . ($total
                ? esc_html__('No subscribers qualify. Check the reasons below.', 'yt-news')
                : esc_html__('No subscribers were found on these lists. Use the test recipient review for .invalid addresses.', 'yt-news')) . '</p>';
        } elseif ($result['digest'] && !isset($query['return_to_review'])) {
            $this->saveForm($campaign,$ids,$cursor,$result['digest']);
        }
        $filters = ['all'=>__('All','yt-news'), 'eligible'=>__('Eligible','yt-news'), 'excluded'=>__('Excluded','yt-news')];
        $sizes = ['all'=>$total,'eligible'=>$counts['unique'],'excluded'=>$counts['excluded']];
        echo '<nav class="ytn-filters" aria-label="' . esc_attr__('Filter subscribers','yt-news') . '">';
        foreach ($filters as $key=>$label) {
            echo '<a data-filter="' . esc_attr($key) . '" ' . ($filter===$key?'aria-current="page" ':'')
                . 'href="' . esc_url(self::url($campaign, $query+['recipient_filter'=>$key]).'#yt-news-subscriber-review') . '">'
                . esc_html($label) . ' (' . (int)$sizes[$key] . ')</a>';
        }
        echo '</nav>';
        if ($result['rows']) {
            echo '<ul class="ytn-review-people">';
            foreach ($result['rows'] as $row) {
                echo '<li data-eligible="' . ($row['eligible']?'yes':'no') . '"><div><bdi dir="ltr">'
                    . esc_html($row['email']) . '</bdi><span class="ytn-outcome">'
                    . esc_html($filters[$row['eligible']?'eligible':'excluded']) . '</span></div><ul>';
                foreach ($row['reasons'] as $id=>$reason) {
                    echo '<li><bdi>' . esc_html($result['lists'][$id]) . '</bdi> — ' . esc_html(self::reason($reason)) . '</li>';
                }
                echo '</ul></li>';
            }
            echo '</ul>';
        } elseif ($total) {
            echo '<p>' . esc_html__('No subscribers match this filter.','yt-news') . '</p>';
        }
        $current = $result['page'];
        if ($result['pages']>1) {
            echo '<nav class="ytn-review-pages" aria-label="' . esc_attr__('Subscriber pages','yt-news') . '">';
            $query['recipient_filter']=$filter;
            if ($current>1) {
                echo '<a class="button" href="' . esc_url(self::url($campaign,$query+['recipient_page'=>$current-1]).'#yt-news-subscriber-review')
                    . '">' . esc_html__('Previous','yt-news') . '</a>';
            }
            echo '<span>' . sprintf(esc_html__('Page %1$d of %2$d','yt-news'),$current,$result['pages']) . '</span>';
            if ($current<$result['pages']) {
                echo '<a class="button" href="' . esc_url(self::url($campaign,$query+['recipient_page'=>$current+1]).'#yt-news-subscriber-review')
                    . '">' . esc_html__('Next','yt-news') . '</a>';
            }
            echo '</nav>';
        }
        echo '</section>';
    }

    private static function reason(string $code): string
    {
        return match ($code) {
            'confirmed'=>__('Confirmed','yt-news'),
            'withdrawn'=>__('Unsubscribed from this list','yt-news'),
            'withdrawn_all'=>__('Unsubscribed from all newsletters','yt-news'),
            'blocked'=>__('Address blocked','yt-news'),
            'removed'=>__('Removed from this list','yt-news'),
            'review'=>__('Address under review','yt-news'),
            'pending'=>__('Awaiting confirmation','yt-news'),
            'expired'=>__('Confirmation link expired','yt-news'),
            'changed'=>__('Consent notice changed','yt-news'),
            'unconfirmed'=>__('No confirmation requested','yt-news'),
            'failed'=>__('Confirmation email failed','yt-news'),
            default=>__('Consent could not be verified','yt-news'),
        };
    }

    private function review(string $campaign, array $cursor): void
    {
        $ids = self::selection($_GET['lists'] ?? null);
        $r = $ids ? $this->audience->review($campaign, $ids) : null;
        if (!$r || is_wp_error($r)) {
            echo '<p role="alert">' . esc_html($r ? $r->get_error_message() : __('Choose between 1 and 10 mailing lists.', 'yt-news')) . '</p>';
            return;
        }
        self::summary($r);
        if ($r['counts']['unique'] === 0) {
            echo '<p class="notice notice-warning inline">' . esc_html__('No test recipients qualify. Check their consent for the selected lists before starting a rehearsal.', 'yt-news') . '</p>';
        }
        $request = wp_generate_uuid4();
        $selected = implode(',', $ids);
        echo '<form id="yt-news-capture-audience" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        self::hidden(['action'=>self::CAPTURE, 'campaign'=>$campaign, 'request_id'=>$request, 'selection'=>$selected, 'digest'=>$r['digest']] + $cursor);
        wp_nonce_field(CampaignAdmin::scope(implode('|',[self::CAPTURE,$campaign,$request,$selected,$r['digest']]), $cursor), '_wpnonce', false);
        echo '<button class="button button-primary">' . esc_html__('Save recipients', 'yt-news') . '</button></form>';
    }

    private static function summary(array $r): void
    {
        echo '<p style="font-size:16px"><strong>' . esc_html__('Unique test recipients', 'yt-news')
            . ' (' . (int)$r['counts']['unique'] . ')</strong></p><ul>';
        foreach ($r['lists'] as $list) {
            echo '<li><bdi>' . esc_html($list['title']) . '</bdi> · '
                . sprintf(esc_html__('Consent notice version %d', 'yt-news'), (int)$list['version']) . '</li>';
        }
        $labels = [
            'selected'=>__('Total list entries', 'yt-news'),
            'excluded'=>__('Excluded entries', 'yt-news'),
            'eligible_scopes'=>__('Eligible entries', 'yt-news'),
            'duplicates'=>__('Duplicates removed', 'yt-news'),
        ];
        echo '</ul><dl style="display:grid;grid-template-columns:1fr auto;gap:8px 12px">';
        foreach ($labels as $key=>$label) {
            echo '<dt>' . esc_html($label) . '</dt><dd style="margin:0;text-align:end">' . (int)$r['counts'][$key] . '</dd>';
        }
        echo '</dl><details style="margin-bottom:12px"><summary style="cursor:pointer">'
            . esc_html__('Technical details', 'yt-news') . '</summary><p>' . esc_html__('Audience digest', 'yt-news')
            . '<br><code dir="ltr" style="white-space:normal">' . esc_html($r['digest']) . '</code></p></details>';
    }
}
