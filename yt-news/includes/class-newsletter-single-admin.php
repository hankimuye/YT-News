<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/** A private review followed by a separately authorized, single-recipient delivery. */
final class NewsletterSingleAdmin
{
    private const REVIEW='yt_news_review_single';
    private const SEND='yt_news_send_single';
    private const LIFETIME=600;

    public function __construct(private NewsletterApprovals $approvals) {}

    public function register(): void
    {
        add_action('admin_post_'.self::REVIEW,[$this,'review']);
        add_action('admin_post_'.self::SEND,[$this,'send']);
    }

    private static function scope(string $action,array $fields,array $cursor): string
    {
        return CampaignAdmin::scope(implode('|',[$action,...array_values($fields)]),$cursor);
    }

    private static function openForm(string $action,array $fields,array $cursor): void
    {
        echo '<form id="'.esc_attr(str_replace('_','-',$action)).'" method="post" autocomplete="off" action="'
            .esc_url(admin_url('admin-post.php')).'">';
        foreach (['action'=>$action]+$fields+$cursor as $name=>$value) {
            echo '<input type="hidden" name="'.esc_attr($name).'" value="'.esc_attr($value).'">';
        }
        wp_nonce_field(self::scope($action,$fields,$cursor),'_wpnonce',false);
    }

    /** Reopening the receipt shows the outcome but never preselects a recipient. */
    public function panel(array $decision,array $cursor,bool $passed): void
    {
        if (!NewsletterSingle::allowed()) { return; }
        $status=(new NewsletterSingle($this->approvals))->status($decision);
        if ($status==='available' && !$passed) { return; }
        echo '<section id="yt-news-single-delivery" class="ytn-single" tabindex="-1" data-single-status="'.esc_attr($status)
            .'" aria-labelledby="ytn-single-heading"><h3 id="ytn-single-heading">'
            .esc_html__('Delivery to one subscriber','yt-news').'</h3>';
        if ($status==='available') {
            echo '<p id="ytn-single-hint">'.esc_html__('Enter the exact email address of one subscriber in the approved selection. You can review it before sending.','yt-news').'</p>'
                .'<p><strong>'.esc_html__('This option uses the mailing’s only delivery for one subscriber.','yt-news').'</strong> '
                .esc_html__('The other subscribers will receive nothing.','yt-news').'</p>';
            self::openForm(self::REVIEW,['campaign'=>$decision['campaign'],'digest'=>$decision['digest']],$cursor);
            echo '<label for="ytn-single-email">'.esc_html__('Subscriber email address','yt-news').'</label>'
                .'<div><input type="email" id="ytn-single-email" name="email" dir="ltr" maxlength="254" required '
                .'aria-describedby="ytn-single-hint" autocomplete="off" autocapitalize="none" spellcheck="false">'
                .'<button type="submit" class="button">'.esc_html__('Review recipient','yt-news').'</button></div></form>';
        } else {
            $message=match ($status) {
                'accepted'=>__('The mail service accepted the newsletter for processing. Inbox delivery is unconfirmed.','yt-news'),
                'pending'=>__('An attempt has started. Reopen this mailing later to check the result.','yt-news'),
                'blocked'=>__('The mail setup blocked this attempt before sending. Check the delivery settings.','yt-news'),
                'rejected'=>__('The mail service reported a failure. Check the mail log before taking further action.','yt-news'),
                'uncertain'=>__('The result is uncertain. The newsletter may have gone out. Check the mail log before taking further action.','yt-news'),
                'stopped'=>__('The final checks stopped this attempt before sending. Review the approval and current consent.','yt-news'),
                default=>__('YT News could not verify the delivery record. Sending is unavailable.','yt-news'),
            };
            echo '<p role="status"><strong>'.esc_html($message).'</strong></p>';
            NewsletterDeliveryReports::link();
            if ($status!=='invalid') {
                echo '<p>'.esc_html__('This mailing has used its only attempt. YT News will not retry it or send to the rest of the list.','yt-news').'</p>';
            }
        }
        echo '</section>';
    }

    /** Reopen a safe GET instead of asking the browser to replay a private POST. */
    private static function conflict(string $message,array $fields,array $cursor): never
    {
        $url=CampaignAdmin::reviewUrl($fields['campaign'],$cursor).'#yt-news-newsletter-receipt';
        wp_die(esc_html($message).' <a href="'.esc_url($url).'">'.esc_html__('Open mailing','yt-news').'</a>',
            '',['response'=>409]);
        exit;
    }

    /** Only the review form accepts an address. The final form carries an opaque binding. */
    private function submitted(string $action): array
    {
        global $wpdb;
        NewsletterPreview::headers();
        $sending=$action===self::SEND;
        $cursor=CampaignAdmin::cursor($_POST);
        $names=$sending ? ['campaign','digest','request','issued','binding'] : ['campaign','digest'];
        $fields=[];
        foreach ($names as $name) {
            $fields[$name]=is_string($_POST[$name]??null) ? wp_unslash($_POST[$name]) : '';
        }
        if (($_SERVER['REQUEST_METHOD']??'')!=='POST' || ($_POST['action']??null)!==$action
            || wp_doing_cron() || !NewsletterSingle::allowed() || !RestoreGuard::open($wpdb)
            || $cursor===false || array_diff(array_keys($_POST),[...$names,...array_keys($cursor),'action','_wpnonce',$sending?'ack':'email'])
            || !Campaigns::validId($fields['campaign']) || !CampaignAudiencePlan::hex($fields['digest'])
            || ($sending && (($_POST['ack']??null)!=='yes' || !Campaigns::validId($fields['request'])
                || !preg_match('/\A[0-9]{10}\z/',$fields['issued']) || !CampaignAudiencePlan::hex($fields['binding'])))
            || (!$sending && !is_string($_POST['email']??null))
            || !is_string($_POST['_wpnonce']??null)
            || !wp_verify_nonce(wp_unslash($_POST['_wpnonce']),self::scope($action,$fields,$cursor))) {
            wp_die(esc_html__('Permission denied.','yt-news'),'',['response'=>403]);
            exit;
        }
        if ($sending && ((int)$fields['issued']>time() || time()-(int)$fields['issued']>self::LIFETIME)) {
            self::conflict(__('This review expired. Check delivery readiness and review the recipient again.','yt-news'),$fields,$cursor);
        }
        $decision=$this->approvals->history($fields['campaign']);
        $single=new NewsletterSingle($this->approvals);
        if (!is_array($decision) || !hash_equals($decision['digest'],$fields['digest']) || $single->status($decision)!=='available') {
            self::conflict(__('Reopen the saved mailing to check its approval and delivery status.','yt-news'),$fields,$cursor);
        }
        return [$single,$decision,$fields,$cursor];
    }

    public function review(): never
    {
        [$single,$decision,$fields,$cursor]=$this->submitted(self::REVIEW);
        $this->confirmRecipient($decision,wp_unslash($_POST['email']),$cursor);
    }

    /** Shared by the guided and advanced paths. This still requires a separate signed send POST. */
    public function confirmRecipient(array $decision,#[\SensitiveParameter] string $email,array $cursor): never
    {
        $fields=['campaign'=>$decision['campaign'],'digest'=>$decision['digest']];
        $request=wp_generate_uuid4();
        $issued=time();
        $review=(new NewsletterSingle($this->approvals))->review($decision,$email,$request,$issued);
        if (!$review) {
            self::conflict(__('The final check failed. Reopen the mailing to check the address, consent and email settings. Nothing was sent.','yt-news'),$fields,$cursor);
        }
        $fields+=['request'=>$request,'issued'=>(string)$issued,'binding'=>$review['binding']];
        self::confirmation($review,$fields,$cursor);
        exit;
    }

    public function send(): never
    {
        [$single,$decision,$fields,$cursor]=$this->submitted(self::SEND);
        $status=$single->deliver($decision,$fields['request'],(int)$fields['issued'],$fields['binding']);
        if (!in_array($status,['accepted','rejected','pending','uncertain','blocked','stopped'],true)
            || !wp_safe_redirect(CampaignAdmin::reviewUrl($fields['campaign'],$cursor).'#yt-news-single-delivery',303)) {
            self::conflict(__('Reopen the saved mailing to check its approval and delivery status.','yt-news'),$fields,$cursor);
        }
        exit;
    }

    /** No admin chrome, external resources, recipient in a URL or hidden copy of the address. */
    private static function confirmation(#[\SensitiveParameter] array $review,array $fields,array $cursor): void
    {
        header('Content-Type: text/html; charset=UTF-8');
        header('X-Frame-Options: DENY');
        header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; frame-ancestors 'none'; base-uri 'none'; form-action 'self'");
        $title=esc_html__('Review delivery to one subscriber','yt-news');
        $expires=wp_date('j M Y, H:i:s \U\T\CP',(int)$fields['issued']+self::LIFETIME,wp_timezone());
        echo '<!doctype html><html '.get_language_attributes().'><head><meta charset="utf-8">'
            .'<meta name="viewport" content="width=device-width,initial-scale=1"><title>'.$title.' · YT News</title>';
        self::styles();
        echo '</head><body><main><strong>YT News</strong><h1>'.$title.'</h1>'
            .'<p class="warning">'.esc_html__('This sends the approved newsletter with personal unsubscribe links. You cannot recall a copy once the mail service accepts it.','yt-news').'</p><dl>';
        foreach ([
            [__('Recipient','yt-news'),$review['email']],
            [__('Subject','yt-news'),$review['subject']],
            [__('From','yt-news'),$review['sender'].' <'.$review['from'].'>'],
            [__('Reply to','yt-news'),$review['reply']],
            [__('Delivery method','yt-news'),$review['method']],
        ] as [$label,$value]) {
            echo '<dt>'.esc_html($label).'</dt><dd><bdi>'.NewsletterPreview::literal($value).'</bdi></dd>';
        }
        echo '</dl><p>'.sprintf(esc_html__('This review expires at %s. YT News checks consent and delivery readiness again before sending.','yt-news'),esc_html($expires)).'</p>';
        self::openForm(self::SEND,$fields,$cursor);
        echo '<label><input type="checkbox" name="ack" value="yes" required><span>'
            .esc_html__('I checked the address and want to send the real newsletter to this one subscriber now.','yt-news').'</span></label>'
            .'<div><button type="submit">'.esc_html__('Send newsletter to one subscriber','yt-news').'</button>'
            .'<a href="'.esc_url(CampaignAdmin::reviewUrl($fields['campaign'],$cursor).'#yt-news-guided').'">'
            .esc_html__('Back without sending','yt-news').'</a></div></form>';
        if (class_exists(NewsletterDispatchAdmin::class)) {
            NewsletterDispatchAdmin::scheduleForm($fields,$cursor,1);
        }
        echo '</main></body></html>';
    }

    public static function styles(): void
    {
        echo <<<'CSS'
<style>
*{box-sizing:border-box}
body{margin:0;background:#f0f0f1;color:#1d2327;font:16px/1.5 system-ui,sans-serif}
main{max-width:44rem;margin:4vh auto;padding:clamp(16px,5vw,36px);background:white;border:1px solid #c3c4c7;overflow-wrap:anywhere}
main>strong{color:#50575e;font-size:14px}
h1{font-size:1.5rem;line-height:1.25;margin:.25em 0 1em}
.warning{padding:12px 16px;background:#fcf9e8;border-inline-start:4px solid #dba617}
dl{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,2fr);gap:12px;padding-block:12px}
dt{color:#50575e}
dd{margin:0;font-weight:600;white-space:pre-wrap}
label,form div{display:flex;align-items:baseline;gap:12px}
label{border-top:1px solid #dcdcde;padding-block:20px;cursor:pointer}
input{margin:0;width:20px;height:20px;flex:none;position:relative;top:4px}
form div{flex-wrap:wrap;align-items:center}
button,a{font:inherit;padding:10px 14px;min-height:44px;text-align:center;cursor:pointer}
button{background:#135e96;color:#fff;border:0;border-radius:3px;font-weight:600}
a{color:#135e96}
button:hover{background:#0a4b78}
.ytn-dispatch{margin-top:24px;border-top:1px solid #c3c4c7}
.ytn-dispatch summary{padding:16px 0;color:#135e96;font-weight:600;cursor:pointer}
.ytn-dispatch p{margin-top:0}
.ytn-dispatch label[for]{display:block;border:0;font-weight:600;padding:0 0 4px}
.ytn-dispatch select,.ytn-dispatch input[type=datetime-local]{display:block;position:static;width:100%;min-width:0;max-width:100%;height:auto;min-height:44px;margin:0 0 16px;padding:8px;border:1px solid #646970;border-radius:3px;font:inherit;background:#fff;color:#1d2327}
:focus-visible{outline:3px solid #2271b1;outline-offset:3px}
@media(max-width:36rem){main{margin:0;border:0}dl{display:block;padding:0}dt{margin-top:12px}button,a{width:100%}}
</style>
CSS;
    }
}
