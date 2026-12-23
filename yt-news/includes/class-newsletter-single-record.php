<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/**
 * One non-autoloaded record per approved mailing. Its unique option name is the
 * final replay barrier. Only the original request may finish a pending attempt.
 * The ordinal refers to the frozen selection. No address, mail body or link is stored.
 */
final class NewsletterSingleRecord
{
    public const PREFIX='yt_news_single_v1_';
    private const OUTCOMES=['accepted','rejected','uncertain','blocked','stopped'];

    private static function seal($db,array $receipt,array $row): string
    {
        $json=json_encode($row,JSON_THROW_ON_ERROR);
        $scope=[self::PREFIX,DB_NAME,$db->prefix,get_current_blog_id(),$receipt['campaign'],
            $receipt['digest'],$receipt['request_id'],$json];
        return hash_hmac('sha256',serialize($scope),wp_salt('auth')).'.'.$json;
    }

    /** An empty result permits a first attempt. A read error or a damaged record never does. */
    public static function read($db,array $receipt,bool $lock=false): ?array
    {
        $key=self::PREFIX.$receipt['campaign'];
        $raw=$db->get_row($db->prepare(
            'SELECT option_name,autoload,IF(OCTET_LENGTH(option_value)<=768,option_value,NULL) AS record
             FROM %i WHERE option_name=%s'.($lock?' FOR UPDATE':' LOCK IN SHARE MODE'),$db->options,$key),ARRAY_A);
        if ($db->last_error!=='') { return null; }
        if ($raw===null) { return []; }
        return self::decode($db,$receipt,$raw);
    }

    /** Return only the fields used for a historical display after verifying the complete record. */
    public static function summary($db,array $receipt,array $raw): ?array
    {
        $result=self::decode($db,$receipt,$raw);
        if ($result===null) { return null; }
        return ['status'=>$result['status'],'started'=>$result['started'],'finished'=>$result['finished']];
    }

    private static function decode($db,array $receipt,array $raw): ?array
    {
        $key=self::PREFIX.$receipt['campaign'];
        if ($raw['option_name']!==$key || $raw['autoload']!=='no' || !is_string($raw['record'])) { return null; }
        $row=json_decode(substr($raw['record'],65),true,4);
        if (!is_array($row) || array_keys($row)!==['request','position','actor','started','status','finished']
            || !hash_equals(self::seal($db,$receipt,$row),$raw['record'])
            || !is_string($row['request']) || !Campaigns::validId($row['request'])
            || !is_int($row['position']) || $row['position']<1 || $row['position']>$receipt['count']
            || !is_int($row['actor']) || $row['actor']<1 || !is_int($row['started']) || $row['started']<1
            || !is_int($row['finished'])) { return null; }
        return ($row['status']==='pending' ? $row['finished']===0
            : in_array($row['status'],self::OUTCOMES,true) && $row['finished']>=$row['started']) ? $row : null;
    }

    /** Called in the same transaction as the site-wide allowance reservation. */
    public static function insert($db,array $receipt,array $pending,SuppressionKeys $keys,string $session): bool
    {
        if ($pending['status']!=='pending' || self::read($db,$receipt,true)!==[]) { return false; }
        $guard=$keys->lockCondition($session);
        return $db->query($db->prepare(
            "INSERT INTO %i (option_name,option_value,autoload) SELECT %s,%s,'no' WHERE $guard",
            $db->options,self::PREFIX.$receipt['campaign'],self::seal($db,$receipt,$pending)))===1
            && self::read($db,$receipt,true)===$pending;
    }

    /** A failed result write leaves the durable pending row in place. Never retry the transport. */
    public static function finish($db,array $receipt,array $pending,string $result,SuppressionKeys $keys,string $session): bool
    {
        if (!in_array($result,self::OUTCOMES,true) || $pending['status']!=='pending'
            || !Retirement::safe_table($db,$db->options)) { return false; }
        $done=$pending;
        $done['status']=$result;
        $done['finished']=max($pending['started'],time());
        $guard=$keys->lockCondition($session);
        return $db->query($db->prepare("UPDATE %i SET option_value=%s WHERE option_name=%s AND autoload='no'
            AND BINARY option_value=%s AND $guard",$db->options,self::seal($db,$receipt,$done),
            self::PREFIX.$receipt['campaign'],self::seal($db,$receipt,$pending)))===1
            && self::read($db,$receipt)===$done;
    }

    /** Include every intent and outcome in a protected restore, with no change to older empty holds. */
    public static function proof($db): ?string
    {
        $hash=hash_init('sha256');
        $after='';
        do {
            $rows=$db->get_results($db->prepare(
                'SELECT option_name,autoload,IF(OCTET_LENGTH(option_value)<=768,option_value,NULL) AS record
                 FROM %i WHERE option_name LIKE %s AND option_name>%s ORDER BY option_name LIMIT 128',
                $db->options,$db->esc_like(self::PREFIX).'%',$after),ARRAY_A);
            if ($db->last_error!=='' || !is_array($rows)) { return null; }
            foreach ($rows as $row) {
                $after=$row['option_name'];
                if (!str_starts_with($after,self::PREFIX) || !Campaigns::validId(substr($after,strlen(self::PREFIX)))
                    || $row['autoload']!=='no' || !is_string($row['record'])) { return null; }
                hash_update($hash,serialize($row));
            }
        } while (count($rows)===128);
        return $after==='' ? '' : hash_final($hash);
    }
}
