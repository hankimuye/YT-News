<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/** Convert a scheduling minute without silently normalizing gaps or choosing a side of a fold. */
final class CampaignTime
{
    private const LOCAL='Y-m-d\TH:i';
    private const UTC='Y-m-d H:i:s';

    /** Parse calendar fields in UTC first, independently of the process and site timezones. */
    private static function parse(string $value,string $format): ?\DateTimeImmutable
    {
        if(strlen($value)!==($format===self::LOCAL?16:19)||$value[0]==='0'||str_contains($value,"\0")){return null;}
        $date=\DateTimeImmutable::createFromFormat('!'.$format,$value,new \DateTimeZone('UTC'));
        return $date!==false&&$date->format($format)===$value?$date:null;
    }

    private static function timezone(string $zone): ?\DateTimeZone
    {
        // wp_timezone_string() converts the manual choices in wp_timezone_choice() to ±HH:MM.
        if(preg_match('/\A([+-])([0-9]{2}):([0-9]{2})\z/',$zone,$m)){
            $minutes=($m[1]==='-'?-1:1)*((int)$m[2]*60+(int)$m[3]);
            $regular=in_array($m[3],['00','30'],true)&&$minutes>=-12*60&&$minutes<=13*60;
            if($zone==='-00:00'||(!$regular&&!in_array($zone,['+05:45','+08:45','+12:45','+13:45','+14:00'],true))){return null;}
        }elseif($zone!=='UTC'&&(!str_contains($zone,'/')
            ||!in_array($zone,\DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC),true))){return null;}
        try{return new \DateTimeZone($zone);}catch(\Exception $e){return null;}
    }

    /** @return list<array{local:string,zone:string,offset:string,utc:string}> In increasing UTC order. */
    public static function options(string $local,string $zone): array
    {
        $wall=self::parse($local,self::LOCAL);
        $tz=self::timezone($zone);
        if(!$wall||!$tz){return [];}
        // Every civil offset is less than a day. Include the initial offset
        // and all changes near the wall clock, including non-hour transitions.
        try{$stamp=$wall->getTimestamp();}catch(\Throwable $e){return [];}
        if($stamp<PHP_INT_MIN+86400||$stamp>PHP_INT_MAX-86400){return [];}
        $changes=$tz->getTransitions($stamp-86400,$stamp+86400);
        $offsets=$changes===false?[$tz->getOffset($wall)]:array_column($changes,'offset');
        $choices=[];
        foreach(array_unique($offsets) as $seconds){
            $instant=$wall->setTimestamp($stamp-$seconds);
            $shown=$instant->setTimezone($tz);
            if($shown->format(self::LOCAL)!==$local||$shown->getOffset()!==$seconds){continue;}
            $utc=$instant->format(self::UTC);
            // Historical offsets with seconds cannot be represented in the approval record.
            if($seconds%60!==0||strlen($utc)!==19||$utc[0]==='0'){return [];}
            $choices[$utc]=['local'=>$local,'zone'=>$zone,'offset'=>$shown->format('P'),'utc'=>$utc];
        }
        ksort($choices,SORT_STRING);
        return array_values($choices);
    }

    /** Validate an archived decision against its original offset, independent of later tzdata. */
    public static function recorded(array $intent,string $approvedAt,string $offset): ?array
    {
        $approved=self::parse($approvedAt,self::UTC);
        if(!$approved||!preg_match('/\A[+-](?:(?:0\d|1[0-3]):[0-5]\d|14:00)\z/',$offset)||$offset==='-00:00'){return null;}
        foreach(['local','zone','offset','utc'] as $key){if(!is_string($intent[$key]??null)){return null;}}
        $zone=$intent['zone'];
        if($zone==='UTC'||str_starts_with($zone,'+')||str_starts_with($zone,'-')){
            if(($zone==='UTC'?'+00:00':$zone)!==$offset){return null;}
        }elseif(!preg_match('/\A[A-Za-z][A-Za-z0-9_+-]*(?:\/[A-Za-z0-9_+-]+)+\z/',$zone)){return null;}
        $later=$intent['local']!=='';
        if($later){
            $instant=self::parse($intent['utc'],self::UTC);
            if(!$instant||$instant<=$approved||$instant->format('s')!=='00'||$intent['offset']!==$offset){return null;}
        }else{
            if($intent['offset']!==''||$intent['utc']!==''){return null;}
            $instant=$approved;
        }
        $local=$instant->setTimezone(new \DateTimeZone($offset))->format(self::LOCAL);
        if($later&&$local!==$intent['local']){return null;}
        return ['when'=>$later?'later':'now','local'=>$local,'zone'=>$zone,'offset'=>$offset,'utc'=>$instant->format(self::UTC)];
    }

    public static function resolve(string $local,string $zone,string $offset,string $nowUtc): ?array
    {
        if(!self::parse($nowUtc,self::UTC)){return null;}
        $choices=self::options($local,$zone);
        // Decide ambiguity before checking the clock. A passed first occurrence
        // does not imply authorization for the second one.
        if($offset===''&&count($choices)!==1){return null;}
        foreach($choices as $choice){
            if(($offset===''||$offset===$choice['offset'])&&$choice['utc']>$nowUtc){return $choice;}
        }
        return null;
    }
}
