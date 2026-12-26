<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/** Read-only inventory. The caller owns the worker/marker locks, transaction and explicit selections. */
final class AlphaCleanupMailings
{
    private \HashContext $hash;
    private array $out = [
        'campaigns'=>[], 'drafts'=>[], 'blocked'=>0, 'lists'=>[], 'people'=>[], 'parents'=>[],
        'metadata'=>[], 'options'=>[],
        'counts'=>['campaigns'=>[], 'rehearsal_approvals'=>[], 'rehearsal_queue'=>[], 'audience_snapshots'=>[]],
    ];

    private function __construct(private $db, private array $tables, private bool $lock)
    {
        $this->hash = hash_init('sha256');
    }

    public static function inspect($db, array $tables, bool $lock): array
    {
        $scan = new self($db, $tables, $lock);
        $scan->mailings();
        $scan->drafts();
        foreach (['lists','people'] as $map) {
            foreach ($scan->out[$map] as $key=>$ids) { $scan->out[$map][$key] = array_keys($ids); }
        }
        hash_update($scan->hash, serialize($scan->out));
        return $scan->out + ['stamp'=>hash_final($scan->hash)];
    }

    /** Bind the exact ordered rows, never the SQL text or whether it was a locking read. */
    private function rows(string $sql, mixed ...$args): array
    {
        $query = $this->db->prepare($sql, ...$args);
        if (!$query) { throw new \RuntimeException('mailing_query'); }
        $rows = $this->db->get_results($query . ($this->lock ? ' FOR UPDATE' : ''), ARRAY_A);
        if (!is_array($rows) || $this->db->last_error !== '') { throw new \RuntimeException('mailing_read'); }
        hash_update($this->hash, serialize($rows));
        return $rows;
    }

    /** Never load the entire set of rendered messages or recipient payloads into PHP. */
    private function stream(string $sql, string $table, int $batch): \Generator
    {
        for ($offset=0; ; $offset+=$batch) {
            $rows = $this->rows($sql . ' LIMIT %d OFFSET %d', $table, $batch, $offset);
            if ($offset + count($rows) > Recovery::ROW_LIMIT) { throw new \RuntimeException('mailing_limit'); }
            yield from $rows;
            if (count($rows) < $batch) { return; }
        }
    }

    private function label(string $kind, string $id, string $fallback): ?string
    {
        $key = 'yt_news_record_name_v1_' . $kind . '_' . $id;
        $rows = $this->rows('SELECT option_name,autoload,IF(OCTET_LENGTH(option_value)<=4096,option_value,NULL) AS raw
            FROM %i WHERE option_name=%s', $this->db->options, $key);
        if (!$rows) { return $fallback; }
        $label = RecordNames::read($kind, $id, $fallback);
        $record = json_decode((string)$rows[0]['raw'], true, 4);
        if (count($rows)!==1 || $rows[0]['option_name']!==$key || $rows[0]['autoload']!=='no'
            || ($record['key']??null)!==$key || !Campaigns::validId($label['version'])
            || ($record['version']??null)!==$label['version'] || ($record['name']??null)!==$label['name']) { return null; }
        $this->out['options'][$key] = [$kind==='campaign' ? 'campaigns' : 'drafts', $id];
        return $label['name'];
    }

    private function mailings(): void
    {
        $db = $this->db;
        $t = $this->tables;
        // The parent already verified presence, audience storage and the site-wide recovery hold.
        if (isset($t['campaigns']) && !(new Campaigns($db,new Foundation($db)))->readiness()) {
            throw new \RuntimeException('mailing_schema');
        }
        foreach (['newsletter_approvals'=>new CampaignApprovalStorage($db,true),
            'newsletter_queue'=>new NewsletterQueueStorage($db), 'rehearsal_approvals'=>new CampaignApprovalStorage($db),
            'rehearsal_queue'=>new RehearsalStorage($db)] as $key=>$storage) {
            if (isset($t[$key]) && !$storage->ready()) { throw new \RuntimeException('mailing_schema'); }
        }

        $candidates = $blocked = $fixtures = [];
        if (isset($t['campaigns'])) {
            foreach ($this->stream('SELECT id,state,draft_id,draft_revision,artifact_digest,artifact_hash,subject,route_intent,
                created_by,created_at,IF(OCTET_LENGTH(artifact)<='.CampaignArtifact::MAX_PAYLOAD.',artifact,NULL) AS artifact FROM %i ORDER BY id',
                $t['campaigns'], 4) as $row) {
                $id = $row['id'];
                $draft = (int)$row['draft_id'];
                if (!Campaigns::validId($id) || $draft<1 || (string)$draft!==(string)$row['draft_id']) {
                    throw new \RuntimeException('mailing_identity');
                }
                $this->out['parents'][$draft][] = $id;
                foreach (array_keys($this->out['counts']) as $key) { $this->out['counts'][$key][$id] = (int)($key==='campaigns'); }
                $a = is_string($row['artifact']) ? CampaignArtifact::open($row['artifact'],$row['artifact_digest']) : null;
                if (!$a || $row['state']!=='draft' || $a->draft!==$draft || $a->revision!==(int)$row['draft_revision']
                    || $a->profile['subject']!==$row['subject'] || !in_array($row['route_intent'],['wordpress','smtp'],true)
                    || hash('sha256',$row['artifact'])!==$row['artifact_hash']) { $blocked[$id] = true; }
                unset($row['artifact']);
                $candidates[$id] = $row;
            }
        }

        // Every selection, including real and redacted ones, can prevent deletion of a list or person.
        if (isset($t['audience_snapshots'])) {
            $references = 0;
            foreach ($this->stream('SELECT id,campaign_id,digest,created_at,created_by,
                IF(OCTET_LENGTH(payload)<='.CampaignAudiencePlan::MAX_PAYLOAD.',payload,NULL) AS payload FROM %i ORDER BY id',
                $t['audience_snapshots'], 2) as $row) {
                $id = $row['campaign_id'];
                $parent = $candidates[$id]??null;
                $p = is_string($row['payload']) ? CampaignAudiencePlan::open($row['payload'],$row['digest'],true) : null;
                if (!$p || !$parent || $p['campaign']!==$id || !Campaigns::validId($row['id'])) {
                    throw new \RuntimeException('mailing_snapshot');
                }
                ++$this->out['counts']['audience_snapshots'][$id];
                $references += count($p['recipients']) + count($p['lists']);
                if ($references > 100000) { throw new \RuntimeException('mailing_limit'); }
                foreach ($p['lists'] as $list) { $this->out['lists'][$list['id']][$id] = true; }
                foreach ($p['recipients'] as $person) { $this->out['people'][$person['id']][$id] = true; }
                if (!in_array($p['mode'],['fixture-only','fixture-redacted'],true)
                    || $p['artifact']!==$parent['artifact_digest'] || $p['artifact_hash']!==$parent['artifact_hash']
                    || $p['route']!==$parent['route_intent']) { $blocked[$id] = true; }
                else { $fixtures[$row['id']] = $id; }
            }
        }

        foreach ($candidates as $id=>$row) {
            // One durable record covers manual, group and scheduled delivery, even if the outcome is uncertain.
            if (isset($blocked[$id])
                || $this->rows('SELECT option_name FROM %i WHERE option_name=%s', $db->options, NewsletterSingleRecord::PREFIX.$id)
                || (isset($t['newsletter_approvals']) && $this->rows('SELECT campaign_id FROM %i WHERE campaign_id=%s', $t['newsletter_approvals'],$id))
                || (isset($t['newsletter_queue']) && $this->rows('SELECT campaign_id FROM %i WHERE campaign_id=%s LIMIT 1', $t['newsletter_queue'],$id))
                || !$this->inactiveRehearsal($id,$fixtures)) { continue; }
            $name = $this->label('campaign',$id,$row['subject']);
            if ($name!==null) { $this->out['campaigns'][$id] = $name; }
        }
        $this->out['blocked'] += count($candidates) - count($this->out['campaigns']);
    }

    private function inactiveRehearsal(string $id, array $fixtures): bool
    {
        $t = $this->tables;
        $binding = null;
        if (isset($t['rehearsal_approvals'])) {
            $rows = $this->rows('SELECT campaign_id,snapshot_id,request_id,actor_id,approved_at,digest,
                IF(OCTET_LENGTH(payload)<=4096,payload,NULL) AS payload FROM %i WHERE campaign_id=%s', $t['rehearsal_approvals'],$id);
            if ($rows) {
                $row = $rows[0];
                $payload = (string)$row['payload'];
                $decision = json_decode($payload,true,8);
                if (($fixtures[$row['snapshot_id']]??null)!==$id || $row['digest']!==hash('sha256',$payload)
                    || ($decision['mode']??null)!=='local-rehearsal-v1' || ($decision['adapter']??null)!=='disabled-v1'
                    || ($decision['intent']['snapshot']??null)!==$row['snapshot_id']
                    || ($decision['intent']['campaign']??null)!==$id
                    || ($decision['intent']['request_id']??null)!==$row['request_id']
                    || ($decision['actor']??null)!==(int)$row['actor_id'] || ($decision['approved_at']??null)!==$row['approved_at']
                    || !isset($decision['timing']['utc'],$decision['unique']) || CampaignAudiencePlan::encode($decision)!==$payload) { return false; }
                $binding = ['approval'=>$row['digest'],'due'=>$decision['timing']['utc'],'total'=>$decision['unique']];
                $this->out['counts']['rehearsal_approvals'][$id] = 1;
            }
        }
        if (!isset($t['rehearsal_queue'])) { return true; }
        $ledger = new RehearsalLedger($id);
        $cutoff = gmdate('Y-m-d H:i:s',time()-3600);
        do {
            $events = $this->rows('SELECT '.RehearsalBudget::COLUMNS.' FROM %i
                WHERE campaign_id=%s AND generation>=%d ORDER BY generation LIMIT 128',
                $t['rehearsal_queue'],$id,$ledger->generation() ? $ledger->generation()+1 : 0);
            foreach ($events as $event) {
                // A rehearsal doubles as a rolling rate reservation for the first hour.
                if (!$binding || $event['occurred_at']>$cutoff || $ledger->generation()>=Recovery::ROW_LIMIT
                    || !($ledger = $ledger->restore($event))) { return false; }
            }
        } while (count($events)===128);
        $this->out['counts']['rehearsal_queue'][$id] = $ledger->generation();
        return !$ledger->generation() || ($ledger->binding()===$binding
            && in_array($ledger->status(gmdate('Y-m-d H:i:s'))['state'],['complete','stopped'],true));
    }

    private function drafts(): void
    {
        $db = $this->db;
        foreach ($this->stream("SELECT ID,post_type,post_status,post_title,post_name,post_parent,comment_count,post_author,post_modified_gmt,
            OCTET_LENGTH(post_content)+OCTET_LENGTH(post_excerpt)+OCTET_LENGTH(post_content_filtered) AS body_bytes
            FROM %i WHERE post_type='yt_news_draft' ORDER BY ID", $db->posts, 128) as $row) {
            $id = (int)$row['ID'];
            ++$this->out['blocked'];
            if ($id<1 || (string)$id!==(string)$row['ID'] || $row['post_type']!==NewsletterDrafts::TYPE
                || $row['post_status']!=='private' || $row['post_title']!=='YT News' || (string)$row['post_parent']!=='0'
                || (string)$row['comment_count']!=='0' || (string)$row['body_bytes']!=='0'
                || array_diff($this->out['parents'][$id]??[], array_keys($this->out['campaigns']))) { continue; }

            $meta = $this->rows('SELECT meta_id,meta_key,SHA2(meta_value,256) AS digest
                FROM %i WHERE post_id=%d ORDER BY meta_id LIMIT 2', $db->postmeta,$id);
            if (count($meta)!==1 || $meta[0]['meta_key']!=='_yt_news_draft_history_v1'
                || $this->rows('SELECT ID FROM %i WHERE post_parent=%d LIMIT 1',$db->posts,$id)
                || $this->rows('SELECT comment_ID FROM %i WHERE comment_post_ID=%d LIMIT 1',$db->comments,$id)
                || $this->rows('SELECT object_id FROM %i WHERE object_id=%d LIMIT 1',$db->term_relationships,$id)) { continue; }
            $source = NewsletterDrafts::campaignSource($id);
            if (!$source || (string)$source['meta']!==(string)$meta[0]['meta_id']
                || hash('sha256',$source['history'])!==$meta[0]['digest']) { continue; }
            $name = $this->label('newsletter',(string)$id,$source['record']['title']);
            if ($name===null) { continue; }
            $this->out['metadata'][$id] = $source['meta'];
            $this->out['drafts'][$id] = $name;
            --$this->out['blocked'];
        }
    }
}
