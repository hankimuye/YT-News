<?php
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/** Read-only, redacted view of existing synthetic workflow records, not an immutable audit log. */
final class ActivityAdmin
{
    const LIMIT=50;
    public function __construct(private $db,private Subscribers $sub){}
    private function allowed(): bool { return Access::can(Access::ACTIVITY); }
    public function register(): void {add_action('admin_menu',[$this,'menu'],60);}
    public function menu(): void {
        if(!$this->allowed()){return;}
        $hook=add_submenu_page('yt-news',__('Activity','yt-news'),__('Activity','yt-news'),Access::ACTIVITY,'yt-news-activity',[$this,'page']);
        if(is_string($hook)){
            add_action('load-'.$hook,static function(): void {if(!headers_sent()){nocache_headers();header('Cache-Control: no-store, private, max-age=0');}});
        }
    }
    private function status_label(string $value): string {
        $labels=[
            'pending'=>__('Pending','yt-news'),'verified'=>__('Test identity reviewed','yt-news'),
            'confirmed'=>__('Simulation confirmed','yt-news'),'consumed'=>__('Authorization consumed','yt-news'),
            'revoked'=>__('Revoked','yt-news'),'expired'=>__('Expired','yt-news'),'cancelled'=>__('Cancelled','yt-news'),
            'recorded'=>__('Recorded','yt-news'),'reviewed'=>__('Reviewed','yt-news'),
            'objection'=>__('Objection block','yt-news'),'complaint'=>__('Complaint block','yt-news'),
            'provider_hold'=>__('Provider hold','yt-news'),'uncertain'=>__('Protective hold','yt-news')
        ];
        return $labels[$value]??__('Unrecognized state','yt-news');
    }
    private function local_label(string $kind): string {
        $labels=[
            'intent'=>__('Consent request','yt-news'),'assert'=>__('Simulated agreement','yt-news'),
            'grant'=>__('Simulated confirmation','yt-news'),'withdraw'=>__('List withdrawal','yt-news'),
            'withdraw_all'=>__('Site-wide withdrawal','yt-news'),'hold'=>__('Protective block','yt-news'),
            'legacy_grant'=>__('Reviewed previous consent','yt-news')
        ];
        return $labels[$kind]??__('Unrecognized activity','yt-news');
    }
    private function privacy_label(string $kind): string {
        return match($kind){
            'export'=>__('Data export request','yt-news'),
            'rectify'=>__('Email correction request','yt-news'),
            'erase'=>__('Test erasure request','yt-news'),
            default=>__('Unrecognized request','yt-news')
        };
    }
    private function date_label($value): string {
        // Only expected UTC timestamps are displayed. No unexpected database strings.
        return is_string($value)&&preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}$/D',$value)?$value:'—';
    }
    private function rows(string $type) {
        if(!$this->allowed()||!$this->sub->readiness()['ready']){return false;}
        $p=$this->db->suppress_errors(true);
        try{
            // The schema-qualified table helpers return null for never-initialized stores.
            $table=match($type){
                'local'=>LocalConsent::privacy_table($this->db),
                'test'=>ConsentTest::privacy_table($this->db),
                'privacy'=>PrivacyRequests::privacy_table($this->db),
                default=>false
            };
            if($table===null){return null;}
            if(!is_string($table)){return false;}
            // Do not select email, IDs, list labels, actor data, evidence references or digests.
            $sql=match($type){
                'local'=>$this->db->prepare('SELECT kind,state,created_at AS recorded_at,expires_at FROM `'.$table.'` WHERE source=%s AND kind<>%s ORDER BY id DESC LIMIT %d','fixture','probe',self::LIMIT),
                'test'=>$this->db->prepare('SELECT status AS state,COALESCE(confirmed_at,issued_at) AS recorded_at,expires_at FROM `'.$table.'` WHERE status<>%s ORDER BY recorded_at DESC,subscriber_id,list_id,version LIMIT %d','probe',self::LIMIT),
                'privacy'=>$this->db->prepare('SELECT kind,status AS state,COALESCE(closed_at,verified_at,created_at) AS recorded_at,expires_at FROM `'.$table.'` ORDER BY recorded_at DESC,id DESC LIMIT %d',self::LIMIT)
            };
            $rows=$this->db->get_results($sql,ARRAY_A);
            return is_array($rows)&&$this->db->last_error===''?$rows:false;
        }finally{$this->db->suppress_errors($p);}
    }
    private function section(string $type,string $title,string $description): void {
        echo '<section style="background:#fff;border:1px solid #dcdcde;border-radius:6px;padding:20px;margin:16px 0"><h2 style="margin-top:0">'.esc_html($title).'</h2><p>'.esc_html($description).'</p>';
        $rows=$this->rows($type);
        if($rows===false){echo '<p>'.esc_html__('Activity unavailable. Check storage readiness.','yt-news').'</p></section>';return;}
        if($rows===null||!$rows){echo '<p>'.esc_html__('No activity recorded yet.','yt-news').'</p></section>';return;}
        echo '<table class="widefat striped"><thead><tr><th scope="col">'.esc_html__('Activity','yt-news').'</th><th scope="col">'.esc_html__('Recorded (UTC)','yt-news').'</th><th scope="col">'.esc_html__('Current status','yt-news').'</th></tr></thead><tbody>';
        $now=gmdate('Y-m-d H:i:s');
        foreach($rows as $row){
            $state=(string)$row['state'];
            if(in_array($state,['pending','verified'],true)&&is_string($row['expires_at'])&&$row['expires_at']<=$now){$state='expired';}
            $label=match($type){
                'local'=>$this->local_label((string)$row['kind']),
                'privacy'=>$this->privacy_label((string)$row['kind']),
                default=>__('Double opt-in test','yt-news')
            };
            printf('<tr><td>%s</td><td>%s</td><td>%s</td></tr>',esc_html($label),esc_html($this->date_label($row['recorded_at'])),esc_html($type==='privacy'&&$state==='consumed'&&$row['kind']==='rectify'?__('Correction completed','yt-news'):($type==='privacy'&&$state==='consumed'&&$row['kind']==='erase'?__('Erasure completed','yt-news'):$this->status_label($state))));
        }
        echo '</tbody></table></section>';
    }
    public function page(): void {
        if(!$this->allowed()){wp_die(esc_html__('Permission denied.','yt-news'),'', ['response'=>403]);}
        echo '<div class="wrap"><h1>'.esc_html__('Activity','yt-news').'</h1><p>'.esc_html__('Recent test activity, without subscriber identities. This is a view of existing records, not a complete audit trail.','yt-news').'</p>';
        if(!$this->sub->readiness()['ready']){
            echo '<p>'.esc_html__('Subscriber storage is not ready.','yt-news').' <a href="'.esc_url(admin_url('admin.php?page=yt-news')).'">'.esc_html__('Overview','yt-news').'</a></p></div>';return;
        }
        echo '<div style="max-width:1100px">';
        $this->section('local',__('Consent lifecycle','yt-news'),__('Latest 50 fixture events by creation order; statuses can change after the recorded time.','yt-news'));
        $this->section('privacy',__('Privacy requests','yt-news'),__('Latest 50 test requests by their most recent recorded lifecycle timestamp.','yt-news'));
        $this->section('test',__('Consent tests','yt-news'),__('Latest 50 test records by issue or confirmation time.','yt-news'));
        echo '</div></div>';
    }
}
