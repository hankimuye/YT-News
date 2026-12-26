<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/** Current real list memberships grouped by mailbox for review, explicit capture and consent checks. */
final class SubscriberReview
{
    public const PAGE_SIZE = 25;
    private array $people = [];
    private array $addresses = [];
    private array $proofs = [];
    private string $key;
    private OptIn $optIn;
    private string $now;

    public function __construct(private $db, private array $notices, string $campaign, private ?array $checking=null)
    {
        $this->key = hash_hmac('sha256',"yt-news:subscriber-proof:v1\0".$campaign,wp_salt('auth'),true);
        $this->optIn = new OptIn($db);
        $this->now = gmdate('Y-m-d H:i:s');
    }

    public static function allowed(): bool
    {
        return Campaigns::canPrepare() && Access::can(Access::AUDIENCE) && Access::can(Access::CONSENT);
    }

    /** Fetch at most one row per selected list and one global row per subscriber, regardless of history. */
    private function evidence(array $ids): ?array
    {
        $db = $this->db;
        $table = $db->prefix . 'yt_news_local_consent';
        $lists = array_keys($this->notices);
        $scopes = implode(',', array_fill(0, count($lists), '%d'));
        $people = implode(',', array_fill(0, count($ids), '%s'));
        $sql = "SELECT h.*,i.state AS intent,i.created_at AS requested,i.expires_at,i.actor_id AS requester,
                   d.state AS transport,d.ref_id AS sent_for,d.actor_id AS sender,d.digest AS delivery_proof,
                   g.state AS grant_state,g.ref_id AS granted_for,g.digest,g.created_at AS confirmed_at
            FROM (
                SELECT e.subscriber_id, CASE WHEN e.list_id IN ($scopes) THEN e.list_id ELSE 0 END AS scope_id,
                    MAX(e.source<>'double_opt_in' OR e.generation<>0 OR e.kind NOT IN
                        ('withdraw_all','withdraw','intent','dispatch','grant')) AS unresolved,
                    MAX(e.kind='withdraw_all') AS site_stop, MAX(e.kind='withdraw') AS list_stop,
                    MAX(e.kind='grant' AND e.version<>l.purpose_version) AS old_notice,
                    SUM(e.kind='grant' AND e.version=l.purpose_version) AS grants,
                    MAX(CASE WHEN e.version=l.purpose_version AND e.kind='intent' THEN e.id END) AS request_id,
                    MAX(CASE WHEN e.version=l.purpose_version AND e.kind='dispatch' THEN e.id END) AS dispatch_id,
                    MAX(CASE WHEN e.version=l.purpose_version AND e.kind='grant' THEN e.id END) AS grant_id
                FROM %i e LEFT JOIN %i l ON l.id=e.list_id
                WHERE e.subscriber_id IN ($people) AND (e.list_id IN (0,$scopes) OR e.source<>'double_opt_in'
                    OR e.kind IN ('withdraw_all','hold','withdrawal'))
                GROUP BY e.subscriber_id,scope_id
            ) h
            LEFT JOIN %i i ON i.id=h.request_id
            LEFT JOIN %i d ON d.id=h.dispatch_id
            LEFT JOIN %i g ON g.id=h.grant_id";
        $rows = $db->get_results($db->prepare($sql, [
            ...$lists, $table, $db->prefix.'yt_news_lists', ...$ids, ...$lists, $table, $table, $table,
        ]), ARRAY_A);
        if (!is_array($rows) || $db->last_error!=='') { return null; }
        $out = [];
        foreach ($rows as $row) {
            $id = $row['subscriber_id'];
            $scope = (int)$row['scope_id'];
            if (isset($out[$id][$scope])) { return null; }
            $out[$id][$scope] = $row;
        }
        return $out;
    }

    /** An administrative association stays pending even after double opt-in. Check the actual proof chain. */
    private function reason(array $member, array $history, bool $blocked): string
    {
        $list = (int)$member['list_id'];
        $global = $history[0] ?? [];
        $e = $history[$list] ?? [];
        if (!empty($global['site_stop']) || !empty($e['site_stop'])) { return 'withdrawn_all'; }
        if ($blocked || $member['status']==='suppressed') { return 'blocked'; }
        if (!empty($e['list_stop'])) { return 'withdrawn'; }
        if ($member['association']==='removed') { return 'removed'; }
        if ($member['status']==='review') { return 'review'; }
        if ($member['status']!=='unverified' || $member['association']!=='pending'
            || $global || !empty($e['unresolved']) || !NewsletterProfile::mailAddress($member['email'])) {
            return 'invalid';
        }
        if (!$e || (!$e['request_id'] && !$e['grant_id'] && !$e['dispatch_id'])) {
            return !empty($e['old_notice']) ? 'changed' : 'unconfirmed';
        }
        // Form submissions create a staged request only. No token or grant exists at this point.
        if (!$e['grant_id'] && $e['request_id'] && $e['sent_for']===$e['request_id']
            && $e['dispatch_id']>$e['request_id'] && (string)$e['requester']==='0' && (string)$e['sender']==='0'
            && $e['requested']<=$this->now && $e['expires_at']>$e['requested']
            && in_array($e['intent'],['queued','expired'],true) && $e['transport']===$e['intent']) {
            return $e['intent']==='expired' || $e['expires_at']<=$this->now ? 'expired' : 'pending';
        }
        // An automatic attempt has no admin actor. Verify the signed delivery
        // before checking the separate, recipient-confirmed grant below.
        $automatic=(string)$e['requester']==='0' && $this->optIn->matchesAutomatic(
            $member['id'],$list,(int)$this->notices[$list]['version'],(int)$e['request_id'],(string)($e['delivery_proof']??''));
        if (!$e['request_id'] || $e['sent_for']!==$e['request_id'] || $e['dispatch_id']<=$e['request_id']
            || (!$automatic && (int)$e['requester']<1) || $e['sender']!==$e['requester'] || !$e['expires_at']
            || $e['requested']>$this->now || $e['expires_at']<=$e['requested']) { return 'invalid'; }
        if (in_array($e['transport'], ['blocked','rejected'], true)) { return 'failed'; }
        if (!in_array($e['transport'], ['accepted','sending','uncertain'], true)) { return 'invalid'; }
        if (!$e['grant_id']) {
            if ($e['intent']==='expired' || $e['expires_at']<=$this->now) { return 'expired'; }
            return $e['intent']==='pending' ? 'pending' : 'invalid';
        }
        if ((int)$e['grants']!==1 || $e['grant_state']!=='recorded' || $e['intent']!=='consumed'
            || $e['granted_for']!==$e['request_id'] || $e['grant_id']<=$e['dispatch_id']
            || $e['confirmed_at']<$e['requested'] || $e['confirmed_at']>=$e['expires_at']
            || $e['confirmed_at']>$this->now
            || !$this->optIn->matchesNotice($member['id'],(int)$e['request_id'],$this->notices[$list],$e['digest'])) {
            return 'invalid';
        }
        return 'confirmed';
    }

    /** The caller supplies ordered membership pages from the same read transaction, with the marker lock held. */
    public function consume(array $rows, SuppressionKeys $keys, bool $verifyEmpty=false): bool
    {
        $emails = [];
        foreach ($rows as $m) {
            $id = $m['subscriber_id'];
            if (!Subscribers::valid_id($id) || $id!==$m['id'] || !isset($this->notices[(int)$m['list_id']])) {
                return false;
            }
            if ($m['status']==='erased' || Subscribers::isTestAddress($m['email'])) { continue; }
            $email = $m['email'];
            $folded = hash('sha256', strtolower($email));
            if (Subscribers::canonical($email)!==$email || !hash_equals(hash('sha256',$email),$m['canonical_key'])
                || !hash_equals($folded,$m['folded_key']) || ($this->addresses[$folded]??$id)!==$id) {
                return false;
            }
            $this->addresses[$folded] = $id;
            $emails[$id] = $email;
        }
        // blockedBatch already checks the marker state when there are addresses.
        if (!$emails) { return !$verifyEmpty || in_array($keys->status(),['ready','uninitialized'],true); }
        $blocked = $keys->blockedBatch($emails);
        $history = $this->evidence(array_keys($emails));
        if ($blocked===null || $history===null) { return false; }
        foreach ($rows as $m) {
            $id = $m['subscriber_id'];
            if (!isset($emails[$id])) { continue; }
            $list = (int)$m['list_id'];
            if (isset($this->people[$id]['reasons'][$list])) { return false; }
            $this->people[$id] ??= ['email'=>$emails[$id], 'eligible'=>false, 'reasons'=>[]];
            $reason = $this->reason($m, $history[$id]??[], isset($blocked[$id]));
            $this->people[$id]['reasons'][$list] = $reason;
            if ($reason!=='confirmed') { continue; }
            $this->people[$id]['eligible']=true;
            // Keep counting a large review. Only build proofs for a savable group or for the original selection.
            if ($this->checking!==null ? !isset($this->checking[$id])
                : (!isset($this->proofs[$id]) && count($this->proofs)>=CampaignAudiencePlan::MAX_RECIPIENTS)) {
                continue;
            }
            $grant=$history[$id][$list];
            $input=[$id,$list,$grant['request_id'],$grant['dispatch_id'],$grant['grant_id'],$grant['digest'],$grant['confirmed_at']];
            $this->proofs[$id][$list]=hash_hmac('sha256',json_encode($input,JSON_THROW_ON_ERROR),$this->key);
        }
        return count($this->people)<=Subscribers::MAX_SUBSCRIBERS;
    }

    /** Resolve each exact identity and its independently confirmed list origins in stable order. */
    private function recipient(string $id): array
    {
        $email=$this->people[$id]['email'];
        $origins=[];
        foreach ($this->proofs[$id] as $list=>$proof) {
            $origins[]=['list'=>$list, 'version'=>$this->notices[$list]['version'], 'generation'=>0, 'proof'=>$proof];
        }
        return ['id'=>$id, 'address'=>hash_hmac('sha256',"exact\0".$email,$this->key),
            'folded'=>hash_hmac('sha256',"folded\0".strtolower($email),$this->key), 'origins'=>$origins];
    }

    /** The review filter and pagination never narrow the saved group. No excluded identities are stored. */
    public function plan(array $parent, array $lists, array $counts): ?array
    {
        if (!$counts['unique'] || $counts['unique']>CampaignAudiencePlan::MAX_RECIPIENTS) { return null; }
        $rows=[];
        foreach ($this->proofs as $id=>$proofs) {
            $person=$this->recipient($id);
            foreach ($person['origins'] as $origin) {
                $rows[]=['id'=>$id,'list'=>$origin['list'],'eligible'=>true,'address'=>$person['address'],
                    'folded'=>$person['folded'],'generation'=>0,'proof'=>$origin['proof']];
            }
        }
        $plan=CampaignAudiencePlan::build($parent['id'],$parent['artifact_digest'],$parent['artifact_hash'],
            $parent['route_intent'],$lists,$rows,str_repeat('0',64),$counts['selected']-count($rows));
        if (!$plan || $plan['counts']['unique']!==$counts['unique']) { return null; }
        $plan['mode']=CampaignAudiencePlan::SUBSCRIBERS;
        $plan['source_fence']=CampaignAudiencePlan::seal($plan);
        return $plan;
    }

    /** Never substitute a later join for a lost recipient, even if the totals still agree. */
    public function compare(array $saved, array $lists, int $eligible): array
    {
        $remaining=$changed=0;
        foreach ($saved['recipients'] as $person) {
            $id=$person['id'];
            if (empty($this->proofs[$id])) { continue; }
            $current=$this->recipient($id);
            if (!hash_equals($person['address'],$current['address'])) { continue; }
            $remaining++;
            if ($current['origins']!==$person['origins']) { $changed++; }
        }
        $removed=$saved['counts']['unique']-$remaining;
        $added=$eligible-$remaining;
        $listsChanged=$lists!==$saved['lists'];
        $unchanged=!$removed && !$added && !$changed && !$listsChanged;
        return compact('unchanged','remaining','removed','added','changed','listsChanged');
    }

    /**
     * The bit positions follow the approved list order. Match the exact mailbox and grant,
     * so a later permission, another identity or a changed purpose cannot fill a gap.
     */
    public function queueMasks(array $plan,array $lists): array
    {
        $current=array_column($lists,null,'id');
        $positions=[];
        foreach ($plan['lists'] as $index=>$list) {
            if (($current[$list['id']]??null)===$list) { $positions[$list['id']]=1<<$index; }
        }
        $masks=[];
        foreach ($plan['recipients'] as $index=>$person) {
            $id=$person['id'];
            $mask=0;
            if (isset($this->proofs[$id])) {
                $now=$this->recipient($id);
                if (hash_equals($person['address'],$now['address']) && hash_equals($person['folded'],$now['folded'])) {
                    foreach ($person['origins'] as $origin) {
                        if (in_array($origin,$now['origins'],true)) { $mask|=$positions[$origin['list']]??0; }
                    }
                }
            }
            $masks[$index+1]=$mask;
        }
        return $masks;
    }

    /** Build both alternatives from the remaining original grants for the local recorder. */
    public function simulationCopy(#[\SensitiveParameter] array $person,array $lists,int $mask,
        EmailArtifact $mail,array $route,NewsletterLinks $issuer): ?NewsletterMessage
    {
        $id=$person['id'];
        $titles=[];
        foreach ($lists as $position=>$list) {
            if (($mask & (1<<$position))===0) { continue; }
            $key=$list['id'];
            if (!isset($this->proofs[$id][$key])) { return null; }
            $titles[$key]=$this->notices[$key]['title'];
        }
        if (!$titles || !($links=$issuer($id,$titles))) { return null; }
        return NewsletterMessage::prepare($mail,$this->people[$id]['email'],$route,$links,$id,$issuer,$titles);
    }

    /** Only consume after compare() has matched every saved address and every grant. */
    public function messageRecipients(): \Generator
    {
        foreach ($this->proofs as $id=>$grants) {
            $titles=[];
            foreach ($grants as $list=>$_proof) { $titles[$list]=$this->notices[$list]['title']; }
            yield $id=>[$this->people[$id]['email'],$titles];
        }
    }

    /** Count people once, retain all list outcomes on a matching row and only return the requested page. */
    public function result(string $filter, int $page): array
    {
        $counts = ['unique'=>0,'excluded'=>0,'duplicates'=>0,'selected'=>0];
        $display = [];
        foreach ($this->people as $person) {
            $counts['selected'] += count($person['reasons']);
            $confirmed = count(array_keys($person['reasons'], 'confirmed', true));
            $counts[$confirmed ? 'unique' : 'excluded']++;
            $counts['duplicates'] += max(0, $confirmed-1);
            if ($filter==='all' || $person['eligible']===($filter==='eligible')) { $display[] = $person; }
        }
        usort($display, static fn($a,$b)=>strcasecmp($a['email'],$b['email']));
        $pages = max(1, (int)ceil(count($display)/self::PAGE_SIZE));
        $page = min($pages, $page);
        return ['counts'=>$counts, 'page'=>$page, 'pages'=>$pages, 'filter'=>$filter,
            'over_limit'=>$counts['unique']>CampaignAudiencePlan::MAX_RECIPIENTS,
            'lists'=>array_column($this->notices,'title','list'),
            'rows'=>array_slice($display, ($page-1)*self::PAGE_SIZE, self::PAGE_SIZE)];
    }
}
