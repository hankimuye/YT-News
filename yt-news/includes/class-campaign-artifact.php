<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/** Durable envelope of one rendered artifact; never regenerates from the theme or stored draft. */
final class CampaignArtifact
{
    const VERSION = 1;
    const MAX_PAYLOAD = 1048576;

    private static function versions(): array
    {
        return ['envelope'=>self::VERSION, 'schema'=>EmailArtifact::SCHEMA,
            'renderer'=>EmailArtifact::RENDERER, 'manifest'=>EmailArtifact::MANIFEST,
            'profile_version'=>NewsletterProfile::VERSION, 'markers'=>EmailArtifact::MARKERS,
            'url_bytes'=>EmailArtifact::URL_BYTES];
    }

    public static function pack(EmailArtifact $a): ?string
    {
        try {
            $data = self::versions() + ['draft'=>$a->draft, 'revision'=>$a->revision, 'theme'=>$a->theme,
                'profile'=>$a->profile, 'images'=>$a->images, 'html'=>$a->html, 'text'=>$a->text,
                'warnings'=>$a->warnings, 'digest'=>$a->digest, 'bytes'=>$a->bytes];
            $json = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            return strlen($json) <= self::MAX_PAYLOAD && self::open($json, $a->digest) ? $json : null;
        } catch (\Throwable $e) { return null; }
    }

    /** Unsupported schema or digest mismatch blocks the review, not a rewrite or fallback render. */
    public static function open(string $payload, string $digest): ?EmailArtifact
    {
        if (strlen($payload) > self::MAX_PAYLOAD || !preg_match('/\A[a-f0-9]{64}\z/', $digest)) { return null; }
        try {
            $p = json_decode($payload, true, 16, JSON_THROW_ON_ERROR);
            $versions=self::versions();
            $keys=array_keys($versions + array_fill_keys(['draft','revision','theme','profile','images','html','text','warnings','digest','bytes'],null));
            if (!is_array($p) || count($p)!==count($keys) || array_diff(array_keys($p),$keys)) { return null; }
            foreach($versions as $k=>$v) { if($p[$k]!==$v) { return null; } }
            if (!is_int($p['draft']) || $p['draft']<1 || !is_int($p['revision']) || $p['revision']<1
                || !is_string($p['theme']) || !preg_match('/\A[0-9]+\.[0-9]+\.[0-9]+\z/',$p['theme'])
                || !is_array($p['profile']) || NewsletterProfile::issue($p['profile'])!==''
                || !is_array($p['images']) || !array_is_list($p['images']) || count($p['images'])>250
                || !is_string($p['html']) || !is_string($p['text']) || strlen($p['text'])>524288
                || !is_int($p['bytes']) || $p['bytes']!==strlen($p['html']) || $p['bytes']>102400
                || !is_array($p['warnings']) || !array_is_list($p['warnings']) || count($p['warnings'])>10
                || !is_string($p['digest']) || !hash_equals($digest,$p['digest'])) { return null; }
            foreach($p['warnings'] as $w) { if(!is_string($w)||strlen($w)>1024){return null;} }
            foreach($p['images'] as $image) {
                if(!is_array($image)||count($image)!==9||!is_string($image['url']??null)
                    ||!str_starts_with($image['url'],'https://')||!NewsletterContent::imagePath($image['url'])
                    ||!is_string($image['sha256']??null)||!preg_match('/\A[a-f0-9]{64}\z/',$image['sha256'])) {return null;}
            }
            $budget=$p['bytes'];
            foreach(EmailArtifact::MARKERS as $marker){
                if(substr_count($p['html'],'href="'.$marker.'"')!==1||substr_count($p['text'],'('.$marker.')')!==1){return null;}
                $budget+=EmailArtifact::URL_BYTES-strlen($marker);
            }
            if($budget>102400){return null;}
            $a=new EmailArtifact($p['draft'],$p['revision'],$p['theme'],$p['profile'],$p['images'],$p['html'],$p['text'],$p['warnings']);
            return hash_equals($digest,$a->digest)?$a:null;
        } catch (\Throwable $e) { return null; }
    }
}
