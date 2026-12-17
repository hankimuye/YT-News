<?php
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/** Read-only installation checks; not a delivery test or a complete acceptance suite. */
final class DiagnosticsAdmin
{
    public function __construct(private $db,private Foundation $foundation,private Subscribers $sub,private PurposeImport $purpose){}
    private function allowed(): bool {return Access::can(Access::SETUP)&&Access::can(Access::ACTIVITY);}
    public function register(): void {add_action('admin_menu',[$this,'menu'],70);}
    public function menu(): void {
        if(!$this->allowed()){return;}
        $hook=add_submenu_page('yt-news',__('Diagnostics','yt-news'),__('Diagnostics','yt-news'),Access::ACTIVITY,'yt-news-diagnostics',[$this,'page']);
        if(is_string($hook)){add_action('load-'.$hook,static function(): void {if(!headers_sent()){nocache_headers();header('Cache-Control: no-store, private, max-age=0');}});}
    }
    private function readiness_state(array $value): string {
        if(($value['ready']??false)===true){return 'ready';}
        return ($value['phase']??$value['reason']??'')==='uninitialized'?'not_initialized':'attention';
    }
    private function table_state($value): string {
        return is_string($value)?'ready':($value===null?'not_initialized':'attention');
    }
    private function named_state(string $state): string {
        return match($state){'ready'=>'ready','uninitialized'=>'not_initialized',default=>'attention'};
    }
    private function check(string $sql,array $args=[]): string {
        $p=$this->db->suppress_errors(true);
        try{
            $statement=$args?$this->db->prepare($sql,...$args):$sql;
            if(!is_string($statement)||$statement===''){return 'not_checked';}
            $found=$this->db->get_var($statement);
            if($this->db->last_error!==''){return 'not_checked';}
            // SELECT 1 LIMIT 1: a row means an inconsistency was found.
            return $found===null?'ready':($found==='1'||$found===1?'attention':'not_checked');
        }finally{$this->db->suppress_errors($p);}
    }
    private function valid_names(array $tables): bool {
        foreach($tables as $t){if(strlen($t)>64||!preg_match('/^[A-Za-z0-9_]+$/D',$t)){return false;}}
        return true;
    }
    private function report(): array {
        $checks=[];$labels=[];
        $add=static function(string $id,string $label,string $status) use (&$checks,&$labels): void {$checks[$id]=$status;$labels[$id]=$label;};
        $f=$this->foundation->readiness();$s=$this->sub->readiness();$p=$this->purpose->readiness();
        $add('foundation',__('Mailing-list storage','yt-news'),$this->readiness_state($f));
        $add('subscribers',__('Subscriber and membership storage','yt-news'),$this->readiness_state($s));
        $add('notices',__('Consent notice storage','yt-news'),$this->readiness_state($p));
        $add('consent_test',__('Double opt-in test storage','yt-news'),$this->table_state(ConsentTest::privacy_table($this->db)));
        $add('local_consent',__('Consent lifecycle storage','yt-news'),$this->table_state(LocalConsent::privacy_table($this->db)));
        $add('legacy_evidence',__('Previous consent review storage','yt-news'),$this->table_state(LegacyEvidence::privacy_table($this->db)));
        $add('request_budget',__('Request protection storage','yt-news'),$this->named_state((new RequestBudget($this->db))->status()));
        $add('privacy_requests',__('Privacy request storage','yt-news'),$this->table_state(PrivacyRequests::privacy_table($this->db)));
        $add('suppression_protection',__('Re-import protection key','yt-news'),$s['ready']?$this->named_state($this->sub->marker_status()):'not_checked');
        $state=get_option(Foundation::STATE,[]);
        $add('dispatch_inhibited',__('Delivery locked','yt-news'),is_array($state)&&($state['dispatch_inhibited']??false)===true?'ready':'attention');

        $people=$this->db->prefix.'yt_news_subscribers';$members=$this->db->prefix.'yt_news_memberships';
        $lists=$this->db->prefix.'yt_news_lists';$notices=$this->db->prefix.'yt_news_purposes';
        $safe=$s['ready']&&$f['ready']&&$this->valid_names([$people,$members,$lists,$notices]);
        $add('membership_links',__('All membership records have a subscriber and list','yt-news'),$safe?$this->check('SELECT 1 FROM `'.$members.'` m LEFT JOIN `'.$people.'` p ON p.id=m.subscriber_id LEFT JOIN `'.$lists.'` l ON l.id=m.list_id WHERE p.id IS NULL OR l.id IS NULL LIMIT 1'):'not_checked');
        $add('erased_addresses',__('Removed subscriber records contain no email address','yt-news'),$safe?$this->check('SELECT 1 FROM `'.$people.'` WHERE status=%s AND email<>%s LIMIT 1',['erased','']):'not_checked');
        $add('erased_memberships',__('Removed subscribers have no list associations','yt-news'),$safe?$this->check('SELECT 1 FROM `'.$members.'` m JOIN `'.$people.'` p ON p.id=m.subscriber_id WHERE p.status=%s LIMIT 1',['erased']):'not_checked');
        $add('subscriber_states',__('Subscriber status values are recognized','yt-news'),$safe?$this->check('SELECT 1 FROM `'.$people.'` WHERE status NOT IN (%s,%s,%s,%s) LIMIT 1',['unverified','review','suppressed','erased']):'not_checked');
        $add('test_addresses_only',__('Stored addresses end in .invalid (test data)','yt-news'),$safe?$this->check('SELECT 1 FROM `'.$people.'` WHERE status<>%s AND LOWER(email) NOT LIKE %s LIMIT 1',['erased','%.invalid']):'not_checked');
        $add('purpose_links',__('Current consent notice versions exist','yt-news'),$safe&&$p['ready']?$this->check('SELECT 1 FROM `'.$lists.'` l LEFT JOIN `'.$notices.'` n ON n.list_id=l.id AND n.version=l.purpose_version WHERE l.purpose_version>0 AND n.list_id IS NULL LIMIT 1'):'not_checked');
        return ['checks'=>$checks,'labels'=>$labels];
    }
    public function page(): void {
        if(!$this->allowed()){wp_die(esc_html__('Permission denied.','yt-news'),'', ['response'=>403]);}
        $r=$this->report();$checks=$r['checks'];
        $labels=['ready'=>__('OK','yt-news'),'not_initialized'=>__('Not initialized','yt-news'),'attention'=>__('Needs attention','yt-news'),'not_checked'=>__('Not checked','yt-news')];
        $colors=['ready'=>'#008a20','not_initialized'=>'#646970','attention'=>'#b32d2e','not_checked'=>'#996800'];
        echo '<div class="wrap"><h1>'.esc_html__('Diagnostics','yt-news').'</h1><p>'.esc_html__('Read-only checks of this installation. No data is changed and no email is sent.','yt-news').'</p>';
        echo '<div style="max-width:1000px;background:#fff;border:1px solid #dcdcde;border-radius:6px;padding:20px;margin-top:16px"><h2 style="margin-top:0">'.esc_html__('Installation checks','yt-news').'</h2>';
        echo '<table class="widefat striped"><thead><tr><th scope="col">'.esc_html__('Check','yt-news').'</th><th scope="col">'.esc_html__('Result','yt-news').'</th></tr></thead><tbody>';
        foreach($checks as $id=>$status){printf('<tr><th scope="row">%s</th><td><strong style="color:%s">%s</strong></td></tr>',esc_html($r['labels'][$id]),esc_attr($colors[$status]),esc_html($labels[$status]));}
        echo '</tbody></table><p>'.esc_html__('Not initialized means a feature has not been set up yet. A warning does not automatically repair or delete anything.','yt-news').'</p>';
        echo '<p><a class="button" href="'.esc_url(admin_url('admin.php?page=yt-news-diagnostics')).'">'.esc_html__('Refresh checks','yt-news').'</a></p></div>';
        $json=wp_json_encode(['format'=>'yt-news-diagnostics-v1','recorded_utc'=>gmdate('Y-m-d H:i:s'),'checks'=>$checks],JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES);
        if(is_string($json)){
            echo '<details style="max-width:1000px;margin-top:16px"><summary>'.esc_html__('Copy diagnostic report','yt-news').'</summary><p>'.esc_html__('Contains check codes and statuses only; no addresses, passwords, database names, paths or secret keys.','yt-news').'</p><textarea readonly class="large-text code" rows="19" aria-label="'.esc_attr__('Diagnostic report','yt-news').'">'.esc_textarea($json).'</textarea></details>';
        }
        echo '<p class="description">'.esc_html__('These checks do not prove full runtime, security, backup or delivery readiness.','yt-news').'</p></div>';
    }
}
