<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/** Whole test-site reset. Only an administrator can attest that every audience is fictional. */
final class AlphaReset
{
    // Exact plugin-owned stores in deletion order. Never truncate or recycle a list ID.
    private const ORDER = [
        'newsletter_queue'=>'campaign_id,ordinal', 'rehearsal_queue'=>'campaign_id,generation',
        'newsletter_approvals'=>'campaign_id', 'rehearsal_approvals'=>'campaign_id',
        'audience_snapshots'=>'id', 'campaigns'=>'id', 'privacy_requests'=>'id',
        'consent_test'=>'subscriber_id,list_id,version', 'legacy_fixture'=>'id', 'local_consent'=>'id',
        'memberships'=>'subscriber_id,list_id', 'subscribers'=>'id', 'purposes'=>'list_id,version',
        'lists'=>'id', 'privacy_audit'=>'id',
    ];
    private const OPTIONS = [
        'yt_news_marker_review_v1', 'yt_news_expiry_housekeeping_last',
        'yt_news_rehearsal_heartbeat', 'yt_news_newsletter_worker_v1',
    ];
    private array $options=[], $drafts=[], $meta=[], $sizes=[];
    private string $error='reset_blocked';
    private \HashContext $hash;

    private function __construct(private $db,private SuppressionKeys $keys,private string $session,private bool $write)
    {
        $this->hash=hash_init('sha256',HASH_HMAC,wp_salt('nonce'));
        hash_update($this->hash,serialize(['yt_news_alpha_reset_v1',DB_NAME,$db->prefix,home_url('/'),
            get_current_blog_id(),get_current_user_id(),wp_get_session_token()]));
    }

    public static function preview(): array|\WP_Error
    {
        return self::run(null);
    }

    public static function apply(string $stamp,bool $ack,string $phrase): array|\WP_Error
    {
        if (!$ack || $phrase!=='RESET YT NEWS' || !CampaignAudiencePlan::hex($stamp)) {
            return new \WP_Error('reset_confirmation');
        }
        return self::run($stamp);
    }

    private static function run(?string $stamp): array|\WP_Error
    {
        global $wpdb;
        if (!AlphaCleanup::allowed() || !Access::can(Access::OPERATE) || !Access::can(Access::PREPARE)) {
            return new \WP_Error('reset_blocked');
        }
        $result=new \WP_Error('reset_busy');
        RehearsalWorker::forNewsletter($wpdb,static function(string $session) use ($wpdb,$stamp,&$result): bool {
            $keys=new SuppressionKeys($wpdb);
            if (!$keys->acquire()) { return false; }
            try {
                $service=new self($wpdb,$keys,$session,$stamp!==null);
                $result=$service->transaction($stamp);
                return true;
            } finally { $keys->release(); }
        });
        return $result;
    }

    private function guard(): void
    {
        if (!$this->keys->ownsLock($this->session) || !RehearsalWorker::owns($this->db,$this->session)
            || !RestoreGuard::openForQueue($this->db,$this->keys,$this->session)) {
            throw new \RuntimeException();
        }
        $holds=RetentionHold::subjects($this->db);
        if (!RetentionHold::permits_removal($this->db) || $holds['state']!=='ready' || $holds['ids']) {
            $this->error='reset_hold';
            throw new \RuntimeException();
        }
    }

    private function transaction(?string $stamp): array|\WP_Error
    {
        $db=$this->db;
        $started=$committing=false;
        try {
            $this->guard();
            if ($db->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ')===false
                || $db->query('START TRANSACTION')===false) { throw new \RuntimeException(); }
            $started=true;
            $tables=AlphaCleanup::inventoryTables($db,$this->write,true);
            // SuppressionKeys::status searches subscriber rows. A lists-only installation
            // has no subscriber table yet and must have no dependent audience stores.
            if (isset($tables['subscribers'])) {
                if (!in_array($this->keys->status(),['ready','uninitialized'],true)) { throw new \RuntimeException(); }
            } elseif (get_option(SuppressionKeys::STATE,[])!==[] || array_intersect(array_keys($tables),
                ['purposes','privacy_requests','local_consent','legacy_fixture','consent_test','audience_snapshots'])) {
                throw new \RuntimeException();
            }
            // Keep admission windows, setup state, transport credentials and keys intact.
            unset($tables['request_budget']);
            if (array_diff_key($tables,self::ORDER)) { throw new \RuntimeException(); }
            hash_update($this->hash,serialize($tables));
            $counts=$this->inventory($tables);
            $current=hash_final($this->hash);
            $this->guard();
            if ($stamp===null) { return ['stamp'=>$current,'counts'=>$counts]; }
            if (!hash_equals($current,$stamp)) { return new \WP_Error('reset_changed'); }
            if (!array_sum($counts)) { return new \WP_Error('reset_empty'); }

            $this->error='reset_failed';
            $removed=$this->remove($tables);
            $this->guard();
            if (isset($tables['privacy_audit']) && !AuditTrail::record_reset($db,$removed,$this->session)) {
                throw new \RuntimeException();
            }
            $this->guard();
            $committing=true;
            if ($db->query('COMMIT')===false || !$this->keys->ownsLock($this->session)) {
                return new \WP_Error('reset_uncertain');
            }
            $started=false;
            return $counts;
        } catch (\Throwable) {
            return new \WP_Error($committing?'reset_uncertain':$this->error);
        } finally {
            if ($started) { $db->query('ROLLBACK'); }
            if ($committing) {
                foreach ($this->drafts as $id) {
                    wp_cache_delete($id,'post_meta');
                    wp_cache_delete($id,'posts');
                }
                if ($this->drafts) { wp_cache_set_posts_last_changed(); }
                foreach ($this->options as $name) { wp_cache_delete($name,'options'); }
                if ($this->options) { wp_cache_delete('alloptions','options'); wp_cache_delete('notoptions','options'); }
            }
        }
    }

    /** Bind the ordered contents to this review. A same-count change must also invalidate it. */
    private function rows(string $sql): array
    {
        $rows=$this->db->get_results($sql.($this->write?' FOR UPDATE':''),ARRAY_A);
        if (!is_array($rows) || $this->db->last_error!=='') { throw new \RuntimeException(); }
        hash_update($this->hash,serialize($rows));
        return $rows;
    }

    private function inventory(array $tables): array
    {
        $counts=['lists'=>0,'subscribers'=>0,'campaigns'=>0,'drafts'=>0,'history'=>0];
        $recent=gmdate('Y-m-d H:i:s',time()-HOUR_IN_SECONDS);
        $onlyReset=false;
        foreach (self::ORDER as $key=>$order) {
            if (!isset($tables[$key])) { continue; }
            $batch=in_array($key,['campaigns','audience_snapshots'],true)?2:250;
            $size=0;
            do {
                $rows=$this->rows($this->db->prepare("SELECT * FROM %i ORDER BY $order LIMIT %d OFFSET %d",
                    $tables[$key],$batch,$size));
                $size+=count($rows);
                if ($size>Recovery::ROW_LIMIT) { throw new \RuntimeException(); }
                foreach ($rows as $row) {
                    if ($key==='local_consent' && $row['kind']==='dispatch' && $row['state']==='sending') {
                        $this->error='reset_running';
                        throw new \RuntimeException();
                    }
                    if ($key==='rehearsal_queue' && $row['occurred_at']>$recent
                        && ((int)$row['units']>0 || in_array($row['action'],['run','tick','interrupt'],true))) {
                        $this->error='reset_recent';
                        throw new \RuntimeException();
                    }
                    if ($key==='privacy_audit') { $onlyReset=$size===1 && $row['action']==='fixture_reset'; }
                }
            } while (count($rows)===$batch);
            $this->sizes[$key]=$size;
            $counts[isset($counts[$key])?$key:'history']+=$size;
        }
        $this->drafts();
        $counts['templates']=$this->options();
        $counts['drafts']=count($this->drafts);
        $counts['history']+=count($this->options)-$counts['templates'];
        // A single reset receipt is the clean state of an enabled privacy journal.
        if ($onlyReset && array_sum($counts)===1) { $counts['history']=0; }
        return $counts;
    }

    /** Private draft handles only. Refuse unrelated posts, references and third-party metadata. */
    private function drafts(): void
    {
        $db=$this->db;
        $posts=$this->rows($db->prepare("SELECT * FROM %i WHERE post_type=%s ORDER BY ID LIMIT %d",
            $db->posts,NewsletterDrafts::TYPE,Recovery::ROW_LIMIT+1));
        if (!$posts) { return; }
        if (count($posts)>Recovery::ROW_LIMIT || !Retirement::safe_table($db,$db->posts)
            || !Retirement::safe_table($db,$db->postmeta)) { throw new \RuntimeException(); }
        foreach ($posts as $post) {
            $id=(int)$post['ID'];
            if ($id<1 || (string)$id!==$post['ID'] || $post['post_type']!==NewsletterDrafts::TYPE
                || $post['post_status']!=='private' || $post['post_title']!=='YT News' || $post['post_parent']!=='0'
                || $post['comment_count']!=='0' || $post['post_content']!=='' || $post['post_excerpt']!==''
                || $post['post_content_filtered']!=='' || !str_starts_with($post['post_name'],'yt-news-')
                || $this->rows($db->prepare('SELECT ID FROM %i WHERE post_parent=%d LIMIT 1',$db->posts,$id))
                || $this->rows($db->prepare('SELECT comment_ID FROM %i WHERE comment_post_ID=%d LIMIT 1',$db->comments,$id))
                || $this->rows($db->prepare('SELECT object_id FROM %i WHERE object_id=%d LIMIT 1',$db->term_relationships,$id))) {
                throw new \RuntimeException();
            }
            $meta=$this->rows($db->prepare('SELECT meta_id,meta_key,SHA2(meta_value,256) AS digest
                FROM %i WHERE post_id=%d ORDER BY meta_id LIMIT 2',$db->postmeta,$id));
            if (count($meta)>1 || ($meta && ($meta[0]['meta_key']!=='_yt_news_draft_history_v1'
                || !CampaignAudiencePlan::hex($meta[0]['digest'])))) { throw new \RuntimeException(); }
            if ($meta) { $this->meta[]=$meta[0]['meta_id']; }
            $this->drafts[]=$id;
        }
    }

    /** Retain only verified exact keys for deletion. Count reusable templates separately. */
    private function options(): int
    {
        $db=$this->db;
        $slots=implode(',',array_fill(0,count(self::OPTIONS),'%s'));
        $query=$db->prepare("SELECT option_name,autoload,SHA2(option_value,256) AS digest FROM %i
            WHERE option_name IN ($slots) OR option_name LIKE %s OR option_name LIKE %s
                OR option_name LIKE %s ORDER BY option_name LIMIT %d",
            [$db->options,...self::OPTIONS,$db->esc_like('yt_news_record_name_v1_').'%',
                $db->esc_like(NewsletterSingleRecord::PREFIX).'%',
                $db->esc_like(NewsletterTemplates::PREFIX).'%',Recovery::ROW_LIMIT+1]);
        $rows=$this->rows($query);
        if (!$rows) { return 0; }
        if (!Retirement::safe_table($db,$db->options) || count($rows)>Recovery::ROW_LIMIT) { throw new \RuntimeException(); }
        $foundation=new Foundation($db);
        $campaigns=new Campaigns($db,$foundation);
        $approvals=new NewsletterApprovals($db,$campaigns,new CampaignAudience($db,$foundation,$campaigns));
        $templates=0;
        foreach ($rows as $row) {
            $name=$row['option_name'];
            if (str_starts_with($name,NewsletterTemplates::PREFIX)) {
                $id=substr($name,strlen(NewsletterTemplates::PREFIX));
                if (++$templates>NewsletterTemplates::LIMIT || !NewsletterTemplates::find($id)) {
                    throw new \RuntimeException();
                }
            } elseif (str_starts_with($name,NewsletterSingleRecord::PREFIX)) {
                $id=substr($name,strlen(NewsletterSingleRecord::PREFIX));
                $receipt=$approvals->history($id);
                if (!is_array($receipt) || !($record=NewsletterSingleRecord::read($db,$receipt,$this->write))) {
                    throw new \RuntimeException();
                }
                if ($record['status']==='pending' || in_array('pending',$record['results']??[],true)
                    || ($record['status']==='dispatch' && $record['state']==='queued')) {
                    $this->error='reset_running';
                    throw new \RuntimeException();
                }
            } elseif ($name==='yt_news_newsletter_worker_v1') {
                // A probe UUID reports 'other' for any armed worker, including a different campaign.
                $state=NewsletterWorker::view(wp_generate_uuid4())['state'];
                if (!in_array($state,['idle','paused'],true)) {
                    $this->error=$state==='blocked'?'reset_blocked':'reset_running';
                    throw new \RuntimeException();
                }
            } elseif (!in_array($name,self::OPTIONS,true)
                && (!preg_match('/\Ayt_news_record_name_v1_(campaign|newsletter)_(.+)\z/D',$name,$matches)
                    || !RecordNames::validTarget($matches[1],$matches[2]))) { throw new \RuntimeException(); }
            $this->options[]=$name;
        }
        return $templates;
    }

    private function delete(string $sql,int $expected): int
    {
        $n=$this->db->query($sql.' AND '.$this->keys->lockCondition($this->session));
        if ($n!==$expected || $this->db->last_error!=='') { throw new \RuntimeException(); }
        return $n;
    }

    private function selected(string $table,string $field,array $values,string $where=''): int
    {
        $n=0;
        foreach (array_chunk($values,200) as $chunk) {
            $slots=implode(',',array_fill(0,count($chunk),'%s'));
            $sql=$this->db->prepare("DELETE FROM %i WHERE %i IN ($slots)".$where,$table,$field,...$chunk);
            $n+=$this->delete($sql,count($chunk));
        }
        return $n;
    }

    private function remove(array $tables): int
    {
        $db=$this->db;
        $count=$this->selected($db->options,'option_name',$this->options);
        $count+=$this->selected($db->postmeta,'meta_id',$this->meta," AND meta_key='_yt_news_draft_history_v1'");
        $count+=$this->selected($db->posts,'ID',$this->drafts," AND post_type='yt_news_draft' AND post_status='private'");
        foreach ($this->sizes as $key=>$size) {
            if ($size) { $count+=$this->delete($db->prepare('DELETE FROM %i WHERE 1=1',$tables[$key]),$size); }
        }
        return $count;
    }
}
