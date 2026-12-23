<?php
declare(strict_types=1);
namespace YTNews;

/**
 * Offline only. Run from the repository root with PHP 8.3+.
 * echo '{"size":12}' | php tests/editor/group-run-fixture.php
 *
 * One JSON request per process. Supply fields (POST dictionary), pass the previous
 * state unchanged, and optionally set size, time (Unix seconds), method or locale (nl).
 * With no fields, render a new review or review the saved remainder. Readers are
 * reader1@example.org through readerN@example.org. Two extra readers are included where the
 * audience limit allows. Set audience to test a larger pool or size=1001 for rejection.
 * Set long=true for 254-byte addresses.
 * Set audit=true to inspect the stored result summary and restore proof without sending.
 * Set saved=true to start at the guided forms with exactly N eligible subscribers.
 * Add new=true for an unapproved selection with no queue. Saved mode also accepts
 * cases duplicate, case_duplicate, invalid, missing, changed, replaced (a different
 * mailbox with unchanged counts and digest), generation, running and partial.
 *
 * case can be consent, withdraw (during reader two's handoff), lost, fault, write
 * (pending result), actor, session, permissions, restore, expired, revision, slow,
 * limit (three slots left), throttle (five left) or full (no slots left).
 * The reply includes the HTTP body, status and headers, opaque state and calls.
 * The actual plugin verifies the signed row, consent checkpoints, route permission,
 * per-site budget and submitted forms. SQL, WordPress and mail are local doubles.
 */
if (PHP_SAPI !== 'cli' || defined('ABSPATH')) { exit(1); }
define('ABSPATH',__DIR__.'/');
define('DB_NAME','fixture');
define('ARRAY_A','ARRAY_A');
const CAMPAIGN='10000000-0000-4000-8000-000000000001';
const SELECTION='10000000-0000-4000-8000-000000000003';
const BUDGET='yt_news_delivery_budget_v1';
const PLUGIN=__DIR__.'/../../yt-news/';
foreach (['campaign-admin','campaigns','campaign-audience-plan','delivery-budget','newsletter-profile',
    'newsletter-preview','newsletter-single','newsletter-single-record','newsletter-single-admin',
    'newsletter-group-delivery','newsletter-guided','newsletter-approval-admin','subscribers'] as $file) {
    require PLUGIN.'includes/class-'.$file.'.php';
}

$input=json_decode(stream_get_contents(STDIN),true,32,JSON_THROW_ON_ERROR);
$case=$input['case']??'';
$size=$input['size']??12;
$saved=$input['saved']??false;
$state=$input['state']??[];
if (!is_int($size) || $size<1 || $size>1001) { throw new \InvalidArgumentException('Fixture size'); }
$audience=$saved?$size:($input['audience']??max($size,min($size+2,1000)));
if (!is_int($audience) || $audience<$size || $audience>max($size,1000)) { throw new \InvalidArgumentException('Audience'); }
$fresh=$saved && ($input['new']??false);
$receipt=['campaign'=>CAMPAIGN,'subscriber_selection'=>SELECTION,
    'request_id'=>$state['approval']??($fresh?null:'10000000-0000-4000-8000-000000000002'),
    'digest'=>hash('sha256','mailing'),'count'=>$audience];
$checked=$state['checked']??($fresh?null:$receipt['count']);
$profile=NewsletterProfile::defaults('December news');
$profile['reply']='reply@example.org';
$headers=$calls=$actions=$readers=$catalog=[];
$status=200;
$action='';
for ($i=1;$i<=$receipt['count'];$i++) {
    $readers[]=($input['long']??false)
        ? str_pad("reader$i",64,'x').'@'.str_repeat(str_repeat('a',58).'.',2).str_repeat('a',59).'.example.org'
        : "reader$i@example.org";
}
$chosen=array_slice($readers,0,$size);
$readers=array_reverse($readers); // Subscriber order differs from the confirmed order.

if (($input['locale']??'')==='nl') {
    $mo=file_get_contents(PLUGIN.'languages/yt-news-nl_NL.mo');
    [$count,$ids,$values]=array_values(unpack('V3',$mo,8));
    $entry=static function(int $offset) use($mo): string {
        [$length,$position]=array_values(unpack('V2',$mo,$offset));
        return substr($mo,$position,$length);
    };
    for ($i=1;$i<$count;$i++) { $catalog[$entry($ids+8*$i)]=$entry($values+8*$i); }
    unset($mo,$entry);
}

function time(): int { return ($GLOBALS['input']['time']??1800000000)+($GLOBALS['case']==='expired'?601:0); }
function hrtime(bool $number): float { return $GLOBALS['case']==='slow' && $GLOBALS['calls'] ? 6e9 : 0.0; }
function is_admin(): bool { return true; }
function is_ssl(): bool { return true; }
function is_multisite(): bool { return false; }
function wp_doing_cron(): bool { return false; }
function wp_doing_ajax(): bool { return false; }
function wp_get_current_user(): object { return (object)['roles'=>['administrator']]; }
function get_current_user_id(): int { return $GLOBALS['case']==='actor'?2:1; }
function get_current_blog_id(): int { return 1; }
function wp_get_session_token(): string { return $GLOBALS['case']==='session'?'changed':'fixture'; }
function wp_salt(string $type): string { return 'local-fixture-'.$type; }
function wp_generate_uuid4(): string { return '12345678-1234-4567-8901-'.bin2hex(random_bytes(6)); }
function wp_create_nonce(string $scope): string {
    return substr(hash('sha256',serialize([$scope,get_current_user_id(),wp_get_session_token()])),0,10);
}
function wp_nonce_field(string $scope,string $name,bool $referer): void {
    echo '<input type="hidden" name="'.$name.'" value="'.wp_create_nonce($scope).'">';
}
function wp_verify_nonce(string $nonce,string $scope): bool { return hash_equals(wp_create_nonce($scope),$nonce); }
function add_action(string $name,callable $handler): void { $GLOBALS['actions'][$name]=$handler; }
function doing_action(string $name): bool { return $name===$GLOBALS['action']; }
function home_url(string $path): string { return 'https://example.invalid'.$path; }
function site_url(string $path): string { return home_url($path); }
function admin_url(string $file): string { return home_url('/wp-admin/'.$file); }
function add_query_arg(array $args,string $url): string { return $url.'?'.http_build_query($args); }
function wp_unslash(string $s): string { return $s; }
function get_language_attributes(): string { return $GLOBALS['catalog']?'lang="nl-NL"':'lang="en-US"'; }
function wp_timezone(): \DateTimeZone { return new \DateTimeZone('UTC'); }
function wp_date(string $format,int $stamp,\DateTimeZone $zone): string { return gmdate($format,$stamp); }
function __(string $s): string { return $GLOBALS['catalog'][$s]??$s; }
function esc_html(string $s): string { return htmlspecialchars($s,ENT_QUOTES,'UTF-8'); }
function esc_attr(string $s): string { return esc_html($s); }
function esc_url(string $s): string { return esc_html($s); }
function esc_html__(string $s): string { return esc_html(__($s)); }
function esc_attr__(string $s): string { return esc_html(__($s)); }
function nocache_headers(): void {}
function header(string $line): void {
    [$name,$value]=explode(':',$line,2);
    $GLOBALS['headers'][strtolower($name)]=trim($value);
}
function wp_die(string $message,string $title='',array $args=[]): never {
    $GLOBALS['status']=$args['response']??500;
    echo $message;
    exit;
}
function wp_safe_redirect(string $target,int $code): bool {
    $GLOBALS['status']=$code;
    header('Location: '.$target);
    return true;
}
function wp_send_json(array $payload,?int $code=null): never {
    $GLOBALS['status']=$code??200;
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode($payload,JSON_THROW_ON_ERROR);
    exit;
}

/** Support the plugin's two option rows and transaction rollback. Never execute SQL. */
final class MemoryDatabase
{
    public string $prefix='test_', $options='test_options', $last_error='';
    public array $rows=[];
    private ?array $snapshot=null;

    public function suppress_errors(bool $on): bool { return false; }
    public function prepare(string $sql,...$args): array { return [$sql,...$args]; }
    public function get_var(array $query): int { return str_contains($query[0],'information_schema.TABLES')?1:0; }
    public function esc_like(string $value): string { return addcslashes($value, '_%\\'); }
    /** Only the restore-proof scan, over at most one campaign. */
    public function get_results(array $query,string $format): array
    {
        $name=NewsletterSingleRecord::PREFIX.CAMPAIGN;
        if ($query[2]!==$this->esc_like(NewsletterSingleRecord::PREFIX).'%' || !isset($query[3])) {
            throw new \LogicException('Unexpected scan');
        }
        if (!isset($this->rows[$name]) || $query[3]>=$name) { return []; }
        return [$this->get_row([$query[0],$query[1],$name],$format)];
    }
    public function get_row(array $query,string $format): ?array
    {
        $name=$query[2];
        if (!isset($this->rows[$name])) { return null; }
        $value=$this->rows[$name];
        $column=$name===BUDGET?'raw':'record';
        // Respect the production SELECT bound in both the current plugin and older upgrade fixtures.
        if (!preg_match('/OCTET_LENGTH\(option_value\)\s*<=\s*(\d+)/',$query[0],$matches)) {
            throw new \LogicException('Unbounded option read');
        }
        return ['option_name'=>$name,'autoload'=>'no',$column=>strlen($value)<=(int)$matches[1]?$value:null];
    }
    public function query(array|string $query): int
    {
        if (is_string($query)) {
            if ($query==='START TRANSACTION') { $this->snapshot=$this->rows; }
            elseif ($query==='ROLLBACK') { $this->rows=$this->snapshot; $this->snapshot=null; }
            elseif ($query==='COMMIT') { $this->snapshot=null; }
            elseif (!str_starts_with($query,'SET TRANSACTION')) { throw new \LogicException($query); }
            return 1;
        }
        if (str_starts_with($query[0],'INSERT')) {
            [,, $name,$value]=$query;
            if (isset($this->rows[$name])) { return 0; }
        } elseif (str_starts_with($query[0],'UPDATE')) {
            [,, $value,$name]=$query;
            if (!isset($this->rows[$name]) || (isset($query[4]) && $this->rows[$name]!==$query[4])) { return 0; }
            if ($GLOBALS['case']==='write' && $name!==BUDGET && $GLOBALS['calls']) { return 0; }
        } else { throw new \LogicException($query[0]); }
        $this->rows[$name]=$value;
        return 1;
    }
}

final class Foundation { public static function retired(): bool { return false; } }
final class Access {
    public const SETUP=1,TEST=2,OPERATE=3,PREPARE=4,CONTROL=5,AUDIENCE=6,CONSENT=7;
    public static function can(int $permission): bool { return $GLOBALS['case']!=='permissions'; }
}
final class RestoreGuard {
    public static function open($db): bool { return $GLOBALS['case']!=='restore'; }
    public static function openForQueue($db,$keys,$session): bool { return self::open($db); }
    public static function status($db): array { return ['state'=>self::open($db)?'open':'held','revision'=>hash('sha256','v1')]; }
}
final class SuppressionKeys {
    private bool $locked=false;
    public function acquire(): bool { return $this->locked=true; }
    public function ownsLock(string $session): bool { return $this->locked && $session==='site'; }
    public function release(): void { $this->locked=false; }
    public function lockCondition(string $session): string { return $this->ownsLock($session)?'1':'0'; }
    public static function sessionLockCondition(string $session): string { return $session==='site'?'1':'0'; }
}
final class Retirement { public static function safe_table($db,$table): bool { return $table===$db->options; } }
final class RehearsalWorker {
    public static function forNewsletter($db,$work): bool { return $work('site'); }
    public static function owns($db,$session): bool { return $session==='site'; }
}
final class NewsletterReadiness { public static function inspect(): array { return ['passed'=>true]; } }
final class InterfaceMode { public static function advanced(): bool { return false; } }
final class NewsletterWorker {
    public static function view(): array {
        return ['state'=>$GLOBALS['case']==='running'?'running':'idle',
            'generation'=>hash('sha256',$GLOBALS['case']==='generation'?'changed':'original')];
    }
}
final class Withdrawal {
    public function newsletterLinks(): self { return $this; }
    public function binding(): string { return 'issuer'; }
}
/** A minimal simulation queue. Completed checks still consume real budget slots. */
final class NewsletterQueue {
    public function needsSetup(): bool { return false; }
    public function prepare(string $id,string $digest): bool {
        if ($id!==CAMPAIGN || $GLOBALS['checked']!==null || $digest!==$GLOBALS['receipt']['digest']) { return false; }
        $GLOBALS['checked']=0;
        return true;
    }
    public function status(): ?array {
        global $checked,$receipt,$case;
        if ($checked===null) { return null; }
        $count=$receipt['count'];
        return ['simulated'=>$checked,'attempted'=>$checked,'count'=>$count,'held'=>$count-$checked,
            'skipped'=>0,'uncertain'=>0,'closed'=>0,
            'revision'=>hash('sha256','queue-'.$checked.($case==='revision'?'-changed':''))];
    }
    public function allowance(): ?array { return DeliveryBudget::status($GLOBALS['wpdb']); }
    public function simulate(string $id,string $digest,string $revision): bool {
        global $wpdb,$checked,$case,$receipt;
        if ($id!==CAMPAIGN || $digest!==$receipt['digest'] || $revision!==$this->status()['revision']) { return false; }
        $end=min($checked+($case==='partial'?2:20),$receipt['count']);
        while ($checked<$end && DeliveryBudget::reserve($wpdb,'site')===0) { ++$checked; }
        return true;
    }
}
final class NewsletterApprovals {
    public static function allowed(): bool { return true; }
    public static function canOperate(): bool { return true; }
    public static function simulationStates(): array { return []; }
    public function history(string $id): ?array {
        return $id===CAMPAIGN && $GLOBALS['receipt']['request_id']!==null ? $GLOBALS['receipt'] : null;
    }
    public function queue(): NewsletterQueue { return new NewsletterQueue(); }
    public function needsSetup(): bool { return false; }
    public function approve(string $id,string $selection,string $request,string $digest,bool $confirmed): bool {
        global $receipt;
        if (!$confirmed || $id!==CAMPAIGN || $selection!==SELECTION || $receipt['request_id']!==null
            || $digest!==$receipt['digest']) { return false; }
        $receipt['request_id']=$request;
        return true;
    }
    private static function recipients(): \Generator {
        global $readers,$case;
        foreach ($readers as $i=>$email) {
            if ($i===0 && $case==='missing') { continue; }
            if ($i===0 && $case==='invalid') { $email='invalid'; }
            if ($i===0 && $case==='replaced') { $email='replacement@example.org'; }
            if ($i===1 && $case==='duplicate') { $email=$readers[0]; }
            if ($i===1 && $case==='case_duplicate') { $email=ucfirst($readers[0]); }
            $titles=$i===0 ? [1=>'News',2=>'Events'] : [1=>'News'];
            yield sprintf('20000000-0000-4000-8000-%012d',$i+1)=>[$email,$titles];
        }
    }
    public function recipientView(string $id,string $selection): array|string {
        global $case,$receipt;
        if ($id!==CAMPAIGN || $selection!==SELECTION || $case==='consent') { return 'selection'; }
        return ['recipients'=>self::recipients(),'digest'=>$case==='changed'?hash('sha256','changed'):$receipt['digest'],
            'saved'=>['id'=>SELECTION,'counts'=>['unique'=>$receipt['count']]],
            'parent'=>['id'=>CAMPAIGN,'artifact'=>(object)['profile'=>$GLOBALS['profile']]],'settings_revision'=>'settings',
            'route'=>['label'=>'Recorder','from'=>'editor@example.org','sender'=>'Editor']];
    }
    public function singleView(): ?array {
        $view=$this->recipientView(CAMPAIGN,SELECTION);
        return is_array($view) && $view['digest']===$GLOBALS['receipt']['digest']?$view:null;
    }
    public function lockedSingle($receipt,$view,$revision,$position): ?NewsletterMessage {
        if ($GLOBALS['case']==='withdraw' && count($GLOBALS['calls'])===1 && $GLOBALS['handoff']) { return null; }
        $route=$view['route'];
        return new NewsletterMessage($GLOBALS['readers'][$position-1],$GLOBALS['profile']['subject'],
            $route['sender'],$route['from'],$GLOBALS['profile']['reply']);
    }
}
final readonly class NewsletterMessage {
    public function __construct(public string $to,public string $subject,public string $sender,
        public string $from,public string $reply) {}
}
final class WordPressTrial {
    public const ACTION='yt_news_wordpress_trial';
    public static function sendNewsletter(NewsletterMessage $copy,array $route,string $request): string {
        $permit=NewsletterSingle::authorization($copy,$route,$request);
        $GLOBALS['handoff']=true;
        try {
            if (!$permit || !$permit()) { return 'stopped'; }
            $GLOBALS['calls'][]=$copy->to;
            return match($GLOBALS['case']) {
                'fault'=>'rejected',
                'lost'=>throw new \RuntimeException('Recorder response lost'),
                default=>'accepted',
            };
        } finally { $GLOBALS['handoff']=false; }
    }
}

$wpdb=new MemoryDatabase();
$handoff=false;
$key=NewsletterSingleRecord::PREFIX.CAMPAIGN;
if (isset($state['record'])) { $wpdb->rows[$key]=$state['record']; }
$times=$state['times']??[];
$seed=['limit'=>17,'throttle'=>15,'full'=>20][$case]??0;
while (count(array_filter($times,fn($t)=>$t>time()-60))<$seed) { $times[]=time()-1; }
if ($times) {
    sort($times);
    $json=json_encode($times,JSON_THROW_ON_ERROR);
    $wpdb->rows[BUDGET]=hash('sha256',$json).'.'.$json;
}
$approvals=new NewsletterApprovals();
$delivery=new NewsletterGroupDelivery($approvals);
$delivery->register();
$guided=new NewsletterGuided($approvals);
$guided->register();
(new NewsletterSingleAdmin($approvals))->register();
$_POST=$input['fields']??[];
$_SERVER['REQUEST_METHOD']=$input['method']??'POST';
ob_start();
register_shutdown_function(static function() use($wpdb,$key) {
    global $calls,$headers,$status,$saved,$receipt,$checked;
    $body=ob_get_clean();
    $record=$wpdb->rows[$key]??null;
    $results=$record?(json_decode(substr($record,65),true)['results']??[]):[];
    $times=isset($wpdb->rows[BUDGET])?json_decode(substr($wpdb->rows[BUDGET],65),true):[];
    $state=compact('record','results','times');
    if ($saved) { $state+=['approval'=>$receipt['request_id'],'checked'=>$checked]; }
    echo json_encode(compact('body','status','headers','state','calls'),JSON_THROW_ON_ERROR);
});
if ($input['audit']??false) {
    $summary=isset($wpdb->rows[$key]) ? NewsletterSingleRecord::summary($wpdb,$receipt,
        ['option_name'=>$key,'autoload'=>'no','record'=>$wpdb->rows[$key]]) : null;
    wp_send_json(['summary'=>$summary,'proof'=>NewsletterSingleRecord::proof($wpdb)]);
}
if (!$_POST && $saved) {
    $view=$approvals->recipientView(CAMPAIGN,SELECTION);
    if (is_array($view)) { $guided->form($view,[],$approvals->history(CAMPAIGN)); }
    exit;
}
if (!$_POST) { $delivery->confirm($receipt,isset($state['record'])?null:$chosen,[]); }
$action='admin_post_'.($_POST['action']??'');
if (!isset($actions[$action])) { wp_die('No handler','',['response'=>403]); }
$actions[$action]();
