<?php
declare(strict_types=1);
namespace YTNews;

/**
 * Offline test of a signed 1,000-reader simulation, individual consent checks and handoff.
 * Run from the checkout root with php tests/editor/dispatch-services.php.
 * WordPress, SQL results, worker admission, token storage and both transports are local doubles.
 */
if (PHP_SAPI!=='cli' || defined('ABSPATH')) { exit(1); }
define('ABSPATH',__DIR__.'/');
define('ARRAY_N','ARRAY_N');
define('ARRAY_A','ARRAY_A');
foreach (['newsletter-approvals','newsletter-queue','newsletter-ledger','campaign-audience','campaign-audience-plan',
    'campaign-approval-locks','subscribers','subscriber-review','opt-in','newsletter-media','delivery-settings',
    'newsletter-profile','newsletter-renderer','newsletter-message','email-html','email-text','wordpress-trial'] as $file) {
    require __DIR__.'/../../yt-news/includes/class-'.$file.'.php';
}

const CAMPAIGN='10000000-0000-4000-8000-100000000001';
const SELECTION='10000000-0000-4000-8000-100000000002';
const REQUEST='10000000-0000-4000-8000-100000000003';
const APPROVED='2020-03-01 00:00:00';
const TOTAL=1000;
function subscriberId(int $n): string { return sprintf('20000000-0000-4000-8000-%012d',$n); }
function check(bool $ok,string $test): void {
    if (!$ok) { throw new \RuntimeException($test); }
    echo "PASS $test\n";
}
function wp_salt(string $key): string { return 'local-test-salt-'.$key; }
function get_current_blog_id(): int { return 1; }
function admin_url(string $path): string { return 'https://example.invalid/wp-admin/'.$path; }
function get_option(string $name): array {
    if ($name==='yt_news_delivery_v1') { return ['route'=>'wordpress','smtp'=>['host'=>'smtp.example.invalid','port'=>465]]; }
    return ['phase'=>'ready','schema'=>1,'dispatch_inhibited'=>true];
}
function maybe_serialize($x): string { return serialize($x); }
function is_ssl(): bool { return true; }
function is_multisite(): bool { return false; }
function __($word): string { return $word; }
function user_can(int $id,string $cap): bool { return $id===7 && ($cap!==Access::SECRETS || Access::$secrets); }

final class Access { const SETUP='setup',SECRETS='secrets'; public static bool $secrets=true; }
final class NewsletterDispatch {
    public bool $active=true;
    public function permits(string $id=''): bool { return $this->active && ($id===CAMPAIGN || $id===''); }
    public function operator(): int { return 7; }
}
final class NewsletterSingle {
    public static ?\Closure $permit=null;
    public static function allowed(): bool { return false; }
    public static function authorization($message,$route,$request): ?\Closure {
        $cb=self::$permit;
        self::$permit=null;
        return $cb;
    }
}
final class Foundation {
    const STATE='platform',SCHEMA=1;
    public function readiness(): array { return ['ready'=>true]; }
}
final class Campaigns {
    const STATE='campaigns';
    public static array $current;
    public static function validId(string $id): bool { return in_array($id,[CAMPAIGN,SELECTION,REQUEST],true); }
    public function find($id,$worker): ?array { return $worker?->permits($id) ? self::$current : null; }
}
final class CampaignApprovalStorage { const NEWSLETTER_STATE='approvals'; }
final class NewsletterQueueStorage {
    const STATE='queue';
    public function ready(): bool { return true; }
    public function table(): string { return 'queue'; }
}
final class VisitorContact { const OPTION='visitors'; }
final class PurposeImport {}
final class LocalConsent {}
final class CampaignArtifact { const MAX_PAYLOAD=1000000; }
final class SuppressionKeys {
    public array $blocked=[];
    public function blockedBatch($emails): array { return $this->blocked; }
    public function status(): string { return 'ready'; }
}
final class UnsubscribeToken {
    public static array $claims=[];
    public static function sealNewsletter(string $id,array $lists,string $scope,string $key): string {
        $token='fixture-'.count(self::$claims);
        self::$claims[$token]=compact('id','lists','scope');
        return $token;
    }
    public static function openNewsletter(string $token,string $key): array|false { return self::$claims[$token]??false; }
}
final class SmtpMail { public static function path($settings): string { return 'bound'; } }
final class SmtpCredentials {
    public static array $reply=[];
    public static int $calls=0;
    public static function submit($trial,$record): array { self::$calls++; return self::$reply; }
}
final class WordPressMail {
    public static function single($trial): string { throw new \RuntimeException('Unexpected fallback'); }
}

/** Only service reads are supported. The fixture cannot write a ledger or make a delivery. */
final class DispatchDatabase {
    public string $last_error='', $prefix='wp_', $options='opts', $posts='post', $variant='';
    public array $row, $stored, $rows;
    private array $args=[];
    public function prepare(string $sql,...$params): string { $this->args=$params; return $sql; }
    public function get_var(string $sql): string { return serialize(get_option('yt_news_delivery_v1')); }
    public function get_row(string $sql,string $format): array {
        if (!str_contains($sql,'FOR UPDATE')) { throw new \RuntimeException('Unlocked approval or selection'); }
        return str_contains($sql,'c.draft_id') ? $this->row : $this->stored;
    }
    public function scope(int $id): array {
        return ['id'=>$id,'title'=>'List '.$id,'purpose_version'=>1,'notice'=>'notice','controller'=>'controller',
            'locale'=>'en','created_at'=>'2020-01-01 00:00:00'];
    }
    public function notice(int $list): array {
        return ['title'=>'List '.$list,'controller'=>'controller','notice'=>'notice','locale'=>'en','list'=>$list,'version'=>1];
    }
    public function members(string $id): array {
        $email='reader'.(int)substr($id,-12).'@example.org';
        if ($this->variant==='changed') { $email='replacement@example.org'; }
        $hash=hash('sha256',$email);
        return array_map(fn($list)=>['subscriber_id'=>$id,'id'=>$id,'email'=>$email,'canonical_key'=>$hash,
            'folded_key'=>$hash,'status'=>$this->variant==='erased'?'erased':'unverified',
            'association'=>'pending','list_id'=>$list],[1,2]);
    }
    private function evidence(array $ids): array {
        $rows=[];
        $key=hash_hmac('sha256',"yt-news:double-opt-in:v1\0wp_yt_news_local_consent\0".
            admin_url('admin-post.php?action=yt_news_confirm_subscription'),wp_salt('auth'),true);
        foreach ($ids as $id) {
            foreach ([1,2] as $list) {
                $notice=$this->notice($list);
                unset($notice['title']);
                $digest=hash_hmac('sha256',json_encode(['grant-v2',$id,1,$notice],JSON_THROW_ON_ERROR),$key);
                $rows[]=['scope_id'=>$list,'subscriber_id'=>$id,'request_id'=>'1','dispatch_id'=>'2','grant_id'=>'3',
                    'grants'=>1,'sender'=>'4','requester'=>'4','intent'=>'consumed','transport'=>'accepted',
                    'grant_state'=>'recorded','sent_for'=>'1','granted_for'=>'1','confirmed_at'=>'2020-02-01 12:00:00',
                    'requested'=>'2020-02-01 11:00:00','expires_at'=>'2020-02-01 13:00:00',
                    'digest'=>$this->variant==='invalid'?'invalid':$digest,
                    'list_stop'=>$list===1 && $this->variant==='partial','site_stop'=>$this->variant==='withdrawn'];
            }
        }
        return $rows;
    }
    public function get_results(string $sql,string $format): ?array {
        if (str_contains($sql,'SELECT h.*')) {
            if ($this->variant==='sql-error') { return null; }
            return $this->variant==='absent' ? [] : $this->evidence(array_slice($this->args[0],4,-5));
        }
        if (!str_contains($sql,'FOR UPDATE')) { throw new \RuntimeException('Unlocked delivery input'); }
        if (str_contains($sql,'scope_mask')) { return $this->rows; }
        if (str_contains($sql,'FROM %i l LEFT JOIN')) {
            return array_map(fn($id)=>$this->scope($id)+['status'=>$this->variant==='archived'?'archived':'active'],[1,2]);
        }
        if (str_contains($sql,'m.status AS association')) { return $this->members($this->args[4]); }
        if (str_contains($sql,'FORCE INDEX (PRIMARY)')) { return [['id'=>$this->args[1]]]; }
        if (str_contains($sql,'FORCE INDEX (subscriber_scope)')) { return []; }
        throw new \RuntimeException('Unexpected database query');
    }
}

$wpdb=$db=new DispatchDatabase();
$campaigns=new Campaigns();
$audience=new CampaignAudience($db,new Foundation(),$campaigns);
$approvals=new NewsletterApprovals($db,$campaigns,$audience);
$dispatch=new NewsletterDispatch();
$keys=new SuppressionKeys();
$issuer=new NewsletterLinks('https://example.invalid/unsubscribe#','fixture');
$profile=NewsletterProfile::defaults('Mail');
foreach (['from','reply','contact'] as $field) { $profile[$field]=$field.'@example.org'; }
$footer=NewsletterRenderer::footer('en');
$block=['type'=>'text','align'=>'left','tokens'=>[['type'=>'text','value'=>'Mail content']]];
$sections=[['rows'=>[['columns'=>[['blocks'=>[$block]]]]]]];
$mail=new EmailArtifact(2,9,'5.0.59',$profile,[],EmailHtml::render($sections,$profile,$footer),
    EmailText::render($sections,$profile,$footer),[]);
$parent=['id'=>CAMPAIGN,'draft_id'=>'2','draft_revision'=>'9','artifact_digest'=>$mail->digest,
    'artifact_hash'=>str_repeat('b',64),'subject'=>'Mail','route_intent'=>'smtp','created_by'=>'7','created_at'=>APPROVED];
$receipt=['mode'=>'newsletter-approval-v1','campaign'=>CAMPAIGN,'subscriber_selection'=>SELECTION,
    'request_id'=>REQUEST,'digest'=>str_repeat('c',64),'revision'=>9,'count'=>TOTAL,'actor'=>7,'date'=>APPROVED];
$review=new SubscriberReview($db,[1=>$db->notice(1),2=>$db->notice(2)],CAMPAIGN);
$lists=[];
foreach ([1,2] as $list) {
    $lists[]=['id'=>$list,'version'=>1,'title'=>'List '.$list,'purpose'=>hash('sha256',CampaignAudiencePlan::encode($db->scope($list)))];
}
foreach (array_chunk(range(1,TOTAL),250) as $positions) {
    $members=[];
    foreach ($positions as $i) { array_push($members,...$db->members(subscriberId($i))); }
    if (!$review->consume($members,$keys,true)) { throw new \RuntimeException('Could not prepare selection'); }
}
$plan=$review->plan($parent,$lists,$review->result('all',1)['counts']);
check(($plan['counts']['unique']??0)===TOTAL,'1,000 original readers have signed grants on both lists');
$raw=CampaignAudiencePlan::encode($plan);
$digest=hash('sha256',$raw);
$saved=CampaignAudiencePlan::summary($plan,$digest)+['id'=>SELECTION,'date'=>APPROVED];
$seal=hash_hmac('sha256',serialize(['newsletter-approval-v1',1,$receipt]),wp_salt('auth'));
$db->stored=['id'=>SELECTION,'campaign_id'=>CAMPAIGN,'payload'=>$raw,'digest'=>$digest,'created_at'=>APPROVED,'created_by'=>7];
$db->row=[...array_values($parent),SELECTION,$digest,APPROVED,CAMPAIGN,SELECTION,REQUEST,'7',APPROVED,
    hash('sha256',CampaignAudiencePlan::encode($receipt+['seal'=>$seal])),'11','11'];
$parent['artifact']=$mail;
Campaigns::$current=$parent;
$settings=DeliverySettings::forCampaign($parent,$dispatch);
$route=WordPressTrial::confirmationRoute($settings,$profile['sender'],$profile['from']);
$view=compact('parent','saved','route')+['page'=>11,'states'=>NewsletterApprovals::simulationStates(),
    'settings_revision'=>$settings['revision'],'digest'=>$receipt['digest']];
$state=['masks'=>array_fill(1,TOTAL,3),'completed'=>array_fill(1,TOTAL,'simulated'),
    'attempts'=>array_fill(1,TOTAL,[3,APPROVED]),'times'=>array_fill(0,TOTAL+1,APPROVED)];
$rows=$db->rows=NewsletterLedger::rows($receipt,$state);
$revision=NewsletterLedger::revision($rows);
$run=function(string $variant,int $position=TOTAL,?int &$mask=null,?string $rev=null)
    use ($db,$approvals,$receipt,$view,$keys,$issuer,$dispatch,$revision) {
    $db->variant=$variant;
    return $approvals->lockedSingle($receipt,$view,$rev??$revision,$position,$keys,$issuer,$dispatch,$mask);
};
$mask=null;
$copy=$run('full',TOTAL,$mask);
check($copy?->to==='reader1000@example.org' && $mask===3,'The last signed ordinal resolves to its original mailbox');
check($run('partial',TOTAL,$mask)===null,'A changed list set during mailer setup invalidates the prepared envelope');
check($run('withdrawn',TOTAL,$mask)==='skipped','A full withdrawal during mailer setup discards the prepared envelope');
$mask=null;
$first=$run('partial',1,$mask);
check($first?->to==='reader1@example.org' && $mask===2 && end(UnsubscribeToken::$claims)['lists']===[2],
    'A remaining original grant gets links only for its approved list');
foreach (['withdrawn','changed','erased','archived'] as $case) {
    check($run($case)==='skipped','Skip a verified exclusion, '.$case);
}
$keys->blocked=[subscriberId(TOTAL)=>true];
check($run('suppressed')==='skipped','A suppressed mailbox is excluded');
$keys->blocked=[];
foreach (['sql-error','invalid','absent'] as $case) {
    check($run($case)===null,'Hold on unknown consent, '.$case);
}
check($run('stale',TOTAL,rev:'wrong')===null && $run('bounds',TOTAL+1)===null,'Reject stale revisions and out-of-range ordinals');
$db->rows[3][3]='1';
check($run('tampered')===null,'An unrelated tampered position invalidates the whole queue');
$db->rows=$rows;
unset($db->rows[1009]);
check($run('missing-intent')===null,'Every signed intent is required');
$state['completed'][7]='uncertain';
$db->rows=NewsletterLedger::rows($receipt,$state);
check($run('unknown',TOTAL,rev:NewsletterLedger::revision($db->rows))===null,'Every simulation must have a known outcome');
$state['completed'][7]='simulated';
$state['masks'][TOTAL]=2;
$db->rows=NewsletterLedger::rows($receipt,$state);
$mask=null;
check($run('full',TOTAL,$mask,NewsletterLedger::revision($db->rows)) instanceof NewsletterMessage && $mask===2,
    'A later grant cannot restore a scope dropped during simulation');

$route+=['campaign'=>CAMPAIGN,'settings_revision'=>$settings['revision']];
$send=fn(array $overrides=[])=>WordPressTrial::sendNewsletter($copy,$overrides+$route,REQUEST,$dispatch);
NewsletterSingle::$permit=fn()=>true;
Access::$secrets=false;
check($send()==='blocked','An operator without SMTP access cannot use the account');
Access::$secrets=true;
$dispatch->active=false;
check($send()==='blocked','An expired dispatch cannot enter the adapter');
$dispatch->active=true;
foreach (['campaign'=>REQUEST,'settings_revision'=>str_repeat('0',64),'sender'=>'Other','path'=>'other'] as $field=>$value) {
    check($send([$field=>$value])==='blocked','Recheck the approved '.$field);
}
NewsletterSingle::$permit=fn()=>false;
check($send()==='blocked' && SmtpCredentials::$calls===0,'A revoked last authorization cannot pass a copy to the adapter');
foreach (['sender','recipient','data','final'] as $stage) {
    foreach (['transient'=>'transient','permanent'=>'rejected','uncertain'=>'uncertain','blocked'=>'blocked',
        'unknown'=>'uncertain','accepted'=>$stage==='final'?'accepted':'uncertain'] as $status=>$expected) {
        SmtpCredentials::$reply=compact('stage','status');
        NewsletterSingle::$permit=fn()=>true;
        if ($send()!==$expected || $send()!=='blocked') { throw new \RuntimeException("Unexpected $stage $status outcome"); }
    }
}
SmtpCredentials::$reply=['stage'=>'unknown','status'=>'transient'];
NewsletterSingle::$permit=fn()=>true;
check($send()==='uncertain' && SmtpCredentials::$calls===25,
    'One authorization per handoff and retries only for proven temporary SMTP replies');
