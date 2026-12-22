<?php
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/** Local, deliberately unverified audience records. No delivery authority. */
final class Subscribers
{
    const STATE = 'yt_news_subscriber_schema';
    const SCHEMA = 1;
    const MAX_SUBSCRIBERS = 5000;
    private $db;
    private $foundation;
    private $people;
    private $members;
    private $lists;

    public function __construct($db, Foundation $foundation)
    {
        $this->db = $db;
        $this->foundation = $foundation;
        $this->people = $db->prefix . 'yt_news_subscribers';
        $this->members = $db->prefix . 'yt_news_memberships';
        $this->lists = $db->prefix . 'yt_news_lists';
    }

    private function error(string $code): \WP_Error { return new \WP_Error($code, __('Subscriber action not completed.', 'yt-news')); }
    private function names_valid(): bool
    {
        foreach ([$this->people, $this->members, $this->lists] as $name) {
            if (strlen($name) > 64 || !preg_match('/^[A-Za-z0-9_]+$/D', $name)) { return false; }
        }
        return true;
    }

    private function state(): array {
        $state = get_option(self::STATE, []);
        return is_array($state) ? $state : [];
    }
    private function save(string $phase, string $reason = ''): bool {
        $value = ['version' => $phase === 'ready' ? self::SCHEMA : 0, 'phase' => $phase, 'reason' => $reason];
        update_option(self::STATE, $value, false);
        return $this->state() === $value;
    }
    private function meta(string $table) {
        return $this->db->get_row($this->db->prepare('SELECT ENGINE,TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s', $table), ARRAY_A);
    }

    private function verify(string $table, array $columns, array $required): bool {
        $meta = $this->meta($table);
        if (!is_array($meta) || strcasecmp((string) $meta['ENGINE'], 'InnoDB') !== 0 || $meta['TABLE_COLLATION'] !== 'utf8mb4_bin') { return false; }
        $actual = $this->db->get_results('SHOW COLUMNS FROM `' . $table . '`', ARRAY_A);
        if (!is_array($actual) || count($actual) !== count($columns)) { return false; }
        foreach ($actual as $col) {
            $name = $col['Field'] ?? '';
            if (!isset($columns[$name]) || !preg_match($columns[$name], (string) $col['Type']) || $col['Null'] !== 'NO') { return false; }
        }
        $indexes = $this->db->get_results('SHOW INDEX FROM `' . $table . '`', ARRAY_A);
        if (!is_array($indexes)) { return false; }
        $keys = [];
        foreach ($indexes as $ix) {
            if ((int) $ix['Non_unique'] === 0 && $ix['Sub_part'] === null) { $keys[$ix['Key_name']][(int) $ix['Seq_in_index']] = $ix['Column_name']; }
        }
        foreach ($required as $name => $fields) {
            if (!isset($keys[$name])) { return false; }
            ksort($keys[$name]); if (array_values($keys[$name]) !== $fields) { return false; }
        }
        return true;
    }

    private function schema_ok(): bool {
        return $this->verify($this->people, [
            'id'=>'/^char\\(36\\)$/','email'=>'/^varchar\\(254\\)$/','canonical_key'=>'/^char\\(64\\)$/','folded_key'=>'/^char\\(64\\)$/',
            'status'=>'/^varchar\\(16\\)$/','created_at'=>'/^datetime$/','updated_at'=>'/^datetime$/'
        ], ['PRIMARY'=>['id'],'canonical_key'=>['canonical_key'],'folded_key'=>['folded_key']]) &&
        $this->verify($this->members, [
            'subscriber_id'=>'/^char\\(36\\)$/','list_id'=>'/^bigint(?:\\(\\d+\\))? unsigned$/','status'=>'/^varchar\\(16\\)$/','created_at'=>'/^datetime$/','updated_at'=>'/^datetime$/'
        ], ['PRIMARY'=>['subscriber_id','list_id']]);
    }

    public function readiness(): array {
        $state = $this->state();
        if (!$this->foundation->readiness()['ready'] || !$this->names_valid()) { return ['ready'=>false,'reason'=>'foundation_not_ready']; }
        if (($state['phase'] ?? '') !== 'ready' || ($state['version'] ?? 0) !== self::SCHEMA) { return ['ready'=>false,'reason'=>($state['reason'] ?? '') ?: ($state['phase'] ?? 'uninitialized')]; }
        $previous=$this->db->suppress_errors(true);
        try { $ok=$this->schema_ok(); } finally { $this->db->suppress_errors($previous); }
        return ['ready'=>$ok,'reason'=>$ok?'':'subscriber_schema'];
    }

    public function initialize() {
        if (!Access::can(Access::SETUP) || !$this->foundation->readiness()['ready'] || !$this->names_valid()) { return $this->error('not_ready'); }
        $previous=$this->db->suppress_errors(true);
        $lock='ytnews_sub_' . substr(hash('sha256', DB_NAME . ':' . $this->people),0,44);
        $locked=false;
        try {
            $locked=(string)$this->db->get_var($this->db->prepare('SELECT GET_LOCK(%s,0)',$lock))==='1';
            if (!$locked) { return $this->error('subscriber_lock'); }
            $state=$this->state();
            if (($state['phase']??'')==='ready') { return $this->readiness()['ready'] ? true : $this->error('subscriber_schema'); }
            // No silent resume/adoption of pre-existing tables or interrupted migrations.
            if ($state || $this->meta($this->people)!==null || $this->db->last_error!=='' || $this->meta($this->members)!==null || $this->db->last_error!=='') { return $this->error('subscriber_recovery'); }
            if (!$this->save('initializing')) { return $this->error('subscriber_state'); }
            $sql='CREATE TABLE `' . $this->people . '` (
                id char(36) NOT NULL, email varchar(254) NOT NULL, canonical_key char(64) NOT NULL, folded_key char(64) NOT NULL,
                status varchar(16) NOT NULL, created_at datetime NOT NULL, updated_at datetime NOT NULL,
                PRIMARY KEY (id), UNIQUE KEY canonical_key (canonical_key), UNIQUE KEY folded_key (folded_key)
                ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_bin';
            $sql2='CREATE TABLE `' . $this->members . '` (
                subscriber_id char(36) NOT NULL, list_id bigint unsigned NOT NULL, status varchar(16) NOT NULL,
                created_at datetime NOT NULL, updated_at datetime NOT NULL, PRIMARY KEY (subscriber_id,list_id), KEY list_id (list_id)
                ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_bin';
            if ($this->db->query($sql)===false || $this->db->query($sql2)===false || !$this->schema_ok()) { $this->save('blocked','subscriber_schema'); return $this->error('subscriber_schema'); }
            $id=wp_generate_uuid4(); $now=gmdate('Y-m-d H:i:s'); $mail=$id.'@example.invalid';
            if ($this->db->query('START TRANSACTION')===false) { $this->save('blocked','subscriber_transaction'); return $this->error('subscriber_transaction'); }
            $a=false; $b=false; $rolled=false;
            try {
                $a=$this->db->insert($this->people,['id'=>$id,'email'=>$mail,'canonical_key'=>hash('sha256',$mail),'folded_key'=>hash('sha256',strtolower($mail)),'status'=>'probe','created_at'=>$now,'updated_at'=>$now],['%s','%s','%s','%s','%s','%s','%s']);
                // ID zero is reserved solely for this rollback probe; never a valid membership.
                if ($a===1) { $b=$this->db->insert($this->members,['subscriber_id'=>$id,'list_id'=>0,'status'=>'probe','created_at'=>$now,'updated_at'=>$now],['%s','%d','%s','%s','%s']); }
            } finally { $rolled=$this->db->query('ROLLBACK')!==false; }
            $left1=$this->db->get_var('SELECT COUNT(*) FROM `'.$this->people.'`');
            $left2=$this->db->get_var('SELECT COUNT(*) FROM `'.$this->members.'`');
            if ($a!==1 || $b!==1 || !$rolled || (string)$left1!=='0' || (string)$left2!=='0') { $this->save('blocked','subscriber_transaction'); return $this->error('subscriber_transaction'); }
            if (!$this->save('ready')) { return $this->error('subscriber_state'); }
            return true;
        } finally {
            if ($locked) { $this->db->get_var($this->db->prepare('SELECT RELEASE_LOCK(%s)',$lock)); }
            $this->db->suppress_errors($previous);
        }
    }

    private function allowed(): bool { return current_user_can(Foundation::CAP) && $this->readiness()['ready']; }
    public static function valid_id(string $id): bool { return preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/D',$id)===1; }

    /** Convert UTF-8 domain names to ASCII without changing the mailbox local-part.
     * Preserve the existing ASCII path for stored identities; Unicode input requires PHP intl.
     */
    public static function canonical(string $input) {
        if (preg_match('/[\x00-\x1f\x7f]/',$input)) { return false; }
        $input=trim($input,' ');
        if (strlen($input)>1024 || substr_count($input,'@')!==1) { return false; }
        [$local,$domain]=explode('@',$input,2);
        if (strlen($local)<1 || strlen($local)>64 || !preg_match("/^[A-Za-z0-9!#$%&'*+\\/=?^_`{|}~.-]+$/D",$local) || $local[0]==='.' || substr($local,-1)==='.' || str_contains($local,'..')) { return false; }
        if (preg_match('/[^\x00-\x7f]/',$domain)) {
            if (preg_match('//u',$domain)!==1 || !function_exists('idn_to_ascii')) { return false; }
            $info=[];
            $ascii=idn_to_ascii($domain,IDNA_NONTRANSITIONAL_TO_ASCII|IDNA_USE_STD3_RULES|IDNA_CHECK_BIDI|IDNA_CHECK_CONTEXTJ,INTL_IDNA_VARIANT_UTS46,$info);
            if (!is_string($ascii) || ($info['errors']??null)!==0) { return false; }
            $domain=$ascii;
        }
        $domain=strtolower($domain);
        if (strlen($local.'@'.$domain)>254 || strlen($domain)>253 || !str_contains($domain,'.')) { return false; }
        foreach (explode('.',$domain) as $label) { if (!preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/D',$label)) { return false; } }
        // Reserve .invalid for rehearsals. Do not present numeric hosts or local test domains as real.
        $tld=substr($domain,strrpos($domain,'.')+1);
        if (!preg_match('/^(?:[a-z]{2,63}|xn--[a-z0-9-]+)$/D',$tld)
            || in_array($tld,['test','example','localhost','local'],true)) { return false; }
        return $local.'@'.$domain;
    }

    /** Classify only canonical mailboxes. An ordinary address is never evidence of consent. */
    public static function isTestAddress(string $email): bool {
        return str_ends_with(strtolower($email), '.invalid');
    }

    /** One slot per stored identity, regardless of list count. Erasure markers hold no address. */
    public function subscriber_count(): ?int {
        if (!current_user_can(Foundation::CAP) || !$this->names_valid()) { return null; }
        $previous=$this->db->suppress_errors(true);
        try {
            $count=$this->db->get_var($this->db->prepare('SELECT COUNT(*) FROM %i WHERE status<>%s',$this->people,'erased'));
            return $this->db->last_error==='' && $count!==null && ctype_digit((string)$count) ? (int)$count : null;
        } finally { $this->db->suppress_errors($previous); }
    }

    public function create(string $input, ?string &$createdId=null) {
        $createdId=null;
        if (!$this->allowed()) { return $this->error('not_ready'); }
        $email=self::canonical($input);
        if ($email===false) { return $this->error('invalid_email'); }
        $exact=hash('sha256',$email); $fold=hash('sha256',strtolower($email)); $now=gmdate('Y-m-d H:i:s');
        $previous=$this->db->suppress_errors(true);$markers=new SuppressionKeys($this->db);
        try {
            if(!$markers->acquire()){return $this->error('marker_busy');}
            $blocked=$markers->match($email);if($blocked===null){return $this->error('marker_storage');}if($blocked){return $this->error('subscriber_suppressed');}
            $count=$this->subscriber_count();
            if ($count===null) { return $this->error('subscriber_read'); }
            $row=$this->db->get_row($this->db->prepare('SELECT id,email,canonical_key,status FROM `'.$this->people.'` WHERE folded_key=%s',$fold),ARRAY_A);
            if ($this->db->last_error!=='') { return $this->error('subscriber_read'); }
            if ($row===null) {
                if ($count>=self::MAX_SUBSCRIBERS) { return $this->error('subscriber_limit'); }
                $id=wp_generate_uuid4();
                if (!$markers->insert_unverified($id,$email,$now)) { return $this->error('subscriber_write'); }
                $createdId=$id;
                return true;
            }
            if (is_array($row) && in_array($row['status'],['suppressed','erased'],true)) { return $this->error('subscriber_suppressed'); }
            if (is_array($row) && $row['email']===$email && $row['canonical_key']===$exact) { return $this->error('subscriber_exists'); }
            if (is_array($row) && strtolower($row['email'])===strtolower($email)) {
                // Never merge case variants or mark them verified. Persist the ambiguity before reporting it.
                $changed=$this->db->update($this->people,['status'=>'review','updated_at'=>$now],['id'=>$row['id'],'status'=>'unverified'],['%s','%s'],['%s','%s']);
                if ($changed===1 || ($changed===0 && $row['status']==='review')) { return $this->error('case_collision'); }
                return $this->error('subscriber_write');
            }
            return $this->error('subscriber_write');
        } finally { $markers->release();$this->db->suppress_errors($previous); }
    }

    /** Bounded directory query; list membership is administrative, never delivery eligibility. */
    public function search(string $query='',string $status='',int $list=0,int $page=1,string $type='') {
        if (!$this->allowed()) { return $this->error('not_ready'); }
        $query=trim($query);
        // Full Unicode mailbox searches use the same normalized identity as admission.
        if (str_contains($query,'@') && ($mail=self::canonical($query))!==false) { $query=$mail; }
        if (strlen($query)>254 || preg_match('/[\x00-\x1f\x7f]/',$query) || preg_match('//u',$query)!==1 ||
            !in_array($type,['','real','test'],true)||!in_array($status,['','unverified','review','suppressed','erased'],true)||$list<0||$page<1||$page>2000) { return $this->error('invalid_search'); }
        $previous=$this->db->suppress_errors(true);
        try {
            $sql='SELECT p.id,p.email,p.status,p.created_at FROM `'.$this->people.'` p';
            $where=[];$args=[];
            if($query!==''){$where[]='LOWER(p.email) LIKE %s';$args[]='%'.$this->db->esc_like(strtolower($query)).'%';}
            if($status!==''){$where[]='p.status=%s';$args[]=$status;}
            if($type!==''){
                // Erasure removes the address and its type. Keep the marker visible only under All addresses.
                $where[]='p.status<>%s AND LOWER(p.email) '.($type==='test'?'LIKE':'NOT LIKE').' %s';
                array_push($args,'erased','%.invalid');
            }
            if($list>0){$where[]='EXISTS (SELECT 1 FROM `'.$this->members.'` m WHERE m.subscriber_id=p.id AND m.list_id=%d AND m.status=%s)';$args[]=$list;$args[]='pending';}
            if($where){$sql.=' WHERE '.implode(' AND ',$where);}
            $sql.=' ORDER BY p.created_at DESC,p.id DESC LIMIT 51 OFFSET %d';$args[]=($page-1)*50;
            $rows=$this->db->get_results($this->db->prepare($sql,...$args),ARRAY_A);
            if(!is_array($rows)||$this->db->last_error!==''){return $this->error('subscriber_read');}
            return ['rows'=>array_slice($rows,0,50),'more'=>count($rows)>50,'page'=>$page];
        } finally { $this->db->suppress_errors($previous); }
    }

    /** Latest list choices, plus a selected older list if supplied. */
    public function filter_lists(int $selected=0) {
        if(!$this->allowed()||$selected<0){return $this->error('not_ready');}
        $p=$this->db->suppress_errors(true);
        try{
            $rows=$this->db->get_results('SELECT id,title,status FROM `'.$this->lists.'` WHERE status IN (\'active\',\'archived\') ORDER BY id DESC LIMIT 100',ARRAY_A);
            if(!is_array($rows)||$this->db->last_error!==''){return $this->error('subscriber_read');}
            if($selected>0&&!in_array($selected,array_map(static fn($r)=>(int)$r['id'],$rows),true)){
                $r=$this->db->get_row($this->db->prepare('SELECT id,title,status FROM `'.$this->lists.'` WHERE id=%d AND status IN (%s,%s)',$selected,'active','archived'),ARRAY_A);
                if(!is_array($r)||$this->db->last_error!==''){return $this->error('invalid_search');}
                $rows[]=$r;
            }
            return $rows;
        }finally{$this->db->suppress_errors($p);}
    }

    public function detail(string $id) {
        if (!$this->allowed() || !self::valid_id($id)) { return $this->error('not_ready'); }
        $previous=$this->db->suppress_errors(true);
        try {
            $row=$this->db->get_row($this->db->prepare('SELECT id,email,status,updated_at FROM `'.$this->people.'` WHERE id=%s',$id),ARRAY_A);
            if (!is_array($row)) { return $this->error('subscriber_read'); }
            $members=$this->db->get_results($this->db->prepare('SELECT m.list_id,m.status AS membership,l.title,l.purpose_version,l.status AS list_status FROM `'.$this->members.'` m LEFT JOIN `'.$this->lists.'` l ON l.id=m.list_id WHERE m.subscriber_id=%s ORDER BY m.list_id LIMIT 100',$id),ARRAY_A);
            if (!is_array($members) || $this->db->last_error!=='') { return $this->error('subscriber_read'); }
            $lists=$this->db->get_results('SELECT id,title FROM `'.$this->lists.'` WHERE status=\'active\' ORDER BY id DESC LIMIT 100',ARRAY_A);
            if (!is_array($members) || !is_array($lists) || $this->db->last_error!=='') { return $this->error('subscriber_read'); }
            return ['row'=>$row,'members'=>$members,'lists'=>$lists];
        } finally { $this->db->suppress_errors($previous); }
    }

    /** Permanent local block for an existing record; never implies consent or sends email. */
    public function suppress(string $id) {
        if (!$this->allowed() || !self::valid_id($id)) { return $this->error('not_ready'); }
        $previous=$this->db->suppress_errors(true);
        try {
            // A conditional atomic update cannot overwrite a suppression or unknown future state.
            $changed=$this->db->query($this->db->prepare(
                'UPDATE `'.$this->people.'` SET status=%s, updated_at=%s WHERE id=%s AND status IN (%s,%s)',
                'suppressed',gmdate('Y-m-d H:i:s'),$id,'unverified','review'
            ));
            if ($changed===1) { return true; }
            if ($changed===false || $this->db->last_error!=='') { return $this->error('suppression_uncertain'); }
            $row=$this->db->get_row($this->db->prepare('SELECT status FROM `'.$this->people.'` WHERE id=%s',$id),ARRAY_A);
            return is_array($row)&&$row['status']==='suppressed'&&$this->db->last_error==='' ? true : $this->error('suppression_blocked');
        } finally { $this->db->suppress_errors($previous); }
    }

    private function privacy_allowed(): bool {
        return Access::can(Access::PRIVACY) && $this->allowed();
    }
    public function marker_status(): string {return $this->privacy_allowed()?(new SuppressionKeys($this->db))->status():'blocked';}
    public function marker_backup_location(): string {return Access::can(Access::SETUP)&&$this->privacy_allowed()?(new SuppressionKeys($this->db))->backup_location():'';}
    public function initialize_markers(){return $this->privacy_allowed()?(new SuppressionKeys($this->db))->initialize():$this->error('not_ready');}

    /**
     * Caller already checked the privacy capability and opened the transaction.
     * A verified erasure holds the marker lock shared with audience capture.
     * Never export another identity or any internal proof/address fingerprint.
     */
    private function candidateHistory(string $id,?string $eraseSession=null): ?array
    {
        $table=CampaignAudience::privacyTable($this->db);
        if($table===false){return null;}
        if($table===null){return [];}
        $result=[];$after='';
        // A canonical UUID cannot be escaped in our JSON. Read small batches,
        // validate each full envelope and reject partial exports or erasures.
        do {
            $rows=$this->db->get_results($this->db->prepare(
                'SELECT id,campaign_id,digest,created_at,IF(OCTET_LENGTH(payload)<=%d,payload,NULL) AS payload
                 FROM %i WHERE id>%s AND LOCATE(BINARY %s,BINARY payload)>0 ORDER BY id LIMIT 2'.($eraseSession!==null?' FOR UPDATE':''),
                CampaignAudiencePlan::MAX_PAYLOAD,$table,$after,'"id":"'.$id.'"'),ARRAY_A);
            if(!is_array($rows)||$this->db->last_error!==''){return null;}
            foreach($rows as $record){
                $after=$record['id'];
                if(!Campaigns::validId($after)||!is_string($record['payload'])||!is_string($record['digest'])||($eraseSession===null&&count($result)>=1000)){return null;}
                $plan=CampaignAudiencePlan::open($record['payload'],$record['digest'],true);
                if(!$plan||$record['campaign_id']!==$plan['campaign']){return null;}
                if($eraseSession===null){
                    $origins=[];
                    foreach($plan['recipients'] as $person){
                        if($person['id']!==$id){continue;}
                        foreach($person['origins'] as $origin){$origins[]=['list_id'=>$origin['list'],'purpose_version'=>$origin['version']];}
                    }
                    if(!$origins){return null;}
                    $result[]=['prepared_at'=>$record['created_at'],'origins'=>$origins,
                        'rehearsal_only'=>!in_array($plan['mode'],[CampaignAudiencePlan::SUBSCRIBERS,CampaignAudiencePlan::RETIRED],true)];
                }else{
                    // Export has a size limit. Erasure streams all batches without retaining the history.
                    $payload=CampaignAudiencePlan::redact($plan,$id);
                    if($payload===null||$this->db->query($this->db->prepare(
                        'UPDATE %i SET payload=%s,digest=%s WHERE id=%s AND digest=%s AND '.Retirement::session_condition($eraseSession),
                        $table,$payload,hash('sha256',$payload),$after,$record['digest']))!==1){return null;}
                }
            }
        }while(count($rows)===2);
        return $result;
    }

    /** Administrator-only consistent, bounded snapshot; no hashes, secrets or other subscribers. */
    public function privacy_export(string $id,?string $expected_key=null) {
        // The developer download must never expose an ordinary subscriber, even with a known email digest.
        return $this->privacy_snapshot($id,$expected_key,false);
    }

    /** Consume this administrator's single-use permission before building a private download. */
    public function verified_export(string $id,string $request) {
        if(!$this->privacy_allowed()){return $this->error('not_ready');}
        $grant=(new PrivacyRequests($this->db,$this))->action('consume',$id,$request);
        if(is_wp_error($grant)){return $grant;}
        $result=$this->privacy_snapshot($id,$grant['key'],true);
        return is_wp_error($result)?$this->error('request_export_failed'):$result;
    }

    private function privacy_snapshot(string $id,?string $expected_key,bool $verified) {
        if (!$this->privacy_allowed() || !self::valid_id($id) || ($expected_key===null&&!Access::can(Access::SETUP))) { return $this->error('not_ready'); }
        $previous=$this->db->suppress_errors(true); $started=false; $done=false;
        try {
            if ($this->db->query('START TRANSACTION')===false) { return $this->error('privacy_read'); }
            $started=true;
            $row=$this->db->get_row($this->db->prepare('SELECT id,email,status,created_at,updated_at,canonical_key FROM `'.$this->people.'` WHERE id=%s FOR UPDATE',$id),ARRAY_A);
            if (!is_array($row) || $this->db->last_error!=='') { return $this->error('privacy_read'); }
            $ordinary=$row['status']!=='erased'&&!self::isTestAddress($row['email']);
            if($ordinary&&!$verified){return $this->error('privacy_test_only');}
            if($row['status']!=='erased'&&(self::canonical($row['email'])!==$row['email']||!hash_equals(hash('sha256',$row['email']),$row['canonical_key']))){return $this->error('privacy_read');}
            if($expected_key!==null&&($row['status']==='erased'||!hash_equals($expected_key,hash('sha256',$row['email'])))){return $this->error('privacy_read');}
            $members=$this->db->get_results($this->db->prepare('SELECT m.list_id,m.status AS association,m.created_at,m.updated_at,l.title AS list_title,l.status AS list_status FROM `'.$this->members.'` m LEFT JOIN `'.$this->lists.'` l ON l.id=m.list_id WHERE m.subscriber_id=%s ORDER BY m.list_id LIMIT 1001',$id),ARRAY_A);
            if (!is_array($members) || $this->db->last_error!=='') { return $this->error('privacy_read'); }
            if (count($members)>1000) { return $this->error('privacy_limit'); }
            $test_table=ConsentTest::privacy_table($this->db);
            if ($test_table===false) { return $this->error('privacy_read'); }
            $tests=[];
            if (is_string($test_table)) {
                $tests=$this->db->get_results($this->db->prepare('SELECT list_id,version,status,issued_at,expires_at,confirmed_at FROM `'.$test_table.'` WHERE subscriber_id=%s ORDER BY issued_at LIMIT 1001',$id),ARRAY_A);
                if (!is_array($tests)||$this->db->last_error!=='') { return $this->error('privacy_read'); }
                if (count($tests)>1000) { return $this->error('privacy_limit'); }
            }

            $local_table=LocalConsent::privacy_table($this->db);$local_events=[];
            if ($local_table===false) { return $this->error('privacy_read'); }
            if (is_string($local_table)) {
                // Each confirmed list can gain a withdrawal after the regular request budget is exhausted.
                $eventLimit=$ordinary?2000:1000;
                $local_events=$this->db->get_results($this->db->prepare('SELECT id,list_id,version,kind,state,source,generation,ref_id,created_at,expires_at FROM `'.$local_table.'` WHERE subscriber_id=%s ORDER BY id LIMIT %d',$id,$eventLimit+1),ARRAY_A);
                if (!is_array($local_events)||$this->db->last_error!==''||count($local_events)>$eventLimit) { return $this->error('privacy_read'); }
            }
            $legacy_table=LegacyEvidence::privacy_table($this->db);$legacy_records=[];
            if($legacy_table===false){return $this->error('privacy_read');}
            if(is_string($legacy_table)){
                $legacy_records=$this->db->get_results($this->db->prepare('SELECT id,list_id,version,source,evidence_ref,verified_at,reviewed_at FROM `'.$legacy_table.'` WHERE subscriber_id=%s ORDER BY id LIMIT 1001',$id),ARRAY_A);
                if(!is_array($legacy_records)||$this->db->last_error!==''||count($legacy_records)>1000){return $this->error('privacy_read');}
            }
            $request_table=PrivacyRequests::privacy_table($this->db);$requests=[];
            if($request_table===false){return $this->error('privacy_read');}
            if(is_string($request_table)){
                $requests=$this->db->get_results($this->db->prepare('SELECT id,kind,status,created_at,verified_at,expires_at,closed_at FROM `'.$request_table.'` WHERE subscriber_id=%s ORDER BY created_at,id LIMIT 1001',$id),ARRAY_A);
                if(!is_array($requests)||$this->db->last_error!==''||count($requests)>1000){return $this->error('privacy_read');}
            }
            $candidates=$this->candidateHistory($id);
            if($candidates===null || in_array($ordinary,array_column($candidates,'rehearsal_only'),true)){
                return $this->error('privacy_read');
            }
            $done=$this->db->query('COMMIT')!==false;
            if (!$done) { return $this->error('privacy_read'); }
            $marker_kind=$row['status']==='erased'?(hash_equals(SuppressionKeys::sentinel($id),$row['canonical_key'])?'keyed_v1':'legacy_folded_digest'):null;unset($row['canonical_key']);
            if ($row['status']==='erased') { $row['email']=null; $row['created_at']=null; }
            if ($ordinary) {
                // A real profile cannot have rehearsal evidence. Do not mix histories or return an incomplete file.
                if ($tests || $legacy_records) { return $this->error('privacy_read'); }
                foreach ($local_events as $event) {
                    if ($event['source']!=='double_opt_in') { return $this->error('privacy_read'); }
                }
                return [
                    'format'=>'yt-news-subscriber-v1','timestamps'=>'UTC','subscriber'=>$row,
                    'list_associations'=>$members,'privacy_requests'=>$requests,'consent_evidence'=>$local_events,
                    'newsletter_selections'=>$candidates,
                    'delivery_eligible'=>false,'suppression_fingerprint_retained'=>$row['status']==='suppressed',
                    'scope'=>'Local YT News subscriber data. Internal matching digests are excluded.'
                ];
            }
            return [
                'format'=>'yt-news-local-subscriber-v1','timestamps'=>'UTC','subscriber'=>$row,
                'list_associations'=>$members,'audience_rehearsals'=>$candidates,'consent_evidence'=>[],'simulated_consent_tests'=>$tests,'local_fixture_events'=>$local_events,'legacy_fixture_evidence'=>$legacy_records,'privacy_fixture_requests'=>$requests,
                'delivery_eligible'=>false,'suppression_fingerprint_retained'=>in_array($row['status'],['suppressed','erased'],true),'suppression_marker_kind'=>$marker_kind,
                'scope'=>'Local test records and audience rehearsals. Internal matching digests are excluded. No live delivery.'
            ];
        } finally {
            if ($started && !$done) { $this->db->query('ROLLBACK'); }
            $this->db->suppress_errors($previous);
        }
    }

    /** Conservative retention cleanup: only unused synthetic profiles, never consent or suppression history. */
    private function unused_tables() {
        $tables=[$this->members];
        foreach([ConsentTest::privacy_table($this->db),LocalConsent::privacy_table($this->db),LegacyEvidence::privacy_table($this->db),PrivacyRequests::privacy_table($this->db)] as $table){
            if($table===false){return false;}
            if(is_string($table)){$tables[]=$table;}
        }
        foreach($tables as $table){if(strlen($table)>64||!preg_match('/^[A-Za-z0-9_]+$/D',$table)){return false;}}
        return $tables;
    }
    private function unused_rows(array $tables,bool $lock,array $policy) {
        $cut=RetentionPolicy::cutoffs($policy['values']);if($cut===null){return false;}
        $cutoff=$cut['pending'];
        $sql='SELECT p.id,p.email,p.canonical_key,p.folded_key,p.created_at,p.updated_at FROM `'.$this->people.'` p WHERE p.status=%s AND LOWER(p.email) LIKE %s AND p.created_at<=%s AND p.updated_at<=%s';
        foreach($tables as $table){$sql.=' AND NOT EXISTS (SELECT 1 FROM `'.$table.'` r WHERE r.subscriber_id=p.id)';}
        $holds=RetentionHold::subjects($this->db);
        if($holds['state']!=='ready'){return false;}
        if($holds['ids']){$sql.=' AND p.id NOT IN ('.implode(',',array_fill(0,count($holds['ids']),'%s')).')';}
        $sql.=' ORDER BY p.created_at,p.id LIMIT 25'.($lock?' FOR UPDATE':'');
        $rows=$this->db->get_results($this->db->prepare($sql,'unverified','%.invalid',$cutoff,$cutoff,...$holds['ids']),ARRAY_A);
        if(!is_array($rows)||$this->db->last_error!==''){return false;}
        foreach($rows as $row){
            if(!self::valid_id($row['id'])||!str_ends_with(strtolower($row['email']),'.invalid')||self::canonical($row['email'])!==$row['email']
                ||!hash_equals(hash('sha256',$row['email']),$row['canonical_key'])||!hash_equals(hash('sha256',strtolower($row['email'])),$row['folded_key'])){return false;}
        }
        return $rows;
    }
    private function unused_revision(array $rows,array $policy): string {
        // Bind the reviewed batch to this administrator/site without including row data in the token.
        return hash_hmac('sha256',serialize(['unused-v2',get_current_blog_id(),get_current_user_id(),$policy['revision'],$rows]),wp_salt('nonce'));
    }
    public function unused_preview() {
        if(!Access::can(Access::SETUP)||!$this->privacy_allowed()){return $this->error('not_ready');}
        $p=$this->db->suppress_errors(true);
        try{
            $tables=$this->unused_tables();
            if($tables===false){return $this->error('unused_storage');}
            $policy=RetentionPolicy::read($this->db);if($policy===null){return $this->error('policy_storage');}
            $rows=$this->unused_rows($tables,false,$policy);
            if($rows===false){return $this->error('unused_storage');}
            return ['count'=>count($rows),'revision'=>$this->unused_revision($rows,$policy),'days'=>$policy['values']['pending_days'],'records'=>array_map(static fn(array $r):array=>['email'=>$r['email'],'updated_at'=>$r['updated_at']],$rows)];
        }finally{$this->db->suppress_errors($p);}
    }
    public function cleanup_unused(string $revision,bool $ack) {
        if(!Access::can(Access::SETUP)||!$this->privacy_allowed()||!$ack||!preg_match('/^[0-9a-f]{64}$/D',$revision)){return $this->error('not_ready');}
        $p=$this->db->suppress_errors(true);$markers=new SuppressionKeys($this->db);$started=false;$done=false;
        try{
            if(!$markers->acquire()){return $this->error('marker_busy');}
            if(!RetentionHold::permits_removal($this->db)){return $this->error('retention_hold');}
            if($markers->status()==='blocked'){return $this->error('marker_storage');}
            $tables=$this->unused_tables();if($tables===false){return $this->error('unused_storage');}
            if($this->db->query('START TRANSACTION')===false){return $this->error('unused_storage');}$started=true;
            $policy=RetentionPolicy::read($this->db);if($policy===null){return $this->error('policy_storage');}
            $rows=$this->unused_rows($tables,true,$policy);
            if($rows===false){return $this->error('unused_storage');}
            if(!hash_equals($this->unused_revision($rows,$policy),$revision)){return $this->error('unused_changed');}
            // Owning services lock the parent before creating associations or evidence.
            // Recheck every known store with current locking reads after parent locks are held.
            $tables=$this->unused_tables();if($tables===false){return $this->error('unused_storage');}
            foreach($rows as $row){
                if(!RetentionHold::subject_permits_removal($this->db,$row['id'])){return $this->error('subject_hold');}
                if($markers->match($row['email'])!==false){return $this->error('marker_storage');}
                foreach($tables as $table){
                    $found=$this->db->get_var($this->db->prepare('SELECT 1 FROM `'.$table.'` WHERE subscriber_id=%s LIMIT 1 FOR UPDATE',$row['id']));
                    if($this->db->last_error!==''||$found!==null){return $this->error('unused_changed');}
                }
            }
            foreach($rows as $row){
                $n=$this->db->query($this->db->prepare('DELETE FROM `'.$this->people.'` WHERE id=%s AND status=%s AND canonical_key=%s AND folded_key=%s AND created_at=%s AND updated_at=%s',$row['id'],'unverified',$row['canonical_key'],$row['folded_key'],$row['created_at'],$row['updated_at']));
                if($n!==1||$this->db->last_error!==''){return $this->error('unused_storage');}
            }
            if(count($rows)>0&&!AuditTrail::record($this->db,'unused_cleanup',count($rows))){return $this->error('audit_unavailable');}
            $done=$this->db->query('COMMIT')!==false;
            return $done?count($rows):$this->error('unused_uncertain');
        }finally{if($started&&!$done){$this->db->query('ROLLBACK');}$markers->release();$this->db->suppress_errors($p);}
    }

    /** The original rehearsal API remains limited to test addresses. */
    public function erase_synthetic(string $id,string $request,bool $ack) {
        return $this->erase_verified($id,$request,$ack,true);
    }

    /** Remove a blocked record only after a verified request. Keep the keyed block in place. */
    public function erase_verified(string $id,string $request,bool $ack,bool $test_only=false) {
        if (!$this->privacy_allowed() || !self::valid_id($id) || !self::valid_id($request) || !$ack) { return $this->error('not_ready'); }
        $previous=$this->db->suppress_errors(true); $started=false; $done=false;$markers=new SuppressionKeys($this->db);
        try {
            $session=(string)$this->db->get_var('SELECT CONNECTION_ID()');
            if(!preg_match('/\A[1-9][0-9]{0,19}\z/',$session)||$this->db->last_error!==''){return $this->error('privacy_write');}
            if(!$markers->acquire()){return $this->error('marker_busy');}
            if(!RetentionHold::permits_removal($this->db)){return $this->error('retention_hold');}
            if(!RetentionHold::subject_permits_removal($this->db,$id)){return $this->error('subject_hold');}
            if((string)$this->db->get_var('SELECT CONNECTION_ID()')!==$session){return $this->error('privacy_write');}
            if ($this->db->query('START TRANSACTION')===false) { return $this->error('privacy_write'); }
            $started=true;
            $row=$this->db->get_row($this->db->prepare('SELECT email,status,canonical_key,folded_key FROM `'.$this->people.'` WHERE id=%s FOR UPDATE',$id),ARRAY_A);
            if (!is_array($row) || $this->db->last_error!=='') { return $this->error('privacy_write'); }
            $test_table=ConsentTest::privacy_table($this->db);
            if ($test_table===false) { return $this->error('privacy_write'); }
            $local_table=LocalConsent::privacy_table($this->db);
            if ($local_table===false) { return $this->error('privacy_write'); }
            $legacy_table=LegacyEvidence::privacy_table($this->db);
            if($legacy_table===false){return $this->error('privacy_write');}
            $request_table=PrivacyRequests::privacy_table($this->db);
            if(!is_string($request_table)){return $this->error('request_storage');}
            if($row['status']==='erased'){return $this->error('request_unavailable');}
            if ($row['status']!=='suppressed' || self::canonical($row['email'])!==$row['email']) { return $this->error('erase_blocked'); }
            $test=self::isTestAddress($row['email']);
            if($test_only&&!$test){return $this->error('privacy_test_only');}
            if (!hash_equals(hash('sha256',strtolower($row['email'])),$row['folded_key']) || !hash_equals(hash('sha256',$row['email']),$row['canonical_key'])) { return $this->error('privacy_write'); }
            // Authorization is checked on the same connection/transaction as minimization.
            $verified=$this->db->get_row($this->db->prepare('SELECT status,subject_key,verified_at,expires_at FROM `'.$request_table.'` WHERE id=%s AND subscriber_id=%s AND owner_id=%d AND kind=%s FOR UPDATE',$request,$id,get_current_user_id(),'erase'),ARRAY_A);
            $now=gmdate('Y-m-d H:i:s');
            if(!is_array($verified)||$this->db->last_error!==''||$verified['status']!=='verified'||$verified['verified_at']===null||$verified['verified_at']>$now||$verified['expires_at']<=$now||!hash_equals($row['canonical_key'],$verified['subject_key'])){return $this->error('request_unavailable');}

            $marker=$markers->marker($row['email']);if($marker===null){return $this->error('marker_storage');}
            if($this->candidateHistory($id,$session)===null||(string)$this->db->get_var('SELECT CONNECTION_ID()')!==$session){return $this->error('privacy_write');}
            // wpdb may reconnect and replay a statement after our transaction has rolled back.
            // Bind every mutation, including the journal entry, to the original connection.
            $guard=Retirement::session_condition($session);
            $changed=$this->db->query($this->db->prepare(
                'UPDATE %i SET email=%s,canonical_key=%s,folded_key=%s,status=%s,created_at=%s,updated_at=%s
                 WHERE id=%s AND status=%s AND '.$guard,
                $this->people,'',SuppressionKeys::sentinel($id),$marker,'erased',$now,$now,$id,'suppressed'));
            if($changed!==1){return $this->error('privacy_write');}
            foreach([$this->members,$test_table,$local_table,$legacy_table] as $table){
                if(!is_string($table)){continue;}
                if($this->db->query($this->db->prepare('DELETE FROM %i WHERE subscriber_id=%s AND '.$guard,$table,$id))===false
                    ||(string)$this->db->get_var($this->db->prepare('SELECT COUNT(*) FROM %i WHERE subscriber_id=%s',$table,$id))!=='0'
                    ||$this->db->last_error!==''){return $this->error('privacy_write');}
            }
            // Consume exactly the verified erasure request before cancelling all other open requests.
            if($this->db->query($this->db->prepare('UPDATE %i SET status=%s,closed_at=%s,subject_key=%s WHERE id=%s AND subscriber_id=%s AND status=%s AND '.$guard,
                    $request_table,'consumed',$now,'',$request,$id,'verified'))!==1
                ||$this->db->query($this->db->prepare('UPDATE %i SET status=%s,closed_at=%s,subject_key=%s WHERE subscriber_id=%s AND status IN (%s,%s) AND '.$guard,
                    $request_table,'cancelled',$now,'',$id,'pending','verified'))===false
                ||$this->db->query($this->db->prepare('UPDATE %i SET subject_key=%s WHERE subscriber_id=%s AND '.$guard,$request_table,'',$id))===false){return $this->error('privacy_write');}
            $open=$this->db->get_var($this->db->prepare('SELECT COUNT(*) FROM `'.$request_table.'` WHERE subscriber_id=%s AND (subject_key<>%s OR status IN (%s,%s))',$id,'','pending','verified'));
            if((string)$open!=='0'||$this->db->last_error!==''){return $this->error('privacy_write');}
            $after=$this->db->get_row($this->db->prepare('SELECT email,canonical_key,folded_key,status FROM `'.$this->people.'` WHERE id=%s',$id),ARRAY_A);
            if(!is_array($after)||$this->db->last_error!==''||$after['email']!==''||$after['status']!=='erased'||!hash_equals(SuppressionKeys::sentinel($id),$after['canonical_key'])||!hash_equals($marker,$after['folded_key'])){return $this->error('privacy_write');}
            if(!AuditTrail::record($this->db,$test?'test_erasure':'subscriber_erasure',1,$session)){return $this->error('audit_unavailable');}
            $done=(string)$this->db->get_var('SELECT CONNECTION_ID()')===$session
                &&$this->db->query('COMMIT')!==false
                &&(string)$this->db->get_var('SELECT CONNECTION_ID()')===$session;
            return $done?true:$this->error('privacy_uncertain');
        } finally {
            if ($started && !$done) { $this->db->query('ROLLBACK'); }
            $markers->release();
            $this->db->suppress_errors($previous);
        }
    }

    public function membership(string $id,int $list_id,bool $remove) {
        if (!$this->allowed() || !self::valid_id($id) || $list_id<1) { return $this->error('not_ready'); }
        $previous=$this->db->suppress_errors(true); $started=false; $committed=false;
        try {
            if ($this->db->query('START TRANSACTION')===false) { return $this->error('subscriber_transaction'); }
            $started=true;
            $person=$this->db->get_row($this->db->prepare('SELECT status FROM `'.$this->people.'` WHERE id=%s FOR UPDATE',$id),ARRAY_A);
            $list=$this->db->get_row($this->db->prepare('SELECT status FROM `'.$this->lists.'` WHERE id=%d FOR UPDATE',$list_id),ARRAY_A);
            if (!is_array($person) || $person['status']==='erased' || (!$remove && ($person['status']!=='unverified' || !is_array($list) || $list['status']!=='active'))) { return $this->error('membership_blocked'); }
            $exists=$this->db->get_row($this->db->prepare('SELECT status FROM `'.$this->members.'` WHERE subscriber_id=%s AND list_id=%d FOR UPDATE',$id,$list_id),ARRAY_A);
            if ($this->db->last_error!=='') { return $this->error('membership_write'); }
            $now=gmdate('Y-m-d H:i:s');
            if ($remove) {
                if (is_array($exists) && $exists['status']!=='removed' && $this->db->update($this->members,['status'=>'removed','updated_at'=>$now],['subscriber_id'=>$id,'list_id'=>$list_id],['%s','%s'],['%s','%d'])!==1) { return $this->error('membership_write'); }
            } elseif (!is_array($exists)) {
                if ($this->db->insert($this->members,['subscriber_id'=>$id,'list_id'=>$list_id,'status'=>'pending','created_at'=>$now,'updated_at'=>$now],['%s','%d','%s','%s','%s'])!==1) { return $this->error('membership_write'); }
            } elseif ($exists['status']==='removed') {
                // Do not reactivate a removed membership; future consent workflow owns re-subscription.
                return $this->error('membership_removed');
            } elseif ($exists['status']!=='pending') { return $this->error('membership_blocked'); }
            $committed=$this->db->query('COMMIT')!==false;
            return $committed ? true : $this->error('membership_uncertain');
        } finally {
            if ($started && !$committed) { $this->db->query('ROLLBACK'); }
            $this->db->suppress_errors($previous);
        }
    }
}
