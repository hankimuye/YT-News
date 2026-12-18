<?php
declare(strict_types=1);
namespace YTNews;
if(PHP_SAPI!=='cli'||defined('ABSPATH')){exit(126);}
define('ABSPATH',__DIR__);
require dirname(__DIR__,2).'/yt-news/includes/class-legacy-evidence.php';
require dirname(__DIR__,2).'/yt-news/includes/class-local-consent.php';

function check(bool $v,string $label): void {
    if(!$v){fwrite(STDERR,"FAIL $label\n");exit(1);}echo "PASS $label\n";
}
$proof=\Closure::bind(static function(array $rows,?array $legacy=null,int $version=1,string $now='2025-01-10 00:00:00'): ?array {
    $reader=static fn(int $ref)=>$legacy;
    return LocalConsent::campaignProof('00000000-0000-4000-8000-000000000001',7,$version,$rows,$reader,$now);
},null,LocalConsent::class);
$event=static fn(int $id,string $kind,string $state='recorded',array $extra=[])=>$extra+[
    'id'=>(string)$id,'list_id'=>'7','version'=>'1','kind'=>$kind,'state'=>$state,'source'=>'fixture',
    'generation'=>'0','ref_id'=>'0','actor_id'=>'8','digest'=>'','created_at'=>'2025-01-01 00:00:00','expires_at'=>null,
];
$chain=static function(int $id=2,int $generation=0,int $version=1,bool $visitor=false)use($event): array {
    $scope=['generation'=>(string)$generation,'version'=>(string)$version];
    return [
        $event($id,'assert',$visitor?'visitor':'recorded',$scope),
        $event($id+2,'intent','consumed',$scope+['ref_id'=>(string)$id,'expires_at'=>'2025-01-03 00:00:00']),
        $event($id+3,'grant','recorded',$scope+['ref_id'=>(string)($id+2),'actor_id'=>$visitor?'0':'8']),
    ];
};
$ordinary=$chain();$visitor=$chain(2,0,1,true);
$result=$proof($ordinary);
check($result['eligible']===true&&$result['generation']===0&&strlen($result['proof'])===64,'Ordinary confirmation survives link expiry');
check($proof($ordinary,null,1,'2025-01-02 00:00:00')===$result,'Evidence hash independent of evaluation time');
check($proof($visitor)['eligible']===true&&$proof($visitor)['proof']!==$result['proof'],'Visitor confirmation binds visitor assertion and anonymous grant');
check($proof([])['eligible']===false,'Missing consent excluded');
check($proof($ordinary,null,2)['eligible']===false,'Old purpose cannot qualify');
check($proof(array_merge($ordinary,$chain(7,0,2)),null,2)['eligible']===true,'Fresh confirmation for new purpose');
$lastSecond=$ordinary;$lastSecond[2]['created_at']='2025-01-02 23:59:59';
check($proof($lastSecond)['eligible']===true,'Grant immediately before expiry accepted');

$pending=array_slice($ordinary,0,2);$pending[1]['state']='pending';$pending[1]['digest']=str_repeat('a',64);
check($proof($pending,null,1,'2025-01-02 00:00:00')['eligible']===false,'Live pending intent excluded');
check($proof($pending)['eligible']===false,'Expired pending intent excluded before cleanup');
$expired=$pending;$expired[1]['state']='expired';$expired[1]['digest']='';
check($proof($expired)['eligible']===false&&$proof($expired,null,1,'2025-01-02 00:00:00')===null,'Expired state requires the expiry boundary to have passed');
$revoked=$expired;$revoked[1]['state']='revoked';
check($proof($revoked)['eligible']===false&&$proof(array_merge($revoked,$chain(7)))['eligible']===true,'Revoked request excluded and later fresh proof accepted');
check($proof(array_merge($pending,$chain(7)))===null,'Overlapping pending intent blocks the proof');

$withdraw=$event(6,'withdraw','recorded',['version'=>'0','actor_id'=>'0']);
$global=$event(11,'withdraw_all','recorded',['list_id'=>'0','version'=>'0']);
$held=$event(12,'hold','complaint',['list_id'=>'0','version'=>'0','generation'=>'11']);
$gone=array_merge($ordinary,[$withdraw]);
check($proof($gone)['eligible']===false&&$proof($gone)['generation']===6,'Visitor list withdrawal invalidates earlier proof');
$again=array_merge($gone,$chain(7,6));
check($proof($again)['eligible']===true&&$proof($again)['generation']===6,'Fresh confirmation after list withdrawal');
$allGone=array_merge($again,[$global]);
check($proof($allGone)['eligible']===false&&$proof($allGone)['generation']===11,'Global withdrawal follows global history and invalidates scoped proof');
check($proof(array_merge($allGone,$chain(14,11)))['eligible']===true,'Fresh confirmation after global withdrawal');
check($proof(array_merge($allGone,[$held]))['eligible']===false,'Permanent global hold');
check($proof(array_merge($allGone,[$held],$chain(14,12)))===null,'Post-hold grant cannot restore eligibility');
check($proof(array_merge($gone,$chain(7)))===null,'Stale generation after withdrawal rejected');
check($proof(array_merge($ordinary,$chain(7)))===null,'Duplicate grant in same generation rejected');

$legacy=[$event(2,'legacy_grant','reviewed',['ref_id'=>'21'])];
$e=['id'=>'21','source'=>'controller_record','evidence_ref'=>'TEST-SAMPLE','reviewer_id'=>'8',
    'verified_at'=>'2024-12-31 00:00:00','reviewed_at'=>'2025-01-01 00:00:00'];
check($proof($legacy,$e)['eligible']===true,'Reviewed legacy evidence accepted');
$other=['source'=>'newsletter_export']+$e;
check($proof($legacy,$other)['eligible']===true&&$proof($legacy,$other)['proof']!==$proof($legacy,$e)['proof'],'Legacy provenance included in proof');
check($proof($legacy)===null,'Missing matching legacy evidence rejected');
check($proof([$legacy[0],$withdraw])['eligible']===false,'Withdrawal supersedes legacy proof');
check($proof([$withdraw,['id'=>'7','generation'=>'6']+$legacy[0]],$e)===null,'Legacy admission cannot lift withdrawal');
foreach(['id'=>'22','reviewer_id'=>'3','source'=>'other','evidence_ref'=>'bad','verified_at'=>'2025-01-01 00:00:01','reviewed_at'=>'2024-12-31 12:00:00'] as $k=>$v){
    check($proof($legacy,[$k=>$v]+$e)===null,"Invalid legacy $k rejected");
}

foreach([
    [0,'state','recorded '],[2,'state','recorded '],[2,'kind','grant '],[1,'source','fixture '],
    [0,'ref_id','1'],[1,'ref_id','3'],[2,'ref_id','3'],[2,'ref_id','4garbage'],
    [0,'id','0'],[1,'id','2'],[2,'id','18446744073709551615'],[2,'actor_id',false],
    [0,'actor_id','7'],[1,'actor_id','7'],[2,'actor_id','0'],[0,'state','visitor'],
    [0,'list_id','0'],[1,'version','2'],[2,'generation','1'],[1,'state','revoked'],[1,'state','expired'],
    [1,'digest',str_repeat('a',64)],[0,'expires_at','2025-01-03 00:00:00'],[1,'expires_at',null],
    [1,'expires_at','2025-02-29 00:00:00'],[1,'expires_at','2025-01-01 00:00:00'],
    [2,'created_at','2025-01-03 00:00:00'],[2,'created_at','2024-12-31 23:59:59'],[2,'created_at','2025-01-32 00:00:00'],
] as [$i,$k,$value]){
    $bad=$ordinary;$bad[$i][$k]=$value;
    check($proof($bad)===null,"Malformed ".$ordinary[$i]['kind']." $k rejected (".json_encode($value).")");
}
check($proof(array_slice($ordinary,1))===null,'Missing assertion rejected');
check($proof(array_slice($ordinary,0,2))===null,'Consumed intent without grant rejected');
check($proof([$ordinary[2]])===null,'Unlinked grant rejected');
$bad=$ordinary;unset($bad[1]['expires_at']);
check($proof($bad)===null,'Incomplete database projection rejected');
$long=[];
for($i=1;$i<=200;$i+=2){
    $long[]=['id'=>$i]+$revoked[0];$long[]=['id'=>$i+1,'ref_id'=>$i]+$revoked[1];
}
check($proof($long)['eligible']===false&&$proof(array_merge($long,[['id'=>201]+$withdraw]))===null,'History bound fails closed without truncation');
