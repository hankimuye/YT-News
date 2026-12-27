<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/** A signed decision about one frozen message and selection. There is deliberately no delivery adapter. */
final class NewsletterApprovals
{
    private const MODE='newsletter-approval-v1';
    private readonly CampaignApprovalStorage $storage;
    private readonly string $table;

    public function __construct(private $db,private Campaigns $campaigns,private CampaignAudience $audience)
    {
        $this->storage=new CampaignApprovalStorage($db,true);
        $this->table=$db->prefix.'yt_news_newsletter_approvals';
    }

    public function queue(): NewsletterQueue
    {
        return new NewsletterQueue($this->db,$this,$this->campaigns,$this->audience);
    }

    /** Resolve the approved selection privately for an individual delivery, a group or a protected results lookup. */
    public function singleView(array $receipt): ?array
    {
        if (!NewsletterSingle::allowed() || $this->history($receipt['campaign'])!==$receipt) { return null; }
        $view=$this->inspect($receipt['campaign'],$receipt['subscriber_selection'],true);
        return is_array($view) && hash_equals($receipt['digest'],$view['digest'])
            && $receipt['revision']===$view['parent']['artifact']->revision
            && $receipt['count']===$view['saved']['counts']['unique'] ? $view : null;
    }

    /** Repeat approval, signed simulation and current consent checks under the original site locks. */
    public function lockedSingle(array $receipt,array $view,string $revision,int $position,
        SuppressionKeys $keys,NewsletterLinks $issuer,?NewsletterDispatch $dispatch=null,
        ?int &$scopeMask=null): NewsletterMessage|string|null
    {
        if (!($dispatch ? $dispatch->permits($receipt['campaign']) : NewsletterSingle::allowed())
            || $view['parent']['id']!==$receipt['campaign'] || $view['saved']['id']!==$receipt['subscriber_selection']
            || $view['parent']['artifact']->revision!==$receipt['revision']
            || $view['saved']['counts']['unique']!==$receipt['count'] || !hash_equals($receipt['digest'],$view['digest'])
            || !$this->lockSimulation($view,$receipt,$dispatch)) { return null; }
        if ($dispatch) {
            // The signed simulation fixes the original ordinal. The reader below locks the
            // matching identity, memberships and consent, then intersects their current grants.
            $mask=$this->queue()->dispatchMask($receipt,$revision,$position,$dispatch);
        } else {
            if (!CampaignApprovalLocks::subscribers($this->db,array_column($view['saved']['lists'],'id'))) { return null; }
            $masks=$this->audience->queueMasksLocked($view['parent'],$view['saved'],$keys,false);
            if (!$masks || !$this->queue()->completeForSingle($receipt,$revision,$masks)) { return null; }
            $mask=$masks[$position]??null;
        }
        if (!$mask || !NewsletterMedia::unchanged($view['parent']['artifact']->images)
            || !($reader=$this->audience->simulationReader($view,$keys,$issuer,$dispatch))) { return null; }
        $copy=$reader($position,$mask,true);
        if (!$copy || (!$dispatch && $copy['mask']!==$mask)) { return null; }
        if ($dispatch) {
            if ($copy['mask']===0) { return 'skipped'; }
            // The buffered envelope already contains private links for the first pass's list set.
            // A partial change during mailer setup also invalidates that copy.
            if ($scopeMask!==null && $scopeMask!==$copy['mask']) { return null; }
            $scopeMask=$copy['mask'];
        }
        return $copy['message'];
    }

    /** Read-only access for a running simulation or dispatch. Never grant rights to the current WP user. */
    public static function allowed(NewsletterWorker|NewsletterDispatch|null $worker=null,string $campaign=''): bool
    {
        if ($worker!==null) {
            global $wpdb;
            return self::canOperate($worker,$campaign) && (new Foundation($wpdb))->readiness()['ready'];
        }
        return SubscriberReview::allowed() && Access::can(Access::CONTROL);
    }

    /** Recheck mutable rights during a running job without repeating platform discovery. */
    public static function canOperate(NewsletterWorker|NewsletterDispatch|null $worker=null,string $campaign=''): bool
    {
        $state=get_option(Foundation::STATE,[]);
        return is_ssl() && !is_multisite() && is_array($state) && ($state['phase']??null)==='ready'
            && (int)($state['schema']??0)===Foundation::SCHEMA && ($state['dispatch_inhibited']??false)===true
            && ($worker!==null ? $worker->permits($campaign)
                : Access::can(Access::PREPARE) && Access::can(Access::AUDIENCE) && Access::can(Access::CONSENT)
                    && Access::can(Access::CONTROL) && Access::can(Access::OPERATE));
    }

    /** Do not let a real decision and a rehearsal decision coexist on the same mailing. */
    public static function open($db,string $campaign): bool
    {
        $storage=new CampaignApprovalStorage($db,true);
        if (!Campaigns::validId($campaign)) { return false; }
        if ($storage->absent()) { return true; }
        if (!$storage->ready()) { return false; }
        $row=$db->get_var($db->prepare('SELECT campaign_id FROM %i WHERE campaign_id=%s',
            $db->prefix.'yt_news_newsletter_approvals',$campaign));
        return $row===null && $db->last_error==='';
    }

    public function needsSetup(): bool { return $this->storage->absent(); }
    public function ready(): bool { return $this->storage->ready(); }

    public function initialize(string $campaign,string $selection): bool
    {
        if (!self::allowed() || !Access::can(Access::SETUP) || !self::open($this->db,$campaign)) { return false; }
        $review=$this->review($campaign,$selection);
        return is_array($review) && $this->storage->initialize();
    }

    private static function fingerprint(array $values): string
    {
        return hash_hmac('sha256',serialize([self::MODE,get_current_blog_id(),$values]),wp_salt('auth'));
    }

    /** Resolve plugin overrides without passing a recipient or message to any mail hook. */
    public function review(string $campaign,string $selection): array|string
    {
        return $this->inspect($campaign,$selection,false);
    }

    /** Check the exact recipient before the first approval or any new batch. */
    public function recipientView(string $campaign,string $selection): array|string
    {
        return NewsletterSingle::allowed() ? $this->inspect($campaign,$selection,true) : 'access';
    }

    /** Rebind the immutable inputs. The queue checks each original grant under lock. */
    public function queueView(string $campaign,string $selection,NewsletterWorker|NewsletterDispatch|null $worker=null): array|string
    {
        return $this->inspect($campaign,$selection,false,true,$worker);
    }

    private function inspect(string $campaign,string $selection,bool $forMessages,bool $queue=false,
        NewsletterWorker|NewsletterDispatch|null $worker=null): array|string
    {
        if (($worker!==null && (!$queue || $forMessages)) || !self::allowed($worker,$campaign)
            || !RestoreGuard::open($this->db)) { return 'access'; }
        try {
            $parent=$this->campaigns->find($campaign,$worker);
            if (!$parent) { return 'mailing'; }
            if ($queue) {
                $saved=$this->audience->queueSelection($parent,$selection,$worker);
                if (!$saved) { return 'selection'; }
            } else {
                $check=$this->audience->checkSubscribers($campaign,$selection,$forMessages);
                if (is_wp_error($check) || !$check['unchanged']) { return 'selection'; }
                $saved=$check['saved'];
            }
            $mail=$parent['artifact'];
            $p=$mail->profile;
            foreach (['from','reply','contact'] as $field) {
                if (!NewsletterProfile::mailAddress($p[$field])) { return 'sender'; }
            }
            $page=(int)get_option(VisitorContact::OPTION,0);
            if (VisitorContact::status()!=='ready' || !($help=VisitorContact::page_url($page))) { return 'contact'; }
            if (!NewsletterMedia::unchanged($mail->images)) { return 'images'; }
            $settings=DeliverySettings::forCampaign($parent,$worker);
            $route=$settings ? WordPressTrial::confirmationRoute($settings,$p['sender'],$p['from']) : null;
            if (!$route) { return 'route'; }
            // Translated presentation labels are not part of the approval.
            $digest=self::fingerprint(['review',$campaign,$selection,$saved['digest'],$parent['artifact_hash'],
                $parent['artifact_digest'],$settings['revision'],$route['method'],$route['path'],$route['transport'],
                $route['sender'],$route['from'],$page,$help]);
            $view=compact('saved','parent','digest','route','page','help')+['settings_revision'=>$settings['revision']];
            // Counts for display only. Saved plan counts refer to memberships, not people.
            if (!$queue && !$forMessages && isset($check['counts'])) { $view['counts']=$check['counts']; }
            if ($forMessages) {
                if (!isset($check['recipients'])) { return 'access'; }
                $view['recipients']=$check['recipients'];
            }
            return $view;
        } catch (\Throwable) { return 'route'; }
    }

    /**
     * Build one private copy at a time outside the database transaction. Never expose a
     * WordPress hook, mail adapter or recipient data in the result. The optional local
     * observer lets isolated tests exercise the exact links without a real delivery.
     */
    public function checkMessages(string $campaign,string $digest,?\Closure $inspect=null): ?array
    {
        if (!self::allowed() || !CampaignAudiencePlan::hex($digest)) { return null; }
        $actor=get_current_user_id();
        try {
            $decision=$this->history($campaign);
            if (!$actor || !is_array($decision) || !hash_equals($decision['digest'],$digest)) { return null; }
            $selection=$decision['subscriber_selection'];
            $view=$this->inspect($campaign,$selection,true);
            if (!is_array($view) || !hash_equals($digest,$view['digest'])
                || !DeliverySettings::approvalMatches($view['parent'],$view['settings_revision'],false)
                || $decision['revision']!==$view['parent']['artifact']->revision
                || $decision['count']!==$view['saved']['counts']['unique']) { return null; }
            $makeLinks=(new Withdrawal($this->db))->newsletterLinks();
            if (!$makeLinks) { return null; }
            $count=$permissions=0;
            foreach ($view['recipients'] as $id=>[$address,$titles]) {
                $links=$makeLinks($id,$titles);
                if (!$links || array_keys($links)!==['list','all']) { return null; }
                $message=NewsletterMessage::prepare($view['parent']['artifact'],$address,$view['route'],$links,$id,$makeLinks,$titles);
                if (!$message || ($inspect && $inspect($message)===false)) { return null; }
                $count++;
                $permissions+=count($titles);
                unset($message,$links);
            }
            if ($count!==$decision['count'] || $permissions!==$view['saved']['counts']['eligible_scopes']
                || $actor!==get_current_user_id() || $this->history($campaign)!==$decision) { return null; }
            // Catch a late unsubscribe, erasure, sender change or new signup during a long check.
            unset($view);
            $fresh=$this->review($campaign,$selection);
            if (!is_array($fresh) || !hash_equals($digest,$fresh['digest'])
                || !DeliverySettings::approvalMatches($fresh['parent'],$fresh['settings_revision'],false)
                || $actor!==get_current_user_id() || !self::allowed()) { return null; }
            return compact('count','permissions')+['links'=>2*$count];
        } catch (\Throwable) { return null; }
    }

    /** A historical receipt survives later withdrawals. Current eligibility is checked separately. */
    public function history(string $campaign,NewsletterWorker|NewsletterDispatch|null $worker=null): array|false|null
    {
        if (!Campaigns::validId($campaign) || !self::allowed($worker,$campaign) || !RestoreGuard::open($this->db)) { return false; }
        if ($this->needsSetup()) { return null; }
        if (!$this->ready()) { return false; }
        $db=$this->db;
        $row=$db->get_row($db->prepare('SELECT campaign_id,snapshot_id,request_id,actor_id,approved_at,digest,
            IF(OCTET_LENGTH(payload)<=2048,payload,NULL) AS payload FROM %i WHERE campaign_id=%s',
            $this->table,$campaign),ARRAY_A);
        if ($db->last_error!=='') { return false; }
        if ($row===null) { return null; }
        return self::decodeHistory($campaign,$row);
    }

    /** Verify the original receipt identically for single reads and for the private history. */
    public static function decodeHistory(string $campaign,array $row): array|false
    {
        $raw=$row['payload'];
        if (!is_string($raw) || !hash_equals(hash('sha256',$raw),$row['digest'])) { return false; }
        $p=json_decode($raw,true,8);
        if (!is_array($p) || array_keys($p)!==['mode','campaign','subscriber_selection','request_id','digest',
            'revision','count','actor','date','seal'] || $p['mode']!==self::MODE
            || $p['campaign']!==$campaign || $row['campaign_id']!==$campaign
            || $p['subscriber_selection']!==$row['snapshot_id'] || !Campaigns::validId($row['snapshot_id'])
            || $p['request_id']!==$row['request_id'] || !Campaigns::validId($row['request_id'])
            || $p['actor']!==(int)$row['actor_id'] || $p['actor']<1 || $p['date']!==$row['approved_at']
            || !is_int($p['count']) || $p['count']<1 || $p['count']>CampaignAudiencePlan::MAX_RECIPIENTS
            || !is_int($p['revision']) || $p['revision']<1 || !CampaignAudiencePlan::hex($p['digest'])
            || !CampaignAudiencePlan::hex($p['seal']) || CampaignAudiencePlan::encode($p)!==$raw) { return false; }
        $seal=array_pop($p);
        return hash_equals($seal,self::fingerprint($p)) ? $p : false;
    }

    /** Capture only the installation flags that passed the full admission checks. */
    public static function simulationStates(): array
    {
        $states=[];
        foreach ([Foundation::STATE,NewsletterQueueStorage::STATE,CampaignApprovalStorage::NEWSLETTER_STATE,
            Campaigns::STATE] as $name) {
            $states[$name]=maybe_serialize(get_option($name));
        }
        return $states;
    }

    /**
     * Reacquire the approved inputs after every commit. Compare the actual locked
     * payloads with the values verified at admission, including their stored hashes.
     * This is a locking read and must not establish an earlier consent snapshot.
     */
    public function lockSimulation(array $view,array $receipt,NewsletterWorker|NewsletterDispatch|null $worker=null): bool
    {
        $db=$this->db;
        $parent=$view['parent'];
        $saved=$view['saved'];
        $payload=CampaignAudiencePlan::encode($receipt+['seal'=>self::fingerprint($receipt)]);
        $states=$view['states'];
        if (!$payload || !self::canOperate($worker,$receipt['campaign']) || self::simulationStates()!==$states) { return false; }
        $row=$db->get_row($db->prepare(
            "SELECT c.id,c.draft_id,c.draft_revision,c.artifact_digest,c.artifact_hash,c.subject,c.route_intent,
                c.created_by,c.created_at,s.id AS selection_id,s.digest AS selection_digest,
                s.created_at AS selected_at,a.campaign_id,a.snapshot_id,a.request_id,
                a.actor_id,a.approved_at,a.digest,o.option_value,p.ID
             FROM %i c JOIN %i s ON s.campaign_id=c.id AND s.id=%s
             JOIN %i a ON a.campaign_id=c.id AND a.snapshot_id=s.id
             JOIN %i o ON o.option_name=%s JOIN %i p ON p.ID=%d
             JOIN %i f ON f.option_name=%s AND CAST(f.option_value AS BINARY)=%s
             JOIN %i q ON q.option_name=%s AND CAST(q.option_value AS BINARY)=%s
             JOIN %i r ON r.option_name=%s AND CAST(r.option_value AS BINARY)=%s
             JOIN %i m ON m.option_name=%s AND CAST(m.option_value AS BINARY)=%s
             WHERE c.id=%s AND c.state='draft' AND p.post_type='page' AND p.post_status='publish'
                AND p.post_password='' AND OCTET_LENGTH(c.artifact)<=%d AND SHA2(c.artifact,256)=c.artifact_hash
                AND OCTET_LENGTH(s.payload)<=%d AND SHA2(s.payload,256)=s.digest
                AND OCTET_LENGTH(a.payload)<=2048 AND SHA2(a.payload,256)=a.digest FOR UPDATE",
            $db->prefix.'yt_news_campaigns',$db->prefix.'yt_news_audience_snapshots',$saved['id'],
            $this->table,$db->options,VisitorContact::OPTION,$db->posts,$view['page'],
            $db->options,Foundation::STATE,$states[Foundation::STATE],
            $db->options,NewsletterQueueStorage::STATE,$states[NewsletterQueueStorage::STATE],
            $db->options,CampaignApprovalStorage::NEWSLETTER_STATE,$states[CampaignApprovalStorage::NEWSLETTER_STATE],
            $db->options,Campaigns::STATE,$states[Campaigns::STATE],
            $receipt['campaign'],CampaignArtifact::MAX_PAYLOAD,CampaignAudiencePlan::MAX_PAYLOAD
        ),ARRAY_N);
        return $db->last_error==='' && $row===[
            $parent['id'],$parent['draft_id'],$parent['draft_revision'],$parent['artifact_digest'],
            $parent['artifact_hash'],$parent['subject'],$parent['route_intent'],$parent['created_by'],$parent['created_at'],
            $saved['id'],$saved['digest'],$saved['date'],$receipt['campaign'],$receipt['subscriber_selection'],
            $receipt['request_id'],(string)$receipt['actor'],$receipt['date'],hash('sha256',$payload),
            (string)$view['page'],(string)$view['page']
        ] && DeliverySettings::approvalMatches($parent,$view['settings_revision'],true,$worker);
    }

    /** Establish the read view only after all recipient ranges and mutable parents are locked. */
    public function lockInputs(array $view,bool $recheck=false): bool
    {
        return $this->lockMailing($view)
            && CampaignApprovalLocks::subscribers($this->db,array_column($view['saved']['lists'],'id'),$recheck);
    }

    /** The caller must also lock the relevant audience ranges before using a consistent read. */
    public function lockMailing(array $view): bool
    {
        $db=$this->db;
        $saved=$view['saved'];
        foreach (['campaigns'=>$saved['campaign'],'audience_snapshots'=>$saved['id']] as $suffix=>$id) {
            if ($db->get_var($db->prepare('SELECT id FROM %i WHERE id=%s FOR UPDATE',
                $db->prefix.'yt_news_'.$suffix,$id))!==$id || $db->last_error!=='') { return false; }
        }
        if (!DeliverySettings::approvalMatches($view['parent'],$view['settings_revision'],true)) { return false; }
        $contact=$db->get_var($db->prepare('SELECT option_value FROM %i WHERE option_name=%s FOR UPDATE',
            $db->options,VisitorContact::OPTION));
        if ($contact!==(string)$view['page'] || $db->last_error!=='') { return false; }
        $post=$db->get_var($db->prepare("SELECT ID FROM %i WHERE ID=%d AND post_type='page'
            AND post_status='publish' AND post_password='' FOR UPDATE",$db->posts,$view['page']));
        return $post===$contact && $db->last_error==='';
    }

    public function approve(string $campaign,string $selection,string $request,string $digest,bool $ack,
        ?\WP_Error &$articleIssue = null): bool
    {
        $articleIssue = null;
        if (!$ack || !self::allowed() || !$this->ready() || !Campaigns::validId($campaign)
            || !Campaigns::validId($selection) || !Campaigns::validId($request)
            || !CampaignAudiencePlan::hex($digest)) { return false; }
        $actor=get_current_user_id();
        $prior=$this->history($campaign);
        if ($prior!==null) {
            return is_array($prior) && $prior['request_id']===$request && $prior['actor']===$actor
                && $prior['subscriber_selection']===$selection && hash_equals($prior['digest'],$digest);
        }
        // Inspect third-party mail configuration on the POST before taking any database locks.
        $view=$this->review($campaign,$selection);
        if (!is_array($view) || !hash_equals($digest,$view['digest'])) { return false; }
        $db=$this->db;
        $articles = CampaignApprovalLocks::reviewArticles($db, $view['parent'], $articleIssue);
        if ($articles === null) { return false; }
        $keys=new SuppressionKeys($db);
        $started=false;
        $old=$db->suppress_errors(true);
        try {
            $session=(string)$db->get_var('SELECT CONNECTION_ID()');
            if (!$actor || !ctype_digit($session) || !$keys->acquire() || !RestoreGuard::open($db)
                || $db->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ')===false
                || $db->query('START TRANSACTION')===false) { return false; }
            $started=true;
            if (!$this->lockInputs($view)
                || ($articles && CampaignApprovalLocks::articleState($db, $view['parent'], true) !== $articles)
                || $session!==(string)$db->get_var('SELECT CONNECTION_ID()')) { return false; }
            $parent=$this->campaigns->find($campaign);
            $saved=$view['saved'];
            $rehearsal=new CampaignApprovalStorage($db);
            if (!$parent || $parent['artifact_hash']!==$view['parent']['artifact_hash']
                || $parent['route_intent']!==$view['parent']['route_intent']
                || (!$rehearsal->absent() && (new CampaignApprovals($db,$this->campaigns,$this->audience))->history($campaign)!==null)
                || !$this->audience->subscribersMatchLocked($parent,$saved,$keys)
                || !NewsletterMedia::unchanged($parent['artifact']->images)
                || $this->history($campaign)!==null || get_current_user_id()!==$actor || !self::allowed()) { return false; }
            $date=gmdate('Y-m-d H:i:s');
            $receipt=['mode'=>self::MODE,'campaign'=>$campaign,'subscriber_selection'=>$selection,
                'request_id'=>$request,'digest'=>$digest,'revision'=>$parent['artifact']->revision,
                'count'=>$saved['counts']['unique'],'actor'=>$actor,'date'=>$date];
            $payload=CampaignAudiencePlan::encode($receipt+['seal'=>self::fingerprint($receipt)]);
            if (!$payload || strlen($payload)>2048) { return false; }
            $n=$db->query($db->prepare(
                'INSERT INTO %i (campaign_id,snapshot_id,request_id,actor_id,approved_at,digest,payload)
                 SELECT %s,%s,%s,%d,%s,%s,%s WHERE '.Retirement::session_condition($session),
                $this->table,$campaign,$selection,$request,$actor,$date,hash('sha256',$payload),$payload));
            if ($n!==1 || $db->query('COMMIT')===false) { return false; }
            $started=false;
            return $this->history($campaign)===$receipt;
        } catch (\Throwable) { return false; }
        finally {
            if ($started) { $db->query('ROLLBACK'); }
            $keys->release();
            $db->suppress_errors($old);
        }
    }
}
