<?php
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/** Named access boundaries. This increment preserves the existing effective grants. */
final class Access
{
    const SETUP='yt_news_setup_site';
    const CONSENT='yt_news_review_consent';
    const PRIVACY='yt_news_manage_privacy';
    const ACTIVITY='yt_news_view_activity';
    const AUDIENCE=Foundation::CAP;

    public static function register(): void {
        add_filter('map_meta_cap',[self::class,'map'],10,4);
    }

    /** Map each sensitive group to existing WordPress primitives; no new roles or user grants. */
    public static function map(array $caps,string $cap,int $user_id,array $args): array {
        if(!in_array($cap,[self::SETUP,self::CONSENT,self::PRIVACY,self::ACTIVITY],true)){return $caps;}
        if($user_id<1||is_multisite()){return ['do_not_allow'];}
        if($cap===self::SETUP){return ['manage_options'];}
        return ['manage_options',Foundation::CAP];
    }

    public static function can(string $cap): bool {
        return in_array($cap,[self::SETUP,self::CONSENT,self::PRIVACY,self::ACTIVITY,self::AUDIENCE],true)&&current_user_can($cap);
    }
}
