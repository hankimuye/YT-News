<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/**
 * One simulation attempt per original reader. The primary key is the fence.
 * The two event ranges are fixed on disk, independent of future limit changes.
 * A reader with an intent but no disposition must never be treated as waiting.
 */
final class NewsletterLedger
{
    public const INTENT=1000;
    public const RESULT=2000;

    private static function event(array $receipt,int $ordinal,string $state,int $mask,string $date,
        string $parent,string $key): array
    {
        $row=[$receipt['campaign'],(string)$ordinal,$state,(string)$mask,$date];
        $row[]=hash_hmac('sha256',serialize([$row,$parent]),$key);
        return $row;
    }

    /**
     * Reproduce the original signatures. When advancing one reader, sign just
     * that position and its events. The manifest always covers the entire queue.
     */
    public static function rows(array $receipt,array $snapshot,?int $position=null): array
    {
        ['masks'=>$masks,'times'=>$times,'completed'=>$completed,'attempts'=>$attempts]=$snapshot;
        ksort($completed,SORT_NUMERIC);
        ksort($attempts,SORT_NUMERIC);
        $keys=$rows=[];
        $salt=wp_salt('auth');
        $site=get_current_blog_id();
        $positions=$position===null ? $masks : [$position=>$masks[$position]];
        foreach ([0=>0]+$positions as $i=>$mask) {
            $date=$times[$i];
            $keys[$date]??=hash_hmac('sha256',serialize(['newsletter-queue-v1',$site,$receipt,$date]),$salt,true);
            $state=$i===0 ? 'paused' : ($completed[$i]??($mask ? 'held' : 'skipped'));
            $rows[$i]=[$receipt['campaign'],(string)$i,$state,(string)$mask,$date];
            if ($i) { $rows[$i][]=hash_hmac('sha256',serialize([$rows[$i],[]]),$keys[$date]); }
        }
        $summary=$completed || count(array_unique($times))>1
            ? ['batch-v1',$masks,array_keys($completed),$times] : $masks;
        if ($attempts) {
            $key=hash_hmac('sha256',serialize(['newsletter-simulation-v1',$site,$receipt]),$salt,true);
            $summary=['attempt-v1',$masks,$completed,$times,$attempts];
            $events=$position===null ? $attempts : array_intersect_key($attempts,$positions);
            foreach ($events as $i=>[$original,$started]) {
                $intent=self::event($receipt,self::INTENT+$i,'intent',$original,$started,'',$key);
                $rows[self::INTENT+$i]=$intent;
                if ($completed[$i]!=='uncertain') {
                    $state=match ($completed[$i]) {
                        'simulated'=>'recorded', 'skipped'=>'cancelled', 'closed'=>'closed',
                    };
                    $rows[self::RESULT+$i]=self::event($receipt,self::RESULT+$i,$state,$masks[$i],$times[$i],$intent[5],$key);
                }
            }
            ksort($rows,SORT_NUMERIC);
        }
        $rows[0][]=hash_hmac('sha256',serialize([$rows[0],$summary]),$keys[$times[0]]);
        return $rows;
    }

    /** Reject missing, extra, reordered, cross-mailing and inconsistent event rows. */
    public static function open(array $receipt,array $raw): array|false
    {
        $count=$receipt['count'];
        if ($count>self::INTENT || count($raw)<$count+1) { return false; }
        $max=1<<CampaignAudiencePlan::MAX_LISTS;
        $rows=[];
        foreach ($raw as $row) {
            $ordinal=(int)$row[1];
            if (isset($rows[$ordinal])) { return false; }
            $rows[$ordinal]=$row;
        }
        if (!isset($rows[0])) { return false; }
        $times=[0=>$rows[0][4]];
        $masks=$completed=$attempts=[];
        for ($i=1;$i<=$count;$i++) {
            if (!isset($rows[$i])) { return false; }
            $mask=$masks[$i]=(int)$rows[$i][3];
            $state=$rows[$i][2];
            $date=$times[$i]=$rows[$i][4];
            if ($mask<0 || $mask>=$max || $date<$receipt['date'] || $date>$times[0]) { return false; }
            $intent=$rows[self::INTENT+$i]??null;
            if ($intent) {
                $original=(int)$intent[3];
                if ($original<1 || $original>=$max || ($mask & $original)!==$mask
                    || $intent[4]<$receipt['date'] || $intent[4]>$date
                    || !in_array($state,['simulated','uncertain','closed','skipped'],true)
                    || (($state==='skipped')!==($mask===0))
                    || ($state==='uncertain' && ($intent[4]!==$date || $original!==$mask))) { return false; }
                $attempts[$i]=[$original,$intent[4]];
                $completed[$i]=$state;
            } elseif ($state==='simulated' && $mask) {
                // Older simulations remain history. Never manufacture a handoff for them.
                $completed[$i]=$state;
            }
        }
        $snapshot=compact('masks','times','completed','attempts');
        if ($rows!==self::rows($receipt,$snapshot)) { return false; }
        $snapshot['revision']=self::revision($rows);
        return $snapshot;
    }

    public static function revision(array $rows): string
    {
        return hash('sha256','queue-form-v1|'.$rows[0][5]);
    }
}

/**
 * Request-local sink only. Accept one private copy per committed intent.
 * No WordPress actions, transport, destination logs or persistent message data.
 */
final class NewsletterSimulation
{
    private array $seen=[];

    public function record(string $intent,#[\SensitiveParameter] NewsletterMessage $message): bool
    {
        if (!CampaignAudiencePlan::hex($intent) || isset($this->seen[$intent])
            || $message->to==='' || $message->html==='' || $message->text==='') { return false; }
        $this->seen[$intent]=true;
        return true;
    }
}
