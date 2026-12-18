<?php
namespace YTNews;
if (!defined('ABSPATH')) { exit; }

/** Purpose-separated sealed visitor confirmation claim; raw proof is never persisted. */
final class ConfirmationToken {
    public static function available(): bool {return UnsubscribeToken::available();}
    public static function key(string $site): string {
        return hash_hmac('sha256','yt-news:fixture-confirmation:v1:'.$site,wp_salt('auth'),true);
    }
    private static function encode(string $bytes): string {return rtrim(strtr(base64_encode($bytes),'+/','-_'),'=');}
    public static function digest(string $id,int $list,int $version,int $generation,string $raw,bool $visitor): string {
        return hash('sha256',($visitor?'visitor-confirm-v1:':'').$id.':'.$list.':'.$version.':'.$generation.':'.$raw);
    }
    public static function seal(string $id,int $list,int $version,int $intent,string $raw,string $key) {
        if(!self::available()||!Subscribers::valid_id($id)||min($list,$version,$intent)<1||!preg_match('/^[a-f0-9]{64}$/D',$raw)||strlen($key)!==32){return false;}
        try{
            $nonce=random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
            $payload='ytnews-confirm-v1:'.$id.':'.$list.':'.$version.':'.$intent.':'.$raw;
            return self::encode($nonce.sodium_crypto_secretbox($payload,$nonce,$key));
        }catch(\Exception $e){return false;}
    }
    public static function open(string $token,string $key) {
        if(!self::available()||strlen($key)!==32||strlen($token)>384||!preg_match('/^[A-Za-z0-9_-]{80,384}$/D',$token)){return false;}
        $raw=base64_decode(strtr($token,'-_','+/'),true);
        if(!is_string($raw)||self::encode($raw)!==$token||strlen($raw)<=SODIUM_CRYPTO_SECRETBOX_NONCEBYTES+SODIUM_CRYPTO_SECRETBOX_MACBYTES){return false;}
        try{
            $nonce=substr($raw,0,SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
            $payload=sodium_crypto_secretbox_open(substr($raw,SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),$nonce,$key);
        }catch(\Exception $e){return false;}
        if(!is_string($payload)||!preg_match('/^ytnews-confirm-v1:([a-f0-9-]{36}):([1-9][0-9]{0,18}):([1-9][0-9]{0,18}):([1-9][0-9]{0,18}):([a-f0-9]{64})$/D',$payload,$m)||!Subscribers::valid_id($m[1])){return false;}
        foreach([2,3,4] as $i){if((string)(int)$m[$i]!==$m[$i]){return false;}}
        return ['id'=>$m[1],'list'=>(int)$m[2],'version'=>(int)$m[3],'intent'=>(int)$m[4],'raw'=>$m[5]];
    }
}
