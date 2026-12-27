<?php
declare(strict_types=1);
namespace YTNews;
if (!defined('ABSPATH')) { exit; }

/** Separate real newsletter selections from the only snapshots accepted for rehearsal. */
final class CampaignAudience
{
    const STATE='yt_news_audience_snapshot_schema';
    private const PAGE_SIZE=500;
    private const READY=['version'=>1,'phase'=>'ready'];
    private string $table;
    private string $campaignTable;
    private Subscribers $sub;
    private PurposeImport $purpose;
    private LocalConsent $consent;
    public function __construct(private $db,private Foundation $foundation,private Campaigns $campaigns)
    {
        $this->table=$db->prefix.'yt_news_audience_snapshots';
        $this->campaignTable=$db->prefix.'yt_news_campaigns';
        $this->sub=new Subscribers($db,$foundation);
        $this->purpose=new PurposeImport($db,$this->sub);
        $this->consent=new LocalConsent($db,$this->sub,$this->purpose);
    }
    private function error(string $code): \WP_Error {
        return new \WP_Error($code,match($code){
            'audience_stale'=>__('The selected lists or consent evidence changed. Review the audience again.','yt-news'),
            'audience_conflict'=>__('This audience request was already used with different values.','yt-news'),
            'audience_limit'=>__('Choose up to 10 lists with no more than 1,000 unique eligible recipients.','yt-news'),
            'subscriber_review'=>__('Subscriber review unavailable. Check your permissions, restore status and subscriber records.','yt-news'),
            'audience_invalid'=>__('Choose active lists with published consent notices.','yt-news'),
            default=>__('Audience snapshot unavailable. Check consent and snapshot storage.','yt-news')
        });
    }
    private function meta(): ?array {
        if(!preg_match('/\A[A-Za-z0-9_]{1,64}\z/',$this->table)){return null;}
        return $this->db->get_row($this->db->prepare('SELECT ENGINE,TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$this->table),ARRAY_A);
    }
    private function verified(): bool {
        $m=$this->meta();
        if(!$m||$this->db->last_error!==''||strcasecmp($m['ENGINE'],'InnoDB')!==0||$m['TABLE_COLLATION']!=='utf8mb4_bin'){return false;}
        $expected=['id'=>'char\(36\)','campaign_id'=>'char\(36\)','digest'=>'char\(64\)','created_by'=>'bigint(?:\(\d+\))? unsigned','created_at'=>'datetime','payload'=>'longtext'];
        $cols=$this->db->get_results('SHOW COLUMNS FROM `'.$this->table.'`',ARRAY_A);
        if(!is_array($cols)||count($cols)!==count($expected)||$this->db->last_error!==''){return false;}
        foreach($cols as $c){if(!isset($expected[$c['Field']])||!preg_match('/\A'.$expected[$c['Field']].'\z/',$c['Type'])||$c['Null']!=='NO'||$c['Extra']!==''){return false;}}
        $idx=$this->db->get_results('SHOW INDEX FROM `'.$this->table.'`',ARRAY_A);$keys=[];
        if(!is_array($idx)||$this->db->last_error!==''){return false;}
        foreach($idx as $i){$keys[$i['Key_name']][(int)$i['Seq_in_index']]=[$i['Column_name'],(int)$i['Non_unique'],$i['Sub_part']];}
        foreach($keys as &$k){ksort($k);$k=array_values($k);}unset($k);ksort($keys);
        return $keys===['PRIMARY'=>[['id',0,null]],'campaign_date'=>[['campaign_id',1,null],['created_at',1,null],['id',1,null]]]
            &&Retirement::safe_table($this->db,$this->table);
    }
    /** Also used by the existing private export and verified erasure transactions. */
    public static function privacyTable($db): string|false|null {
        $foundation=new Foundation($db);
        $reader=new self($db,$foundation,new Campaigns($db,$foundation));
        if(!preg_match('/\A[A-Za-z0-9_]{1,64}\z/',$reader->table)){return false;}
        $state=get_option(self::STATE,false);
        if($state===false){return $reader->meta()===null&&$db->last_error===''?null:false;}
        return $state===self::READY&&$reader->verified()?$reader->table:false;
    }
    public function consentReady(): bool {
        return $this->campaigns->readiness()&&$this->consent->readiness()['ready'];
    }
    public function readiness(): bool {
        return $this->readReady('',null);
    }
    private function readReady(string $campaign,?RehearsalWorker $worker): bool {
        return $this->campaigns->canRead($campaign,$worker)&&($worker!==null||$this->tablesReady());
    }
    /** Storage alone never authorizes a read of a campaign or its audience. */
    public function tablesReady(): bool {
        if(!$this->consentReady()||get_option(self::STATE,false)!==self::READY){return false;}
        $old=$this->db->suppress_errors(true);
        try{return $this->verified();}finally{$this->db->suppress_errors($old);}
    }
    public function initialize(): true|\WP_Error {
        if(!Campaigns::canPrepare()||!Access::can(Access::SETUP)||!$this->consentReady()||!preg_match('/\A[A-Za-z0-9_]{1,64}\z/',$this->table)){return $this->error('audience_storage');}
        $old=$this->db->suppress_errors(true);
        $lock='ytnews_snapshot_'.substr(hash('sha256',DB_NAME.':'.$this->table),0,44);$locked=false;
        try{
            $locked=(string)$this->db->get_var($this->db->prepare('SELECT GET_LOCK(%s,0)',$lock))==='1';
            if(!$locked){return $this->error('audience_storage');}
            if($this->readiness()){return true;}
            if(get_option(self::STATE,false)!==false||$this->meta()!==null||$this->db->last_error!==''){return $this->error('audience_storage');}
            if(!add_option(self::STATE,['version'=>0,'phase'=>'initializing'],'',false)){return $this->error('audience_storage');}
            $sql='CREATE TABLE `'.$this->table.'` (id char(36) NOT NULL,campaign_id char(36) NOT NULL,digest char(64) NOT NULL,
                created_by bigint unsigned NOT NULL,created_at datetime NOT NULL,payload longtext NOT NULL,
                PRIMARY KEY (id),KEY campaign_date (campaign_id,created_at,id)) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_bin';
            if($this->db->query($sql)===false||!$this->verified()){return $this->error('audience_storage');}
            $session=(string)$this->db->get_var('SELECT CONNECTION_ID()');
            if(!preg_match('/\A[1-9][0-9]{0,19}\z/',$session)||$this->db->query('START TRANSACTION')===false){return $this->error('audience_storage');}
            try{$n=$this->db->query($this->db->prepare('INSERT INTO %i (id,campaign_id,digest,created_by,created_at,payload) SELECT %s,%s,%s,0,%s,%s WHERE '.Retirement::session_condition($session),
                $this->table,wp_generate_uuid4(),wp_generate_uuid4(),str_repeat('0',64),gmdate('Y-m-d H:i:s'),'{}'));}
            finally{$rolled=$this->db->query('ROLLBACK')!==false;}
            if($n!==1||!$rolled||(string)$this->db->get_var('SELECT COUNT(*) FROM `'.$this->table.'`')!=='0'||$this->db->last_error!==''){return $this->error('audience_storage');}
            update_option(self::STATE,self::READY,false);
            return get_option(self::STATE,false)===self::READY?true:$this->error('audience_storage');
        }finally{if($locked){$this->db->get_var($this->db->prepare('SELECT RELEASE_LOCK(%s)',$lock));}$this->db->suppress_errors($old);}
    }
    /** Limited list choices; no subscriber or consent-event details. */
    public function choices(): array {
        return $this->readiness() ? $this->activeLists() : [];
    }

    /** The first draft can show lists before any campaign or snapshot table exists. */
    public function previewChoices(): array {
        if (!SubscriberReview::allowed() || !NewsletterSingle::allowed() || !RestoreGuard::open($this->db)
            || !$this->consent->readiness()['ready']) { return []; }
        return $this->activeLists();
    }

    private function activeLists(): array {
        $old=$this->db->suppress_errors(true);
        try{
            $r=$this->db->get_results($this->db->prepare("SELECT l.id,l.title,l.purpose_version FROM %i l JOIN %i p ON p.list_id=l.id AND p.version=l.purpose_version WHERE l.status='active' AND l.purpose_version>0 ORDER BY l.id DESC LIMIT 100",
                $this->db->prefix.'yt_news_lists',$this->db->prefix.'yt_news_purposes'),ARRAY_A);
            return is_array($r)&&$this->db->last_error===''?$r:[];
        }finally{$this->db->suppress_errors($old);}
    }

    /** Keep the v2 purpose fingerprint identical for review, approval and rehearsal. */
    private function scopes(array $ids,bool $lock=false,?array &$notices=null): ?array
    {
        $slots=implode(',',array_fill(0,count($ids),'%d'));
        $lists=$this->db->get_results($this->db->prepare(
            "SELECT l.id,l.title,l.purpose_version,p.notice,p.controller,p.locale,p.created_at,l.status
             FROM %i l LEFT JOIN %i p ON p.list_id=l.id AND p.version=l.purpose_version
             WHERE l.id IN ($slots) ORDER BY l.id".($lock?' FOR UPDATE':''),
            $this->db->prefix.'yt_news_lists',$this->db->prefix.'yt_news_purposes',...$ids),ARRAY_A);
        if(!is_array($lists)||count($lists)!==count($ids)||$this->db->last_error!==''){return null;}
        $scopes=[];
        foreach($lists as $l){
            if($l['status']==='archived'){continue;}
            if($l['status']!=='active'||(int)$l['purpose_version']<1||!is_string($l['title'])||!is_string($l['notice'])
                ||$l['notice']===''||!is_string($l['controller'])||$l['controller']===''||!is_string($l['locale'])||$l['locale']===''){return null;}
            if ($notices!==null) {
                $notices[(int)$l['id']]=['title'=>$l['title'],'controller'=>$l['controller'],'notice'=>$l['notice'],
                    'locale'=>$l['locale'],'list'=>(int)$l['id'],'version'=>(int)$l['purpose_version']];
            }
            unset($l['status']);
            $raw=CampaignAudiencePlan::encode($l);
            if($raw===null){return null;}
            $scopes[]=['id'=>(int)$l['id'],'version'=>(int)$l['purpose_version'],'title'=>$l['title'],'purpose'=>hash('sha256',$raw)];
        }
        return $scopes;
    }

    /** Page a consistent review by primary key, or lock just one frozen identity for a rehearsal. */
    private function memberships(array $ids,?string $subject=null,?array $after=null): ?array
    {
        $slots=implode(',',array_fill(0,count($ids),'%d'));
        $filter='';
        $limit=$subject===null?self::PAGE_SIZE:count($ids)+1;
        if($subject!==null){
            $filter=' AND m.subscriber_id=%s';$ids[]=$subject;
        }elseif($after!==null){
            $filter=' AND (m.subscriber_id>%s OR (m.subscriber_id=%s AND m.list_id>%d))';
            array_push($ids,$after[0],$after[0],$after[1]);
        }
        $ids[]=$limit;
        $rows=$this->db->get_results($this->db->prepare(
            "SELECT m.subscriber_id,m.list_id,m.status AS association,m.created_at AS joined_at,m.updated_at AS association_updated,
                    s.id,s.email,s.canonical_key,s.folded_key,s.status,s.updated_at
             FROM %i m LEFT JOIN %i s ON s.id=m.subscriber_id WHERE m.list_id IN ($slots)$filter
             ORDER BY m.subscriber_id,m.list_id LIMIT %d".($subject===null?'':' FOR UPDATE'),
            $this->db->prefix.'yt_news_memberships',$this->db->prefix.'yt_news_subscribers',...$ids),ARRAY_A);
        return is_array($rows)&&$this->db->last_error===''?$rows:null;
    }

    /** A review gives the caller a fingerprint of all eligible subscribers, independent of the visible page. */
    public function subscribers(string $campaign,array $ids,string $filter='all',int $page=1): array|\WP_Error
    {
        return $this->subscriberOperation($campaign,$ids,$filter,$page);
    }

    /** Save only the revision and people reviewed in this request, without granting delivery authority. */
    public function saveSubscribers(string $campaign,array $ids,string $request,string $digest): array|\WP_Error
    {
        return $this->subscriberOperation($campaign,$ids,'all',1,$request,$digest);
    }

    /** The result is current for this read only. A later approval must perform its own check under lock. */
    public function checkSubscribers(string $campaign,string $request,bool $forMessages=false): array|\WP_Error
    {
        return $this->subscriberOperation($campaign,[],'all',1,$request,null,$forMessages);
    }

    private function subscriberOperation(string $campaign,array $ids,string $filter,int $page,
        ?string $request=null,?string $digest=null,bool $forMessages=false): array|\WP_Error
    {
        $save=$digest!==null;
        $check=$request!==null && !$save;
        if (!SubscriberReview::allowed() || !$this->readiness() || !Campaigns::validId($campaign)
            || !RestoreGuard::open($this->db)) { return $this->error('subscriber_review'); }
        if (!$check) { $ids=CampaignAudiencePlan::ids($ids); }
        if ((!$check && !$ids) || ($request!==null && !Campaigns::validId($request))
            || ($save && !CampaignAudiencePlan::hex($digest))) { return $this->error('audience_invalid'); }
        if (!in_array($filter,['all','eligible','excluded'],true) || $page<1
            || $page>ceil(Subscribers::MAX_SUBSCRIBERS/SubscriberReview::PAGE_SIZE)) {
            return $this->error('subscriber_review');
        }
        $db=$this->db;
        $old=$db->suppress_errors(true);
        $keys=new SuppressionKeys($db);
        $started=false;
        $actor=get_current_user_id();
        try {
            $session=(string)$db->get_var('SELECT CONNECTION_ID()');
            if (!$actor || !ctype_digit($session) || !$keys->acquire() || !RestoreGuard::open($db)
                || $db->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ')===false
                || $db->query('START TRANSACTION WITH CONSISTENT SNAPSHOT'.($save?'':', READ ONLY'))===false) {
                return $this->error('subscriber_review');
            }
            $started=true;
            $parent=$this->campaigns->find($campaign);
            if (!$parent || (!$check && !NewsletterApprovals::open($db,$campaign))
                || (get_option(CampaignApprovalStorage::STATE,false)!==false
                && (new CampaignApprovals($db,$this->campaigns,$this))->history($campaign)!==null)) {
                return $this->error('subscriber_review');
            }
            $record=$request===null ? null : $this->stored($request,false,true);
            if ($check) {
                if (!$record || !self::parentMatches($record['plan'],$parent)) { return $this->error('subscriber_review'); }
                $ids=array_column($record['plan']['lists'],'id');
            } elseif ($record) {
                if (!self::parentMatches($record['plan'],$parent) || $record['actor']!==$actor
                    || !hash_equals($record['digest'],$digest) || array_column($record['plan']['lists'],'id')!==$ids) {
                    return $this->error('audience_conflict');
                }
                // A retried POST only identifies the original copy. Opening it always runs a fresh check.
                return self::summary($request,$record);
            }
            $original=$check ? $record['plan'] : null;
            $review=$this->subscriberReview($campaign,$ids,$keys,$original,$lists);
            if (is_wp_error($review)) { return $review; }
            $result=$review->result($filter,$page);
            if ((string)$db->get_var('SELECT CONNECTION_ID()')!==$session || $db->last_error!==''
                || !SubscriberReview::allowed() || $actor!==get_current_user_id()) { return $this->error('subscriber_review'); }
            if ($check) {
                $comparison=['saved'=>self::summary($request,$record),'counts'=>$result['counts']]
                    + $review->compare($record['plan'],$lists,$result['counts']['unique']);
                // The normal review and every admin page receive counts only. No generator
                // is used until the approval service has verified the signed decision.
                if ($forMessages && $comparison['unchanged'] && NewsletterApprovals::allowed()) {
                    $comparison['recipients']=$review->messageRecipients();
                }
                return $comparison;
            }
            if (!$result['counts']['unique'] || $result['over_limit']) {
                return $save ? $this->error('audience_stale') : $result+['digest'=>null];
            }
            $plan=$review->plan($parent,$lists,$result['counts']);
            $raw=$plan ? CampaignAudiencePlan::encode($plan) : null;
            if ($raw===null) { return $this->error('subscriber_review'); }
            $actual=hash('sha256',$raw);
            if (!$save) { return $result+['digest'=>$actual]; }
            if (!hash_equals($digest,$actual)) { return $this->error('audience_stale'); }
            if (!$this->insert($plan,$request,$digest,$actor,$raw,$session)) { return $this->error('audience_storage'); }
            $started=false;
            $record=$this->stored($request,false,true);
            return $record && $record['actor']===$actor && hash_equals($digest,$record['digest'])
                && SubscriberReview::allowed() ? self::summary($request,$record) : $this->error('audience_storage');
        } catch (\Throwable) { return $this->error('subscriber_review'); }
        finally {
            if ($started) { $db->query('ROLLBACK'); }
            $keys->release();
            $db->suppress_errors($old);
        }
    }

    /** Both the read-only review and the approval use the same subscriber and consent checks. */
    private function subscriberReview(string $campaign,array $ids,SuppressionKeys $keys,
        ?array $plan,?array &$lists,bool $recheck=false): SubscriberReview|\WP_Error
    {
        $notices=[];
        $lists=$this->scopes($ids,false,$notices);
        if ($lists===null || (!$recheck && array_column($lists,'id')!==$ids)) { return $this->error('audience_invalid'); }
        // Archived lists may only drop out of an already prepared queue.
        if ($recheck) { $ids=array_column($lists,'id'); }
        $original=$plan ? array_fill_keys(array_column($plan['recipients'],'id'),true) : null;
        $review=new SubscriberReview($this->db,$notices,$campaign,$original);
        $after=null;
        $remaining=Subscribers::MAX_SUBSCRIBERS*count($ids);
        if (!in_array($keys->status(),['ready','uninitialized'],true)) { return $this->error('subscriber_review'); }
        if (!$ids) { return $review; }
        do {
            $rows=$this->memberships($ids,null,$after);
            if ($rows===null || count($rows)>$remaining || !$review->consume($rows,$keys)) {
                return $this->error('subscriber_review');
            }
            $remaining-=count($rows);
            if ($rows) {
                $last=end($rows);
                $after=[$last['subscriber_id'],(int)$last['list_id']];
            }
        } while (count($rows)===self::PAGE_SIZE);
        return $review;
    }

    /** Caller holds the campaign, selection, all list and consent ranges, and the marker lock. */
    public function subscribersMatchLocked(array $parent,array $summary,SuppressionKeys $keys): bool
    {
        return $this->queueMasksLocked($parent,$summary,$keys,false)!==null;
    }

    /** Retrieve only the original selection metadata for a signed approval. */
    public function queueSelection(array $parent,string $id,NewsletterWorker|NewsletterDispatch|null $worker=null): ?array
    {
        if (!Campaigns::validId($parent['id']) || !NewsletterApprovals::allowed($worker,$parent['id'])
            || !($worker!==null ? $this->tablesReady() : $this->readiness())
            || !RestoreGuard::open($this->db)) { return null; }
        $record=$this->stored($id,false,true);
        return $record && self::parentMatches($record['plan'],$parent) ? self::summary($id,$record) : null;
    }

    /** The caller holds all consent ranges. No address or grant leaves this service. */
    public function queueMasksLocked(array $parent,array $summary,SuppressionKeys $keys,bool $recheck): ?array
    {
        $record=$this->stored($summary['id'],true,true);
        if (!$record || !self::parentMatches($record['plan'],$parent)
            || self::summary($summary['id'],$record)!==$summary) { return null; }
        $plan=$record['plan'];
        $ids=array_column($plan['lists'],'id');
        $review=$this->subscriberReview($parent['id'],$ids,$keys,$plan,$lists,$recheck);
        if (is_wp_error($review)) { return null; }
        if (!$recheck) {
            $count=$review->result('all',1)['counts']['unique'];
            if (!$review->compare($plan,$lists,$count)['unchanged']) { return null; }
        }
        return $review->queueMasks($plan,$lists);
    }

    /**
     * Keep the verified selection private to this operation. Recheck its exact stored bytes
     * on every transaction. Only the original recipient and surviving scopes can qualify.
     */
    public function simulationReader(array $view,SuppressionKeys $keys,NewsletterLinks $issuer,
        NewsletterWorker|NewsletterDispatch|null $worker=null): ?\Closure
    {
        $campaign=$view['parent']['id'];
        if (!Campaigns::validId($campaign) || !NewsletterApprovals::allowed($worker,$campaign)
            || ($worker===null && !Access::can(Access::OPERATE))) { return null; }
        $summary=$view['saved'];
        $record=$this->stored($summary['id'],true,true);
        if (!$record || !self::parentMatches($record['plan'],$view['parent'])
            || self::summary($summary['id'],$record)!==$summary) { return null; }
        $plan=$record['plan'];
        return function(int $ordinal,int $prior,bool $copy) use ($view,$keys,$issuer,$plan,$worker): ?array {
            $person=$plan['recipients'][$ordinal-1]??null;
            if (!$person || $prior<1 || !NewsletterApprovals::canOperate($worker,$plan['campaign'])) { return null; }
            $db=$this->db;
            $notices=[];
            $lists=$this->scopes(array_column($plan['lists'],'id'),true,$notices);
            if ($lists===null) { return null; }
            $id=$person['id'];
            $active=array_column($lists,'id');
            $rows=$active ? $this->memberships($active,$id) : [];
            if ($rows===null || count($rows)>count($active)
                || !CampaignApprovalLocks::people($db,[$id])) { return null; }
            $review=new SubscriberReview($db,$notices,$plan['campaign'],[$id=>true]);
            if (!$review->consume($rows,$keys,true)) { return null; }
            if ($worker instanceof NewsletterDispatch) {
                // Ambiguous or missing proof for an approved scope must not be recorded as a withdrawal.
                $reasons=$review->result('all',1)['rows'][0]['reasons']??[];
                foreach ($plan['lists'] as $index=>$list) {
                    if (($prior & (1<<$index)) && in_array($reasons[$list['id']]??null,['invalid','unconfirmed'],true)) {
                        return null;
                    }
                }
            }
            $single=['lists'=>$plan['lists'],'recipients'=>[$person]];
            $mask=$prior & $review->queueMasks($single,$lists)[1];
            $message=null;
            if ($mask && $copy) {
                $message=$review->simulationCopy($person,$plan['lists'],$mask,$view['parent']['artifact'],
                    $view['route'],$issuer);
                if (!$message) { return null; }
            }
            return compact('mask','message');
        };
    }

    private static function campaignKey(string $campaign): string
    {
        return hash_hmac('sha256',"yt-news:fixture-audience:v2\0".$campaign,wp_salt('auth'),true);
    }

    private function association(array $m,array $versions,SuppressionKeys $keys,string $status,array &$matches,
        string $campaignKey,\Closure $readEvidence): ?array
    {
        $id=$m['subscriber_id'];$list=(int)$m['list_id'];
        $entry=['id'=>$id,'list'=>$list,'eligible'=>false];$evidence=null;
        // Existing M01 does not create live eligibility. A synthetic pending
        // association with separately verified fixture evidence is eligible
        // for rehearsal only. Real addresses never enter a rehearsal plan.
        $email=$m['email'];
        if(is_string($id)&&Subscribers::valid_id($id)&&isset($versions[$list])&&$m['id']===$id
            &&$m['association']==='pending'&&$m['status']==='unverified'&&is_string($email)
            &&str_ends_with(strtolower($email),'.invalid')&&Subscribers::canonical($email)===$email
            &&is_string($m['canonical_key'])&&hash_equals($m['canonical_key'],hash('sha256',$email))
            &&is_string($m['folded_key'])&&hash_equals($m['folded_key'],hash('sha256',strtolower($email)))){
            // The site-wide marker lock and read snapshot protect this cache.
            $blocked=$status==='uninitialized'?false:($matches[$id]??=$keys->match($email));
            if($blocked===null){return null;}
            if(!$blocked){
                $evidence=$readEvidence($id,$list,$versions[$list]);
                if($evidence===null){return null;}
                if($evidence['eligible']){$entry=['id'=>$id,'list'=>$list,'eligible'=>true,'address'=>hash_hmac('sha256',"exact\0".$email,$campaignKey),
                    'folded'=>hash_hmac('sha256',"folded\0".strtolower($email),$campaignKey),
                    'generation'=>$evidence['generation'],'proof'=>hash_hmac('sha256',"proof\0".$evidence['proof'],$campaignKey)];}
            }
        }
        return [$entry,$evidence];
    }

    /** All relevant reads occur within the caller's repeatable-read snapshot. */
    private function collect(string $campaign,array $ids,SuppressionKeys $keys): array|\WP_Error {
        $r=$this->campaigns->find($campaign);
        if(!$r){return $this->error('audience_invalid');}
        $scopes=$this->scopes($ids);
        if($scopes===null||array_column($scopes,'id')!==$ids){return $this->error('audience_invalid');}
        $versions=array_column($scopes,'version','id');
        $status=$keys->status();if(!in_array($status,['ready','uninitialized'],true)){return $this->error('audience_storage');}
        $campaignKey=self::campaignKey($campaign);
        $fence=hash_init('sha256',HASH_HMAC,$campaignKey);
        hash_update($fence,"source\0");
        $input=CampaignAudiencePlan::encode([$r['artifact_hash'],$r['route_intent'],$scopes,$status]);
        if($input===null){return $this->error('audience_storage');}hash_update($fence,$input);
        $out=[];$matches=[];$qualified=[];$excluded=0;$after=null;
        $remaining=Subscribers::MAX_SUBSCRIBERS*count($ids);
        $readEvidence=$this->consent->campaignFixtureReader($campaign);
        do {
            $rows=$this->memberships($ids,null,$after);
            if($rows===null||count($rows)>$remaining){return $this->error('audience_storage');}
            $remaining-=count($rows);
            foreach($rows as $m){
                $id=$m['subscriber_id'];$list=(int)$m['list_id'];
                if(!is_string($id)||!Subscribers::valid_id($id)||!isset($versions[$list])
                    ||($after!==null&&(strcmp($id,$after[0])<0||($id===$after[0]&&$list<=$after[1])))){
                    return $this->error('audience_storage');
                }
                $after=[$id,$list];
                // Real addresses must not enter rehearsal counts, proofs or saved selections.
                if(is_string($m['email']) && !Subscribers::isTestAddress($m['email'])
                    && Subscribers::canonical($m['email'])===$m['email']){continue;}
                $checked=$this->association($m,$versions,$keys,$status,$matches,$campaignKey,$readEvidence);
                if($checked===null){return $this->error('audience_storage');}
                [$entry,$evidence]=$checked;
                // Every test association affects freshness, including excluded ones.
                $raw=CampaignAudiencePlan::encode([$m,$evidence]);if($raw===null){return $this->error('audience_storage');}
                hash_update($fence,strlen($raw).':'.$raw);
                if(!$entry['eligible']){$excluded++;continue;}
                $qualified[$id]=true;
                if(count($qualified)>CampaignAudiencePlan::MAX_RECIPIENTS){return $this->error('audience_limit');}
                $out[]=$entry;
            }
        }while(count($rows)===self::PAGE_SIZE);
        $p=CampaignAudiencePlan::build($campaign,$r['artifact_digest'],$r['artifact_hash'],$r['route_intent'],$scopes,$out,hash_final($fence),$excluded);
        return $p??$this->error('audience_storage');
    }

    /** The publication transaction already holds the marker and all selected input locks. */
    public function matchesLocked(string $campaign,array $ids,string $digest,SuppressionKeys $keys): bool
    {
        if(!CampaignApprovals::allowed()||CampaignAudiencePlan::ids($ids)!==$ids){return false;}
        $p=$this->collect($campaign,$ids,$keys);
        if(is_wp_error($p)||$p['counts']['unique']<1){return false;}
        $raw=CampaignAudiencePlan::encode($p);
        return $raw!==null&&hash_equals($digest,hash('sha256',$raw));
    }

    /**
     * Return the surviving original scope count per requested, zero-based
     * recipient position. Zero excludes that recipient. Null blocks the batch.
     * The queue caller holds the marker and campaign locks, checks the approval
     * and session, and calls this before the first consistent read in REPEATABLE READ.
     */
    public function rehearsalEligibility(string $campaign,string $snapshot,string $digest,array $ordinals,
        ?RehearsalWorker $worker=null): ?array
    {
        if(!Campaigns::validId($campaign)||!CampaignAudiencePlan::hex($digest)||!array_is_list($ordinals)
            ||!$ordinals||count($ordinals)>CampaignAudiencePlan::MAX_RECIPIENTS){return null;}
        $saved=$this->stored($snapshot,true);
        if(!$saved||$saved['plan']['campaign']!==$campaign||!hash_equals($saved['digest'],$digest)){return null;}
        $plan=$saved['plan'];
        $counts=[];$members=[];$needed=[];
        foreach($ordinals as $n){
            if(!is_int($n)||isset($counts[$n])||!isset($plan['recipients'][$n])){return null;}
            $counts[$n]=0;
            $person=$plan['recipients'][$n];
            $lists=array_column($person['origins'],'list');
            $members[$person['id']]=$lists;
            foreach($lists as $list){$needed[$list]=$list;}
        }

        // Do not scan new members or additional scopes, even when the original
        // lists have since grown beyond the candidate preparation limit.
        sort($needed,SORT_NUMERIC);
        $scopes=$this->scopes($needed,true);
        if($scopes===null){return null;}
        $original=array_column($plan['lists'],null,'id');
        $versions=[];
        foreach($scopes as $scope){
            if(($original[$scope['id']]??null)===$scope){$versions[$scope['id']]=$scope['version'];}
        }
        ksort($members,SORT_STRING);
        $rows=[];
        foreach($members as $id=>$lists){
            $locked=$this->memberships($lists,$id);
            if($locked===null||count($locked)>count($lists)){return null;}
            $rows[$id]=$locked;
        }
        // Worker permission checks can read options. Do them after all locking
        // reads, so they cannot establish an earlier repeatable-read snapshot.
        if(!CampaignApprovalLocks::evidence($this->db,$members)||($worker===null&&!CampaignApprovals::allowed())
            ||!$this->readReady($campaign,$worker)){return null;}

        $keys=new SuppressionKeys($this->db);
        $status=$keys->status();
        if(!in_array($status,['ready','uninitialized'],true)){return null;}
        $campaignKey=self::campaignKey($campaign);
        $matches=[];
        $readEvidence=$this->consent->campaignFixtureReader($campaign,$worker);
        foreach($ordinals as $n){
            $person=$plan['recipients'][$n];
            $origins=array_column($person['origins'],null,'list');
            foreach($rows[$person['id']] as $row){
                $checked=$this->association($row,$versions,$keys,$status,$matches,$campaignKey,$readEvidence);
                if($checked===null){return null;}
                $entry=$checked[0];
                $origin=$origins[$entry['list']]??null;
                if(!$origin||$entry['id']!==$person['id']){return null;}
                // A new grant after a withdrawal cannot restore this old job.
                if($entry['eligible']&&$entry['generation']===$origin['generation']
                    &&hash_equals($person['address'],$entry['address'])&&hash_equals($person['folded'],$entry['folded'])
                    &&hash_equals($origin['proof'],$entry['proof'])){$counts[$n]++;}
            }
        }
        return $counts;
    }

    private function stored(string $id,bool $lock=false,bool $real=false): ?array {
        if(!Campaigns::validId($id)){return null;}
        $r=$this->db->get_row($this->db->prepare('SELECT id,campaign_id,digest,created_by,created_at,IF(OCTET_LENGTH(payload)<=%d,payload,NULL) AS payload FROM %i WHERE id=%s'.($lock?' FOR UPDATE':''),
            CampaignAudiencePlan::MAX_PAYLOAD,$this->table,$id),ARRAY_A);
        if(!is_array($r)||$this->db->last_error!==''||$r['id']!==$id||!is_string($r['payload'])||!is_string($r['digest'])||(int)$r['created_by']<1){return null;}
        $p=$real ? CampaignAudiencePlan::openSubscribers($r['payload'],$r['digest'])
            : CampaignAudiencePlan::open($r['payload'],$r['digest']);
        if(!$p||$p['campaign']!==$r['campaign_id']){return null;}
        return ['actor'=>(int)$r['created_by'],'date'=>$r['created_at'],'plan'=>$p,'digest'=>$r['digest']];
    }
    private static function parentMatches(array $p,array $parent): bool {
        return $p['campaign']===$parent['id']&&hash_equals($p['artifact'],$parent['artifact_digest'])
            &&hash_equals($p['artifact_hash'],$parent['artifact_hash'])&&$p['route']===$parent['route_intent'];
    }
    /** No raw recipient rows are returned by the service's display methods. */
    public function find(string $campaign,string $id,?RehearsalWorker $worker=null): ?array {
        return $this->frozenPair($campaign,$id,$worker)['snapshot']??null;
    }
    /** The approval and the snapshot must use the very same verified parent. */
    public function frozenPair(string $campaign,string $id,?RehearsalWorker $worker=null): ?array {
        if(!$this->readReady($campaign,$worker)||!($parent=$this->campaigns->find($campaign,$worker))){return null;}
        $old=$this->db->suppress_errors(true);
        try{
            $r=$this->stored($id);
            if(!$r||!self::parentMatches($r['plan'],$parent)){return null;}
            $summary=CampaignAudiencePlan::summary($r['plan'],$r['digest'])+['id'=>$id,'date'=>$r['date']];
            return ['campaign'=>$parent,'snapshot'=>$summary];
        }finally{$this->db->suppress_errors($old);}
    }
    private static function summary(string $id,array $record): array
    {
        return CampaignAudiencePlan::summary($record['plan'],$record['digest'])+['id'=>$id,'date'=>$record['date']];
    }

    public function recent(string $campaign): array
    {
        return $this->history($campaign,false);
    }

    public function recentSubscribers(string $campaign): array
    {
        if (!SubscriberReview::allowed() || !RestoreGuard::open($this->db)) { return []; }
        return $this->history($campaign,true);
    }

    private function history(string $campaign,bool $real): array
    {
        if (!$this->readiness() || !($parent=$this->campaigns->find($campaign))) { return []; }
        $old=$this->db->suppress_errors(true);
        try {
            // Apply the limit separately in each workflow. Fully validate each row after this prefix filter.
            $prefix='{"version":'.CampaignAudiencePlan::VERSION.',"mode":"'.($real?CampaignAudiencePlan::SUBSCRIBERS:'fixture-only').'",';
            $ids=$this->db->get_col($this->db->prepare(
                'SELECT id FROM %i WHERE campaign_id=%s AND payload LIKE %s ORDER BY created_at DESC,id DESC LIMIT 20',
                $this->table,$campaign,$this->db->esc_like($prefix).'%'));
            if (!is_array($ids) || $this->db->last_error!=='') { return []; }
            $out=[];
            foreach ($ids as $id) {
                $r=$this->stored($id,false,$real);
                if ($r && self::parentMatches($r['plan'],$parent)) { $out[]=self::summary($id,$r); }
            }
            return $out;
        } finally { $this->db->suppress_errors($old); }
    }

    /** Both record types are immutable, and require the same unchanged parent and MySQL session. */
    private function insert(array $p,string $request,string $digest,int $actor,string $payload,string $session): bool
    {
        $n=$this->db->query($this->db->prepare(
            "INSERT INTO %i (id,campaign_id,digest,created_by,created_at,payload)
             SELECT %s,c.id,%s,%d,%s,%s FROM %i c WHERE c.id=%s AND c.state='draft' AND c.artifact_hash=%s AND c.artifact_digest=%s AND c.route_intent=%s AND ".Retirement::session_condition($session),
            $this->table,$request,$digest,$actor,gmdate('Y-m-d H:i:s'),$payload,$this->campaignTable,
            $p['campaign'],$p['artifact_hash'],$p['artifact'],$p['route']));
        return $n===1 && $this->db->query('COMMIT')!==false;
    }

    /** A fresh DB snapshot for each review and capture, with no network I/O. */
    private function process(string $campaign,array $ids,?string $request,?string $digest): array|\WP_Error {
        if(!$this->readiness()||!Campaigns::validId($campaign)||!NewsletterApprovals::open($this->db,$campaign)){return $this->error('audience_storage');}
        $ids=CampaignAudiencePlan::ids($ids);
        if($ids===null){return $this->error('audience_limit');}
        if($request!==null&&(!Campaigns::validId($request)||!CampaignAudiencePlan::hex($digest))){return $this->error('audience_invalid');}
        $actor=get_current_user_id();$old=$this->db->suppress_errors(true);$keys=new SuppressionKeys($this->db);$locked=false;$started=false;
        try{
            $session=(string)$this->db->get_var('SELECT CONNECTION_ID()');
            if(!($locked=$keys->acquire())||(string)$this->db->get_var('SELECT CONNECTION_ID()')!==$session){return $this->error('audience_storage');}
            if(!preg_match('/\A[1-9][0-9]{0,19}\z/',$session)
                ||$this->db->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ')===false
                ||$this->db->query('START TRANSACTION WITH CONSISTENT SNAPSHOT')===false){return $this->error('audience_storage');}
            $started=true;
            if($request!==null){
                if(!NewsletterApprovals::open($this->db,$campaign)){return $this->error('audience_conflict');}
                $saved=$this->stored($request);
                if($saved){$parent=$this->campaigns->find($campaign);return $parent&&self::parentMatches($saved['plan'],$parent)&&$saved['actor']===$actor&&hash_equals($saved['digest'],$digest)
                    &&array_column($saved['plan']['lists'],'id')===$ids?CampaignAudiencePlan::summary($saved['plan'],$digest):$this->error('audience_conflict');}
            }
            $p=$this->collect($campaign,$ids,$keys);
            if(is_wp_error($p)){return $p;}
            $payload=CampaignAudiencePlan::encode($p);
            if($payload===null||(string)$this->db->get_var('SELECT CONNECTION_ID()')!==$session||$this->db->last_error!==''){return $this->error('audience_storage');}
            $actual=hash('sha256',$payload);$summary=CampaignAudiencePlan::summary($p,$actual);
            if($request===null){return $summary;}
            if(!hash_equals($digest,$actual)){return $this->error('audience_stale');}
            if($actor!==get_current_user_id()||!Campaigns::canPrepare()){return $this->error('audience_storage');}
            // Capture only a candidate. Approval must freshly revalidate this
            // exact digest; consent can change as soon as the read snapshot starts.
            if(!$this->insert($p,$request,$actual,$actor,$payload,$session)){return $this->error('audience_storage');}
            $started=false;
            $saved=$this->stored($request);
            return $saved&&$saved['actor']===$actor&&hash_equals($actual,$saved['digest'])&&$saved['plan']['campaign']===$campaign?$summary:$this->error('audience_storage');
        }finally{if($started){$this->db->query('ROLLBACK');}if($locked){$keys->release();}$this->db->suppress_errors($old);}
    }
    public function review(string $campaign,array $ids): array|\WP_Error {return $this->process($campaign,$ids,null,null);}
    public function capture(string $campaign,array $ids,string $request,string $digest): array|\WP_Error {return $this->process($campaign,$ids,$request,$digest);}
}
