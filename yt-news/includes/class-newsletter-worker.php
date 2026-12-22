<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/**
 * An explicit, site-bound grant for one simulation. The cron event carries
 * only a generation. The signed queue remains the sole record of reader work.
 */
final class NewsletterWorker
{
    public const HOOK='yt_news_newsletter_simulation_tick';
    private const OPTION='yt_news_newsletter_worker_v1';
    private const INTERVAL='yt_news_newsletter_minute';
    private const STALE=86400;
    private static ?self $active=null;

    private function __construct(private $db,private string $session,private array $claim) {}
    private function __clone() {}

    public static function register(): void
    {
        add_filter('cron_schedules',static function(array $schedules): array {
            $schedules[self::INTERVAL]=['interval'=>60,'display'=>__('YT News automatic simulation every minute','yt-news')];
            return $schedules;
        });
        add_action(self::HOOK,[self::class,'run'],10,1);
    }

    private static function encode($db,array $row): string
    {
        $text=json_encode($row,JSON_THROW_ON_ERROR);
        $scope=[self::OPTION,DB_NAME,$db->prefix,get_current_blog_id(),home_url('/'),site_url('/'),$text];
        return hash_hmac('sha256',serialize($scope),wp_salt('auth')).'.'.$text;
    }

    /** Read through the current connection. An absent option and an unreadable option differ. */
    private static function read($db): ?array
    {
        $raw=$db->get_row($db->prepare(
            'SELECT option_name,autoload,IF(OCTET_LENGTH(option_value)<=2048,option_value,NULL) AS record
             FROM %i WHERE option_name=%s LOCK IN SHARE MODE',$db->options,self::OPTION),ARRAY_A);
        if ($db->last_error!=='') { return null; }
        if ($raw===null) { return []; }
        if ($raw['option_name']!==self::OPTION || $raw['autoload']!=='no' || !is_string($raw['record'])) { return null; }
        $r=json_decode(substr($raw['record'],65),true,3);
        if (!is_array($r) || !hash_equals(self::encode($db,$r),$raw['record'])
            || !CampaignAudiencePlan::hex($r['generation']??null)) { return null; }
        if (array_keys($r)===['generation','campaign','reason']) {
            return ($r['campaign']==='' || Campaigns::validId($r['campaign']))
                && in_array($r['reason'],['','manual','interrupted','blocked','changed','stale'],true) ? $r : null;
        }
        return array_keys($r)===['generation','campaign','digest','revision','actor','guard','last','due','reason']
            && Campaigns::validId($r['campaign']) && CampaignAudiencePlan::hex($r['digest'])
            && CampaignAudiencePlan::hex($r['revision']) && CampaignAudiencePlan::hex($r['guard'])
            && is_int($r['actor']) && $r['actor']>0 && is_int($r['last']) && $r['last']>0
            && is_int($r['due']) && $r['due']>=$r['last']+60
            && in_array($r['reason'],['','waiting','claim'],true) ? $r : null;
    }

    /** Compare and replace the exact grant. A reconnect or a concurrent revocation wins. */
    private static function save($db,string $session,array $before,array $next): bool
    {
        if (!RehearsalWorker::owns($db,$session) || !Retirement::safe_table($db,$db->options)) { return false; }
        $guard=Retirement::session_condition($session);
        $value=self::encode($db,$next);
        $sql=$before ? $db->prepare(
            "UPDATE %i SET option_value=%s WHERE option_name=%s AND BINARY option_value=%s AND autoload='no' AND $guard",
            $db->options,$value,self::OPTION,self::encode($db,$before)) : $db->prepare(
            "INSERT INTO %i (option_name,option_value,autoload) SELECT %s,%s,'no' WHERE $guard",
            $db->options,self::OPTION,$value);
        return $db->query($sql)===1 && self::read($db)===$next && RehearsalWorker::owns($db,$session);
    }

    private static function generation($db,array $row): string
    {
        return $row['generation']??hash('sha256',self::OPTION.'|'.RestoreGuard::status($db)['revision']);
    }

    private static function event(string $token): ?int
    {
        $e=wp_get_scheduled_event(self::HOOK,[$token]);
        return $e && $e->schedule===self::INTERVAL && $e->args===[$token] && ($e->interval??0)===60
            && is_int($e->timestamp) && $e->timestamp>0 ? $e->timestamp : null;
    }

    /** A paused record contains no operator or authority. Revoke before removing the trigger. */
    private static function stop($db,string $session,array $row,string $reason): bool
    {
        $next=['generation'=>bin2hex(random_bytes(32)),'campaign'=>$reason===''?'':$row['campaign'],'reason'=>$reason];
        if (!self::save($db,$session,$row,$next)) { return false; }
        wp_clear_scheduled_hook(self::HOOK,[$row['generation']],true);
        return true;
    }

    /** The caller holds the same marker lock used when a new grant is installed. */
    public static function manualAllowed($db,string $campaign): bool
    {
        $r=self::read($db);
        return $r!==null && (!isset($r['actor']) || $r['campaign']!==$campaign);
    }

    /** A management link and pause remain available if the saved newsletter itself cannot open. */
    public static function activeMailing(): ?array
    {
        global $wpdb;
        if (!NewsletterApprovals::allowed() || !Access::can(Access::OPERATE) || !RestoreGuard::open($wpdb)) {
            return null;
        }
        $old=$wpdb->suppress_errors(true);
        try {
            $row=self::read($wpdb);
            return isset($row['actor']) ? ['campaign'=>$row['campaign'],'digest'=>$row['digest'],'generation'=>$row['generation']] : null;
        } finally { $wpdb->suppress_errors($old); }
    }

    public static function view(string $campaign): array
    {
        global $wpdb;
        $invalid=['state'=>'blocked','generation'=>'','next'=>0,'reason'=>'blocked'];
        if (!Campaigns::validId($campaign) || !NewsletterApprovals::allowed()) { return $invalid; }
        $old=$wpdb->suppress_errors(true);
        try {
            $row=self::read($wpdb);
            if ($row===null) { return $invalid; }
            $generation=self::generation($wpdb,$row);
            $own=($row['campaign']??'')===$campaign;
            $next=0;
            $state=$own?'paused':'idle';
            $reason=$own?$row['reason']:'';
            if (isset($row['actor'])) {
                $state=$own?'running':'other';
                $due=self::event($generation);
                if ($due!==null) { $next=max($row['due'],$due); }
                if ($own) {
                    if (!$due) { $reason='missing'; }
                    elseif ($row['due']<time()-300) { $reason='late'; $next=$row['due']; }
                    elseif ($reason==='claim') { $reason=''; }
                }
            }
            return compact('state','generation','next','reason');
        } catch (\Throwable) { return $invalid; }
        finally { $wpdb->suppress_errors($old); }
    }

    private static function service($db): NewsletterApprovals
    {
        $foundation=new Foundation($db);
        $campaigns=new Campaigns($db,$foundation);
        return new NewsletterApprovals($db,$campaigns,new CampaignAudience($db,$foundation,$campaigns));
    }

    public static function start(string $campaign,string $digest,string $revision,string $generation): bool
    {
        global $wpdb;
        if (!RehearsalWorker::canManage() || !NewsletterApprovals::allowed() || !Campaigns::validId($campaign)
            || !CampaignAudiencePlan::hex($digest) || !CampaignAudiencePlan::hex($revision)
            || !CampaignAudiencePlan::hex($generation) || !RestoreGuard::open($wpdb)) { return false; }
        $actor=get_current_user_id();
        return RehearsalWorker::forNewsletter($wpdb,static function(string $session) use (
            $wpdb,$campaign,$digest,$revision,$generation,$actor
        ): bool {
            $row=self::read($wpdb);
            if ($row===null || isset($row['actor']) || self::generation($wpdb,$row)!==$generation) { return false; }
            $service=self::service($wpdb);
            $receipt=$service->history($campaign);
            if (!is_array($receipt) || !hash_equals($receipt['digest'],$digest)) { return false; }
            $view=$service->queueView($campaign,$receipt['subscriber_selection']);
            if (!is_array($view) || !hash_equals($digest,$view['digest'])
                || !RestoreGuard::enroll($wpdb,$session)) { return false; }
            $keys=new SuppressionKeys($wpdb);
            if (!$keys->acquire()) { return false; }
            $token=bin2hex(random_bytes(32));
            $armed=false;
            try {
                $queue=$service->queue();
                $q=$queue->status($campaign);
                $guard=RestoreGuard::automatic($wpdb);
                if (!$guard || !is_array($q) || $q['revision']!==$revision || $q['uncertain'] || !$q['held']
                    || $queue->allowance()===null || !$keys->ownsLock($session)) { return false; }
                $now=time();
                $next=['generation'=>$token,'campaign'=>$campaign,'digest'=>$digest,'revision'=>$revision,
                    'actor'=>$actor,'guard'=>$guard,'last'=>$now,'due'=>$now+60,'reason'=>''];
                if (!is_int(wp_unschedule_hook(self::HOOK,true))
                    || wp_schedule_event($next['due'],self::INTERVAL,self::HOOK,[$token],true)!==true
                    || self::event($token)!==$next['due'] || !RehearsalWorker::canManage()
                    || !NewsletterApprovals::allowed() || get_current_user_id()!==$actor
                    || RestoreGuard::automatic($wpdb)!==$guard || !$keys->ownsLock($session)) { return false; }
                $armed=self::save($wpdb,$session,$row,$next);
                return $armed;
            } finally {
                if (!$armed) { wp_clear_scheduled_hook(self::HOOK,[$token],true); }
                $keys->release();
            }
        });
    }

    public static function pause(string $campaign,string $generation): bool
    {
        global $wpdb;
        if (!Campaigns::validId($campaign) || !CampaignAudiencePlan::hex($generation)
            || !NewsletterApprovals::allowed() || !Access::can(Access::OPERATE)) { return false; }
        return RehearsalWorker::forNewsletter($wpdb,static function(string $session) use ($wpdb,$campaign,$generation): bool {
            $row=self::read($wpdb);
            return isset($row['actor']) && $row['campaign']===$campaign && $row['generation']===$generation
                && NewsletterApprovals::allowed() && Access::can(Access::OPERATE)
                && self::stop($wpdb,$session,$row,'manual');
        },3);
    }

    public static function disarmForRestore(): bool
    {
        global $wpdb;
        if (!RestoreGuard::canManage()) { return false; }
        return self::disarm($wpdb);
    }

    private static function disarm($db): bool
    {
        return RehearsalWorker::forNewsletter($db,static function(string $session) use ($db): bool {
            $row=self::read($db);
            if ($row===null) { return false; }
            if ($row) {
                if (!self::stop($db,$session,$row,$row['campaign']===''?'':'manual')) { return false; }
            } elseif (get_option(NewsletterQueueStorage::STATE,false)!==false) {
                // Fence a first-start form left open across a hold or deactivation.
                if (!self::save($db,$session,[],self::idle())) { return false; }
            }
            return is_int(wp_unschedule_hook(self::HOOK,true));
        },3);
    }

    private static function idle(): array
    {
        return ['generation'=>bin2hex(random_bytes(32)),'campaign'=>'','reason'=>''];
    }

    public static function deactivate(): void
    {
        global $wpdb;
        if (self::disarm($wpdb)) { return; }
        // A busy worker can outlive the deactivation timeout. Revoke only,
        // even without its lock. Its next current read or compare-and-swap
        // will fail. Never use this path to authorize work.
        $old=$wpdb->suppress_errors(true);
        try {
            $session=(string)$wpdb->get_var('SELECT CONNECTION_ID()');
            if (Retirement::safe_table($wpdb,$wpdb->options)) {
                $guard=Retirement::session_condition($session);
                $wpdb->query($wpdb->prepare("UPDATE %i SET option_value=%s,autoload='no'
                    WHERE option_name=%s AND $guard",$wpdb->options,self::encode($wpdb,self::idle()),self::OPTION));
            }
        } finally {
            wp_unschedule_hook(self::HOOK,true);
            $wpdb->suppress_errors($old);
        }
    }

    /** This object is useful only during its own anonymous callback. No account is switched. */
    public function operator(): int { return $this->claim['actor']; }

    public function permits(string $campaign=''): bool
    {
        global $wpdb;
        if (self::$active!==$this || $wpdb!==$this->db || !wp_doing_cron() || !doing_action(self::HOOK)
            || get_current_user_id()!==0 || !is_ssl() || is_multisite() || Foundation::retired()
            || ($campaign!=='' && $this->claim['campaign']!==$campaign)) { return false; }
        foreach ([Access::SETUP,Access::PREPARE,Access::CONTROL,Access::OPERATE,Access::AUDIENCE,Access::CONSENT] as $cap) {
            if (!user_can($this->operator(),$cap)) { return false; }
        }
        return true;
    }

    /** Use current locking reads, including when checked inside the reader transaction. */
    public function owns($db,string $session,int $actor): bool
    {
        return self::$active===$this && $db===$this->db && $session===$this->session && $actor===$this->operator()
            && RehearsalWorker::owns($db,$session) && self::read($db)===$this->claim
            && RestoreGuard::automatic($db)===$this->claim['guard'];
    }

    private function process(): bool
    {
        $db=$this->db;
        $row=$this->claim;
        $campaign=$row['campaign'];
        $reason='blocked';
        try {
            if ($this->permits($campaign) && $this->owns($db,$this->session,$row['actor'])) {
                $queue=self::service($db)->queue()->scheduled($this);
                $status=$queue->status($campaign);
                if (is_array($status)) {
                    if ($status['uncertain']) { $reason='interrupted'; }
                    elseif (!$status['held']) { $reason=''; }
                    elseif ($status['revision']!==$row['revision']) { $reason='changed'; }
                    else {
                        $ok=$queue->simulate($campaign,$row['digest'],$row['revision']);
                        $after=$queue->status($campaign);
                        if (is_array($after) && $after['uncertain']) { $reason='interrupted'; }
                        elseif (is_array($after) && ($ok || $queue->throttled())
                            && $this->permits($campaign) && $this->owns($db,$this->session,$row['actor'])) {
                            if (!$after['held']) { $reason=''; }
                            elseif (($limit=$queue->allowance())!==null && self::event($row['generation'])!==null) {
                                $next=$row;
                                $next['revision']=$after['revision'];
                                $next['due']=max($row['due'],time()+$limit['wait']);
                                $next['reason']=$limit['wait']?'waiting':'';
                                return self::save($db,$this->session,$row,$next);
                            }
                        }
                    }
                }
            }
        } catch (\Throwable) {
            // Do not put addresses, hook errors or message content into a status record.
        }
        return self::stop($db,$this->session,$row,$reason);
    }

    /** A delayed callback gets a single opportunity. It never catches up by looping. */
    public static function run(mixed $token=null): void
    {
        global $wpdb;
        if (self::$active || !CampaignAudiencePlan::hex($token) || !wp_doing_cron() || !doing_action(self::HOOK)
            || get_current_user_id()!==0 || is_multisite() || Foundation::retired()) { return; }
        RehearsalWorker::forNewsletter($wpdb,static function(string $session) use ($wpdb,$token): bool {
            $row=self::read($wpdb);
            if (!isset($row['actor']) || !hash_equals($row['generation'],$token)) {
                // A callback may have been rescheduled by WordPress just as an operator paused it.
                if ($row!==null) { wp_clear_scheduled_hook(self::HOOK,[$token],true); }
                return false;
            }
            $now=time();
            if ($now<$row['due']) { return false; }
            if ($row['reason']==='claim') { return self::stop($wpdb,$session,$row,'interrupted'); }
            if ($now-$row['last']>self::STALE) { return self::stop($wpdb,$session,$row,'stale'); }
            if (self::event($token)===null || RestoreGuard::automatic($wpdb)!==$row['guard']) {
                return self::stop($wpdb,$session,$row,'blocked');
            }
            // Persist the claim before touching the queue. A crash during a batch leaves
            // a visible pause on the next tick. An unresolved intent is never retried.
            $claim=$row;
            $claim['last']=$now;
            $claim['due']=$now+60;
            $claim['reason']='claim';
            if (!self::save($wpdb,$session,$row,$claim)) { return false; }
            self::$active=new self($wpdb,$session,$claim);
            try { return self::$active->process(); }
            finally { self::$active=null; }
        });
    }
}
