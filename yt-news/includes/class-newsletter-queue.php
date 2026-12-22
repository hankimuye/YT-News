<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/**
 * A durable, paused queue. The original signed selection fixes the meaning of
 * each ordinal. There is no runnable state, claim, cron trigger or mail adapter.
 */
final class NewsletterQueue
{
    public const BATCH_SIZE=20;
    private const BUDGET_SECONDS=20;
    private readonly NewsletterQueueStorage $storage;

    public function __construct(private $db,private NewsletterApprovals $approvals,
        private Campaigns $campaigns,private CampaignAudience $audience)
    {
        $this->storage=new NewsletterQueueStorage($db);
    }

    public function needsSetup(): bool { return $this->storage->absent(); }
    public function ready(): bool { return $this->storage->ready(); }

    private function decision(string $campaign,string $digest): ?array
    {
        if (!NewsletterApprovals::allowed() || !CampaignAudiencePlan::hex($digest)) { return null; }
        $receipt=$this->approvals->history($campaign);
        return is_array($receipt) && hash_equals($receipt['digest'],$digest) ? $receipt : null;
    }

    public function initialize(string $campaign,string $digest): bool
    {
        if (!Access::can(Access::SETUP) || !($receipt=$this->decision($campaign,$digest))) { return false; }
        $view=$this->approvals->review($campaign,$receipt['subscriber_selection']);
        return is_array($view) && hash_equals($view['digest'],$digest) && $this->storage->initialize();
    }

    /** A single consistent read includes the manifest, original positions and append-only evidence. */
    private function raw(array $receipt,bool $lock): array|false
    {
        $db=$this->db;
        $rows=$db->get_results($db->prepare('SELECT campaign_id,ordinal,state,scope_mask,checked_at,seal
            FROM %i WHERE campaign_id=%s ORDER BY ordinal LIMIT %d'.($lock?' FOR UPDATE':''),
            $this->storage->table(),$receipt['campaign'],3*$receipt['count']+2),ARRAY_N);
        return is_array($rows) && $db->last_error==='' ? $rows : false;
    }

    private function read(array $receipt,bool $lock): array|false|null
    {
        $rows=$this->raw($receipt,$lock);
        if ($rows===false) { return false; }
        return $rows ? NewsletterLedger::open($receipt,$rows) : null;
    }

    /** Historical simulations never represent a successful handoff or current authorization. */
    public function status(string $campaign): array|false|null
    {
        try {
            $receipt=$this->approvals->history($campaign);
            if (!is_array($receipt)) { return false; }
            if ($this->needsSetup()) { return null; }
            if (!$this->ready()) { return false; }
            $snapshot=$this->read($receipt,false);
            if (!is_array($snapshot)) { return $snapshot; }
            $counts=array_count_values($snapshot['completed']);
            $held=count(array_diff_key(array_filter($snapshot['masks']),$snapshot['completed']));
            return ['count'=>$receipt['count'],'held'=>$held,'simulated'=>$counts['simulated']??0,
                'skipped'=>$receipt['count']-count(array_filter($snapshot['masks'])),
                'uncertain'=>$counts['uncertain']??0,'closed'=>$counts['closed']??0,
                'attempted'=>count($snapshot['attempts']),'checked_at'=>$snapshot['times'][0],
                'revision'=>$snapshot['revision']];
        } catch (\Throwable) { return false; }
    }

    /** First preparation requires a complete, unchanged selection and valid private copies. */
    public function prepare(string $campaign,string $digest): bool
    {
        return $this->apply($campaign,$digest,false);
    }

    /** Recheck each original permission, even when the reviewed list totals have since changed. */
    public function check(string $campaign,string $digest): bool
    {
        return $this->apply($campaign,$digest,true);
    }

    /** One explicit request can advance only the batch the operator saw. */
    public function simulate(string $campaign,string $digest,string $revision): bool
    {
        return CampaignAudiencePlan::hex($revision) && Access::can(Access::OPERATE)
            && $this->apply($campaign,$digest,true,$revision);
    }

    /** Abandon an unresolved simulation permanently. This action never invokes the recorder. */
    public function closeUncertain(string $campaign,string $digest,string $revision): bool
    {
        return CampaignAudiencePlan::hex($revision) && Access::can(Access::OPERATE)
            && $this->apply($campaign,$digest,true,$revision,true);
    }

    private static function operator(int $actor,bool $batch): bool
    {
        return get_current_user_id()===$actor && NewsletterApprovals::allowed()
            && (!$batch || Access::can(Access::OPERATE));
    }

    private function permitted(SuppressionKeys $keys,string $session,int $actor,?float $deadline): bool
    {
        return self::operator($actor,$deadline!==null) && RestoreGuard::open($this->db)
            && $keys->ownsLock($session) && ($deadline===null || hrtime(true)<$deadline);
    }

    private function begin(array $receipt,?array $view,bool $batch,bool $recheck,bool &$started): bool
    {
        $db=$this->db;
        if ($db->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ')===false
            || $db->query('START TRANSACTION')===false) { return false; }
        $started=true;
        if ($view!==null && !($batch ? $this->approvals->lockMailing($view)
            : $this->approvals->lockInputs($view,$recheck))) { return false; }
        return $db->get_var($db->prepare('SELECT request_id FROM %i WHERE campaign_id=%s FOR UPDATE',
            $db->prefix.'yt_news_newsletter_approvals',$receipt['campaign']))===$receipt['request_id']
            && $db->last_error==='';
    }

    private function bound(array $receipt,?array $view): bool
    {
        if (!$this->ready() || $this->approvals->history($receipt['campaign'])!==$receipt) { return false; }
        if ($view===null) { return true; } // Closing cannot authorize a copy, even after a settings change.
        $parent=$this->campaigns->find($receipt['campaign']);
        return $parent && $parent['artifact_hash']===$view['parent']['artifact_hash']
            && $parent['route_intent']===$view['parent']['route_intent']
            && NewsletterMedia::unchanged($parent['artifact']->images);
    }

    private function apply(string $campaign,string $digest,bool $recheck,?string $revision=null,bool $close=false): bool
    {
        $batch=$revision!==null;
        $deadline=$batch ? hrtime(true)+self::BUDGET_SECONDS*1e9 : null;
        $actor=get_current_user_id();
        $db=$this->db;
        $keys=new SuppressionKeys($db);
        $started=false;
        $old=$db->suppress_errors(true);
        try {
            if (!$actor || !($receipt=$this->decision($campaign,$digest)) || !$this->ready()) { return false; }
            // Resolve mail plugins and the unsubscribe endpoint before taking any write locks.
            $view=null;
            if (!$close) {
                if (!$recheck && !$this->approvals->checkMessages($campaign,$digest)) { return false; }
                $view=$this->approvals->queueView($campaign,$receipt['subscriber_selection']);
                if (!is_array($view) || !hash_equals($digest,$view['digest'])
                    || $receipt['revision']!==$view['parent']['artifact']->revision
                    || $receipt['count']!==$view['saved']['counts']['unique']) { return false; }
                if ($batch && !($issuer=(new Withdrawal($db))->newsletterLinks())) { return false; }
            }
            $session=(string)$db->get_var('SELECT CONNECTION_ID()');
            if (!ctype_digit($session) || !$keys->acquire() || !$this->permitted($keys,$session,$actor,$deadline)
                || !$this->begin($receipt,$view,$batch,$recheck,$started)) { return false; }
            $previous=$this->read($receipt,true);
            if ($previous===false || ($recheck && $previous===null)) { return false; }
            if ($batch) {
                if (!hash_equals($previous['revision'],$revision)) { return false; }
                $unknown=array_keys($previous['completed'],'uncertain',true);
                if ($close) {
                    if (!$unknown || !$this->bound($receipt,null)) { return false; }
                    $next=$previous;
                    foreach ($unknown as $i) { $next['completed'][$i]='closed'; }
                    return $this->persist($receipt,$next,$unknown,NewsletterLedger::RESULT,$keys,
                        $session,$actor,$deadline,$started);
                }
                if ($unknown) { return false; }
                return $this->runBatch($receipt,$view,$previous,$issuer,$keys,$session,$actor,$deadline,$started);
            }

            // Publication and a consent-only review remain atomic across the whole selection.
            if (!$this->bound($receipt,$view)) { return false; }
            $masks=$this->audience->queueMasksLocked($view['parent'],$view['saved'],$keys,$recheck);
            if ($masks===null || count($masks)!==$receipt['count']
                || (!$recheck && in_array(0,$masks,true))) { return false; }
            if (!$this->permitted($keys,$session,$actor,null)) { return false; }
            if (!$recheck && $previous!==null) { return true; }
            $completed=$previous['completed']??[];
            if ($recheck) {
                foreach ($masks as $i=>$mask) {
                    $masks[$i]=isset($completed[$i]) ? $previous['masks'][$i] : ($mask & $previous['masks'][$i]);
                }
            }
            $next=['masks'=>$masks,'times'=>$previous['times']??[],'completed'=>$completed,
                'attempts'=>$previous['attempts']??[]];
            return $this->persist($receipt,$next,array_keys(array_diff_key($masks,$completed)),0,
                $keys,$session,$actor,null,$started,!$recheck);
        } catch (\Throwable) { return false; }
        finally {
            if ($started) { $db->query('ROLLBACK'); }
            $keys->release();
            $db->suppress_errors($old);
        }
    }

    /**
     * Keep the site lock across commits. Only this call can continue its own intent.
     * Each new transaction locks the current reader's consent again. A crash can
     * leave at most one unresolved reader. Subsequent requests cannot replay it.
     */
    private function runBatch(array $receipt,array $view,array $snapshot,NewsletterLinks $issuer,
        SuppressionKeys $keys,string $session,int $actor,float $deadline,bool &$started): bool
    {
        $pending=array_diff_key(array_filter($snapshot['masks']),$snapshot['completed']);
        $positions=array_slice($pending,0,self::BATCH_SIZE,true);
        if (!$positions || !($reader=$this->audience->simulationReader($view,$keys,$issuer))) { return false; }
        $sink=new NewsletterSimulation();
        $committed=[];
        foreach ($positions as $i=>$prior) {
            foreach ([false,true] as $finish) {
                if (!$started) {
                    if (!$this->permitted($keys,$session,$actor,$deadline)
                        || !$this->begin($receipt,$view,true,true,$started)
                        || $this->raw($receipt,true)!==array_values($committed)) { return false; }
                }
                // Lock all relevant ranges before the first consistent read in this transaction.
                $result=$reader($i,$snapshot['masks'][$i],$finish);
                if (!$result || !$this->bound($receipt,$view)
                    || !$this->permitted($keys,$session,$actor,$deadline)) { return false; }
                $mask=$result['mask'];
                if (($mask & $prior)!==$mask) { return false; }
                $snapshot['masks'][$i]=$mask;
                if (!$finish) {
                    $event=0;
                    if ($mask) {
                        $snapshot['completed'][$i]='uncertain';
                        $event=NewsletterLedger::INTENT;
                    }
                } else {
                    // This is an in-memory simulation only. Never invoke an external transport here.
                    $intent=$committed[NewsletterLedger::INTENT+$i][5];
                    if ($mask && !$sink->record($intent,$result['message'])) { return false; }
                    $snapshot['completed'][$i]=$mask ? 'simulated' : 'skipped';
                    $event=NewsletterLedger::RESULT;
                }
                unset($result);
                if (!$this->persist($receipt,$snapshot,[$i],$event,$keys,$session,$actor,$deadline,$started,false,$committed)) {
                    return false;
                }
                if (!$mask) { break; }
            }
        }
        return true;
    }

    /** Only the manifest and reader positions are mutable. Evidence always uses INSERT. */
    private function persist(array $receipt,array &$next,array $changed,int $event,SuppressionKeys $keys,
        string $session,int $actor,?float $deadline,bool &$started,bool $insert=false,?array &$committed=null): bool
    {
        $date=gmdate('Y-m-d H:i:s');
        if ($date<($next['times'][0]??$receipt['date'])) { return false; }
        $next['times'][0]=$date;
        $new=[];
        foreach ($changed as $i) {
            $next['times'][$i]=$date;
            if ($event===NewsletterLedger::INTENT) { $next['attempts'][$i]=[$next['masks'][$i],$date]; }
            if ($event) { $new[$event+$i]=true; }
        }
        ksort($next['completed'],SORT_NUMERIC);
        $rows=NewsletterLedger::rows($receipt,$next);
        $writes=array_intersect_key($rows,[0=>true]+array_fill_keys($changed,true));
        if (!$this->permitted($keys,$session,$actor,$deadline)
            || ($new && !$this->write(array_intersect_key($rows,$new),$session,false))
            || !$this->write($writes,$session,!$insert)) { return false; }
        $next['revision']=NewsletterLedger::revision($rows);
        if ($this->read($receipt,true)!==$next || !$this->permitted($keys,$session,$actor,$deadline)
            || $this->db->query('COMMIT')===false) { return false; }
        $started=false;
        // The next transaction must observe exactly these already verified rows.
        if ($committed!==null) { $committed=$rows; }
        return $keys->ownsLock($session);
    }

    /** Bounded SQL statements share one transaction. A recheck cannot create a missing job. */
    private function write(array $rows,string $session,bool $recheck): bool
    {
        $guard=Retirement::session_condition($session);
        foreach (array_chunk($rows,100) as $batch) {
            $values=implode(' UNION ALL ',array_fill(0,count($batch),
                'SELECT %s AS cid,%d AS pos,%s AS job_state,%d AS mask_value,%s AS stamp,%s AS signature'));
            $sql=$recheck
                ? "UPDATE %i q JOIN ($values) v ON q.campaign_id=v.cid AND q.ordinal=v.pos
                    SET q.state=v.job_state,q.scope_mask=v.mask_value,q.checked_at=v.stamp,q.seal=v.signature WHERE $guard"
                : "INSERT INTO %i (campaign_id,ordinal,state,scope_mask,checked_at,seal)
                    SELECT * FROM ($values) v WHERE $guard";
            $n=$this->db->query($this->db->prepare($sql,$this->storage->table(),...array_merge(...$batch)));
            if ($n===false || (!$recheck && $n!==count($batch))) { return false; }
        }
        return true;
    }
}
