<?php
declare(strict_types=1);
namespace YTNews;
if(PHP_SAPI!=='cli'||defined('ABSPATH')){exit(126);}
define('ABSPATH',__DIR__);
require dirname(__DIR__,2).'/yt-news/includes/class-campaign-time.php';

function check(bool $ok,string $label): void {
    if(!$ok){fwrite(STDERR,"FAIL $label\n");exit(1);}echo "PASS $label\n";
}
function slot(string $local,string $zone,string $offset,string $utc): array {
    return compact('local','zone','offset','utc');
}

date_default_timezone_set('Pacific/Auckland');
$now='2026-12-18 12:00:00';
$minute='2027-01-01T00:15';
$utc=slot($minute,'UTC','+00:00','2027-01-01 00:15:00');
check(CampaignTime::options($minute,'UTC')===[$utc],'Exact UTC shape independent of process timezone');
check(CampaignTime::resolve($minute,'UTC','',$now)===$utc,'Unambiguous minute needs no explicit offset');
check(CampaignTime::resolve($minute,'UTC','+00:00','2027-01-01 00:14:59')===$utc,'One second in the future with matching offset');
check(CampaignTime::resolve($minute,'UTC','','2027-01-01 00:15:00')===null,'Exact current instant rejected');
check(CampaignTime::resolve($minute,'UTC','','2027-01-01 00:15:01')===null,'Elapsed minute rejected');
check(CampaignTime::resolve($minute,'+05:45','','2026-12-31 18:31:00')===null,'Future comparison uses UTC after crossing the date boundary');
check(CampaignTime::resolve($minute,'Asia/Kathmandu','+05:45',$now)===slot($minute,'Asia/Kathmandu','+05:45','2026-12-31 18:30:00'),'Named quarter-hour zone crosses year boundary');
check(CampaignTime::resolve('2028-02-29T23:45','-03:30','',$now)===slot('2028-02-29T23:45','-03:30','-03:30','2028-03-01 03:15:00'),'Leap day and negative half-hour zone');

// All current wp_timezone_choice() offsets, as returned by wp_timezone_string().
$manual=array_merge(range(-720,780,30),[345,525,765,825,840]);
foreach($manual as $minutes){
    $zone=sprintf('%s%02d:%02d',$minutes<0?'-':'+',intdiv(abs($minutes),60),abs($minutes)%60);
    $expected=gmdate('Y-m-d H:i:s',gmmktime(0,15,0,1,1,2027)-$minutes*60);
    check(CampaignTime::options($minute,$zone)===[slot($minute,$zone,$zone,$expected)],"WordPress manual zone $zone");
}

$zone='Europe/Paris';
$local='2027-10-31T02:30';
$first=slot($local,$zone,'+02:00','2027-10-31 00:30:00');
$second=slot($local,$zone,'+01:00','2027-10-31 01:30:00');
check(CampaignTime::options($local,$zone)===[$first,$second],'Autumn overlap listed in UTC order');
check(CampaignTime::resolve($local,$zone,'',$now)===null,'Overlap requires explicit selection');
check(CampaignTime::resolve($local,$zone,'+02:00',$now)===$first,'Earlier occurrence selected');
check(CampaignTime::resolve($local,$zone,'+01:00',$now)===$second,'Later occurrence selected');
check(CampaignTime::resolve($local,$zone,'+03:00',$now)===null,'Unavailable offset rejected');
$between='2027-10-31 00:45:03';
check(CampaignTime::resolve($local,$zone,'',$between)===null,'One elapsed occurrence does not remove ambiguity');
check(CampaignTime::resolve($local,$zone,'+02:00',$between)===null,'Elapsed first occurrence rejected');
check(CampaignTime::resolve($local,$zone,'+01:00',$between)===$second,'Later occurrence remains available');
check(CampaignTime::options('2027-03-28T02:00',$zone)===[]&&CampaignTime::options('2027-03-28T02:59',$zone)===[],'Spring gap includes both boundary minutes');
check(CampaignTime::resolve('2027-03-28T02:30',$zone,'+02:00',$now)===null,'Explicit offset cannot override a gap');
check(CampaignTime::options('2027-03-28T01:59',$zone)===[slot('2027-03-28T01:59',$zone,'+01:00','2027-03-28 00:59:00')],'Minute before spring transition');
check(CampaignTime::options('2027-03-28T03:00',$zone)===[slot('2027-03-28T03:00',$zone,'+02:00','2027-03-28 01:00:00')],'Minute after spring transition');
$zone='Australia/Lord_Howe';$local='2027-04-04T01:45';
check(CampaignTime::options($local,$zone)===[
    slot($local,$zone,'+11:00','2027-04-03 14:45:00'),slot($local,$zone,'+10:30','2027-04-03 15:15:00')
],'Half-hour overlap');
check(CampaignTime::options('2027-10-03T02:15',$zone)===[],'Half-hour gap');
check(CampaignTime::options('2011-12-30T12:00','Pacific/Apia')===[],'Entire omitted civil day');
check(CampaignTime::options('1899-01-01T00:00','Europe/Paris')===[],'Sub-minute historical offset cannot be rounded');

foreach(['','2027-02-29T00:00','2027-04-31T23:59','2027-00-01T01:00','2027-01-01T24:00','2027-01-01T02:60',
    '2027-1-01T01:00','2027-01-01 01:00','2027-01-01T01:00:00','2027-01-01T01:00Z',"2027-01-01T01:0\0",'0000-01-01T01:00'] as $value){
    check(CampaignTime::options($value,'UTC')===[],'Invalid local value '.json_encode($value));
}
foreach(['','Mars/Olympus','Europe/paris','UTC+2','EST','localtime','Factory','+5:30','-00:00','-12:30','+14:30','+13:30','+00:60','+05:15','+02:00 ','+15:00'] as $value){
    check(CampaignTime::options($minute,$value)===[],'Invalid WordPress zone '.json_encode($value));
}
foreach(['+01:00','+0:00','-00:00','+00:00 ','Z','UTC'] as $value){
    check(CampaignTime::resolve($minute,'UTC',$value,$now)===null,'Wrong or noncanonical offset '.json_encode($value));
}
foreach(['','2026-02-29 01:01:01','2026-12-18 12:00:60','2026-12-18 24:00:00','2026-12-18T12:00:00','2026-12-18 12:00',"2026-12-18 12:00:0\0",'0000-00-00 00:00:00'] as $value){
    check(CampaignTime::resolve($minute,'UTC','',$value)===null,'Invalid UTC clock '.json_encode($value));
}
check(CampaignTime::options('9999-12-31T23:59','-12:00')===[],'Overflow of four-digit UTC storage year');
check(CampaignTime::options('1000-01-01T00:00','+14:00')===[],'Underflow of MySQL UTC storage year');
$future=['local'=>'2030-10-27T02:30','zone'=>'Europe/Amsterdam','offset'=>'+01:00','utc'=>'2030-10-27 01:30:00'];
check(CampaignTime::recorded($future,$now,'+01:00')===['when'=>'later']+$future,'Archived autumn time validates against the recorded offset');
check(CampaignTime::recorded($future,$now,'+02:00')===null,'Changed recorded offset refused');
$old=array_replace($future,['zone'=>'Former/Region']);
check(CampaignTime::recorded($old,$now,'+01:00')===['when'=>'later']+$old,'An obsolete region label cannot move or hide an old approval');
check(CampaignTime::recorded(['utc'=>'2030-10-27 00:30:00']+$future,$now,'+01:00')===null,'Contradictory scheduled UTC time refused');
check(CampaignTime::recorded(['utc'=>'2030-10-27 01:30:01']+$future,$now,'+01:00')===null,'Sub-minute schedule refused');
check(CampaignTime::recorded($future,$future['utc'],'+01:00')===null,'Approval time must precede a future selection');
check(CampaignTime::recorded(['zone'=>'UTC']+$future,$now,'+01:00')===null,'UTC requires zero offset');
$at=['local'=>'','zone'=>'Pacific/Auckland','offset'=>'','utc'=>''];
check(CampaignTime::recorded($at,'2026-12-31 23:59:59','+13:00')['local']==='2027-01-01T12:59','Original offset preserves a calendar boundary for immediate approval');
check(CampaignTime::recorded($at,$now,'+14:01')===null,'Impossible archival offset refused');
check(CampaignTime::recorded(['utc'=>$now]+$at,$now,'+13:00')===null,'An immediate intent cannot include an independent UTC value');
