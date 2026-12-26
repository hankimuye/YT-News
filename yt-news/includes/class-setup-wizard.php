<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/** One site-wide first run. The option holds progress, never form data or recipient choices. */
final class SetupWizard
{
    private const STEPS = ['welcome', 'list', 'contact', 'draft'];

    public static function register(): void
    {
        add_action('load-plugins.php', [self::class, 'afterActivation']);
        add_action('admin_post_yt_news_wizard', [self::class, 'submit']);
    }

    private static function permitted(): bool
    {
        return !is_multisite() && !Foundation::retired() && Access::can(Access::SETUP)
            && Access::can(Access::AUDIENCE) && Access::can(Access::NEWSLETTERS);
    }

    public static function afterActivation(): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET' || ($_GET['activate'] ?? '') !== 'true'
            || isset($_GET['activate-multi']) || isset($_GET['action']) || wp_doing_ajax() || !self::permitted()) { return; }
        $key = 'yt_news_welcome_' . get_current_user_id();
        if (get_transient($key) && delete_transient($key) && self::state()['step'] === 'welcome') {
            wp_safe_redirect(admin_url('admin.php?page=yt-news'));
            exit;
        }
    }

    private static function state(): array
    {
        $saved = get_option(Foundation::WIZARD);
        if (is_array($saved) && is_string($saved['step'] ?? null) && is_string($saved['revision'] ?? null)
            && wp_is_uuid($saved['revision'], 4)) { return $saved; }
        return ['step'=>'inactive', 'revision'=>'inactive'];
    }

    private static function field(string $name): string
    {
        return is_string($_POST[$name] ?? null) ? wp_unslash($_POST[$name]) : '';
    }

    private static function nonceKey(string $task, array $state): string
    {
        return 'yt_news_wizard_' . $task . '_' . $state['revision'];
    }

    private static function deny(): never
    {
        wp_die(esc_html__('This setup page has expired or you do not have permission. Reopen the YT News dashboard.', 'yt-news'), '', ['response'=>403]);
        exit;
    }

    public static function submit(): void
    {
        global $wpdb;
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !self::permitted()) { self::deny(); }
        $task = self::field('task');
        $dashboard = admin_url('admin.php?page=yt-news');
        $target = add_query_arg('setup_error', 'busy', $dashboard);
        // Serialize two tabs or administrators. Check the saved revision only after taking the lock.
        $lock = 'ytnews_wizard_' . substr(hash('sha256', DB_NAME . ':' . $wpdb->prefix), 0, 44);
        if ((string)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $lock)) === '1') {
            try {
                wp_cache_delete(Foundation::WIZARD, 'options');
                $state = self::state();
                if (!wp_verify_nonce(self::field('_wpnonce'), self::nonceKey($task, $state))) { self::deny(); }
                $target = self::advance($state, $task, $dashboard);
            } finally {
                $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
            }
        }
        wp_safe_redirect($target, 303);
        exit;
    }

    private static function advance(array $state, string $task, string $dashboard): string
    {
        global $wpdb;
        $step = $state['step'];
        $active = in_array($step, self::STEPS, true);
        $foundation = new Foundation($wpdb);
        $target = $dashboard;
        $next = ['revision'=>wp_generate_uuid4()];
        if ($task === 'skip' && $active) {
            $next += ['step'=>'skipped', 'resume'=>$step];
        } elseif ($task === 'resume' && !$active) {
            $resume = $state['resume'] ?? 'welcome';
            $next['step'] = $resume === 'welcome' || !$foundation->readiness()['ready']
                ? 'welcome' : self::nextStep($foundation, $resume === 'draft');
        } elseif (!$active || !RestoreGuard::open($wpdb)) {
            return add_query_arg('setup_error', 'blocked', $dashboard);
        } elseif ($step === 'welcome' && $task === 'begin') {
            if ($foundation->initialize() !== true) { return add_query_arg('setup_error', 'storage', $dashboard); }
            $next['step'] = self::nextStep($foundation);
        } elseif ($step === 'list' && $task === 'list') {
            $saved = $foundation->list_notices()->save_list(0, self::field('yt_news_title'), '', $state['revision'],
                self::field('notice'), self::field('controller'), self::field('locale'), self::field('yt_news_setup_storage') === 'yes');
            if (is_wp_error($saved)) {
                $reason = in_array($saved->get_error_code(), ['purpose_invalid','title_required','invalid_text','text_length'], true)
                    ? 'list' : 'storage';
                return add_query_arg('setup_error', $reason, $dashboard);
            }
            $next['step'] = self::nextStep($foundation);
        } elseif ($step === 'contact' && in_array($task, ['contact','later'], true)) {
            if ($task === 'contact' && !self::saveContact()) { return add_query_arg('setup_error', 'contact', $dashboard); }
            $next['step'] = 'draft';
        } elseif ($step === 'draft' && $task === 'draft') {
            // Claim the final step before inserting a post. Even an interrupted redirect cannot replay it.
            $next['step'] = 'done';
            if (!update_option(Foundation::WIZARD, $next, false)) { return add_query_arg('setup_error', 'busy', $dashboard); }
            $target = WizardDraft::create();
            if ($target !== '') { return $target; }
            $next['step'] = 'draft';
            $target = add_query_arg('setup_error', 'draft', $dashboard);
        } else {
            self::deny();
        }
        return update_option(Foundation::WIZARD, $next, false) ? $target : add_query_arg('setup_error', 'busy', $dashboard);
    }

    private static function nextStep(Foundation $foundation, bool $deferred = false): string
    {
        global $wpdb;
        if (!$foundation->activeListCount(true)) { return 'list'; }
        return $deferred || (VisitorContact::status() === 'ready' && (new OptIn($wpdb))->readiness() === 'ready')
            ? 'draft' : 'contact';
    }

    private static function saveContact(): bool
    {
        global $wpdb;
        $id = self::field('page_id');
        $configured = VisitorContact::status() === 'ready';
        if (!$configured && ((string)(int)$id !== $id || VisitorContact::page_url((int)$id) === null)) { return false; }
        $service = new OptIn($wpdb);
        if ($service->readiness() === 'setup' && !$service->setup()) { return false; }
        if ($service->readiness() !== 'ready') { return false; }
        if (!$configured) { update_option(VisitorContact::OPTION, $id, false); }
        return VisitorContact::status() === 'ready';
    }

    private static function form(array $state, string $task): void
    {
        $class = in_array($task, ['resume','skip','later'], true) ? $task : 'primary';
        echo '<form method="post" class="ytn-wizard-' . esc_attr($class) . '" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="yt_news_wizard"><input type="hidden" name="task" value="' . esc_attr($task) . '">';
        echo '<input type="hidden" name="_wpnonce" value="' . esc_attr(wp_create_nonce(self::nonceKey($task, $state))) . '">';
    }

    private static function button(string $label, string $class = 'button button-primary'): void
    {
        echo '<button type="submit" class="' . esc_attr($class) . '">' . esc_html($label) . '</button>';
    }

    public static function resumeButton(): void
    {
        if (!self::permitted()) { return; }
        $state = self::state();
        if ($state['step'] === 'done' && NewsletterDrafts::count()) { return; }
        self::form($state, 'resume');
        self::button($state['step'] === 'skipped' ? __('Resume setup', 'yt-news') : __('Start newsletter setup', 'yt-news'), 'button');
        echo '</form>';
    }

    private static function message(): void
    {
        $message = match ($_GET['setup_error'] ?? '') {
            'storage' => __('Check the installation under Tools before trying again. Review any saved lists first.', 'yt-news'),
            'list' => __('Check the list name, controller and consent notice. Use plain text and a shorter list name.', 'yt-news'),
            'contact' => __('Choose a public contact page on this HTTPS site, or set up signups later.', 'yt-news'),
            'draft' => __('Check the draft title and layout, then try again.', 'yt-news'),
            'blocked' => __('Setup is paused. Check the restore status under Tools.', 'yt-news'),
            'busy' => __('Setup could not save your progress. Reload the dashboard and check your saved work.', 'yt-news'),
            default => '',
        };
        if ($message !== '') { echo '<div class="notice notice-error inline" role="alert"><p>' . esc_html($message) . '</p></div>'; }
    }

    public static function screen(Admin $admin): bool
    {
        if (!self::permitted()) { return false; }
        $state = self::state();
        $step = $state['step'];
        $position = array_search($step, self::STEPS, true);
        if ($position === false) { return false; }
        $labels = [__('Welcome', 'yt-news'), __('Mailing list', 'yt-news'), __('Signups', 'yt-news'), __('Draft', 'yt-news')];
        echo '<div class="wrap"><section class="ytn-wizard" data-step="' . esc_attr($step) . '" aria-labelledby="ytn-setup-title">';
        echo '<header class="ytn-wizard-header"><span class="ytn-wizard-brand"><span class="dashicons dashicons-email-alt" aria-hidden="true"></span> YT News</span>';
        // An independent form keeps Skip available with invalid or empty required inputs, even without JS.
        self::form($state, 'skip');
        self::button(__('Skip setup', 'yt-news'), 'button-link');
        echo '</form></header><ol class="ytn-wizard-progress" aria-label="' . esc_attr__('Setup progress', 'yt-news') . '">';
        foreach ($labels as $index=>$label) {
            $attr = $index === $position ? ' aria-current="step"' : ($index < $position ? ' class="is-complete"' : '');
            echo '<li' . $attr . '><span>' . ($index + 1) . '</span>' . esc_html($label) . '</li>';
        }
        $heading = match ($step) {
            'welcome' => __('Set up your first newsletter', 'yt-news'),
            'list' => __('Name your mailing list', 'yt-news'),
            'contact' => __('Help readers sign up', 'yt-news'),
            'draft' => __('Create your first draft', 'yt-news'),
        };
        echo '</ol><div class="ytn-wizard-body"><h1 id="ytn-setup-title">' . esc_html($heading) . '</h1>';
        self::message();
        switch ($step) {
            case 'welcome':
                echo '<p>' . esc_html__('Start with a private draft. Nothing is sent or published during setup.', 'yt-news') . '</p>';
                $plan = [
                    'groups' => __('Create a mailing list and review the consent notice readers will see.', 'yt-news'),
                    'email' => __('Choose a contact page for signups now or come back to it later.', 'yt-news'),
                    'layout' => __('Pick a layout and open your draft in YOOtheme.', 'yt-news'),
                ];
                echo '<ul class="ytn-wizard-plan">';
                foreach ($plan as $icon=>$text) {
                    echo '<li><span class="dashicons dashicons-' . esc_attr($icon) . '" aria-hidden="true"></span>' . esc_html($text) . '</li>';
                }
                echo '</ul><p class="description">' . esc_html__('Continuing prepares the YT News database and keeps existing lists and settings. You can skip any time and resume from the dashboard.', 'yt-news') . '</p>';
                self::form($state, 'begin');
                self::button(__('Get started', 'yt-news'));
                echo '</form>';
                break;
            case 'list':
                self::form($state, 'list');
                echo '<p><label for="yt-news-title"><strong>' . esc_html__('Mailing list name', 'yt-news') . '</strong></label></p>';
                echo '<input class="regular-text" id="yt-news-title" name="yt_news_title" type="text" required maxlength="191" placeholder="' . esc_attr__('Weekly updates', 'yt-news') . '">';
                if ($admin->first_notice()) { self::button(__('Save list and continue', 'yt-news')); }
                echo '</form>';
                break;
            case 'contact':
                self::contact($state);
                break;
            case 'draft':
                if (WizardDraft::available() && NewsletterTemplates::all()) { TemplateView::link(); }
                self::form($state, 'draft');
                WizardDraft::render();
                if (WizardDraft::available()) { self::button(__('Create and open draft', 'yt-news')); }
                echo '</form>';
                break;
        }
        echo '</div></section></div>';
        return true;
    }

    private static function contact(array $state): void
    {
        global $wpdb;
        echo '<p>' . esc_html__('Your mailing list is ready. YT Forms needs a contact page and email confirmations before it can accept signups. You can write your newsletter without them.', 'yt-news') . '</p>';
        $configured = VisitorContact::status() === 'ready';
        $pages = [];
        if (!$configured) {
            $candidates = get_posts(['post_type'=>'page','post_status'=>'publish','has_password'=>false,
                'posts_per_page'=>200,'orderby'=>'title','order'=>'ASC','no_found_rows'=>true,'suppress_filters'=>true]);
            foreach ($candidates as $page) {
                $id = (int)$page->ID;
                if (VisitorContact::page_url($id)) { $pages[$id] = get_the_title($id) ?: '#' . $id; }
            }
        }
        if (($configured || $pages) && OptIn::allowed() && (new OptIn($wpdb))->readiness() !== 'unavailable') {
            self::form($state, 'contact');
            if (!$configured) {
                echo '<p><label for="ytn-page"><strong>' . esc_html__('Contact page', 'yt-news') . '</strong></label></p>';
                echo '<select id="ytn-page" name="page_id" required><option value="">' . esc_html__('Choose a published page', 'yt-news') . '</option>';
                foreach ($pages as $id=>$title) { echo '<option value="' . (int)$id . '">' . esc_html($title) . '</option>'; }
                echo '</select>';
            }
            echo '<p class="description">' . esc_html__('Readers can use this page to ask for help. Setting up confirmations sends no email and creates no public form.', 'yt-news') . '</p>';
            self::button(__('Set up confirmations and continue', 'yt-news'));
            echo '</form>';
        }
        echo '<p class="description">' . esc_html__('To finish later, choose a published page under Settings → Contact and set up confirmations under Subscribers.', 'yt-news') . '</p>';
        self::form($state, 'later');
        self::button(__('Continue without signups', 'yt-news'), 'button-link');
        echo '</form>';
    }
}
