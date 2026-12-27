<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

require_once __DIR__ . '/class-newsletter-languages.php';

/**
 * Server-side subscription contract. No WordPress action, REST route or generic
 * submission hook can enroll an address. The companion owns the validated
 * request object and its short lifetime. News owns every consent decision.
 */
final class FormsSignup
{
    private const CONTRACT=['contract'=>'yt-news-subscribe','version'=>1];
    private const FIELDS=['site','list','version','locale','notice_id','binding','revision','request','email','consent','mode'];
    private const SOURCE='double_opt_in';
    private static bool $busy=false;
    private static ?self $active=null;

    /** Only an intact form request committed in this call can authorize a handoff. */
    private function __construct(
        private readonly \YTForms\NewsletterRequest $command, private readonly array $projection,
        public readonly string $subscriber, public readonly string $email, public readonly array $notice,
        public readonly int $intent, public readonly int $dispatch, public readonly string $request
    ) {}
    private function __clone() {}

    public function current(): bool
    {
        return self::$active===$this && $this->command->current()
            && $this->command->projection()===$this->projection;
    }

    public function permits(string $email,array $notice): bool
    {
        return $this->email===$email && $this->notice===$notice && $this->current();
    }

    public static function capability(): array { return self::CONTRACT; }

    private static function ready($db): bool
    {
        return is_ssl() && !is_multisite() && !Foundation::retired()
            && class_exists(\YTForms\NewsletterRequest::class,false)
            && is_callable([\YTForms\NewsletterRequest::class,'capability'])
            && method_exists(\YTForms\NewsletterRequest::class,'current')
            && method_exists(\YTForms\NewsletterRequest::class,'projection')
            && \YTForms\NewsletterRequest::capability()===self::CONTRACT
            && NewsletterEditor::version()!=='' && VisitorContact::status()==='ready'
            && (new OptIn($db))->readiness()==='ready';
    }

    private static function fingerprint(array $data): string
    {
        return hash_hmac('sha256',serialize(['yt-news-forms-v1',get_current_blog_id(),
            home_url('/'),site_url('/'),$data]),wp_salt('auth'));
    }

    private static function hex(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[a-f0-9]{64}\z/',$value)===1;
    }

    private static function project(array $row): ?array
    {
        foreach (['id','purpose_version'] as $key) {
            $n=$row[$key]??null;
            if ((!is_string($n) && !is_int($n)) || (int)$n<1 || (string)(int)$n!==(string)$n) { return null; }
        }
        foreach (['title'=>191,'controller'=>191,'notice'=>4000] as $key=>$limit) {
            $text=$row[$key]??null;
            if (!is_string($text) || trim($text)==='' || strlen($text)>$limit || !preg_match('//u',$text)
                || preg_match('/[<>\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/',$text)) { return null; }
        }
        if (!NewsletterLanguages::valid($row['locale']??null)) { return null; }
        $notice=['title'=>$row['title'],'controller'=>$row['controller'],'notice'=>$row['notice'],
            'locale'=>$row['locale'],'list'=>(int)$row['id'],'version'=>(int)$row['purpose_version']];
        return $notice+['notice_id'=>self::fingerprint(['notice',$notice])];
    }

    private static function query($db): string
    {
        return $db->prepare("SELECT l.id,l.title,l.purpose_version,p.controller,p.notice,p.locale
            FROM %i l JOIN %i p ON p.list_id=l.id AND p.version=l.purpose_version
            WHERE l.status='active' AND l.purpose_version>0",
            $db->prefix.'yt_news_lists',$db->prefix.'yt_news_purposes');
    }

    /** Only the editor of an authorized site may enumerate the catalog. */
    public static function catalog(): array
    {
        global $wpdb;
        $old=$wpdb->suppress_errors(true);
        try {
            if (!current_user_can('manage_options') || !current_user_can('edit_theme_options')
                || !Access::can(Access::AUDIENCE) || !Access::can(Access::CONSENT) || !self::ready($wpdb)) { return []; }
            $rows=$wpdb->get_results(self::query($wpdb).' ORDER BY l.id LIMIT 1000',ARRAY_A);
            if (!is_array($rows) || $wpdb->last_error!=='') { return []; }
            return array_values(array_filter(array_map(self::project(...),$rows)));
        } catch (\Throwable) { return []; }
        finally { $wpdb->suppress_errors($old); }
    }

    private static function lookup($db,int $list,string $noticeId,bool $lock): ?array
    {
        if ($list<1 || !self::hex($noticeId)) { return null; }
        $row=$db->get_row(self::query($db).$db->prepare(' AND l.id=%d',$list).($lock?' FOR UPDATE':''),ARRAY_A);
        if (!is_array($row) || $db->last_error!=='' || !($notice=self::project($row))
            || $list!==$notice['list'] || !hash_equals($notice['notice_id'],$noticeId)) { return null; }
        return $notice;
    }

    /** Resolve only the public notice already approved for this exact binding. */
    public static function notice(int $list,string $noticeId): ?array
    {
        global $wpdb;
        $old=$wpdb->suppress_errors(true);
        try { return self::ready($wpdb) ? self::lookup($wpdb,$list,$noticeId,false) : null; }
        catch (\Throwable) { return null; }
        finally { $wpdb->suppress_errors($old); }
    }

    private static function proof(string $id,string $email,array $notice,string $requestDigest): string
    {
        return self::fingerprint(['pending',$id,$email,$notice['list'],$notice['version'],$notice['title'],
            $notice['controller'],$notice['notice'],$notice['locale'],$requestDigest]);
    }

    /** A confirmation can claim only the mailbox and notice reviewed by the visitor. */
    public static function matches(string $digest,string $id,string $email,array $notice,string $requestDigest): bool
    {
        return self::hex($digest) && self::hex($requestDigest)
            && hash_equals(self::proof($id,$email,$notice,$requestDigest),$digest);
    }

    private static function valid(array $data): bool
    {
        if (count($data)!==count(self::FIELDS) || array_diff(self::FIELDS,array_keys($data))
            || $data['site']!==get_current_blog_id() || !is_int($data['list']) || $data['list']<1
            || !is_int($data['version']) || $data['version']<1 || $data['consent']!==true
            || !NewsletterLanguages::valid($data['locale']) || !in_array($data['mode'],['subscribe','mixed'],true)
            || !is_string($data['email']) || strlen($data['email'])>254) { return false; }
        foreach (['notice_id','binding','revision','request'] as $name) {
            if (!self::hex($data[$name])) { return false; }
        }
        return true;
    }

    /**
     * The companion constructs the command after validation, never from an HTTP
     * payload. Revalidate its source revision again before publishing the pair.
     * Existing, suppressed, throttled and newly staged addresses look alike.
     */
    public static function submit(#[\SensitiveParameter] \YTForms\NewsletterRequest $command): string
    {
        global $wpdb;
        if (self::$busy || !wp_doing_ajax() || ($_SERVER['REQUEST_METHOD']??'')!=='POST') { return 'unavailable'; }
        self::$busy=true;
        $old=$wpdb->suppress_errors(true);
        try {
            if (!self::ready($wpdb) || !$command->current()) { return 'unavailable'; }
            $data=$command->projection();
            if (!is_array($data) || !self::valid($data)) { return 'invalid'; }
            $email=Subscribers::canonical($data['email']);
            if (!is_string($email) || Subscribers::isTestAddress($email) || !NewsletterProfile::mailAddress($email)) {
                return 'invalid';
            }
            $admission=self::admit($wpdb,$command,$data,$email);
            if (is_string($admission)) { return $admission; }

            // The admission transaction and both locks have ended. Never expose a
            // transport outcome to a visitor or repeat an uncertain mail attempt.
            self::$active=$admission;
            try { (new OptIn($wpdb))->sendForm($admission); }
            catch (\Throwable) { /* The durable request or attempt is visible in Subscribers. */ }
            finally { self::$active=null; }
            return 'received';
        } catch (\Throwable) { return 'unavailable'; }
        finally { $wpdb->suppress_errors($old); self::$busy=false; }
    }

    private static function admit($db,\YTForms\NewsletterRequest $command,array $data,string $email): string|self
    {
        $keys=new SuppressionKeys($db);
        $budget=new RequestBudget($db);
        $started=$done=$committing=false;
        try {
            if (!$keys->acquire()) { return 'unavailable'; }
            $session=(string)$db->get_var('SELECT CONNECTION_ID()');
            if (!ctype_digit($session) || !$keys->ownsLock($session)) { return 'unavailable'; }
            $risk=$budget->begin(true);
            if (is_wp_error($risk)) { return $risk->get_error_code()==='budget_risk'?'received':'unavailable'; }
            if ($risk!==true) { return 'unavailable'; }
            foreach (['subscribers','memberships','local_consent','lists','purposes'] as $suffix) {
                if (!Retirement::safe_table($db,$db->prefix.'yt_news_'.$suffix)) { return 'unavailable'; }
            }
            if ($db->query('START TRANSACTION')===false) { return 'unavailable'; }
            $started=true;
            $notice=self::lookup($db,$data['list'],$data['notice_id'],true);
            if (!$notice || $notice['version']!==$data['version'] || $notice['locale']!==$data['locale']
                || !RestoreGuard::openForQueue($db,$keys,$session)) { return 'unavailable'; }
            $blocked=$keys->match($email);
            if ($blocked!==false) { return $blocked===true?'received':'unavailable'; }
            $result=self::stage($db,$keys,$session,$budget,$data,$email,$notice);
            if (is_string($result)) { return $result; }
            if (!$command->current() || $command->projection()!==$data
                || !RestoreGuard::openForQueue($db,$keys,$session) || !$keys->ownsLock($session)) { return 'unavailable'; }
            $committing=true;
            if ($db->query('COMMIT')===false) { return 'uncertain'; }
            $done=true;
            if (!$keys->ownsLock($session)) { return 'uncertain'; }
            unset($notice['notice_id']);
            return new self($command,$data,$result['id'],$email,$notice,
                $result['intent'],$result['dispatch'],$result['request']);
        } catch (\Throwable) { return $committing?'uncertain':'unavailable'; }
        finally {
            if ($started && !$done) { $db->query('ROLLBACK'); }
            $budget->release();
            $keys->release();
        }
    }

    /** The suppression lock serializes signup with other subscriber writers. */
    private static function stage($db,SuppressionKeys $keys,string $session,RequestBudget $budget,
        array $data,string $email,array $notice): string|array
    {
        $people=$db->prefix.'yt_news_subscribers';
        $members=$db->prefix.'yt_news_memberships';
        $events=$db->prefix.'yt_news_local_consent';
        $list=$notice['list'];
        $version=$notice['version'];
        $now=time();
        $utc=gmdate('Y-m-d H:i:s',$now);
        $expires=gmdate('Y-m-d H:i:s',$now+LocalConsent::TTL);
        $guard=$keys->lockCondition($session);
        // The companion's opaque request binds the protected form, revision,
        // mode, list, consent and validated mailbox. Never persist its inputs.
        $request=self::fingerprint(['request',$data['request']]);
        $replay=$db->get_var($db->prepare(
            "SELECT id FROM %i WHERE source=%s AND kind='dispatch' AND digest=%s LIMIT 1",
            $events,self::SOURCE,$request));
        if ($db->last_error!=='') { return 'unavailable'; }

        $fold=hash('sha256',strtolower($email));
        $exact=hash('sha256',$email);
        $person=$db->get_row($db->prepare(
            'SELECT id,email,canonical_key,folded_key,status FROM %i WHERE folded_key=%s FOR UPDATE',
            $people,$fold),ARRAY_A);
        if ($db->last_error!=='') { return 'unavailable'; }
        if ($person===null) {
            if ($replay!==null) { return 'received'; }
            $id=wp_generate_uuid4();
            if (!Subscribers::valid_id($id)) { return 'unavailable'; }
            $added=$db->query($db->prepare(
                "INSERT INTO %i (id,email,canonical_key,folded_key,status,created_at,updated_at)
                 SELECT %s,%s,%s,%s,'unverified',%s,%s FROM (SELECT COUNT(*) AS used_slots FROM %i
                    WHERE status<>'erased') AS capacity WHERE capacity.used_slots<%d AND $guard",
                $people,$id,$email,$exact,$fold,$utc,$utc,$people,Subscribers::MAX_SUBSCRIBERS));
            if ($added!==1) { return $added===0 && $keys->ownsLock($session)?'received':'unavailable'; }
        } else {
            $id=$person['id'];
            if (!Subscribers::valid_id($id) || $person['status']!=='unverified' || $person['email']!==$email
                || $person['canonical_key']!==$exact || $person['folded_key']!==$fold) { return 'received'; }
        }

        $membership=$db->get_row($db->prepare(
            'SELECT status FROM %i WHERE subscriber_id=%s AND list_id=%d FOR UPDATE',$members,$id,$list),ARRAY_A);
        if ($db->last_error!=='') { return 'unavailable'; }
        if ($membership!==null && $membership['status']!=='pending') { return 'received'; }
        $prior=$db->get_results($db->prepare(
            'SELECT id,list_id,version,kind,state,source,created_at,expires_at,ref_id,digest,actor_id FROM %i
             WHERE subscriber_id=%s ORDER BY id DESC LIMIT 1001 FOR UPDATE',$events,$id),ARRAY_A);
        if ($db->last_error!=='' || !is_array($prior)) { return 'unavailable'; }
        if (count($prior)>995) { return 'received'; }
        foreach ($prior as $event) {
            $same=(int)$event['list_id']===$list;
            if ($event['source']!==self::SOURCE || in_array($event['kind'],['withdraw_all','hold'],true)
                || ($same && (in_array($event['kind'],['withdraw','withdrawal'],true)
                    || ($event['kind']==='grant' && (int)$event['version']===$version)))) { return 'received'; }
        }
        // A visitor can repeat a signup from a previous build. Reuse an
        // unexpired, never-attempted receipt only for this exact list, notice
        // and mailbox. The consent service locks and consumes both rows once.
        if ($membership!==null) {
            $pair=[];
            foreach ($prior as $row) {
                if ((int)$row['list_id']===$list && in_array($row['kind'],['intent','dispatch'],true)) {
                    $pair[]=$row;
                    if (count($pair)===2) { break; }
                }
            }
            if (count($pair)===2) {
                [$ticket,$receipt]=$pair;
                if ($ticket['kind']==='dispatch' && $receipt['kind']==='intent'
                    && $receipt['state']==='queued' && $ticket['state']==='queued'
                    && $receipt['source']===self::SOURCE && $ticket['source']===self::SOURCE
                    && (int)$receipt['actor_id']===0 && (int)$ticket['actor_id']===0
                    && $ticket['ref_id']===$receipt['id'] && $receipt['expires_at']>$utc
                    && (int)$receipt['version']===$version && (int)$ticket['version']===$version
                    && ($replay===null || (int)$replay===(int)$ticket['id'])
                    && self::matches($receipt['digest'],$id,$email,$notice,$ticket['digest'])) {
                    return ['id'=>$id,'intent'=>(int)$receipt['id'],'dispatch'=>(int)$ticket['id'],
                        'request'=>$ticket['digest']];
                }
            }
        }
        if ($replay!==null) { return 'received'; }
        $daily=0;
        foreach ($prior as $event) {
            $same=(int)$event['list_id']===$list;
            if ($event['kind']!=='intent' || $event['state']==='handed_off') { continue; }
            if ($event['created_at']>gmdate('Y-m-d H:i:s',$now-DAY_IN_SECONDS)) { ++$daily; }
            if ($same && ($event['created_at']>gmdate('Y-m-d H:i:s',$now-LocalConsent::COOLDOWN)
                || ((int)$event['version']===$version && in_array($event['state'],['queued','pending'],true)
                    && ($event['expires_at']===null || $event['expires_at']>$utc)))) { return 'received'; }
        }
        if ($daily>=LocalConsent::DAILY) { return 'received'; }
        $slot=$budget->reserve($session);
        if ($slot!==true) {
            return is_wp_error($slot) && $slot->get_error_code()==='budget_site'?'received':'unavailable';
        }
        if ($membership===null && $db->query($db->prepare(
            "INSERT INTO %i (subscriber_id,list_id,status,created_at,updated_at) SELECT %s,%d,'pending',%s,%s WHERE $guard",
            $members,$id,$list,$utc,$utc))!==1) { return 'unavailable'; }

        // Only a pending identity and a confirmation request. No delivery
        // attempt, token, grant or marketing message exists at this point.
        $digest=self::proof($id,$email,$notice,$request);
        $insert="INSERT INTO %i (subscriber_id,list_id,version,kind,state,source,generation,ref_id,actor_id,digest,created_at,expires_at)
            SELECT %s,%d,%d,%s,'queued',%s,0,%d,0,%s,%s,";
        if ($db->query($db->prepare($insert."%s WHERE $guard",
            $events,$id,$list,$version,'intent',self::SOURCE,0,$digest,$utc,$expires))!==1) { return 'unavailable'; }
        $intent=(int)$db->insert_id;
        if ($intent<1 || $db->query($db->prepare($insert."NULL WHERE $guard",
            $events,$id,$list,$version,'dispatch',self::SOURCE,$intent,$request,$utc))!==1) { return 'unavailable'; }
        $dispatch=(int)$db->insert_id;
        return $dispatch>$intent ? compact('id','intent','dispatch','request') : 'unavailable';
    }
}
