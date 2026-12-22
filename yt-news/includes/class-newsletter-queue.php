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

    /** Preserve the original Alpha 98 seal for untouched queues. Batch results also
     * bind each individual state and timestamp, including partial progress.
     */
    private static function rows(array $receipt,array $masks,array $times,array $completed): array
    {
        $keys=[];
        $rows=[];
        foreach ([0=>0]+$masks as $i=>$mask) {
            $date=$times[$i];
            $keys[$date]??=hash_hmac('sha256',serialize(['newsletter-queue-v1',get_current_blog_id(),$receipt,$date]),
                wp_salt('auth'),true);
            $state=$i===0 ? 'paused' : (isset($completed[$i]) ? 'simulated' : ($mask ? 'held' : 'skipped'));
            $rows[$i]=[$receipt['campaign'],(string)$i,$state,(string)$mask,$date];
            if ($i) { $rows[$i][]=hash_hmac('sha256',serialize([$rows[$i],[]]),$keys[$date]); }
        }
        $summary=$completed || count($keys)>1
            ? ['batch-v1',$masks,array_keys($completed),$times] : $masks;
        $rows[0][]=hash_hmac('sha256',serialize([$rows[0],$summary]),$keys[$times[0]]);
        return $rows;
    }

    /** The revision is bound to the exact approved queue, even for two changes in one second. */
    private function read(array $receipt,bool $lock): array|false|null
    {
        $db=$this->db;
        $count=$receipt['count'];
        $rows=$db->get_results($db->prepare('SELECT campaign_id,ordinal,state,scope_mask,checked_at,seal
            FROM %i WHERE campaign_id=%s ORDER BY ordinal LIMIT %d'.($lock?' FOR UPDATE':''),
            $this->storage->table(),$receipt['campaign'],$count+2),ARRAY_N);
        if (!is_array($rows) || $db->last_error!=='') { return false; }
        if (!$rows) { return null; }
        if (count($rows)!==$count+1) { return false; }
        $times=array_column($rows,4);
        $masks=$completed=[];
        for ($i=1;$i<=$count;$i++) {
            $mask=(int)$rows[$i][3];
            if ($mask<0 || $mask>=(1<<CampaignAudiencePlan::MAX_LISTS)
                || $times[$i]<$receipt['date'] || $times[$i]>$times[0]) { return false; }
            if ($rows[$i][2]==='simulated') {
                if (!$mask) { return false; }
                $completed[$i]=true;
            }
            $masks[$i]=$mask;
        }
        if ($rows!==self::rows($receipt,$masks,$times,$completed)) { return false; }
        $revision=hash('sha256','queue-form-v1|'.$rows[0][5]);
        return compact('masks','times','completed','revision');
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
            $simulated=count($snapshot['completed']);
            $held=count(array_filter($snapshot['masks']))-$simulated;
            return ['count'=>$receipt['count'],'held'=>$held,'simulated'=>$simulated,
                'skipped'=>$receipt['count']-$held-$simulated,'checked_at'=>$snapshot['times'][0],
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

    private static function operator(int $actor,bool $batch): bool
    {
        return get_current_user_id()===$actor && NewsletterApprovals::allowed()
            && (!$batch || Access::can(Access::OPERATE));
    }

    private function apply(string $campaign,string $digest,bool $recheck,?string $revision=null): bool
    {
        $batch=$revision!==null;
        $deadline=hrtime(true)+self::BUDGET_SECONDS*1e9;
        $actor=get_current_user_id();
        $db=$this->db;
        $keys=new SuppressionKeys($db);
        $started=false;
        $old=$db->suppress_errors(true);
        try {
            if (!$actor || !($receipt=$this->decision($campaign,$digest)) || !$this->ready()) { return false; }
            // Resolve mail plugins and the unsubscribe endpoint before taking any write locks.
            if (!$recheck && !$this->approvals->checkMessages($campaign,$digest)) { return false; }
            $view=$this->approvals->queueView($campaign,$receipt['subscriber_selection']);
            if (!is_array($view) || !hash_equals($digest,$view['digest'])
                || $receipt['revision']!==$view['parent']['artifact']->revision
                || $receipt['count']!==$view['saved']['counts']['unique']) { return false; }
            if ($batch && (!($issuer=(new Withdrawal($db))->newsletterLinks())
                || !self::operator($actor,true) || hrtime(true)>=$deadline)) { return false; }

            $session=(string)$db->get_var('SELECT CONNECTION_ID()');
            if (!ctype_digit($session) || !$keys->acquire() || !RestoreGuard::open($db)
                || $db->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ')===false
                || $db->query('START TRANSACTION')===false) { return false; }
            $started=true;
            // Keep locking reads ahead of all consistent reads. A simulation takes its
            // recipient locks below once the queue has identified the next positions.
            $locked=$batch ? $this->approvals->lockMailing($view) : $this->approvals->lockInputs($view,$recheck);
            if (!$locked || $db->get_var($db->prepare('SELECT request_id FROM %i WHERE campaign_id=%s FOR UPDATE',
                    $db->prefix.'yt_news_newsletter_approvals',$campaign))!==$receipt['request_id']
                || $db->last_error!=='') { return false; }
            $previous=$this->read($receipt,true);
            if ($previous===false || ($recheck && $previous===null)) { return false; }
            $completed=$previous['completed']??[];
            if ($batch) {
                if (!hash_equals($previous['revision'],$revision)) { return false; }
                $masks=$previous['masks'];
                $pending=array_diff_key(array_filter($masks),$completed);
                $positions=array_slice($pending,0,self::BATCH_SIZE,true);
                if (!$positions) { return false; }
                $results=$this->audience->simulateLocked($view,$positions,$keys,$issuer,$deadline);
                if (!$results || array_keys($results)!==array_keys($positions)) { return false; }
                foreach ($results as $i=>$mask) {
                    if (($mask & $positions[$i])!==$mask) { return false; }
                    $masks[$i]=$mask;
                    if ($mask) { $completed[$i]=true; }
                }
            }

            if (!$this->ready() || $this->approvals->history($campaign)!==$receipt) { return false; }
            $parent=$this->campaigns->find($campaign);
            if (!$parent || $parent['artifact_hash']!==$view['parent']['artifact_hash']
                || $parent['route_intent']!==$view['parent']['route_intent']
                || !NewsletterMedia::unchanged($parent['artifact']->images)) { return false; }
            if (!$batch) {
                $masks=$this->audience->queueMasksLocked($parent,$view['saved'],$keys,$recheck);
                if ($masks===null || count($masks)!==$receipt['count']
                    || (!$recheck && in_array(0,$masks,true))) { return false; }
                if ($recheck) {
                    foreach ($masks as $i=>$mask) {
                        // Only waiting entries are reconsidered. Completed outcomes are history.
                        $masks[$i]=isset($completed[$i]) ? $previous['masks'][$i] : ($mask & $previous['masks'][$i]);
                    }
                }
            }
            if (!self::operator($actor,$batch) || !RestoreGuard::open($db)
                || $session!==(string)$db->get_var('SELECT CONNECTION_ID()')) { return false; }
            if (!$recheck && $previous!==null) { return true; }
            $date=gmdate('Y-m-d H:i:s');
            if ($date<($previous['times'][0]??$receipt['date'])) { return false; }
            $times=$previous['times']??array_fill(0,$receipt['count']+1,$date);
            $times[0]=$date;
            $changed=$batch ? $positions : array_diff_key($masks,$completed);
            foreach ($changed as $i=>$_) { $times[$i]=$date; }
            $rows=self::rows($receipt,$masks,$times,$completed);
            $writes=$recheck ? array_intersect_key($rows,[0=>true]+$changed) : $rows;
            if (($batch && hrtime(true)>=$deadline) || !$this->write($writes,$session,$recheck)) { return false; }
            $verified=$this->read($receipt,true);
            if (!is_array($verified) || $verified['masks']!==$masks || $verified['times']!==$times
                || $verified['completed']!==$completed || !self::operator($actor,$batch)
                || !RestoreGuard::open($db) || ($batch && hrtime(true)>=$deadline)
                || $session!==(string)$db->get_var('SELECT CONNECTION_ID()')
                || $db->query('COMMIT')===false) { return false; }
            $started=false;
            return $session===(string)$db->get_var('SELECT CONNECTION_ID()');
        } catch (\Throwable) { return false; }
        finally {
            if ($started) { $db->query('ROLLBACK'); }
            $keys->release();
            $db->suppress_errors($old);
        }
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
