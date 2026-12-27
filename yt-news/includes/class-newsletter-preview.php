<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }
require_once __DIR__ . '/class-newsletter-languages.php';

/** Private, current-revision previews and attachment downloads. No public URL or recipient context. */
final class NewsletterPreview
{
    private const SAVE = 'yt_news_email_settings';
    private const GET_FILE = 'yt_news_download_email';
    private const REFRESH = 'yt_news_refresh_articles';

    public static function register(): void
    {
        TestCapture::register();
        add_action('admin_post_' . self::SAVE, [self::class,'save']);
        add_action('admin_post_' . self::GET_FILE, [self::class,'download']);
        add_action('admin_post_' . self::REFRESH, [self::class,'refreshArticles']);
    }

    public static function url(int $id): string
    {
        return add_query_arg('preview', $id, NewsletterAdmin::url());
    }

    public static function headers(): void
    {
        nocache_headers();
        header('Cache-Control: private, no-store, max-age=0');
        header('Referrer-Policy: no-referrer');
        header('X-Content-Type-Options: nosniff');
        header('X-Robots-Tag: noindex, nofollow, noarchive');
    }

    private static function positive(mixed $value): int
    {
        if (!is_string($value) || (string)(int)$value !== $value || (int)$value < 1) {
            NewsletterEditor::deny();
        }
        return (int)$value;
    }

    private static function stop(string $issue, int $status = 422): never
    {
        wp_die(esc_html($issue), '', ['response'=>$status, 'back_link'=>true]);
        exit;
    }

    private static function load(int $id): array
    {
        $record = NewsletterDrafts::find($id);
        if (!$record) { NewsletterEditor::deny(); }
        return $record;
    }

    public static function current(array $record): array
    {
        $issue = NewsletterLayout::issue($record['layout'], $record['theme']);
        if ($issue !== '') { return ['issue'=>$issue, 'artifact'=>null]; }
        $media = NewsletterMedia::inspect($record['layout']);
        if ($media['issue'] !== '') { return ['issue'=>$media['issue'], 'artifact'=>null]; }
        return NewsletterRenderer::render($record, $media['images']);
    }

    private static function nonce(string $action, int $id, int $revision, string $digest): string
    {
        return implode('|', [$action, $id, $revision, $digest]);
    }

    private static function authorize(string $action, string $digest = ''): array
    {
        self::headers();
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !NewsletterEditor::allowed()) {
            NewsletterEditor::deny();
        }
        $id = self::positive($_POST['draft'] ?? null);
        $revision = self::positive($_POST['revision'] ?? null);
        if (!is_string($_POST['_wpnonce'] ?? null)
            || !wp_verify_nonce($_POST['_wpnonce'], self::nonce($action, $id, $revision, $digest))) {
            NewsletterEditor::deny();
        }
        $record = self::load($id);
        if ($record['revision'] !== $revision) { self::stale(); }
        return $record;
    }

    private static function stale(): never
    {
        self::stop(__('The saved newsletter or one of its images changed. Open Preview email again to see the latest version.', 'yt-news'), 409);
    }

    public static function save(): never
    {
        $record = self::authorize(self::SAVE);
        $profile = $_POST['profile'] ?? null;
        if (!is_array($profile) || count($profile) !== count($record['profile']) || array_diff_key($profile, $record['profile'])) {
            self::stop(__('The email settings are incomplete or contain unknown fields. Reopen the draft.', 'yt-news'));
        }
        foreach ($profile as $key=>$value) {
            if (!is_string($value)) { NewsletterEditor::deny(); }
            $value = wp_unslash($value);
            if (in_array($key, ['width','padding','gap'], true) && (string)(int)$value === $value) {
                $value = (int)$value;
            }
            $profile[$key] = $value;
        }
        $saved = NewsletterDrafts::saveProfile($record['id'], $record['revision'], $profile);
        if (is_wp_error($saved)) {
            if ($saved->get_error_code() === 'stale_revision') { self::stale(); }
            self::stop($saved->get_error_message());
        }
        if (!wp_safe_redirect(add_query_arg('saved', $saved['revision'], self::url($record['id'])), 303)) {
            NewsletterEditor::deny();
        }
        exit;
    }

    /** Rebuild from the saved revision on both requests. No layout or article text comes from the form. */
    private static function articleChanges(array $record): array|\WP_Error
    {
        if ($record['theme'] !== NewsletterEditor::version()) {
            return new \WP_Error('version', __('Reopen this draft with the builder version that saved it.', 'yt-news'));
        }
        $issue = NewsletterLayout::issue($record['layout'], $record['theme']);
        if ($issue !== '') { return new \WP_Error('layout', $issue); }
        $review = NewsletterArticles::refresh($record['layout']);
        if (is_wp_error($review) || !$review['changes']) { return $review; }
        $record['layout'] = $review['layout'];
        ++$record['revision'];
        $result = self::current($record);
        if ($result['issue'] !== '') { return new \WP_Error('preview', $result['issue']); }
        $review['digest'] = hash('sha256', serialize([$review['stamp'], $review['changes'], $result['artifact']->digest]));
        return $review;
    }

    public static function refreshArticles(): never
    {
        global $wpdb;
        $digest = $_POST['digest'] ?? null;
        if (!is_string($digest) || !preg_match('/\A[a-f0-9]{64}\z/', $digest)) { NewsletterEditor::deny(); }
        $record = self::authorize(self::REFRESH, $digest);
        if (!RestoreGuard::open($wpdb)) { NewsletterEditor::deny(); }
        $review = self::articleChanges($record);
        if (is_wp_error($review)) { self::stop($review->get_error_message(), 409); }
        if (!$review['changes'] || !hash_equals($review['digest'], $digest)) {
            self::stop(__('The articles changed since your review. Open Preview email and choose Refresh articles again.', 'yt-news'), 409);
        }
        $saved = NewsletterDrafts::save($record['id'], $record['revision'], $review['layout'], $record['theme']);
        if (is_wp_error($saved)) {
            if ($saved->get_error_code() === 'stale_revision') { self::stale(); }
            self::stop($saved->get_error_message());
        }
        if (!wp_safe_redirect(add_query_arg('refreshed', $saved['revision'], self::url($record['id'])), 303)) {
            NewsletterEditor::deny();
        }
        exit;
    }

    public static function download(): never
    {
        $digest = $_POST['digest'] ?? null;
        $format = $_POST['format'] ?? null;
        if (!is_string($digest) || !preg_match('/\A[a-f0-9]{64}\z/', $digest)
            || !in_array($format, ['html','text'], true)) { NewsletterEditor::deny(); }
        $record = self::authorize(self::GET_FILE, $digest);
        $result = self::current($record);
        if ($result['issue'] !== '') { self::stop($result['issue']); }
        $mail = $result['artifact'];
        if (!hash_equals($mail->digest, $digest)) { self::stale(); }
        $html = $format === 'html';
        $name = 'yt-news-' . $mail->draft . '-r' . $mail->revision . ($html ? '.html' : '.txt');
        header('Content-Type: ' . ($html ? 'text/html' : 'text/plain') . '; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $name . '"');
        header("Content-Security-Policy: sandbox; default-src 'none'; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'");
        echo $html ? $mail->html : $mail->text;
        exit;
    }

    private static function hidden(string $action, int $id, int $revision, string $digest = ''): void
    {
        echo '<input type="hidden" name="action" value="' . esc_attr($action) . '">'
            . '<input type="hidden" name="draft" value="' . $id . '">'
            . '<input type="hidden" name="revision" value="' . $revision . '">';
        if ($digest !== '') { echo '<input type="hidden" name="digest" value="' . esc_attr($digest) . '">'; }
        wp_nonce_field(self::nonce($action, $id, $revision, $digest), '_wpnonce', false);
    }

    /** Preserve literal ampersands in user data, including strings which already look like HTML entities. */
    public static function literal(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8', true);
    }

    /** A saved review must not load mutable media. Keep alternative text readable at phone widths. */
    private static function describeImages(string $html): string
    {
        $parts = wp_html_split($html);
        foreach ($parts as $index => $part) {
            if (!str_starts_with($part, '<img ')) { continue; }
            $image = new \WP_HTML_Tag_Processor($part);
            $alt = $image->next_tag('IMG') ? $image->get_attribute('alt') : null;
            $parts[$index] = '<span style="display:block;padding:12px;background:#f0f3f7;color:#344258;overflow-wrap:anywhere">'
                . esc_html__('Image', 'yt-news')
                . (is_string($alt) && $alt !== '' ? ' — ' . self::literal($alt) : '') . '</span>';
        }
        return implode('', $parts);
    }

    /** Only the local preview changes. Message files always use the original stored HTML. */
    public static function sandbox(EmailArtifact $mail, bool $allowImages = true): string
    {
        $tags = new \WP_HTML_Tag_Processor($mail->html);
        while ($tags->next_tag('A')) {
            $tags->remove_attribute('href');
            $tags->set_attribute('aria-disabled', 'true');
        }
        $html = $tags->get_updated_html();
        $images = array_unique(array_column($mail->images, 'url'));
        if (!$allowImages && $images) { $html = self::describeImages($html); }
        $policy = "default-src 'none'; base-uri 'none'; form-action 'none'; style-src 'unsafe-inline'";
        if ($allowImages && $images) { $policy .= '; img-src ' . implode(' ', $images); }
        $meta = '<meta http-equiv="Content-Security-Policy" content="' . self::literal($policy)
            . '"><meta name="referrer" content="no-referrer">';
        if (substr_count($html, '<head>') !== 1 || str_contains($html, '<a href=')) { NewsletterEditor::deny(); }
        return str_replace('<head>', '<head>' . $meta, $html);
    }

    /** A separate read-only view keeps proposed changes out of the saved preview and mailing controls. */
    private static function articleReview(array $record): void
    {
        if (($_GET['review_articles'] ?? null) !== (string)$record['revision']) { self::stale(); }
        $back = esc_url(self::url($record['id']));
        echo '<div class="wrap yt-proof"><p><a href="' . $back . '">' . esc_html__('Back to email preview', 'yt-news')
            . '</a></p><h1>' . esc_html__('Refresh articles', 'yt-news') . '</h1><p>' . self::literal($record['title'])
            . ' &middot; ' . sprintf(esc_html__('Revision %d', 'yt-news'), $record['revision']) . '</p>';
        $review = self::articleChanges($record);
        if (is_wp_error($review)) {
            echo '<div class="notice notice-error inline"><p>' . esc_html($review->get_error_message()) . '</p></div>';
        } elseif (!$review['changes']) {
            echo '<p>' . esc_html__('There are no article changes to apply.', 'yt-news') . '</p>';
        } else {
            echo '<p>' . esc_html__('Compare the saved draft with the proposed updates. Applying changes replaces the article blocks shown below, including your edits to them. The rest of the draft stays as it is.', 'yt-news') . '</p>';
            foreach ($review['changes'] as $index=>$change) {
                echo '<section class="yt-paper"><h2>' . sprintf(esc_html__('Change %d', 'yt-news'), $index + 1)
                    . '</h2><div class="yt-grid">';
                foreach (['before'=>__('Saved draft', 'yt-news'), 'after'=>__('Proposed update', 'yt-news')] as $key=>$label) {
                    echo '<div><h3>' . esc_html($label) . '</h3><p dir="auto" style="white-space:pre-wrap">'
                        . self::literal($change[$key]) . '</p></div>';
                }
                echo '</div></section>';
            }
            echo '<form id="yt-news-refresh-articles" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
            self::hidden(self::REFRESH, $record['id'], $record['revision'], $review['digest']);
            echo '<p>' . esc_html__('Close the builder first. This saves a new draft revision without changing any saved mailings or sending email.', 'yt-news')
                . '</p><p><button class="button button-primary" type="submit">' . esc_html__('Apply article changes', 'yt-news')
                . '</button> <a class="button" href="' . $back . '">' . esc_html__('Cancel', 'yt-news') . '</a></p></form>';
        }
        echo '</div>';
    }

    public static function screen(): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET' || !class_exists(\WP_HTML_Tag_Processor::class)) {
            NewsletterEditor::deny();
        }
        $record = self::load(self::positive($_GET['preview'] ?? null));
        self::styles();
        if (isset($_GET['review_articles'])) { self::articleReview($record); return; }
        $result = self::current($record);
        $p = $record['profile'];
        echo '<div class="wrap yt-proof"><p><a href="' . esc_url(NewsletterAdmin::url()) . '">'
            . esc_html__('Back to newsletters', 'yt-news') . '</a></p><h1>'
            . esc_html__('Email preview', 'yt-news') . '</h1>';
        NewsletterAdmin::steps(2);
        if (($_GET['saved'] ?? null) === (string)$record['revision']) {
            echo '<div class="notice notice-success inline"><p>' . esc_html__('Email settings saved.', 'yt-news') . '</p></div>';
        }
        if (($_GET['refreshed'] ?? null) === (string)$record['revision']) {
            echo '<div class="notice notice-success inline"><p>' . esc_html__('Articles updated. Check the new draft preview below.', 'yt-news') . '</p></div>';
        }
        echo '<p>' . self::literal($record['title']) . ' &middot; '
            . sprintf(esc_html__('Revision %d', 'yt-news'), $record['revision']) . '</p>';
        echo '<div class="yt-paper"><h2 dir="auto">' . self::literal($p['subject']) . '</h2><p>'
            . esc_html__('From', 'yt-news') . ' <strong>' . self::literal($p['sender']) . '</strong> &lt;'
            . self::literal($p['from']) . '&gt; &middot; ' . esc_html__('Reply to', 'yt-news') . ' ' . self::literal($p['reply']) . '</p>';
        self::settings($record);
        if (NewsletterArticles::hasArticles($record['layout'])) {
            echo '<p><a class="button" href="' . esc_url(add_query_arg('review_articles', $record['revision'], self::url($record['id'])))
                . '">' . esc_html__('Refresh articles', 'yt-news') . '</a> '
                . esc_html__('Review changes before updating this draft.', 'yt-news') . '</p>';
        }
        echo '</div>';
        if (isset($record['layout']->yt_news_body)) {
            echo '<p class="description">' . esc_html__('The saved YOOtheme design stays editable. This preview shows the email version. Check the order, formatting and links, especially for interactive elements.', 'yt-news') . '</p>';
        }
        $easy = !InterfaceMode::advanced() && NewsletterSingle::allowed();
        if (!$easy || $result['issue'] !== '') { DeliverySettings::draftTrial($record['id'], $result['artifact']); }
        if ($result['issue'] !== '') {
            echo '<div class="notice notice-error inline"><p><strong>' . esc_html__('Preview unavailable', 'yt-news')
                . '</strong></p><p>' . esc_html($result['issue']) . '</p></div></div>';
            return;
        }
        $mail = $result['artifact'];
        foreach ($mail->warnings as $warning) { echo '<div class="notice notice-warning inline"><p>' . esc_html($warning) . '</p></div>'; }
        CampaignAdmin::nextStep($mail);
        if ($easy) { DeliverySettings::draftTrial($record['id'], $mail); }
        echo '<p>' . esc_html__('This preview shows your last save. Links are inactive here. Opening the preview sends nothing.', 'yt-news') . '</p>';
        echo '<fieldset class="yt-views"><legend class="screen-reader-text">' . esc_html__('Preview format', 'yt-news') . '</legend>';
        foreach (['desktop'=>__('Desktop','yt-news'), 'mobile'=>__('Mobile','yt-news'), 'text'=>__('Plain text','yt-news')] as $key=>$label) {
            echo '<input class="screen-reader-text" type="radio" name="yt-view" id="yt-view-' . $key . '"'
                . ($key === 'desktop' ? ' checked' : '') . '><label for="yt-view-' . $key . '">' . esc_html($label) . '</label>';
        }
        // Let the email's own max-width and responsive columns follow the available viewport.
        echo '<div class="yt-stage"><iframe sandbox="" referrerpolicy="no-referrer" title="'
            . esc_attr__('HTML email preview', 'yt-news') . '" srcdoc="'
            . self::literal(self::sandbox($mail)) . '"></iframe></div>';
        echo '<pre id="yt-news-plain" lang="' . esc_attr(NewsletterLanguages::tag($p['lang'])) . '" dir="' . esc_attr($p['dir']) . '">'
            . self::literal($mail->text) . '</pre></fieldset>';
        echo '<form id="yt-news-download" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        self::hidden(self::GET_FILE, $mail->draft, $mail->revision, $mail->digest);
        echo '<button class="button" type="submit" name="format" value="html">' . esc_html__('Download HTML', 'yt-news')
            . '</button> <button class="button" type="submit" name="format" value="text">' . esc_html__('Download plain text', 'yt-news')
            . '</button> <span>' . sprintf(esc_html__('HTML size %s KiB', 'yt-news'), esc_html(number_format_i18n($mail->bytes / 1024, 1))) . '</span>';
        echo '<p class="description">' . esc_html__('Downloads keep your article links. The unsubscribe links are placeholders. Keep these files private and do not send them.', 'yt-news')
            . '</p></form>';
        TestCapture::panel($mail);
        echo '</div>';
    }

    private static function settings(array $record): void
    {
        $p = $record['profile'];
        echo '<details><summary>' . esc_html__('Email settings', 'yt-news') . '</summary>';
        echo '<form id="yt-news-settings" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        self::hidden(self::SAVE, $record['id'], $record['revision']);
        echo '<p>' . esc_html__('Use addresses you control for the sender, replies and footer contact. You can use the same address for all three. For a practice draft, keep all three addresses ending in .invalid.', 'yt-news') . '</p>'
            . '<p>' . esc_html__('Close the builder before saving. This saves a new revision without sending email. Your mail plugin may override the sender when you test.', 'yt-news') . '</p>';
        echo '<div class="yt-grid">';
        $fields = [
            'subject'=>[__('Subject','yt-news'),'text',160],
            'sender'=>[__('Sender name','yt-news'),'text',100],
            'from'=>[__('Sender email','yt-news'),'email',254],
            'reply'=>[__('Reply to','yt-news'),'email',254],
            'contact'=>[__('Footer contact','yt-news'),'email',254],
            'lang'=>[__('Footer language','yt-news'),NewsletterLanguages::options()],
            'dir'=>[__('Reading direction','yt-news'),['ltr'=>__('Left to right','yt-news'), 'rtl'=>__('Right to left','yt-news')]],
            'font'=>[__('Font','yt-news'),['Arial'=>'Arial','Georgia'=>'Georgia','Verdana'=>'Verdana']],
            'width'=>[__('Email width in pixels','yt-news'),'number',480,640],
            'padding'=>[__('Section padding in pixels','yt-news'),'number',0,48],
            'gap'=>[__('Column gap in pixels','yt-news'),'number',0,48],
            'accent'=>[__('Link and button color','yt-news'),'color'],
        ];
        foreach ($fields as $key=>$field) {
            $name = 'profile[' . $key . ']';
            echo '<label>' . esc_html($field[0]);
            if (is_array($field[1])) {
                echo '<select name="' . $name . '">';
                foreach ($field[1] as $value=>$option) {
                    echo '<option value="' . esc_attr($value) . '"' . selected($p[$key], $value, false) . '>' . esc_html($option) . '</option>';
                }
                echo '</select>';
            } else {
                $limit = match ($field[1]) {
                    'color'=>'',
                    'number'=>' min="' . $field[2] . '" max="' . $field[3] . '"',
                    default=>' maxlength="' . $field[2] . '"',
                };
                echo '<input required name="' . $name . '" type="' . $field[1] . '" value="'
                    . self::literal((string)$p[$key]) . '"' . $limit
                    . ($field[1] === 'email' ? ' autocomplete="off" autocapitalize="none" spellcheck="false"' : '') . '>';
            }
            echo '</label>';
        }
        echo '</div><p><button class="button button-primary">' . esc_html__('Save email settings', 'yt-news') . '</button></p></form></details>';
    }

    private static function styles(): void
    {
        echo '<style>
        .yt-proof{max-width:980px;overflow-wrap:anywhere}
        .yt-proof .yt-paper{background:white;border:1px solid #c3c4c7;padding:18px 22px}
        .yt-proof .yt-paper h2{margin:0;font-size:19px;line-height:1.35}
        .yt-proof summary{cursor:pointer;color:#135e96;font-weight:600;display:list-item}
        .yt-proof .yt-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(225px,100%),1fr));gap:16px}
        .yt-proof .yt-grid label{font-weight:600}
        .yt-proof .yt-grid input,.yt-proof .yt-grid select{display:block;box-sizing:border-box;width:100%;margin:4px 0 0;min-height:36px;font-weight:400}
        .yt-proof #yt-news-refresh-articles .button{margin:0 8px 8px 0;max-width:100%;height:auto;white-space:normal}
        .yt-proof .yt-views{min-width:0;margin:16px 0}
        .yt-proof .yt-views>label{display:inline-block;background:white;padding:9px 14px;border:1px solid #8c8f94;margin:0 4px 6px 0;color:#135e96;border-radius:4px;font-weight:600}
        .yt-proof .yt-views input:checked+label{background:#135e96;border-color:#135e96;color:white}
        .yt-proof .yt-views input:focus-visible+label{outline:2px solid #135e96;outline-offset:2px}
        .yt-proof .yt-stage{background:#e2e7ed;border:1px solid #c3c4c7;overflow:auto}
        .yt-proof .yt-stage iframe{display:block;width:100%;height:64vh;min-height:360px;margin:auto;border:0}
        .yt-proof #yt-view-mobile:checked~.yt-stage iframe{max-width:375px}
        .yt-proof #yt-news-plain{display:none;background:white;padding:20px;white-space:pre-wrap;overflow-wrap:anywhere;line-height:1.6;border:1px solid #c3c4c7;margin:0}
        .yt-proof #yt-view-text:checked~.yt-stage{display:none}
        .yt-proof #yt-view-text:checked~#yt-news-plain{display:block}
        .yt-proof #yt-news-download button{margin:0 6px 8px 0}
        @media (max-width:782px){
            .yt-proof .yt-grid input,.yt-proof .yt-grid select,.yt-proof .button,.yt-proof .yt-views>label{box-sizing:border-box;min-height:44px}
        }
        </style>';
    }
}
