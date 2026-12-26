<?php
declare(strict_types=1);
namespace YTNews;

/**
 * Run from the checkout with php tests/editor/forms-signup.php (PHP 8.3+ with SQLite3).
 * Add the path to a trusted yt-forms plugin directory to exercise the actual companion handler.
 * The confirmation recorder stops at the post-commit handoff. No WordPress bootstrap or mail.
 */
if (PHP_SAPI!=='cli' || (defined('ABSPATH') && !defined('YTN_FORMS_DB_ONLY'))) { exit(1); }

/** Exercise actual data writes and rollback. This fixture does not simulate MySQL concurrency. */
final class SignupDB
{
    public \SQLite3 $memory;
    public string $prefix='wp_', $last_error='', $fault='', $connection='71';
    public string $posts='wp_posts', $options='wp_options';
    public int $insert_id=0;
    public bool $suppressed=false, $transaction=false, $failedWrite=false;
    public int $reservations=0;
    public array $errors=[];

    public function __construct()
    {
        $this->memory=new \SQLite3(':memory:');
        $this->memory->enableExceptions(true);
        $this->memory->createFunction('CONNECTION_ID',fn()=>(int)$this->connection,0);
        $this->memory->exec("
            CREATE TABLE wp_yt_news_lists (
                id INTEGER PRIMARY KEY,title TEXT,status TEXT,purpose_version INTEGER
            );
            CREATE TABLE wp_yt_news_purposes (
                list_id INTEGER,version INTEGER,controller TEXT,notice TEXT,locale TEXT,created_at TEXT,
                PRIMARY KEY(list_id,version)
            );
            CREATE TABLE wp_yt_news_subscribers (
                id TEXT PRIMARY KEY,email TEXT,canonical_key TEXT UNIQUE,folded_key TEXT UNIQUE,status TEXT,
                created_at TEXT,updated_at TEXT
            );
            CREATE TABLE wp_yt_news_memberships (
                subscriber_id TEXT,list_id INTEGER,status TEXT,created_at TEXT,updated_at TEXT,
                PRIMARY KEY(subscriber_id,list_id)
            );
            CREATE TABLE wp_yt_news_local_consent (
                id INTEGER PRIMARY KEY AUTOINCREMENT,subscriber_id TEXT,list_id INTEGER,version INTEGER,
                kind TEXT,state TEXT,source TEXT,generation INTEGER,ref_id INTEGER,actor_id INTEGER,
                digest TEXT,created_at TEXT,expires_at TEXT
            );
        ");
    }

    public function suppress_errors(bool $set=true): bool
    {
        $before=$this->suppressed;
        $this->suppressed=$set;
        return $before;
    }

    public function prepare(string $sql,...$args): string
    {
        if (count($args)===1 && is_array($args[0])) { $args=$args[0]; }
        $value=preg_replace_callback('/%[isd%]/',static function($m) use (&$args): string {
            if ($m[0]==='%%') { return '%'; }
            if (!$args) { throw new \LogicException('Missing test SQL parameter'); }
            $arg=array_shift($args);
            return match ($m[0]) {
                '%i'=>'`'.str_replace('`','``',(string)$arg).'`',
                '%d'=>(string)(int)$arg,
                '%s'=>"'".\SQLite3::escapeString((string)$arg)."'",
            };
        },$sql);
        if ($args) { throw new \LogicException('Unused test SQL parameter'); }
        return $value;
    }

    private function adapt(string $sql): string
    {
        $this->last_error='';
        $sql=preg_replace('/\s+(FOR UPDATE|LOCK IN SHARE MODE)\s*$/i','',trim($sql));
        return $sql==='START TRANSACTION' ? 'BEGIN' : $sql;
    }

    public function get_results(string $sql,$format=null): ?array
    {
        $sql=$this->adapt($sql);
        try {
            $stmt=$this->memory->query($sql);
            $rows=[];
            while ($r=$stmt->fetchArray(SQLITE3_ASSOC)) {
                $r=array_map(static fn($v)=>$v===null?null:(string)$v,$r);
                $rows[]=$format==='ARRAY_N'?array_values($r):$r;
            }
            $stmt->finalize();
            return $rows;
        } catch (\Throwable $e) {
            $this->errors[]=$this->last_error=$e->getMessage();
            return null;
        }
    }

    public function get_row(string $sql,$format=null): ?array { return $this->get_results($sql,$format)[0]??null; }
    public function get_var(string $sql): ?string { return $this->get_row($sql,'ARRAY_N')[0]??null; }
    public function get_col(string $sql): array { return array_column($this->get_results($sql,'ARRAY_N'),0); }

    public function query(string $sql): int|false
    {
        $sql=$this->adapt($sql);
        if ($sql==='ROLLBACK' && !$this->transaction) { return false; }
        if (($this->fault==='dispatch' && str_contains($sql,"'dispatch'") && str_starts_with($sql,'INSERT'))
            || ($this->fault==='membership' && str_contains($sql,'yt_news_memberships') && str_starts_with($sql,'INSERT'))) {
            $this->failedWrite=true;
            $this->last_error='Simulated failed write';
            return false;
        }
        try {
            $this->memory->exec($sql);
            $this->insert_id=$this->memory->lastInsertRowID();
            if ($sql==='BEGIN') { $this->transaction=true; }
            if ($sql==='COMMIT' || $sql==='ROLLBACK') { $this->transaction=false; }
            if ($sql==='COMMIT' && $this->fault==='lost-ack') { return false; }
            return $this->memory->changes();
        } catch (\Throwable $e) {
            $this->errors[]=$this->last_error=$e->getMessage();
            return false;
        }
    }
}
if (defined('YTN_FORMS_DB_ONLY')) { return; }

if (!defined('YTN_FORMS_DB_ONLY')) {
    define('ABSPATH',__DIR__.'/');
    define('ARRAY_A','ARRAY_A');
    define('DAY_IN_SECONDS',86400);
    foreach (['subscribers','newsletter-profile','forms-signup'] as $file) {
        require __DIR__.'/../../yt-news/includes/class-'.$file.'.php';
    }

    function get_current_blog_id(): int { return 8; }
    function home_url(string $path): string { return 'https://news.example.org'.$path; }
    function site_url(string $path): string { return home_url($path); }
    function wp_salt(string $name): string { return 'fixture-only-'.$name; }
    function wp_generate_uuid4(): string {
        static $next=0;
        return sprintf('30000000-0000-4000-8000-%012d',++$next);
    }
    function is_ssl(): bool { return $GLOBALS['secure']; }
    function is_multisite(): bool { return false; }
    function wp_doing_ajax(): bool { return $GLOBALS['ajax']; }
    function current_user_can(string $cap): bool { return Access::can($cap); }
    function is_wp_error($value): bool { return $value instanceof Failure; }
    function wp_mail(...$args): bool { ++$GLOBALS['attempts']; return false; }
    function time(): int { return $GLOBALS['clock']; }

    final class Failure {
        public function __construct(private string $code) {}
        public function get_error_code(): string { return $this->code; }
    }
    final class Access {
        public const AUDIENCE='audience', CONSENT='consent';
        public static array $rights=[];
        public static function can(string $cap): bool { return in_array($cap,self::$rights,true); }
    }
    final class NewsletterEditor { public static function version(): string { return '5.0.59'; } }
    final class VisitorContact { public static function status(): string { return 'ready'; } }
    final class Foundation { public static function retired(): bool { return false; } }
    final class OptIn {
        public static string $state='ready';
        public static string $result='accepted';
        public static array $calls=[];
        public static ?FormsSignup $retained=null;
        public function readiness(): string { return self::$state; }
        public function sendForm(FormsSignup $signup): string {
            global $wpdb;
            $scope=$signup->notice;
            $wrong=['version'=>$scope['version']+1]+$scope;
            self::$retained=$signup;
            self::$calls[]=[
                'released'=>!$wpdb->transaction && !SuppressionKeys::$locked && !RequestBudget::$held,
                'authorized'=>$signup->current() && $signup->permits($signup->email,$scope)
                    && !$signup->permits('wrong@example.org',$scope) && !$signup->permits($signup->email,$wrong),
                'subscriber'=>$signup->subscriber,'email'=>$signup->email,'list'=>$scope['list'],
                'intent'=>$signup->intent,'dispatch'=>$signup->dispatch,'request'=>$signup->request,
            ];
            if (self::$result==='exception') { throw new \RuntimeException('Local delivery recorder failed'); }
            return self::$result;
        }
    }
    final class LocalConsent { public const TTL=172800, COOLDOWN=900, DAILY=3; }
    final class Retirement {
        public static function safe_table($db,string $name): bool { return $db->fault!=='unsafe'; }
    }
    final class RestoreGuard {
        public static bool $open=true;
        public static function openForQueue($db,SuppressionKeys $keys,string $session): bool {
            return self::$open && $keys->ownsLock($session);
        }
    }
    final class SuppressionKeys {
        public static bool $locked=false;
        public function __construct(private SignupDB $db) {}
        public function acquire(): bool { return self::$locked=$this->db->fault!=='busy'; }
        public function ownsLock(string $session): bool { return self::$locked && $session===$this->db->connection; }
        public function lockCondition(string $session): string { return $this->ownsLock($session)?'1=1':'1=0'; }
        public function match(string $email): ?bool {
            return match ($this->db->fault) { 'marker'=>true,'unreadable'=>null,default=>false };
        }
        public function release(): void { self::$locked=false; }
    }
    final class RequestBudget {
        public static bool $held=false;
        public function __construct(private SignupDB $db) {}
        public function begin(bool $visitor=false): bool|Failure {
            if (!$visitor || !SuppressionKeys::$locked) { return new Failure('budget_storage'); }
            self::$held=true;
            return $this->db->fault==='risk'?new Failure('budget_risk'):true;
        }
        public function reserve(string $session): bool|Failure {
            if (!self::$held || !$this->db->transaction || $session!==$this->db->connection) {
                return new Failure('budget_storage');
            }
            ++$this->db->reservations;
            if ($this->db->fault==='site-limit') { return new Failure('budget_site'); }
            return $this->db->query('INSERT INTO reservations VALUES (1)')===1;
        }
        public function release(): void { self::$held=false; }
    }

    function check(bool $ok,string $test): void {
        global $wpdb;
        if ($wpdb->errors) { throw new \RuntimeException(implode(' / ',$wpdb->errors)); }
        if (!$ok) { throw new \RuntimeException($test); }
        echo "PASS $test\n";
    }

    function setup(): SignupDB {
        global $wpdb,$clock,$ajax,$secure;
        $wpdb=new SignupDB();
        $clock=1800000000;
        $secure=$ajax=RestoreGuard::$open=true;
        Access::$rights=[];
        OptIn::$calls=[];
        OptIn::$retained=null;
        OptIn::$result='accepted';
        $_SERVER['REQUEST_METHOD']='POST';
        $wpdb->memory->exec("
            CREATE TABLE reservations (n INTEGER);
            INSERT INTO wp_yt_news_lists VALUES
                (5,'Readers', 'active',2),(6,'Lezers','active',1),(7,'Old','archived',1),
                (8,'Draft','active',0),(9,'Invalid','active',1);
            INSERT INTO wp_yt_news_purposes(list_id,version,controller,notice,locale) VALUES
                (5,1,'Editorial','Previous notice','en'),(5,2,'Editorial','The monthly edition','en'),
                (6,1,'Redactie','De maandelijkse editie','nl'),(7,1,'Former','Old notice','en'),
                (9,1,'Invalid','<script>','nl');
        ");
        return $wpdb;
    }
    function submit(array $data,string $fault=''): string {
        global $wpdb;
        $answer=FormsSignup::submit(new \YTForms\NewsletterRequest($data,$fault));
        if ($wpdb->transaction || SuppressionKeys::$locked || RequestBudget::$held || $wpdb->suppressed) {
            throw new \RuntimeException('Leaked transaction, lock or error suppression');
        }
        return $answer;
    }
    function counts(): array {
        global $wpdb;
        return array_map(static fn($t)=>(int)$wpdb->get_var('SELECT COUNT(*) FROM '.$t),[
            'wp_yt_news_subscribers','wp_yt_news_memberships','wp_yt_news_local_consent','reservations',
        ]);
    }
}

$attempts=0;
setup();
$empty=[0,0,0,0];
$rights=['manage_options','edit_theme_options',Access::AUDIENCE,Access::CONSENT];
if (!isset($argv[1])) {
    Access::$rights=$rights;
    check(FormsSignup::catalog()===[] && FormsSignup::notice(5,str_repeat('0',64))===null
        && counts()===$empty,'YT News can load without Forms and cannot offer an unverified integration');
    Access::$rights=[];
}

namespace YTForms;
if (isset($argv[1])) {
    // The approved post and registry below are local fixtures. The form handlers, mapping,
    // protected tokens, command validation and News storage all come from the two plugins.
    $directory=realpath($argv[1]);
    if (!$directory || !is_file($directory.'/includes/newsletter.php')) {
        throw new \RuntimeException('Supply the extracted yt-forms plugin directory.');
    }
    define('MINUTE_IN_SECONDS',60);
    foreach (['contact','forms','newsletter','newsletter-submit'] as $file) {
        require_once $directory.'/includes/'.$file.'.php';
    }
    function supports_theme(): bool { return true; }
    function is_ssl(): bool { return true; }
    function is_multisite(): bool { return false; }
    function is_admin(): bool { return false; }
    function is_preview(): bool { return false; }
    function is_customize_preview(): bool { return false; }
    function is_singular($type): bool { return true; }
    function get_queried_object_id(): int { return 42; }
    function get_current_blog_id(): int { return \YTNews\get_current_blog_id(); }
    function home_url(string $path=''): string { return \YTNews\home_url($path); }
    function site_url(string $path=''): string { return \YTNews\site_url($path); }
    function wp_salt(string $key): string { return \YTNews\wp_salt($key); }
    function time(): int { return \YTNews\time(); }
    function wp_doing_ajax(): bool { return \YTNews\wp_doing_ajax(); }
    function current_user_can(string $cap): bool { return \YTNews\Access::can($cap); }
    function user_can(int $id,string $cap,...$args): bool { return $id===11; }
    function wp_parse_url($url,$part=-1) { return parse_url($url,$part); }
    function wp_unslash($value) { return stripslashes($value); }
    function get_option($key,$default=false) { return $default; }
    function sanitize_text_field($v) { return trim(strip_tags($v)); }
    function sanitize_textarea_field($v) { return trim(strip_tags($v)); }
    function is_email($v) { return filter_var($v,FILTER_VALIDATE_EMAIL); }
    function get_transient($key) { return $GLOBALS['transients'][$key]??false; }
    function set_transient($key,$value,$ttl) { $GLOBALS['transients'][$key]=$value; return true; }
    function wp_mail(...$args) { $GLOBALS['contact'][]=$args; return $GLOBALS['mailOk']; }
    final class Reply extends \Exception {
        public function __construct(public array $data,public int $status) {}
    }
    function wp_send_json_success($body): never { throw new Reply($body,200); }
    function wp_send_json_error($body,$status): never { throw new Reply($body,$status); }
    function postNewsletter(array $values): Reply {
        $_POST['ytf_fields']=$values;
        try { submit_newsletter(); } catch (Reply $reply) { return $reply; }
        throw new \RuntimeException('No response from the companion plugin');
    }

    foreach ([false,true] as $mixed) {
        $wpdb=\YTNews\setup();
        $contact=$transients=[];
        $mailOk=true;
        $_SERVER['HTTP_ORIGIN']=home_url();
        $_SERVER['REMOTE_ADDR']='192.0.2.10';
        $_FILES=[];
        $wpdb->memory->createFunction('OCTET_LENGTH','strlen',1);
        $wpdb->memory->exec("
            CREATE TABLE wp_posts (ID INTEGER PRIMARY KEY,post_type TEXT,post_status TEXT,post_password TEXT,
                post_modified_gmt TEXT,post_content TEXT);
            CREATE TABLE wp_options (option_name TEXT PRIMARY KEY,option_value TEXT);
        ");
        \YTNews\Access::$rights=$rights;
        $options=newsletter_options();
        \YTNews\check(count($options)===2,'Editor offers only the two currently approved list notices');
        \YTNews\Access::$rights=[];
        $key=str_repeat('e',32);
        $props=['newsletter_key'=>$key,'newsletter_mode'=>$mixed?'mixed':'subscribe',
            'newsletter_email'=>$mixed?'f2':'f1','newsletter_consent'=>$mixed?'f3':'f2',
            'newsletter_target'=>reset($options),'name'=>'Subscribe','recipient'=>'owner@example.org'];
        $fields=[['field_type'=>'email','label'=>'Newsletter email','required'=>true],
            ['field_type'=>'checkbox','label'=>'Subscribe','required'=>!$mixed]];
        if ($mixed) {
            array_unshift($fields,['field_type'=>'email','label'=>'Reply to','required'=>true]);
            $fields[]=['field_type'=>'textarea','label'=>'Contact message','required'=>true];
        }
        $children=array_map(fn($f)=> (object)['type'=>'ytf_field','props'=>$f],$fields);
        $element=['type'=>'ytf_subscription','props'=>$props,'children'=>$children];
        $layout=json_encode(['type'=>'layout','children'=>[$element]],JSON_THROW_ON_ERROR);
        $wpdb->query($wpdb->prepare("INSERT INTO wp_posts VALUES(42,'page','publish','','2027-01-01 12:00:00',%s)",
            '<!-- '.$layout.' -->'));
        $doc=newsletter_document(42);
        $node=$doc['nodes'][$key];
        $error=null;
        $plan=newsletter_saved($node,$error);
        \YTNews\check($plan && $plan['notice']['list']===5,'Saved form resolves the News-owned list and locale');
        $entry=['page'=>42,'key'=>$key,'source'=>$doc['source'],'path'=>$node['path'],'shape'=>$plan['shape'],
            'owner'=>11,'binding'=>hash('sha256','approved binding')];
        $entry['revision']=newsletter_sign(['approval',$entry]);
        $wpdb->query($wpdb->prepare("INSERT INTO wp_options VALUES(%s,%s)",newsletter_option($key),json_encode($entry)));
        $schema=field_schema($children);
        $preview=newsletter_render($props,$schema,true,$error);
        $render=newsletter_render($props,$schema,false,$error);
        $token=$render['token']??'';
        \YTNews\check($preview['token']==='' && $token!=='' && newsletter_resolve($token)!==null
            && \YTNews\counts()===$empty,'Only the published form issues a token. Neither view requests mail');
        $_POST=['action'=>'ytf_subscription','website'=>'','token'=>$token];
        if (!$mixed) {
            $data=['f1'=>'reader@example.org','f2'=>'1'];
            $bad=postNewsletter(['f1'=>$data['f1']]);
            \YTNews\check($bad->status===400 && \YTNews\counts()===$empty && !\YTNews\OptIn::$calls,
                'Unchecked standalone request fails before enrollment or confirmation');
            $response=postNewsletter($data);
            \YTNews\check($response->data===['code'=>'newsletter','subscription'=>'received','contact'=>'none']
                && !$contact && \YTNews\counts()===[1,1,2,1]
                && array_column(\YTNews\OptIn::$calls,'email')===['reader@example.org']
                && \YTNews\OptIn::$calls[0]['authorized'] && \YTNews\OptIn::$calls[0]['released'],
                'Standalone form hands off exactly one confirmation after commit without contact actions');
            $again=postNewsletter($data);
            \YTNews\check($again->data===$response->data && \YTNews\counts()===[1,1,2,1]
                && \YTNews\OptIn::$calls[1]===\YTNews\OptIn::$calls[0],
                'While the recorder leaves delivery unattempted, reposting can offer only the original receipt');
            postNewsletter(['f1'=>'second@example.org']+$data);
            \YTNews\check(\YTNews\counts()===[2,2,4,2]
                && array_column(\YTNews\OptIn::$calls,'email')===['reader@example.org','reader@example.org','second@example.org'],
                'Another visitor can use the same cached form independently');
        } else {
            $ordinary=['f1'=>'reply@example.org','f2'=>'reader@example.org','f4'=>'Private message'];
            $reply=postNewsletter($ordinary);
            \YTNews\check($reply->data['code']==='sent' && count($contact)===1 && \YTNews\counts()===$empty && !\YTNews\OptIn::$calls,
                'Unchecked mixed submission uses only the ordinary contact handler');
            $mailOk=false;
            $reply=postNewsletter(['f3'=>'1']+$ordinary);
            \YTNews\check($reply->data===['code'=>'newsletter','subscription'=>'received','contact'=>'failed']
                && count($contact)===2 && \YTNews\counts()===[1,1,2,1]
                && array_column(\YTNews\OptIn::$calls,'email')===['reader@example.org']
                && $wpdb->get_var('SELECT email FROM wp_yt_news_subscribers')==='reader@example.org',
                'A failed contact notification preserves the request for the mapped second email address');
            $mailOk=true;
            $wpdb->fault='dispatch';
            $reply=postNewsletter(['f2'=>'second@example.org','f3'=>'1']+$ordinary);
            \YTNews\check($reply->data===['code'=>'newsletter','subscription'=>'unavailable','contact'=>'sent']
                && count($contact)===3 && \YTNews\counts()===[1,1,2,1] && count(\YTNews\OptIn::$calls)===1,
                'Failed News admission rolls back only the newsletter request and reports the contact result');
        }
        \YTNews\check(!$attempts && !$wpdb->transaction && !$wpdb->errors && !\YTNews\OptIn::$retained->current(),
            'No direct mail, open transaction or reusable confirmation authority after submission');
    }
    exit(0);
}
if (!defined('YTN_FORMS_DB_ONLY')) {
    /** A validated command is a short-lived, in-process object, never a visitor-supplied array. */
    final class NewsletterRequest
    {
        public static int $major=1;
        private int $reads=0;
        public function __construct(private array $fields,private string $fault='') {}
        public static function capability(): array { return ['contract'=>'yt-news-subscribe','version'=>self::$major]; }
        public function current(): bool
        {
            ++$this->reads;
            if ($this->reads===2 && $this->fault==='changed') { $this->fields['email']='changed@example.org'; }
            if ($this->reads===2 && $this->fault==='lost-lock') { $GLOBALS['wpdb']->connection='72'; }
            if ($this->reads===2 && $this->fault==='restore') { \YTNews\RestoreGuard::$open=false; }
            return $this->fault!=='revoked' && !($this->reads>1 && $this->fault==='expired');
        }
        public function projection(): array { return $this->fields; }
    }
}

namespace YTNews;
use YTForms\NewsletterRequest;
check(FormsSignup::capability()===NewsletterRequest::capability() && FormsSignup::catalog()===[],
    'A compatible visitor cannot enumerate the list catalog');
foreach ($rights as $missing) {
    Access::$rights=array_diff($rights,[$missing]);
    check(FormsSignup::catalog()===[],'Catalog requires '.$missing);
}
Access::$rights=$rights;
$catalog=FormsSignup::catalog();
check(array_column($catalog,'list')===[5,6] && $catalog[0]['notice']==='The monthly edition'
    && $catalog[1]['locale']==='nl','Only active lists with a current plain-text notice are offered');
Access::$rights=[];
$notice=$catalog[0];
check(array_keys($notice)===['title','controller','notice','locale','list','version','notice_id']
    && FormsSignup::notice(5,$notice['notice_id'])===$notice
    && FormsSignup::notice(6,$notice['notice_id'])===null && counts()===$empty,
    'Public lookup reveals only the approved notice for the requested list and writes nothing');
$fields=[
    'site'=>8,'list'=>5,'version'=>2,'locale'=>'en','notice_id'=>$notice['notice_id'],
    'binding'=>hash('sha256','binding'),'revision'=>hash('sha256','revision'),'request'=>hash('sha256','request'),
    'email'=>'Reader@example.org','consent'=>true,'mode'=>'subscribe',
];
foreach ([
    'unchecked'=>['consent'=>false],'string truth'=>['consent'=>'yes'],'numeric truth'=>['consent'=>1],
    'visitor override'=>['list'=>'5'],'unknown mode'=>['mode'=>'contact'],'foreign site'=>['site'=>9],
    'contact details'=>['body'=>'private'],'attachment'=>['file'=>'private'],'challenge'=>['answer'=>'private'],
    'invalid email'=>['email'=>"reader@example.org\r\nBcc:other@example.org"],
    'fixture-only mailbox'=>['email'=>'reader@example.invalid'],'request format'=>['request'=>'1'],
    'missing binding'=>['binding'=>''],'bad revision'=>['revision'=>null],
] as $name=>$changes) {
    check(submit($changes+$fields)==='invalid' && counts()===$empty,'Reject '.$name.' before creating an identity');
}
$absent=$fields;
unset($absent['consent']);
check(submit($absent)==='invalid' && counts()===$empty,'Missing consent never counts as consent');
NewsletterRequest::$major=2;
check(submit($fields)==='unavailable' && FormsSignup::notice(5,$notice['notice_id'])===null,'Reject unknown bridge major');
NewsletterRequest::$major=1;
$_SERVER['REQUEST_METHOD']='GET';
check(submit($fields)==='unavailable','GET cannot subscribe');
setup();
$ajax=false;
check(submit($fields)==='unavailable','No subscription outside the validation handler');
$ajax=true;
$secure=false;
check(submit($fields)==='unavailable','Reject insecure requests');
$secure=true;
OptIn::$state='setup';
check(submit($fields)==='unavailable' && counts()===$empty,'Require double opt-in readiness');
OptIn::$state='ready';
foreach (['list'=>6,'version'=>1,'locale'=>'nl','notice_id'=>str_repeat('0',64)] as $key=>$value) {
    check(submit([$key=>$value]+$fields)==='unavailable' && counts()===$empty,'Reject mismatched '.$key);
}
foreach (["UPDATE wp_yt_news_lists SET status='archived' WHERE id=5",
    "UPDATE wp_yt_news_purposes SET notice='changed' WHERE list_id=5 AND version=2"] as $sql) {
    setup()->query($sql);
    check(FormsSignup::notice(5,$notice['notice_id'])===null && submit($fields)==='unavailable'
        && counts()===$empty,'Stale notice cannot be used after a list or notice change');
}
foreach (['busy','unsafe','unreadable','membership','dispatch'] as $fault) {
    setup()->fault=$fault;
    check(submit($fields)==='unavailable' && counts()===$empty
        && !OptIn::$calls
        && $wpdb->failedWrite===in_array($fault,['membership','dispatch'],true),
        'No partial write after '.$fault.' failure');
}
foreach (['revoked','expired','changed','lost-lock','restore'] as $fault) {
    setup();
    check(submit($fields,$fault)==='unavailable' && counts()===$empty && !OptIn::$calls
        && $wpdb->reservations===($fault==='revoked'?0:1),
        'No partial write after source or authority change: '.$fault);
}
foreach (['marker','risk','site-limit'] as $fault) {
    setup()->fault=$fault;
    check(submit($fields)==='received' && counts()===$empty && !OptIn::$calls,
        'Generic acknowledgement without writes or delivery for '.$fault);
}

setup();
$pair=[1,1,2,1];
check(submit($fields)==='received' && counts()===$pair,'One subscriber, one membership and two queued events share one reservation');
$person=$wpdb->get_row('SELECT * FROM wp_yt_news_subscribers');
$member=$wpdb->get_row('SELECT * FROM wp_yt_news_memberships');
[$intent,$dispatch]=$wpdb->get_results('SELECT * FROM wp_yt_news_local_consent ORDER BY id');
check(OptIn::$calls===[[
        'released'=>true,'authorized'=>true,'subscriber'=>$person['id'],'email'=>$person['email'],'list'=>5,
        'intent'=>(int)$intent['id'],'dispatch'=>(int)$dispatch['id'],'request'=>$dispatch['digest'],
    ]], 'Only the committed receipt and validated mailbox can reach the confirmation service after releasing both locks');
check(!OptIn::$retained->current() && !OptIn::$retained->permits($person['email'],OptIn::$retained->notice),
    'A retained signup cannot authorize delivery after the synchronous handoff');
check($person['email']===$fields['email'] && $person['status']==='unverified' && $member['status']==='pending'
    && $member['subscriber_id']===$person['id'] && $member['list_id']==='5',
    'The visitor remains unverified and has only a pending list association');
foreach ([$intent,$dispatch] as $event) {
    check($event['source']==='double_opt_in' && $event['state']==='queued' && $event['actor_id']==='0'
        && $event['subscriber_id']===$person['id'] && $event['list_id']==='5' && $event['version']==='2'
        && preg_match('/^[a-f0-9]{64}$/D',$event['digest'])===1,
        'Queued '.$event['kind'].' has no administrator authority or raw token');
}
check($intent['kind']==='intent' && $dispatch['kind']==='dispatch' && $dispatch['ref_id']===$intent['id']
    && $intent['expires_at']===gmdate('Y-m-d H:i:s',$clock+LocalConsent::TTL)
    && $dispatch['expires_at']===null && !str_contains(json_encode([$intent,$dispatch]),$fields['email'])
    && $dispatch['digest']!==$fields['request'],'Intent expires in 48 hours and its notification stores only keyed evidence');
check(FormsSignup::matches($intent['digest'],$person['id'],$person['email'],$notice,$dispatch['digest'])
    && !FormsSignup::matches($intent['digest'],$person['id'],'other@example.org',$notice,$dispatch['digest'])
    && !FormsSignup::matches($intent['digest'],$person['id'],$person['email'],['notice'=>'Changed']+$notice,$dispatch['digest'])
    && !FormsSignup::matches($intent['digest'],$person['id'],$person['email'],$notice,str_repeat('0',64)),
    'A handoff is bound to the original mailbox, purpose and notification evidence');
check(submit($fields)==='received' && submit(['request'=>hash('sha256','other')]+$fields)==='received'
    && counts()===$pair,'Replay and a fresh request for the same pending list do not queue another message');
check(submit(['email'=>strtolower($fields['email']),'request'=>hash('sha256','case')]+$fields)==='received'
    && counts()===$pair && $wpdb->get_row('SELECT * FROM wp_yt_news_subscribers')===$person,
    'Case collision neither merges records nor changes the original subscriber');
$nl=['list'=>6,'version'=>1,'locale'=>'nl','notice_id'=>$catalog[1]['notice_id'],'mode'=>'mixed',
    'binding'=>hash('sha256','mixed'),'request'=>hash('sha256','second')] + $fields;
check(submit($nl)==='received' && counts()===[1,2,4,2],
    'An independently checked Dutch mixed form can request a second list for the same mailbox');
setup()->fault='lost-ack';
check(submit($fields)==='uncertain' && counts()===$pair && !OptIn::$calls,
    'A lost acknowledgement after commit reports uncertainty without a delivery attempt');
$wpdb->fault='';
check(submit($fields)==='received' && counts()===$pair && count(OptIn::$calls)===1 && OptIn::$calls[0]['authorized'],
    'A new validated submission can recover the intact committed receipt without a second request reservation');

foreach (['blocked','rejected','uncertain','exception'] as $outcome) {
    setup();
    OptIn::$result=$outcome;
    check(submit($fields)==='received' && counts()===$pair && count(OptIn::$calls)===1 && !OptIn::$retained->current(),
        'A '.$outcome.' service response preserves the generic acknowledgement and releases the delivery authority');
}

foreach (['suppression'=>"UPDATE wp_yt_news_subscribers SET status='suppressed'",
    'removed membership'=>"UPDATE wp_yt_news_memberships SET status='removed'",
    'address review'=>"UPDATE wp_yt_news_subscribers SET status='review'"] as $case=>$sql) {
    setup();
    submit($fields);
    $wpdb->query('DELETE FROM wp_yt_news_local_consent');
    $wpdb->query($sql);
    check(submit($fields)==='received' && counts()===[1,1,0,1],'Existing restriction prevents signup: '.$case);
}
$another=['request'=>hash('sha256','new request')]+$fields;
foreach (['withdraw_all','withdraw','hold','grant','withdrawal'] as $kind) {
    setup();
    submit($fields);
    $wpdb->query("DELETE FROM wp_yt_news_local_consent WHERE kind='dispatch'");
    $wpdb->query($wpdb->prepare("UPDATE wp_yt_news_local_consent SET kind=%s,state='recorded',list_id=%d",
        $kind,$kind==='withdraw_all'?0:5));
    check(submit($another)==='received' && counts()===[1,1,1,1],'Prior '.$kind.' prevents a new confirmation');
}

setup();
submit($fields);
check(submit(['email'=>'other@example.org']+$fields)==='received' && counts()===$pair,
    'Reusing the receipt with a different mailbox never reassigns it');
$clock+=LocalConsent::COOLDOWN;
check(submit($another)==='received' && counts()===$pair,'An open request outlives the initial cooldown');
$clock+=LocalConsent::TTL-LocalConsent::COOLDOWN;
check(submit($fields)==='received' && counts()===$pair,'Expired evidence cannot be reused as a new request');
check(submit($another)==='received' && counts()===[1,1,4,2],'A distinct request is possible at the expiry boundary');

setup();
submit($fields);
for ($i=2;$i<=4;++$i) {
    $wpdb->query("UPDATE wp_yt_news_local_consent SET state='cancelled' WHERE kind='intent'");
    $wpdb->query("UPDATE wp_yt_news_local_consent SET state='blocked' WHERE kind='dispatch'");
    $clock+=LocalConsent::COOLDOWN-1;
    $renew=['request'=>hash('sha256','renewal '.$i)]+$fields;
    check(submit($renew)==='received' && counts()===[1,1,2*($i-1),$i-1],
        'Confirmation '.$i.' cannot enter during the 15-minute cooldown');
    ++$clock;
    $allowed=min($i,LocalConsent::DAILY);
    check(submit($renew)==='received' && counts()===[1,1,2*$allowed,$allowed],
        'Confirmation '.$i.' at cooldown expiry respects the daily maximum');
}
$clock=1800000000+DAY_IN_SECONDS;
check(submit($renew)==='received' && counts()===[1,1,8,4],'Oldest reservation ages out at 24 hours');

setup()->memory->exec("
    WITH RECURSIVE numbers(n) AS (SELECT 1 UNION ALL SELECT n+1 FROM numbers WHERE n<5000)
    INSERT INTO wp_yt_news_subscribers(id,email,canonical_key,folded_key,status)
    SELECT n,'seed'||n||'@example.org','exact'||n,'folded'||n,'unverified' FROM numbers
");
check(submit($fields)==='received' && counts()===[5000,0,0,0] && !OptIn::$calls,
    'At 5,000 subscribers a new mailbox cannot consume a slot or create an orphan');
check($attempts===0,'The signup bridge leaves delivery to the opt-in service');
