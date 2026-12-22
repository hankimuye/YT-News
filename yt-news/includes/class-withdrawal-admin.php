<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/** A subscriber who has lost the email can request assistance from the website owner. */
final class WithdrawalAdmin
{
    private const ACTION = 'yt_news_review_unsubscribe';

    public function __construct(private Withdrawal $service,private WithdrawalPage $page) {}

    public function register(): void
    {
        add_action('admin_post_'.self::ACTION,[$this,'review']);
    }

    private static function signature(string $id,int $list): string
    {
        return self::ACTION.'|'.get_current_blog_id().'|'.$id.'|'.$list;
    }

    public static function button(string $id,int $list): void
    {
        echo '<form method="post" id="yt-news-unsubscribe-'.$list.'" action="'.esc_url(admin_url('admin-post.php')).'">';
        foreach (['action'=>self::ACTION,'subscriber'=>$id,'list'=>(string)$list,
            '_wpnonce'=>wp_create_nonce(self::signature($id,$list))] as $name=>$value) {
            echo '<input type="hidden" name="'.esc_attr($name).'" value="'.esc_attr($value).'">';
        }
        echo '<button type="submit" class="button button-secondary button-small">'.esc_html__('Unsubscribe options','yt-news').'</button></form>';
    }

    /** The first step can only display the scope choices, even if a POST includes a scope. */
    public function review(): never
    {
        $fields=wp_unslash($_POST);
        $id=$fields['subscriber']??null;
        $list=$fields['list']??null;
        if (($_SERVER['REQUEST_METHOD']??'')==='POST' && Withdrawal::canAssist() && count($fields)===4
            && ($fields['action']??'')===self::ACTION && is_string($id) && Subscribers::valid_id($id)
            && is_string($list) && (int)$list>0 && (string)(int)$list===$list && is_string($fields['_wpnonce']??null)
            && wp_verify_nonce($fields['_wpnonce'],self::signature($id,(int)$list))) {
            $token=$this->service->operatorToken($id,(int)$list);
            if ($token!=='') { $this->page->reviewForAdmin($token); }
        }
        wp_die(esc_html__('Reopen the subscriber to review the unsubscribe options.','yt-news'),'', ['response'=>403]);
    }
}
