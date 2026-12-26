<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/** Confirmed, individual newsletter handoffs. One frozen choice per mailing. No background caller or retry. */
final class NewsletterSingle
{
    public const GROUP_LIMIT=CampaignAudiencePlan::MAX_RECIPIENTS;
    public const SHORT_GROUP=100;
    public const BATCH_LIMIT=5;
    private const LIFETIME=600;
    private const MAX_RUN=7200;
    private static ?\Closure $permit=null;

    public function __construct(private NewsletterApprovals $approvals) {}

    public static function validGroupBinding(string $binding): bool
    {
        if (strlen($binding)>self::GROUP_LIMIT*65-1) { return false; }
        $parts=explode('.',$binding);
        if (count($parts)<2 || count($parts)>self::GROUP_LIMIT) { return false; }
        foreach ($parts as $part) {
            if (!CampaignAudiencePlan::hex($part)) { return false; }
        }
        return count(array_unique($parts))===count($parts);
    }

    /** The signed state fixes the group. Review and delivery use the very same waiting indexes. */
    private static function batch(array $results): array
    {
        return array_slice(array_keys($results,'waiting',true),0,self::BATCH_LIMIT);
    }

    /** Only the server keeps the per-reader key. A submitted binding matches one exact result record. */
    private static function groupTag(string $readerKey,string $state): string
    {
        return hash_hmac('sha256',$state,$readerKey);
    }

    /**
     * Only a confirmed, advancing automatic run may outlive the review. A new review or a
     * manual POST always has ten minutes. Only the signed row can establish recent progress.
     * The binding also ties that exact row to the session, request and original issue time.
     */
    private static function deadline(int $issued,bool $run,array $row): int
    {
        if (!$run || !$row || count($row['positions'])<=self::SHORT_GROUP) { return $issued+self::LIFETIME; }
        return min($issued+self::MAX_RUN,max($issued,$row['finished'])+self::LIFETIME);
    }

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

    private static function current(int $actor,int $issued,int $deadline): bool
    {
        $now=time();
        return $actor>0 && $issued>0 && $issued<=$now && $now<=$deadline
            && self::allowed() && NewsletterApprovals::canOperate() && get_current_user_id()===$actor;
    }

    /**
     * Rebuild the selection each time. The confirmation form carries an opaque, session-bound
     * choice. No posted address, stored test address or arbitrary queue ordinal is a destination.
     */
    private function context(array $receipt,string $request,int $issued,#[\SensitiveParameter] ?array $emails,
        ?array $bindings,bool $group=false,bool $run=false): ?array
    {
        global $wpdb;
        $actor=get_current_user_id();
        if (!self::current($actor,$issued,$issued+($run?self::MAX_RUN:self::LIFETIME)) || !Campaigns::validId($request) || !NewsletterApprovals::allowed()
            || !Campaigns::validId($receipt['campaign'])) { return null; }
        $campaign=$receipt['campaign'];
        $before=NewsletterSingleRecord::read($wpdb,$receipt);
        if ($before===null || ($before && (!$group || $emails!==null || $before['actor']!==$actor
            || !NewsletterSingleRecord::resumable($before)))) { return null; }
        $deadline=self::deadline($issued,$run,$before);
        if (!self::current($actor,$issued,$deadline) || ($before && $before['finished']>time())) { return null; }
        $choices=$bindings??$emails??($before['positions']??[]);
        $count=count($choices);
        if (!array_is_list($choices) || ($group ? $count<2 || $count>self::GROUP_LIMIT : $count!==1)
            || count(array_unique($choices))!==$count || ($before && count($before['positions'])!==$count)) { return null; }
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
        $scope=$group ? ['yt-news-group-delivery-v18',$scope,self::BATCH_LIMIT,self::GROUP_LIMIT] : ['yt-news-single-choice-v1',$scope];
        $key=hash_hmac('sha256',serialize($scope),wp_salt('auth'),true);
        $position=0;
        $selected=[];
        // Hash the signed state once per batch, then bind each reader to the same digest.
        $state=$group ? hash('sha256',serialize($before),true) : '';
        $indexes=array_flip($choices);
        foreach ($people as $subscriber=>[$address,$titles]) {
            ++$position;
            $readerKey=hash_hmac('sha256',serialize([$position,$subscriber,$address,$titles]),$key);
            $tag=$group ? self::groupTag($readerKey,$state) : $readerKey;
            $lookup=$bindings!==null ? $tag : ($emails!==null ? $address : $position);
            $index=$indexes[$lookup]??null;
            if ($index===null || $choices[$index]!==$lookup) { continue; }
            if (isset($selected[$index]) || !NewsletterProfile::mailAddress($address)) { return null; }
            $selected[$index]=['email'=>$address,'position'=>$position,'binding'=>$tag];
            if ($group) { $selected[$index]['readerKey']=$readerKey; }
        }
        ksort($selected);
        if (count($selected)!==$count || count(array_unique(array_column($selected,'email')))!==$count
            || ($before && array_column($selected,'position')!==$before['positions'])
            || !self::current($actor,$issued,$deadline) || NewsletterSingleRecord::read($wpdb,$receipt)!==$before
            || RestoreGuard::status($wpdb)!==$guard || NewsletterWorker::view($campaign)!==$auto
            || $this->approvals->queue()->status($campaign)!==$queue
            || ($this->approvals->queue()->allowance()['wait']??null)!==0) { return null; }
        $view['states']=NewsletterApprovals::simulationStates();
        $route=$view['route']+['campaign'=>$campaign,'settings_revision'=>$view['settings_revision']];
        $chosen=$group ? compact('selected','before') : $selected[0];
        return $chosen+compact('actor','issued','deadline','request','receipt','view','guard','generation','revision','issuer','route');
    }

    /** Revalidate a private, unused review before granting a background send. */
    public function dispatchPlan(array $receipt,string $request,int $issued,string $binding): ?array
    {
        $group=self::validGroupBinding($binding);
        if ((!$group && !CampaignAudiencePlan::hex($binding)) || !self::allowed()) { return null; }
        $plan=$this->context($receipt,$request,$issued,null,explode('.',$binding),$group);
        if (!$plan || !empty($plan['before'])) { return null; }
        return ['positions'=>$group ? array_column($plan['selected'],'position') : [$plan['position']],
            'revision'=>$plan['revision'],'actor'=>$plan['actor'],'guard'=>$plan['guard'],
            'issuer'=>hash('sha256',$plan['issuer']->binding())];
    }

    public function review(array $decision,#[\SensitiveParameter] string $email,string $request,int $issued): ?array
    {
        try {
            $canonical=Subscribers::canonical($email);
            if (!is_string($canonical) || !NewsletterProfile::mailAddress($canonical)
                || !($plan=$this->context($decision,$request,$issued,[$canonical],null))) { return null; }
            $profile=$plan['view']['parent']['artifact']->profile;
            $route=$plan['route'];
            return ['email'=>$plan['email'],'sender'=>$route['sender'],'from'=>$route['from'],'reply'=>$profile['reply'],
                'subject'=>$profile['subject'],'method'=>$route['label'],'binding'=>$plan['binding']];
        } catch (\Throwable) { return null; }
    }

    private static function owns($db,SuppressionKeys $keys,string $session,#[\SensitiveParameter] array $plan): bool
    {
        $state=NewsletterWorker::view($plan['receipt']['campaign']);
        return self::current($plan['actor'],$plan['issued'],$plan['deadline'])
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
            if ($reserve) {
                if (DeliveryBudget::reserve($db,$session)!==0) { return null; }
                $stored=$pending['status']==='group'
                    ? NewsletterSingleRecord::reserveGroup($db,$receipt,$plan['before'],$pending,$keys,$session)
                    : NewsletterSingleRecord::insert($db,$receipt,$pending,$keys,$session);
                if (!$stored) { return null; }
            }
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
        if ($permit) { return $permit($message,$route,$request); }
        return class_exists(NewsletterDispatch::class,false)
            ? NewsletterDispatch::authorization($message,$route,$request) : null;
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
            $plan=$this->context($decision,$request,$issued,null,[$binding]);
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

    /** Null means review the exact unattempted remainder of an existing group. */
    public function reviewGroup(array $receipt,#[\SensitiveParameter] ?array $emails,string $request,int $issued): ?array
    {
        try {
            $plan=$this->context($receipt,$request,$issued,$emails,null,true);
            if (!$plan) { return null; }
            $profile=$plan['view']['parent']['artifact']->profile;
            $route=$plan['route'];
            $results=$plan['before']['results']??array_fill(0,count($plan['selected']),'waiting');
            return ['addresses'=>array_column($plan['selected'],'email'),
                'results'=>$results,'batch'=>self::batch($results),
                'binding'=>implode('.',array_column($plan['selected'],'binding')),
                'sender'=>$route['sender'],'from'=>$route['from'],'reply'=>$profile['reply'],
                'subject'=>$profile['subject'],'method'=>$route['label']];
        } catch (\Throwable) { return null; }
    }

    /**
     * Only an explicit group confirmation can enter this loop. Each copy needs its own
     * durable intent and its own slot. Do not continue past a non-acceptance or lost reply.
     */
    public function deliverGroup(array $receipt,string $request,int $issued,string $binding,bool $run=false): ?array
    {
        global $wpdb;
        if (self::$permit || !doing_action('admin_post_yt_news_send_group') || ($_SERVER['REQUEST_METHOD']??'')!=='POST'
            || ($_POST['ack']??null)!=='yes' || !self::validGroupBinding($binding)
            || $run!==isset($_POST['run']) || ($run && $_POST['run']!=='yes')) {
            return null;
        }
        $recorded=false;
        $last=null;
        $advance=false;
        try {
            $context=$this->context($receipt,$request,$issued,null,explode('.',$binding),true,$run);
            if (!$context) { return null; }
            $ok=RehearsalWorker::forNewsletter($wpdb,function(string $session) use (
                $wpdb,$context,$receipt,$run,&$recorded,&$last,&$advance
            ): bool {
                $keys=new SuppressionKeys($wpdb);
                if (!$keys->acquire()) { return false; }
                try {
                    $before=$context['before'];
                    $selected=$context['selected'];
                    $results=$before['results']??array_fill(0,count($selected),'waiting');
                    $batch=self::batch($results);
                    // Stop at a known limit without attempting the next person. The locked
                    // reservation below is still authoritative if another sender uses a slot.
                    if ($run) {
                        $window=DeliveryBudget::status($wpdb);
                        if (!$window || $window['wait']!==0) { return false; }
                        $slots=min(DeliveryBudget::minuteLimit()-$window['minute'],DeliveryBudget::hourLimit()-$window['hour']);
                        if ($slots<1) { return false; }
                        $batch=array_slice($batch,0,$slots);
                    }
                    $started=hrtime(true);
                    foreach ($batch as $index) {
                        $reader=$selected[$index];
                        if ($recorded && hrtime(true)-$started>=5e9) { $advance=true; break; }
                        $plan=$reader+$context;
                        $plan['before']=$before;
                        // Each adapter derives its own message ID from this per-reader UUID.
                        $plan['request']=wp_generate_uuid4();
                        $pending=$before ?: ['request'=>$context['request'],'positions'=>array_column($selected,'position'),
                            'actor'=>$context['actor'],'started'=>time(),'status'=>'group','finished'=>0,
                            'results'=>$results];
                        $pending['results'][$index]='pending';
                        $pending['finished']=0;
                        $message=$this->prepare($wpdb,$keys,$session,$plan,$pending,true);
                        if (!$message) { break; }
                        $recorded=true;
                        $last=$pending;
                        $result=$this->handoff($wpdb,$keys,$session,$plan,$pending,$message);
                        unset($message);
                        if (!RehearsalWorker::owns($wpdb,$session)) { break; }
                        $before=NewsletterSingleRecord::finishGroup($wpdb,$receipt,$pending,$result,$keys,$session);
                        if ($before) { $last=$before; }
                        if (!$before || $result!=='accepted') { break; }
                        $advance=$index===$batch[array_key_last($batch)];
                    }
                    return $recorded;
                } finally { $keys->release(); }
            });
            if (!$recorded || !$last) { return null; }
            $total=count($last['results']);
            $accepted=count(array_keys($last['results'],'accepted',true));
            $progress=compact('total','accepted')+['next'=>null,'wait'=>0,'status'=>$accepted===$total?'complete':'stopped'];
            if (!$run || !$ok || !NewsletterSingleRecord::resumable($last)) { return $progress; }
            $progress['status']='paused';
            if (!$advance || !self::current($context['actor'],$issued,$context['deadline'])
                || NewsletterSingleRecord::read($wpdb,$receipt)!==$last
                || RestoreGuard::status($wpdb)!==$context['guard']) { return $progress; }
            $wait=DeliveryBudget::status($wpdb)['wait']??null;
            if ($wait===null || time()+max(1,$wait+1)>=self::deadline($issued,$run,$last)) { return $progress; }
            // Rebind only to the exact result this request committed. Retain the original
            // session, selection, consent scope, sender, restore generation and issue time.
            $state=hash('sha256',serialize($last),true);
            $progress['next']=implode('.',array_map(
                static fn($reader)=>self::groupTag($reader['readerKey'],$state),$context['selected']));
            $progress['status']='more';
            $progress['wait']=$wait;
            return $progress;
        } catch (\Throwable) { return null; } // Never offer a continuation after an unknown outcome.
    }
}
