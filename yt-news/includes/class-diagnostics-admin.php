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
        $add('privacy_audit',__('Privacy journal storage','yt-news'),$this->named_state(AuditTrail::status($this->db)));
        $add('suppression_protection',__('Re-import protection key','yt-news'),$s['ready']?$this->named_state($this->sub->marker_status()):'not_checked');
        $add('visitor_contact',__('Visitor contact page configured','yt-news'),VisitorContact::status()==='ready'?'ready':'attention');
        $add('retention_policy',__('Retention review periods','yt-news'),RetentionPolicy::read($this->db)!==null?'ready':'attention');
        $maintenance=ExpiryMaintenance::report();
        $add('expiry_housekeeping',__('Optional expiry housekeeping','yt-news'),$maintenance['state']==='attention'?'attention':($maintenance['state']==='ready'?'ready':'not_checked'));
        $state=get_option(Foundation::STATE,[]);
        $add('dispatch_inhibited',__('Legacy delivery disabled','yt-news'),is_array($state)&&($state['dispatch_inhibited']??false)===true?'ready':'attention');

        $people=$this->db->prefix.'yt_news_subscribers';$members=$this->db->prefix.'yt_news_memberships';
        $lists=$this->db->prefix.'yt_news_lists';$notices=$this->db->prefix.'yt_news_purposes';
        $safe=$s['ready']&&$f['ready']&&$this->valid_names([$people,$members,$lists,$notices]);
        $add('membership_links',__('All membership records have a subscriber and list','yt-news'),$safe?$this->check('SELECT 1 FROM `'.$members.'` m LEFT JOIN `'.$people.'` p ON p.id=m.subscriber_id LEFT JOIN `'.$lists.'` l ON l.id=m.list_id WHERE p.id IS NULL OR l.id IS NULL LIMIT 1'):'not_checked');
        $add('erased_addresses',__('Removed subscriber records contain no email address','yt-news'),$safe?$this->check('SELECT 1 FROM `'.$people.'` WHERE status=%s AND email<>%s LIMIT 1',['erased','']):'not_checked');
        $add('erased_memberships',__('Removed subscribers have no list associations','yt-news'),$safe?$this->check('SELECT 1 FROM `'.$members.'` m JOIN `'.$people.'` p ON p.id=m.subscriber_id WHERE p.status=%s LIMIT 1',['erased']):'not_checked');
        $add('subscriber_states',__('Subscriber status values are recognized','yt-news'),$safe?$this->check('SELECT 1 FROM `'.$people.'` WHERE status NOT IN (%s,%s,%s,%s) LIMIT 1',['unverified','review','suppressed','erased']):'not_checked');
        $isolation=$safe?'ready':'not_checked';
        foreach(['consent_test'=>'consent_test','local_consent'=>'local_consent','legacy_evidence'=>'legacy_fixture'] as $check=>$suffix){
            if(!$safe){break;}
            if($checks[$check]==='not_initialized'){continue;}
            $table=$this->db->prefix.'yt_news_'.$suffix;
            $result=$checks[$check]==='ready'&&$this->valid_names([$table])
                ?$this->check('SELECT 1 FROM `'.$people.'` p JOIN `'.$table.'` t ON t.subscriber_id=p.id WHERE p.status<>%s AND '
                    .($suffix==='local_consent'?"((LOWER(p.email) LIKE %s) = (t.source='double_opt_in'))":'LOWER(p.email) NOT LIKE %s')
                    .' LIMIT 1',['erased','%.invalid'])
                :'not_checked';
            if($result==='attention'){$isolation='attention';break;}
            if($result!=='ready'){$isolation='not_checked';}
        }
        $add('test_consent_isolated',__('Real addresses have no test consent records','yt-news'),$isolation);
        $add('purpose_links',__('Current consent notice versions exist','yt-news'),$safe&&$p['ready']?$this->check('SELECT 1 FROM `'.$lists.'` l LEFT JOIN `'.$notices.'` n ON n.list_id=l.id AND n.version=l.purpose_version WHERE l.purpose_version>0 AND n.list_id IS NULL LIMIT 1'):'not_checked');
        return ['checks'=>$checks,'labels'=>$labels];
    }
    /** Count only known tables whose existing readiness checks passed. Never infer zero on failure. */
    private function inventory(array $checks): void {
        if(!Access::can(Access::PRIVACY)){return;}
        $tables=[
            ['foundation','yt_news_lists',__('Mailing lists','yt-news')],
            ['subscribers','yt_news_subscribers',__('Subscriber records (including blocks and removed-address markers)','yt-news')],
            ['subscribers','yt_news_memberships',__('List associations','yt-news')],
            ['notices','yt_news_purposes',__('Consent notice versions','yt-news')],
            ['consent_test','yt_news_consent_test',__('Double opt-in test records','yt-news')],
            ['local_consent','yt_news_local_consent',__('Consent records and withdrawals (including tests)','yt-news')],
            ['legacy_evidence','yt_news_legacy_fixture',__('Reviewed consent test records','yt-news')],
            ['request_budget','yt_news_request_budget',__('Request protection buckets','yt-news')],
            ['privacy_requests','yt_news_privacy_requests',__('Privacy request records','yt-news')],
            ['privacy_audit','yt_news_privacy_audit',__('Privacy journal entries','yt-news')],
        ];
        echo '<details open style="max-width:1000px;margin-top:20px"><summary style="cursor:pointer;font-size:15px;font-weight:600">'.esc_html__('Stored data inventory','yt-news').'</summary>';
        echo '<p>'.esc_html__('Counts of records in known YT News tables, for planning backup and removal. Not a backup or a deletion command. Counts are taken individually and can change.','yt-news').'</p>';
        echo '<table class="widefat striped"><thead><tr><th scope="col">'.esc_html__('Data','yt-news').'</th><th scope="col">'.esc_html__('Records','yt-news').'</th></tr></thead><tbody>';
        $previous=$this->db->suppress_errors(true);
        try{
            foreach($tables as [$check,$suffix,$label]){
                if ($check==='consent_test' && !isset($checks[$check])) { continue; }
                $table=$this->db->prefix.$suffix;
                $display=__('Not checked','yt-news');
                if(($checks[$check]??'')==='ready'&&$this->valid_names([$table])){
                    // Only a fixed plugin-owned identifier; no user input or row payload.
                    $n=$this->db->get_var('SELECT COUNT(*) FROM `'.$table.'`');
                    if($this->db->last_error===''&&(is_string($n)||is_int($n))&&preg_match('/^[0-9]+$/D',(string)$n)){
                        $display=(string)$n;
                    }
                }
                printf('<tr><th scope="row">%s</th><td>%s</td></tr>',esc_html($label),esc_html($display));
            }
        }finally{$this->db->suppress_errors($previous);}
        echo '</tbody></table><h3>'.esc_html__('Other data to preserve','yt-news').'</h3>';
        echo '<ul style="list-style:disc;padding-left:22px"><li>'.esc_html__('YT News configuration and schema readiness options.','yt-news').'</li><li>'.esc_html__('The private suppression key, if configured, stored separately from the database.','yt-news').'</li><li>'.esc_html__('Temporary import previews, backups and any exported files, where present.','yt-news').'</li></ul>';
        echo '<p>'.esc_html__('Deactivating or removing the plugin does not erase stored records. Never remove the suppression key or restore an older database without reconciling blocked and removed subscribers. A complete site-data purge requires a separate authorized operation; none is performed here.','yt-news').'</p></details>';
    }

    public function page(): void {
        if(!$this->allowed()){wp_die(esc_html__('Permission denied.','yt-news'),'', ['response'=>403]);}
        $r=$this->report();$checks=$r['checks'];
        $labels=['ready'=>__('OK','yt-news'),'not_initialized'=>__('Not initialized','yt-news'),'attention'=>__('Needs attention','yt-news'),'not_checked'=>__('Not checked','yt-news')];
        $colors=['ready'=>'#008a20','not_initialized'=>'#646970','attention'=>'#b32d2e','not_checked'=>'#996800'];
        echo '<div class="wrap"><h1>'.esc_html__('Diagnostics','yt-news').'</h1><p>'.esc_html__('Read-only checks of this installation. No data is changed and no email is sent.','yt-news').'</p>';
        $json=wp_json_encode(['format'=>'yt-news-diagnostics-v1','build'=>Foundation::build(),'recorded_utc'=>gmdate('Y-m-d H:i:s'),'checks'=>$checks],JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES);
        if(is_string($json)){
            echo '<section style="max-width:1000px;margin:16px 0"><button hidden class="button button-primary" type="button" id="yt-news-copy">'.esc_html__('Copy diagnostic report','yt-news').'</button> ';
            echo '<span id="yt-news-copied" role="status" aria-live="polite" data-ok="'.esc_attr__('Report copied. You can paste it into the chat.','yt-news').'" data-manual="'.esc_attr__('Select and copy the report below.','yt-news').'"></span>';
            echo '<details id="yt-news-diagnostic-details" style="margin-top:12px"><summary>'.esc_html__('View diagnostic report','yt-news').'</summary><p>'.esc_html__('Only the build, time and check results are included. No addresses, paths, passwords or keys.','yt-news').'</p><textarea id="yt-news-report" readonly class="large-text code" rows="12" aria-label="'.esc_attr__('Diagnostic report','yt-news').'">'.esc_textarea($json).'</textarea></details></section>';
            echo <<<'HTML'
<script>
(() => {
    const button = document.getElementById('yt-news-copy');
    const report = document.getElementById('yt-news-report');
    const status = document.getElementById('yt-news-copied');
    button.hidden = false;
    button.addEventListener('click', async () => {
        try {
            await navigator.clipboard.writeText(report.value);
            status.textContent = status.dataset.ok;
        } catch {
            document.getElementById('yt-news-diagnostic-details').open = true;
            report.focus();
            report.select();
            status.textContent = status.dataset.manual;
        }
    });
})();
</script>
HTML;
        }
        echo '<div style="max-width:1000px;background:#fff;border:1px solid #dcdcde;border-radius:6px;padding:20px;margin-top:16px"><h2 style="margin-top:0">'.esc_html__('Installation checks','yt-news').'</h2>';
        echo '<table class="widefat striped"><thead><tr><th scope="col">'.esc_html__('Check','yt-news').'</th><th scope="col">'.esc_html__('Result','yt-news').'</th></tr></thead><tbody>';
        // Keep the report schema and any legacy store warnings, even after the alpha tools retire.
        if (!Foundation::alpha() && $checks['consent_test']==='not_initialized') { unset($checks['consent_test']); }
        foreach($checks as $id=>$status){printf('<tr><th scope="row">%s</th><td><strong style="color:%s">%s</strong></td></tr>',esc_html($r['labels'][$id]),esc_attr($colors[$status]),esc_html($labels[$status]));}
        echo '</tbody></table><p>'.esc_html__('Not initialized means a feature has not been set up yet. A warning does not automatically repair or delete anything.','yt-news').'</p>';
        if($checks['privacy_audit']==='not_initialized'&&Access::can(Access::ACTIVITY)){
            echo '<p>'.esc_html__('Privacy journal is not enabled. Open Reports and select Enable privacy journal.','yt-news').' <a href="'.esc_url(admin_url('admin.php?page=yt-news-activity')).'">'.esc_html__('Open Reports','yt-news').'</a></p>';
        }
        if($checks['test_consent_isolated']==='attention'){
            echo '<p>'.esc_html__('A real address has test consent history. Check the subscriber records before sending.','yt-news').'</p>';
        }
        echo '<p><a class="button" href="'.esc_url(admin_url('admin.php?page=yt-news-diagnostics')).'">'.esc_html__('Refresh checks','yt-news').'</a></p></div>';
        if(Access::can(Access::PRIVACY)){
            if(isset($_GET['inventory'])&&$_GET['inventory']==='1'){
                $this->inventory($checks);
            }else{
                echo '<p><a class="button" href="'.esc_url(admin_url('admin.php?page=yt-news-diagnostics&inventory=1')).'">'.esc_html__('Review stored data inventory','yt-news').'</a></p>';
            }
        }
        if(Access::can(Access::PRIVACY)){
            echo '<section style="max-width:1000px;background:#fff;border:1px solid #dcdcde;border-radius:6px;padding:20px;margin-top:16px"><h2 style="margin-top:0">'.esc_html__('Recovery checkpoint','yt-news').'</h2><p>'.esc_html__('Disable automatic expiry housekeeping in Settings before backing up, then generate and save a private checkpoint. After restoring to isolated staging with the same site identity and salts, generate it again and compare. A matching checkpoint is not a backup or proof of recovery completeness. Keep the database, private key and configuration backed up separately.','yt-news').'</p>';
            if(get_option(Campaigns::STATE,false)!==false){
                echo '<p>'.esc_html__('Storage for mailings has been set up or partially set up. The earlier recovery and removal tools cannot handle saved mailings. Keep a full database backup.','yt-news').'</p>';
            }elseif(isset($_GET['checkpoint'])&&$_GET['checkpoint']==='1'){
                $r=(new Recovery($this->db,$this->foundation,$this->sub,$this->purpose))->checkpoint();
                if(is_wp_error($r)){echo '<p>'.esc_html($r->get_error_code()==='recovery_maintenance'?__('Disable expiry housekeeping in YT News → Settings before generating a checkpoint.','yt-news'):__('Checkpoint unavailable. Check storage, protection key and hold status; a table may exceed the development limit.','yt-news')).'</p>';}
                else{
                    $encoded=wp_json_encode($r,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES);
                    echo '<textarea readonly class="large-text code" rows="20" aria-label="'.esc_attr__('Recovery checkpoint','yt-news').'">'.esc_textarea($encoded).'</textarea>';
                    if (Foundation::alpha()) {
                        echo '<p>'.esc_html($r['fixture_reset_eligible']?__('Synthetic fixture reset eligibility: no protected or non-test subscriber records or active holds found. Offline developer reset only; no removal performed.','yt-news'):__('Fixture reset blocked by subscriber state or retention hold. No removal performed.','yt-news')).'</p>';
                    }
                }
            }else{echo '<a class="button" href="'.esc_url(admin_url('admin.php?page=yt-news-diagnostics&checkpoint=1')).'">'.esc_html__('Generate recovery checkpoint','yt-news').'</a>';}
            echo '</section>';
        }
        echo '<p class="description">'.esc_html__('These checks do not prove full runtime, security, backup or delivery readiness.','yt-news').'</p></div>';
    }
}
