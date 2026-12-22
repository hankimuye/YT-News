<?php
/** Check the two newsletter choices against the existing withdrawal form and older links. */
declare(strict_types=1);

use YTNews\UnsubscribeToken;

if (PHP_SAPI !== 'cli' || defined('ABSPATH')) { exit(2); }
define('ABSPATH', __DIR__);
foreach (['subscribers','unsubscribe-token'] as $file) {
    require_once dirname(__DIR__,2).'/yt-news/includes/class-'.$file.'.php';
}

function check_newsletter_link(bool $ok,string $label): void
{
    if (!$ok) { throw new RuntimeException('FAIL '.$label); }
    echo 'PASS '.$label.PHP_EOL;
}

$id='7050ac10-ffcd-4d61-88ba-db18a257cd49';
$key=random_bytes(32);
$other=random_bytes(32);
$legacy=UnsubscribeToken::seal($id,7,$key);
check_newsletter_link(is_string($legacy) && UnsubscribeToken::open($legacy,$key)===['id'=>$id,'list'=>7]
    && UnsubscribeToken::openNewsletter($legacy,$key)===false,
    'An existing confirmation link stays separate from a newsletter action');

$many=[1,3,7,9,10,1024,32768,1000000000,PHP_INT_MAX-1,PHP_INT_MAX];
foreach ([[7],$many] as $origins) {
    foreach (['list','all'] as $scope) {
        $value=UnsubscribeToken::sealNewsletter($id,array_reverse($origins),$scope,$key);
        $label=count($origins).' origins, '.$scope.' action';
        check_newsletter_link(is_string($value) && preg_match('/\A[A-Za-z0-9_-]{80,256}\z/',$value)===1
            && !str_contains($value,$id)
            && UnsubscribeToken::openNewsletter($value,$key)===['id'=>$id,'lists'=>$origins,'scope'=>$scope],
            'The existing form accepts a complete newsletter choice with '.$label);
        check_newsletter_link(UnsubscribeToken::open($value,$key)===false
            && UnsubscribeToken::openNewsletter($value,$other)===false
            && UnsubscribeToken::openNewsletter(substr($value,1),$key)===false,
            'Other sites, incomplete codes and the legacy reader reject the choice with '.$label);
    }
}
foreach ([[],[1,1],[-1],[0],['7'],[1=>7],range(1,11)] as $invalid) {
    if (UnsubscribeToken::sealNewsletter($id,$invalid,'list',$key)!==false) {
        throw new RuntimeException('FAIL Invalid origins');
    }
}
check_newsletter_link(UnsubscribeToken::sealNewsletter($id,[7],'invalid',$key)===false
    && UnsubscribeToken::sealNewsletter('invalid',[7],'all',$key)===false,
    'Only valid subscribers, supported choices and one to ten unique list IDs are accepted');
