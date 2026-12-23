<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/** Real opt-outs have their own authority. They never depend on an open sending window or a valid confirmation. */
final class Withdrawal
{
    private const SOURCE = 'double_opt_in';
    private string $people;
    private string $members;
    private string $events;
    private string $lists;

    public function __construct(private $db)
    {
        $this->people = $db->prefix . 'yt_news_subscribers';
        $this->members = $db->prefix . 'yt_news_memberships';
        $this->events = $db->prefix . 'yt_news_local_consent';
        $this->lists = $db->prefix . 'yt_news_lists';
    }

    private static function endpoint(): string
    {
        return admin_url('admin-post.php?action=yt_news_unsubscribe');
    }

    private function key(bool $operator): string
    {
        $purpose = $operator ? 'operator|'.get_current_user_id().'|'.wp_get_session_token() : 'recipient';
        return hash_hmac('sha256', implode("\0",['yt-news:unsubscribe:v1',$this->events,home_url('/'),$purpose]),
            wp_salt('secure_auth'),true);
    }

    private function ready(): bool
    {
        return is_ssl() && !is_multisite() && !Foundation::retired() && VisitorContact::same_site_https(self::endpoint())
            && UnsubscribeToken::available() && (new Subscribers($this->db,new Foundation($this->db)))->readiness()['ready']
            && LocalConsent::privacy_table($this->db)===$this->events;
    }

    /** Called only for a reserved confirmation or a successful opt-in. The real key is separate from test keys. */
    public function messageUrl(string $id,int $list,int $intent): string
    {
        if (!Subscribers::valid_id($id) || min($list,$intent)<1 || !$this->ready()) { return ''; }
        $db=$this->db;
        $valid=$db->get_var($db->prepare(
            "SELECT COUNT(*) FROM %i d JOIN %i p ON p.id=d.subscriber_id
             WHERE d.subscriber_id=%s AND d.list_id=%d AND d.ref_id=%d AND d.source=%s AND d.kind='dispatch'
               AND d.state IN ('sending','accepted','uncertain') AND p.status='unverified' AND LOWER(p.email) NOT LIKE %s",
            $this->events,$this->people,$id,$list,$intent,self::SOURCE,'%.invalid'
        ));
        if ((string)$valid!=='1' || $db->last_error!=='') { return ''; }
        $token=UnsubscribeToken::seal($id,$list,$this->key(false));
        return $token ? self::endpoint().'#'.$token : '';
    }

    /** One issuer for the current checked mailing. Do not query WordPress for every list or address. */
    public function newsletterLinks(NewsletterWorker|NewsletterDispatch|null $worker=null): ?NewsletterLinks
    {
        if (!NewsletterApprovals::allowed($worker) || !$this->ready()) { return null; }
        $url=self::endpoint();
        if (!VisitorContact::same_site_https($url) || !filter_var($url,FILTER_VALIDATE_URL)
            || wp_parse_url($url,PHP_URL_QUERY)!=='action=yt_news_unsubscribe'
            || wp_parse_url($url,PHP_URL_FRAGMENT)!==null
            || !str_ends_with((string)wp_parse_url($url,PHP_URL_PATH),'/wp-admin/admin-post.php')) { return null; }
        return new NewsletterLinks($url.'#',$this->key(false));
    }

    public static function canAssist(): bool
    {
        return is_ssl() && Access::can(Access::AUDIENCE) && Access::can(Access::CONSENT)
            && Access::can(Access::SETUP) && in_array('administrator',wp_get_current_user()->roles,true);
    }

    /** No private links are embedded in ordinary administrator pages. */
    public function operatorToken(string $id,int $list): string
    {
        if (!self::canAssist() || !Subscribers::valid_id($id) || $list<1 || !$this->ready()) { return ''; }
        return UnsubscribeToken::seal($id,$list,$this->key(true)) ?: '';
    }

    private function claim(#[\SensitiveParameter] string $token): ?array
    {
        $claim=UnsubscribeToken::open($token,$this->key(false));
        if ($claim) { return $claim+['actor'=>0]; }
        $newsletter=UnsubscribeToken::openNewsletter($token,$this->key(false));
        if ($newsletter) { return $newsletter+['actor'=>0]; }
        if (!self::canAssist()) { return null; }
        $claim=UnsubscribeToken::open($token,$this->key(true));
        return $claim ? $claim+['actor'=>get_current_user_id()] : null;
    }

    /** The subscriber lock is shared with confirmation, correction, erasure and membership changes. */
    private function context(array $claim,bool $lock): ?array
    {
        $id=$claim['id']; $db=$this->db;
        $suffix=$lock?' FOR UPDATE':'';
        $row=$db->get_row($db->prepare(
            "SELECT status,email,canonical_key FROM %i WHERE id=%s AND status IN ('unverified','review','suppressed')".$suffix,
            $this->people,$id
        ),ARRAY_A);
        if (!$row || $db->last_error!=='' || Subscribers::isTestAddress($row['email'])
            || Subscribers::canonical($row['email'])!==$row['email']
            || !hash_equals(hash('sha256',$row['email']),$row['canonical_key'])) { return null; }

        // Newsletter tokens already bind the reader, intent and complete set of contributing lists.
        // Never require a current grant or an existing list to honour a site-wide withdrawal.
        if (isset($claim['lists'])) {
            $titles=[];
            if ($claim['scope']==='list') {
                $slots=implode(',',array_fill(0,count($claim['lists']),'%d'));
                $rows=$db->get_results($db->prepare(
                    "SELECT id,title FROM %i WHERE id IN ($slots) ORDER BY id".$suffix,
                    $this->lists,...$claim['lists']
                ),ARRAY_A);
                if (!is_array($rows) || $db->last_error!=='') { return null; }
                $named=array_column($rows,'title','id');
                foreach ($claim['lists'] as $list) { $titles[]=$named[$list]??''; }
            }
            // Bind the confirmation to exactly the labels the reader just saw, including missing titles.
            return ['title'=>serialize($titles),'titles'=>$titles,'status'=>$row['status']];
        }
        $list=$claim['list'];
        // Even when a list has disappeared, a former message still supports a site-wide opt-out.
        $message=$db->get_var($db->prepare(
            "SELECT id FROM %i WHERE subscriber_id=%s AND list_id=%d AND source=%s AND kind='dispatch'
               AND state IN ('sending','accepted','uncertain') ORDER BY id DESC LIMIT 1".$suffix,
            $this->events,$id,$list,self::SOURCE
        ));
        if (!$message || $db->last_error!=='') { return null; }
        $title=$db->get_var($db->prepare('SELECT title FROM %i WHERE id=%d'.$suffix,$this->lists,$list));
        if ($db->last_error!=='') { return null; }
        return ['title'=>(string)$title,'status'=>$row['status']];
    }

    private function review(#[\SensitiveParameter] string $token,string $title): string
    {
        return hash_hmac('sha256',"review\0".$token."\0".$title,$this->key(false));
    }

    public function preview(#[\SensitiveParameter] string $token): array|\WP_Error
    {
        $previous=$this->db->suppress_errors(true);
        try {
            $claim=$this->claim($token);
            if (!$claim || !$this->ready() || !($current=$this->context($claim,false))) { return new \WP_Error('invalid'); }
            $review=$this->review($token,$current['title']);
            if (isset($claim['lists'])) { return ['scope'=>$claim['scope'],'titles'=>$current['titles'],'review'=>$review]; }
            return ['title'=>$current['title'],'review'=>$review];
        } catch (\Throwable) { return new \WP_Error('unavailable'); }
        finally { $this->db->suppress_errors($previous); }
    }

    public function withdraw(#[\SensitiveParameter] string $token,string $review,string $scope,?int &$listCount=null): true|\WP_Error
    {
        if (!in_array($scope,['list','all'],true) || !preg_match('/\A[a-f0-9]{64}\z/',$review)) {
            return new \WP_Error('invalid');
        }
        $db=$this->db;
        $previous=$db->suppress_errors(true);
        $started=$committed=false;
        try {
            $claim=$this->claim($token);
            if (!$claim || (isset($claim['scope']) && $scope!==$claim['scope']) || !$this->ready()) {
                return new \WP_Error('invalid');
            }
            foreach ([$this->people,$this->members,$this->events] as $table) {
                if (!Retirement::safe_table($db,$table)) { return new \WP_Error('unavailable'); }
            }
            $session=(string)$db->get_var('SELECT CONNECTION_ID()');
            if (!ctype_digit($session) || $db->query('START TRANSACTION')===false) { return new \WP_Error('unavailable'); }
            $started=true;
            $current=$this->context($claim,true);
            if (!$current || ($scope==='list' && $current['title']==='')
                || !hash_equals($this->review($token,$current['title']),$review)) { return new \WP_Error('invalid'); }
            // Lock in ascending order. Any failure rolls back every contributing list and its evidence.
            $lists=$scope==='all' ? [0] : ($claim['lists']??[$claim['list']]);
            foreach ($lists as $list) {
                if (!$this->apply(['list'=>$list]+$claim,$current['status'],$scope==='all',$session)) {
                    return new \WP_Error('unavailable');
                }
            }
            if ((string)$db->get_var('SELECT CONNECTION_ID()')!==$session || $db->query('COMMIT')===false) {
                return new \WP_Error('uncertain');
            }
            $committed=true;
            $listCount=count($lists);
            return (string)$db->get_var('SELECT CONNECTION_ID()')===$session ? true : new \WP_Error('uncertain');
        } catch (\Throwable) { return new \WP_Error('uncertain'); }
        finally {
            if ($started && !$committed) { $db->query('ROLLBACK'); }
            $db->suppress_errors($previous);
        }
    }

    private function apply(array $claim,string $status,bool $all,string $session): bool
    {
        $db=$this->db;
        $id=$claim['id']; $list=$all ? 0 : $claim['list'];
        $guard=Retirement::session_condition($session);
        $now=gmdate('Y-m-d H:i:s');
        // Keep historical grants intact. The later withdrawal is authoritative for every notice version.
        $already=$db->get_var($db->prepare(
            "SELECT id FROM %i WHERE subscriber_id=%s AND source=%s AND state='recorded' AND
                ((kind='withdraw_all' AND list_id=0) OR (kind='withdraw' AND list_id=%d)) LIMIT 1 FOR UPDATE",
            $this->events,$id,self::SOURCE,$list
        ));
        if ($db->last_error!=='') { return false; }
        if (!$already) {
            $n=$db->query($db->prepare(
                "INSERT INTO %i (subscriber_id,list_id,version,kind,state,source,generation,ref_id,actor_id,digest,created_at,expires_at)
                 SELECT %s,%d,0,%s,'recorded',%s,0,0,%d,'',%s,NULL WHERE ".$guard,
                $this->events,$id,$list,$all?'withdraw_all':'withdraw',self::SOURCE,$claim['actor'],$now
            ));
            if ($n!==1) { return false; }
        }
        // A more restrictive prior block keeps its original timestamp and cause.
        if ($all && $status!=='suppressed') {
            $n=$db->query($db->prepare(
                "UPDATE %i SET status='suppressed',updated_at=%s WHERE id=%s AND status=%s AND ".$guard,
                $this->people,$now,$id,$status
            ));
            if ($n!==1) { return false; }
        }
        $scope=$all?'':$db->prepare(' AND list_id=%d',$list);
        if ($db->query($db->prepare(
            "UPDATE %i SET status='removed',updated_at=%s WHERE subscriber_id=%s AND status='pending'".$scope.' AND '.$guard,
            $this->members,$now,$id
        ))===false) { return false; }
        // Void outstanding proofs and staged confirmations, retaining the signed request receipt.
        $active="((kind='intent' AND state IN ('pending','queued')) OR (kind='dispatch' AND state='queued'))";
        if ($db->query($db->prepare(
            "UPDATE %i SET state='revoked',digest=IF(kind='intent','',digest) WHERE subscriber_id=%s AND source=%s
               AND ".$active.$scope.' AND '.$guard,
            $this->events,$id,self::SOURCE
        ))===false) { return false; }
        // Verify both changes before claiming success, even on a repeated request.
        $remaining=$db->get_var($db->prepare(
            "SELECT (SELECT COUNT(*) FROM %i WHERE subscriber_id=%s AND status<>'removed'".$scope.")
                 + (SELECT COUNT(*) FROM %i WHERE subscriber_id=%s AND source=%s AND ".$active.$scope.')',
            $this->members,$id,$this->events,$id,self::SOURCE
        ));
        return (string)$remaining==='0' && $db->last_error==='';
    }

    /** A real withdrawal must remain visible after a list is renamed, archived or given a new notice. */
    public function history(string $id): array
    {
        if (!Access::can(Access::AUDIENCE) || !Subscribers::valid_id($id)
            || LocalConsent::privacy_table($this->db)!==$this->events) { return []; }
        $db=$this->db;
        $rows=$db->get_results($db->prepare(
            "SELECT list_id,kind,created_at FROM %i WHERE subscriber_id=%s AND source=%s AND
             ((state='recorded' AND kind IN ('withdraw','withdraw_all'))
             OR (kind='dispatch' AND state IN ('sending','accepted','uncertain'))) ORDER BY id LIMIT 2000",
            $this->events,$id,self::SOURCE
        ),ARRAY_A);
        if (!is_array($rows) || $db->last_error!=='') { return []; }
        $result=[];
        foreach ($rows as $row) {
            $group=$row['kind']==='dispatch'?'sent':'withdrawn';
            $result[$group][(int)$row['list_id']]=$row['created_at'];
        }
        return $result;
    }
}
