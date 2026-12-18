<?php
declare(strict_types=1);
use YTNews\CampaignAudiencePlan;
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
function id(int $n): string { return sprintf('00000000-0000-4000-8000-%012x', $n); }
function demand(int $count, int $age = 0): array {
    return ['count'=>$count, 'since'=>gmdate('Y-m-d H:i:s', 1797595200 - $age)];
}
function rotate(array $rows, string $last): array {
    $split = array_search($last, array_keys($rows), true);
    if ($split === false) { throw new RuntimeException('Missing cursor'); }
    return array_slice($rows, $split+1, null, true) + array_slice($rows, 0, $split+1, true);
}

date_default_timezone_set('Pacific/Auckland');
[$a,$b,$c] = [id(8), id(6), id(2)];
$none = ['shares'=>[], 'last'=>''];
$three = [$a=>demand(100), $b=>demand(100), $c=>demand(100)];
check(Ledger::plan([],20) === $none, 'Empty demand leaves the cursor unset');
check(Ledger::plan($three,0) === $none, 'No capacity assigns no work');
check(Ledger::plan([$a=>demand(100)],20) === ['shares'=>[$a=>20], 'last'=>$a], 'One large campaign can use the whole batch');
check(Ledger::plan([$a=>demand(1),$b=>demand(2),$c=>demand(22)],20)
    === ['shares'=>[$a=>1,$b=>2,$c=>17], 'last'=>$c], 'Small campaigns release their unused places');
check(Ledger::plan([$a=>demand(4),$b=>demand(1),$c=>demand(2)],20)
    === ['shares'=>[$a=>4,$b=>1,$c=>2], 'last'=>$a], 'Last assignment follows the final round even when capacity remains');
check(Ledger::plan([$a=>demand(9),$b=>demand(9,86400),$c=>demand(9,86400)],4)
    === ['shares'=>[$b=>2,$c=>1,$a=>1], 'last'=>$b], 'Older work has priority and equal times preserve cursor order');
check(Ledger::plan([$a=>demand(8),$b=>demand(9,1),$c=>demand(2,2)],1)
    === ['shares'=>[$c=>1], 'last'=>$c], 'One free place goes to the oldest campaign');

$rows = $three;
$totals = array_fill_keys(array_keys($rows),0);
foreach ([$b,$a,$c] as $i=>$expectedLast) {
    $plan = Ledger::plan($rows,20);
    check(array_keys($plan['shares']) === array_keys($rows) && array_values($plan['shares']) === [7,7,6]
        && $plan['last'] === $expectedLast, 'Tied campaigns rotate the two spare places in minute ' . ($i+1));
    foreach ($plan['shares'] as $key=>$slots) {
        $totals[$key] += $slots;
        $rows[$key] = demand($rows[$key]['count'] - $slots, -60*($i+1));
    }
    $rows = rotate($rows,$plan['last']);
}
check($totals === [$a=>20,$b=>20,$c=>20], 'Three tied campaigns receive equal totals over three turns');

$window = [];
for ($i=20; $i>0; --$i) { $window[id($i)] = demand(2); }
check(Ledger::plan($window,20) === ['shares'=>array_fill_keys(array_keys($window),1),'last'=>id(1)],
    'Each campaign gets a place in a full window');
$rows = $window;
$turns = [];
for ($i=0; $i<20; ++$i) {
    $plan = Ledger::plan($rows,1);
    $turns[] = $plan['last'];
    $rows = rotate($rows,$plan['last']);
}
check($turns === array_keys($window) && $rows === $window, 'Twenty single-place turns visit each campaign once and wrap');
check(Ledger::plan($window + [id(21)=>demand(1)],20) === null, 'Reject oversized windows');
foreach ([-1,21] as $cap) {
    check(Ledger::plan($three,$cap) === null, "Reject capacity $cap");
}
foreach (['invalid', 3, strtoupper(id(10))] as $key) {
    check(Ledger::plan([$a=>demand(1),$key=>demand(1)],1) === null, "Reject invalid campaign ID $key beyond the first share");
}
foreach ([
    'empty'=>[], 'scalar'=>1, 'missing time'=>['count'=>1], 'missing count'=>['since'=>demand(1)['since']],
    'zero'=>demand(0), 'negative'=>demand(-1), 'oversized'=>demand(CampaignAudiencePlan::MAX_RECIPIENTS+1),
    'string count'=>['count'=>'1']+demand(1), 'boolean count'=>['count'=>true]+demand(1),
    'malformed day'=>['since'=>'2026-02-29 00:00:00']+demand(1), 'array time'=>['since'=>[]]+demand(1),
    'time suffix'=>['since'=>'2026-01-01 10:00:00Z']+demand(1),
] as $case=>$row) {
    check(Ledger::plan([$a=>demand(1),$b=>$row],1) === null, 'Reject malformed demand, ' . $case);
}

// Until demand is met, each additional place increases one share by one.
// No campaign still awaiting work may trail the largest share by more than one.
for ($size=1; $size<=20; ++$size) {
    $rows = [];
    for ($i=0; $i<$size; ++$i) {
        $rows[id(20-$i)] = demand([1,3,2,100,7][($i+$size)%5], ($i*7+$size)%4);
    }
    $previous = array_fill_keys(array_keys($rows),0);
    $sum = array_sum(array_column($rows,'count'));
    $ok = true;
    for ($cap=0; $cap<=20; ++$cap) {
        $plan = Ledger::plan($rows,$cap);
        $shares = $plan['shares'];
        $current = $shares + $previous;
        $ok = $ok && !array_diff_key($shares,$rows) && array_sum($shares) === min($sum,$cap);
        foreach ($rows as $key=>$row) {
            $n = $current[$key];
            $ok = $ok && is_int($n) && ($n > 0) === isset($shares[$key]) && $n <= $row['count']
                && $n >= $previous[$key] && $n <= $previous[$key]+1
                && ($n === $row['count'] || max($current) <= $n+1)
                && ($n === $previous[$key] || $plan['last'] === $key);
        }
        $previous = $current;
    }
    check($ok, "Capacity, fairness, demand bounds and cursor across all limits for $size campaigns");
}
