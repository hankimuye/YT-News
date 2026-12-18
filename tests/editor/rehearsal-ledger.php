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
function at(int $seconds): string { return gmdate('Y-m-d H:i:s', 1797595200+$seconds); }
function decision(int $count): array { return ['approval'=>hash('sha256', uuid()),'due'=>at(0),'total'=>$count]; }
function act(Ledger $queue, string $action, int $time, string $mask='', ?array $binding=null): ?array {
    return $queue->advance($action, at($time), 42, uuid(), $binding ?? $queue->binding(), $mask);
}

date_default_timezone_set('Pacific/Auckland');
$id = uuid();
$q = new Ledger($id);
foreach (['pause','resume','stop','run','send'] as $action) {
    check($q->gate($action, at(0)) === 'conflict', "No $action before staging");
}
foreach ([0,101,-1] as $total) {
    check(act($q,'stage',0,'1',decision($total)) === null, "Reject invalid job count $total");
}
$d = decision(4);
foreach (['','111','11111','100x'] as $mask) {
    check(act($q,'stage',0,$mask,$d) === null, "Reject malformed mask [$mask]");
}
check($q->advance('stage','2026-02-29 01:30:00',1,uuid(),$d,'1111') === null,'Reject invalid calendar day');
check($q->advance('stage',at(0),0,uuid(),$d,'1111') === null,'Reject anonymous event');
check($q->advance('stage',at(0),1,'bad',$d,'1111') === null,'Reject missing request identity');
$first = act($q,'stage',-300,'1011',$d);
check($first && $q->pending() === [0,2,3], 'Stage ordinal exclusions without renumbering jobs');
check($q->gate('run',at(-1)) === 'early' && $q->gate('run',at(0)) === 'ok','Exact not-before instant in UTC');
check(!$q->status(at(300))['late'] && $q->status(at(301))['late'], 'Five-minute warning boundary');
check(!$q->status(at(86400))['stale'] && $q->gate('run',at(86401)) === 'stale', '24-hour hold boundary');
check(act($q,'stage',0,'1111',$d) === null, 'Stage is single-use');
check(act($q,'run',0,'1',decision(4)) === null,'Different approval cannot drive existing queue');
check(act($q,'run',0,'1111') === null && act($q,'run',0) === null,'Reject overflow and empty batches');
$batch = act($q,'run',600,'1');
check($batch && $batch['units'] === '1' && $q->pending() === [2,3], 'Only the pending prefix advances');
check($q->gate('run',at(599)) === 'blocked', 'Regressing clock cannot admit work');
check($q->gate('run',at(86401)) === 'ok' && $q->gate('run',at(87001)) === 'stale', 'Partial work has its own stale boundary');
$pause = act($q,'pause',87002);
check($pause && $q->gate('run',at(87002)) === 'conflict', 'Pause gates pending work');
check(act($q,'resume',87003,'1') === null, 'Resume requires complete revalidation of remaining work');
$resume = act($q,'resume',87003,'01');
check($resume && $q->pending() === [3] && $q->gate('run',at(87004)) === 'ok', 'Explicit review renews only surviving pending work');
$stop = act($q,'stop',87004);
$s = $q->status(at(87005));
check($s['state']==='stopped' && [$s['simulated'],$s['cancelled'],$s['excluded'],$s['pending']] === [1,1,2,0],
    'Stop cancels the remainder and preserves the past');
foreach (['stage','run','pause','resume','stop'] as $action) {
    check($q->gate($action,at(87005)) === 'conflict', "Stopped queue refuses $action");
}
$q = new Ledger($id);
foreach ([$first,$batch,$pause,$resume,$stop] as $i=>$row) {
    check($q->restore($row) !== null, 'Replay valid event ' . ($i+1));
    $q = $q->restore($row);
    check($q->restore($row) === null, 'Cannot apply event twice ' . ($i+1));
}
check($q->status(at(87005)) === $s, 'Restart reconstructs identical state');
$q = new Ledger($id);
check($q->restore($batch) === null && $q->restore($first)->restore($pause) === null, 'Reject missing initial and intermediate events');
foreach (array_keys($first) as $key) {
    $changed = $first;
    $changed[$key] .= '0';
    check(!$q->restore($changed), "Corruption rejected in $key");
}
check(!$q->restore(['payload'=>null]), 'Reject oversize data returned as null');
check(act($q,'stage',90000,'1',decision(1)) && $q->gate('run',at(90000))==='stale', 'Staging an overdue approval never resets its clock');
$q = new Ledger(uuid());
check(act($q,'stage',-120,'1',decision(1)) && act($q,'pause',-110) && act($q,'resume',-100,'1')
    && $q->gate('run',at(-1))==='early', 'Explicit review cannot bring the intended UTC time forward');
check(act($q,'run',0,'0')['units'] === '0' && $q->status(at(0))['state'] === 'complete','An exclusion consumes no simulated handoff');
$q = new Ledger(uuid());
check(act($q,'stage',0,'00',decision(2)) && $q->status(at(0))['state'] === 'complete','No work survives stage');

$rows = [];
for ($campaign=0; $campaign<10; ++$campaign) {
    $q = new Ledger(uuid());
    $t = $campaign*300;
    act($q,'stage',$t,str_repeat('1',100),decision(100));
    check(!act($q,'run',$t,str_repeat('1',21)), 'Batch cannot exceed 20 on campaign ' . ($campaign+1));
    for ($i=0; $i<5; ++$i) {
        $time = $t+$i*60;
        if (Ledger::allowance($rows,at($time))!==20) { throw new RuntimeException('unexpected capacity'); }
        $rows[] = act($q,'run',$time,str_repeat('1',20));
        if (Ledger::allowance($rows,at($time+59))!==0) { throw new RuntimeException('minute exceeded'); }
    }
    check($q->status(at($t+240))['simulated']===100, 'Five batches account for campaign ' . ($campaign+1));
}
check(Ledger::allowance($rows,at(3599),$refresh)===0 && $refresh===at(3600), 'Rolling hour saturated even after the minute window opens');
check(Ledger::allowance($rows,at(3600))===20, 'At 3600 seconds only the first reservation expires');
check(Ledger::allowance([$batch],at(659))===19 && Ledger::allowance([$batch],at(660))===20, 'Partial site capacity at 59 and 60 seconds');
check(Ledger::allowance([$batch],at(599))===null,'Future reservation blocks execution');
check(Ledger::allowance([array_replace($batch,['units'=>'0'])],at(600))===null, 'Altered reservation cannot create capacity');
check(Ledger::allowance(array_fill(0,1001,$batch),at(600))===0,'Incomplete budget read never grants capacity');

check(Ledger::allowance([$rows[0]],at(59),$refresh)===0 && $refresh===at(60),'Show the earliest refresh time for a minute hold');
check(Ledger::allowance($rows,at(2940),$refresh)===0 && $refresh===at(3600),'When both limits apply wait for the later release');
check(Ledger::allowance([],at(3600),$refresh)===20 && $refresh===null,'Available work has no wait time');

// Mixed rolling windows. 49 full campaign batches and four minutes of local captures.
$stamp = static fn(int $time): int => strtotime(at($time) . ' UTC');
$tests = [];
foreach ([3000,3060,3120,3180] as $second) {
    array_push($tests, ...array_fill(0, 5, $stamp($second)));
}
$mixed = array_slice($rows, 1);
check(Ledger::allowance($mixed, at(3599), $refresh, array_slice($tests, 1)) === 1,
    '980 campaign and 19 test reservations leave one hourly position');
check(Ledger::allowance($mixed, at(3599), $refresh, $tests) === 0 && $refresh === at(3660),
    '980 campaign and 20 test reservations fill the rolling hour');
check(Ledger::allowance($mixed, at(3660), $refresh, $tests) === 20 && $refresh === null,
    'Expired campaign reservations release capacity to both workflows');
check(Ledger::allowance([$batch], at(659), $refresh, [$stamp(599),$stamp(600)]) === 18,
    'Only current captures count against the minute alongside a campaign');
check(Ledger::allowance([], at(1), $refresh, [$stamp(2)]) === null,
    'A capture stamped in the future blocks the shared budget');
check(Ledger::allowance([], at(1), $refresh, ['invalid']) === null,
    'A malformed capture timestamp cannot restore shared capacity');
