<?php
declare(strict_types=1);
namespace YTNews;
if (!defined('ABSPATH')) { exit; }

/** Canonical recipient records. The default reader accepts rehearsal data only. */
final class CampaignAudiencePlan
{
    const VERSION=2;
    const SUBSCRIBERS='subscriber-selection';
    const RETIRED='subscriber-redacted';
    const MAX_LISTS=10;
    const MAX_RECIPIENTS=1000;
    // One recipient may have separate permission evidence on all ten lists.
    const MAX_PAYLOAD=2097152;

    public static function hex(mixed $v): bool {return is_string($v)&&preg_match('/\A[a-f0-9]{64}\z/',$v)===1;}
    public static function ids(array $in): ?array
    {
        if(!array_is_list($in)||count($in)<1||count($in)>self::MAX_LISTS){return null;}
        $out=[];
        foreach($in as $v){
            if(!is_int($v)||$v<1||isset($out[$v])){return null;}
            $out[$v]=$v;
        }
        sort($out,SORT_NUMERIC);return $out;
    }

    public static function encode(array $p): ?string
    {
        try {$raw=json_encode($p,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);}
        catch(\Throwable $e){return null;}
        return strlen($raw)<=self::MAX_PAYLOAD?$raw:null;
    }

    /**
     * The ordered database reader counts excluded associations as it goes.
     * Keep their identities out of the plan and their number in the review.
     */
    public static function build(string $campaign,string $artifact,string $artifactHash,string $route,array $lists,array $rows,string $fence,int $excluded=0): ?array
    {
        if(!Campaigns::validId($campaign)||!self::hex($artifact)||!self::hex($artifactHash)
            ||!in_array($route,['wordpress','smtp'],true)||!self::hex($fence)
            ||!array_is_list($lists)||!array_is_list($rows)||$excluded<0||count($lists)>self::MAX_LISTS
            ||count($rows)+$excluded>Subscribers::MAX_SUBSCRIBERS*count($lists)){return null;}
        $ids=[];$versions=[];
        foreach($lists as $l){
            if(!is_array($l)||array_keys($l)!==['id','version','title','purpose']
                ||!is_int($l['id'])||!is_int($l['version'])||$l['version']<1
                ||!is_string($l['title'])||strlen($l['title'])<1||strlen($l['title'])>764||!self::hex($l['purpose'])){return null;}
            $ids[]=$l['id'];$versions[$l['id']]=$l['version'];
        }
        if(self::ids($ids)!==$ids){return null;}
        $seen=[];$recipients=[];$canonical=[];$folds=[];$eligible=0;
        foreach($rows as $r){
            if(!is_array($r)||!isset($r['id'],$r['list'],$r['eligible'])||!is_string($r['id'])||!Subscribers::valid_id($r['id'])
                ||!is_int($r['list'])||!isset($versions[$r['list']])||!is_bool($r['eligible'])){return null;}
            $key=$r['id'].'|'.$r['list'];
            if(isset($seen[$key])){return null;}$seen[$key]=true;
            if(!$r['eligible']){continue;}
            if(!self::hex($r['address']??null)||!self::hex($r['folded']??null)||!is_int($r['generation']??null)||$r['generation']<0||!self::hex($r['proof']??null)){return null;}
            $id=$r['id'];
            if((isset($canonical[$r['address']])&&$canonical[$r['address']]!==$id)||(isset($folds[$r['folded']])&&$folds[$r['folded']]!==$id)){return null;}
            $canonical[$r['address']]=$id;$folds[$r['folded']]=$id;
            if(!isset($recipients[$id])){
                if(count($recipients)>=self::MAX_RECIPIENTS){return null;}
                $recipients[$id]=['id'=>$id,'address'=>$r['address'],'folded'=>$r['folded'],'origins'=>[]];
            }
            if($recipients[$id]['address']!==$r['address']||$recipients[$id]['folded']!==$r['folded']){return null;}
            $recipients[$id]['origins'][]=['list'=>$r['list'],'version'=>$versions[$r['list']],'generation'=>$r['generation'],'proof'=>$r['proof']];
            $eligible++;
        }
        ksort($recipients,SORT_STRING);
        foreach($recipients as &$r){usort($r['origins'],static fn($a,$b)=>$a['list']<=>$b['list']);}unset($r);
        $selected=count($rows)+$excluded;
        $p=['version'=>self::VERSION,'mode'=>'fixture-only','campaign'=>$campaign,'artifact'=>$artifact,'artifact_hash'=>$artifactHash,'route'=>$route,
            'lists'=>$lists,'counts'=>['selected'=>$selected,'eligible_scopes'=>$eligible,'unique'=>count($recipients),
                'duplicates'=>$eligible-count($recipients),'excluded'=>$selected-$eligible],
            'recipients'=>array_values($recipients),'source_fence'=>$fence];
        return self::encode($p)!==null?$p:null;
    }

    /** A rehearsal must never accept real subscribers, including through a direct snapshot URL. */
    public static function openSubscribers(string $raw,string $digest): ?array
    {
        $p=self::decode($raw,$digest,[self::SUBSCRIBERS],false);
        if (!$p || !$p['counts']['unique'] || !hash_equals($p['source_fence'],self::seal($p))) { return null; }
        return $p;
    }

    /** The underlying consent may change. This seal identifies only the reviewed copy. */
    public static function seal(array $plan): string
    {
        unset($plan['source_fence']);
        return hash_hmac('sha256',"yt-news:subscriber-selection:v1\0".self::encode($plan),wp_salt('auth'));
    }

    public static function open(string $raw,string $digest,bool $privacy=false): ?array
    {
        $modes=$privacy?['fixture-only','fixture-redacted',self::SUBSCRIBERS,self::RETIRED]:['fixture-only'];
        return self::decode($raw,$digest,$modes,$privacy);
    }

    /** Erasure and private export must keep working after a site salt change. */
    private static function decode(string $raw,string $digest,array $modes,bool $privacy): ?array
    {
        if(strlen($raw)>self::MAX_PAYLOAD||!self::hex($digest)||!hash_equals($digest,hash('sha256',$raw))){return null;}
        try{$p=json_decode($raw,true,24,JSON_THROW_ON_ERROR);}catch(\Throwable $e){return null;}
        if(!is_array($p)||array_keys($p)!==['version','mode','campaign','artifact','artifact_hash','route','lists','counts','recipients','source_fence']
            ||!in_array($p['version'],$privacy?[1,self::VERSION]:[self::VERSION],true)
            ||!in_array($p['mode'],$modes,true)||!is_string($p['campaign'])||!is_string($p['artifact'])
            ||!is_string($p['artifact_hash'])||!is_string($p['route'])||!is_array($p['lists'])||!is_array($p['counts'])
            ||!is_array($p['recipients'])||!array_is_list($p['recipients'])||!is_string($p['source_fence'])){return null;}
        $real=in_array($p['mode'],[self::SUBSCRIBERS,self::RETIRED],true);
        if($real&&$p['version']!==self::VERSION){return null;}
        $counts=$p['counts'];
        if(array_keys($counts)!==['selected','eligible_scopes','unique','duplicates','excluded']){return null;}
        $listCount=count($p['lists']);
        if($listCount<1||$listCount>self::MAX_LISTS){return null;}
        foreach($counts as $n){if(!is_int($n)||$n<0||$n>Subscribers::MAX_SUBSCRIBERS*$listCount){return null;}}
        if($counts['unique']>self::MAX_RECIPIENTS||$counts['eligible_scopes']>$counts['unique']*$listCount){return null;}
        if($counts['selected']!==$counts['eligible_scopes']+$counts['excluded']||$counts['eligible_scopes']!==$counts['unique']+$counts['duplicates']||count($p['recipients'])!==$counts['unique']){return null;}
        $rows=[];$versions=[];
        foreach($p['lists'] as $l){if(!is_array($l)||!is_int($l['id']??null)||!is_int($l['version']??null)){return null;}$versions[$l['id']]=$l['version'];}
        foreach($p['recipients'] as $r){
            if(!is_array($r)||array_keys($r)!==['id','address','folded','origins']||!is_array($r['origins'])||!array_is_list($r['origins'])||!$r['origins']||count($r['origins'])>$listCount){return null;}
            foreach($r['origins'] as $o){
                if(!is_array($o)||($real&&($o['generation']??null)!==0)||array_keys($o)!==['list','version','generation','proof']||!is_int($o['list'])||($versions[$o['list']]??null)!==$o['version']){return null;}
                $rows[]=['id'=>$r['id'],'list'=>$o['list'],'eligible'=>true,'address'=>$r['address'],'folded'=>$r['folded'],'generation'=>$o['generation'],'proof'=>$o['proof']];
            }
        }
        if(count($rows)!==$counts['eligible_scopes']){return null;}
        $rebuilt=self::build($p['campaign'],$p['artifact'],$p['artifact_hash'],$p['route'],$p['lists'],$rows,$p['source_fence'],$counts['excluded']);
        if(!$rebuilt||$rebuilt['recipients']!==$p['recipients']||$rebuilt['counts']!==$counts){return null;}
        return self::encode($p)===$raw?$p:null;
    }

    /**
     * Erasure permanently retires a candidate. Preserve unrelated recipients'
     * original entries for their own export, holds and subsequent erasure.
     */
    public static function redact(array $plan,string $id): ?string
    {
        $remaining=[];$removed=0;
        foreach($plan['recipients'] as $recipient){
            if($recipient['id']===$id){$removed=count($recipient['origins']);}
            else{$remaining[]=$recipient;}
        }
        if(!$removed){return null;}
        $plan['mode']=in_array($plan['mode'],[self::SUBSCRIBERS,self::RETIRED],true)?self::RETIRED:'fixture-redacted';
        $plan['source_fence']=str_repeat('0',64);
        $plan['recipients']=$remaining;
        $plan['counts']['unique']--;
        $plan['counts']['selected']-=$removed;
        $plan['counts']['eligible_scopes']-=$removed;
        $plan['counts']['duplicates']-=($removed-1);
        $raw=self::encode($plan);
        return $raw!==null&&self::open($raw,hash('sha256',$raw),true)===$plan?$raw:null;
    }

    /** Only aggregate counts and the reviewed list purposes leave the service. */
    public static function summary(array $p,string $digest): array
    {
        return ['campaign'=>$p['campaign'],'digest'=>$digest,'lists'=>$p['lists'],'counts'=>$p['counts'],'mode'=>$p['mode']];
    }
}
