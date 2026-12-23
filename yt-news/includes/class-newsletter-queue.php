<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/**
 * A durable, simulation-only queue. The original signed selection fixes the meaning of
 * each ordinal. Manual and scheduled simulations share one path. Neither has a mail adapter.
 */
final class NewsletterQueue
{
    public const BATCH_SIZE=20;
    private const BUDGET_SECONDS=20;
    // Leave room for both consent passes and their commits on the next reader.
    public const GROUP_STEP_SECONDS=5;
    private readonly NewsletterQueueStorage $storage;
    private bool $throttled=false;
    private ?NewsletterWorker $worker=null;

    /** Keep scheduled access local to this queue instance and its approved mailing. */
    public function scheduled(NewsletterWorker $worker): self
    {
        $queue=clone $this;
        $queue->worker=$worker;
        return $queue;
    }

    public function throttled(): bool { return $this->throttled; }

    public function allowance(): ?array { return DeliveryBudget::status($this->db); }

    public function __construct(private $db,private NewsletterApprovals $approvals,
        private Campaigns $campaigns,private CampaignAudience $audience)
    {
        $this->storage=new NewsletterQueueStorage($db);
    }

    public function needsSetup(): bool { return $this->storage->absent(); }
    public function ready(): bool { return $this->storage->ready(); }

    private function decision(string $campaign,string $digest): ?array
    {
        if (!NewsletterApprovals::allowed($this->worker,$campaign) || !CampaignAudiencePlan::hex($digest)) { return null; }
        $receipt=$this->approvals->history($campaign,$this->worker);
        return is_array($receipt) && hash_equals($receipt['digest'],$digest) ? $receipt : null;
    }

    public function initialize(string $campaign,string $digest): bool
    {
        if ($this->worker || !Access::can(Access::SETUP) || !($receipt=$this->decision($campaign,$digest))) { return false; }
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

    /** Read only. Under the caller's transaction, require every original position and its two events. */
    private function completedMasks(array $receipt,string $revision): ?array
    {
        if ($this->worker || !$this->ready()) { return null; }
        $snapshot=$this->read($receipt,true);
        if (!is_array($snapshot) || !hash_equals($revision,$snapshot['revision'])
            || count($snapshot['attempts'])!==$receipt['count'] || count($snapshot['completed'])!==$receipt['count']
            || array_diff($snapshot['completed'],['simulated'])) { return null; }
        return $snapshot['masks'];
    }

    public function completeForSingle(array $receipt,string $revision,array $masks): bool
    {
        return NewsletterSingle::allowed() && $this->completedMasks($receipt,$revision)===$masks;
    }

    /** Only a bound delivery worker may read the simulated scopes for one original position. */
    public function dispatchMask(array $receipt,string $revision,int $position,NewsletterDispatch $dispatch): ?int
    {
        if (!$dispatch->permits($receipt['campaign'])) { return null; }
        return $this->completedMasks($receipt,$revision)[$position]??null;
    }

    /** Historical simulations never represent a successful handoff or current authorization. */
    public function status(string $campaign,?NewsletterDispatch $dispatch=null): array|false|null
    {
        if ($dispatch && $this->worker) { return false; }
        try {
            $receipt=$this->approvals->history($campaign,$dispatch??$this->worker);
            return is_array($receipt) ? $this->summary($receipt) : false;
        } catch (\Throwable) { return false; }
    }

    private function summary(array $receipt,?array $group=null): array|false|null
    {
        if ($this->needsSetup()) { return null; }
        if (!$this->ready()) { return false; }
        $snapshot=$this->read($receipt,false);
        if (!is_array($snapshot)) { return $snapshot; }
        $counts=array_count_values($snapshot['completed']);
        $held=count(array_diff_key(array_filter($snapshot['masks']),$snapshot['completed']));
        $summary=['count'=>$receipt['count'],'held'=>$held,'simulated'=>$counts['simulated']??0,
            'skipped'=>$receipt['count']-count(array_filter($snapshot['masks'])),
            'uncertain'=>$counts['uncertain']??0,'closed'=>$counts['closed']??0,
            'attempted'=>count($snapshot['attempts']),'checked_at'=>$snapshot['times'][0],
            'revision'=>$snapshot['revision']];
        if ($group!==null) {
            $checked=array_keys($snapshot['completed'],'simulated',true);
            $summary['checked_positions']=array_values(array_intersect($group,$checked));
            $summary['checked']=count($summary['checked_positions']);
        }
        return $summary;
    }

    private static function validGroup(array $positions,int $count): bool
    {
        if (count($positions)<2 || count($positions)>5 || !array_is_list($positions)) { return false; }
        $seen=[];
        foreach ($positions as $position) {
            if (!is_int($position) || $position<1 || $position>$count || isset($seen[$position])) { return false; }
            $seen[$position]=true;
        }
        return true;
    }

    private function groupAvailable(array $receipt): bool
    {
        return !$this->worker && $receipt['count']>=2 && NewsletterSingle::allowed()
            && NewsletterApprovals::canOperate()
            && in_array(NewsletterWorker::view($receipt['campaign'])['state'],['idle','paused'],true)
            && NewsletterSingleRecord::read($this->db,$receipt)===[];
    }

    /** Count just the chosen readers using the same verified snapshot as the overall totals. */
    public function groupStatus(string $campaign,string $digest,array $positions): array|false|null
    {
        try {
            $receipt=$this->decision($campaign,$digest);
            if (!$receipt || !self::validGroup($positions,$receipt['count']) || !$this->groupAvailable($receipt)) {
                return false;
            }
            return $this->summary($receipt,$positions);
        } catch (\Throwable) { return false; }
    }

    /** First preparation requires a complete, unchanged selection and valid private copies. */
    public function prepare(string $campaign,string $digest): bool
    {
        return $this->apply($campaign,$digest,false);
    }

    /** A review of an empty queue cannot silently adopt another request's preparation. */
    public function prepareGroup(string $campaign,string $digest): bool
    {
        return $this->apply($campaign,$digest,false,group:[]);
    }

    /** Recheck each original permission, even when the reviewed list totals have since changed. */
    public function check(string $campaign,string $digest): bool
    {
        return $this->apply($campaign,$digest,true);
    }

    /** A request can advance only the batch matching its expected revision. */
    public function simulate(string $campaign,string $digest,string $revision): bool
    {
        $this->throttled=false;
        return CampaignAudiencePlan::hex($revision)
            && ($this->worker ? $this->worker->permits($campaign) : Access::can(Access::OPERATE))
            && $this->apply($campaign,$digest,true,$revision);
    }

    /** Operate only on these frozen positions, never the next readers in the general queue. */
    public function simulateGroup(string $campaign,string $digest,string $revision,array $positions): bool
    {
        $this->throttled=false;
        return CampaignAudiencePlan::hex($revision) && $this->apply($campaign,$digest,true,$revision,group:$positions);
    }

    /** Abandon an unresolved simulation permanently. This action never invokes the recorder. */
    public function closeUncertain(string $campaign,string $digest,string $revision): bool
    {
        return CampaignAudiencePlan::hex($revision) && Access::can(Access::OPERATE)
            && $this->apply($campaign,$digest,true,$revision,true);
    }

    private function permitted(SuppressionKeys $keys,string $session,int $actor,?float $deadline): bool
    {
        return ($this->worker ? $this->worker->owns($this->db,$session,$actor) : get_current_user_id()===$actor)
            && ($deadline===null ? NewsletterApprovals::allowed() : NewsletterApprovals::canOperate($this->worker))
            && RestoreGuard::openForQueue($this->db,$keys,$session)
            && ($deadline===null || hrtime(true)<$deadline);
    }

    private function begin(array $receipt,?array $view,bool $batch,bool $recheck,bool &$started,bool $group=false): bool
    {
        $db=$this->db;
        if ($db->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ')===false
            || $db->query('START TRANSACTION')===false) { return false; }
        $started=true;
        if ($batch && $view!==null) {
            if (!$this->approvals->lockSimulation($view,$receipt,$this->worker)) { return false; }
            // A named group requires the entire approved selection to remain unchanged.
            // Lock before the first consistent read, including after each intent commit.
            return !$group || (CampaignApprovalLocks::subscribers($db,array_column($view['saved']['lists'],'id'))
                && NewsletterSingleRecord::read($db,$receipt,true)===[]);
        }
        if ($view!==null && !$this->approvals->lockInputs($view,$recheck)) { return false; }
        return $db->get_var($db->prepare('SELECT request_id FROM %i WHERE campaign_id=%s FOR UPDATE',
            $db->prefix.'yt_news_newsletter_approvals',$receipt['campaign']))===$receipt['request_id']
            && $db->last_error==='';
    }

    private function bound(array $receipt,?array $view): bool
    {
        if (!$this->ready() || $this->approvals->history($receipt['campaign'],$this->worker)!==$receipt) { return false; }
        if ($view===null) { return true; } // Closing cannot authorize a copy, even after a settings change.
        $parent=$this->campaigns->find($receipt['campaign'],$this->worker);
        return $parent && $parent['artifact_hash']===$view['parent']['artifact_hash']
            && $parent['route_intent']===$view['parent']['route_intent']
            && NewsletterMedia::unchanged($parent['artifact']->images);
    }

    /** A null group uses the normal queue. Only fresh preparation accepts an empty group. */
    private function apply(string $campaign,string $digest,bool $recheck,?string $revision=null,bool $close=false,
        ?array $group=null): bool
    {
        $batch=$revision!==null;
        $deadline=$batch ? hrtime(true)+self::BUDGET_SECONDS*1e9 : null;
        if ($this->worker && (!$batch || !$recheck || $close)) { return false; }
        $actor=$this->worker?->operator() ?? get_current_user_id();
        $db=$this->db;
        $keys=new SuppressionKeys($db);
        $started=false;
        $old=$db->suppress_errors(true);
        try {
            if (!$actor || !($receipt=$this->decision($campaign,$digest)) || !$this->ready()) { return false; }
            if ($group!==null && ($close || $batch!==$recheck || !$this->groupAvailable($receipt)
                || ($batch ? !self::validGroup($group,$receipt['count']) : $group!==[]))) { return false; }
            // Resolve mail plugins and the unsubscribe endpoint before taking any write locks.
            $view=null;
            if (!$close) {
                if (!$recheck && !$this->approvals->checkMessages($campaign,$digest)) { return false; }
                $view=$this->approvals->queueView($campaign,$receipt['subscriber_selection'],$this->worker);
                if (!is_array($view) || !hash_equals($digest,$view['digest'])
                    || $receipt['revision']!==$view['parent']['artifact']->revision
                    || $receipt['count']!==$view['saved']['counts']['unique']) { return false; }
                if ($batch) {
                    if (!($issuer=(new Withdrawal($db))->newsletterLinks($this->worker))) { return false; }
                    $view['states']=NewsletterApprovals::simulationStates();
                }
            }
            $session=(string)$db->get_var('SELECT CONNECTION_ID()');
            if (!ctype_digit($session) || !$keys->acquire()
                || (!$this->worker && !NewsletterWorker::manualAllowed($db,$campaign))
                || ($group!==null && !$this->groupAvailable($receipt))
                || !$this->permitted($keys,$session,$actor,$deadline)
                || !$this->begin($receipt,$view,$batch,$recheck,$started,$group!==null)) { return false; }
            $previous=$this->read($receipt,true);
            if ($previous===false || ($recheck && $previous===null)) { return false; }
            if ($group!==null && !$batch && ($previous!==null
                || NewsletterSingleRecord::read($db,$receipt,true)!==[])) { return false; }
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
                if ($group!==null && (in_array(0,$previous['masks'],true)
                    || array_diff($previous['completed'],['simulated'])
                    || count($previous['completed'])!==count($previous['attempts']))) { return false; }
                return $this->runBatch($receipt,$view,$previous,$issuer,$keys,$session,$actor,$deadline,$started,$group);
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
                $keys,$session,$actor,null,$started,!$recheck,group:$group!==null);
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
        SuppressionKeys $keys,string $session,int $actor,float $deadline,bool &$started,?array $group): bool
    {
        $pending=array_diff_key(array_filter($snapshot['masks']),$snapshot['completed']);
        $positions=$group===null ? array_slice($pending,0,self::BATCH_SIZE,true)
            : array_intersect_key($pending,array_fill_keys($group,true));
        if (!$positions || !($reader=$this->audience->simulationReader($view,$keys,$issuer,$this->worker))) { return false; }
        $sink=new NewsletterSimulation();
        $committed=NewsletterLedger::rows($receipt,$snapshot);
        $first=true;
        $progress=false;
        foreach ($positions as $i=>$prior) {
            foreach ([false,true] as $finish) {
                if (!$started) {
                    if (!$this->permitted($keys,$session,$actor,$deadline)
                        || !$this->begin($receipt,$view,true,true,$started,$group!==null)
                        || $this->raw($receipt,true)!==array_values($committed)) { return false; }
                }
                if ($group!==null && (!NewsletterSingle::allowed()
                    || $this->audience->queueMasksLocked($view['parent'],$view['saved'],$keys,false)!==$snapshot['masks'])) {
                    return false;
                }
                // Lock all relevant ranges before the first consistent read in this transaction.
                $result=$reader($i,$snapshot['masks'][$i],$finish);
                if (!$result || ($group!==null && $result['mask']!==$prior)) { return false; }
                $mask=$result['mask'];
                $last=$i===array_key_last($positions) && ($finish || !$mask);
                // A full consent check can take several seconds on large overlapping lists.
                // End this request on a verified result, before opening a new intent.
                if ($group!==null && $finish
                    && hrtime(true)>=$deadline-(self::BUDGET_SECONDS-self::GROUP_STEP_SECONDS)*1e9) {
                    $last=true;
                }
                if ($first || $last) {
                    if (!$this->bound($receipt,$view)) { return false; }
                } elseif (!$this->storage->writable() || !NewsletterMedia::unchanged($view['parent']['artifact']->images)) {
                    return false;
                }
                $first=false;
                if (!$this->permitted($keys,$session,$actor,$deadline)) { return false; }
                if (($mask & $prior)!==$mask) { return false; }
                $snapshot['masks'][$i]=$mask;
                if (!$finish) {
                    $event=0;
                    if ($mask) {
                        // The reservation and intent become durable together. The
                        // result never takes another slot, even after interruption.
                        $wait=DeliveryBudget::reserve($this->db,$session);
                        if ($wait===null) { return false; }
                        if ($wait>0) {
                            $this->throttled=true;
                            return $progress; // finally rolls back this reader only
                        }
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
                if (!$this->persist($receipt,$snapshot,[$i],$event,$keys,$session,$actor,$deadline,
                    $started,false,$committed,$last,$group!==null)) {
                    return false;
                }
                $progress=true;
                if ($last) { return true; }
                if (!$mask) { break; }
            }
        }
        return true;
    }

    /** Only the manifest and reader positions are mutable. Evidence always uses INSERT. */
    private function persist(array $receipt,array &$next,array $changed,int $event,SuppressionKeys $keys,
        string $session,int $actor,?float $deadline,bool &$started,bool $insert=false,?array &$committed=null,
        bool $last=true,bool $group=false): bool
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
        // Named groups may complete later ordinals first. Match the database's canonical order.
        ksort($next['attempts'],SORT_NUMERIC);
        $rows=NewsletterLedger::rows($receipt,$next,$committed===null ? null : $changed[0]);
        $writes=array_intersect_key($rows,[0=>true]+array_fill_keys($changed,true));
        // The batch already checked permission and the restore record under lock.
        // Fence the writes themselves, then recheck the operator before commit.
        if ($committed===null && !$this->permitted($keys,$session,$actor,$deadline)) { return false; }
        $guard=$keys->lockCondition($session);
        if (($deadline!==null && hrtime(true)>=$deadline)
            || ($new && !$this->write(array_intersect_key($rows,$new),$guard,false))
            || !$this->write($writes,$guard,!$insert)) { return false; }
        $next['revision']=NewsletterLedger::revision($rows);
        if ($committed!==null) {
            // The whole range is locked and already matched. Reuse untouched
            // rows and never replace evidence in the expected image.
            foreach ($new as $ordinal=>$_) {
                if (isset($committed[$ordinal])) { return false; }
                $committed[$ordinal]=$rows[$ordinal];
            }
            $committed=array_replace($committed,$writes);
            if ($new) { ksort($committed,SORT_NUMERIC); }
        }
        if ($last) {
            if ($this->read($receipt,true)!==$next) { return false; }
        } elseif (!$this->matchesWrite($rows)) { return false; }
        if (($group && !NewsletterSingle::allowed()) || !$this->permitted($keys,$session,$actor,$deadline)
            || $this->db->query('COMMIT')===false) { return false; }
        $started=false;
        // Every intermediate commit is followed immediately by permitted().
        return !$last || $keys->ownsLock($session);
    }

    /** Reread the manifest, current job and its evidence under the existing range lock.
     * A new transaction must still match every row before processing the next step.
     */
    private function matchesWrite(array $rows): bool
    {
        $db=$this->db;
        $ids=implode(',',array_fill(0,count($rows),'%d'));
        $actual=$db->get_results($db->prepare(
            "SELECT campaign_id,ordinal,state,scope_mask,checked_at,seal FROM %i
             WHERE campaign_id=%s AND ordinal IN ($ids) ORDER BY ordinal FOR UPDATE",
            $this->storage->table(),$rows[0][0],...array_keys($rows)),ARRAY_N);
        return $db->last_error==='' && $actual===array_values($rows);
    }

    /** Bounded SQL statements share one transaction. A recheck cannot create a missing job. */
    private function write(array $rows,string $guard,bool $recheck): bool
    {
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
