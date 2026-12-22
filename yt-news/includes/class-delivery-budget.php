<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/**
 * One rolling window per site for simulated intents, tests and confirmations.
 * Store only integer UTC seconds. All writers already hold the same site lock.
 * Read the row directly, never through the WordPress option cache.
 */
final class DeliveryBudget
{
    private const OPTION='yt_news_delivery_budget_v1';
    private const MAX_ROWS=1000;

    private static function limit(string $name,int $default,int $max): int
    {
        $value=defined($name)?constant($name):$default;
        return is_int($value) && $value>=1 && $value<=$max ? $value : 0;
    }

    public static function minuteLimit(): int
    {
        return self::limit('YT_NEWS_ATTEMPTS_PER_MINUTE',20,60);
    }

    public static function hourLimit(): int
    {
        return self::limit('YT_NEWS_ATTEMPTS_PER_HOUR',1000,self::MAX_ROWS);
    }

    private static function encode(array $times): string
    {
        $json=json_encode($times,JSON_THROW_ON_ERROR);
        return hash('sha256',$json).'.'.$json;
    }

    /** An empty array means first use. A malformed, oversized or future row blocks reservations. */
    private static function read($db,bool $lock): ?array
    {
        $row=$db->get_row($db->prepare(
            'SELECT option_name,autoload,IF(OCTET_LENGTH(option_value)<=16384,option_value,NULL) AS raw
             FROM %i WHERE option_name=%s'.($lock?' FOR UPDATE':''),
            $db->options,self::OPTION),ARRAY_A);
        if ($db->last_error!=='') { return null; }
        if ($row===null) { return []; }
        if ($row['option_name']!==self::OPTION || $row['autoload']!=='no' || !is_string($row['raw'])) { return null; }
        $times=json_decode(substr($row['raw'],65),true,3);
        if (!is_array($times) || !$times || !array_is_list($times) || count($times)>self::MAX_ROWS
            || !hash_equals(self::encode($times),$row['raw'])) { return null; }
        $now=time();
        $last=1;
        foreach ($times as $stamp) {
            if (!is_int($stamp) || $stamp<$last || $stamp>$now) { return null; }
            $last=$stamp;
        }
        return $times;
    }

    /** Restore review includes the original record, even after its attempts have expired. */
    public static function proof($db): ?string
    {
        $times=self::read($db,false);
        if ($times===null) { return null; }
        return $times ? hash('sha256',self::encode($times)) : '';
    }

    /** Calculate both waits independently, including when a host lowers an existing limit. */
    private static function window(array &$times,int $now): ?array
    {
        $perMinute=self::minuteLimit();
        $perHour=self::hourLimit();
        if (!$perMinute || !$perHour || ($times && $times[array_key_last($times)]>$now)) { return null; }
        $times=array_values(array_filter($times,static fn($t)=>$t>$now-3600));
        $hour=count($times);
        $minute=0;
        for ($i=$hour-1;$i>=0 && $times[$i]>$now-60;--$i) { ++$minute; }
        $wait=max($minute >= $perMinute ? $times[$hour-$perMinute]+60-$now : 0,
            $hour >= $perHour ? $times[$hour-$perHour]+3600-$now : 0);
        return ['minute'=>$minute,'hour'=>$hour,'wait'=>$wait];
    }

    /** Informational only. Every reservation reads and locks the current value again. */
    public static function status($db): ?array
    {
        $old=$db->suppress_errors(true);
        try {
            $times=self::read($db,false);
            return $times===null ? null : self::window($times,time());
        } catch (\Throwable) { return null; }
        finally { $db->suppress_errors($old); }
    }

    /**
     * Call inside the intent transaction, after replay, eligibility and narrower limits.
     * Commit only on zero. A positive wait or an unavailable window requires rollback.
     * The caller verifies ownership and the restore guard again before committing.
     */
    public static function reserve($db,string $session): ?int
    {
        $times=self::read($db,true);
        if ($times===null) { return null; }
        $insert=!$times;
        $now=time();
        $state=self::window($times,$now);
        if ($state===null || $state['wait']>0) { return $state['wait']??null; }
        $times[]=$now;
        $guard=(new SuppressionKeys($db))->sessionLockCondition($session);
        $table=$db->options;
        // The option row is locked for this transaction. It must roll back with
        // the intent, without triggers or foreign keys writing elsewhere.
        $safe=$db->get_var($db->prepare(
            "SELECT COUNT(*) FROM information_schema.TABLES
             WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s AND ENGINE='InnoDB'
             AND NOT EXISTS (SELECT 1 FROM information_schema.TRIGGERS
                 WHERE TRIGGER_SCHEMA=DATABASE() AND EVENT_OBJECT_TABLE=%s)
             AND NOT EXISTS (SELECT 1 FROM information_schema.KEY_COLUMN_USAGE
                 WHERE (TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s AND REFERENCED_TABLE_NAME IS NOT NULL)
                    OR (REFERENCED_TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_NAME=%s))",
            $table,$table,$table,$table));
        if ($db->last_error!=='' || (string)$safe!=='1') { return null; }
        $value=self::encode($times);
        $sql=$insert
            ? $db->prepare("INSERT INTO %i (option_name,option_value,autoload) SELECT %s,%s,'no' WHERE $guard",
                $table,self::OPTION,$value)
            : $db->prepare("UPDATE %i SET option_value=%s WHERE option_name=%s AND $guard",
                $table,$value,self::OPTION);
        if ($db->query($sql)!==1 || self::read($db,true)!==$times) { return null; }
        return 0;
    }
}
