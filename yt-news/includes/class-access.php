<?php
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/** Site-local WordPress capabilities. No automatic delegation or role management. */
final class Access
{
    const NEWSLETTERS='yt_news_edit_newsletters';
    const TEST='yt_news_test_transport';
    const PREPARE='yt_news_prepare_campaigns';
    const CONTROL='yt_news_control_campaigns';
    const OPERATE='yt_news_operate_delivery';
    const SECRETS='yt_news_manage_transport_secrets';
    const SETUP='yt_news_setup_site';
    const CONSENT='yt_news_review_consent';
    const PRIVACY='yt_news_manage_privacy';
    const ACTIVITY='yt_news_view_activity';
    const AUDIENCE=Foundation::CAP;
    const OVERVIEW='yt_news_dashboard';
    const STATUS='yt_news_read_status';

    public static function register(): void {
        add_filter('map_meta_cap',[self::class,'map'],10,4);
    }

    /** Return primitive requirements. WordPress checks the returned capabilities. */
    public static function map(array $caps,string $cap,int $user_id,array $args): array {
        if(!in_array($cap,[self::NEWSLETTERS,self::TEST,self::PREPARE,self::CONTROL,self::OPERATE,self::SECRETS,self::SETUP,self::CONSENT,self::PRIVACY,self::ACTIVITY,self::AUDIENCE,self::OVERVIEW,self::STATUS],true)){return $caps;}
        if($user_id<1||is_multisite()){return ['do_not_allow'];}
        if($cap===self::NEWSLETTERS||$cap===self::TEST){
            if(user_can($user_id,'manage_options')){return ['read','manage_options','edit_theme_options'];}
            $needs=['read','edit_theme_options',self::NEWSLETTERS];
            if($cap===self::TEST){$needs[]=self::TEST;}
            return $needs;
        }
        if($cap===self::PREPARE){return user_can($user_id,'manage_options')?['read','manage_options']:['read',self::PREPARE];}
        if($cap===self::CONTROL){
            return user_can($user_id,'manage_options')?['read','manage_options']:['read',self::PREPARE,self::CONTROL];
        }
        if($cap===self::OPERATE){
            return user_can($user_id,'manage_options')?['read','manage_options']:['read',self::PREPARE,self::CONTROL,self::OPERATE];
        }
        if($cap===self::SECRETS){
            $user=get_userdata($user_id);
            return $user && in_array('administrator',$user->roles,true)
                ? ['manage_options'] : ['manage_options',self::SECRETS];
        }
        if($cap===self::SETUP){return ['manage_options'];}
        if($cap===self::AUDIENCE){return ['read',self::AUDIENCE];}
        if($cap===self::STATUS){return ['read',self::STATUS];}
        $admin=user_can($user_id,'manage_options');
        // Status-only and activity-only users need not receive audience access.
        if($cap===self::OVERVIEW){
            if($admin){return ['manage_options'];}
            if(user_can($user_id,self::NEWSLETTERS)||user_can($user_id,self::PREPARE)||user_can($user_id,self::AUDIENCE)||user_can($user_id,self::ACTIVITY)||user_can($user_id,self::STATUS)){return ['read'];}
            return ['do_not_allow'];
        }
        // Keep existing administrators' access without requiring a new stored grant.
        if($admin&&user_can($user_id,self::AUDIENCE)){return ['manage_options',self::AUDIENCE];}
        if($cap===self::ACTIVITY){return ['read',self::ACTIVITY];}
        // Consent and privacy use existing audience services, so also require audience access.
        return ['read',self::AUDIENCE,$cap];
    }

    public static function can(string $cap): bool {
        return in_array($cap,[self::NEWSLETTERS,self::TEST,self::PREPARE,self::CONTROL,self::OPERATE,self::SECRETS,self::SETUP,self::CONSENT,self::PRIVACY,self::ACTIVITY,self::AUDIENCE,self::OVERVIEW,self::STATUS],true)&&current_user_can($cap);
    }
}
