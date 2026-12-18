<?php
declare(strict_types=1);
namespace YTNews;
if(PHP_SAPI!=='cli'||defined('ABSPATH')){exit(126);}
define('ABSPATH',__DIR__);
require dirname(__DIR__,2).'/yt-news/includes/class-subscribers.php';
require dirname(__DIR__,2).'/yt-news/includes/class-campaigns.php';
require dirname(__DIR__,2).'/yt-news/includes/class-campaign-audience-plan.php';
function check(bool $v,string $label): void {
    if(!$v){fwrite(STDERR,"FAIL $label\n");exit(1);}echo "PASS $label\n";
}
$c='00000000-0000-4000-8000-000000000001';
$a='00000000-0000-4000-8000-000000000002';
$b='00000000-0000-4000-8000-000000000003';
$h=hash('sha256','fixture');$t=hash('sha256','template');
$ls=[['id'=>1,'version'=>1,'title'=>'First','purpose'=>$h],['id'=>2,'version'=>3,'title'=>'Second','purpose'=>$h]];
$row=static fn($id,$l,$eligible,$hash)=>['id'=>$id,'list'=>$l,'eligible'=>$eligible,'address'=>$hash,'folded'=>$hash,'generation'=>0,'proof'=>$h];
$build=static fn($rows,$lists=null)=>CampaignAudiencePlan::build($c,$t,$h,'wordpress',$lists??$ls,$rows,$h);
$rows=[$row($a,1,true,$h),$row($a,2,true,$h),$row($b,1,false,$t)];
$p=$build($rows);check(is_array($p),'Valid fixture plan');
check($p['counts']===['selected'=>3,'eligible_scopes'=>2,'unique'=>1,'duplicates'=>1,'excluded'=>1],'Deduplication and exclusion counts');
check($p['recipients'][0]['origins'][1]['version']===3,'Origin purpose version preserved');
check(!str_contains(CampaignAudiencePlan::encode($p),$b),'Excluded identity not in payload');
check($build(array_reverse($rows))===$p,'Canonical order independent of row order');
$raw=CampaignAudiencePlan::encode($p);$digest=hash('sha256',$raw);
check(CampaignAudiencePlan::open($raw,$digest)===$p,'Exact snapshot round trip');
check(CampaignAudiencePlan::open($raw.' ',$digest)===null,'Hash mismatch blocked');
$summary=CampaignAudiencePlan::summary($p,$digest);
check(!isset($summary['recipients'])&&!str_contains(CampaignAudiencePlan::encode($summary),$a),'Aggregate summary contains no recipient identity');
check($build([$row($a,1,true,$h),$row($b,2,true,$h)])===null,'Ambiguous same address across identities blocked');
check($build([$row($a,1,true,$h),$row($a,1,true,$h)])===null,'Duplicate scope blocked');
check($build([$row($a,1,true,$h),$row($a,2,true,$t)])===null,'Inconsistent canonical identity blocked');
check($build([$row($a,4,true,$h)])===null,'Unselected origin blocked');
$large=[];
for($i=1;$i<=1001;$i++){
    $id=sprintf('00000000-0000-4000-8000-%012x',$i);
    $large[]=$row($id,1,true,hash('sha256',$id));
}
check($build($large)===null,'1,001 distinct eligible recipients block the entire campaign');
array_pop($large);
$full=$build($large);
$bytes=CampaignAudiencePlan::encode($full);
check($full['counts']['unique']===1000&&strlen($bytes)>262144&&strlen($bytes)<=524288,
    'One thousand unique recipients fit a single snapshot');
check(CampaignAudiencePlan::open($bytes,hash('sha256',$bytes))===$full,'Full snapshot survives strict readback');
check($build(array_reverse($large))===$full,'Full snapshot is independent of selection order');
$last=$large[999]['id'];
$redacted=CampaignAudiencePlan::redact($full,$last);
check(!str_contains($redacted,$last)&&CampaignAudiencePlan::open($redacted,hash('sha256',$redacted),true)['counts']['unique']===999,
    'Erasing the final recipient preserves all other records');
check(CampaignAudiencePlan::open($redacted,hash('sha256',$redacted))===null,'Retired large audience cannot be rehearsed');
// Ten repeated memberships count once per eligible subscriber, even when
// the database reader also counted 40,000 excluded associations.
$lists=[];$overlap=[];
for($list=1;$list<=10;$list++){
    $lists[]=['id'=>$list,'version'=>1,'title'=>'List '.$list,'purpose'=>$h];
    foreach($large as $r){$r['list']=$list;$overlap[]=$r;}
}
$combined=CampaignAudiencePlan::build($c,$t,$h,'wordpress',$lists,$overlap,$h,40000);
check($combined['counts']===['selected'=>50000,'eligible_scopes'=>10000,'unique'=>1000,'duplicates'=>9000,'excluded'=>40000],
    'Ten overlapping lists and exclusions fit one campaign');
$encoded=CampaignAudiencePlan::encode($combined);
check(strlen($encoded)>524288&&strlen($encoded)<=2097152&&CampaignAudiencePlan::open($encoded,hash('sha256',$encoded))===$combined,
    'Ten thousand original permissions survive strict readback');
check(CampaignAudiencePlan::build($c,$t,$h,'wordpress',$lists,$overlap,$h,40001)===null,
    'Reject more associations than the site and selected lists can hold');
check(CampaignAudiencePlan::build($c,$t,$h,'wordpress',$ls,$rows,$h,-1)===null,
    'Refuse negative exclusion counts');
$bad=$combined;$bad['counts']['selected']++;$bad['counts']['excluded']++;
$invalid=CampaignAudiencePlan::encode($bad);
check(CampaignAudiencePlan::open($invalid,hash('sha256',$invalid))===null,'Reject oversized selected count even with valid arithmetic and digest');
$erased=CampaignAudiencePlan::redact($combined,$last);
check(!str_contains($erased,$last)&&CampaignAudiencePlan::open($erased,hash('sha256',$erased),true)['counts']===
    ['selected'=>49990,'eligible_scopes'=>9990,'unique'=>999,'duplicates'=>8991,'excluded'=>40000],
    'Erasure removes all ten origins and only one unique recipient');
$extra=$row('00000000-0000-4000-8000-000000000fff',1,true,hash('sha256','extra'));
$overlap[]=$extra;
check($build($overlap,$lists)===null,'The last extra eligible identity blocks an overlapping audience');
$overlap[array_key_last($overlap)]['eligible']=false;
check($build($overlap,$lists)['counts']['unique']===1000,'An additional excluded identity uses no recipient place');
unset($combined,$encoded,$bad,$invalid,$erased,$overlap);

check($build([$row($a,1,false,$h)])['counts']['unique']===0,'Zero eligible remains a candidate');
check(CampaignAudiencePlan::ids([2,1])===[1,2]&&CampaignAudiencePlan::ids([1,1])===null&&CampaignAudiencePlan::ids(['1'])===null,'Selection strictly normalized');
foreach(['wrong_count','wrong_purpose','duplicate_recipient','wrong_shape','unknown_version'] as $case){
    $bad=$p;
    switch($case){
      case 'wrong_count':$bad['counts']['duplicates']=9;break;
      case 'wrong_purpose':$bad['recipients'][0]['origins'][0]['version']=99;break;
      case 'duplicate_recipient':$bad['recipients'][]=$bad['recipients'][0];break;
      case 'wrong_shape':$bad['recipients']='not an array';break;
      case 'unknown_version':$bad['version']=99;break;
    }
    $r=CampaignAudiencePlan::encode($bad);check(CampaignAudiencePlan::open($r,hash('sha256',$r))===null,'Reject '.$case);
}
$two=$build([$row($a,1,true,$h),$row($a,2,true,$h),$row($b,1,true,$t)]);
$redacted=CampaignAudiencePlan::redact($two,$a);
check(is_string($redacted)&&!str_contains($redacted,$a)&&str_contains($redacted,$b),'Retire one subscriber and preserve the other');
$checksum=hash('sha256',$redacted);
check(CampaignAudiencePlan::open($redacted,$checksum)===null,'Retired snapshot cannot be reopened as an active rehearsal');
$private=CampaignAudiencePlan::open($redacted,$checksum,true);
check($private['source_fence']===str_repeat('0',64)&&$private['counts']===['selected'=>1,'eligible_scopes'=>1,'unique'=>1,'duplicates'=>0,'excluded'=>0],'Retirement clears the input fingerprint and adjusts counts');
check(CampaignAudiencePlan::redact($private,$a)===null,'An absent recipient cannot authorize a rewrite');
$empty=CampaignAudiencePlan::redact($private,$b);
check(CampaignAudiencePlan::open($empty,hash('sha256',$empty),true)['recipients']===[],'Later erasure can remove the last remaining recipient');
$legacy=$p;$legacy['version']=1;$bytes=CampaignAudiencePlan::encode($legacy);$hash=hash('sha256',$bytes);
check(CampaignAudiencePlan::open($bytes,$hash)===null&&CampaignAudiencePlan::open($bytes,$hash,true)===$legacy,'Provisional snapshot format readable for privacy operations only');
check(CampaignAudiencePlan::redact($legacy,$a)!==null,'Provisional records can be retired');
