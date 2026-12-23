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

// Use a fixed-width byte representation independent of the local PHP integer size.
// These synthetic inputs use the same versioned format issued by earlier 64-bit installations.
$protocol='yt-news:newsletter-unsubscribe:v1';
$subkey=hash_hmac('sha256',$protocol,$key,true);
$referenceLink=static function(string $hex) use ($protocol,$subkey,$id): string {
    $nonce=random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    $plain=$protocol.$id.'L'.hex2bin($hex);
    return rtrim(strtr(base64_encode($nonce.sodium_crypto_secretbox($plain,$nonce,$subkey)),'+/','-_'),'=');
};
$expected='00000000000000010000000000000007000000007fffffff';
$old=$referenceLink($expected);
check_newsletter_link(UnsubscribeToken::openNewsletter($old,$key)===
    ['id'=>$id,'lists'=>[1,7,2147483647],'scope'=>'list'],'Read the same list IDs on both integer widths');
$fresh=UnsubscribeToken::sealNewsletter($id,[2147483647,1,7],'list',$key);
$bytes=base64_decode(strtr($fresh,'-_','+/'),true);
$plain=sodium_crypto_secretbox_open(substr($bytes,SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
    substr($bytes,0,SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),$subkey);
check_newsletter_link($plain===$protocol.$id.'L'.hex2bin($expected),'New links preserve all eight bytes per ID in numerical order');
foreach (['0000000080000000','0000000100000007','7fffffffffffffff'] as $hex) {
    $want=PHP_INT_SIZE===8?['id'=>$id,'lists'=>[(int)hexdec($hex)],'scope'=>'list']:false;
    check_newsletter_link(UnsubscribeToken::openNewsletter($referenceLink($hex),$key)===$want,
        'A larger ID must be read exactly or rejected without truncation ('.$hex.')');
}
