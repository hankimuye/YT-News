<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

require_once __DIR__ . '/class-newsletter-languages.php';

/** Review and approve one requested confirmation. Never accept a recipient from the browser. */
final class OptInAdmin
{
    private const ACTION='yt_news_opt_in';

    public function __construct(private OptIn $service) {}

    public function register(): void
    {
        add_action('admin_post_'.self::ACTION,[$this,'handle']);
    }

    public static function states(string $id): array
    {
        global $wpdb;
        return (new OptIn($wpdb))->statuses($id);
    }

    public static function label(string $state): string
    {
        return match ($state) {
            'confirmed'=>__('Confirmed','yt-news'),
            'queued'=>__('Form request awaiting review','yt-news'),
            'form_closed'=>__('New signup required','yt-news'),
            'awaiting'=>__('Awaiting confirmation','yt-news'),
            'expired'=>__('Link expired','yt-news'),
            'failed'=>__('Confirmation failed','yt-news'),
            default=>__('Delivery uncertain','yt-news'),
        };
    }

    private static function url(string $id): string
    {
        return add_query_arg(['page'=>'yt-news-subscribers','subscriber'=>$id],admin_url('admin.php'));
    }

    private static function redirect(string $id,string $code): never
    {
        wp_safe_redirect(add_query_arg('optin',$code,self::url($id)),303);
        exit;
    }

    private static function signature(array $fields): string
    {
        ksort($fields);
        return self::ACTION.'|'.hash('sha256',serialize($fields));
    }

    private static function start(string $name,array $fields): void
    {
        echo '<form method="post" id="'.esc_attr($name).'" action="'.esc_url(admin_url('admin-post.php')).'" autocomplete="off">';
        $fields['action']=self::ACTION;
        $fields['_wpnonce']=wp_create_nonce(self::signature($fields));
        foreach ($fields as $key=>$value) {
            echo '<input type="hidden" name="'.esc_attr($key).'" value="'.NewsletterPreview::literal($value).'">';
        }
    }

    private static function feedback(): void
    {
        $code=isset($_GET['optin']) && is_string($_GET['optin']) ? sanitize_key($_GET['optin']) : '';
        $message=match ($code) {
            'ready'=>__('Confirmation storage is ready. No email was sent.','yt-news'),
            'accepted'=>__('The mail service accepted one confirmation email. The recipient still needs to confirm.','yt-news'),
            'uncertain'=>__('Delivery is uncertain. Check the inbox and mail logs before requesting another link.','yt-news'),
            'repeated'=>__('This approval was already used. No second email was sent.','yt-news'),
            'limited'=>__('Wait 15 minutes between requests for one list. Each address can receive up to three requests in 24 hours across all lists. Site limits also apply.','yt-news'),
            'delivery_limit','delivery_unavailable'=>DeliverySettings::deliveryNotice($code),
            'expired'=>__('The review expired. Start a new review.','yt-news'),
            'changed'=>__('The recipient, list, consent notice or mail settings changed. Review the current details.','yt-news'),
            'unavailable'=>__('Check the sender and delivery settings. A confirmation needs a valid address, a current notice and a supported mail method.','yt-news'),
            'blocked','rejected'=>__('The confirmation could not be sent. Check the subscriber and mail settings before trying again.','yt-news'),
            default=>'',
        };
        if ($message!=='') {
            echo '<div role="status" class="notice inline '.(in_array($code,['ready','accepted'],true)?'notice-success':'notice-warning').'"><p>'.esc_html($message).'</p></div>';
        }
    }

    public static function panel(array $data,array $states): void
    {
        global $wpdb;
        if (!OptIn::allowed()) { return; }
        $pending=array_filter($data['members'],static fn($m)=>
            $m['membership']==='pending' && $m['list_status']==='active' && ($states[$m['list_id']]??'')!=='confirmed');
        self::feedback();
        if (!$pending) { return; }
        $id=$data['row']['id'];
        echo '<section class="ytn-card"><h2>'.esc_html__('Confirm a subscription','yt-news').'</h2>';
        $ready=(new OptIn($wpdb))->readiness();
        if ($ready==='setup') {
            echo '<p>'.esc_html__('Set up consent records and request limits once for this site. This sends no mail.','yt-news').'</p>';
            self::start('yt-news-opt-in-setup',['subscriber'=>$id,'step'=>'setup']);
            submit_button(__('Set up confirmations','yt-news'),'secondary','submit',false);
            echo '</form>';
        } elseif ($ready!=='ready') {
            echo '<p>'.esc_html__('Confirmations need HTTPS, sodium, working consent storage and no restore hold. Check Tools and Diagnostics.','yt-news').'</p>';
        } elseif (VisitorContact::status()!=='ready') {
            echo '<p><a href="'.esc_url(admin_url('admin.php?page=yt-news-settings&section=contact')).'">'
                .esc_html__('Choose a published contact page before requesting confirmation.','yt-news').'</a></p>';
        } else {
            echo '<p>'.esc_html__('Only send a link when the person asked to join that list. First review the sender, recipient and consent notice.','yt-news').'</p>';
            foreach ($pending as $member) {
                $list=(string)$member['list_id'];
                $state=$states[$list]??'';
                echo '<details'.(count($pending)===1 && !$state?' open':'').'><summary>'.esc_html($member['title']).'</summary>';
                if (!(int)$member['purpose_version']) {
                    echo '<p><a href="'.esc_url(add_query_arg(['page'=>'yt-news-lists','edit_list'=>$list],admin_url('admin.php'))).'">'
                        .esc_html__('Add a consent notice to this list.','yt-news').'</a></p></details>';
                    continue;
                }
                if ($state==='form_closed') {
                    echo '<p>'.esc_html__('The form request expired or the consent notice changed. Ask the visitor to submit the current form again.','yt-news').'</p></details>';
                    continue;
                }
                if ($state==='queued') {
                    echo '<p>'.esc_html__('No confirmation has been sent for this request. Check the email settings. The visitor can submit the form again, or you can send one confirmation below.','yt-news').'</p>';
                } elseif ($state) {
                    echo '<p><strong>'.esc_html(self::label($state)).'</strong></p><p>'
                        .esc_html__('A new request replaces the previous link. Wait at least 15 minutes and check the inbox first.','yt-news').'</p>';
                }
                self::start('yt-news-opt-in-'.$list,['subscriber'=>$id,'list'=>$list,'version'=>(string)$member['purpose_version'],
                    'issued'=>(string)time(),'request'=>wp_generate_uuid4(),'step'=>'review']);
                echo '<p><label>'.esc_html__('Sender name','yt-news').'<br><input type="text" name="sender" required maxlength="100" class="regular-text" value="'
                    .esc_attr(get_bloginfo('name')).'"></label></p><p><label>'.esc_html__('Sender email','yt-news')
                    .'<br><input type="email" name="from" required maxlength="254" class="regular-text" autocapitalize="none" spellcheck="false"></label></p>'
                    .'<button type="submit" class="button button-secondary">'.esc_html__('Review confirmation email','yt-news').'</button></form></details>';
            }
        }
        echo '</section>';
    }

    private static function denied(): never
    {
        wp_die(esc_html__('The confirmation request is invalid. Reopen the subscriber and try again.','yt-news'),'', ['response'=>403]);
    }

    public function handle(): never
    {
        if (($_SERVER['REQUEST_METHOD']??'')!=='POST' || !OptIn::allowed()) { self::denied(); }
        $fields=wp_unslash($_POST);
        foreach ($fields as $value) {
            if (!is_string($value) || strlen($value)>512) { self::denied(); }
        }
        $id=$fields['subscriber']??'';
        $nonce=$fields['_wpnonce']??'';
        $step=$fields['step']??'';
        unset($fields['_wpnonce']);
        if (($fields['action']??'')!==self::ACTION || !Subscribers::valid_id($id)) { self::denied(); }
        if ($step==='setup') {
            unset($fields['submit']);
            if (count($fields)!==3 || !wp_verify_nonce($nonce,self::signature($fields))) { self::denied(); }
            self::redirect($id,$this->service->setup()?'ready':'blocked');
        }
        if (!in_array($step,['review','send'],true)) { self::denied(); }
        if ($step==='send') {
            if (($fields['approve']??'')!=='yes') { self::denied(); }
            unset($fields['approve']);
        }
        $keys=['action','subscriber','list','version','issued','request','step','sender','from'];
        if ($step==='send') { $keys[]='binding'; }
        if (count($keys)!==count($fields) || array_diff($keys,array_keys($fields))) { self::denied(); }
        $signed=$fields;
        if ($step==='review') { unset($signed['sender'],$signed['from']); }
        if (!wp_verify_nonce($nonce,self::signature($signed)) || !wp_is_uuid($fields['request'],4)) { self::denied(); }
        foreach (['list','version','issued'] as $name) {
            if ((int)$fields[$name]<1 || (string)(int)$fields[$name]!==$fields[$name]) { self::denied(); }
        }
        $age=time()-(int)$fields['issued'];
        if ($age<0 || $age>=900) { self::redirect($id,'expired'); }
        if ($step==='send') { self::redirect($id,$this->service->send($fields)); }
        $review=$this->service->review($fields);
        if (!$review) { self::redirect($id,'unavailable'); }
        $fields['step']='send';
        $fields['binding']=$review['binding'];
        self::approval($fields,$review);
    }

    private static function approval(array $fields,array $review): never
    {
        nocache_headers();
        header('Cache-Control: no-store, private, max-age=0');
        header('Referrer-Policy: no-referrer');
        header('X-Frame-Options: DENY');
        header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
        header('Content-Type: text/html; charset=UTF-8');
        $route=$review['route'];
        $notice=$review['notice'];
        $title=esc_html__('Review confirmation email','yt-news');
        echo '<!doctype html><html lang="'.esc_attr(get_bloginfo('language')).'"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>'
            .$title.'</title><style>body{color:#1d2327;background:#f0f0f1;font:16px/1.5 system-ui,sans-serif;margin:0;padding:16px}main{background:white;border:1px solid #dcdcde;border-radius:6px;max-width:620px;margin:3vh auto;padding:clamp(16px,5vw,36px);overflow-wrap:anywhere}h1{font-size:1.55rem;line-height:1.25;margin:0 0 18px}dt{font-weight:600}dd{margin:0 0 12px}blockquote{white-space:pre-wrap;margin:8px 0 20px;background:#f6f7f7;padding:14px;border-left:3px solid #2271b1}a{color:#135e96}button{background:#2271b1;border:0;color:white;font:inherit;border-radius:4px;padding:10px 16px;cursor:pointer}form p{display:flex;align-items:center;gap:16px;flex-wrap:wrap}label{display:flex;gap:9px}input{flex:none;width:18px;height:18px}</style></head><body><main><h1>'
            .$title.'</h1><dl>';
        foreach ([
            __('Recipient','yt-news')=>$review['email'],
            __('Sender and reply address','yt-news')=>$route['sender'].' <'.$route['from'].'>',
            __('Delivery method','yt-news')=>$route['method'],
            __('Mailing list','yt-news')=>$notice['title'],
            __('Organization','yt-news')=>$notice['controller'],
            __('Consent notice version','yt-news')=>(string)$notice['version'],
        ] as $key=>$value) { echo '<dt>'.esc_html($key).'</dt><dd>'.NewsletterPreview::literal($value).'</dd>'; }
        echo '</dl><blockquote lang="'.esc_attr(NewsletterLanguages::tag($notice['locale'])).'">'.NewsletterPreview::literal($notice['notice']).'</blockquote><p>'
            .esc_html__('One email will contain a private link valid for 48 hours. The recipient must confirm on the website. Mail plugins may log the message.','yt-news').'</p>';
        self::start('yt-news-opt-in-approve',$fields);
        echo '<label><input type="checkbox" name="approve" value="yes" required>'
            .esc_html__('This person asked to join this list and I approve sending one confirmation email.','yt-news').'</label><p><button type="submit">'
            .esc_html__('Send confirmation email','yt-news').'</button><a href="'.esc_url(self::url($fields['subscriber'])).'">'
            .esc_html__('Cancel','yt-news').'</a></p></form></main></body></html>';
        exit;
    }
}
