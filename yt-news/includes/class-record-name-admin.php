<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/** Inline, keyboard-accessible rename controls for private records only. */
final class RecordNameAdmin
{
    private const ACTION = 'yt_news_rename';

    public static function register(): void
    {
        add_action('admin_post_' . self::ACTION, [self::class, 'save']);
    }

    private static function nonce(string $kind, string $id, string $version, string $view, array $cursor): string
    {
        $scope = implode('|', [self::ACTION, get_current_user_id(), $kind, $id, $version, $view]);
        return CampaignAdmin::scope($scope, $cursor);
    }

    private static function url(string $kind, string $id, string $view, array $cursor, bool $saved = false): string
    {
        $args = ['page'=>$kind === 'newsletter' ? NewsletterAdmin::SLUG : CampaignAdmin::SLUG];
        if ($view === 'detail') { $args['campaign'] = $id; }
        if ($saved) { $args['renamed'] = $id; }
        $url = add_query_arg($args + $cursor, admin_url('admin.php'));
        return $view === 'list' ? $url . '#yt-news-' . $kind . '-' . $id : $url;
    }

    public static function label(string $kind): string
    {
        if ($kind === 'newsletter') { return __('Newsletter name', 'yt-news'); }
        return InterfaceMode::advanced() ? __('Campaign name', 'yt-news') : __('Mailing name', 'yt-news');
    }

    public static function form(string $kind, string $id, string $name, string $version, bool $detail = false, array $cursor = []): void
    {
        if ($version === '') {
            echo '<p class="description">' . esc_html__('The saved name could not be verified.', 'yt-news') . '</p>';
            return;
        }
        $form = 'yt-news-rename-' . $kind . '-' . $id;
        $view = $detail ? 'detail' : 'list';
        $label = self::label($kind);
        $fields = ['action'=>self::ACTION, 'kind'=>$kind, 'target'=>$id, 'version'=>$version, 'view'=>$view,
            'rename_nonce'=>wp_create_nonce(self::nonce($kind, $id, $version, $view, $cursor))] + $cursor;
        echo '<details class="yt-news-rename" style="margin:4px 0;max-width:100%">'
            . '<summary style="cursor:pointer;color:#135e96;font-weight:400;padding:6px 0;width:fit-content">'
            . esc_html__('Rename', 'yt-news') . '</summary>'
            . '<form id="' . esc_attr($form) . '" method="post" action="' . esc_url(admin_url('admin-post.php')) . '"'
            . ' style="font-weight:400;max-width:28em;white-space:normal;text-align:start;margin:4px 0 12px">';
        foreach ($fields as $key=>$value) {
            echo '<input type="hidden" name="' . esc_attr($key) . '" value="' . esc_attr($value) . '">';
        }
        echo '<label for="' . esc_attr($form) . '-input"><strong>' . esc_html($label) . '</strong></label>'
            . '<input type="text" id="' . esc_attr($form) . '-input" dir="auto" name="name" required maxlength="160"'
            . ' style="box-sizing:border-box;display:block;margin:4px 0;width:100%;min-width:0" value="'
            . htmlspecialchars($name, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8', true) . '">'
            . '<p class="description" style="margin:4px 0 10px">'
            . esc_html__('For your records only. The email subject stays the same.', 'yt-news') . '</p>'
            . '<div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap">'
            . '<button type="submit" class="button button-primary">' . esc_html__('Save name', 'yt-news') . '</button>'
            . '<a href="' . esc_url(self::url($kind, $id, $view, $cursor)) . '">' . esc_html__('Cancel', 'yt-news') . '</a>'
            . '</div></form></details>';
    }

    public static function notice(string $kind): void
    {
        $id = $_GET['renamed'] ?? null;
        if (!is_string($id) || !RecordNames::validTarget($kind, $id)) { return; }
        $message = match (true) {
            $kind === 'newsletter' => __('Newsletter name saved.', 'yt-news'),
            InterfaceMode::advanced() => __('Campaign name saved.', 'yt-news'),
            default => __('Mailing name saved.', 'yt-news'),
        };
        echo '<div class="notice notice-success inline"><p>' . esc_html($message) . '</p></div>';
    }

    private static function field(string $key): string
    {
        $value = $_POST[$key] ?? null;
        return is_string($value) && strlen($value) <= 1280 ? wp_unslash($value) : '';
    }

    private static function fail(string $message, int $status): never
    {
        wp_die(esc_html($message), '', ['response'=>$status, 'back_link'=>true]);
        exit;
    }

    public static function save(): never
    {
        NewsletterPreview::headers();
        $kind = self::field('kind');
        $id = self::field('target');
        $version = self::field('version');
        $view = self::field('view');
        $cursor = CampaignAdmin::cursor($_POST);
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || self::field('action') !== self::ACTION
            || !is_ssl() || !RecordNames::validTarget($kind, $id)
            || ($view !== 'list' && !($kind === 'campaign' && $view === 'detail'))
            || $cursor === false || ($cursor && $kind !== 'campaign')
            || !wp_verify_nonce(self::field('rename_nonce'), self::nonce($kind, $id, $version, $view, $cursor))) {
            self::fail(__('Permission denied.', 'yt-news'), 403);
        }
        $result = RecordNames::rename($kind, $id, $version, self::field('name'));
        if ($result === 'denied') { self::fail(__('Permission denied.', 'yt-news'), 403); }
        if ($result === 'invalid') { self::fail(__('Enter a plain name of 1 to 160 characters.', 'yt-news'), 422); }
        if ($result === 'stale') {
            self::fail(__('The name changed in another tab. Reload the list before renaming it again.', 'yt-news'), 409);
        }
        if (!in_array($result, ['saved','unchanged'], true)) {
            self::fail(__('The name could not be saved. Reopen the list and try again.', 'yt-news'), 409);
        }
        if (!wp_safe_redirect(self::url($kind, $id, $view, $cursor, true), 303)) { self::fail(__('Permission denied.', 'yt-news'), 403); }
        exit;
    }
}
