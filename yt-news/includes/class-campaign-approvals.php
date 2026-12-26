<?php
declare(strict_types=1);
namespace YTNews;
if (!defined('ABSPATH')) { exit; }

/** Single immutable rehearsal decision. No scheduling hook or delivery adapter. */
final class CampaignApprovals
{
    private string $table;
    private CampaignApprovalStorage $storage;
    private const MODE='local-rehearsal-v1';

    public function __construct(private $db,private Campaigns $campaigns,private CampaignAudience $audience)
    {
        $this->table=$db->prefix.'yt_news_rehearsal_approvals';
        $this->storage=new CampaignApprovalStorage($db);
    }

    public static function allowed(): bool
    {
        return Access::can(Access::CONTROL)&&Campaigns::canPrepare();
    }

    public function initialize(string $campaign,string $snapshot): bool
    {
        return self::allowed()&&Access::can(Access::SETUP)&&$this->audience->find($campaign,$snapshot)!==null
            &&$this->storage->initialize();
    }

    public function ready(): bool
    {
        return self::allowed()&&$this->storage->ready();
    }

    private static function timing(array $fields,string $now): ?array
    {
        $zone=$fields['zone'];
        if($fields['local']!==''){
            $time=CampaignTime::resolve($fields['local'],$zone,$fields['offset'],$now);
            return $time&&$time['utc']===$fields['utc']&&$time['offset']===$fields['offset']?['when'=>'later']+$time:null;
        }
        if($fields['offset']!==''||$fields['utc']!==''){return null;}
        try{
            $at=(new \DateTimeImmutable($now,new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone($zone));
            $local=$at->format('Y-m-d\TH:i');
            if(!CampaignTime::options($local,$zone)){return null;}
            return ['when'=>'now','local'=>$local,'zone'=>$zone,'offset'=>$at->format('P'),'utc'=>$now];
        }catch(\Throwable $e){return null;}
    }

    /** Bind to two existing immutable records without copying mailboxes or proof material. */
    private static function decision(array $campaign,array $snapshot,array $intent,int $actor,string $now,?string $archivedOffset=null): ?array
    {
        $time=$archivedOffset===null?self::timing($intent,$now):CampaignTime::recorded($intent,$now,$archivedOffset);
        if(!$time||$snapshot['counts']['unique']<1||!hash_equals($intent['digest'],$snapshot['digest'])){return null;}
        return [
            'mode'=>self::MODE,'intent'=>$intent,'actor'=>$actor,'approved_at'=>$now,
            'artifact'=>$campaign['artifact_digest'],'artifact_hash'=>$campaign['artifact_hash'],
            'draft'=>(int)$campaign['draft_id'],'revision'=>(int)$campaign['draft_revision'],
            'route'=>$campaign['route_intent'],'adapter'=>'disabled-v1',
            'unique'=>$snapshot['counts']['unique'],'timing'=>$time,'batch'=>20,'per_minute'=>20,'per_hour'=>1000
        ];
    }

    private static function valid(array $intent): bool
    {
        if(array_keys($intent)!==['campaign','snapshot','digest','request_id','local','zone','offset','utc']){return false;}
        foreach($intent as $v){if(!is_string($v)||strlen($v)>100){return false;}}
        return Campaigns::validId($intent['campaign'])&&Campaigns::validId($intent['snapshot'])
            &&Campaigns::validId($intent['request_id'])&&CampaignAudiencePlan::hex($intent['digest']);
    }

    /** null means empty, false means unreadable, corrupt or retired. */
    public function history(string $id,?RehearsalWorker $worker=null,bool $verifyImages=false): array|false|null
    {
        if(!Campaigns::validId($id)||!$this->campaigns->canRead($id,$worker)
            ||($worker===null&&!$this->storage->ready())){return false;}
        $old=$this->db->suppress_errors(true);
        try{
            $row=$this->db->get_row($this->db->prepare(
                'SELECT campaign_id,snapshot_id,request_id,actor_id,approved_at,digest,IF(OCTET_LENGTH(payload)<=4096,payload,NULL) AS payload FROM %i WHERE campaign_id=%s',
                $this->table,$id),ARRAY_A);
            if($this->db->last_error!==''){return false;}
            if($row===null){return null;}
            $raw=$row['payload'];
            if(!is_string($raw)||!hash_equals(hash('sha256',$raw),$row['digest'])){return false;}
            $saved=json_decode($raw,true,8);
            $intent=$saved['intent']??null;
            if(!is_array($intent)||!self::valid($intent)||$id!==$intent['campaign']||$row['campaign_id']!==$id
                ||$row['snapshot_id']!==$intent['snapshot']||$row['request_id']!==$intent['request_id']||(int)$row['actor_id']<1){return false;}
            $pair=$this->audience->frozenPair($id,$intent['snapshot'],$worker);
            if(!$pair){return false;}
            ['campaign'=>$c,'snapshot'=>$s]=$pair;
            if($verifyImages&&!NewsletterMedia::unchanged($c['artifact']->images)){return false;}
            $offset=$saved['timing']['offset']??null;
            if(!is_string($offset)){return false;}
            $expected=self::decision($c,$s,$intent,(int)$row['actor_id'],$row['approved_at'],$offset);
            return $expected&&CampaignAudiencePlan::encode($expected)===$raw?$expected:false;
        }finally{$this->db->suppress_errors($old);}
    }

    public function candidate(string $campaign,string $snapshot): ?array
    {
        return self::allowed()&&NewsletterApprovals::open($this->db,$campaign)
            ?$this->audience->find($campaign,$snapshot):null;
    }

    /** Read-only eligibility check for the final review. Publication repeats it under locks. */
    public function current(array $campaign,array $snapshot): bool
    {
        if(!$this->ready()||$snapshot['counts']['unique']<1||$campaign['id']!==$snapshot['campaign']){return false;}
        $current=$this->audience->review($campaign['id'],array_column($snapshot['lists'],'id'));
        return !is_wp_error($current)&&hash_equals($snapshot['digest'],$current['digest'])
            &&NewsletterMedia::unchanged($campaign['artifact']->images);
    }

    private function lockContext(array $intent,array $ids): bool
    {
        $db=$this->db;
        $prefix=$db->prefix.'yt_news_';
        // These are locking reads. Delay the consistent read until all input ranges are held.
        foreach(['campaigns'=>$intent['campaign'],'audience_snapshots'=>$intent['snapshot']] as $table=>$id){
            if($db->get_var($db->prepare('SELECT id FROM %i WHERE id=%s FOR UPDATE',$prefix.$table,$id))!==$id||$db->last_error!==''){return false;}
        }
        $zone=$db->get_results($db->prepare(
            "SELECT option_name,option_value FROM %i WHERE option_name IN ('timezone_string','gmt_offset') FOR UPDATE",$db->options),ARRAY_A);
        if(!is_array($zone)||$db->last_error!==''){return false;}
        $options=array_column($zone,'option_value','option_name');
        $name=$options['timezone_string']??'';
        if($name===''){
            if(!is_numeric($options['gmt_offset']??null)){return false;}
            $minutes=(int)round((float)$options['gmt_offset']*60);
            $name=sprintf('%s%02d:%02d',$minutes<0?'-':'+',intdiv(abs($minutes),60),abs($minutes)%60);
        }
        return $intent['zone']===$name&&CampaignApprovalLocks::acquire($db,$ids);
    }

    public function approve(array $intent,bool $ack,?\WP_Error &$articleIssue = null): bool
    {
        $articleIssue = null;
        if(!$ack||!self::valid($intent)||!$this->ready()){return false;}
        $id=$intent['campaign'];$actor=get_current_user_id();
        $existing=$this->history($id);
        if($existing!==null){
            return is_array($existing)&&$existing['actor']===$actor&&$existing['intent']===$intent;
        }
        $snapshot=$this->candidate($id,$intent['snapshot']);
        if(!$snapshot||$actor<1||$intent['zone']!==wp_timezone_string()||!hash_equals($snapshot['digest'],$intent['digest'])){return false;}
        $reviewed = $this->campaigns->find($id);
        if (!$reviewed) { return false; }
        $articles = CampaignApprovalLocks::reviewArticles($this->db, $reviewed, $articleIssue);
        if ($articles === null) { return false; }
        $ids=array_column($snapshot['lists'],'id');
        $db=$this->db;$old=$db->suppress_errors(true);
        $keys=new SuppressionKeys($db);$started=false;$locked=false;
        try{
            $session=(string)$db->get_var('SELECT CONNECTION_ID()');
            if(!preg_match('/\A[1-9][0-9]{0,19}\z/',$session)||!($locked=$keys->acquire())
                ||$db->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ')===false
                ||$db->query('START TRANSACTION')===false){return false;}
            $started=true;
            if(!$this->lockContext($intent,$ids)
                || ($articles && CampaignApprovalLocks::articleState($db, $reviewed, true) !== $articles)
                || (string)$db->get_var('SELECT CONNECTION_ID()')!==$session){return false;}
            $campaign=$this->campaigns->find($id);
            $snapshot=$this->candidate($id,$intent['snapshot']);
            if(!$campaign||!$snapshot||$campaign['artifact_hash']!==$reviewed['artifact_hash']
                || !hash_equals($snapshot['digest'],$intent['digest'])
                ||!$this->audience->matchesLocked($id,$ids,$intent['digest'],$keys)
                ||!NewsletterMedia::unchanged($campaign['artifact']->images)){return false;}
            if(!$this->ready()||get_current_user_id()!==$actor||wp_timezone_string()!==$intent['zone']){return false;}
            $now=gmdate('Y-m-d H:i:s');
            $plan=self::decision($campaign,$snapshot,$intent,$actor,$now);
            if(!$plan||!($raw=CampaignAudiencePlan::encode($plan))||strlen($raw)>4096){return false;}
            $guard=Retirement::session_condition($session);
            $n=$db->query($db->prepare(
                'INSERT INTO %i (campaign_id,snapshot_id,request_id,actor_id,approved_at,digest,payload)
                 SELECT %s,%s,%s,%d,%s,%s,%s WHERE '.$guard,
                $this->table,$id,$intent['snapshot'],$intent['request_id'],$actor,$now,hash('sha256',$raw),$raw));
            if($n!==1||$db->query('COMMIT')===false){return false;}
            $started=false;
            return (string)$db->get_var('SELECT CONNECTION_ID()')===$session&&$this->history($id)===$plan;
        }finally{
            if($started){$db->query('ROLLBACK');}
            if($locked){$keys->release();}
            $db->suppress_errors($old);
        }
    }
}
