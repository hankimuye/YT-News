<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/** M03a: durable private campaign preparation only. No approval, recipients or dispatch API. */
final class Campaigns
{
    const STATE='yt_news_campaign_schema';
    const SCHEMA=1;
    private const TABLE='yt_news_campaigns';
    private const ROUTES=['wordpress','smtp'];
    private readonly string $table;

    public function __construct(private $db,private Foundation $foundation)
    {
        $this->table=$db->prefix.self::TABLE;
    }

    public static function canPrepare(): bool
    {
        global $wpdb;
        return is_ssl() && !is_multisite() && !Foundation::retired() && Access::can(Access::PREPARE)
            && (new Foundation($wpdb))->readiness()['ready'];
    }

    /** Only frozen-record reads accept a worker bound to this exact campaign. */
    public function canRead(string $campaign, ?RehearsalWorker $worker): bool
    {
        if ($worker === null) { return self::canPrepare(); }
        return self::validId($campaign) && is_ssl() && !is_multisite() && !Foundation::retired()
            && $worker->canRead($campaign, $this->db);
    }

    private function name(): bool {return preg_match('/\A[A-Za-z0-9_]{1,64}\z/',$this->table)===1;}
    private function error(string $code): \WP_Error
    {
        return new \WP_Error($code,match($code){
            'campaign_stale'=>__('The newsletter or its images changed. Review the current revision again.','yt-news'),
            'campaign_conflict'=>__('This request was already used with different details. Reopen the saved copy.','yt-news'),
            'campaign_invalid'=>__('Choose a valid newsletter and a direct delivery route.','yt-news'),
            'campaign_review'=>__('The saved newsletter cannot be rendered. Review its layout and images.','yt-news'),
            'campaign_storage'=>__('The storage for saved mailings could not be verified. No automatic repair or retry was attempted.','yt-news'),
            default=>__('Recipient selection is unavailable or you do not have permission.','yt-news'),
        });
    }

    public static function validId(string $id): bool
    {
        return preg_match('/\A[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}\z/',$id)===1;
    }

    private function meta(): ?array
    {
        if(!$this->name()){return null;}
        return $this->db->get_row($this->db->prepare('SELECT ENGINE,TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$this->table),ARRAY_A);
    }

    private function verified(): bool
    {
        if(!$this->name()){return false;}
        $meta=$this->meta();
        if(!is_array($meta)||$this->db->last_error!==''||strcasecmp($meta['ENGINE'],'InnoDB')!==0||$meta['TABLE_COLLATION']!=='utf8mb4_bin'){return false;}
        $columns=['id'=>'char\(36\)','state'=>'varchar\(16\)','draft_id'=>'bigint(?:\(\d+\))? unsigned',
            'draft_revision'=>'int(?:\(\d+\))? unsigned','artifact_digest'=>'char\(64\)','artifact_hash'=>'char\(64\)','subject'=>'varchar\(160\)',
            'route_intent'=>'varchar\(16\)','created_by'=>'bigint(?:\(\d+\))? unsigned','created_at'=>'datetime','artifact'=>'longtext'];
        $actual=$this->db->get_results('SHOW COLUMNS FROM `'.$this->table.'`',ARRAY_A);
        if(!is_array($actual)||$this->db->last_error!==''||count($actual)!==count($columns)){return false;}
        foreach($actual as $col){
            $field=$col['Field']??'';
            if(!isset($columns[$field])||!preg_match('/\A'.$columns[$field].'\z/',$col['Type'])||$col['Null']!=='NO'||$col['Extra']!==''){return false;}
        }
        $indexes=$this->db->get_results('SHOW INDEX FROM `'.$this->table.'`',ARRAY_A);
        if(!is_array($indexes)||$this->db->last_error!==''){return false;}
        $keys=[];
        foreach($indexes as $ix){$keys[$ix['Key_name']][(int)$ix['Seq_in_index']]=[$ix['Column_name'],(int)$ix['Non_unique'],$ix['Sub_part']];}
        foreach($keys as &$key){ksort($key);$key=array_values($key);}unset($key);
        ksort($keys);
        if($keys!==['PRIMARY'=>[['id',0,null]],'created_at'=>[['created_at',1,null],['id',1,null]]]){return false;}
        return Retirement::safe_table($this->db,$this->table);
    }

    public function readiness(): bool
    {
        if(!$this->foundation->readiness()['ready']||get_option(self::STATE,false)!==['version'=>self::SCHEMA,'phase'=>'ready']){return false;}
        $old=$this->db->suppress_errors(true);
        try{return $this->verified();}finally{$this->db->suppress_errors($old);}
    }

    /** Explicit additive migration. A partial create or unknown existing table is held. */
    public function initialize(): true|\WP_Error
    {
        if(!self::canPrepare()||!Access::can(Access::SETUP)||!$this->name()){return $this->error('not_ready');}
        $old=$this->db->suppress_errors(true);
        $lock='ytnews_campaign_'.substr(hash('sha256',DB_NAME.':'.$this->table),0,44);
        $locked=false;
        try{
            $locked=(string)$this->db->get_var($this->db->prepare('SELECT GET_LOCK(%s,0)',$lock))==='1';
            if(!$locked){return $this->error('campaign_storage');}
            if($this->readiness()){return true;}
            $state=get_option(self::STATE,false);
            if($state!==false||$this->meta()!==null||$this->db->last_error!==''){return $this->error('campaign_storage');}
            $initial=['version'=>0,'phase'=>'initializing'];
            if(!add_option(self::STATE,$initial,'',false)||get_option(self::STATE,false)!==$initial){return $this->error('campaign_storage');}
            $sql='CREATE TABLE `'.$this->table.'` (
                id char(36) NOT NULL, state varchar(16) NOT NULL, draft_id bigint unsigned NOT NULL,
                draft_revision int unsigned NOT NULL, artifact_digest char(64) NOT NULL, artifact_hash char(64) NOT NULL, subject varchar(160) NOT NULL,
                route_intent varchar(16) NOT NULL, created_by bigint unsigned NOT NULL, created_at datetime NOT NULL,
                artifact longtext NOT NULL, PRIMARY KEY (id), KEY created_at (created_at,id)
            ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_bin';
            if($this->db->query($sql)===false||!$this->verified()){return $this->error('campaign_storage');}
            // Probe under the same connection fence used for offline lifecycle writes.
            $session=(string)$this->db->get_var('SELECT CONNECTION_ID()');
            if(!preg_match('/\A[1-9][0-9]{0,19}\z/',$session)||$this->db->query('START TRANSACTION')===false){return $this->error('campaign_storage');}
            $id=wp_generate_uuid4();$inserted=false;$rolled=false;
            try {
                $inserted=$this->db->query($this->db->prepare(
                    "INSERT INTO %i (id,state,draft_id,draft_revision,artifact_digest,artifact_hash,subject,route_intent,created_by,created_at,artifact)
                     SELECT %s,'probe',0,0,%s,%s,'','','0',%s,'{}' WHERE ".Retirement::session_condition($session),
                    $this->table,$id,str_repeat('0',64),str_repeat('0',64),gmdate('Y-m-d H:i:s')));
            } finally {$rolled=$this->db->query('ROLLBACK')!==false;}
            $count=$this->db->get_var('SELECT COUNT(*) FROM `'.$this->table.'`');
            if($inserted!==1||!$rolled||(string)$count!=='0'||$this->db->last_error!==''){return $this->error('campaign_storage');}
            $ready=['version'=>self::SCHEMA,'phase'=>'ready'];
            update_option(self::STATE,$ready,false);
            return get_option(self::STATE,false)===$ready?true:$this->error('campaign_storage');
        } finally{
            if($locked){$this->db->get_var($this->db->prepare('SELECT RELEASE_LOCK(%s)',$lock));}
            $this->db->suppress_errors($old);
        }
    }

    private function allowed(): bool {return self::canPrepare()&&$this->readiness();}

    public static function articleError(): \WP_Error
    {
        return new \WP_Error('article_unavailable', __('An article could not be verified. Check its visibility and link in the draft, then save a new mailing.', 'yt-news'));
    }

    /** Check only the references frozen with this mailing. Never inspect a newer draft or rerun a selection. */
    public static function checkArticles(array $campaign): true|\WP_Error
    {
        if (empty($campaign['articles'])) { return true; }
        try { return NewsletterArticles::checkReferences($campaign['articles']); }
        catch (\Throwable) { return self::articleError(); }
    }

    public static function checkDraftArticles(object $layout, ?array &$articles = null): true|\WP_Error
    {
        try { $articles = NewsletterArticles::references($layout); }
        catch (\Throwable) { return self::articleError(); }
        return self::checkArticles(['articles'=>$articles]);
    }

    /** Render a current review from a protected source; nothing is persisted. */
    public function review(int $draft): array|\WP_Error
    {
        if(!$this->allowed()){return $this->error('not_ready');}
        $source=NewsletterDrafts::campaignSource($draft);
        if(!$source){return $this->error('campaign_invalid');}
        $result=NewsletterPreview::current($source['record']);
        if($result['issue']!==''||!($result['artifact'] instanceof EmailArtifact)){return $this->error('campaign_review');}
        $check = self::checkDraftArticles($source['record']['layout']);
        if ($check !== true) { return $check; }
        return ['title'=>$source['record']['title'],'artifact'=>$result['artifact']];
    }

    private function row(string $id, bool $lock = false): ?array
    {
        if(!self::validId($id)){return null;}
        $row=$this->db->get_row($this->db->prepare(
            "SELECT id,state,draft_id,draft_revision,artifact_digest,artifact_hash,subject,route_intent,created_by,created_at,
             IF(OCTET_LENGTH(artifact)<=%d,artifact,NULL) AS artifact FROM %i WHERE id=%s" . ($lock ? " FOR UPDATE" : ""),
            CampaignArtifact::MAX_PAYLOAD,$this->table,$id),ARRAY_A);
        if($this->db->last_error!==''||!is_array($row)||$row['id']!==$id||$row['state']!=='draft'
            ||!in_array($row['route_intent'],self::ROUTES,true)||!is_string($row['artifact'])
            ||!is_string($row['artifact_hash'])||!hash_equals($row['artifact_hash'],hash('sha256',$row['artifact']))){return null;}
        $a=CampaignArtifact::open($row['artifact'],$row['artifact_digest'],$articles);
        if(!$a||$a->draft!==(int)$row['draft_id']||$a->revision!==(int)$row['draft_revision']
            ||$a->profile['subject']!==$row['subject']||(int)$row['created_by']<1){return null;}
        $row['artifact']=$a;
        if ($articles) { $row['articles']=$articles; }
        return $row;
    }

    /** Recheck the stored content and delivery method under the test receipt transaction. */
    public function lockForTest(array $expected): bool
    {
        if (!Access::can(Access::TEST) || !$this->allowed()) { return false; }
        $row = $this->row($expected['id'], true);
        return $row && $row['route_intent'] === $expected['route_intent']
            && hash_equals($expected['artifact_hash'], $row['artifact_hash'])
            && hash_equals($expected['artifact_digest'], $row['artifact_digest']);
    }

    public function find(string $id, RehearsalWorker|NewsletterWorker|NewsletterDispatch|null $worker=null): ?array
    {
        // Only the rehearsal worker validates these tables in its own read phase.
        if ($worker instanceof NewsletterWorker || $worker instanceof NewsletterDispatch) {
            if (!self::validId($id) || !$worker->permits($id) || !$this->readiness()) { return null; }
        } elseif (!$this->canRead($id,$worker) || ($worker===null && !$this->readiness())) { return null; }
        $old=$this->db->suppress_errors(true);
        try{return $this->row($id);}finally{$this->db->suppress_errors($old);}
    }

    /** The id is also the unique request key, bound to the reviewed revision and user's nonce. */
    public function prepare(string $id,int $draft,int $revision,string $digest,string $route): true|\WP_Error
    {
        if(!$this->allowed()){return $this->error('not_ready');}
        if(!self::validId($id)||$draft<1||$revision<1||!preg_match('/\A[a-f0-9]{64}\z/',$digest)||!in_array($route,self::ROUTES,true)){return $this->error('campaign_invalid');}
        $actor=get_current_user_id();
        $same=static fn(array $r):bool=>(int)$r['created_by']===$actor&&(int)$r['draft_id']===$draft
            &&(int)$r['draft_revision']===$revision&&hash_equals($r['artifact_digest'],$digest)&&$r['route_intent']===$route;
        $old=$this->db->suppress_errors(true);
        try{
            $existing=$this->row($id);
            if($existing){return $same($existing)?true:$this->error('campaign_conflict');}
            $source=NewsletterDrafts::campaignSource($draft);
            if(!$source||$source['record']['revision']!==$revision){return $this->error('campaign_stale');}
            $result=NewsletterPreview::current($source['record']);
            $a=$result['artifact'];
            if(!$a instanceof EmailArtifact||!hash_equals($digest,$a->digest)){return $this->error('campaign_stale');}
            $check = self::checkDraftArticles($source['record']['layout'], $articles);
            if ($check !== true) { return $check; }
            $payload=CampaignArtifact::pack($a,$articles);
            if($payload===null||!$this->allowed()){return $this->error('campaign_storage');}
            // A single atomic insert selects only the exact current protected post and history.
            // There is no separate mutable snapshot or recipient row, and no transaction crosses network calls.
            $sql=$this->db->prepare(
                "INSERT INTO %i (id,state,draft_id,draft_revision,artifact_digest,artifact_hash,subject,route_intent,created_by,created_at,artifact)
                 SELECT %s,'draft',%d,%d,%s,%s,%s,%s,%d,%s,%s FROM %i m INNER JOIN %i p ON p.ID=m.post_id
                 WHERE p.ID=%d AND p.post_type=%s AND p.post_status='private' AND m.meta_id=%d AND m.meta_key=%s
                 AND BINARY m.meta_value=BINARY %s AND NOT EXISTS (SELECT 1 FROM %i d WHERE d.post_id=p.ID AND d.meta_key=m.meta_key AND d.meta_id<>m.meta_id)",
                $this->table,$id,$draft,$revision,$digest,hash('sha256',$payload),$a->profile['subject'],$route,$actor,gmdate('Y-m-d H:i:s'),$payload,
                $this->db->postmeta,$this->db->posts,$draft,NewsletterDrafts::TYPE,$source['meta'],$source['key'],$source['history'],$this->db->postmeta);
            $saved=$this->db->query($sql);
            $confirmed=$this->row($id);
            if($confirmed){return $same($confirmed)?true:$this->error('campaign_conflict');}
            return $this->error($saved===0?'campaign_stale':'campaign_storage');
        }finally{$this->db->suppress_errors($old);}
    }

    /** Bounded summary only. Full artifact retrieved and checked separately. */
    public function recent(): array
    {
        return $this->page()['rows'] ?? [];
    }

    /** Seek from a private campaign ID using the existing (created_at,id) index. */
    public function page(array $cursor=[]): array|false
    {
        if(!$this->allowed()){return false;}
        $newer=isset($cursor['newer']);
        $order=$newer?'ASC':'DESC';
        $old=$this->db->suppress_errors(true);
        try{
            $condition='';
            $args=[$this->table];
            if($cursor){
                $id=$cursor['older']??$cursor['newer']??null;
                if(count($cursor)!==1||!is_string($id)||!self::validId($id)){return false;}
                $time=$this->db->get_var($this->db->prepare(
                    "SELECT created_at FROM %i WHERE id=%s AND state='draft'",$this->table,$id));
                if(!is_string($time)||$this->db->last_error!==''){return false;}
                $op=$newer?'>':'<';
                $condition=" AND (created_at $op %s OR (created_at=%s AND id $op %s))";
                array_push($args,$time,$time,$id);
            }
            $rows=$this->db->get_results($this->db->prepare(
                "SELECT id,state,draft_revision,subject,route_intent,created_at FROM %i WHERE state='draft' $condition
                 ORDER BY created_at $order,id $order LIMIT 21",...$args),ARRAY_A);
            if(!is_array($rows)||$this->db->last_error!==''||($cursor&&!$rows)){return false;}
            $more=count($rows)>20;
            if($more){array_pop($rows);}
            if($newer){$rows=array_reverse($rows);}
            return ['rows'=>$rows,'older'=>$newer||$more,'newer'=>$newer?$more:!empty($cursor)];
        }finally{$this->db->suppress_errors($old);}
    }
}
