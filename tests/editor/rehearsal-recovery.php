<?php
declare(strict_types=1);
use YTNews\RehearsalLedger as Ledger;
if (PHP_SAPI !== 'cli' || defined('ABSPATH')) { exit(126); }
define('ABSPATH', __DIR__);
foreach (['campaigns','campaign-audience-plan','rehearsal-ledger'] as $name) {
    require dirname(__DIR__, 2) . '/yt-news/includes/class-' . $name . '.php';
}

function check(bool $ok, string $label): void {
    if (!$ok) { fwrite(STDERR, "FAIL $label\n"); exit(1); }
    echo "PASS $label\n";
}
function uuid(): string {
    static $i = 0;
    return sprintf('00000000-0000-4000-8000-%012x', ++$i);
}
function at(int $seconds): string {
    return gmdate('Y-m-d H:i:s', strtotime('2027-03-28 00:59:00 UTC') + $seconds);
}
function stage(Ledger $q, string $mask, string $action='stage'): array {
    $binding = ['approval'=>hash('sha256',uuid()), 'due'=>at(0), 'total'=>strlen($mask)];
    return $q->advance($action,at(-1),7,uuid(),$binding,$mask);
}
function act(Ledger $q, string $action, int $time, string $mask=''): ?array {
    return $q->advance($action,at($time),9,uuid(),$q->binding(),$mask);
}
function payload(array $row): array {
    return json_decode($row['payload'],true,5,JSON_THROW_ON_ERROR);
}
function altered(array $row, array $fields): array {
    unset($row['digest']);
    $row = array_replace($row,$fields);
    return $row + ['digest'=>hash('sha256',json_encode($row,JSON_THROW_ON_ERROR))];
}
function counts(Ledger $q, int $time): array {
    $s = $q->status(at($time));
    $buckets = ['pending','retry','claimed','in_progress','simulated','uncertain','excluded','cancelled','failed','exhausted'];
    if (array_sum(array_intersect_key($s,array_flip($buckets))) !== $q->binding()['total']) {
        throw new RuntimeException('Unbalanced work counts');
    }
    return $s;
}

date_default_timezone_set('Europe/Amsterdam');
$id = uuid();
$ready = new Ledger($id);
$stage = stage($ready,'01111');
$prior = act($ready,'run',0,'1');
$drill = new Ledger(uuid());
stage($drill,'11111','drill');
check(payload($prior)['format']==='local-rehearsal-v1' && !isset(payload($prior)['recovery']),
    'Ordinary history retains its original format');
check($ready->gate('recover',at(60))==='conflict' && counts($ready,60)['position']===null,
    'Recovery needs an existing interruption');

foreach (['claim','interrupt'] as $op) {
    $claim = $op === 'claim';
    $amount = $claim ? 0 : 1;
    $q = new Ledger(uuid());
    check(!act($q,$op,0,'1'), "$op requires staging");
    stage($q,'1');
    check($q->gate($op,at(-1))==='early' && $q->gate($op,at(0))==='ok', "$op respects the exact approved UTC time");
    check($q->gate($op,at(86400))==='ok' && $q->gate($op,at(86401))==='stale', "$op respects the stale hold");
    check(!act($drill,$op,0,'1'), "$op cannot change a failure drill");
    check(!act($ready,$op,0) && !act($ready,$op,0,'11') && !act($ready,$op,0,'x'),
        "$op requires exactly one checked position");
    $excluded = act($q,$op,0,'0');
    $s = counts($q,0);
    check($excluded['units']==='0' && $s['state']==='complete' && $s['attempts']===0 && $s['excluded']===1
        && $s['recovery_at']===null && !$s['recoverable'], "$op exclusion of the only eligible job closes without a hold");
    if (!$claim) {
        check(Ledger::allowance([$excluded],at(0))===20, 'Excluded interruption consumes no capacity');
    }
    $q = clone $ready;
    $excluded = act($q,$op,0,'0');
    check($q->due(at(0))===[3,4] && counts($q,0)['excluded']===2 && $ready->restore($excluded)!==null,
        "$op exclusion advances only the first due position");
    $q = clone $ready;
    $event = act($q,$op,0,'1');
    $s = counts($q,119);
    $expected = ['kind'=>$op,'position'=>3,'request_id'=>$event['request_id'],'recovery_at'=>at(120)];
    check(payload($event)['format']==='local-rehearsal-recovery-v1' && payload($event)['recovery']===$expected
        && payload($event)['previous']===$prior['digest'], "$op binds the original request, frozen position and preceding event");
    check($s['state']==='held' && $s['position']===3 && $s['recovery_kind']===$op
        && $s['pending']===2 && $s['claimed']===1-$amount && $s['in_progress']===$amount
        && $s['attempts']===1+$amount && $event['units']===(string)$amount, "$op separates held work from pending and attempted counts");
    check($s['recovery_at']==='2027-03-28 01:01:00' && !$s['recoverable'] && $q->gate('recover',at(119))==='early'
        && !act($q,'recover',119), "$op enforces the full two minutes across the local DST boundary");
    check($q->gate('recover',at(-1))==='blocked' && !act($q,'recover',120,'1')
        && counts($q,120)['recoverable'], "$op recovery requires a current clock and empty mask");
    foreach (['tick','run','pause','resume','stage','drill','claim','interrupt'] as $forbidden) {
        check($q->gate($forbidden,at(90000))==='conflict', "Expired $op still blocks $forbidden");
    }
    check($q->due(at(90000))===[] && $q->pending()===[3,4] && counts($q,90000)['state']==='held',
        "$op lease expiry cannot trigger takeover");
    $replayed = (new Ledger($id))->restore($stage)->restore($prior)->restore($event);
    check($replayed && !$replayed->restore($event) && counts($replayed,119)===$s,
        "$op restart rebuilds the same hold only once");

    $stopping = clone $q;
    $stop = act($stopping,'stop',30);
    $s = counts($stopping,119);
    check($s['state']==='stopping' && $s['cancelled']===2 && $s['pending']===0
        && $s['position']===3 && payload($stop)['recovery']===$expected && $stop['units']==='0',
        "Stopping $op preserves the original marker and cancels only outstanding positions");
    check(!act($stopping,'recover',119) && !act($stopping,'stop',120) && !act($stopping,'resume',120,'11'),
        "Stopping $op never shortens the lease or permits resumption");
    $closed = act($stopping,'recover',120);
    $s = counts($stopping,120);
    check($s['state']==='stopped' && $s['uncertain']===$amount && $s['cancelled']===3-$amount
        && $s['attempts']===1+$amount && !$s['recoverable'] && $s['position']===null
        && $s['recovery_kind']===null && $s['recovery_at']===null, "Stopping $op ends with the correct terminal disposition");
    check(!$stopping->due(at(90000)) && !act($stopping,'resume',121) && !act($stopping,'recover',121)
        && counts($replayed->restore($stop)->restore($closed),120)===$s, "Stopped $op stays final after restart");

    $recovery = act($q,'recover',120);
    $s = counts($q,120);
    check($s['state']==='paused' && $s['pending']===3-$amount && $s['uncertain']===$amount
        && $s['attempts']===1+$amount && $s['claimed']===0 && $s['in_progress']===0
        && !$s['recoverable'] && $recovery['units']==='0' && payload($recovery)['recovery']===$expected,
        "$op recovery classifies the held position without a second attempt");
    check($q->due(at(3600))===[] && !act($q,'tick',121,'1') && !act($q,'recover',121)
        && !act($q,'resume',121,'1'), "Recovering $op requires explicit full review before continuation");
    check(!act($q,$op,121,'1') && act($q,'resume',121,$claim?'111':'11')
        && $q->due(at(121))===($claim?[2,3,4]:[3,4]), "Reviewed $op resumption admits only demonstrably unstarted work");
    $finish = act($q,'tick',122,$claim?'111':'11');
    $s = counts($q,122);
    check($s['state']==='complete' && $s['attempts']===4 && $s['uncertain']===$amount
        && $s['simulated']===4-$amount && $finish['units']===(string)(3-$amount),
        "The campaign finishes with no duplicates after $op");
    $last = new Ledger(uuid());
    stage($last,'1');
    act($last,$op,0,'1');
    act($last,'recover',120);
    check(counts($last,120)['state']===($claim?'paused':'complete'), "Recovery of the only $op position selects the correct final state");
    if ($claim) {
        check(act($last,'resume',121,'0') && counts($last,121)['excluded']===1 && counts($last,121)['attempts']===0,
            'Renewed eligibility can exclude a recovered claim before its first attempt');
    }

    foreach (['kind'=>'other','position'=>6,'recovery_at'=>at(119),'request_id'=>uuid()] as $key=>$value) {
        $data = payload($event);
        $data['recovery'][$key] = $value;
        $bad = altered($event,['payload'=>json_encode($data,JSON_THROW_ON_ERROR)]);
        check(!$ready->restore($bad) && ($claim || Ledger::allowance([$bad],at(1))===null),
            "Reject changed $op $key even with a recomputed digest");
    }
    $badTime = altered($recovery,['occurred_at'=>at(119)]);
    check(!$replayed->restore($badTime) && !$ready->restore($recovery), "Early or uncorrelated $op recovery cannot replay");
}
check(Ledger::allowance([$prior,$event],at(59))===18 && Ledger::allowance([$event],at(60))===20,
    'An uncertain handoff counts for exactly the rolling minute');
$captures = array_fill(0,18,strtotime(at(0).' UTC'));
check(Ledger::allowance([$prior,$event],at(59),$refresh,$captures)===0 && $refresh===at(60),
    'The interrupted reservation competes with existing campaign and test reservations');
foreach (['0','2','-1','01'] as $units) {
    $bad = altered($event,['units'=>$units]);
    check(!$ready->restore($bad) && Ledger::allowance([$bad],at(60))===null,
        "Reject altered interruption units [$units] after rehashing");
}
foreach (['actor_id'=>'0','generation'=>'1','campaign_id'=>'','request_id'=>uuid()] as $key=>$value) {
    $bad = altered($event,[$key=>$value]);
    check(!$ready->restore($bad) && Ledger::allowance([$bad],at(60))===null,
        "Reject malformed interruption identity in $key");
}
check(Ledger::allowance([$event],at(-1))===null && Ledger::allowance([altered($event,['payload'=>null])],at(0))===null,
    'Future or unreadable interruption records block the rate calculation');
