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

    /** Versioned separately from individual confirmation and operator links. */
    private const NEWSLETTER='yt-news:newsletter-unsubscribe:v1';

    /** The wire format holds one to ten unique, positive 64-bit list identifiers. */
    private static function newsletterLists(array $lists): ?array {
        if (!array_is_list($lists) || !$lists || count($lists)>10) { return null; }
        $seen=[];
        foreach ($lists as $list) {
            if (!is_int($list) || $list<1 || isset($seen[$list])) { return null; }
            $seen[$list]=true;
        }
        sort($lists,SORT_REGULAR);
        return $lists;
    }

    /** Both choices carry the exact original list set. Only the authenticated action changes. */
    public static function sealNewsletter(#[\SensitiveParameter] string $id,array $lists,string $scope,
        #[\SensitiveParameter] string $key): string|false {
        $lists=self::newsletterLists($lists);
        if (!$lists || !self::available() || !Subscribers::valid_id($id) || strlen($key)!==32
            || !in_array($scope,['list','all'],true)) { return false; }
        try {
            $nonce=random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
            $derived=hash_hmac('sha256',self::NEWSLETTER,$key,true);
            // Fixed header, UUID, one action byte, then big-endian IDs. Fits the 256-character field.
            $payload=self::NEWSLETTER.$id.($scope==='list'?'L':'A');
            if (PHP_INT_SIZE===8) {
                $payload.=pack('J*',...$lists);
            } else {
                // Keep the same eight-byte big-endian format when PHP cannot pack J.
                foreach ($lists as $list) { $payload.=pack('NN',0,$list); }
            }
            return self::encode($nonce.sodium_crypto_secretbox($payload,$nonce,$derived));
        } catch (\Throwable) { return false; }
    }

    public static function openNewsletter(#[\SensitiveParameter] string $token,
        #[\SensitiveParameter] string $key): array|false {
        if (!self::available() || strlen($key)!==32 || !preg_match('/\A[A-Za-z0-9_-]{80,256}\z/',$token)) {
            return false;
        }
        $raw=base64_decode(strtr($token,'-_','+/'),true);
        if (!is_string($raw) || self::encode($raw)!==$token) { return false; }
        try {
            $nonce=substr($raw,0,SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
            $derived=hash_hmac('sha256',self::NEWSLETTER,$key,true);
            $payload=sodium_crypto_secretbox_open(substr($raw,strlen($nonce)),$nonce,$derived);
            if (!is_string($payload) || !str_starts_with($payload,self::NEWSLETTER)) { return false; }
            $offset=strlen(self::NEWSLETTER);
            $id=substr($payload,$offset,36);
            $action=$payload[$offset+36]??'';
            $bytes=substr($payload,$offset+37);
            if (!Subscribers::valid_id($id) || !in_array($action,['L','A'],true)
                || $bytes==='' || strlen($bytes)%8!==0) { return false; }
            if (PHP_INT_SIZE===8) {
                $lists=array_values(unpack('J*',$bytes));
            } else {
                $lists=[];
                for ($i=0;$i<strlen($bytes);$i+=8) {
                    $pair=unpack('Nhigh/Nlow',$bytes,$i);
                    // Never truncate a list ID issued on a larger host.
                    if ($pair['high']!==0 || $pair['low']<1) { return false; }
                    $lists[]=$pair['low'];
                }
            }
            if (self::newsletterLists($lists)!==$lists) { return false; }
            return ['id'=>$id,'lists'=>$lists,'scope'=>$action==='L'?'list':'all'];
        } catch (\Throwable) { return false; }
    }
}
