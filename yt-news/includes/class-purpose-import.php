<?php
namespace YTNews;
if (!defined('ABSPATH')) { exit; }

require_once __DIR__ . '/class-newsletter-languages.php';

/** Versioned purpose notices and explicitly staged, unverified-only CSV import. */
final class PurposeImport
{
    const STATE='yt_news_purpose_schema';
    const MAX_ROWS=100;
    const MAX_BYTES=65536;
    private $db; private $sub; private $purposes; private $people; private $members; private $lists;
    public function __construct($db, Subscribers $sub) {
        $this->db=$db; $this->sub=$sub;
        $this->purposes=$db->prefix.'yt_news_purposes'; $this->people=$db->prefix.'yt_news_subscribers';
        $this->members=$db->prefix.'yt_news_memberships'; $this->lists=$db->prefix.'yt_news_lists';
    }
    private function error(string $code): \WP_Error { return new \WP_Error($code,__('Audience operation not completed.','yt-news')); }
    private function state(): array { $s=get_option(self::STATE,[]); return is_array($s)?$s:[]; }
    private function save(string $phase): bool { $s=['phase'=>$phase,'version'=>$phase==='ready'?1:0]; update_option(self::STATE,$s,false); return $this->state()===$s; }
    private function names_valid(): bool { foreach([$this->purposes,$this->people,$this->members,$this->lists] as $n) { if(strlen($n)>64 || !preg_match('/^[A-Za-z0-9_]+$/D',$n)){return false;} } return true; }
    private function meta() { return $this->db->get_row($this->db->prepare('SELECT ENGINE,TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$this->purposes),ARRAY_A); }
    private function schema_ok(): bool {
        $m=$this->meta(); if (!is_array($m)||strcasecmp((string)$m['ENGINE'],'InnoDB')!==0||$m['TABLE_COLLATION']!=='utf8mb4_bin') {return false;}
        $cols=$this->db->get_results('SHOW COLUMNS FROM `'.$this->purposes.'`',ARRAY_A);
        $expected=['list_id'=>'/^bigint(?:\\(\\d+\\))? unsigned$/','version'=>'/^int(?:\\(\\d+\\))? unsigned$/','notice'=>'/^text$/','controller'=>'/^varchar\\(191\\)$/','locale'=>'/^varchar\\(16\\)$/','created_at'=>'/^datetime$/'];
        if(!is_array($cols)||count($cols)!==count($expected)){return false;}
        foreach($cols as $c){if(!isset($expected[$c['Field']])||!preg_match($expected[$c['Field']],(string)$c['Type'])||$c['Null']!=='NO'){return false;}}
        $idx=$this->db->get_results('SHOW INDEX FROM `'.$this->purposes.'`',ARRAY_A); $pk=[];
        if(!is_array($idx)){return false;} foreach($idx as $i){if($i['Key_name']==='PRIMARY'&&(int)$i['Non_unique']===0&&$i['Sub_part']===null){$pk[(int)$i['Seq_in_index']]=$i['Column_name'];}} ksort($pk);
        return array_values($pk)===['list_id','version'];
    }
    public function readiness(): array {
        if(!$this->names_valid()||!$this->sub->readiness()['ready']){return ['ready'=>false,'reason'=>'subscriber_not_ready'];}
        $s=$this->state(); if(($s['phase']??'')!=='ready'||($s['version']??0)!==1){return ['ready'=>false,'reason'=>$s['phase']??'uninitialized'];}
        $p=$this->db->suppress_errors(true);try{$ok=$this->schema_ok();}finally{$this->db->suppress_errors($p);}return ['ready'=>$ok,'reason'=>$ok?'':'purpose_schema'];
    }
    private function allowed(): bool { return current_user_can(Foundation::CAP)&&$this->readiness()['ready']; }
    public function initialize(){
        if(!Access::can(Access::SETUP)||!$this->names_valid()||!$this->sub->readiness()['ready']){return $this->error('not_ready');}
        $p=$this->db->suppress_errors(true);$lock='ytnews_purpose_'.substr(hash('sha256',DB_NAME.':'.$this->purposes),0,44);$locked=false;
        try{
            $locked=(string)$this->db->get_var($this->db->prepare('SELECT GET_LOCK(%s,0)',$lock))==='1';if(!$locked){return $this->error('purpose_lock');}
            if(($this->state()['phase']??'')==='ready'){return $this->readiness()['ready']?true:$this->error('purpose_schema');}
            if($this->state()||$this->meta()!==null||$this->db->last_error!==''){return $this->error('purpose_recovery');}
            if(!$this->save('initializing')){return $this->error('purpose_state');}
            $sql='CREATE TABLE `'.$this->purposes.'` (list_id bigint unsigned NOT NULL, version int unsigned NOT NULL, notice text NOT NULL, controller varchar(191) NOT NULL, locale varchar(16) NOT NULL, created_at datetime NOT NULL, PRIMARY KEY (list_id,version)) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_bin';
            if($this->db->query($sql)===false||!$this->schema_ok()){$this->save('blocked');return $this->error('purpose_schema');}
            if($this->db->query('START TRANSACTION')===false){$this->save('blocked');return $this->error('purpose_transaction');}
            try{$a=$this->db->insert($this->purposes,['list_id'=>0,'version'=>1,'notice'=>'rollback probe','controller'=>'probe','locale'=>'en','created_at'=>gmdate('Y-m-d H:i:s')],['%d','%d','%s','%s','%s','%s']);}finally{$rolled=$this->db->query('ROLLBACK')!==false;}
            if($a!==1||!$rolled||(string)$this->db->get_var('SELECT COUNT(*) FROM `'.$this->purposes.'`')!=='0'){$this->save('blocked');return $this->error('purpose_transaction');}
            return $this->save('ready')?true:$this->error('purpose_state');
        }finally{if($locked){$this->db->get_var($this->db->prepare('SELECT RELEASE_LOCK(%s)',$lock));}$this->db->suppress_errors($p);}
    }
    public function choices(){
        if(!$this->allowed()){return $this->error('not_ready');}
        $p=$this->db->suppress_errors(true);try{$r=$this->db->get_results('SELECT l.id,l.title,l.purpose_version,p.notice,p.controller,p.locale FROM `'.$this->lists.'` l LEFT JOIN `'.$this->purposes.'` p ON p.list_id=l.id AND p.version=l.purpose_version WHERE l.status=\'active\' ORDER BY l.id DESC LIMIT 100',ARRAY_A);return is_array($r)&&$this->db->last_error===''?$r:$this->error('purpose_read');}finally{$this->db->suppress_errors($p);}
    }
    /** Read-only history: published notice versions, never consent evidence. */
    public function history(int $id) {
        if (!$this->allowed() || $id<1) { return $this->error('not_ready'); }
        $p=$this->db->suppress_errors(true);
        try {
            $r=$this->db->get_results($this->db->prepare(
                'SELECT version,notice,controller,locale,created_at FROM `'.$this->purposes.'` WHERE list_id=%d ORDER BY version DESC LIMIT 100',$id
            ),ARRAY_A);
            return is_array($r)&&$this->db->last_error===''?$r:$this->error('purpose_read');
        } finally { $this->db->suppress_errors($p); }
    }
    private function text_ok(string $value,int $max,bool $multiline): bool{return $value!==''&&strlen($value)<=$max&&preg_match('//u',$value)===1&&!preg_match($multiline?'/[\x00-\x08\x0b-\x1f\x7f]/':'/[\x00-\x1f\x7f]/',$value)&&strpbrk($value,'<>')===false;}
    private function notice_fields(string $notice, string $controller, string $locale): ?array
    {
        $notice = trim(str_replace(["\r\n","\r"], "\n", $notice));
        $controller = trim($controller);
        if (!$this->text_ok($notice,4000,true) || !$this->text_ok($controller,191,false)
            || !NewsletterLanguages::valid($locale)) { return null; }
        return [$notice,$controller,$locale];
    }

    /** GET only inspects storage. Only an explicit list save by a setup administrator may initialize it. */
    public function list_storage(bool $initialize = false): string
    {
        if (!current_user_can(Foundation::CAP)) { return 'blocked'; }
        foreach ([$this->sub,$this] as $service) {
            $state = $service->readiness();
            if ($state['ready']) { continue; }
            if ($state['reason'] !== 'uninitialized' || !Access::can(Access::SETUP)) { return 'blocked'; }
            if (!$initialize) { return 'initialize'; }
            if ($service->initialize() !== true) { return 'blocked'; }
        }
        return 'ready';
    }

    /** Create a list or finish an older one with its first notice. No membership is touched. */
    public function save_list(int $id, string $title, string $description, string $key,
        string $notice, string $controller, string $locale, bool $initialize)
    {
        if ($id < 0 || !current_user_can(Foundation::CAP)) { return $this->error('not_ready'); }
        $text = (new Foundation($this->db))->list_text($title,$description);
        if (is_wp_error($text)) { return $text; }
        [$title,$description] = $text;
        $fields = $this->notice_fields($notice,$controller,$locale);
        if (!$fields) { return $this->error('purpose_invalid'); }
        [$notice,$controller,$locale] = $fields;
        if ($id === 0) {
            $key = strtolower($key);
            if (!Foundation::valid_request_key($key)) { return $this->error('invalid_request'); }
        } elseif (!preg_match('/^[a-f0-9]{64}$/D',$key)) { return $this->error('list_edit_stale'); }
        // Any explicit schema setup must finish before starting the data transaction.
        if ($this->list_storage($initialize) !== 'ready') { return $this->error('not_ready'); }

        $db = $this->db;
        $previous = $db->suppress_errors(true);
        $started = $done = false;
        try {
            // Prevent a reconnect from replaying a write outside the original transaction.
            $session = (string)$db->get_var('SELECT CONNECTION_ID()');
            if (!ctype_digit($session) || $db->query('START TRANSACTION') === false) {
                return $this->error('purpose_transaction');
            }
            $started = true;
            $now = gmdate('Y-m-d H:i:s');
            if ($id === 0) {
                $inserted = $db->query($db->prepare(
                    "INSERT INTO %i (request_key,title,description,status,purpose_version,created_at,updated_at)
                     SELECT %s,%s,%s,'active',1,%s,%s WHERE CONNECTION_ID()=%s",
                    $this->lists,$key,$title,$description,$now,$now,$session
                ));
                if ($inserted !== 1) {
                    // Only a replay of the same complete request can report success.
                    $prior = $db->get_row($db->prepare(
                        'SELECT l.title,l.description,p.notice,p.controller,p.locale FROM %i l
                         LEFT JOIN %i p ON p.list_id=l.id AND p.version=1 WHERE l.request_key=%s FOR UPDATE',
                        $this->lists,$this->purposes,$key
                    ),ARRAY_A);
                    if (!is_array($prior) || $db->last_error !== '') { return $this->error('purpose_write'); }
                    return $prior === compact('title','description','notice','controller','locale')
                        ? true : $this->error('request_conflict');
                }
                $id = (int)$db->insert_id;
                if ($id < 1) { return $this->error('purpose_write'); }
            } else {
                $row = $db->get_row($db->prepare(
                    'SELECT id,title,description,status,purpose_version,updated_at FROM %i WHERE id=%d FOR UPDATE',
                    $this->lists,$id
                ),ARRAY_A);
                if (!is_array($row) || $db->last_error !== '' || $row['status'] !== 'active') {
                    return $this->error('list_missing');
                }
                if ((int)$row['purpose_version'] !== 0 || !hash_equals(Foundation::list_revision($row),$key)) {
                    return $this->error('list_edit_stale');
                }
                if ($db->query($db->prepare(
                    "UPDATE %i SET title=%s,description=%s,purpose_version=1,updated_at=%s
                     WHERE id=%d AND status='active' AND purpose_version=0 AND CONNECTION_ID()=%s",
                    $this->lists,$title,$description,$now,$id,$session
                )) !== 1) { return $this->error('purpose_write'); }
            }
            if ($db->query($db->prepare(
                'INSERT INTO %i (list_id,version,notice,controller,locale,created_at)
                 SELECT %d,1,%s,%s,%s,%s WHERE CONNECTION_ID()=%s',
                $this->purposes,$id,$notice,$controller,$locale,$now,$session
            )) !== 1) { return $this->error('purpose_write'); }
            $done = $db->query('COMMIT') !== false;
            return $done && (string)$db->get_var('SELECT CONNECTION_ID()') === $session
                ? true : $this->error('purpose_uncertain');
        } finally {
            if ($started && !$done) { $db->query('ROLLBACK'); }
            $db->suppress_errors($previous);
        }
    }

    public function publish(int $id,int $expected,string $notice,string $controller,string $locale){
        if(!$this->allowed()||$id<1){return $this->error('not_ready');}
        $fields=$this->notice_fields($notice,$controller,$locale);
        if(!$fields){return $this->error('purpose_invalid');}
        [$notice,$controller,$locale]=$fields;
        $p=$this->db->suppress_errors(true);$started=false;$done=false;
        try{
            if($this->db->query('START TRANSACTION')===false){return $this->error('purpose_transaction');}$started=true;
            $l=$this->db->get_row($this->db->prepare('SELECT status,purpose_version FROM `'.$this->lists.'` WHERE id=%d FOR UPDATE',$id),ARRAY_A);
            if(!is_array($l)||$l['status']!=='active'){return $this->error('list_unavailable');}$old=(int)$l['purpose_version'];
            if($old!==$expected){return $this->error('purpose_stale');}
            if($old>0){$prev=$this->db->get_row($this->db->prepare('SELECT notice,controller,locale FROM `'.$this->purposes.'` WHERE list_id=%d AND version=%d',$id,$old),ARRAY_A);if(!is_array($prev)){return $this->error('purpose_schema');}if($prev['notice']===$notice&&$prev['controller']===$controller&&$prev['locale']===$locale){$done=$this->db->query('COMMIT')!==false;return $done?true:$this->error('purpose_uncertain');}}
            if($old>=2147483647){return $this->error('purpose_schema');}$next=$old+1;
            if($this->db->insert($this->purposes,['list_id'=>$id,'version'=>$next,'notice'=>$notice,'controller'=>$controller,'locale'=>$locale,'created_at'=>gmdate('Y-m-d H:i:s')],['%d','%d','%s','%s','%s','%s'])!==1||$this->db->update($this->lists,['purpose_version'=>$next,'updated_at'=>gmdate('Y-m-d H:i:s')],['id'=>$id,'purpose_version'=>$old],['%d','%s'],['%d','%d'])!==1){return $this->error('purpose_write');}
            $done=$this->db->query('COMMIT')!==false;return $done?true:$this->error('purpose_uncertain');
        }finally{if($started&&!$done){$this->db->query('ROLLBACK');}$this->db->suppress_errors($p);}
    }
    private function scope(int $id,int $version,bool $lock=false): bool {
        if($id<1||$version<1){return false;}
        $l=$this->db->get_row($this->db->prepare('SELECT status,purpose_version FROM `'.$this->lists.'` WHERE id=%d'.($lock?' FOR UPDATE':''),$id),ARRAY_A);
        if(!is_array($l)||$l['status']!=='active'||(int)$l['purpose_version']!==$version){return false;}
        return (string)$this->db->get_var($this->db->prepare('SELECT COUNT(*) FROM `'.$this->purposes.'` WHERE list_id=%d AND version=%d',$id,$version))==='1';
    }
    private function classify(string $email): string {
        $blocked=(new SuppressionKeys($this->db))->match($email);
        if($blocked===null){return 'blocked';}if($blocked){return 'suppressed';}
        $fold=hash('sha256',strtolower($email));$r=$this->db->get_row($this->db->prepare('SELECT email,status FROM `'.$this->people.'` WHERE folded_key=%s',$fold),ARRAY_A);
        if($this->db->last_error!==''){return 'failed';} if(!is_array($r)){return 'new';}
        if(in_array($r['status'],['suppressed','erased'],true)){return 'suppressed';}if($r['status']!=='unverified'){return 'blocked';}return $r['email']===$email?'existing':'ambiguous';
    }
    public function subscriber_count(): ?int {return $this->sub->subscriber_count();}

    /** A signed preview reserves no slots. Existing or suppressed addresses never need another slot. */
    private function capacity(array $rows,bool $recheck): ?\WP_Error {
        $count=$this->subscriber_count();
        if($count===null){return $this->error('subscriber_read');}
        $free=Subscribers::MAX_SUBSCRIBERS-$count;
        $new=0;
        foreach($rows as $row){
            if($row['state']!=='new'){continue;}
            if($recheck){
                $state=$this->classify($row['email']);
                if(in_array($state,['failed','blocked'],true)){return $this->error('subscriber_read');}
                if($state!=='new'){continue;}
            }
            if(++$new>$free){return $this->error('subscriber_limit');}
        }
        return null;
    }

    /** No raw upload retained by the plugin. Only signed canonical preview is returned to the authorized browser. */
    public function preview(string $tmp,int $id,int $version){
        if(!$this->allowed()||!is_uploaded_file($tmp)||filesize($tmp)===false||filesize($tmp)>self::MAX_BYTES){return $this->error('import_file');}
        $p=$this->db->suppress_errors(true);$f=null;
        try{
            if(!$this->scope($id,$version)){return $this->error('list_unavailable');}
            $f=fopen($tmp,'rb');if(!$f){return $this->error('import_file');}
            $header=fgetcsv($f,0,',','"','');if(!is_array($header)||count($header)!==1||strtolower(trim(preg_replace('/^\xEF\xBB\xBF/','',(string)$header[0])))!=='email'){return $this->error('import_header');}
            $rows=[];$seen=[];$n=0;
            while(($row=fgetcsv($f,0,',','"',''))!==false){
                if(++$n>self::MAX_ROWS){return $this->error('import_limit');}
                $raw=count($row)===1&&is_string($row[0])?$row[0]:'';
                $email=($raw!==''&&!preg_match('/^[=+\-@]/',ltrim($raw)))?Subscribers::canonical($raw):false;
                if($email===false){$rows[]=['row'=>$n+1,'state'=>'invalid','email'=>''];continue;}
                $key=strtolower($email);
                if(isset($seen[$key])){
                    if($seen[$key]!==$email){foreach($rows as &$prior){if($prior['email']!==''&&strtolower($prior['email'])===$key&&$prior['state']==='new'){$prior['state']='ambiguous';}}unset($prior);$rows[]=['row'=>$n+1,'state'=>'ambiguous','email'=>''];}
                    else{$rows[]=['row'=>$n+1,'state'=>'duplicate','email'=>''];}continue;
                }
                $seen[$key]=$email;$state=$this->classify($email);$rows[]=['row'=>$n+1,'state'=>$state,'email'=>$state==='new'?$email:''];
            }
            if(!$rows){return $this->error('import_empty');}
            foreach($rows as &$row){if($row['state']!=='new'){$row['email']='';}}unset($row);
            $error=$this->capacity($rows,false);
            if($error!==null){return $error;}
            $payload=['format'=>2,'uid'=>get_current_user_id(),'site'=>(int)get_current_blog_id(),'expires'=>time()+1800,'list'=>$id,'version'=>$version,'rows'=>$rows];
            $json=wp_json_encode($payload);if(!is_string($json)){return $this->error('import_file');}
            $encoded=base64_encode($json);return ['rows'=>$rows,'payload'=>$encoded,'sig'=>hash_hmac('sha256',$encoded,wp_salt('nonce'))];
        }finally{if(is_resource($f)){fclose($f);}$this->db->suppress_errors($p);}
    }
    public function commit(string $encoded,string $sig){
        if(!$this->allowed()||strlen($encoded)>100000||!preg_match('/^[a-f0-9]{64}$/D',$sig)||!hash_equals(hash_hmac('sha256',$encoded,wp_salt('nonce')),$sig)){return $this->error('import_preview');}
        $json=base64_decode($encoded,true);$x=is_string($json)?json_decode($json,true,16):null;
        if(!is_array($x)||($x['format']??null)!==2||($x['uid']??null)!==get_current_user_id()||($x['site']??null)!==(int)get_current_blog_id()||!is_int($x['expires']??null)||$x['expires']<=time()||!is_int($x['list']??null)||!is_int($x['version']??null)||!is_array($x['rows']??null)||count($x['rows'])>self::MAX_ROWS){return $this->error('import_preview');}
        $p=$this->db->suppress_errors(true);$out=[];$stop=false;$markers=new SuppressionKeys($this->db);
        try{
            if(!$this->scope($x['list'],$x['version'])){return $this->error('list_unavailable');}
            // Hold the same lock as manual adds and corrections across preflight and all row transactions.
            if(!$markers->acquire()){return $this->error('marker_busy');}
            $error=$this->capacity($x['rows'],true);
            if($error!==null){return $error;}
            foreach($x['rows'] as $r){
                $state=$r['state'];
                if($state==='new'&&$stop){$state='not_processed';}
                if($state==='new'){
                    $email=Subscribers::canonical($r['email']);
                    $state=$email!==false&&$email===$r['email']
                        ?$this->import_row($markers,$email,$x['list'],$x['version'],$x['expires']):'invalid';
                    if(in_array($state,['failed','uncertain','blocked'],true)){$stop=true;}
                }
                $out[]=['row'=>$r['row'],'state'=>$state];
            }
            return $out;
        }finally{$markers->release();$this->db->suppress_errors($p);}
    }
    private function import_row(SuppressionKeys $markers,string $email,int $list,int $version,int $expires): string {
        $started=false;$done=false;
        try{
            if($this->db->query('START TRANSACTION')===false){return 'failed';}$started=true;
            if(!$this->scope($list,$version,true)){return 'blocked';}$state=$this->classify($email);if($state!=='new'){return $state;}
            if($expires<=time()){return 'blocked';}
            $id=wp_generate_uuid4();$now=gmdate('Y-m-d H:i:s');
            if(!$markers->insert_unverified($id,$email,$now)){return 'failed';}
            if($this->db->insert($this->members,['subscriber_id'=>$id,'list_id'=>$list,'status'=>'pending','created_at'=>$now,'updated_at'=>$now],['%s','%d','%s','%s','%s'])!==1){return 'failed';}
            if($expires<=time()){return 'blocked';}
            $done=$this->db->query('COMMIT')!==false;return $done?'imported':'uncertain';
        }finally{if($started&&!$done){$this->db->query('ROLLBACK');}}
    }
}
