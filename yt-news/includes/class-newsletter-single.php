<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/** One deliberate administrator submission per approved newsletter. No automatic caller or retry. */
final class NewsletterSingle
{
    private const LIFETIME=600;
    private static ?\Closure $permit=null;

    public function __construct(private NewsletterApprovals $approvals) {}

    public static function allowed(): bool
    {
        return is_admin() && is_ssl() && !is_multisite() && !wp_doing_cron() && !wp_doing_ajax()
            && !Foundation::retired() && in_array('administrator',wp_get_current_user()->roles,true)
            && Access::can(Access::SETUP) && Access::can(Access::TEST) && Access::can(Access::OPERATE)
            && Access::can(Access::PREPARE) && Access::can(Access::CONTROL)
            && Access::can(Access::AUDIENCE) && Access::can(Access::CONSENT);
    }

    public function status(array $decision): string
    {
        global $wpdb;
        if (!self::allowed() || !is_string($decision['campaign']??null)
            || !Campaigns::validId($decision['campaign'])) { return 'invalid'; }
        $old=$wpdb->suppress_errors(true);
        try {
            $record=NewsletterSingleRecord::read($wpdb,$decision);
            if ($record===null) { return 'invalid'; }
            return $record['status']??'available';
        } catch (\Throwable) { return 'invalid'; }
        finally { $wpdb->suppress_errors($old); }
    }

    private static function current(int $actor,int $issued): bool
    {
        $now=time();
        return $actor>0 && $issued>0 && $issued<=$now && $now-$issued<=self::LIFETIME
            && self::allowed() && NewsletterApprovals::canOperate() && get_current_user_id()===$actor;
    }

    /**
     * Rebuild the selection each time. The confirmation form carries an opaque, session-bound
     * choice. No posted address, stored test address or arbitrary queue ordinal is a destination.
     */
    private function context(array $receipt,string $request,int $issued,#[\SensitiveParameter] ?string $email,
        ?string $binding): ?array
    {
        global $wpdb;
        $actor=get_current_user_id();
        if (!self::current($actor,$issued) || !Campaigns::validId($request)
            || $this->status($receipt)!=='available' || !NewsletterApprovals::allowed()) { return null; }
        $campaign=$receipt['campaign'];
        $guard=RestoreGuard::status($wpdb);
        $auto=NewsletterWorker::view($campaign);
        $queue=$this->approvals->queue()->status($campaign);
        if ($guard['state']!=='open' || !in_array($auto['state'],['idle','paused'],true)
            || !is_array($queue) || $queue['simulated']!==$receipt['count']
            || $queue['attempted']!==$receipt['count']
            || !NewsletterReadiness::inspect($this->approvals,$receipt)['passed']
            || !($view=$this->approvals->singleView($receipt))
            || !($issuer=(new Withdrawal($wpdb))->newsletterLinks())) { return null; }

        $people=iterator_to_array($view['recipients']);
        unset($view['recipients']);
        if (count($people)!==$receipt['count']) { return null; }
        // The approved plan sorts by subscriber UUID, regardless of display order.
        ksort($people,SORT_STRING);
        $revision=$queue['revision'];
        $generation=$auto['generation'];
        $scope=[DB_NAME,$wpdb->prefix,get_current_blog_id(),home_url('/'),site_url('/'),$actor,wp_get_session_token(),
            $receipt,$view['digest'],$request,$issued,$guard,$generation,$revision,$issuer->binding()];
        $key=hash_hmac('sha256',serialize(['yt-news-single-choice-v1',$scope]),wp_salt('auth'),true);
        $position=0;
        $chosen=null;
        foreach ($people as $subscriber=>[$address,$titles]) {
            ++$position;
            $tag=hash_hmac('sha256',serialize([$position,$subscriber,$address,$titles]),$key);
            if ($binding!==null ? !hash_equals($tag,$binding) : $address!==$email) { continue; }
            if ($chosen!==null || !NewsletterProfile::mailAddress($address)) { return null; }
            $chosen=['email'=>$address,'position'=>$position,'binding'=>$tag];
        }
        if (!$chosen || !self::current($actor,$issued) || $this->status($receipt)!=='available'
            || RestoreGuard::status($wpdb)!==$guard || NewsletterWorker::view($campaign)!==$auto
            || $this->approvals->queue()->status($campaign)!==$queue
            || ($this->approvals->queue()->allowance()['wait']??null)!==0) { return null; }
        $view['states']=NewsletterApprovals::simulationStates();
        $route=$view['route']+['campaign'=>$campaign,'settings_revision'=>$view['settings_revision']];
        return $chosen+compact('actor','issued','request','receipt','view','guard','generation','revision','issuer','route');
    }

    public function review(array $decision,#[\SensitiveParameter] string $email,string $request,int $issued): ?array
    {
        try {
            $canonical=Subscribers::canonical($email);
            if (!is_string($canonical) || !NewsletterProfile::mailAddress($canonical)
                || !($plan=$this->context($decision,$request,$issued,$canonical,null))) { return null; }
            $profile=$plan['view']['parent']['artifact']->profile;
            $route=$plan['route'];
            return ['email'=>$plan['email'],'sender'=>$route['sender'],'from'=>$route['from'],'reply'=>$profile['reply'],
                'subject'=>$profile['subject'],'method'=>$route['label'],'binding'=>$plan['binding']];
        } catch (\Throwable) { return null; }
    }

    private static function owns($db,SuppressionKeys $keys,string $session,#[\SensitiveParameter] array $plan): bool
    {
        $state=NewsletterWorker::view($plan['receipt']['campaign']);
        return self::current($plan['actor'],$plan['issued'])
            && in_array($state['state'],['idle','paused'],true) && $state['generation']===$plan['generation']
            && RestoreGuard::status($db)===$plan['guard'] && RestoreGuard::openForQueue($db,$keys,$session)
            && RehearsalWorker::owns($db,$session) && $keys->ownsLock($session);
    }

    /**
     * The first transaction commits an intent and its slot. The second proves that this PHP
     * request still owns it and can build the same recipient's copy under fresh consent locks.
     * Neither database transaction spans a transport call.
     */
    private function prepare($db,SuppressionKeys $keys,string $session,#[\SensitiveParameter] array $plan,
        array $pending,bool $reserve): ?NewsletterMessage
    {
        $receipt=$plan['receipt'];
        if (!self::owns($db,$keys,$session,$plan)
            || !($issuer=(new Withdrawal($db))->newsletterLinks())
            || !hash_equals($issuer->binding(),$plan['issuer']->binding())
            || $db->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ')===false
            || $db->query('START TRANSACTION')===false) { return null; }
        $committed=false;
        try {
            $message=$this->approvals->lockedSingle($receipt,$plan['view'],$plan['revision'],$plan['position'],$keys,$issuer);
            if (!$message || !hash_equals($plan['email'],$message->to) || !self::owns($db,$keys,$session,$plan)) {
                return null;
            }
            if ($reserve && (DeliveryBudget::reserve($db,$session)!==0
                || !NewsletterSingleRecord::insert($db,$receipt,$pending,$keys,$session))) { return null; }
            if (NewsletterSingleRecord::read($db,$receipt,true)!==$pending || !self::owns($db,$keys,$session,$plan)
                || $db->query('COMMIT')===false) { return null; }
            $committed=true;
            return $message;
        } finally {
            if (!$committed) { $db->query('ROLLBACK'); }
        }
    }

    /** Give only the selected adapter a one-use final check for this exact copy. */
    public static function authorization(#[\SensitiveParameter] NewsletterMessage $message,array $route,string $request): ?\Closure
    {
        $permit=self::$permit;
        self::$permit=null;
        return $permit ? $permit($message,$route,$request) : null;
    }

    private function handoff($db,SuppressionKeys $keys,string $session,#[\SensitiveParameter] array $plan,
        array $pending,#[\SensitiveParameter] NewsletterMessage $message): string
    {
        $active=true;
        $attempted=$authorized=false;
        // WordPress plugins can change consent during sender inspection or phpmailer_init.
        // Re-lock after those hooks, immediately before transport. The first copy already
        // has valid private links. Rebuilding proves its audience and source are still current.
        $confirm=function() use ($message,$plan,$db,$keys,$session,$pending,&$active,&$attempted,&$authorized): bool {
            if (!$active || $attempted) { return false; }
            $attempted=true;
            $fresh=$this->prepare($db,$keys,$session,$plan,$pending,false);
            return $authorized=$fresh && $fresh->to===$message->to && $fresh->subject===$message->subject
                && $fresh->sender===$message->sender && $fresh->from===$message->from && $fresh->reply===$message->reply;
        };
        self::$permit=static function($copy,$route,$request) use ($message,$plan,$db,$keys,$session,$pending,$confirm) {
            if ($message!==$copy || $route!==$plan['route'] || $request!==$plan['request']
                || !self::owns($db,$keys,$session,$plan)
                || NewsletterSingleRecord::read($db,$plan['receipt'])!==$pending) { return null; }
            return $confirm;
        };
        try {
            $result=WordPressTrial::sendNewsletter($message,$plan['route'],$plan['request']);
            if ($attempted && !$authorized) { return 'stopped'; }
            return $result==='accepted' && !$authorized ? 'uncertain' : $result;
        } catch (\Throwable) {
            return $authorized ? 'uncertain' : 'stopped';
        } finally { $active=false; self::$permit=null; }
    }

    public function deliver(array $decision,string $request,int $issued,string $binding): string
    {
        global $wpdb;
        if (self::$permit || !doing_action('admin_post_yt_news_send_single') || ($_SERVER['REQUEST_METHOD']??'')!=='POST'
            || ($_POST['ack']??null)!=='yes' || !CampaignAudiencePlan::hex($binding)) { return 'invalid'; }
        $outcome='invalid';
        try {
            $plan=$this->context($decision,$request,$issued,null,$binding);
            if (!$plan) { return 'invalid'; }
            RehearsalWorker::forNewsletter($wpdb,function(string $session) use ($wpdb,$plan,$decision,&$outcome): bool {
                $keys=new SuppressionKeys($wpdb);
                if (!$keys->acquire()) { return false; }
                try {
                    $pending=['request'=>$plan['request'],'position'=>$plan['position'],'actor'=>$plan['actor'],
                        'started'=>time(),'status'=>'pending','finished'=>0];
                    $message=$this->prepare($wpdb,$keys,$session,$plan,$pending,true);
                    if (!$message) { return false; }
                    $outcome='pending';
                    $result=$this->handoff($wpdb,$keys,$session,$plan,$pending,$message);
                    if (RehearsalWorker::owns($wpdb,$session)
                        && NewsletterSingleRecord::finish($wpdb,$decision,$pending,$result,$keys,$session)) {
                        $outcome=$result;
                    }
                    return true;
                } finally { $keys->release(); }
            });
        } catch (\Throwable) { /* An interrupted submission remains sealed as pending. */ }
        return $outcome;
    }
}
