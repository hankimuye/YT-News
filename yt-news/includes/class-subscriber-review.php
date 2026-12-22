<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/** Current real list memberships grouped by mailbox for a private, read-only admin review. */
final class SubscriberReview
{
    public const PAGE_SIZE = 25;
    private array $people = [];
    private array $addresses = [];
    private OptIn $optIn;
    private string $now;

    public function __construct(private $db, private array $notices)
    {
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
                   d.state AS transport,d.ref_id AS sent_for,d.actor_id AS sender,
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
        if (!$e['request_id'] || $e['sent_for']!==$e['request_id'] || $e['dispatch_id']<=$e['request_id']
            || (int)$e['requester']<1 || $e['sender']!==$e['requester'] || !$e['expires_at']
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
    public function consume(array $rows, SuppressionKeys $keys): bool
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
        if (!$emails) { return true; }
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
            if ($reason==='confirmed') { $this->people[$id]['eligible'] = true; }
        }
        return count($this->people)<=Subscribers::MAX_SUBSCRIBERS;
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
