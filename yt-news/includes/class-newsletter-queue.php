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

    /** Seal the entire ordered set, including skipped positions. No subscriber data is copied here. */
    private static function rows(array $receipt,array $masks,string $date): array
    {
        $key=hash_hmac('sha256',serialize(['newsletter-queue-v1',get_current_blog_id(),$receipt,$date]),
            wp_salt('auth'),true);
        $rows=[];
        foreach ([0=>0]+$masks as $ordinal=>$mask) {
            $state=$ordinal===0 ? 'paused' : ($mask ? 'held' : 'skipped');
            $value=[$receipt['campaign'],(string)$ordinal,$state,(string)$mask,$date];
            $value[]=hash_hmac('sha256',serialize([$value,$ordinal===0 ? $masks : []]),$key);
            $rows[]=$value;
        }
        return $rows;
    }

    /** Missing and damaged queues have different meanings. Never complete a partial set by guessing. */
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
        $date=$rows[0][4];
        $masks=[];
        for ($i=1;$i<=$count;$i++) {
            $mask=(int)$rows[$i][3];
            if ($mask<0 || $mask>=(1<<CampaignAudiencePlan::MAX_LISTS)) { return false; }
            $masks[$i]=$mask;
        }
        if ($rows!==self::rows($receipt,$masks,$date)) { return false; }
        return ['masks'=>$masks,'checked_at'=>$date];
    }

    /** The last observed counts never authorize a handoff. */
    public function status(string $campaign): array|false|null
    {
        try {
            $receipt=$this->approvals->history($campaign);
            if (!is_array($receipt)) { return false; }
            if ($this->needsSetup()) { return null; }
            if (!$this->ready()) { return false; }
            $snapshot=$this->read($receipt,false);
            if (!is_array($snapshot)) { return $snapshot; }
            $held=count(array_filter($snapshot['masks']));
            return ['count'=>$receipt['count'],'held'=>$held,'skipped'=>$receipt['count']-$held,
                'checked_at'=>$snapshot['checked_at']];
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

    private function apply(string $campaign,string $digest,bool $recheck): bool
    {
        $actor=get_current_user_id();
        $db=$this->db;
        $keys=new SuppressionKeys($db);
        $started=false;
        $old=$db->suppress_errors(true);
        try {
            if (!$actor || !($receipt=$this->decision($campaign,$digest)) || !$this->ready()) { return false; }
            // Resolve mail plugins and render outside all write locks. No adapter is invoked.
            if (!$recheck && !$this->approvals->checkMessages($campaign,$digest)) { return false; }
            $view=$this->approvals->queueView($campaign,$receipt['subscriber_selection']);
            if (!is_array($view) || !hash_equals($digest,$view['digest'])
                || $receipt['revision']!==$view['parent']['artifact']->revision
                || $receipt['count']!==$view['saved']['counts']['unique']) { return false; }

            $session=(string)$db->get_var('SELECT CONNECTION_ID()');
            if (!ctype_digit($session) || !$keys->acquire() || !RestoreGuard::open($db)
                || $db->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ')===false
                || $db->query('START TRANSACTION')===false) { return false; }
            $started=true;
            // Do not open a consistent read view until the mutable consent inputs are locked.
            if (!$this->approvals->lockInputs($view,$recheck)
                || $db->get_var($db->prepare('SELECT request_id FROM %i WHERE campaign_id=%s FOR UPDATE',
                    $db->prefix.'yt_news_newsletter_approvals',$campaign))!==$receipt['request_id']
                || $db->last_error!=='') { return false; }
            $previous=$this->read($receipt,true);
            if ($previous===false || ($recheck && $previous===null) || !$this->ready()
                || $this->approvals->history($campaign)!==$receipt) { return false; }
            $parent=$this->campaigns->find($campaign);
            if (!$parent || $parent['artifact_hash']!==$view['parent']['artifact_hash']
                || $parent['route_intent']!==$view['parent']['route_intent']
                || !NewsletterMedia::unchanged($parent['artifact']->images)) { return false; }
            $masks=$this->audience->queueMasksLocked($parent,$view['saved'],$keys,$recheck);
            if ($masks===null || count($masks)!==$receipt['count']
                || (!$recheck && in_array(0,$masks,true)) || $actor!==get_current_user_id()
                || !NewsletterApprovals::allowed() || !RestoreGuard::open($db)
                || $session!==(string)$db->get_var('SELECT CONNECTION_ID()')) { return false; }

            // Replaying the original POST can never unskip or reset a previously checked entry.
            if (!$recheck && $previous!==null) { return true; }
            if ($recheck) {
                foreach ($masks as $position=>$mask) { $masks[$position]&=$previous['masks'][$position]; }
            }
            $date=gmdate('Y-m-d H:i:s');
            if (($previous && $date<$previous['checked_at']) || $date<$receipt['date']) { return false; }
            $rows=self::rows($receipt,$masks,$date);
            if (!$this->write($rows,$session,$recheck)
                || $this->read($receipt,true)!==['masks'=>$masks,'checked_at'=>$date]
                || $actor!==get_current_user_id() || !NewsletterApprovals::allowed()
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
