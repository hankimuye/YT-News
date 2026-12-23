<?php
declare(strict_types=1);
use YTNews\ConfirmationToken as Confirm;
use YTNews\UnsubscribeToken as Leave;

if (PHP_SAPI!=='cli' || defined('ABSPATH') || !function_exists('sodium_crypto_secretbox') || !function_exists('sodium_crypto_secretbox_open')) {
    fwrite(STDERR, "Requires PHP CLI with Sodium.\n");
    exit(2);
}
define('ABSPATH', __DIR__.'/');
$plugin=$argv[1]??dirname(__DIR__,2).'/yt-news';
foreach (['subscribers','unsubscribe-token','confirmation-token'] as $file) {
    require $plugin.'/includes/class-'.$file.'.php';
}
function wp_salt(string $scheme): string { return 'isolated-rc-fixture-'.$scheme; }
function verify(bool $ok,string $label): void {
    if (!$ok) throw new RuntimeException($label);
    echo "PASS $label\n";
}

$id='10000000-0000-4000-8000-000000000001';
$proof=bin2hex(random_bytes(32));
$c=Confirm::key('one.invalid');
$u=Leave::key('one.invalid');
$claim=Confirm::seal($id,9,2,3,$proof,$c);
$single=Leave::seal($id,9,$u);
verify($claim!==false && Confirm::open($claim,$c)===
    ['id'=>$id,'list'=>9,'version'=>2,'intent'=>3,'raw'=>$proof], 'Confirmation preserves the exact consent claim');
verify($single!==false && Leave::open($single,$u)===['id'=>$id,'list'=>9], 'Unsubscribe preserves the individual membership');
verify(Confirm::open($claim,Confirm::key('two.invalid'))===false
    && Leave::open($single,Leave::key('two.invalid'))===false, 'Links stay on the issuing site');
verify(Confirm::open($single,$c)===false && Leave::open($claim,$u)===false
    && Leave::openNewsletter($single,$u)===false, 'Confirmation and unsubscribe routes remain distinct');
$lists=[10,9,8,7,6,5,4,3,2,PHP_INT_MAX];
$sorted=$lists;
sort($sorted,SORT_REGULAR);
foreach (['list','all'] as $scope) {
    $ticket=Leave::sealNewsletter($id,$lists,$scope,$u);
    verify($ticket!==false && strlen($ticket)<=256 && Leave::openNewsletter($ticket,$u)===
        ['id'=>$id,'lists'=>$sorted,'scope'=>$scope], "Ten-list $scope link preserves its scope and platform-sized IDs");
    verify(Leave::open($ticket,$u)===false && Leave::openNewsletter($ticket,Leave::key('two.invalid'))===false,
        "Newsletter $scope link stays on its own route and site");
}
foreach ([[],[1,1],[0],range(1,11)] as $n=>$set) {
    verify(Leave::sealNewsletter($id,$set,'list',$u)===false, 'Reject '.['empty','duplicate','zero','over-limit'][$n].' list selections');
}
