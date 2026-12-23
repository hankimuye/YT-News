<?php
declare(strict_types=1);
namespace YTNews;

/** Offline report reads with real signed approvals and records. No WordPress, SQL or transport. */
if (PHP_SAPI!=='cli' || defined('ABSPATH')) { exit(1); }
define('ABSPATH',__DIR__.'/');
define('DB_NAME','history_fixture');
define('ARRAY_A','ARRAY_A');
foreach (['campaign-audience-plan','newsletter-approvals','newsletter-single','newsletter-single-record',
    'newsletter-delivery-history'] as $file) {
    require __DIR__.'/../../yt-news/includes/class-'.$file.'.php';
}
function get_current_blog_id(): int { return 1; }
function wp_salt(string $type): string { return 'history-fixture-'.$type; }
function is_admin(): bool { return true; }
function is_ssl(): bool { return true; }
function is_multisite(): bool { return false; }
function wp_doing_cron(): bool { return false; }
function wp_doing_ajax(): bool { return false; }
function wp_get_current_user(): object { return (object)['roles'=>['administrator']]; }
final class Foundation { public static function retired(): bool { return false; } }
final class Access {
    const SETUP=1, TEST=2, OPERATE=3, PREPARE=4, CONTROL=5, AUDIENCE=6, CONSENT=7, ACTIVITY=8;
    public static function can(int $cap): bool { return true; }
}
final class RestoreGuard { public static function open($db): bool { return true; } }
final class RecordNames { public static function campaignLabels(array $ids): array { return []; } }
final class CampaignApprovalStorage { public function ready(): bool { return true; } }
final class Campaigns {
    public static function validId(string $id): bool { return in_array($id,[MAILING,SELECTION,REQUEST],true); }
    public function readiness(): bool { return true; }
}
const MAILING='10000000-0000-4000-8000-000000000001';
const SELECTION='10000000-0000-4000-8000-000000000002';
const REQUEST='10000000-0000-4000-8000-000000000003';

final class ReportDatabase
{
    public string $prefix='test_', $options='test_options', $last_error='', $record='';
    public array $approval=[];
    public function suppress_errors(bool $on): bool { return false; }
    public function esc_like(string $s): string { return addcslashes($s,'_%\\'); }
    public function prepare(string $sql,...$args): array { return [$sql,...$args]; }
    public function get_results(array $query,string $format): array {
        [$sql,$table]=$query;
        if ($table===$this->prefix.'yt_news_newsletter_approvals') { return [$this->approval]; }
        if ($table!==$this->options || !preg_match('/OCTET_LENGTH\(option_value\)<=(\d+),/',$sql,$m)) {
            throw new \RuntimeException('Expected a bounded report query');
        }
        return [['option_name'=>NewsletterSingleRecord::PREFIX.MAILING,'autoload'=>'no',
            'record'=>strlen($this->record)<=(int)$m[1] ? $this->record : null]];
    }
}
function check(bool $passed,string $label): void {
    if (!$passed) { throw new \RuntimeException($label); }
    echo "PASS $label\n";
}
$_SERVER['REQUEST_METHOD']='GET';
$wpdb=new ReportDatabase();
$receipt=['mode'=>'newsletter-approval-v1','campaign'=>MAILING,'subscriber_selection'=>SELECTION,
    'request_id'=>REQUEST,'digest'=>str_repeat('a',64),'revision'=>3,'count'=>1000,'actor'=>1,'date'=>'2026-12-23 01:01:01'];
$seal=(new \ReflectionMethod(NewsletterApprovals::class,'fingerprint'))->invoke(null,$receipt);
$payload=CampaignAudiencePlan::encode($receipt+['seal'=>$seal]);
$wpdb->approval=['id'=>MAILING,'campaign_id'=>MAILING,'draft_revision'=>'3','snapshot_id'=>SELECTION,
    'request_id'=>REQUEST,'actor_id'=>'1','approved_at'=>$receipt['date'],'payload'=>$payload,
    'digest'=>hash('sha256',$payload),'subject'=>'Newsletter','route_intent'=>'wordpress'];

$sign=new \ReflectionMethod(NewsletterSingleRecord::class,'seal');
foreach ([1000,1001,101,100,20] as $size) {
    $row=['request'=>REQUEST,'positions'=>range(max(1,1001-$size),max($size,1000)),'actor'=>PHP_INT_MAX,'started'=>1798000000,
        'status'=>'group','finished'=>1798000100,'results'=>array_fill(0,$size,'accepted')];
    $wpdb->record=$sign->invoke(null,$wpdb,$receipt,$row);
    if ($size===1000) {
        check(NewsletterSingleRecord::MAX_BYTES===16384 && strlen($wpdb->record)>2048 &&
            strlen($wpdb->record)<=NewsletterSingleRecord::MAX_BYTES, '1,000 positions and outcomes fit the 16 KiB record limit');
    }
    if ($size===100) {
        check(strlen($wpdb->record)>768 && strlen($wpdb->record)<=NewsletterSingleRecord::MAX_BYTES,
            '100 high selection positions and their results fit the new record limit');
    }
    $expected=[MAILING=>$size>1000 ? ['status'=>'invalid'] : ['started'=>$row['started'],'status'=>'group','finished'=>$row['finished'],
        'results'=>$row['results'],'revision'=>3,'name'=>'Newsletter','route'=>'wordpress']];
    check(NewsletterDeliveryHistory::recent($wpdb)===$expected, "Reports classify $size positions without revealing ordinals");
    check(NewsletterDeliveryHistory::forCampaigns($wpdb,[MAILING])===$expected, "Saved mailings classify $size positions consistently");
    if ($size===1000) {
        $row['results']=array_fill(0,995,'accepted')+array_fill(995,5,'waiting');
        $wpdb->record=$sign->invoke(null,$wpdb,$receipt,$row);
        $expected[MAILING]['results']=$row['results'];
        check(NewsletterDeliveryHistory::recent($wpdb)===$expected &&
            NewsletterDeliveryHistory::forCampaigns($wpdb,[MAILING])===$expected,
            'Both history views preserve the last five unattempted positions at 995 of 1,000');
    }
}
$wpdb->record=str_repeat('x',NewsletterSingleRecord::MAX_BYTES+1);
check(NewsletterDeliveryHistory::recent($wpdb)===[MAILING=>['status'=>'invalid']], 'Oversized rows remain invalid');
