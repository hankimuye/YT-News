<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/** Final review and private receipt. No form here accepts message content or a recipient address. */
final class NewsletterApprovalAdmin
{
    private const INIT='yt_news_init_newsletter_approvals';
    private const APPROVE='yt_news_approve_newsletter';

    public function __construct(private NewsletterApprovals $approvals) {}

    public function register(): void
    {
        add_action('admin_post_'.self::INIT,fn()=>$this->submit(true));
        add_action('admin_post_'.self::APPROVE,fn()=>$this->submit(false));
    }

    private static function stop(string $message,int $status): never
    {
        wp_die(esc_html($message),'',['response'=>$status,'back_link'=>true]);
        exit;
    }

    private static function nonce(string $action,array $fields,array $cursor): string
    {
        return CampaignAdmin::scope(implode('|',[$action,...array_values($fields)]),$cursor);
    }

    private function submit(bool $setup): never
    {
        global $wpdb;
        NewsletterPreview::headers();
        $action=$setup ? self::INIT : self::APPROVE;
        $cursor=CampaignAdmin::cursor($_POST);
        $fields=[];
        $names=['campaign','subscriber_selection'];
        if (!$setup) { array_push($names,'request_id','digest'); }
        foreach ($names as $key) {
            $fields[$key]=is_string($_POST[$key]??null) ? wp_unslash($_POST[$key]) : '';
        }
        if (($_SERVER['REQUEST_METHOD']??'')!=='POST' || ($_POST['action']??null)!==$action
            || !NewsletterApprovals::allowed() || ($setup && !Access::can(Access::SETUP))
            || !RestoreGuard::open($wpdb) || $cursor===false || !Campaigns::validId($fields['campaign'])
            || !Campaigns::validId($fields['subscriber_selection']) || (!$setup && (!Campaigns::validId($fields['request_id'])
                || !CampaignAudiencePlan::hex($fields['digest'])))
            || !is_string($_POST['_wpnonce']??null)
            || !wp_verify_nonce(wp_unslash($_POST['_wpnonce']),self::nonce($action,$fields,$cursor))) {
            self::stop(__('Permission denied.','yt-news'),403);
        }
        $campaign=$fields['campaign'];
        $id=$fields['subscriber_selection'];
        if ($setup) {
            if (!$this->approvals->initialize($campaign,$id)) {
                self::stop(__('Newsletter approvals could not be set up. Reopen the selection and check the site setup.','yt-news'),409);
            }
        } else {
            if (($_POST['ack']??null)!=='yes') {
                self::stop(__('Confirm that you have checked the newsletter, sender and recipients.','yt-news'),422);
            }
            if (!$this->approvals->approve($campaign,$id,$fields['request_id'],$fields['digest'],true)) {
                self::stop(__('Approval could not be confirmed. Reopen the saved mailing to check its status and review any changes. Nothing was sent.','yt-news'),409);
            }
        }
        $url=CampaignAdmin::reviewUrl($campaign,['subscriber_selection'=>$id,'newsletter_review'=>'1']+$cursor);
        if (!wp_safe_redirect($url,303)) { self::stop(__('Permission denied.','yt-news'),403); }
        exit;
    }

    private static function form(bool $setup,array $view,array $cursor): void
    {
        $action=$setup ? self::INIT : self::APPROVE;
        $id=$setup ? 'yt-news-init-newsletter-approvals' : 'yt-news-approve-newsletter';
        $fields=['campaign'=>$view['parent']['id'],'subscriber_selection'=>$view['saved']['id']];
        if (!$setup) { $fields+=['request_id'=>wp_generate_uuid4(),'digest'=>$view['digest']]; }
        echo '<form id="'.esc_attr($id).'" class="ytn-decision" method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
        foreach (['action'=>$action]+$fields+$cursor as $name=>$value) {
            echo '<input type="hidden" name="'.esc_attr($name).'" value="'.esc_attr($value).'">';
        }
        wp_nonce_field(self::nonce($action,$fields,$cursor),'_wpnonce',false);
        if ($setup) {
            echo '<p>'.esc_html__('Set up a private record of approvals once for this site. You will return here to review the newsletter.','yt-news').'</p>';
        } else {
            echo '<label><input type="checkbox" name="ack" value="yes" required> <span>'
                .esc_html__('I have checked the message, sender and recipients. I approve this newsletter.','yt-news').'</span></label>'
                .'<p>'.esc_html__('Approval records this version and checks consent again. It does not send or schedule email.','yt-news').'</p>';
        }
        echo '<button type="submit" class="button button-primary">'.($setup
            ? esc_html__('Set up newsletter approvals','yt-news') : esc_html__('Approve newsletter','yt-news')).'</button></form>';
    }

    private static function blocked(string $reason): string
    {
        return match ($reason) {
            'sender'=>__('Open the draft’s email settings and enter real sender, reply and contact addresses. Then select recipients from the updated preview.','yt-news'),
            'contact'=>__('Choose a published contact page under Settings → Contact before approval.','yt-news'),
            'images'=>__('A newsletter image changed. Check the draft and select recipients from the updated preview.','yt-news'),
            'selection'=>__('The saved recipients or their consent have changed. Check the selection and review current subscribers.','yt-news'),
            'route'=>__('The sender or mail method could not be verified. Check Settings → Email delivery and your mail plugin.','yt-news'),
            default=>__('Newsletter approval is unavailable. Check your permissions and site setup.','yt-news'),
        };
    }

    /** The message is the exact frozen copy. The From line here reflects any mail plugin override. */
    private static function overview(array $view): void
    {
        $mail=$view['parent']['artifact'];
        $profile=$mail->profile;
        $route=$view['route'];
        $group=$view['saved'];
        echo '<h3 class="ytn-final-subject"><bdi>'.NewsletterPreview::literal($profile['subject']).'</bdi></h3>'
            .'<div class="ytn-final-grid"><div data-newsletter-sender><dl>';
        foreach ([
            [__('From','yt-news'),$route['sender'].' <'.$route['from'].'>'],
            [__('Reply to','yt-news'),$profile['reply']],
            [__('Footer contact','yt-news'),$profile['contact']],
            [__('Delivery method','yt-news'),$route['label']],
        ] as [$label,$value]) {
            echo '<dt>'.esc_html($label).'</dt><dd><bdi>'.NewsletterPreview::literal($value).'</bdi></dd>';
        }
        echo '</dl>';
        if ($profile['sender']!==$route['sender'] || $profile['from']!==$route['from']) {
            echo '<p>'.esc_html__('Your mail setup overrides the sender saved in the draft. The From line above shows the sender you are approving.','yt-news').'</p>';
        }
        echo '</div><div data-newsletter-recipients>'.esc_html__('Eligible subscribers','yt-news')
            .' <strong data-recipient-count>'.(int)$group['counts']['unique'].'</strong><ul>';
        foreach ($group['lists'] as $list) { echo '<li><bdi>'.NewsletterPreview::literal($list['title']).'</bdi></li>'; }
        echo '</ul><p>'.esc_html__('Each subscriber counts once. The saved selection still matches current consent.','yt-news').'</p></div></div>';
        foreach ($mail->warnings as $warning) { echo '<p>'.NewsletterPreview::literal($warning).'</p>'; }
        if ($mail->images) { echo '<p>'.esc_html__('Saved previews show image descriptions because the original files can change.','yt-news').'</p>'; }
        echo '<iframe sandbox="" referrerpolicy="no-referrer" title="'.esc_attr__('HTML email preview','yt-news')
            .'" width="100%" height="420" srcdoc="'.NewsletterPreview::literal(NewsletterPreview::sandbox($mail,false)).'"></iframe>'
            .'<details><summary>'.esc_html__('Plain text','yt-news').'</summary><pre id="yt-news-plain" dir="'.esc_attr($profile['dir']).'">'
            .NewsletterPreview::literal($mail->text).'</pre></details>';
    }

    public function review(string $campaign,string $id,array $cursor): void
    {
        $view=$this->approvals->review($campaign,$id);
        echo '<section id="yt-news-final-review" class="ytn-review ytn-final" aria-labelledby="ytn-final-heading"><div class="ytn-review-head">'
            .'<h2 id="ytn-final-heading">'.esc_html__('Final review','yt-news').'</h2>'
            .'<a class="button" href="'.esc_url(CampaignAdmin::reviewUrl($campaign,['subscriber_selection'=>$id]+$cursor)).'">'
            .esc_html__('Back to recipients','yt-news').'</a></div>';
        if (is_string($view)) {
            echo '<p role="alert">'.esc_html(self::blocked($view)).'</p>';
        } else {
            self::overview($view);
            if ($this->approvals->ready()) { self::form(false,$view,$cursor); }
            elseif ($this->approvals->needsSetup() && Access::can(Access::SETUP)) { self::form(true,$view,$cursor); }
            else { echo '<p role="alert">'.esc_html__('Ask an administrator to set up newsletter approvals.','yt-news').'</p>'; }
        }
        echo '</section>';
    }

    /** Show the historical decision even if the group has since changed or was retired by an erasure. */
    public function receipt(string $campaign): void
    {
        $decision=$this->approvals->history($campaign);
        if (!$decision) { echo '<p role="alert">'.esc_html(self::blocked('access')).'</p>'; return; }
        $view=$this->approvals->review($campaign,$decision['subscriber_selection']);
        $current=is_array($view) && hash_equals($view['digest'],$decision['digest']);
        echo '<section id="yt-news-newsletter-receipt" class="ytn-review ytn-final" data-current="'.($current?'yes':'no').'">'
            .'<h2>'.esc_html__('Newsletter approval','yt-news').'</h2><p>'
            .sprintf(esc_html__('Approved on %1$s UTC · Recipients %2$d · Revision %3$d','yt-news'),
                esc_html($decision['date']),$decision['count'],$decision['revision']).'</p>'
            .'<div class="ytn-check-status" role="status"><strong>'.($current
                ? esc_html__('Approved. No email was sent or scheduled.','yt-news')
                : esc_html__('This approval is no longer current. No email was sent or scheduled.','yt-news')).'</strong></div>';
        if ($current) { self::overview($view); }
        else {
            if (is_string($view)) { echo '<p>'.esc_html(self::blocked($view)).'</p>'; }
            echo '<p>'.esc_html__('The original approval is kept for reference. Review the latest draft and select recipients again to prepare a new mailing.','yt-news').'</p>';
        }
        echo '</section>';
    }
}
