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
function stage(Ledger $q, string $mask, string $action='drill'): array {
    $binding = ['approval'=>hash('sha256',uuid()), 'due'=>at(0), 'total'=>strlen($mask)];
    return $q->advance($action,at(-1),7,uuid(),$binding,$mask);
}
function act(Ledger $q, string $action, int $time, string $mask=''): ?array {
    return $q->advance($action,at($time),9,uuid(),$q->binding(),$mask);
}
function outcomes(array $row): array {
    return json_decode($row['payload'],true,5,JSON_THROW_ON_ERROR)['outcomes'];
}
function counts(Ledger $q, int $time): array {
    $s = $q->status(at($time));
    $counts = [$s['pending'],$s['retry'],$s['simulated'],$s['failed'],$s['exhausted'],$s['uncertain'],$s['excluded'],$s['cancelled']];
    if (array_sum($counts) !== $q->binding()['total']) { throw new RuntimeException('Unbalanced work counts'); }
    return $counts;
}

date_default_timezone_set('Europe/Amsterdam');
$id = uuid();
$q = new Ledger($id);
check($q->gate('tick',at(0)) === 'conflict', 'No automatic attempt before staging');
$first = stage($q,'11111');
check($q->status(at(0))['drill'] && $first['units']==='0', 'Explicit drill is recorded without an attempt');
check($q->gate('tick',at(-1))==='early' && $q->due(at(-1))===[], 'Tick respects the approved instant');
check($q->advance('tick',at(0),0,uuid(),$q->binding(),'11111') === null, 'Tick requires a positive operator');
check($q->due(at(0)) === [0,1,2,3,4], 'All new positions are due in original order');
check($q->gate('stage',at(0))==='conflict' && $q->gate('drill',at(0))==='conflict', 'Cannot change modes after staging');
$batch = act($q,'tick',0,'11111');
check($batch['units']==='5' && Ledger::allowance([$batch],at(59))===15, 'Every outcome consumes one unit');
check(outcomes($batch)===[[0,1,'retry'],[1,1,'failed'],[2,1,'uncertain'],[3,1,'retry'],[4,1,'simulated']],
    'Event records ordered positions, attempt numbers and classified outcomes');
check(counts($q,0)===[0,2,1,1,0,1,0,0] && $q->pending()===[0,3], 'Only safely retryable jobs remain outstanding');
$s = $q->status(at(299));
check($s['state']==='ready' && $s['attempts']===5 && $s['waiting'] && $s['next_retry']==='2027-03-28 01:04:00',
    'First retry waits five UTC minutes across local daylight saving change');
foreach (['run','tick'] as $op) {
    check($q->gate($op,at(299))==='waiting' && !act($q,$op,299,'1'), "$op cannot consume an early retry");
}
check($q->due(at(299))===[] && $q->due(at(300))===[0,3], 'Due retry ties break by frozen position');
check(!$q->status(at(300))['waiting'] && !$q->status(at(600))['late'] && $q->status(at(601))['late'],
    'Five-minute delay warning starts from the next retry opportunity');
$second = act($q,'run',360,'11');
check(outcomes($second)===[[0,2,'simulated'],[3,2,'retry']], 'Manual operation continues the same attempts');
check($q->status(at(360))['next_retry']===at(2160) && $q->due(at(2159))===[], 'Thirty minutes measured from the actual second failure');
check($q->pending()===[3] && $q->due(at(2160))===[3], 'Only the delayed job can reach attempt three');
check(!act($q,'tick',2160,'11'), 'Reject attempts on more than the due set');
$third = act($q,'tick',2160,'1');
check(outcomes($third)===[[3,3,'exhausted']], 'Third safe failure terminates automatic attempts');
$s = $q->status(at(2160));
check($s['state']==='complete' && !$s['waiting'] && $s['next_retry']===null && $s['attempts']===8
    && counts($q,2160)===[0,0,2,1,1,1,0,0], 'Eight attempts reconcile to five terminal jobs');
foreach (['tick','run','resume','stage','drill'] as $op) {
    check($q->gate($op,at(90000))==='conflict', "Completed drill cannot restart through $op");
}

$restored = new Ledger($id);
foreach ([$first,$batch,$second,$third] as $n=>$row) {
    $restored = $restored->restore($row);
    check($restored && !$restored->restore($row), 'Replay once only for generation '.($n+1));
    if ($n === 1) {
        check($restored->due(at(299))===[] && $restored->due(at(300))===[0,3],
            'Restart reconstructs deferral without restoring uncertainty to pending');
    }
}
check($restored->status(at(2160))===$s, 'Cold replay reproduces all outcomes and attempts');
$open = (new Ledger($id))->restore($first);
foreach ([[0,1,'simulated'],[0,2,'retry'],[1,1,'retry']] as $changed) {
    $tampered = $batch;
    unset($tampered['digest']);
    $payload = json_decode($tampered['payload'],true,5,JSON_THROW_ON_ERROR);
    $payload['outcomes'][0] = $changed;
    $tampered['payload'] = json_encode($payload,JSON_THROW_ON_ERROR);
    $tampered['digest'] = hash('sha256',json_encode($tampered,JSON_THROW_ON_ERROR));
    check(!$open->restore($tampered), 'Reject recomputed event with altered evidence '.json_encode($changed));
}

$paused = $open->restore($batch);
check(act($paused,'pause',60) && $paused->due(at(300))===[], 'Pause suspends retries even at their due time');
check(!act($paused,'resume',61,'1'), 'Resume must check even the deferred positions');
check(act($paused,'resume',62,'10') && $paused->pending()===[0] && $paused->due(at(299))===[],
    'Resume excludes withdrawn retry without changing the remaining retry clock');
check(act($paused,'tick',300,'0')['units']==='0' && counts($paused,300)===[0,0,1,1,0,1,2,0]
    && $paused->status(at(300))['attempts']===5, 'Withdrawal immediately before retry consumes no additional attempt');
$stopped = $open->restore($batch);
check(act($stopped,'stop',1) && counts($stopped,1)===[0,0,1,1,0,1,0,2]
    && $stopped->status(at(1))['next_retry']===null, 'Stop cancels deferred work and preserves uncertainty');
$stale = $open->restore($batch);
check($stale->gate('tick',at(86401))==='stale' && $stale->due(at(86401))===[], 'Due retries cannot bypass a stale hold');
check(act($stale,'pause',86402) && act($stale,'resume',86403,'11')
    && outcomes(act($stale,'tick',86404,'11'))===[[0,2,'simulated'],[3,2,'retry']], 'Reviewed restart preserves prior attempts');

$q = new Ledger(uuid());
stage($q,'111111');
act($q,'run',0,'1');
check($q->due(at(1))===[1,2,3,4,5] && !$q->status(at(1))['waiting'], 'Waiting retry leaves other work runnable');
act($q,'tick',90,'111');
check($q->pending()===[0,3,4,5] && $q->due(at(300))===[0,4,5], 'Due retry precedes new jobs while future retry stays deferred');
check(outcomes(act($q,'run',300,'11'))===[[0,2,'simulated'],[4,1,'simulated']], 'Partial batch follows the exact due prefix');
check($q->due(at(390))===[3,5], 'Unselected pending job retains its position');
check(outcomes(act($q,'tick',390,'01'))===[[5,1,'retry']], 'Excluding a retry never renumbers a later job');

$q = new Ledger(uuid());
stage($q,'001');
check(act($q,'run',0,'1') && counts($q,0)===[0,0,0,0,0,1,2,0] && $q->due(at(3600))===[],
    'Uncertainty-only result has no automatic retry');
$q = new Ledger(uuid());
$ordinary = stage($q,'11111','stage');
$normal = act($q,'tick',0,'11011');
check(!$q->status(at(0))['drill'] && counts($q,0)===[0,0,4,0,0,0,1,0], 'Ordinary queued work stays in success-only mode');
check(json_decode($ordinary['payload'],true)['format']==='local-rehearsal-v1'
    && !isset(json_decode($normal['payload'],true)['outcomes']), 'Ordinary queue preserves v1 serialization');
check(Ledger::allowance([$normal,$batch],at(0))===11 && Ledger::allowance([$normal,$batch],at(60))===20,
    'Drills and ordinary batches share rolling capacity');
$q = new Ledger(uuid());
stage($q,str_repeat('1',100));
check(!act($q,'tick',0,str_repeat('1',21)), 'Tick enforces the per-batch limit');
for ($i=0; $i<5; ++$i) {
    $row = act($q,'tick',$i*60,str_repeat('1',20));
    check($row && strlen($row['payload'])<=1024 && count(outcomes($row))===20, 'Bounded outcome record '.($i+1));
}
check(counts($q,240)===[0,40,20,20,0,20,0,0], 'One hundred drill positions reconcile after their first attempts');
