<?php
/**
 * Plugin Name: YT News
 * Description: Create and preview newsletters in YOOtheme. Review up to 1,000 subscribers and send now or schedule background delivery.
 * Version: 1.0.0-rc.7
 * Requires at least: 7.0
 * Requires PHP: 8.3
 * License: GPL-3.0-only
 * Text Domain: yt-news
 * Domain Path: /languages
 */
namespace YTNews;

if (!defined('ABSPATH')) {
    exit;
}
require_once __DIR__ . '/includes/class-foundation.php';
require_once __DIR__ . '/includes/class-newsletter-languages.php';
add_filter('load_textdomain_mofile', [NewsletterLanguages::class, 'catalog'], 10, 2);
require_once __DIR__ . '/includes/class-access.php';
require_once __DIR__ . '/includes/class-interface-mode.php';
require_once __DIR__ . '/includes/class-admin-tabs.php';
require_once __DIR__ . '/includes/class-help-admin.php';
require_once __DIR__ . '/includes/class-admin.php';
require_once __DIR__ . '/includes/class-suppression-keys.php';
require_once __DIR__ . '/includes/class-retention-hold.php';
require_once __DIR__ . '/includes/class-retention-policy.php';
require_once __DIR__ . '/includes/class-audit-trail.php';
require_once __DIR__ . '/includes/class-subscribers.php';
require_once __DIR__ . '/includes/class-subscriber-admin.php';
require_once __DIR__ . '/includes/class-purpose-import.php';
require_once __DIR__ . '/includes/class-purpose-import-admin.php';
require_once __DIR__ . '/includes/class-consent-test.php';
require_once __DIR__ . '/includes/class-legacy-evidence.php';
require_once __DIR__ . '/includes/class-request-budget.php';
require_once __DIR__ . '/includes/class-delivery-budget.php';
require_once __DIR__ . '/includes/class-local-consent.php';
require_once __DIR__ . '/includes/class-unsubscribe-token.php';
require_once __DIR__ . '/includes/class-confirmation-token.php';
require_once __DIR__ . '/includes/class-visitor-contact.php';
require_once __DIR__ . '/includes/class-confirmation-page.php';
require_once __DIR__ . '/includes/class-opt-in.php';
require_once __DIR__ . '/includes/class-forms-signup.php';
require_once __DIR__ . '/includes/class-subscription-element.php';
require_once __DIR__ . '/includes/class-subscription-templates.php';
require_once __DIR__ . '/includes/class-subscription-markup.php';
require_once __DIR__ . '/includes/class-subscription-layout.php';
require_once __DIR__ . '/includes/class-opt-in-page.php';
require_once __DIR__ . '/includes/class-opt-in-admin.php';
require_once __DIR__ . '/includes/class-opt-in-mail.php';
require_once __DIR__ . '/includes/class-confirmation-message.php';
require_once __DIR__ . '/includes/class-confirmation-capture.php';
require_once __DIR__ . '/includes/class-unsubscribe-page.php';
require_once __DIR__ . '/includes/class-withdrawal.php';
require_once __DIR__ . '/includes/class-withdrawal-page.php';
require_once __DIR__ . '/includes/class-withdrawal-admin.php';
require_once __DIR__ . '/includes/class-local-consent-admin.php';
require_once __DIR__ . '/includes/class-privacy-requests.php';
require_once __DIR__ . '/includes/class-expiry-maintenance.php';
require_once __DIR__ . '/includes/class-privacy-admin.php';
require_once __DIR__ . '/includes/class-activity-admin.php';
require_once __DIR__ . '/includes/class-retirement.php';
require_once __DIR__ . '/includes/class-recovery.php';
require_once __DIR__ . '/includes/class-marker-review.php';
require_once __DIR__ . '/includes/class-diagnostics-admin.php';

require_once __DIR__ . '/includes/class-newsletter-profile.php';
require_once __DIR__ . '/includes/class-record-names.php';
require_once __DIR__ . '/includes/class-record-name-admin.php';
require_once __DIR__ . '/includes/class-newsletter-drafts.php';
require_once __DIR__ . '/includes/class-newsletter-content.php';
require_once __DIR__ . '/includes/class-newsletter-media.php';
require_once __DIR__ . '/includes/class-newsletter-layout.php';
require_once __DIR__ . '/includes/class-newsletter-editor.php';
require_once __DIR__ . '/includes/class-email-html.php';
require_once __DIR__ . '/includes/class-email-text.php';
require_once __DIR__ . '/includes/class-newsletter-renderer.php';
require_once __DIR__ . '/includes/class-newsletter-preview.php';
require_once __DIR__ . '/includes/class-test-message.php';
require_once __DIR__ . '/includes/class-wordpress-mail.php';
require_once __DIR__ . '/includes/class-site-smtp.php';
require_once __DIR__ . '/includes/class-wordpress-trial.php';
require_once __DIR__ . '/includes/class-smtp-mail.php';
require_once __DIR__ . '/includes/class-smtp-credentials.php';
require_once __DIR__ . '/includes/class-delivery-test.php';
require_once __DIR__ . '/includes/class-delivery-settings.php';
require_once __DIR__ . '/includes/class-test-capture.php';
require_once __DIR__ . '/includes/class-newsletter-admin.php';
require_once __DIR__ . '/includes/class-campaign-artifact.php';
require_once __DIR__ . '/includes/class-campaigns.php';
require_once __DIR__ . '/includes/class-campaign-audience-plan.php';
require_once __DIR__ . '/includes/class-subscriber-review.php';
require_once __DIR__ . '/includes/class-campaign-audience.php';
require_once __DIR__ . '/includes/class-campaign-audience-admin.php';
require_once __DIR__ . '/includes/class-campaign-time.php';
require_once __DIR__ . '/includes/class-campaign-approval-locks.php';
require_once __DIR__ . '/includes/class-campaign-approval-storage.php';
require_once __DIR__ . '/includes/class-campaign-approvals.php';
require_once __DIR__ . '/includes/class-campaign-approval-admin.php';
require_once __DIR__ . '/includes/class-newsletter-message.php';
require_once __DIR__ . '/includes/class-newsletter-queue-storage.php';
require_once __DIR__ . '/includes/class-newsletter-ledger.php';
require_once __DIR__ . '/includes/class-newsletter-queue.php';
require_once __DIR__ . '/includes/class-newsletter-approvals.php';
require_once __DIR__ . '/includes/class-newsletter-readiness.php';
require_once __DIR__ . '/includes/class-newsletter-readiness-admin.php';
require_once __DIR__ . '/includes/class-newsletter-single-record.php';
require_once __DIR__ . '/includes/class-newsletter-single.php';
require_once __DIR__ . '/includes/class-newsletter-single-admin.php';
require_once __DIR__ . '/includes/class-newsletter-group-admin.php';
require_once __DIR__ . '/includes/class-newsletter-group-delivery.php';
require_once __DIR__ . '/includes/class-newsletter-delivery-history.php';
require_once __DIR__ . '/includes/class-newsletter-delivery-reports.php';
require_once __DIR__ . '/includes/class-newsletter-guided.php';
require_once __DIR__ . '/includes/class-newsletter-approval-admin.php';
require_once __DIR__ . '/includes/class-restore-guard.php';
require_once __DIR__ . '/includes/class-restore-admin.php';
require_once __DIR__ . '/includes/class-rehearsal-storage.php';
require_once __DIR__ . '/includes/class-rehearsal-ledger.php';
require_once __DIR__ . '/includes/class-rehearsal-recovery.php';
require_once __DIR__ . '/includes/class-rehearsal-budget.php';
require_once __DIR__ . '/includes/class-confirmation-rehearsal.php';
require_once __DIR__ . '/includes/class-rehearsal-queue.php';
require_once __DIR__ . '/includes/class-rehearsal-admin.php';
require_once __DIR__ . '/includes/class-rehearsal-reports.php';
require_once __DIR__ . '/includes/class-email-test-reports.php';
require_once __DIR__ . '/includes/class-rehearsal-worker.php';
require_once __DIR__ . '/includes/class-newsletter-worker.php';
require_once __DIR__ . '/includes/class-newsletter-dispatch.php';
require_once __DIR__ . '/includes/class-newsletter-dispatch-admin.php';
require_once __DIR__ . '/includes/class-campaign-admin.php';

Access::register();

register_activation_hook(__FILE__, [Foundation::class, 'activate']);
register_deactivation_hook(__FILE__, static function (): void {
    Foundation::deactivate();
    if (!Foundation::retired()) {
        NewsletterDispatch::deactivate();
        NewsletterWorker::deactivate();
        RehearsalWorker::deactivate();
        ExpiryMaintenance::deactivate();
    }
});

add_action('plugins_loaded', static function (): void {
    load_plugin_textdomain('yt-news', false, dirname(plugin_basename(__FILE__)) . '/languages');
    if (Foundation::retired()) {
        // Do not register any audience, settings, cron, visitor or mutation handlers.
        add_action('admin_notices', static function (): void {
            if (Access::can(Access::SETUP)) {
                echo '<div class="notice notice-info"><p>' . esc_html__('YT News is retired. Subscriber management and delivery are disabled. The retirement record and any protected key are retained.', 'yt-news') . '</p></div>';
            }
        });
        return;
    }
    NewsletterDrafts::register();
    NewsletterEditor::register();
    SubscriptionTemplates::register();
    ExpiryMaintenance::register();
    RehearsalWorker::register();
    NewsletterWorker::register();
    NewsletterDispatch::register();
    RetentionPolicy::register();
    MarkerReview::register();
    if (defined('WP_CLI') && WP_CLI) {
        global $wpdb;
        $f=new Foundation($wpdb);$s=new Subscribers($wpdb,$f);
        (new Recovery($wpdb,$f,$s,new PurposeImport($wpdb,$s)))->register_cli();
    }
    if (is_admin()) {
        global $wpdb;
        require_once __DIR__ . '/includes/class-newsletter-articles.php';
        require_once __DIR__ . '/includes/class-newsletter-templates.php';
        require_once __DIR__ . '/includes/class-newsletter-editor-library.php';
        require_once __DIR__ . '/includes/class-newsletter-page-library.php';
        require_once __DIR__ . '/includes/class-newsletter-projection.php';
        require_once __DIR__ . '/includes/class-template-admin.php';
        require_once __DIR__ . '/includes/class-template-view.php';
        require_once __DIR__ . '/includes/class-wizard-draft.php';
        TemplateAdmin::register();
        require_once __DIR__ . '/includes/class-setup-wizard.php';
        $foundation = new Foundation($wpdb);
        SetupWizard::register();
        (new Admin($foundation))->register();
        require_once __DIR__ . '/includes/class-alpha-cleanup.php';
        if (AlphaCleanup::enabled()) {
            require_once __DIR__ . '/includes/class-alpha-cleanup-mailings.php';
            require_once __DIR__ . '/includes/class-alpha-cleanup-admin.php';
            require_once __DIR__ . '/includes/class-alpha-reset.php';
            require_once __DIR__ . '/includes/class-alpha-reset-admin.php';
            AlphaCleanupAdmin::register();
            AlphaResetAdmin::register();
        }
        AdminTabs::register();
        InterfaceMode::register();
        RestoreAdmin::register();
        NewsletterAdmin::register();
        RecordNameAdmin::register();
        (new CampaignAdmin(new Campaigns($wpdb,$foundation)))->register();
        VisitorContact::register();
        DeliverySettings::register();
        $subscribers = new Subscribers($wpdb, $foundation);
        (new SubscriberAdmin($subscribers))->register();
        (new ActivityAdmin($wpdb,$subscribers))->register();
        (new PrivacyAdmin(new PrivacyRequests($wpdb, $subscribers), $subscribers))->register();
        $purpose = new PurposeImport($wpdb, $subscribers);
        (new DiagnosticsAdmin($wpdb,$foundation,$subscribers,$purpose))->register();
        (new PurposeImportAdmin($purpose))->register();
        if (Foundation::alpha()) {
            require_once __DIR__ . '/includes/class-consent-test-admin.php';
            (new ConsentTestAdmin(new ConsentTest($wpdb, $subscribers, $purpose)))->register();
        }
        $local=new LocalConsent($wpdb, $subscribers, $purpose);
        (new LocalConsentAdmin($local))->register();
        (new UnsubscribePage($local))->register();
        $withdrawal = new Withdrawal($wpdb);
        $withdrawalPage = new WithdrawalPage($withdrawal);
        $withdrawalPage->register();
        (new WithdrawalAdmin($withdrawal,$withdrawalPage))->register();
        (new ConfirmationPage($local))->register();
        $optIn = new OptIn($wpdb);
        (new OptInPage($optIn))->register();
        (new OptInAdmin($optIn))->register();
        (new ConfirmationCapture($local))->register();
    }
});

