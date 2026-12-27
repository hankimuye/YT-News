<?php
namespace YTNews;

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/class-newsletter-languages.php';

final class Admin
{
    private $foundation;

    public function __construct(Foundation $foundation)
    {
        $this->foundation = $foundation;
    }

    public function register(): void
    {
        add_action('admin_menu', [$this, 'menu']);
        add_action('admin_post_yt_news_initialize', [$this, 'initialize']);
        add_action('admin_post_yt_news_create_list', [$this, 'create_list']);
        add_action('admin_post_yt_news_archive_list', [$this, 'archive_list']);
        add_action('admin_post_yt_news_edit_list', [$this, 'edit_list']);
    }

    public function menu(): void
    {
        add_menu_page(__('YT News', 'yt-news'), __('YT News', 'yt-news'), Access::OVERVIEW, 'yt-news', [$this, 'overview'], 'dashicons-email-alt');
        add_submenu_page('yt-news', __('Dashboard', 'yt-news'), __('Dashboard', 'yt-news'), Access::OVERVIEW, 'yt-news', [$this, 'overview']);
        add_submenu_page('yt-news', __('Mailing Lists', 'yt-news'), __('Mailing Lists', 'yt-news'), Foundation::CAP, 'yt-news-lists', [$this, 'list_page']);
        add_submenu_page('yt-news', __('Tools', 'yt-news'), __('Tools', 'yt-news'), Access::SETUP, 'yt-news-tools', [$this, 'tools']);
        add_submenu_page('yt-news', __('Help', 'yt-news'), __('Help', 'yt-news'), Access::OVERVIEW, 'yt-news-help', [HelpAdmin::class, 'screen']);
    }

    private function field(string $name): string
    {
        return isset($_POST[$name]) && is_string($_POST[$name]) ? wp_unslash($_POST[$name]) : '';
    }

    private function require_post(string $capability, string $nonce): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !current_user_can($capability)) {
            wp_die(esc_html__('Permission denied.', 'yt-news'), '', ['response' => 403]);
        }
        check_admin_referer($nonce);
    }

    private function redirect(string $page, string $result): void
    {
        wp_safe_redirect(add_query_arg(['page' => $page, 'yt_news_result' => $result], admin_url('admin.php')));
        exit;
    }

    public function initialize(): void
    {
        $this->require_post(Access::SETUP, 'yt_news_initialize');
        $result = $this->foundation->initialize();
        $this->redirect('yt-news-tools', is_wp_error($result) ? 'failed' : 'initialized');
    }

    private function save_with_notice(int $id)
    {
        return $this->foundation->list_notices()->save_list(
            $id, $this->field('yt_news_title'), $this->field('yt_news_description'),
            $this->field($id ? 'yt_news_revision' : 'yt_news_request_key'),
            $this->field('notice'), $this->field('controller'), $this->field('locale'),
            $this->field('yt_news_setup_storage') === 'yes'
        );
    }

    /** The editable suggestion is the same text that will be saved, including without JavaScript. */
    public function first_notice(string $title = ''): bool
    {
        $storage = $this->foundation->list_notices()->list_storage();
        if ($storage === 'blocked') {
            echo '<p class="notice notice-error inline">' . esc_html__('Subscriber or notice storage is unavailable. Ask a site administrator to check the YT News dashboard.', 'yt-news') . '</p>';
            return false;
        }
        $site = trim(wp_strip_all_tags(html_entity_decode((string)get_bloginfo('name'), ENT_QUOTES, 'UTF-8'), true));
        $locale = NewsletterLanguages::fromLocale(get_locale());
        // The list language is a reader preference, independent of the admin interface.
        $languages = NewsletterLanguages::options();
        $patterns = $fallback = [];
        foreach ($languages as $code=>$label) {
            $patterns[$code] = NewsletterLanguages::text($code, 'I agree to receive %s by email. I can unsubscribe at any time using the link in each newsletter.');
            $fallback[$code] = NewsletterLanguages::text($code, 'this newsletter');
        }
        $draft = sprintf($patterns[$locale], $title !== '' ? $title : $fallback[$locale]);
        wp_enqueue_script('yt-news-list-notice', plugins_url('assets/list-notice.js', dirname(__DIR__) . '/yt-news.php'), [], Foundation::build(), true);
        echo '<h3>' . esc_html__('Consent notice', 'yt-news') . '</h3>';
        echo '<p>' . esc_html__('Readers see this wording when they sign up. Check who sends the newsletter, what readers will receive and how often.', 'yt-news') . '</p>';
        echo '<table class="form-table"><tr><th scope="row"><label for="yt-controller">' . esc_html__('Controller name','yt-news') . '</label></th><td>';
        echo '<input class="regular-text" id="yt-controller" name="controller" required maxlength="191" value="' . esc_attr($site) . '" aria-describedby="yt-controller-help">';
        echo '<p class="description" id="yt-controller-help">' . esc_html__('The person or organization responsible for this list.', 'yt-news') . '</p></td></tr>';
        echo '<tr><th scope="row"><label for="yt-locale">' . esc_html__('Language','yt-news') . '</label></th><td><select id="yt-locale" name="locale">';
        foreach ($languages as $code=>$label) {
            printf('<option value="%s" data-pattern="%s" data-fallback="%s" %s>%s</option>',
                esc_attr($code), esc_attr($patterns[$code]), esc_attr($fallback[$code]), selected($locale,$code,false), esc_html($label));
        }
        echo '</select></td></tr><tr><th scope="row"><label for="yt-notice">' . esc_html__('Purpose and consent notice (plain text)','yt-news') . '</label></th>';
        echo '<td><textarea id="yt-notice" class="large-text" name="notice" rows="4" maxlength="4000" required lang="' . esc_attr(NewsletterLanguages::tag($locale)) . '">' . esc_textarea($draft) . '</textarea>';
        echo '<p class="description">' . esc_html__('Saving this notice does not subscribe anyone or send email.', 'yt-news') . '</p></td></tr></table>';
        if ($storage === 'initialize') {
            echo '<input type="hidden" name="yt_news_setup_storage" value="yes"><p>' . esc_html__('Saving this list will also set up storage for subscribers and consent notices.', 'yt-news') . '</p>';
        }
        return true;
    }

    public function create_list(): void
    {
        $this->require_post(Foundation::CAP, 'yt_news_create_list');
        $result = $this->save_with_notice(0);
        $this->redirect('yt-news-lists', is_wp_error($result) ? $result->get_error_code() : 'created');
    }

    public function archive_list(): void
    {
        $raw = $this->field('list_id');
        if (!preg_match('/^[1-9][0-9]{0,18}$/D', $raw) || (string) ((int) $raw) !== $raw) {
            wp_die(esc_html__('Invalid list.', 'yt-news'), '', ['response' => 400]);
        }
        $id = (int) $raw;
        $this->require_post(Foundation::CAP, 'yt_news_archive_list_' . $id);
        $result = $this->foundation->archive_list($id);
        $this->redirect('yt-news-lists', is_wp_error($result) ? $result->get_error_code() : 'archived');
    }

    public function edit_list(): void
    {
        $raw=$this->field('list_id');
        if(!preg_match('/^[1-9][0-9]{0,18}$/D',$raw)||(string)(int)$raw!==$raw){wp_die(esc_html__('Invalid list.','yt-news'),'', ['response'=>400]);}
        $id=(int)$raw;
        $this->require_post(Foundation::CAP,'yt_news_edit_list_'.$id);
        $current = $this->foundation->list_detail($id);
        $initial = isset($_POST['notice']) || isset($_POST['controller']) || isset($_POST['locale'])
            || (!is_wp_error($current) && (int)$current['purpose_version'] === 0);
        $r = $initial ? $this->save_with_notice($id)
            : $this->foundation->edit_list($id,$this->field('yt_news_title'),$this->field('yt_news_description'),$this->field('yt_news_revision'),$this->field('confirm_label')==='yes');
        if(is_wp_error($r)){
            wp_safe_redirect(add_query_arg(['page'=>'yt-news-lists','edit_list'=>$id,'yt_news_result'=>$r->get_error_code()],admin_url('admin.php')));exit;
        }
        $this->redirect('yt-news-lists', $initial ? 'edited' : 'list_edited');
    }

    private function edit_page(int $id): void
    {
        echo '<p><a href="'.esc_url(admin_url('admin.php?page=yt-news-lists')).'">'.esc_html__('Back to mailing lists','yt-news').'</a></p>';
        $row=$this->foundation->list_detail($id);
        if(is_wp_error($row)||$row['status']!=='active'){echo '<p>'.esc_html__('Active mailing list unavailable.','yt-news').'</p>';return;}
        echo '<section style="max-width:900px;background:#fff;border:1px solid #dcdcde;border-radius:6px;padding:20px;margin-top:16px"><h2 style="margin-top:0">'.esc_html__('Edit mailing list','yt-news').'</h2>';
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="yt_news_edit_list"><input type="hidden" name="list_id" value="'.esc_attr((string)$id).'"><input type="hidden" name="yt_news_revision" value="'.esc_attr(Foundation::list_revision($row)).'">';
        wp_nonce_field('yt_news_edit_list_'.$id);
        echo '<table class="form-table"><tr><th scope="row"><label for="yt-news-title">'.esc_html__('Title','yt-news').'</label></th><td><input class="regular-text" id="yt-news-title" name="yt_news_title" type="text" required maxlength="191" value="'.esc_attr($row['title']).'"></td></tr>';
        echo '<tr><th scope="row"><label for="yt-news-description">'.esc_html__('Description','yt-news').'</label></th><td><textarea class="large-text" id="yt-news-description" name="yt_news_description" rows="3" maxlength="2000">'.esc_textarea($row['description']).'</textarea></td></tr></table>';
        if ((int)$row['purpose_version'] === 0) {
            $can_save = $this->first_notice($row['title']);
        } else {
            $can_save = true;
            echo '<p>'.esc_html__('Existing subscriber associations and consent notice versions are preserved. To change the subscription purpose, update the consent notice separately.','yt-news').' ';
            echo '<a href="'.esc_url(add_query_arg(['page'=>'yt-news-consent','list_id'=>$id],admin_url('admin.php'))).'">'.esc_html__('View notice history and versions','yt-news').'</a></p>';
            echo '<p><label><input type="checkbox" name="confirm_label" value="yes" required> '.esc_html__('This edit does not change the subscription purpose.','yt-news').'</label></p>';
        }
        if ($can_save) { submit_button(__('Save changes','yt-news')); }
        echo '</form></section>';
    }

    private function list_saved_message(): string
    {
        global $wpdb;
        $saved = __('Mailing list and consent notice saved.', 'yt-news');
        if (!class_exists(\YTForms\NewsletterRequest::class, false) || !Access::can(Access::SETUP)) {
            return $saved;
        }
        $hints = [];
        if (VisitorContact::status() !== 'ready') {
            $hints[] = __('For YT Forms, select a published page under Settings → Contact.', 'yt-news');
        }
        $confirmations = (new OptIn($wpdb))->readiness();
        if ($confirmations === 'setup') {
            $hints[] = __('YT Forms also needs confirmations set up for this site under Subscribers.', 'yt-news');
        } elseif ($confirmations !== 'ready') {
            $hints[] = __('Confirmations need HTTPS, sodium, working consent storage and no restore hold. Check Tools → Diagnostics.','yt-news');
        }
        return $saved . ' ' . ($hints ? implode(' ', $hints) : __('Reopen the YOOtheme builder to refresh the mailing lists.', 'yt-news'));
    }

    private function notice(): void
    {
        $code = isset($_GET['yt_news_result']) && is_string($_GET['yt_news_result']) ? sanitize_key(wp_unslash($_GET['yt_news_result'])) : '';
        $messages = [
            'initialized' => __('Database initialized and transaction rollback verified.', 'yt-news'),
            'list_edited' => __('Mailing list saved. Subscriber associations and consent notice are unchanged.', 'yt-news'),
            'list_edit_confirm' => __('Confirm this is an administrative edit before saving.', 'yt-news'),
            'list_edit_stale' => __('The list changed since the editor was opened. Review the current values before saving.', 'yt-news'),
            'list_edit_failed' => __('List edit could not be completed. Review the current values before retrying.', 'yt-news'),
            'list_edit_uncertain' => __('List edit outcome uncertain. Review the current values before retrying.', 'yt-news'),
            'list_missing' => __('Active mailing list unavailable.', 'yt-news'),
            'purpose_invalid' => __('Enter a plain-text notice, controller name and supported language.', 'yt-news'),
            'purpose_transaction' => __('The list and notice could not be saved together. Check the database connection.', 'yt-news'),
            'purpose_write' => __('The list and notice could not be saved together. Check the database connection.', 'yt-news'),
            'purpose_uncertain' => __('Save could not be confirmed. Check the list and its notice before retrying.', 'yt-news'),
            'archived' => __('List archived.', 'yt-news'),
            'failed' => __('The action was not completed. Check readiness and the entered values; no automatic retry.', 'yt-news'),
            'not_ready' => __('Audience storage is not ready or permission is denied. Check the Dashboard.', 'yt-news'),
            'title_required' => __('Please enter a mailing-list title.', 'yt-news'),
            'text_length' => __('Title or description exceeds the allowed length in bytes.', 'yt-news'),
            'invalid_text' => __('Enter valid plain text without markup or control characters.', 'yt-news'),
            'invalid_request' => __('The request identifier is invalid. Reload this page and try again.', 'yt-news'),
            'request_conflict' => __('This request identifier was used with different values. Reload this page.', 'yt-news'),
            'write' => __('The database write was not confirmed. No automatic retry.', 'yt-news'),
            'write_permission' => __('The database rejected the write due to permissions.', 'yt-news'),
            'write_schema' => __('The database rejected the write due to a schema mismatch.', 'yt-news'),
            'write_encoding' => __('The database rejected the text or data encoding.', 'yt-news'),
            'write_constraint' => __('The database rejected a uniqueness or other constraint.', 'yt-news'),
            'archive' => __('The list could not be archived.', 'yt-news'),
        ];
        if (in_array($code, ['created','edited'], true) && current_user_can(Foundation::CAP)) {
            $messages[$code] = $this->list_saved_message();
        }
        if (isset($messages[$code])) {
            $success = in_array($code, ['initialized', 'created', 'edited', 'archived', 'list_edited'], true);
            printf('<div class="notice %s is-dismissible"><p>%s%s</p></div>', $success ? 'notice-success' : 'notice-error', esc_html($messages[$code]), $success ? '' : ' (' . esc_html($code) . ')');
        }
    }

    public function overview(): void
    {
        if (!Access::can(Access::OVERVIEW)) {
            wp_die(esc_html__('Permission denied.', 'yt-news'), '', ['response' => 403]);
        }
        global $wpdb;
        $setup = Access::can(Access::SETUP);
        if ($setup && SetupWizard::screen($this)) { return; }
        $ready = $this->foundation->readiness()['ready'];
        echo '<div class="wrap ytn-dashboard"><h1>' . esc_html__('Dashboard', 'yt-news') . '</h1>';
        $this->notice();
        if ($setup) { SetupWizard::resumeButton(); }
        if (!$ready) {
            echo '<div class="notice notice-warning inline"><p>';
            if ($setup) {
                echo esc_html__('Review the installation before creating a newsletter.', 'yt-news') . ' <a href="'
                    . esc_url(admin_url('admin.php?page=yt-news-tools#yt-news-installation')) . '">' . esc_html__('Installation details', 'yt-news') . '</a>';
            } else {
                echo esc_html__('Mailing-list storage is not ready. Contact your site administrator.', 'yt-news');
            }
            echo '</p></div>';
        } else {
            RestoreAdmin::warning();
        }
        echo '<p>' . esc_html__('An administrator can send a test email or confirm delivery to a group of up to 1,000 subscribers.', 'yt-news') . '</p>';
        $metrics = [];
        if ($ready && Access::can(Access::NEWSLETTERS)) {
            $metrics[] = ['yt-news-newsletters', __('Newsletter drafts', 'yt-news'), NewsletterDrafts::count()];
        }
        if ($ready && Access::can(Access::AUDIENCE)) {
            $subscribers = new Subscribers($wpdb, $this->foundation);
            $total = $subscribers->readiness()['ready'] ? $subscribers->subscriber_count() : null;
            $metrics[] = ['yt-news-subscribers', __('Subscriber records', 'yt-news'), $total];
            $metrics[] = ['yt-news-lists', __('Active mailing lists', 'yt-news'), $this->foundation->activeListCount()];
        }
        if ($metrics) {
            echo '<div class="ytn-metrics">';
            foreach ($metrics as [$slug, $title, $number]) {
                echo '<a href="' . esc_url(admin_url('admin.php?page=' . $slug)) . '"><strong>'
                    . esc_html($number === null ? '—' : number_format_i18n($number)) . '</strong> ' . esc_html($title)
                    . '<span class="dashicons dashicons-arrow-' . (is_rtl() ? 'left' : 'right') . '-alt2" aria-hidden="true"></span></a>';
            }
            echo '</div>';
        }
        echo '<div class="ytn-actions">';
        if ($ready && NewsletterAdmin::canCreate()) {
            echo '<a class="button button-primary" href="' . esc_url(NewsletterAdmin::url() . '&new=1') . '">'
                . esc_html__('New newsletter', 'yt-news') . '</a>';
        }
        if ($ready && Access::can(Access::PREPARE)) {
            echo '<a class="button" href="' . esc_url(admin_url('admin.php?page=yt-news-campaigns')) . '">'
                . esc_html(CampaignAdmin::historyLabel()) . '</a>';
        }
        if (DeliverySettings::allowed()) {
            echo '<a class="button" href="' . esc_url(admin_url('admin.php?page=yt-news-settings')) . '">'
                . esc_html__('Email delivery', 'yt-news') . '</a>';
        }
        echo '</div>';
        if (!$setup) { $this->permissions(false); }
        if ($setup && $ready && RestoreGuard::canManage()) {
            // Keep the earlier dashboard bookmark useful without a second copy of the controls.
            echo '<p id="yt-news-restore"><a href="' . esc_url(admin_url('admin.php?page=yt-news-tools#yt-news-restore'))
                . '">' . esc_html__('Backup and restore', 'yt-news') . '</a></p>';
        }
        echo '</div>';
    }

    public function tools(): void
    {
        if (!Access::can(Access::SETUP)) {
            wp_die(esc_html__('Permission denied.', 'yt-news'), '', ['response' => 403]);
        }
        $readiness = $this->foundation->readiness();
        echo '<div class="wrap ytn-maintenance"><h1>' . esc_html__('Maintenance', 'yt-news') . '</h1>';
        $this->notice();
        if ($readiness['ready']) {
            if (class_exists(AlphaResetAdmin::class, false)) { AlphaResetAdmin::panel(); }
            RestoreAdmin::panel();
            if (class_exists(AlphaCleanupAdmin::class, false)) { AlphaCleanupAdmin::panel(); }
        }
        $checks=$this->foundation->platform();
        $theme=wp_get_theme();if($theme->parent()){$theme=$theme->parent();}
        echo '<details id="yt-news-installation"'.(!$readiness['ready']?' open':'').'><summary>'.esc_html__('Installation details','yt-news').'</summary>';
        echo '<h2>' . esc_html__('Platform readiness', 'yt-news') . '</h2><table class="widefat striped"><thead><tr>';
        foreach ([__('Component', 'yt-news'), __('Detected', 'yt-news'), __('Status', 'yt-news')] as $column) {
            echo '<th scope="col">' . esc_html($column) . '</th>';
        }
        echo '</tr></thead><tbody>';
        foreach ($checks as [$label, $value, $passed]) {
            printf('<tr><th scope="row">%s</th><td>%s</td><td>%s</td></tr>', esc_html($label), esc_html($value), esc_html($passed ? __('Pass', 'yt-news') : __('Blocked', 'yt-news')));
        }
        printf('<tr><th scope="row">%s</th><td>%s</td><td>%s</td></tr>', esc_html__('Active parent theme', 'yt-news'), esc_html($theme->get('Name') . ' ' . $theme->get('Version')), esc_html__('Check editor availability under Newsletters.', 'yt-news'));
        echo '</tbody></table><h2>' . esc_html__('Audience storage', 'yt-news') . '</h2>';
        printf('<p><strong>%s:</strong> %s — %s %d</p>', esc_html__('Readiness', 'yt-news'), esc_html($readiness['ready'] ? __('Ready', 'yt-news') : __('Not ready', 'yt-news')), esc_html__('Schema', 'yt-news'), $readiness['schema']);
        if (!$readiness['ready']) {
            printf('<p>%s: <code>%s</code></p>', esc_html__('Diagnostic', 'yt-news'), esc_html($readiness['reason'] ?: $readiness['phase']));
            echo '<p>' . esc_html__('Setup creates the mailing list table and checks that the database can undo a test change.', 'yt-news') . '</p>';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="yt_news_initialize">';
            wp_nonce_field('yt_news_initialize');
            submit_button(__('Initialize and verify database', 'yt-news'));
            echo '</form>';
        } else {
            echo '<p>' . esc_html__('InnoDB schema verified and rollback test recorded. Mailing lists are available; no list authorizes newsletter delivery.', 'yt-news') . '</p>';
            if (current_user_can(Foundation::CAP)) {
                echo '<p><a class="button button-primary" href="' . esc_url(admin_url('admin.php?page=yt-news-lists')) . '">' . esc_html__('Manage mailing lists', 'yt-news') . '</a></p>';
            }
        }
        echo '</details>';
        $this->permissions(true);
        echo '</div>';
    }

    private function permissions(bool $setup): void
    {
        echo '<details><summary>'.esc_html__('Your YT News access','yt-news').'</summary><table class="widefat striped" style="max-width:760px"><thead><tr><th scope="col">'.esc_html__('Area','yt-news').'</th><th scope="col">'.esc_html__('Permission','yt-news').'</th></tr></thead><tbody>';
        foreach([
            Access::OVERVIEW=>__('Dashboard','yt-news'),
            Access::PREPARE=>__('Select recipients','yt-news'),
            Access::CONTROL=>__('Approve and manage rehearsals','yt-news'),
            Access::OPERATE=>__('Run simulated batches','yt-news'),
            Access::AUDIENCE=>__('Mailing lists and subscribers','yt-news'),
            Access::CONSENT=>__('Consent review','yt-news'),
            Access::PRIVACY=>__('Privacy requests and removal','yt-news'),
            Access::ACTIVITY=>__('Activity overview','yt-news'),
            Access::SETUP=>__('Site setup','yt-news')
        ] as $cap=>$label){
            printf('<tr><th scope="row">%s</th><td>%s</td></tr>',esc_html($label),esc_html(Access::can($cap)?__('Allowed','yt-news'):__('Not allowed','yt-news')));
        }
        echo '</tbody></table><p class="description">'.esc_html__('These permissions reflect your current account. This update does not assign new roles or permissions.','yt-news').'</p>';
        if($setup){
            echo '<details style="max-width:760px;margin-top:12px"><summary>'.esc_html__('Delegating access (advanced)','yt-news').'</summary><p>'.esc_html__('Use your existing WordPress capability management to assign only the permissions needed. All delegated accounts require the ordinary read capability. YT News does not assign roles or provide a role editor.','yt-news').'</p><table class="widefat striped"><thead><tr><th scope="col">'.esc_html__('Capability','yt-news').'</th><th scope="col">'.esc_html__('Access','yt-news').'</th></tr></thead><tbody>';
            foreach([
                Access::STATUS=>__('Minimal dashboard','yt-news'),
                Access::PREPARE=>__('Select recipients','yt-news'),
                Access::CONTROL=>__('Approve and manage rehearsals (requires permission to select recipients)','yt-news'),
                Access::OPERATE=>__('Run simulated batches (requires permission to select recipients and manage rehearsals)','yt-news'),
                Access::AUDIENCE=>__('Mailing lists, subscribers and import','yt-news'),
                Access::CONSENT=>__('Consent review (also requires audience)','yt-news'),
                Access::PRIVACY=>__('Privacy requests (also requires audience)','yt-news'),
                Access::ACTIVITY=>__('Redacted activity','yt-news')
            ] as $cap=>$description){printf('<tr><th scope="row"><code>%s</code></th><td>%s</td></tr>',esc_html($cap),esc_html($description));}
            echo '</tbody></table><p>'.esc_html__('Site setup, installation diagnostics and private key setup remain restricted to authorized site administrators.','yt-news').'</p></details>';
        }
        echo '</details>';
    }

    public function list_page(): void
    {
        if (!current_user_can(Foundation::CAP)) {
            wp_die(esc_html__('Permission denied.', 'yt-news'), '', ['response' => 403]);
        }
        echo '<div class="wrap"><h1>' . esc_html__('Mailing Lists', 'yt-news') . '</h1>';
        $this->notice();
        if(isset($_GET['edit_list'])){
            $raw=is_string($_GET['edit_list'])?wp_unslash($_GET['edit_list']):'';
            if(preg_match('/^[1-9][0-9]{0,18}$/D',$raw)&&(string)(int)$raw===$raw){$this->edit_page((int)$raw);}
            else{echo '<p>'.esc_html__('Invalid list.','yt-news').'</p>';}
            echo '</div>';return;
        }
        $rows = $this->foundation->lists();
        if (is_wp_error($rows)) {
            echo '<p>' . esc_html($rows->get_error_message()) . '</p></div>';
            return;
        }
        if ($rows) { echo '<p><a href="#yt-news-your-lists">' . esc_html__('Go to your lists', 'yt-news') . '</a></p>'; }
        echo '<h2>' . esc_html__('Create mailing list', 'yt-news') . '</h2><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="yt_news_create_list"><input type="hidden" name="yt_news_request_key" value="' . esc_attr(wp_generate_uuid4()) . '">';
        wp_nonce_field('yt_news_create_list');
        echo '<table class="form-table"><tr><th scope="row"><label for="yt-news-title">' . esc_html__('Title', 'yt-news') . '</label></th><td><input class="regular-text" id="yt-news-title" name="yt_news_title" type="text" required maxlength="191"></td></tr>';
        echo '<tr><th scope="row"><label for="yt-news-description">' . esc_html__('Description', 'yt-news') . '</label></th><td><textarea class="large-text" id="yt-news-description" name="yt_news_description" rows="3" maxlength="2000"></textarea></td></tr></table>';
        if ($this->first_notice()) { submit_button(__('Create list', 'yt-news')); }
        echo '</form><h2 id="yt-news-your-lists">' . esc_html__('Your lists', 'yt-news') . '</h2>';
        if (!$rows) {
            echo '<p>' . esc_html__('No mailing lists yet.', 'yt-news') . '</p></div>';
            return;
        }
        echo '<p>' . esc_html__('Showing the latest 100 lists. For an older list without a notice, choose Add consent notice.', 'yt-news') . '</p>';
        $heads = [__('ID', 'yt-news'), __('Title', 'yt-news'), __('Description', 'yt-news'), __('Status', 'yt-news'), __('Action', 'yt-news')];
        echo '<table class="widefat striped ytn-mailing-lists" role="table" aria-labelledby="yt-news-your-lists"><thead role="rowgroup"><tr role="row">';
        foreach ($heads as $head) {
            echo '<th role="columnheader" scope="col">' . esc_html($head) . '</th>';
        }
        echo '</tr></thead><tbody role="rowgroup">';
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $version = (int) $row['purpose_version'];
            $status = $row['status'] === 'archived' ? __('Archived', 'yt-news')
                : ($version > 0 ? sprintf(__('Active — notice v%d', 'yt-news'), $version) : __('Needs a consent notice', 'yt-news'));
            echo '<tr role="row">';
            foreach ([(string)$id,$row['title'],$row['description'],$status] as $i=>$value) {
                printf('<td role="cell" data-label="%s">%s</td>',esc_attr($heads[$i]),esc_html($value));
            }
            echo '<td role="cell" data-label="' . esc_attr($heads[4]) . '">';
            echo '<a class="button button-secondary button-small" href="'.esc_url(add_query_arg(['page'=>'yt-news-subscribers','list'=>$id],admin_url('admin.php'))).'">'.esc_html__('View subscribers','yt-news').'</a> ';
            if ($row['status'] === 'active') {
                echo '<a class="button button-secondary button-small" href="'.esc_url(add_query_arg(['page'=>'yt-news-lists','edit_list'=>$id],admin_url('admin.php'))).'">'.esc_html($version ? __('Edit','yt-news') : __('Add consent notice','yt-news')).'</a>';
                echo '<form style="display:inline-block;margin-left:6px" method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="yt_news_archive_list"><input type="hidden" name="list_id" value="' . esc_attr((string) $id) . '">';
                wp_nonce_field('yt_news_archive_list_' . $id);
                submit_button(__('Archive', 'yt-news'), 'secondary small', 'submit', false);
                echo '</form>';
            }
            echo '</td></tr>';
        }
        echo '</tbody></table></div>';
    }
}

