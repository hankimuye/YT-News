<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/** Temporary, site-local maintenance. Never reset sequences, delivery history or suppression. */
final class AlphaCleanup
{
    private const ORDER = [
        'subscribers'=>'id', 'lists'=>'id', 'purposes'=>'list_id,version',
        'memberships'=>'subscriber_id,list_id', 'consent_test'=>'subscriber_id,list_id,version',
        'local_consent'=>'id', 'legacy_fixture'=>'id', 'privacy_requests'=>'id',
    ];
    private const MAIL = [
        'campaigns'=>Campaigns::STATE, 'audience_snapshots'=>CampaignAudience::STATE,
        'newsletter_approvals'=>CampaignApprovalStorage::NEWSLETTER_STATE,
        'newsletter_queue'=>NewsletterQueueStorage::STATE,
        'rehearsal_approvals'=>CampaignApprovalStorage::STATE, 'rehearsal_queue'=>RehearsalStorage::STATE,
    ];

    /** A configuration override can disable the tool but cannot enable it on a release build. */
    public static function enabled(): bool
    {
        if (defined('YT_NEWS_ALPHA_CLEANUP') && YT_NEWS_ALPHA_CLEANUP !== true) { return false; }
        $header = get_file_data(dirname(__DIR__).'/yt-news.php',['build'=>'Version']);
        return preg_match('/\A[0-9]+\.[0-9]+\.[0-9]+-alpha\.[0-9]+\z/', $header['build'] ?? '') === 1;
    }

    public static function allowed(): bool
    {
        return self::enabled() && is_admin() && is_ssl() && !is_multisite() && !Foundation::retired()
            && in_array('administrator',wp_get_current_user()->roles,true)
            && Access::can(Access::SETUP) && Access::can(Access::AUDIENCE) && Access::can(Access::CONSENT)
            && Access::can(Access::PRIVACY) && Access::can(Access::NEWSLETTERS) && Access::can(Access::CONTROL);
    }

    public static function preview(): array|\WP_Error
    {
        return self::run(null);
    }

    public static function apply(string $stamp, bool $tests, array $lists, array $campaigns, array $drafts,
        bool $ack, array $inboxes=[]): array|\WP_Error
    {
        if (!self::allowed() || !$ack || !preg_match('/\A[a-f0-9]{64}\z/',$stamp)) {
            return new \WP_Error('cleanup_confirmation');
        }
        if (!$tests && !$lists && !$campaigns && !$drafts && !$inboxes) { return new \WP_Error('cleanup_empty'); }
        return self::run(compact('stamp','tests','lists','campaigns','drafts','inboxes'));
    }

    private function __construct(private $db, private SuppressionKeys $keys, private string $session,
        private bool $write) {}

    private static function run(?array $selection): array|\WP_Error
    {
        global $wpdb;
        if (!self::allowed()) { return new \WP_Error('cleanup_blocked'); }
        $result = new \WP_Error('cleanup_busy');
        RehearsalWorker::forNewsletter($wpdb, static function(string $session) use ($wpdb,$selection,&$result): bool {
            $keys = new SuppressionKeys($wpdb);
            if (!$keys->acquire()) { return false; }
            try {
                $service = new self($wpdb,$keys,$session,$selection !== null);
                $result = $service->transaction($selection);
                return true;
            } finally { $keys->release(); }
        });
        return $result;
    }

    private function safe(): bool
    {
        return $this->keys->ownsLock($this->session) && RehearsalWorker::owns($this->db,$this->session)
            && RestoreGuard::openForQueue($this->db,$this->keys,$this->session)
            && RetentionHold::permits_removal($this->db);
    }

    private function transaction(?array $selection): array|\WP_Error
    {
        $db = $this->db;
        $started = $committing = false;
        $error = 'cleanup_blocked';
        try {
            if (!$this->safe() || !in_array($this->keys->status(),['ready','uninitialized'],true)) {
                return new \WP_Error($error);
            }
            // Locking reads also protect empty ranges from inserts while checking dependencies.
            if ($db->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ')===false
                || $db->query('START TRANSACTION')===false) { return new \WP_Error($error); }
            $started = true;
            $tables = self::inventoryTables($db,$this->write);
            $mail = AlphaCleanupMailings::inspect($db,$tables,$this->write);
            $plan = $this->plan($tables,$mail);
            if (!$this->safe()) { return new \WP_Error($error); }
            if ($selection === null) { return $plan['view']; }
            $chosen = $this->choose($plan,$mail,$selection);
            if (is_wp_error($chosen)) { return $chosen; }
            $error = 'cleanup_failed';
            $rows = $this->remove($tables,$mail,$plan,$chosen);
            if (!$this->safe() || !AuditTrail::record_reset($db,$rows,$this->session) || !$this->safe()) {
                return new \WP_Error($error);
            }
            $committing = true;
            if ($db->query('COMMIT')===false || !$this->keys->ownsLock($this->session)) {
                return new \WP_Error('cleanup_uncertain');
            }
            $started = false;
            $counts = array_map('count',$chosen);
            unset($counts['options']);
            return $counts;
        } catch (\Throwable) {
            return new \WP_Error($committing ? 'cleanup_uncertain' : $error);
        } finally {
            if ($started) { $db->query('ROLLBACK'); }
            if ($committing) {
                foreach ($chosen['drafts'] as $id) {
                    wp_cache_delete((int)$id,'post_meta');
                    wp_cache_delete((int)$id,'posts');
                }
                if ($chosen['drafts']) { wp_cache_set_posts_last_changed(); }
                foreach ($chosen['options'] as $name) { wp_cache_delete($name,'options'); }
                if ($chosen['options']) { wp_cache_delete('alloptions','options'); wp_cache_delete('notoptions','options'); }
            }
        }
    }

    /** Reject missing, unexpected and partial stores. Unused features need no initialization. */
    public static function inventoryTables($db,bool $write,bool $optionalJournal=false): array
    {
        $base = $db->prefix.'yt_news_';
        $names = $db->get_col($db->prepare('SELECT TABLE_NAME FROM information_schema.TABLES
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME LIKE %s ORDER BY TABLE_NAME',$db->esc_like($base).'%'));
        if ($db->last_error!=='' || !is_array($names)) { throw new \RuntimeException(); }
        $tables=[];
        foreach ($names as $name) {
            $key=substr($name,strlen($base));
            if ($name!==$base.$key || (
                !isset(self::ORDER[$key]) && !isset(self::MAIL[$key])
                && !in_array($key,['request_budget','privacy_audit'],true))) { throw new \RuntimeException(); }
            if (!Retirement::safe_table($db,$name)) { throw new \RuntimeException(); }
            $tables[$key]=$name;
        }
        $foundation = new Foundation($db);
        $audit=AuditTrail::status($db);
        if (!isset($tables['lists']) || !$foundation->readiness()['ready']
            || ($audit!=='ready' && !($optionalJournal && $audit==='uninitialized'))
            || isset($tables['privacy_audit'])!==($audit==='ready')) { throw new \RuntimeException(); }
        $subscriber = (new Subscribers($db,$foundation))->readiness();
        $purpose = $foundation->list_notices()->readiness();
        if ($subscriber['ready'] !== isset($tables['subscribers']) || $subscriber['ready'] !== isset($tables['memberships'])
            || (!$subscriber['ready'] && $subscriber['reason']!=='uninitialized')
            || $purpose['ready'] !== isset($tables['purposes'])
            || (!$purpose['ready'] && get_option(PurposeImport::STATE,[])!==[])) { throw new \RuntimeException(); }
        foreach (['consent_test'=>ConsentTest::privacy_table($db), 'local_consent'=>LocalConsent::privacy_table($db),
            'legacy_fixture'=>LegacyEvidence::privacy_table($db), 'privacy_requests'=>PrivacyRequests::privacy_table($db),
            'audience_snapshots'=>CampaignAudience::privacyTable($db)] as $key=>$name) {
            if (($tables[$key]??null)!==$name) { throw new \RuntimeException(); }
        }
        foreach (self::MAIL as $key=>$option) {
            if (isset($tables[$key]) !== (get_option($option,false)!==false)) { throw new \RuntimeException(); }
        }
        $clear = isset($tables['rehearsal_queue']) ? RehearsalRecovery::current($db,$write)===null
            : RehearsalRecovery::unmarked($db,$write);
        if (!$clear) { throw new \RuntimeException(); }
        return $tables;
    }

    /** Read in bounded pages. Hash complete rows without placing them in the form or a transient. */
    private function rows(string $name,string $order): \Generator
    {
        for ($offset=0; ; $offset+=250) {
            $rows=$this->db->get_results("SELECT * FROM `$name` ORDER BY $order LIMIT 250 OFFSET $offset"
                .($this->write?' FOR UPDATE':''),ARRAY_A);
            if ($this->db->last_error!=='' || !is_array($rows) || $offset+count($rows)>Recovery::ROW_LIMIT) {
                throw new \RuntimeException();
            }
            yield from $rows;
            if (count($rows)<250) { break; }
        }
    }

    private function plan(array $tables,array $mail): array
    {
        $holds=RetentionHold::subjects($this->db);
        if ($holds['state']!=='ready') { throw new \RuntimeException(); }
        $stamp=hash_init('sha256',HASH_HMAC,wp_salt('nonce'));
        hash_update($stamp,serialize(['ytnews-alpha-cleanup-v1',DB_NAME,$this->db->prefix,get_current_blog_id(),
            get_current_user_id(),wp_get_session_token(),RetentionHold::state($this->db),$holds,$mail['stamp']]));
        $people=$lists=$links=$counts=[];
        $blocked=array_fill_keys($holds['ids'],true);
        $total=$mail['blocked']+count($mail['drafts'])+count($mail['campaigns']);
        foreach (self::ORDER as $key=>$order) {
            if (!isset($tables[$key])) { continue; }
            hash_update($stamp,serialize($key));
            foreach ($this->rows($tables[$key],$order) as $row) {
                hash_update($stamp,serialize($row));
                if ($key==='subscribers') {
                    ++$total;
                    $id=$row['id'];
                    $email=$row['email'];
                    if ($row['status']==='unverified' && Subscribers::valid_id($id)
                        && Subscribers::canonical($email)===$email
                        && hash_equals(hash('sha256',$email),$row['canonical_key'])
                        && hash_equals(hash('sha256',strtolower($email)),$row['folded_key'])) {
                        $people[$id]=$email;
                    } else { $blocked[$id]=true; }
                    continue;
                }
                if ($key==='lists') {
                    ++$total;
                    if ($row['status']==='archived' && (int)$row['id']>0 && (string)(int)$row['id']===(string)$row['id']) {
                        $lists[(int)$row['id']]=$row['title'];
                    }
                    continue;
                }
                if ($key==='purposes') {
                    $list=(int)$row['list_id'];
                    $counts[$key][$list]=1+($counts[$key][$list]??0);
                    continue;
                }
                $id=$row['subscriber_id'];
                $counts[$key][$id]=1+($counts[$key][$id]??0);
                if (isset($row['list_id'])) { $links[(int)$row['list_id']][$id]=true; }
                // A real mailbox can only be chosen individually if it has no other records at all.
                if (!isset($people[$id]) || !Subscribers::isTestAddress($people[$id])
                    || $key==='privacy_requests'
                    || ($key==='memberships' && !in_array($row['status'],['pending','removed'],true))
                    || ($key==='local_consent' && ($row['source']!=='fixture'
                        || !in_array($row['kind'],['assert','intent','notice','grant','legacy_grant'],true)))
                    || ($key==='legacy_fixture' && !LegacyEvidence::valid($row['source'],$row['evidence_ref'],$row['verified_at']))) {
                    $blocked[$id]=true;
                }
            }
        }
        foreach (array_chunk(array_diff_key($people,$blocked),500,true) as $batch) {
            $matches=$this->keys->blockedBatch($batch);
            if ($matches===null) { throw new \RuntimeException(); }
            $blocked+=$matches;
        }
        $campaigns=$mail['campaigns'];
        $drafts=$mail['drafts'];
        // A retained subscriber's snapshots must remain intact, even inside a simulated mailing.
        foreach ($mail['people'] as $id=>$ids) {
            if (isset($blocked[$id]) || !isset($people[$id]) || !Subscribers::isTestAddress($people[$id])) {
                foreach ($ids as $campaign) { unset($campaigns[$campaign]); }
            }
        }
        $testIds=$inboxes=$dependencies=$requires=[];
        $eligible=array_keys($campaigns);
        foreach (array_diff_key($people,$blocked) as $id=>$email) {
            $refs=$mail['people'][$id]??[];
            if (array_diff($refs,$eligible)) { continue; }
            if (Subscribers::isTestAddress($email)) {
                $testIds[$id]=true;
                foreach ($refs as $ref) { $requires['tests'][$ref]=true; }
            } elseif (!$refs) { $inboxes[$id]=$email; }
        }
        foreach ($lists as $list=>$name) {
            $refs=$mail['lists'][$list]??[];
            if (array_diff_key($links[$list]??[],$testIds) || array_diff($refs,$eligible)) {
                unset($lists[$list]);
                continue;
            }
            if (!empty($links[$list])) { $dependencies['lists'][$list][]=__('Test subscribers ending in .invalid','yt-news'); }
            foreach ($refs as $ref) { $requires['lists'][$list][$ref]=true; }
        }
        foreach ($drafts as $id=>$name) {
            $refs=$mail['parents'][$id]??[];
            if (array_diff($refs,$eligible)) { unset($drafts[$id]); continue; }
            foreach ($refs as $ref) { $requires['drafts'][$id][$ref]=true; }
        }
        $label=static fn($id)=>$campaigns[$id].' #'.$id;
        $dependencies['tests']=array_map($label,array_keys($requires['tests']??[]));
        foreach (['lists','drafts'] as $group) {
            foreach ($requires[$group]??[] as $id=>$refs) {
                $dependencies[$group][$id]=array_merge($dependencies[$group][$id]??[],array_map($label,array_keys($refs)));
            }
        }
        $tests=count($testIds);
        $protected=$total-$tests-count($inboxes)-count($lists)-count($campaigns)-count($drafts);
        $view=compact('tests','inboxes','lists','campaigns','drafts','protected','dependencies');
        hash_update($stamp,serialize([$view,array_keys($testIds)]));
        $view['stamp']=hash_final($stamp);
        return compact('view','counts','testIds','links','requires');
    }

    /** Rebuild from current locked records. No client-supplied table names, counts or labels. */
    private function choose(array $plan,array $mail,array $selection): array|\WP_Error
    {
        $view=$plan['view'];
        if (!hash_equals($view['stamp'],$selection['stamp'])) { return new \WP_Error('cleanup_stale'); }
        $chosen=['tests'=>$selection['tests']?array_keys($plan['testIds']):[],'options'=>[]];
        foreach (['lists','drafts','campaigns','inboxes'] as $group) {
            $values=$selection[$group];
            if (!array_is_list($values)) { return new \WP_Error('cleanup_confirmation'); }
            $picked=[];
            foreach ($values as $id) {
                if ((!is_string($id) && !is_int($id)) || !isset($view[$group][$id]) || isset($picked[$id])) {
                    return new \WP_Error('cleanup_confirmation');
                }
                $picked[$id]=true;
            }
            $chosen[$group]=array_keys($picked);
        }
        if (!array_filter($chosen)) { return new \WP_Error('cleanup_empty'); }
        $needed=$selection['tests']?($plan['requires']['tests']??[]):[];
        foreach (['lists','drafts'] as $group) {
            foreach ($chosen[$group] as $id) {
                if ($group==='lists' && !empty($plan['links'][$id]) && !$selection['tests']) {
                    return new \WP_Error('cleanup_dependency');
                }
                $needed+=($plan['requires'][$group][$id]??[]);
            }
        }
        if (array_diff(array_keys($needed),$chosen['campaigns'])) { return new \WP_Error('cleanup_dependency'); }
        foreach ($mail['options'] as $name=>[$group,$id]) {
            if (in_array($id,$chosen[$group],true) || ($group==='drafts' && in_array((int)$id,$chosen['drafts'],true))) {
                $chosen['options'][]=$name;
            }
        }
        return $chosen;
    }

    /** Every delete is bounded by the locked preview and the original worker connection. */
    private function removeRows(string $table,string $field,array $ids,?array $counts=null,string $extra=''): int
    {
        $removed=0;
        foreach (array_chunk($ids,200) as $chunk) {
            $expected=0;
            foreach ($chunk as $id) { $expected+=($counts[$id]??0); }
            if ($counts===null) { $expected=count($chunk); }
            $slots=implode(',',array_fill(0,count($chunk),'%s'));
            $sql=$this->db->prepare("DELETE FROM %i WHERE %i IN ($slots)".$extra,$table,$field,...$chunk);
            $result=$this->db->query($sql.' AND '.$this->keys->lockCondition($this->session));
            if ($result!==$expected || $this->db->last_error!=='') { throw new \RuntimeException(); }
            $removed+=$result;
        }
        return $removed;
    }

    private function remove(array $tables,array $mail,array $plan,array $chosen): int
    {
        $db=$this->db;
        $count=0;
        if ($chosen['drafts'] && (!Retirement::safe_table($db,$db->posts) || !Retirement::safe_table($db,$db->postmeta))) {
            throw new \RuntimeException();
        }
        if ($chosen['options'] && !Retirement::safe_table($db,$db->options)) { throw new \RuntimeException(); }
        foreach (['rehearsal_queue','rehearsal_approvals','audience_snapshots','campaigns'] as $key) {
            if (!isset($tables[$key])) { continue; }
            $count+=$this->removeRows($tables[$key],$key==='campaigns'?'id':'campaign_id',
                $chosen['campaigns'],$mail['counts'][$key]);
        }
        $count+=$this->removeRows($db->options,'option_name',$chosen['options']);
        $meta=array_map(static fn($id)=>$mail['metadata'][$id],$chosen['drafts']);
        $count+=$this->removeRows($db->postmeta,'meta_id',$meta,null," AND meta_key='_yt_news_draft_history_v1'");
        $count+=$this->removeRows($db->posts,'ID',$chosen['drafts'],null," AND post_type='yt_news_draft' AND post_status='private'");
        $people=array_merge($chosen['tests'],$chosen['inboxes']);
        foreach (['consent_test','legacy_fixture','local_consent','memberships'] as $key) {
            if (isset($tables[$key])) {
                $count+=$this->removeRows($tables[$key],'subscriber_id',$people,$plan['counts'][$key]??[]);
            }
        }
        if ($people) { $count+=$this->removeRows($tables['subscribers'],'id',$people,null," AND status='unverified'"); }
        if (isset($tables['purposes'])) {
            $count+=$this->removeRows($tables['purposes'],'list_id',$chosen['lists'],$plan['counts']['purposes']??[]);
        }
        $count+=$this->removeRows($tables['lists'],'id',$chosen['lists'],null," AND status='archived'");
        return $count;
    }
}
