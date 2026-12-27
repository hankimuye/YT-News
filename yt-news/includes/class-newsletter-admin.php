<?php
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

final class NewsletterAdmin
{
    const SLUG = 'yt-news-newsletters';

    public static function register(): void
    {
        NewsletterPreview::register();
        add_action('admin_menu', static function (): void {
            $title = __('Newsletters', 'yt-news');
            $hook = add_submenu_page('yt-news', $title, $title, Access::NEWSLETTERS, self::SLUG, [self::class,'screen'], 1);
            if ($hook && (isset($_GET['preview']) || isset($_GET['templates']))) {
                add_action('load-' . $hook, [NewsletterPreview::class, 'headers']);
            }
        }, 12);
        add_action('admin_post_yt_news_start_draft', [self::class,'start']);
        add_action('admin_post_yt_news_upgrade_theme', [self::class,'upgradeTheme']);
    }

    public static function url(): string
    {
        return admin_url('admin.php?page=' . self::SLUG);
    }

    private static function form(int $id = 0): void
    {
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="yt_news_start_draft"><input type="hidden" name="draft" value="' . (int)$id . '">';
        wp_nonce_field('yt_news_start_draft_' . $id, '_wpnonce', false);
        if (!$id) { self::draftFields(); }
        echo '<button class="button' . ($id ? '' : ' button-primary') . '">' . ($id ? esc_html__('Edit with YOOtheme', 'yt-news')
            : esc_html__('Create and open draft', 'yt-news')) . '</button></form>';
    }

    public static function draftFields(): void
    {
        echo '<label for="yt-news-title"><strong>' . esc_html__('Draft title', 'yt-news') . '</strong></label>';
        echo '<p><input id="yt-news-title" name="title" type="text" required maxlength="160" class="regular-text" value="'
            . esc_attr__('My first newsletter', 'yt-news') . '"></p>';
        echo '<fieldset><legend><strong>' . esc_html__('Starting layout', 'yt-news') . '</strong></legend>';
        echo '<p><label><input type="radio" name="layout" value="sample" checked> '
            . esc_html__('Two columns with a headline, two articles, a divider and a button', 'yt-news') . '</label></p>';
        echo '<p><label><input type="radio" name="layout" value="simple"> '
            . esc_html__('One column with a headline and a paragraph', 'yt-news') . '</label></p></fieldset>';
    }

    public static function canCreate(): bool
    {
        return NewsletterEditor::allowed() && NewsletterEditor::version() !== '';
    }

    public static function creating(): bool
    {
        return !isset($_GET['preview']) && ($_GET['new'] ?? null) === '1' && self::canCreate();
    }

    public static function screen(): void
    {
        if (!self::permitted()) { NewsletterEditor::deny(); }
        if (isset($_GET['preview'])) { NewsletterPreview::screen(); return; }
        $version = NewsletterEditor::version();
        $ready = NewsletterEditor::allowed();
        $available = $version !== '' && $ready;
        echo '<div class="wrap"><h1>' . esc_html__('Newsletters', 'yt-news') . '</h1>';
        RecordNameAdmin::notice('newsletter');
        DeliverySettings::missingDraftNotice();
        if (!$available) {
            echo '<div class="notice notice-warning inline"><p>'
                . esc_html__('To edit newsletters, complete YT News setup, use HTTPS and activate YOOtheme Pro 5.0.59 or later. Existing drafts are preserved.', 'yt-news')
                . '</p></div>';
            if (!$ready) { echo '</div>'; return; }
        }
        if (($_GET['theme-upgraded'] ?? null) === '1') {
            echo '<div class="notice notice-success inline"><p>'
                . esc_html__('Draft upgraded. Its earlier revisions are preserved. You can now edit it.', 'yt-news')
                . '</p></div>';
        }
        if ($ready && isset($_GET['templates'])) {
            TemplateAdmin::screen();
            echo '</div>';
            return;
        }
        if (self::creating() && NewsletterTemplates::all()) { TemplateView::link(); }
        if (self::creating()) {
            self::steps(1);
            self::starter();
        } else {
            echo '<p>' . (Access::can(Access::PREPARE)
                ? esc_html__('Choose Preview email to check your newsletter and choose who will receive it.', 'yt-news')
                : esc_html__('Choose Preview email to check a saved newsletter. Your drafts are private.', 'yt-news')) . '</p>';
            self::listing($version);
        }
        echo '</div>';
    }

    /** A progress indicator only. Changing steps can require a signed form. */
    public static function steps(int $current, ?bool $newsletter=null): void
    {
        if (!Access::can(Access::NEWSLETTERS) || !Access::can(Access::PREPARE)) { return; }
        $guided=$newsletter !== false && NewsletterSingle::allowed();
        $easy=$guided && !InterfaceMode::advanced();
        echo '<ol class="ytn-steps'.($easy?' ytn-steps-easy':'').'" aria-label="' . esc_attr__('Newsletter steps', 'yt-news') . '">';
        if ($easy) {
            $current=$current===4 ? 3 : min(2,$current);
            $steps=[1=>__('Write','yt-news'), 2=>__('Recipients','yt-news'), 3=>__('Review and send','yt-news')];
        } else {
            $steps=$guided
                ? [1=>__('Write', 'yt-news'), 2=>__('Select recipients', 'yt-news'),
                    3=>__('Test email (optional)', 'yt-news'), 4=>__('Review and send', 'yt-news')]
                : [1=>__('Write', 'yt-news'), 2=>__('Preview & test', 'yt-news'),
                    3=>__('Recipients', 'yt-news'), 4=>($newsletter ? __('Final review','yt-news') : __('Rehearse', 'yt-news'))];
        }
        foreach ($steps as $step=>$label) {
            echo '<li' . ($current === $step ? ' aria-current="step"' : '') . '><span aria-hidden="true">'
                . $step . '</span><div>' . esc_html($label)
                . ($step === 4 && !Access::can(Access::CONTROL)
                    ? '<small>' . esc_html__('Requires approval access', 'yt-news') . '</small>' : '')
                . '</div></li>';
        }
        echo '</ol>';
    }

    private static function starter(): void
    {
        echo '<div class="card" style="max-width:680px;margin-bottom:24px;padding:18px 22px 22px">';
        echo '<h2 style="margin-top:0">' . esc_html__('New newsletter', 'yt-news') . '</h2>';
        echo '<p>' . esc_html__('Choose a layout and edit it in YOOtheme. Try a Grid for articles, a Gallery for images or a Panel for a featured story.', 'yt-news') . '</p>';
        if (!current_user_can('upload_files')) {
            echo '<p class="notice notice-info inline">' . esc_html__('Your WordPress account needs Media Library access to choose an image. You can still edit the text and layout.', 'yt-news') . '</p>';
        }
        self::form();
        echo '</div>';
    }

    /** Shared by the two draft lists. Keep column headers accessible when rows stack. */
    public static function tableHeader(array $labels): void
    {
        echo '<style>
            .yt-news-records :is(th,td,strong,bdi){overflow-wrap:anywhere}
            .yt-news-records tbody tr{scroll-margin-top:calc(var(--wp-admin--admin-bar--height,46px) + 8px)}
            .yt-news-records tbody th{width:25%}
            .yt-news-records .yt-news-rename{contain:inline-size}
            .yt-news-records :is(form,input,.button){max-width:100%;box-sizing:border-box}
            .yt-news-records .button{height:auto;white-space:normal}
            .yt-news-records .yt-news-field-label{display:none}
            @media (max-width:782px){
                .yt-news-records thead{position:absolute;width:1px;height:1px;overflow:hidden;clip-path:inset(50%)}
                .yt-news-records,.yt-news-records :is(tbody,tr,tbody th,td){display:block;width:auto}
                .yt-news-records tbody tr{padding:8px 0}
                .yt-news-records tbody :is(th,td){padding:4px 12px}
                .yt-news-records .yt-news-field-label{display:inline-block;min-width:8em;margin-inline-end:8px;font-weight:600}
                .yt-news-records .yt-news-rename summary{box-sizing:border-box;min-height:44px;line-height:32px}
                .yt-news-records :is(input[type=text],.button){min-height:44px}
            }
        </style>';
        echo '<table class="widefat striped yt-news-records" role="table"><thead role="rowgroup"><tr role="row">';
        foreach ($labels as $label) {
            echo '<th scope="col" role="columnheader">' . esc_html($label) . '</th>';
        }
        echo '</tr></thead><tbody role="rowgroup">';
    }

    public static function tableField(string $label, string $value): void
    {
        echo '<td role="cell"><span class="yt-news-field-label" aria-hidden="true">' . esc_html($label) . '</span> '
            . esc_html($value) . '</td>';
    }

    private static function listing(string $version): void
    {
        $rows = NewsletterDrafts::recent();
        if (!$rows) {
            echo '<p>' . esc_html__('Your drafts will appear here after you create one.', 'yt-news') . '</p>';
            if (self::canCreate()) {
                echo '<a class="button button-primary" href="' . esc_url(self::url() . '&new=1') . '">'
                    . esc_html__('New newsletter', 'yt-news') . '</a>';
            }
            return;
        }
        echo '<p>' . esc_html__('The 20 newest drafts appear here. Reopen a draft to check your saved changes.', 'yt-news') . '</p>';
        $revision = __('Revision','yt-news');
        $saved = __('Saved (UTC)','yt-news');
        $advanced = InterfaceMode::advanced();
        $campaign = $advanced && Campaigns::canPrepare();
        $headers = [__('Title','yt-news'), $revision];
        if ($advanced) { $headers[] = 'YOOtheme Pro'; }
        self::tableHeader([...$headers, $saved, __('Action','yt-news')]);
        foreach ($rows as $record) {
            echo '<tr role="row" id="yt-news-newsletter-' . (int)$record['id'] . '"><th scope="row" role="rowheader"><strong><bdi>'
                . htmlspecialchars($record['title'], ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8', true)
                . '</bdi></strong><br><small dir="ltr">#' . (int)$record['id'] . '</small>';
            RecordNameAdmin::form('newsletter', (string)$record['id'], $record['title'], $record['name_version']);
            echo '</th>';
            self::tableField($revision, (string)(int)$record['revision']);
            if ($advanced) { self::tableField('YOOtheme Pro', $record['theme']); }
            self::tableField($saved, $record['utc']);
            echo '<td role="cell">';
            echo '<div style="display:flex;flex-wrap:wrap;gap:8px;align-items:center">';
            echo '<a class="button button-primary" href="' . esc_url(NewsletterPreview::url($record['id'])) . '">'
                . esc_html__('Preview email', 'yt-news') . '</a>';
            if ($campaign) { CampaignAdmin::draftLink((int)$record['id']); }
            if ($record['theme'] === $version) {
                self::form($record['id']);
                TemplateView::draftLink($record['id']);
            }
            elseif (NewsletterDrafts::canUpgradeTheme($record['theme'], $version)) { self::upgradeForm($record); }
            else { echo esc_html__('Saved with another builder version. This draft is preserved for compatibility review.', 'yt-news'); }
            echo '</div></td></tr>';
        }
        echo '</tbody></table>';
    }

    private static function upgradeNonce(int $id, int $revision): string
    {
        return 'yt_news_upgrade_theme_' . $id . '_' . $revision;
    }

    private static function upgradeForm(array $record): void
    {
        $id = $record['id'];
        $revision = $record['revision'];
        echo '<form id="yt-news-upgrade-' . (int)$id . '" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">'
            . '<input type="hidden" name="action" value="yt_news_upgrade_theme">'
            . '<input type="hidden" name="draft" value="' . (int)$id . '">'
            . '<input type="hidden" name="revision" value="' . (int)$revision . '">';
        wp_nonce_field(self::upgradeNonce($id, $revision), '_wpnonce', false);
        echo '<button class="button" type="submit">' . esc_html__('Upgrade draft to YOOtheme 5.0.59', 'yt-news')
            . '</button><p class="description">' . esc_html__('Adds a new revision without changing previous revisions.', 'yt-news') . '</p></form>';
    }

    public static function upgradeTheme(): never
    {
        NewsletterPreview::headers();
        $id = $_POST['draft'] ?? null;
        $revision = $_POST['revision'] ?? null;
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !self::permitted() || !NewsletterEditor::allowed()
            || !is_string($id) || (string)(int)$id !== $id || (int)$id < 1
            || !is_string($revision) || (string)(int)$revision !== $revision || (int)$revision < 1
            || !is_string($_POST['_wpnonce'] ?? null)
            || !wp_verify_nonce($_POST['_wpnonce'], self::upgradeNonce((int)$id, (int)$revision))) {
            NewsletterEditor::deny();
        }
        $result = NewsletterDrafts::upgradeTheme((int)$id, (int)$revision);
        if (is_wp_error($result)) {
            $code = $result->get_error_code();
            $status = in_array($code, ['stale_revision','upgrade_unavailable','history_full'], true) ? 409 : 422;
            wp_die(esc_html($result->get_error_message()), '', ['response'=>$status, 'back_link'=>true]);
            exit;
        }
        if (!wp_safe_redirect(add_query_arg('theme-upgraded', '1', self::url()), 303)) {
            NewsletterEditor::deny();
        }
        exit;
    }

    private static function permitted(): bool
    {
        return Access::can(Access::NEWSLETTERS) && !is_multisite();
    }

    public static function start(): void
    {
        $raw = $_POST['draft'] ?? null;
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !self::permitted()
            || !is_string($raw) || (string)(int)$raw !== $raw || (int)$raw < 0
            || !is_string($_POST['_wpnonce'] ?? null) || !wp_verify_nonce($_POST['_wpnonce'], 'yt_news_start_draft_' . $raw)) {
            NewsletterEditor::deny();
        }
        $version = NewsletterEditor::version();
        if ($version === '' || !NewsletterEditor::allowed()) { NewsletterEditor::deny(); }
        $title = is_string($_POST['title'] ?? null) ? wp_unslash($_POST['title']) : '';
        if ((int)$raw) {
            $record = NewsletterDrafts::find((int)$raw);
        } else {
            // Older open forms had only the simple starter.
            $layout = match ($_POST['layout'] ?? 'simple') {
                'sample' => NewsletterLayout::sample($version),
                'simple' => NewsletterLayout::starter($version),
                default => NewsletterEditor::deny(),
            };
            if (!NewsletterLayout::valid($layout, $version)) { NewsletterEditor::deny(); }
            $record = NewsletterDrafts::create($title, $layout, $version);
        }
        if (is_wp_error($record)) {
            wp_die(esc_html($record->get_error_message()), '', ['response'=>400, 'back_link'=>true]);
        }
        if (!$record || $version !== $record['theme']) { NewsletterEditor::deny(); }
        $issue = NewsletterLayout::storedIssue($record['layout'], $version);
        if ($issue === '' && !NewsletterPage::available()) { $issue = NewsletterMedia::issue($record['layout']); }
        if ($issue !== '') {
            wp_die(esc_html($issue . ' ' . __('The saved draft is intact. Restore the original media or layout before reopening it.', 'yt-news')),
                '', ['response'=>422, 'back_link'=>true]);
        }
        $location = NewsletterEditor::url($record);
        if (!$location || !wp_safe_redirect($location, 303)) { NewsletterEditor::deny(); }
        exit;
    }
}
