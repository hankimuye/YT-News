<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/**
 * One separately confirmed grant per mailing. The recurring event identifies its generation,
 * never a mailbox or a message. All state transitions share the manual delivery lock and key.
 */
final class NewsletterDispatch
{
    public const HOOK='yt_news_delivery_tick';
    private const INTERVAL='yt_news_dispatch_minute';
    private const EPOCH='yt_news_dispatch_epoch_v1';
    private const BATCH=20;
    private const DELAYS=[300,1800];
    private const FINAL=['accepted','skipped','rejected'];
    private static ?self $active=null;
    private ?\Closure $permit=null;
    private ?int $scopeMask=null;
    private array $row=[];
    private array $receipt=[];
    private NewsletterApprovals $service;
    private SuppressionKeys $keys;
    private int|float $started;

    private function __construct(private $db,private string $campaign,private string $session,private int $actor)
    {
        $this->service=self::service($db);
        $this->keys=new SuppressionKeys($db);
    }
    private function __clone() {}
    public function __serialize(): array { throw new \LogicException('A delivery grant cannot be serialized'); }

    private static function service($db): NewsletterApprovals
    {
        $foundation=new Foundation($db);
        $campaigns=new Campaigns($db,$foundation);
        return new NewsletterApprovals($db,$campaigns,new CampaignAudience($db,$foundation,$campaigns));
    }

    public static function register(): void
    {
        add_filter('cron_schedules',static function(array $schedules): array {
            $schedules[self::INTERVAL]=['interval'=>60,'display'=>__('YT News background delivery every minute','yt-news')];
            return $schedules;
        });
        add_action(self::HOOK,[self::class,'run'],10,3);
    }

    /** The signed row consists of a terminal prefix, one possible in-flight result and an untouched suffix. */
    public static function valid(array $receipt,array $row): bool
    {
        if (array_keys($row)!==['status','request','actor','started','finished','positions','results','revision',
            'issuer','scheduled','due','generation','guard','state','reason','attempts']
            || $row['status']!=='dispatch' || !is_string($row['request']) || !Campaigns::validId($row['request'])
            || !in_array($row['state'],['queued','paused','held','cancelled','complete'],true)
            || !in_array($row['reason'],['','retry','limit','manual','claim','stale','interrupted','blocked','uncertain'],true)
            || !is_int($row['attempts']) || $row['attempts']<0 || $row['attempts']>2
            || !is_array($row['positions']) || !array_is_list($row['positions']) || !$row['positions']
            || count($row['positions'])>NewsletterSingle::GROUP_LIMIT
            || !is_array($row['results']) || !array_is_list($row['results'])
            || count($row['positions'])!==count($row['results'])) { return false; }
        foreach (['revision','issuer','generation','guard'] as $key) {
            if (!CampaignAudiencePlan::hex($row[$key])) { return false; }
        }
        foreach (['actor','started','scheduled','due','finished'] as $key) {
            if (!is_int($row[$key]) || $row[$key]<1) { return false; }
        }
        if ($row['scheduled']<$row['started'] || $row['due']<$row['scheduled']
            || $row['finished']<$row['started']) { return false; }
        $seen=[];
        $next=null;
        foreach ($row['positions'] as $i=>$position) {
            if (!is_int($position) || $position<1 || $position>$receipt['count'] || isset($seen[$position])) { return false; }
            $seen[$position]=true;
            $result=$row['results'][$i];
            if ($next!==null) {
                if ($result!=='waiting') { return false; }
            } elseif (!in_array($result,self::FINAL,true)) {
                if (!in_array($result,['waiting','pending','transient','uncertain','stopped','blocked'],true)) { return false; }
                $next=$result;
            }
        }
        if ($next==='pending' && ($row['state']!=='queued' || $row['reason']!=='claim')) { return false; }
        if ($next==='transient' && !$row['attempts']) { return false; }
        if ($row['state']==='held') { return in_array($next,['uncertain','stopped','blocked'],true); }
        if ($next===null) { return $row['state']==='complete'; }
        return $row['state']!=='complete' && in_array($next,['waiting','pending','transient'],true);
    }

    /** Replacing the activation epoch also invalidates a late, copied or already rescheduled event. */
    private static function guard($db): ?string
    {
        $revision=RestoreGuard::automatic($db);
        $epoch=get_option(self::EPOCH,'');
        if (!$revision || ($epoch!=='' && !CampaignAudiencePlan::hex($epoch))) { return null; }
        return hash('sha256',serialize([self::HOOK,$revision,$epoch,home_url('/'),site_url('/')]));
    }

    private static function disarm(): bool
    {
        $epoch=bin2hex(random_bytes(32));
        $ok=update_option(self::EPOCH,$epoch,false);
        return is_int(wp_unschedule_hook(self::HOOK,true)) && $ok && get_option(self::EPOCH,'')===$epoch;
    }

    public static function deactivate(): void { self::disarm(); }
    public static function disarmForRestore(): bool { return RestoreGuard::canManage() && self::disarm(); }

    private static function args(string $campaign,array $row): array
    {
        return [$campaign,$row['generation'],$row['actor']];
    }

    public static function scheduled(string $campaign,array $row): bool
    {
        $args=self::args($campaign,$row);
        $event=wp_get_scheduled_event(self::HOOK,$args);
        return $event && $event->args===$args && $event->schedule===self::INTERVAL
            && ($event->interval??null)===60 && ($event->timestamp??0)>0;
    }

    private static function clear(string $campaign,array $row): void
    {
        wp_clear_scheduled_hook(self::HOOK,self::args($campaign,$row),true);
    }

    /** Establish the wake-up first. It is powerless until the signed state has been committed. */
    private static function arm($db,string $session,SuppressionKeys $keys,array $receipt,array $old,array $row): bool
    {
        $campaign=$receipt['campaign'];
        $armed=false;
        try {
            if (wp_schedule_event($row['due'],self::INTERVAL,self::HOOK,self::args($campaign,$row),true)!==true
                || !self::scheduled($campaign,$row) || !NewsletterSingle::allowed()
                || get_current_user_id()!==$row['actor'] || !NewsletterApprovals::canOperate()
                || self::guard($db)!==$row['guard'] || !NewsletterWorker::manualAllowed($db,$campaign)
                || self::service($db)->history($campaign)!==$receipt) { return false; }
            $armed=NewsletterSingleRecord::dispatch($db,$receipt,$old,$row,$keys,$session);
            return $armed;
        } finally {
            if (!$armed) { self::clear($campaign,$row); }
        }
    }

    public static function schedule(array $receipt,string $request,int $issued,string $binding,int $due): bool
    {
        global $wpdb;
        if (!NewsletterSingle::allowed() || !NewsletterApprovals::canOperate()
            || ($due!==0 && $due<=time()) || !RestoreGuard::open($wpdb)) { return false; }
        return RehearsalWorker::forNewsletter($wpdb,static function(string $session) use (
            $wpdb,$receipt,$request,$issued,$binding,$due
        ): bool {
            $service=self::service($wpdb);
            if ($service->history($receipt['campaign'])!==$receipt) { return false; }
            $plan=(new NewsletterSingle($service))->dispatchPlan($receipt,$request,$issued,$binding);
            if (!$plan || RestoreGuard::status($wpdb)!==$plan['guard'] || !RestoreGuard::enroll($wpdb,$session)) { return false; }
            $keys=new SuppressionKeys($wpdb);
            if (!$keys->acquire()) { return false; }
            try {
                $now=time();
                $guard=self::guard($wpdb);
                if (!$guard || ($due!==0 && $due<=$now) || $now-$issued>600) { return false; }
                $due=$due?:$now+1;
                $row=['status'=>'dispatch','request'=>$request,'actor'=>$plan['actor'],'started'=>$now,'finished'=>$now,
                    'positions'=>$plan['positions'],'results'=>array_fill(0,count($plan['positions']),'waiting'),
                    'revision'=>$plan['revision'],'issuer'=>$plan['issuer'],'scheduled'=>$due,'due'=>$due,
                    'generation'=>bin2hex(random_bytes(32)),'guard'=>$guard,'state'=>'queued','reason'=>'','attempts'=>0];
                return self::arm($wpdb,$session,$keys,$receipt,[],$row);
            } finally { $keys->release(); }
        });
    }

    public static function control(array $receipt,string $generation,string $operation): bool
    {
        global $wpdb;
        if (!NewsletterSingle::allowed() || !in_array($operation,['pause','resume','cancel'],true)
            || !CampaignAudiencePlan::hex($generation) || !RestoreGuard::open($wpdb)) { return false; }
        return RehearsalWorker::forNewsletter($wpdb,static function(string $session) use (
            $wpdb,$receipt,$generation,$operation
        ): bool {
            $id=$receipt['campaign'];
            $keys=new SuppressionKeys($wpdb);
            if (!$keys->acquire()) { return false; }
            try {
                $old=NewsletterSingleRecord::read($wpdb,$receipt);
                if (($old['status']??'')!=='dispatch' || $old['generation']!==$generation
                    || !in_array($old['state'],['queued','paused'],true) || !NewsletterSingle::allowed()
                    || self::service($wpdb)->history($id)!==$receipt) { return false; }
                $row=$old;
                $row['generation']=bin2hex(random_bytes(32));
                $row['finished']=time();
                if ($operation==='resume') {
                    $guard=self::guard($wpdb);
                    if ($old['state']!=='paused' || !$guard || $old['actor']!==get_current_user_id()) { return false; }
                    $row['guard']=$guard;
                    $row['state']='queued';
                    $row['reason']=$row['attempts']?'retry':'';
                    $row['due']=max($old['due'],time()+1);
                    return self::arm($wpdb,$session,$keys,$receipt,$old,$row);
                }
                if ($operation==='pause' && $old['state']!=='queued') { return false; }
                $row['state']=$operation==='pause'?'paused':'cancelled';
                $row['reason']='manual';
                // If the previous process died during transport, preserve the reservation permanently.
                $pending=array_search('pending',$row['results'],true);
                if ($pending!==false) {
                    $row['results'][$pending]='uncertain';
                    $row['state']='held';
                    $row['reason']='uncertain';
                }
                if (!NewsletterSingleRecord::dispatch($wpdb,$receipt,$old,$row,$keys,$session)) { return false; }
                self::clear($id,$old);
                return true;
            } finally { $keys->release(); }
        },3);
    }

    public function operator(): int { return $this->actor; }

    /** Never switch the current user or extend an administrator's session to cron. */
    public function permits(string $campaign=''): bool
    {
        global $wpdb;
        if (self::$active!==$this || $wpdb!==$this->db || !wp_doing_cron() || !doing_action(self::HOOK)
            || get_current_user_id()!==0 || !is_ssl() || is_multisite() || Foundation::retired()
            || ($campaign!=='' && $campaign!==$this->campaign)) { return false; }
        $user=get_userdata($this->actor);
        if (!$user || !in_array('administrator',$user->roles,true)) { return false; }
        foreach ([Access::SETUP,Access::TEST,Access::PREPARE,Access::CONTROL,Access::OPERATE,Access::AUDIENCE,Access::CONSENT] as $cap) {
            if (!user_can($this->actor,$cap)) { return false; }
        }
        return true;
    }

    public function owns($db,string $session,int $actor): bool
    {
        return $db===$this->db && $session===$this->session && $actor===$this->actor && $this->row
            && $this->row['state']==='queued' && $this->row['reason']==='claim'
            && $this->permits() && RehearsalWorker::owns($db,$session) && $this->keys->ownsLock($session)
            && self::guard($db)===$this->row['guard'] && RestoreGuard::openForQueue($db,$this->keys,$session)
            && NewsletterSingleRecord::read($db,$this->receipt,true)===$this->row;
    }

    private function save(array $row): bool
    {
        $row['finished']=time();
        if (!NewsletterSingleRecord::dispatch($this->db,$this->receipt,$this->row,$row,$this->keys,$this->session)) {
            return false;
        }
        $this->row=$row;
        return true;
    }

    private function stop(string $state,string $reason): bool
    {
        $row=$this->row;
        $pending=array_search('pending',$row['results'],true);
        if ($pending!==false) {
            $row['results'][$pending]='uncertain';
            $state='held';
            $reason='uncertain';
        }
        $row['state']=$state;
        $row['reason']=$reason;
        $ok=$this->save($row);
        if ($ok) { self::clear($this->campaign,$row); }
        return $ok;
    }

    /** Reserve the slot and pending intent atomically. The second check follows all mailer hooks. */
    private function prepare(array $view,$issuer,int $index,bool $reserve): NewsletterMessage|string|null
    {
        $db=$this->db;
        if ($reserve) { $this->scopeMask=null; }
        if (!$this->owns($db,$this->session,$this->actor)) { return null; }
        $fresh=(new Withdrawal($db))->newsletterLinks($this);
        if (!$fresh || !hash_equals($issuer->binding(),$fresh->binding())
            || $db->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ')===false
            || $db->query('START TRANSACTION')===false) { return null; }
        $committed=false;
        try {
            $copy=$this->service->lockedSingle($this->receipt,$view,$this->row['revision'],
                $this->row['positions'][$index],$this->keys,$fresh,$this,$this->scopeMask);
            if (!$this->owns($db,$this->session,$this->actor)) { return null; }
            if ($copy==='skipped') { return 'skipped'; }
            if (!$copy instanceof NewsletterMessage) { return null; }
            $row=$this->row;
            if ($reserve) {
                $slot=DeliveryBudget::reserve($db,$this->session);
                if ($slot!==0) { return $slot>0?'limit':null; }
                $row['results'][$index]='pending';
                if (!NewsletterSingleRecord::dispatch($db,$this->receipt,$this->row,$row,$this->keys,$this->session)) { return null; }
            } elseif ($row['results'][$index]!=='pending') { return null; }
            if (!RehearsalWorker::owns($db,$this->session) || !$this->keys->ownsLock($this->session)
                || $db->query('COMMIT')===false) { return null; }
            $committed=true;
            $this->row=$row;
            return $copy;
        } finally {
            if (!$committed) { $db->query('ROLLBACK'); }
        }
    }

    /** Only the exact envelope passed to the selected adapter can consume this callback once. */
    public static function authorization(NewsletterMessage $message,array $route,string $request): ?\Closure
    {
        $worker=self::$active;
        if (!$worker || !$worker->permit) { return null; }
        $permit=$worker->permit;
        $worker->permit=null;
        return $permit($message,$route,$request);
    }

    private function handoff(#[\SensitiveParameter] NewsletterMessage $copy,array $view,$issuer,int $index): string
    {
        $route=$view['route']+['campaign'=>$this->campaign,'settings_revision'=>$view['settings_revision']];
        // Keep one stable message identity for the original position across proven negative replies.
        $id=hash('sha256',$this->row['request'].'|'.$this->row['positions'][$index]);
        $request=substr($id,0,8).'-'.substr($id,8,4).'-4'.substr($id,13,3).'-8'.substr($id,17,3).'-'.substr($id,20,12);
        $attempted=$authorized=$skipped=false;
        $active=true;
        $final=function() use ($copy,$view,$issuer,$index,&$attempted,&$authorized,&$skipped,&$active): bool {
            if (!$active || $attempted) { return false; }
            $attempted=true;
            $fresh=$this->prepare($view,$issuer,$index,false);
            $skipped=$fresh==='skipped';
            return $authorized=$fresh instanceof NewsletterMessage && $fresh->to===$copy->to
                && $fresh->sender===$copy->sender && $fresh->subject===$copy->subject
                && $fresh->from===$copy->from && $fresh->reply===$copy->reply;
        };
        $this->permit=static fn($message,$path,$key)=>$message===$copy && $path===$route && $key===$request ? $final : null;
        try {
            $result=WordPressTrial::sendNewsletter($copy,$route,$request,$this);
            if ($skipped) { return 'skipped'; }
            if ($attempted && !$authorized) { return 'stopped'; }
            if (!$authorized && in_array($result,['accepted','transient','rejected'],true)) { return 'uncertain'; }
            return in_array($result,['accepted','transient','rejected','uncertain','blocked','stopped'],true)
                ? $result : 'uncertain';
        } catch (\Throwable) { return $authorized?'uncertain':'stopped'; }
        finally { $active=false; $this->permit=null; }
    }

    private function defer(string $reason,int $due): bool
    {
        $row=$this->row;
        $row['reason']=$reason;
        $row['due']=max($row['due'],$due);
        return $this->save($row);
    }

    private function process(): bool
    {
        $db=$this->db;
        $id=$this->campaign;
        $now=time();
        if ($now<$this->row['due']) { return false; }
        if ($this->row['reason']==='claim') { return $this->stop('paused','interrupted'); }
        if ($now-$this->row['due']>86400) { return $this->stop('paused','stale'); }
        if (!self::scheduled($id,$this->row) || self::guard($db)!==$this->row['guard']
            || !NewsletterWorker::manualAllowed($db,$id)) { return $this->stop('paused','blocked'); }
        $queue=$this->service->queue()->status($id,$this);
        $view=$this->service->queueView($id,$this->receipt['subscriber_selection'],$this);
        $issuer=(new Withdrawal($db))->newsletterLinks($this);
        if (!is_array($queue) || $queue['revision']!==$this->row['revision']
            || $queue['simulated']!==$this->receipt['count'] || $queue['attempted']!==$this->receipt['count']
            || !is_array($view) || !hash_equals($this->receipt['digest'],$view['digest'])
            || !$issuer || !hash_equals($this->row['issuer'],hash('sha256',$issuer->binding()))) {
            return $this->stop('paused','blocked');
        }
        $view['states']=NewsletterApprovals::simulationStates();
        $window=DeliveryBudget::status($db);
        if (!$window) { return $this->stop('paused','blocked'); }
        if ($window['wait']) { return $this->defer('limit',$now+$window['wait']); }

        // One durable claim per minute. A lost process cannot leave a second caller with a free pass.
        if (!$this->defer('claim',$now+60)) { return false; }
        $count=0;
        foreach ($this->row['results'] as $index=>$result) {
            if (in_array($result,self::FINAL,true)) { continue; }
            if ($count>=self::BATCH || hrtime(true)-$this->started>=20e9) { break; }
            ++$count;
            $copy=$this->prepare($view,$issuer,$index,true);
            if ($copy==='limit') {
                $wait=DeliveryBudget::status($db)['wait']??null;
                return $wait===null ? $this->stop('paused','blocked') : $this->defer('limit',time()+$wait);
            }
            if ($copy===null) { return $this->stop('paused','blocked'); }
            $outcome=$copy==='skipped'?'skipped':$this->handoff($copy,$view,$issuer,$index);
            unset($copy);
            $next=$this->row;
            if ($outcome==='transient') {
                $delay=self::DELAYS[$next['attempts']]??null;
                if ($delay!==null) {
                    $next['attempts']++;
                    $next['results'][$index]='transient';
                    $next['reason']='retry';
                    $next['due']=time()+$delay;
                    return $this->save($next);
                }
                $outcome='rejected';
            }
            $next['attempts']=0;
            $next['results'][$index]=$outcome;
            if (!in_array($outcome,self::FINAL,true)) {
                $next['state']='held';
                $next['reason']=$outcome==='uncertain'?'uncertain':'blocked';
            } elseif ($index===count($next['positions'])-1) {
                $next['state']='complete';
                $next['reason']='';
            }
            if (!$this->save($next)) { return false; }
            if ($next['state']!=='queued') { self::clear($id,$next); return true; }
        }
        return $this->defer('',0);
    }

    /** The scheduler passes identifiers only. Load and verify authority independently on every tick. */
    public static function run(mixed $campaign=null,mixed $generation=null,mixed $actor=null): void
    {
        global $wpdb;
        if (self::$active || !is_string($campaign) || !Campaigns::validId($campaign)
            || !CampaignAudiencePlan::hex($generation) || !is_int($actor) || $actor<1
            || !wp_doing_cron() || !doing_action(self::HOOK) || get_current_user_id()!==0
            || !is_ssl() || is_multisite() || Foundation::retired()) { return; }
        RehearsalWorker::forNewsletter($wpdb,static function(string $session) use ($wpdb,$campaign,$generation,$actor): bool {
            $task=new self($wpdb,$campaign,$session,$actor);
            $task->started=hrtime(true);
            self::$active=$task;
            try {
                if (!$task->permits()) {
                    wp_clear_scheduled_hook(self::HOOK,[$campaign,$generation,$actor],true);
                    return false;
                }
                $receipt=$task->service->history($campaign,$task);
                if (!is_array($receipt) || !$task->keys->acquire()) { return false; }
                try {
                    $row=NewsletterSingleRecord::read($wpdb,$receipt);
                    if (($row['status']??'')!=='dispatch' || $row['generation']!==$generation
                        || $row['state']!=='queued' || $row['actor']!==$actor) {
                        if ($row!==null) { wp_clear_scheduled_hook(self::HOOK,[$campaign,$generation,$actor],true); }
                        return false;
                    }
                    $task->receipt=$receipt;
                    $task->row=$row;
                    return $task->process();
                } finally { $task->keys->release(); }
            } finally { self::$active=null; }
        });
    }
}
