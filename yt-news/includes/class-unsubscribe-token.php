<?php
namespace YTNews;
if (!defined('ABSPATH')) { exit; }

/** Opaque list-specific links. The caller supplies distinct keys for test, recipient and administrator usage. */
final class UnsubscribeToken {
    public static function available(): bool {
        return function_exists('sodium_crypto_secretbox')&&function_exists('sodium_crypto_secretbox_open');
    }
    public static function key(string $site): string {
        return hash_hmac('sha256','yt-news:fixture-unsubscribe:v1:'.$site,wp_salt('auth'),true);
    }
    private static function encode(string $bytes): string {
        return rtrim(strtr(base64_encode($bytes),'+/','-_'),'=');
    }
    public static function seal(string $id,int $list,string $key) {
        if(!self::available()||!Subscribers::valid_id($id)||$list<1||strlen($key)!==32){return false;}
        try{
            $nonce=random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
            $payload='ytnews-unsubscribe-v1:'.$id.':'.$list;
            return self::encode($nonce.sodium_crypto_secretbox($payload,$nonce,$key));
        }catch(\Exception $e){return false;}
    }
    public static function open(string $token,string $key) {
        if(!self::available()||strlen($key)!==32||strlen($token)>256||!preg_match('/^[A-Za-z0-9_-]{80,256}$/D',$token)){return false;}
        $raw=base64_decode(strtr($token,'-_','+/'),true);
        if(!is_string($raw)||self::encode($raw)!==$token||strlen($raw)<=SODIUM_CRYPTO_SECRETBOX_NONCEBYTES+SODIUM_CRYPTO_SECRETBOX_MACBYTES){return false;}
        try{
            $nonce=substr($raw,0,SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
            $payload=sodium_crypto_secretbox_open(substr($raw,SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),$nonce,$key);
        }catch(\Exception $e){return false;}
        if(!is_string($payload)||!preg_match('/^ytnews-unsubscribe-v1:([a-f0-9-]{36}):([1-9][0-9]{0,18})$/D',$payload,$m)
            ||!Subscribers::valid_id($m[1])||(string)(int)$m[2]!==$m[2]){return false;}
        return ['id'=>$m[1],'list'=>(int)$m[2]];
    }
}
