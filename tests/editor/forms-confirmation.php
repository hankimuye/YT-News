<?php
declare(strict_types=1);
namespace YTNews;

/**
 * Offline integration tests for automatic confirmations and legacy queued signups.
 * Run with PHP CLI 8.3+ and SQLite3. No WordPress bootstrap or network transport.
 * The companion command is a local double. Signup, opt-in, message and withdrawal services are real.
 */
if (PHP_SAPI!=='cli' || defined('ABSPATH')) { exit(1); }
define('ABSPATH',__DIR__.'/');
define('ARRAY_A','ARRAY_A');
define('ARRAY_N','ARRAY_N');
define('DAY_IN_SECONDS',86400);
define('YTN_FORMS_DB_ONLY',true);
require __DIR__.'/forms-signup.php';

const PLUGIN=__DIR__.'/../../yt-news/includes/';
foreach (['forms-signup','newsletter-profile','confirmation-message','opt-in-mail','opt-in','withdrawal',
    'privacy-requests','subscriber-review','campaign-audience-plan'] as $file) {
    require PLUGIN.'class-'.$file.'.php';
}
if (extension_loaded('sodium')) {
    require PLUGIN.'class-unsubscribe-token.php';
    require PLUGIN.'class-confirmation-token.php';
    echo "Using the plugin token implementation\n";
} else {
    // This process-only lookup replaces token storage when the local PHP build lacks Sodium.
    final class ConfirmationToken {
        private static array $claims=[];
        public static function available(): bool { return true; }
        public static function seal($id,$list,$version,$intent,$raw,$key): string {
            $token=bin2hex(random_bytes(48));
            self::$claims[$key][$token]=compact('id','list','version','intent','raw');
            return $token;
        }
        public static function open($token,$key): array|false { return self::$claims[$key][$token]??false; }
    }
    final class UnsubscribeToken {
        private static array $claims=[];
        public static function available(): bool { return true; }
        public static function seal($id,$list,$key): string {
            $token=bin2hex(random_bytes(48));
            self::$claims[$key][$token]=compact('id','list');
            return $token;
        }
        public static function open($token,$key): array|false { return self::$claims[$key][$token]??false; }
        public static function openNewsletter($token,$key): false { return false; }
    }
    echo "Using process-local token fixtures\n";
}

const MEMBER='10000000-0000-4000-8000-000000000001';
const REQUEST='10000000-0000-4000-8000-000000000002';
const EMAIL='reader@example.org';
const FORM=['subscriber'=>MEMBER,'list'=>'9','version'=>'2','request'=>REQUEST,
    'sender'=>'Newsletter desk','from'=>'desk@example.org'];
const NOTICE=['title'=>'Island news','controller'=>'News desk','notice'=>'One issue a month',
    'locale'=>'nl','list'=>9,'version'=>2];
const EVENTS='wp_yt_news_local_consent';

function check(bool $ok,string $name): void {
    if (!$ok) { throw new \RuntimeException($name); }
    echo "PASS $name\n";
}
final class TestError {
    public function __construct(private string $code) {}
    public function get_error_code(): string { return $this->code; }
}
class_alias(TestError::class,'WP_Error');
function is_wp_error($value): bool { return $value instanceof TestError; }
function site_url(string $path): string { return home_url($path); }
function wp_doing_ajax(): bool { return true; }
function wp_generate_uuid4(): string { return $GLOBALS['wpdb']->transaction ? MEMBER : REQUEST; }
function get_bloginfo(string $field): string { return $field==='name'?'Island &amp; News':''; }
function wp_strip_all_tags(string $value): string { return strip_tags($value); }
function current_user_can(string $cap): bool { return Access::$actor===7; }
function get_current_blog_id(): int { return 1; }
function get_current_user_id(): int { return Access::$actor; }
function wp_get_current_user(): object { return (object)['roles'=>Access::$actor?['administrator']:[]]; }
function wp_salt($purpose): string { return 'local-test-'.$purpose; }
function wp_parse_url($url,$part): mixed { return parse_url($url,$part); }
function home_url(string $path): string { return 'https://www.example.org'.$path; }
function admin_url(string $path): string { return home_url('/wp-admin/'.$path); }
function is_ssl(): bool { return true; }
function is_multisite(): bool { return false; }

final class Access {
    const AUDIENCE='audience',CONSENT='consent',TEST='test',SETUP='setup';
    public static int $actor=7;
    public static function can(string $cap): bool { return self::$actor===7; }
}
final class Foundation { public static function retired(): bool { return false; } }
final class Subscribers {
    const MAX_SUBSCRIBERS=5000;
    public function readiness(): array { return ['ready'=>true]; }
    public static function valid_id(string $id): bool { return $id===MEMBER; }
    public static function canonical(string $email): string { return strtolower($email); }
    public static function isTestAddress(string $email): bool { return str_ends_with($email,'.invalid'); }
}
final class PurposeImport {}
final class LocalConsent {
    const TTL=172800,COOLDOWN=900,DAILY=3;
    public function readiness(): array { return ['ready'=>true]; }
    public static function privacy_table($db): string { return EVENTS; }
}
final class RestoreGuard {
    public static function open($db): bool { return true; }
    public static function openForQueue($db,$keys,$session): bool { return $keys->ownsLock($session); }
}
final class Retirement {
    public static function safe_table($db,$table): bool { return true; }
    public static function session_condition($session): string { return $session==='71'?'1=1':'1=0'; }
}
final class SuppressionKeys {
    public static bool $suppressed=false;
    public function match(string $email): bool { return self::$suppressed; }
    public function blockedBatch(array $emails): array { return self::$suppressed?[MEMBER=>true]:[]; }
    public function lockCondition(string $session): string { return Retirement::session_condition($session); }
    public function acquire(): bool { return true; }
    public function release(): void {}
    public function ownsLock(string $session): bool { return $session==='71'; }
}
final class RequestBudget {
    public static int $calls=0;
    public function status(): string { return 'ready'; }
    public function begin(): bool { return true; }
    public function release(): void {}
    public function reserve($session): bool { ++self::$calls; return true; }
}
final class DeliveryBudget {
    public static int $wait=0;
    public static function reserve($db,$session): int { return self::$wait; }
}
final class VisitorContact {
    public static function status(): string { return 'ready'; }
    public static function same_site_https(string $url): bool { return str_starts_with($url,home_url('/')); }
}
final class Campaigns { public static function validId(string $id): bool { return $id===REQUEST; } }
final class DeliverySettings {
    public static bool $forms=false;
    public static function allowed(): bool { return Access::$actor===7; }
    public static function forConfirmation(?FormsSignup $signup=null): ?array {
        if ($signup ? (!self::$forms || !$signup->current()) : !self::allowed()) { return null; }
        return ['revision'=>hash('sha256','configuration')];
    }
}
final class NewsletterEditor { public static function version(): string { return '5.0.59'; } }
final class TestCommand {
    public function __construct(private array $data) {}
    public static function capability(): array { return ['contract'=>'yt-news-subscribe','version'=>1]; }
    public function current(): bool { return true; }
    public function projection(): array { return $this->data; }
}
class_alias(TestCommand::class,'YTForms\NewsletterRequest');
final class WordPressTrial {
    public static array $messages=[];
    public static string $response='accepted';
    public static function confirmationRoute(array $settings,string $sender,string $from): array {
        return compact('sender','from')+['label'=>'Local recorder','method'=>'wordpress'];
    }
    public static function sendConfirmation(OptInMail $message,?FormsSignup $signup=null,array $notice=[]): string {
        global $wpdb;
        if ($wpdb->transaction || !DeliverySettings::forConfirmation($signup)
            || ($signup && (!$signup->permits($message->to,$notice) || $notice!==NOTICE))
            || (!$signup && !DeliverySettings::allowed())) return 'blocked';
        self::$messages[]=$message;
        return self::$response;
    }
}

function command(): TestCommand {
    $catalog=FormsSignup::catalog();
    if (count($catalog)!==1) { throw new \RuntimeException('Expected one public notice'); }
    return new TestCommand(['site'=>1,'list'=>9,'version'=>2,'locale'=>'nl','notice_id'=>$catalog[0]['notice_id'],
        'binding'=>hash('sha256','binding'),'revision'=>hash('sha256','revision'),'request'=>bin2hex(random_bytes(32)),
        'email'=>EMAIL,'consent'=>true,'mode'=>'subscribe']);
}

function stageRequest(SignupDB $db,int $age=30): void {
    $command=command();
    $count=count(states($db));
    Access::$actor=0;
    $_SERVER['REQUEST_METHOD']='POST';
    $result=FormsSignup::submit($command);
    Access::$actor=7;
    if ($result!=='received' || count(states($db))!==$count+2) { throw new \RuntimeException('Signup failed: '.$result); }
    if ($age) {
        $created=time()-$age;
        $db->query($db->prepare("UPDATE %i SET created_at=%s,expires_at=CASE WHEN kind='intent' THEN %s ELSE NULL END
            WHERE id>%d",EVENTS,gmdate('Y-m-d H:i:s',$created),gmdate('Y-m-d H:i:s',$created+LocalConsent::TTL),$count));
    }
}

function fixture(int $age=30,bool $automatic=false): array {
    global $wpdb;
    $db=$wpdb=new SignupDB();
    $db->memory->createFunction('IF',static fn($condition,$yes,$no)=>$condition?$yes:$no,3);
    $db->memory->exec("INSERT INTO wp_yt_news_lists VALUES (9,'Island news','active',2);
        INSERT INTO wp_yt_news_purposes (list_id,version,controller,notice,locale)
        VALUES (9,2,'News desk','One issue a month','nl');");
    WordPressTrial::$messages=[];
    WordPressTrial::$response='accepted';
    Access::$actor=7;
    SuppressionKeys::$suppressed=false;
    RequestBudget::$calls=DeliveryBudget::$wait=0;
    DeliverySettings::$forms=$automatic;
    $_SERVER['REQUEST_METHOD']='POST';
    if (!$automatic) { stageRequest($db,$age); }
    return [$db,new OptIn($db),new Withdrawal($db)];
}

function states(SignupDB $db): array {
    if ($db->errors) { throw new \RuntimeException(implode("\n",$db->errors)); }
    return $db->get_col('SELECT state FROM '.EVENTS.' ORDER BY id');
}

/** Check the same proof chain the campaign selection will read. */
function audience(SignupDB $db,string $reason): bool {
    $review=new SubscriberReview($db,[9=>NOTICE],REQUEST);
    $rows=$db->get_results("SELECT s.*,m.subscriber_id,m.list_id,m.status AS association
        FROM wp_yt_news_subscribers s JOIN wp_yt_news_memberships m ON s.id=m.subscriber_id");
    if (!$rows || !$review->consume($rows,new SuppressionKeys($db))) return false;
    $result=$review->result('all',1);
    return $result['counts']['unique']===($reason==='confirmed'?1:0)
        && ($result['rows'][0]['reasons'][9]??'')===$reason;
}

function approve(OptIn $service): array {
    $review=$service->review(FORM);
    if (!$review || empty($review['form_request'])) { throw new \RuntimeException('Missing form review'); }
    return FORM+['binding'=>$review['binding']];
}

function links(OptInMail $mail): array {
    $urls=array_values(array_filter(explode("\r\n",$mail->text),static fn($line)=>str_starts_with($line,'https://')));
    if (count($urls)!==2 || !str_starts_with($urls[0],admin_url('admin-post.php?action=yt_news_confirm_subscription#'))
        || !str_starts_with($urls[1],admin_url('admin-post.php?action=yt_news_unsubscribe#'))
        || !str_contains($mail->html,$urls[0]) || !str_contains($mail->html,$urls[1])) {
        throw new \RuntimeException('Missing matching links in HTML and text');
    }
    return array_map(static fn($url)=>explode('#',$url)[1],$urls);
}

// The automatic path uses a fresh command from the visitor. A site with an unconfigured
// route keeps the receipt intact for later delivery and does not send an unsolicited batch.
[$db,$opt,$leave]=fixture(0,true);
$signup=command();
$another=command();
Access::$actor=0;
check(FormsSignup::submit($signup)==='received' && states($db)===['handed_off','released','pending','accepted']
    && count(WordPressTrial::$messages)===1 && RequestBudget::$calls===1 && audience($db,'pending'),
    'A visitor with a valid form receives one automatic handoff and remains pending');
$mail=WordPressTrial::$messages[0];
[$automaticProof,$automaticLeave]=links($mail);
check($mail->to===EMAIL && $mail->profile['from']==='wordpress@example.org'
    && $mail->profile['sender']==='Island & News' && $automaticProof!==$automaticLeave,
    'Automatic confirmation uses the site sender and two separate private links');
check(FormsSignup::submit($signup)==='received' && FormsSignup::submit($another)==='received'
    && count(WordPressTrial::$messages)===1 && RequestBudget::$calls===1 && count(states($db))===4,
    'Neither replay nor a fresh request while awaiting confirmation duplicates the message');
Access::$actor=7;
check($opt->statuses(MEMBER)===[9=>'awaiting'],'An automatically issued link is awaiting recipient confirmation');
Access::$actor=0;
$automaticView=$opt->preview($automaticProof);
check(is_array($automaticView) && audience($db,'pending') && $opt->confirm($automaticProof,$automaticView['review'])===true
    && audience($db,'confirmed') && is_wp_error($opt->confirm($automaticProof,$automaticView['review'])),
    'An automatic confirmation is eligible only after a one-use affirmative response');
check($db->query("UPDATE ".EVENTS." SET digest='' WHERE kind='dispatch' AND state='accepted'")===1
    && audience($db,'invalid'),'A missing automatic delivery proof blocks campaign eligibility even with a grant');

[$db,$opt]=fixture(0,true);
$signup=command();
DeliveryBudget::$wait=15;
Access::$actor=0;
check(FormsSignup::submit($signup)==='received' && states($db)===['queued','queued']
    && !WordPressTrial::$messages && RequestBudget::$calls===1,
    'No automatic handoff can bypass the rolling site delivery limit');
DeliveryBudget::$wait=0;
check(FormsSignup::submit($signup)==='received' && count(WordPressTrial::$messages)===1
    && states($db)===['handed_off','released','pending','accepted'] && RequestBudget::$calls===1,
    'The same form can resume its own unattempted receipt once delivery capacity is available');

[$db,$opt]=fixture(0,true);
$signup=command();
check(FormsSignup::submit($signup)==='received' && count(WordPressTrial::$messages)===1
    && $db->get_col('SELECT actor_id FROM '.EVENTS.' ORDER BY id')===['0','0','0','0'],
    'Testing a public signup while logged in does not record manual administrator approval');

foreach (['rejected','uncertain'] as $outcome) {
    [$db,$opt]=fixture(0,true);
    $signup=command();
    $another=command();
    WordPressTrial::$response=$outcome;
    Access::$actor=0;
    check(FormsSignup::submit($signup)==='received' && FormsSignup::submit($signup)==='received'
        && FormsSignup::submit($another)==='received' && count(WordPressTrial::$messages)===1
        && states($db)===['handed_off','released',$outcome==='rejected'?'cancelled':'pending',$outcome],
        'An automatic '.$outcome.' handoff cannot be repeated by duplicate submissions');
    Access::$actor=7;
    check($opt->statuses(MEMBER)===[9=>($outcome==='rejected'?'failed':'uncertain')],
        'The administrator can distinguish an automatic '.$outcome.' handoff');
}

[$db,$opt]=fixture(30);
DeliverySettings::$forms=true;
check(states($db)===['queued','queued'] && !WordPressTrial::$messages,
    'Making the route available does not send older queued requests');
$fresh=command();
Access::$actor=0;
check(FormsSignup::submit($fresh)==='received' && count(WordPressTrial::$messages)===1
    && states($db)===['handed_off','released','pending','accepted'] && RequestBudget::$calls===1,
    'A fresh signup for the same address resumes an intact unsent request without a second admission charge');

// Keep coverage of the separate operator-initiated path for previously staged requests.
[$db,$opt,$leave]=fixture();
$receipt=$db->get_col('SELECT digest FROM '.EVENTS.' ORDER BY id');
check($opt->statuses(MEMBER)===[9=>'queued'] && audience($db,'pending')
    && RequestBudget::$calls===1 && $leave->messageUrl(MEMBER,9,1)==='',
    'A staged signup has no confirmation or withdrawal capability');
Access::$actor=0;
check(!$opt->review(FORM) && !WordPressTrial::$messages,'A visitor cannot approve a pending request');
Access::$actor=7;
$form=approve($opt);
check(states($db)===['queued','queued'] && !WordPressTrial::$messages,
    'Administrator review alone neither sends mail nor grants consent');
DeliveryBudget::$wait=30;
check($opt->send($form)==='delivery_limit' && states($db)===['queued','queued'] && !WordPressTrial::$messages,
    'A full delivery window preserves the pending request');
DeliveryBudget::$wait=0;
$db->fault='dispatch';
check($opt->send($form)==='blocked' && states($db)===['queued','queued'] && !WordPressTrial::$messages,
    'Failure recording the new dispatch rolls back both staging transitions and the new intent');
$db->fault='';
$outcome=$opt->send($form);
check($outcome==='accepted' && states($db)===['handed_off','released','pending','accepted']
    && $opt->statuses(MEMBER)===[9=>'awaiting'] && audience($db,'pending') && count(WordPressTrial::$messages)===1,
    'One reviewed request produces one recorded confirmation and no active subscription');
check(RequestBudget::$calls===1 && $db->get_col('SELECT actor_id FROM '.EVENTS.' ORDER BY id')===['0','0','7','7']
    && $db->get_col('SELECT digest FROM '.EVENTS.' WHERE actor_id=0 ORDER BY id')===
        $receipt,
    'Handoff preserves the original receipt and avoids charging the form request budget twice');
check($opt->send($form)==='changed' && count(WordPressTrial::$messages)===1,
    'Replaying the reviewed form does not issue a second confirmation');
$mail=WordPressTrial::$messages[0];
[$proof,$unsubscribe]=links($mail);
check($proof!==$unsubscribe && $mail->to===EMAIL && str_contains($mail->html,'lang="nl"')
    && str_contains($mail->text,'48 uur') && $mail->request===REQUEST,
    'The mapped mailbox gets distinct confirmation and withdrawal links in both Dutch alternatives');
Access::$actor=0;
$preview=$opt->preview($proof);
check(is_array($preview) && ($preview['notice']??'')===NOTICE['notice'] && $preview['version']===2
    && states($db)===['handed_off','released','pending','accepted'] && is_wp_error($opt->preview($unsubscribe)),
    'Recipient preview shows the current notice without recording consent');
check(is_wp_error($opt->confirm($proof,str_repeat('0',64))) && $opt->unsubscribeUrl($proof)==='',
    'A wrong review reference cannot grant consent');
check($opt->confirm($proof,$preview['review'])===true
    && states($db)===['handed_off','released','consumed','accepted','recorded']
    && $opt->unsubscribeUrl($proof)!=='',
    'An intentional confirmation consumes the live proof and supplies an opt-out');
$grant=$db->get_row("SELECT * FROM ".EVENTS." WHERE kind='grant'");
check($grant['actor_id']==='0' && $grant['ref_id']==='3' && $grant['source']==='double_opt_in'
    && $opt->matchesNotice(MEMBER,3,NOTICE,$grant['digest'])
    && is_wp_error($opt->confirm($proof,$preview['review'])) && count(states($db))===5,
    'The signed grant belongs to the actual mail intent and cannot be replayed');
Access::$actor=7;
check($opt->statuses(MEMBER)===[9=>'confirmed'] && audience($db,'confirmed') && !$opt->review(FORM),
    'Only the confirmed subscriber becomes eligible in the campaign review');
Access::$actor=0;
$view=$leave->preview($unsubscribe);
check(is_array($view) && $view['title']===NOTICE['title']
    && $leave->withdraw($unsubscribe,$view['review'],'list',$count)===true && $count===1
    && $db->get_var("SELECT status FROM wp_yt_news_memberships")==='removed'
    && $db->get_var("SELECT kind FROM ".EVENTS." ORDER BY id DESC LIMIT 1")==='withdraw' && audience($db,'withdrawn'),
    'Withdrawing from the confirmed list removes campaign eligibility');
check($leave->withdraw($unsubscribe,$view['review'],'list')===true && count(states($db))===6
    && is_wp_error($opt->confirm($proof,$preview['review'])),
    'Repeated withdrawal remains idempotent and the old proof cannot restore the subscription');

[$db,$opt]=fixture(LocalConsent::TTL);
check($opt->statuses(MEMBER)===[9=>'form_closed'] && audience($db,'expired') && !$opt->review(FORM) && !WordPressTrial::$messages,
    'An expired staged pair cannot fall back to an ordinary opt-in');
// Exercise just the bounded cleanup of form requests, independently of WordPress maintenance.
$privacy=new PrivacyRequests($db,new Subscribers());
$expire=new \ReflectionMethod($privacy,'expireFormRequests');
$now=gmdate('Y-m-d H:i:s');
$requestDigest=$db->get_var("SELECT digest FROM ".EVENTS." WHERE kind='dispatch'");
check($expire->invoke($privacy,EVENTS,$now,'71',100)===1 && states($db)===['expired','expired']
    && $db->get_col('SELECT digest FROM '.EVENTS.' ORDER BY id')===['',$requestDigest],
    'Expiry clears the staged intent proof and retains the receipt for replay detection');
check($expire->invoke($privacy,EVENTS,$now,'71',100)===0 && !$opt->review(FORM)
    && !WordPressTrial::$messages,'Repeated expiry leaves the closed request unavailable');
foreach ([
    'missing dispatch'=>"DELETE FROM wp_yt_news_local_consent WHERE id=2",
    'wrong dispatch reference'=>"UPDATE wp_yt_news_local_consent SET ref_id=999 WHERE id=2",
    'changed notice'=>"UPDATE wp_yt_news_purposes SET notice='A different purpose'",
    'new purpose version'=>"UPDATE wp_yt_news_lists SET purpose_version=3",
    'archived list'=>"UPDATE wp_yt_news_lists SET status='archived'",
    'changed consent digest'=>"UPDATE wp_yt_news_local_consent SET digest='".str_repeat('4',64)."' WHERE id=1",
] as $name=>$mutation) {
    [$db,$opt]=fixture();
    $reviewed=approve($opt);
    $db->query($mutation);
    check(!$db->errors && !$opt->review(FORM) && $opt->send($reviewed)==='changed' && !WordPressTrial::$messages,
        'Staged review fails after '.$name);
}
[$db,$opt]=fixture();
$prior=approve($opt);
$db->query("UPDATE ".EVENTS." SET created_at='2000-01-01 00:00:00',expires_at=CASE WHEN kind='intent' THEN '2000-01-03 00:00:00' ELSE NULL END");
stageRequest($db,5);
check(approve($opt)!==$prior && $opt->send($prior)==='changed' && !WordPressTrial::$messages,
    'Replacing both staged rows invalidates an earlier administrator review');
[$db,$opt]=fixture();
$prior=approve($opt);
SuppressionKeys::$suppressed=true;
check($opt->send($prior)==='changed' && states($db)===['queued','queued'] && !WordPressTrial::$messages,
    'Suppression after review stops delivery');
[$db,$opt]=fixture();
$prior=approve($opt);
$db->fault='lost-ack';
check($opt->send($prior)==='uncertain' && states($db)===['handed_off','released','pending','sending']
    && $opt->send($prior)==='changed' && !WordPressTrial::$messages,
    'A lost commit acknowledgement cannot trigger an unverified or duplicate handoff');
[$db,$opt]=fixture();
WordPressTrial::$response='rejected';
check($opt->send(approve($opt))==='rejected' && states($db)===['handed_off','released','cancelled','rejected']
    && is_wp_error($opt->preview(links(WordPressTrial::$messages[0])[0])),
    'A refused confirmation closes the generated proof');
[$db,$opt]=fixture();
$db->query('DELETE FROM '.EVENTS);
RequestBudget::$calls=0;
$review=$opt->review(FORM);
check(is_array($review) && empty($review['form_request'])
    && $opt->send(FORM+['binding'=>$review['binding']])==='accepted' && RequestBudget::$calls===1
    && states($db)===['pending','accepted'],
    'Ordinary manual approval remains available and still reserves a request slot');
