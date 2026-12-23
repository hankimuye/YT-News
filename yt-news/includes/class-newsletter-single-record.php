<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/**
 * One non-autoloaded record per approved mailing. Its unique option name is the
 * final replay barrier. Only the original request may finish a pending attempt.
 * Ordinals refer to the frozen selection. A group and a single attempt share the same key. No address, mail body or link is stored.
 */
final class NewsletterSingleRecord
{
    public const PREFIX='yt_news_single_v1_';
    // Includes the seal, up to 1,000 selection positions (1–1,000) and their ordered results.
    public const MAX_BYTES=16384;
    private const OUTCOMES=['accepted','rejected','uncertain','blocked','stopped'];
    private const GROUP_STATES=['pending','waiting',...self::OUTCOMES];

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
            'SELECT option_name,autoload,IF(OCTET_LENGTH(option_value)<='.self::MAX_BYTES.',option_value,NULL) AS record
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
        if ($result['status']==='dispatch') {
            return array_intersect_key($result,array_flip(['started','finished','status','results','state','scheduled','due','attempts','reason']));
        }
        if ($result['status']==='group') {
            return array_intersect_key($result,array_flip(['started','finished','status','results']));
        }
        return ['status'=>$result['status'],'started'=>$result['started'],'finished'=>$result['finished']];
    }

    private static function decode($db,array $receipt,array $raw): ?array
    {
        $key=self::PREFIX.$receipt['campaign'];
        if ($raw['option_name']!==$key || $raw['autoload']!=='no' || !is_string($raw['record'])
            || strlen($raw['record'])>self::MAX_BYTES) { return null; }
        $row=json_decode(substr($raw['record'],65),true,4);
        if (!is_array($row) || !isset($row['status'])) { return null; }
        if ($row['status']==='dispatch') {
            return hash_equals(self::seal($db,$receipt,$row),$raw['record']) && NewsletterDispatch::valid($receipt,$row)
                ? $row : null;
        }
        $group=$row['status']==='group';
        $fields=$group ? ['request','positions','actor','started','status','finished','results']
            : ['request','position','actor','started','status','finished'];
        if (array_keys($row)!==$fields || !hash_equals(self::seal($db,$receipt,$row),$raw['record'])
            || !is_string($row['request']) || !Campaigns::validId($row['request'])
            || !is_int($row['actor']) || $row['actor']<1 || !is_int($row['started']) || $row['started']<1
            || !is_int($row['finished'])) { return null; }
        if ($group) { return self::validGroup($receipt,$row) ? $row : null; }
        if (!is_int($row['position']) || $row['position']<1 || $row['position']>$receipt['count']) { return null; }
        return ($row['status']==='pending' ? $row['finished']===0
            : in_array($row['status'],self::OUTCOMES,true) && $row['finished']>=$row['started']) ? $row : null;
    }

    /** First scheduling and immediate sends contend for the same unique mailing key. */
    public static function dispatch($db,array $receipt,array $before,array $next,SuppressionKeys $keys,string $session): bool
    {
        if (!NewsletterDispatch::valid($receipt,$next) || !RehearsalWorker::owns($db,$session)
            || !$keys->ownsLock($session) || !Retirement::safe_table($db,$db->options)
            || strlen(self::seal($db,$receipt,$next))>self::MAX_BYTES
            || self::read($db,$receipt,true)!==$before) { return false; }
        if ($before) {
            foreach (['request','positions','actor','started','status','revision','issuer','scheduled'] as $field) {
                if (($before[$field]??null)!==$next[$field]) { return false; }
            }
            return self::replace($db,$receipt,$before,$next,$keys,$session);
        }
        $guard=$keys->lockCondition($session);
        return $db->query($db->prepare(
            "INSERT INTO %i (option_name,option_value,autoload) SELECT %s,%s,'no' WHERE $guard",
            $db->options,self::PREFIX.$receipt['campaign'],self::seal($db,$receipt,$next)))===1
            && self::read($db,$receipt,true)===$next;
    }

    /** A verified group is an accepted prefix, at most one other result, then untouched readers. */
    private static function validGroup(array $receipt,array $row): bool
    {
        $positions=$row['positions'];
        $results=$row['results'];
        if (!is_array($positions) || !array_is_list($positions) || count($positions)<2 || count($positions)>NewsletterSingle::GROUP_LIMIT
            || !is_array($results) || !array_is_list($results) || count($results)!==count($positions)
            || $results[0]==='waiting') { return false; }
        $seen=[];
        $stopped=false;
        foreach ($positions as $index=>$position) {
            if (!is_int($position) || $position<1 || $position>$receipt['count'] || isset($seen[$position])) { return false; }
            $seen[$position]=true;
            $status=$results[$index];
            if (($stopped && $status!=='waiting')
                || !in_array($status,self::GROUP_STATES,true)) { return false; }
            if ($status!=='accepted') { $stopped=true; }
        }
        return in_array('pending',$results,true) ? $row['finished']===0 : $row['finished']>=$row['started'];
    }

    /** An interrupted or unsuccessful attempt cannot be bypassed by continuing the group. */
    public static function resumable(array $row): bool
    {
        return ($row['status']??null)==='group' && in_array('waiting',$row['results'],true)
            && !array_diff($row['results'],['accepted','waiting']);
    }

    /** Only the first waiting position can consume a slot. The caller holds the reservation transaction. */
    public static function reserveGroup($db,array $receipt,array $before,array $pending,SuppressionKeys $keys,string $session): bool
    {
        if ($pending['status']!=='group' || !self::validGroup($receipt,$pending)
            || self::read($db,$receipt,true)!==$before) { return false; }
        $guard=$keys->lockCondition($session);
        if (!$before) {
            if ($pending['results'][0]!=='pending') { return false; }
            return $db->query($db->prepare(
                "INSERT INTO %i (option_name,option_value,autoload) SELECT %s,%s,'no' WHERE $guard",
                $db->options,self::PREFIX.$receipt['campaign'],self::seal($db,$receipt,$pending)))===1
                && self::read($db,$receipt,true)===$pending;
        }
        if (!self::resumable($before)) { return false; }
        $expected=$before;
        $expected['results'][array_search('waiting',$before['results'],true)]='pending';
        $expected['finished']=0;
        return $pending===$expected && self::replace($db,$receipt,$before,$pending,$keys,$session);
    }

    /** Compare the entire signed row so competing requests cannot overwrite another outcome. */
    private static function replace($db,array $receipt,array $before,array $after,SuppressionKeys $keys,string $session): bool
    {
        $guard=$keys->lockCondition($session);
        return $db->query($db->prepare("UPDATE %i SET option_value=%s WHERE option_name=%s AND autoload='no'
            AND BINARY option_value=%s AND $guard",$db->options,self::seal($db,$receipt,$after),
            self::PREFIX.$receipt['campaign'],self::seal($db,$receipt,$before)))===1
            && self::read($db,$receipt)===$after;
    }

    public static function finishGroup($db,array $receipt,array $pending,string $result,
        SuppressionKeys $keys,string $session): ?array
    {
        if (!in_array($result,self::OUTCOMES,true) || $pending['status']!=='group'
            || !self::validGroup($receipt,$pending) || !Retirement::safe_table($db,$db->options)) { return null; }
        $index=array_search('pending',$pending['results'],true);
        if ($index===false) { return null; }
        $done=$pending;
        $done['results'][$index]=$result;
        $done['finished']=max($pending['started'],time());
        return self::replace($db,$receipt,$pending,$done,$keys,$session) ? $done : null;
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
        return self::replace($db,$receipt,$pending,$done,$keys,$session);
    }

    /** Include every intent and outcome in a protected restore, with no change to older empty holds. */
    public static function proof($db): ?string
    {
        $hash=hash_init('sha256');
        $after='';
        do {
            $rows=$db->get_results($db->prepare(
                'SELECT option_name,autoload,IF(OCTET_LENGTH(option_value)<='.self::MAX_BYTES.',option_value,NULL) AS record
                 FROM %i WHERE option_name LIKE %s AND option_name>%s ORDER BY option_name LIMIT 128',
                $db->options,$db->esc_like(self::PREFIX).'%',$after),ARRAY_A);
            if ($db->last_error!=='' || !is_array($rows)) { return null; }
            foreach ($rows as $row) {
                $after=$row['option_name'];
                if (!str_starts_with($after,self::PREFIX) || !Campaigns::validId(substr($after,strlen(self::PREFIX)))
                    || $row['autoload']!=='no' || !is_string($row['record'])
                    || strlen($row['record'])>self::MAX_BYTES) { return null; }
                hash_update($hash,serialize($row));
            }
        } while (count($rows)===128);
        return $after==='' ? '' : hash_final($hash);
    }
}
