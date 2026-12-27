<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

require_once __DIR__ . '/class-newsletter-languages.php';

/**
 * Explicit single-address confirmations. Only this source can issue or consume
 * live proofs. The rehearsal queue and its grants always use source "fixture".
 */
final class OptIn
{
    private const SOURCE = 'double_opt_in';
    private string $events;
    private LocalConsent $local;
    private ?string $completed = null;

    public function __construct(private $db)
    {
        $this->events = $db->prefix . 'yt_news_local_consent';
        $s = new Subscribers($db, new Foundation($db));
        $this->local = new LocalConsent($db, $s, new PurposeImport($db, $s));
    }

    public static function allowed(): bool
    {
        return DeliverySettings::allowed() && Access::can(Access::CONSENT) && Access::can(Access::AUDIENCE)
            && Access::can(Access::TEST) && in_array('administrator', wp_get_current_user()->roles, true);
    }

    private static function url(): string
    {
        return admin_url('admin-post.php?action=yt_news_confirm_subscription');
    }

    private function key(): string
    {
        return hash_hmac('sha256', "yt-news:double-opt-in:v1\0" . $this->events . "\0" . self::url(), wp_salt('auth'), true);
    }

    public function setup(): bool
    {
        return self::allowed() && RestoreGuard::open($this->db)
            && $this->local->initialize() === true && $this->local->initialize_budget() === true;
    }

    public function readiness(): string
    {
        if (is_multisite() || !is_ssl() || !VisitorContact::same_site_https(self::url()) || !ConfirmationToken::available()
            || Foundation::retired() || !RestoreGuard::open($this->db)) { return 'unavailable'; }
        $local = $this->local->readiness();
        $budget = (new RequestBudget($this->db))->status();
        if ((!$local['ready'] && $local['reason'] !== 'uninitialized') || !in_array($budget, ['ready','uninitialized'], true)) {
            return 'unavailable';
        }
        return $local['ready'] && $budget === 'ready' ? 'ready' : 'setup';
    }

    /** Evidence is scoped to the current list and notice version. Never expose token or request digests. */
    public function statuses(string $id): array
    {
        if (!Access::can(Access::AUDIENCE) || !Subscribers::valid_id($id)
            || !is_string(LocalConsent::privacy_table($this->db))) { return []; }
        $rows = $this->db->get_results($this->db->prepare(
            "SELECT e.list_id,e.kind,e.state,e.actor_id,e.version,l.purpose_version,e.created_at,e.expires_at,d.state AS result
             FROM %i e JOIN %i l ON l.id=e.list_id
             JOIN %i m ON m.list_id=e.list_id AND m.subscriber_id=e.subscriber_id
             LEFT JOIN %i d ON d.subscriber_id=e.subscriber_id AND d.list_id=e.list_id AND d.source=e.source
                 AND d.version=e.version AND d.kind='dispatch' AND d.ref_id=e.id
             WHERE e.subscriber_id=%s AND e.source=%s AND e.kind IN ('intent','grant')
                 AND l.status='active' AND m.status='pending'
                 AND (l.purpose_version=e.version OR (e.kind='intent' AND e.actor_id=0 AND e.state IN ('queued','expired')))
             ORDER BY e.id DESC LIMIT 1000",
            $this->events, $this->db->prefix.'yt_news_lists', $this->db->prefix.'yt_news_memberships',
            $this->events, $id, self::SOURCE
        ), ARRAY_A);
        if (!is_array($rows) || $this->db->last_error !== '') { return []; }
        $byList = [];
        foreach ($rows as $row) {
            $list = (int)$row['list_id'];
            if (isset($byList[$list])) { continue; }
            $byList[$list] = match (true) {
                $row['kind'] === 'grant' && $row['state'] === 'recorded' => 'confirmed',
                (int)$row['actor_id']===0 && $row['kind']==='intent'
                    && in_array($row['result'],['queued','expired'],true) =>
                    $row['state']==='queued' && $row['result']==='queued' && $row['version']===$row['purpose_version']
                    && $row['expires_at']>gmdate('Y-m-d H:i:s') ? 'queued' : 'form_closed',
                in_array($row['result'], ['blocked','rejected'], true) => 'failed',
                $row['expires_at'] <= gmdate('Y-m-d H:i:s') => 'expired',
                $row['result'] === 'accepted' && $row['state'] === 'pending' => 'awaiting',
                default => 'uncertain',
            };
        }
        return $byList;
    }

    /** A fresh scope is read again inside each decision. Membership alone never authorizes delivery. */
    private function scope(string $id, int $list, int $version, bool $lock): ?array
    {
        if (!Subscribers::valid_id($id) || min($list,$version) < 1) { return null; }
        $db = $this->db;
        $suffix = $lock ? ' FOR UPDATE' : '';
        $person = $db->get_row($db->prepare(
            "SELECT email,canonical_key,folded_key FROM %i WHERE id=%s AND status='unverified'".$suffix,
            $db->prefix.'yt_news_subscribers', $id
        ), ARRAY_A);
        $email = $person['email'] ?? '';
        if ($db->last_error !== '' || !NewsletterProfile::mailAddress($email) || Subscribers::canonical($email) !== $email
            || !hash_equals(hash('sha256',$email),$person['canonical_key'])
            || !hash_equals(hash('sha256',strtolower($email)),$person['folded_key'])
            || (new SuppressionKeys($db))->match($email) !== false) { return null; }
        $notice = $db->get_row($db->prepare(
            "SELECT l.title,p.controller,p.notice,p.locale FROM %i l
             JOIN %i p ON p.list_id=l.id AND p.version=l.purpose_version
             JOIN %i m ON m.list_id=l.id AND m.subscriber_id=%s
             WHERE l.id=%d AND l.purpose_version=%d AND l.status='active' AND m.status='pending'".$suffix,
            $db->prefix.'yt_news_lists', $db->prefix.'yt_news_purposes', $db->prefix.'yt_news_memberships', $id,$list,$version
        ), ARRAY_A);
        if (!is_array($notice) || $db->last_error !== '' || !NewsletterLanguages::valid($notice['locale'])) { return null; }
        foreach (['title','controller','notice'] as $name) {
            if (trim($notice[$name]) === '' || !preg_match('//u',$notice[$name])) { return null; }
        }
        $notice += ['list'=>$list, 'version'=>$version];
        $denied = $db->get_var($db->prepare(
            "SELECT COUNT(*) FROM %i WHERE subscriber_id=%s AND (source<>%s OR kind IN ('withdraw_all','hold')
                OR (list_id=%d AND (kind IN ('withdraw','withdrawal') OR (version=%d AND kind='grant'))))",
            $this->events, $id, self::SOURCE, $list,$version
        ));
        if ((string)$denied !== '0' || $db->last_error !== '') { return null; }
        return compact('email','notice');
    }

    private function signature(array $data): string
    {
        return hash_hmac('sha256', json_encode($data, JSON_THROW_ON_ERROR), $this->key());
    }

    /** List titles are editable. A grant covers this subscriber, request and immutable purpose version. */
    private function grantSignature(string $id,int $intent,array $notice): string
    {
        unset($notice['title']);
        return $this->signature(['grant-v2',$id,$intent,$notice]);
    }

    public function matchesNotice(string $id,int $intent,array $notice,string $digest): bool
    {
        // Alpha 92 and 93 included the visible title in the signed notice. Never infer a missing old title.
        return hash_equals($this->grantSignature($id,$intent,$notice),$digest)
            || hash_equals($this->signature(['notice',$notice]),$digest);
    }

    /** Distinguish a server-issued automatic dispatch from an unsent visitor receipt. */
    private function automaticProof(string $id,int $list,int $version,int $intent): string
    {
        return $this->signature(['form-delivery-v1',$id,$list,$version,$intent]);
    }

    public function matchesAutomatic(string $id,int $list,int $version,int $intent,string $digest): bool
    {
        return $intent>0 && hash_equals($this->automaticProof($id,$list,$version,$intent),$digest);
    }

    /** Only the current, intact visitor receipt can be exchanged for a mail token. */
    private function formRequest(string $id,array $scope,bool $lock): array|false
    {
        $db=$this->db;
        $notice=$scope['notice'];
        $rows=$db->get_results($db->prepare(
            "SELECT id,kind,state,version,generation,ref_id,actor_id,digest,created_at,expires_at
             FROM %i WHERE subscriber_id=%s AND list_id=%d AND source=%s AND kind IN ('intent','dispatch')
             ORDER BY id DESC LIMIT 2".($lock?' FOR UPDATE':''),
            $this->events,$id,$notice['list'],self::SOURCE
        ),ARRAY_A);
        if (!is_array($rows) || $db->last_error!=='') { return false; }
        if (!$rows || !array_filter($rows,static fn($r)=>(int)$r['actor_id']===0 || $r['state']==='queued')) {
            return [];
        }
        if (count($rows)!==2) { return false; }
        [$dispatch,$intent]=$rows;
        if ($intent['kind']==='intent' && $dispatch['kind']==='dispatch'
            && (int)$dispatch['actor_id']===0 && (int)$intent['actor_id']===0
            && $intent['id']===$dispatch['ref_id'] && $intent['version']===$dispatch['version']
            && $intent['state']!=='queued' && $dispatch['state']!=='queued'
            && $this->matchesAutomatic($id,$notice['list'],(int)$intent['version'],(int)$intent['id'],$dispatch['digest'])) {
            return [];
        }
        foreach ($rows as $row) {
            if ($row['state']!=='queued' || (int)$row['actor_id']!==0 || (int)$row['generation']!==0
                || (int)$row['version']!==$notice['version'] || !preg_match('/\A[a-f0-9]{64}\z/',$row['digest'])) {
                return false;
            }
        }
        $now=time();
        $created=strtotime($intent['created_at'].' UTC');
        if ($intent['kind']!=='intent' || $dispatch['kind']!=='dispatch' || (int)$intent['ref_id']!==0
            || (int)$intent['id']<1 || (int)$dispatch['id']<=(int)$intent['id']
            || $intent['id']!==$dispatch['ref_id'] || $dispatch['expires_at']!==null
            || $intent['created_at']!==$dispatch['created_at'] || $created===false || $created>$now
            || gmdate('Y-m-d H:i:s',$created)!==$intent['created_at']
            || gmdate('Y-m-d H:i:s',$created+LocalConsent::TTL)!==$intent['expires_at']
            || $created+LocalConsent::TTL<=$now
            || !FormsSignup::matches($intent['digest'],$id,$scope['email'],$notice,$dispatch['digest'])) { return false; }
        return ['intent'=>(int)$intent['id'],'dispatch'=>(int)$dispatch['id'],'digest'=>$intent['digest'],
            'request'=>$dispatch['digest'],'expires'=>$intent['expires_at']];
    }

    private function approval(array $scope,string $route,array $queued): string
    {
        $parts=['approval',$scope,$route];
        if ($queued) { $parts[]=$queued; }
        return $this->signature($parts);
    }

    /** Reviewing a message never creates a token, a mail attempt or a grant. */
    public function review(array $form): ?array
    {
        if (!self::allowed() || $this->readiness() !== 'ready' || VisitorContact::status() !== 'ready') { return null; }
        $scope = $this->scope($form['subscriber'], (int)$form['list'], (int)$form['version'], false);
        if (!$scope) { return null; }
        $queued=$this->formRequest($form['subscriber'],$scope,false);
        if ($queued===false) { return null; }
        $route = OptInMail::review($scope['email'],$form['sender'],$form['from'],$scope['notice']);
        if (!$route) { return null; }
        return $scope + ['route'=>$route, 'binding'=>$this->approval($scope,$route['binding'],$queued)]
            + ($queued ? ['form_request'=>true] : []);
    }

    /** Keep every mutation in one guarded transaction, including a wpdb reconnect. No mail inside the transaction. */
    private function transaction(callable $work, bool $request = false, bool $admitted = false): mixed
    {
        $db = $this->db;
        $previous = $db->suppress_errors(true);
        $keys = new SuppressionKeys($db);
        $budget = $request && !$admitted ? new RequestBudget($db) : null;
        $started = $done = false;
        try {
            if (!$keys->acquire() || $this->readiness() !== 'ready' || !Retirement::safe_table($db,$this->events)) {
                return new \WP_Error('unavailable');
            }
            $session = (string)$db->get_var('SELECT CONNECTION_ID()');
            if (!ctype_digit($session)) { return new \WP_Error('blocked'); }
            if ($budget && is_wp_error($admission=$budget->begin())) {
                return new \WP_Error(in_array($admission->get_error_code(),['budget_risk','budget_site'],true) ? 'limited' : 'blocked');
            }
            $started = $db->query('START TRANSACTION') !== false;
            if (!$started) { return new \WP_Error('blocked'); }
            $result = $work($session,$budget);
            if (is_wp_error($result)) { return $result; }
            if ($request && !RestoreGuard::open($db)) { return new \WP_Error('blocked'); }
            if (!$keys->ownsLock($session) || $db->query('COMMIT') === false) {
                return new \WP_Error('uncertain');
            }
            $done = true;
            return (string)$db->get_var('SELECT CONNECTION_ID()') === $session ? $result : new \WP_Error('uncertain');
        } catch (\Throwable) {
            return new \WP_Error('uncertain');
        } finally {
            if ($started && !$done) { $db->query('ROLLBACK'); }
            $budget?->release();
            $keys->release();
            $db->suppress_errors($previous);
        }
    }

    private function append(string $session,string $id,int $list,int $version,string $kind,string $state,
        int $ref,string $digest,int $actor,int $now): int
    {
        $expiry = $kind === 'intent' ? ' %s' : ' NULL';
        $args = [$this->events,$id,$list,$version,$kind,$state,self::SOURCE,$ref,$actor,$digest,gmdate('Y-m-d H:i:s',$now)];
        if ($kind === 'intent') { $args[]=gmdate('Y-m-d H:i:s',$now+LocalConsent::TTL); }
        $sql = 'INSERT INTO %i (subscriber_id,list_id,version,kind,state,source,generation,ref_id,actor_id,digest,created_at,expires_at)
            SELECT %s,%d,%d,%s,%s,%s,0,%d,%d,%s,%s,'.$expiry.' WHERE '.Retirement::session_condition($session);
        return $this->db->query($this->db->prepare($sql,...$args)) === 1 ? (int)$this->db->insert_id : 0;
    }

    /** Commit a one-use request before transport. Replays and concurrent requests cannot retry an interrupted call. */
    private function reserve(array $form,array $review,?FormsSignup $signup=null): mixed
    {
        return $this->transaction(function(string $session,?RequestBudget $budget) use ($form,$review,$signup) {
            $db=$this->db;
            $id=$form['subscriber']; $list=(int)$form['list']; $version=(int)$form['version'];
            $scope=$this->scope($id,$list,$version,true);
            if (!$scope || $scope['email']!==$review['email'] || $scope['notice']!==$review['notice']) {
                return new \WP_Error('changed');
            }
            $queued=$this->formRequest($id,$scope,true);
            if ($queued===false || (bool)$queued!==($budget===null)
                || !hash_equals($review['binding'],$this->approval($scope,$review['route']['binding'],$queued))) {
                return new \WP_Error('changed');
            }
            if ($signup && (!$signup->permits($scope['email'],$scope['notice']) || !$queued
                || $queued['intent']!==$signup->intent || $queued['dispatch']!==$signup->dispatch
                || !hash_equals($signup->request,$queued['request']))) { return new \WP_Error('changed'); }
            $request=$this->signature(['request',$form['request']]);
            $now=time();
            // The site request slot was charged at form admission. Count the new proof only once.
            $staged=$queued['intent']??0;
            $usage=$db->get_row($db->prepare(
                "SELECT COUNT(*) AS total,
                  COUNT(CASE WHEN kind='dispatch' AND digest=%s THEN 1 END) AS replayed,
                  COUNT(CASE WHEN kind='intent' AND state<>'handed_off' AND id<>%d AND created_at>%s THEN 1 END) AS daily,
                  COUNT(CASE WHEN kind='intent' AND state<>'handed_off' AND id<>%d AND list_id=%d AND created_at>%s THEN 1 END) AS recent
                 FROM %i WHERE subscriber_id=%s AND source=%s", $request,$staged,gmdate('Y-m-d H:i:s',$now-DAY_IN_SECONDS),
                $staged,$list,gmdate('Y-m-d H:i:s',$now-LocalConsent::COOLDOWN),$this->events,$id,self::SOURCE
            ),ARRAY_A);
            if (!$usage || $db->last_error!=='' || (int)$usage['total']>997) { return new \WP_Error('blocked'); }
            if ((int)$usage['replayed']) { return new \WP_Error('repeated'); }
            if ((int)$usage['recent'] || (int)$usage['daily']>=LocalConsent::DAILY) { return new \WP_Error('limited'); }
            if ($budget && is_wp_error($budget->reserve($session))) { return new \WP_Error('limited'); }
            // Reserve before superseding any earlier proof. A refusal rolls
            // back the site request slot and leaves the earlier link usable.
            $wait=DeliveryBudget::reserve($db,$session);
            if ($wait!==0) { return new \WP_Error($wait===null?'delivery_unavailable':'delivery_limit'); }
            if ($queued) {
                // Keep the form receipt for idempotency. A separate dispatch records the single delivery attempt.
                $changed=$db->query($db->prepare(
                    "UPDATE %i SET state=IF(kind='intent','handed_off','released')
                     WHERE subscriber_id=%s AND list_id=%d AND version=%d AND source=%s AND actor_id=0
                     AND state='queued' AND ((id=%d AND kind='intent' AND digest=%s AND expires_at>%s)
                       OR (id=%d AND kind='dispatch' AND ref_id=%d AND digest=%s)) AND ".Retirement::session_condition($session),
                    $this->events,$id,$list,$version,self::SOURCE,$staged,$queued['digest'],gmdate('Y-m-d H:i:s'),
                    $queued['dispatch'],$staged,$queued['request']
                ));
                if ($changed!==2) { return new \WP_Error('changed'); }
            }
            $count=$db->query($db->prepare(
                "UPDATE %i SET state='superseded',digest='' WHERE subscriber_id=%s AND list_id=%d
                 AND source=%s AND kind='intent' AND state='pending' AND ".Retirement::session_condition($session),
                $this->events,$id,$list,self::SOURCE
            ));
            if ($count===false) { return new \WP_Error('blocked'); }
            $actor=$signup ? 0 : get_current_user_id();
            $raw=bin2hex(random_bytes(32));
            $intent=$this->append($session,$id,$list,$version,'intent','pending',0,
                $this->signature(['proof',$id,$scope,$raw]),$actor,$now);
            if (!$intent) { return new \WP_Error('blocked'); }
            if ($signup) { $request=$this->automaticProof($id,$list,$version,$intent); }
            $token=ConfirmationToken::seal($id,$list,$version,$intent,$raw,$this->key());
            if (!$token || !$this->append($session,$id,$list,$version,'dispatch','sending',$intent,$request,$actor,$now)) {
                return new \WP_Error('blocked');
            }
            return compact('intent','token','request');
        },true,!empty($review['form_request']));
    }

    public function send(array $form): string
    {
        $review=$this->review($form);
        if (!$review || !hash_equals($review['binding'],$form['binding'])) { return 'changed'; }
        return $this->deliver($form,$review,null);
    }

    /** One validated form POST can send only its own fixed confirmation. Neither a
     * dashboard visit nor an upgrade drains the outstanding requests of other people. */
    public function sendForm(#[\SensitiveParameter] FormsSignup $signup): string
    {
        if (!$signup->current() || $this->readiness()!=='ready' || VisitorContact::status()!=='ready') {
            return 'blocked';
        }
        $id=$signup->subscriber;
        $list=$signup->notice['list'];
        $version=$signup->notice['version'];
        $scope=$this->scope($id,$list,$version,false);
        if (!$scope || !$signup->permits($scope['email'],$scope['notice'])) { return 'changed'; }
        $queued=$this->formRequest($id,$scope,false);
        if (!$queued || $queued['intent']!==$signup->intent || $queued['dispatch']!==$signup->dispatch
            || !hash_equals($signup->request,$queued['request'])) { return 'changed'; }
        $sender=OptInMail::siteSender();
        if (!$sender) { return 'blocked'; }
        $route=OptInMail::review($signup->email,$sender['sender'],$sender['from'],$scope['notice'],$signup);
        if (!$route) { return 'blocked'; }
        $review=$scope+['route'=>$route,'binding'=>$this->approval($scope,$route['binding'],$queued),'form_request'=>true];
        $form=$sender+['subscriber'=>$id,'list'=>$list,'version'=>$version,'request'=>wp_generate_uuid4()];
        return $this->deliver($form,$review,$signup);
    }

    private function deliver(array $form,array $review,?FormsSignup $signup): string
    {
        $job=$this->reserve($form,$review,$signup);
        if (is_wp_error($job)) { return $job->get_error_code(); }
        $status='blocked';
        try {
            // Validate the committed proof immediately before handing it to the selected mailer.
            if (($signup ? $signup->permits($review['email'],$review['notice']) : self::allowed())
                && VisitorContact::status()==='ready' && !is_wp_error($this->preview($job['token']))) {
                $leave=(new Withdrawal($this->db))->messageUrl($form['subscriber'],(int)$form['list'],$job['intent']);
                if ($leave!=='') {
                    $status=OptInMail::send($review['email'],$form['sender'],$form['from'],$review['notice'],
                        $review['route']['binding'],self::url().'#'.$job['token'],$form['request'],$leave,$signup);
                }
            }
        } catch (\Throwable) { $status='uncertain'; }
        if (!in_array($status,['accepted','blocked','rejected','uncertain'],true)) { $status='uncertain'; }
        $result=$this->transaction(function(string $session) use ($job,$status,$form) {
            $changed=$this->db->query($this->db->prepare(
                "UPDATE %i SET state=%s WHERE subscriber_id=%s AND source=%s AND kind='dispatch'
                    AND ref_id=%d AND digest=%s AND state='sending' AND ".Retirement::session_condition($session),
                $this->events,$status,$form['subscriber'],self::SOURCE,$job['intent'],$job['request']
            ));
            if ($changed!==1) { return new \WP_Error('uncertain'); }
            if (in_array($status,['blocked','rejected'],true)) {
                $n=$this->db->query($this->db->prepare(
                    "UPDATE %i SET state='cancelled',digest='' WHERE id=%d AND source=%s AND kind='intent'
                        AND state='pending' AND ".Retirement::session_condition($session),
                    $this->events,$job['intent'],self::SOURCE
                ));
                if ($n!==1) { return new \WP_Error('uncertain'); }
            }
            return $status;
        });
        return is_wp_error($result) ? 'uncertain' : $result;
    }

    private function proof(array $claim,bool $lock): array|\WP_Error
    {
        $id=$claim['id']; $list=$claim['list']; $version=$claim['version']; $intent=$claim['intent'];
        $scope=$this->scope($id,$list,$version,$lock);
        if (!$scope) { return new \WP_Error('invalid'); }
        $db=$this->db;
        $row=$db->get_row($db->prepare(
            "SELECT i.digest,i.created_at,i.expires_at FROM %i i JOIN %i d ON d.subscriber_id=i.subscriber_id
                AND d.list_id=i.list_id AND d.version=i.version AND d.source=i.source AND d.ref_id=i.id
                AND d.kind='dispatch' AND d.state IN ('sending','accepted','uncertain')
             WHERE i.id=%d AND i.subscriber_id=%s AND i.list_id=%d AND i.version=%d AND i.source=%s
                AND i.kind='intent' AND i.state='pending'".($lock?' FOR UPDATE':''),
            $this->events,$this->events,$intent,$id,$list,$version,self::SOURCE
        ),ARRAY_A);
        $now=gmdate('Y-m-d H:i:s');
        if (!$row || $db->last_error!=='' || $row['created_at']>$now || $row['expires_at']<=$now
            || $row['created_at']<=gmdate('Y-m-d H:i:s',time()-LocalConsent::TTL)
            || !hash_equals($this->signature(['proof',$id,$scope,$claim['raw']]),$row['digest'])) {
            return new \WP_Error('invalid');
        }
        return $scope['notice'] + ['review'=>$this->signature(['review',$intent,$row['digest']])];
    }

    public function preview(string $token): array|\WP_Error
    {
        $claim=ConfirmationToken::open($token,$this->key());
        if (!$claim || $this->readiness()!=='ready') { return new \WP_Error('invalid'); }
        return $this->proof($claim,false);
    }

    public function confirm(string $token,string $review): true|\WP_Error
    {
        $claim=ConfirmationToken::open($token,$this->key());
        if (!$claim || !preg_match('/\A[a-f0-9]{64}\z/',$review)) { return new \WP_Error('invalid'); }
        $this->completed=null;
        $result=$this->transaction(function(string $session) use ($claim,$review) {
            $view=$this->proof($claim,true);
            if (is_wp_error($view) || !hash_equals($view['review'],$review)) { return new \WP_Error('invalid'); }
            $id=$claim['id']; $list=$claim['list']; $version=$claim['version']; $intent=$claim['intent'];
            $now=time();
            $n=$this->db->query($this->db->prepare(
                "UPDATE %i SET state='consumed',digest='' WHERE id=%d AND subscriber_id=%s AND source=%s
                 AND kind='intent' AND state='pending' AND expires_at>%s AND ".Retirement::session_condition($session),
                $this->events,$intent,$id,self::SOURCE,gmdate('Y-m-d H:i:s',$now)
            ));
            unset($view['review']);
            if ($n!==1 || !$this->append($session,$id,$list,$version,'grant','recorded',$intent,
                $this->grantSignature($id,$intent,$view),0,$now)) { return new \WP_Error('invalid'); }
            return true;
        });
        if ($result===true) { $this->completed=hash('sha256',$token); }
        return $result;
    }

    /** Supply a separate withdrawal link on the successful response, including upgrades from Alpha 92. */
    public function unsubscribeUrl(#[\SensitiveParameter] string $confirmationToken): string
    {
        if (!$this->completed || !hash_equals($this->completed,hash('sha256',$confirmationToken))) { return ''; }
        $claim=ConfirmationToken::open($confirmationToken,$this->key());
        return $claim ? (new Withdrawal($this->db))->messageUrl($claim['id'],$claim['list'],$claim['intent']) : '';
    }
}
