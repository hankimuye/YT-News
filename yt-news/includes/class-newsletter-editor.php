<?php
namespace YTNews;

use YOOtheme\Builder;
use YOOtheme\Builder\BuilderConfig;
use YOOtheme\Config;
use YOOtheme\Event;
use YOOtheme\Metadata;
use YOOtheme\Theme\Styler\StylerConfig;
use YOOtheme\Theme\Wordpress\Listener\LoadCustomizerData;
use YOOtheme\Url;
use function YOOtheme\app;

if (!defined('ABSPATH')) { exit; }

/** Bridge to the installed editor. Scoped to one authorized launch of one private revision. */
final class NewsletterEditor
{
    private const SAVE = 'yt_news_builder';
    private const PARAM = 'yt_news_editor';
    private const PREVIEW = 'yt_news_canvas';

    public static function register(): void
    {
        if (isset($_GET[self::PARAM]) || isset($_GET[self::PREVIEW])) {
            add_action('init', [self::class, 'route'], 1);
        }
        add_action('wp_ajax_' . self::SAVE, [self::class,'save']);
    }

    public static function allowed(): bool
    {
        global $wpdb;
        if (!is_ssl() || !Access::can(Access::NEWSLETTERS) || is_multisite() || Foundation::retired()) {
            return false;
        }
        return (new Foundation($wpdb))->readiness()['ready'] === true;
    }

    private static function same_site(string $url): bool
    {
        $base = wp_parse_url(admin_url());
        $dest = wp_parse_url($url);
        return is_array($base) && is_array($dest) && ($base['scheme'] ?? '') === 'https'
            && ($dest['scheme'] ?? '') === 'https' && !isset($dest['user']) && !isset($dest['pass'])
            && strtolower($base['host'] ?? '') === strtolower($dest['host'] ?? '')
            && ($base['port'] ?? 443) === ($dest['port'] ?? 443);
    }

    /** Inactive or incompatible theme must leave M01 and previously saved records alone. */
    public static function version(): string
    {
        try {
            if (!self::same_site(home_url('/')) || !self::same_site(get_template_directory_uri())
                || !function_exists('YOOtheme\\app') || !class_exists(Builder::class)
                || !class_exists(Event::class) || !class_exists(Url::class)
                || !class_exists(LoadCustomizerData::class) || !class_exists(BuilderConfig::class)) {
                return '';
            }
            $config = app(Config::class);
            $version = $config->get('theme.version');
            if ($config->get('theme.template') !== get_template() || !is_string($version)
                || !preg_match('/\A[0-9]+\.[0-9]+\.[0-9]+\z/', $version)
                || version_compare($version, '5.0.58', '<')) { return ''; }
            return $version;
        } catch (\Throwable $e) { return ''; }
    }

    public static function deny(int $status = 403): never
    {
        nocache_headers();
        wp_die(esc_html__('This private editor session is unavailable. Reopen the draft from YT News → Newsletters.', 'yt-news'),
            '', ['response'=>$status]);
        exit;
    }

    private static function key(string $ticket): string
    {
        return 'yt_news_draft_' . $ticket;
    }

    private static function site(string $ticket): string
    {
        // Authenticated admin-ajax keeps newsletter previews out of normal frontend routes
        // and out of the visitor-side shared YOOtheme preview settings transient.
        return add_query_arg(['action'=>self::PREVIEW, 'yootheme'=>'customizer', self::PREVIEW=>$ticket,
            'yt_news_guard'=>wp_create_nonce(self::key($ticket))], admin_url('admin-ajax.php'));
    }

    public static function url(array $record): string
    {
        if (!self::allowed() || $record['theme'] !== self::version()) { return ''; }
        $ticket = $record['id'] . '.' . $record['revision'] . '.' . bin2hex(random_bytes(16));
        $url = Url::route('customizer', [
            'site'=>self::site($ticket), 'return'=>NewsletterAdmin::url(), 'section'=>'builder',
            self::PARAM=>$ticket, 'yt_news_guard'=>wp_create_nonce(self::key($ticket)),
        ]);
        return self::same_site($url) ? $url : '';
    }

    private static function ticket(bool $preview = false): string
    {
        $ticket = $_GET[$preview ? self::PREVIEW : self::PARAM] ?? null;
        $nonce = $_GET['yt_news_guard'] ?? null;
        if (!is_string($ticket) || !preg_match('/\A[1-9][0-9]{0,17}\.[1-9][0-9]{0,2}\.[0-9a-f]{32}\z/', $ticket)
            || !is_string($nonce) || !self::allowed() || !wp_verify_nonce($nonce, self::key($ticket) . (($_GET['action'] ?? '') === self::SAVE ? '_save' : ''))) {
            self::deny();
        }
        return $ticket;
    }

    private static function record(string $ticket, bool $readOnly = false): array
    {
        [$id, $base] = explode('.', $ticket);
        $record = NewsletterDrafts::find((int) $id);
        if (!$record || $record['theme'] !== self::version() || !NewsletterLayout::valid($record['layout'], $record['theme'])) {
            self::deny();
        }
        // A preview reload may refresh the builder's collision value. A stale launch is still stale.
        if (!$readOnly && $record['revision'] !== (int)$base && !hash_equals($record['editor'], hash('sha256', $ticket))) {
            self::deny(409);
        }
        return $record;
    }

    private static function privacy_headers(): void
    {
        nocache_headers();
        header('Cache-Control: private, no-store, max-age=0');
        header('Referrer-Policy: no-referrer');
        header('X-Robots-Tag: noindex, nofollow, noarchive');
        header('X-Frame-Options: SAMEORIGIN');
        header('X-Content-Type-Options: nosniff');
    }

    public static function route(): void
    {
        self::privacy_headers();
        $preview = isset($_GET[self::PREVIEW]);
        if ($preview === isset($_GET[self::PARAM])) { self::deny(); }
        $ticket = self::ticket($preview);
        $method = $_SERVER['REQUEST_METHOD'] ?? '';
        // Block persistence of any theme configuration migration in this request, including preview.
        add_filter('pre_update_option_theme_mods_' . get_stylesheet(), static fn($value,$before)=>$before, PHP_INT_MAX, 2);
        if ($preview) {
            if (!is_admin() || !wp_doing_ajax() || ($_GET['action'] ?? '') !== self::PREVIEW
                || ($_REQUEST['action'] ?? '') !== self::PREVIEW || ($_GET['yootheme'] ?? '') !== 'customizer'
                || $method !== 'POST' || !is_string($_POST['customizer_session'] ?? null)
                || !wp_verify_nonce($_POST['customizer_session'], 'yootheme_session')) { self::deny(); }
            $payload = self::decode($_POST['customizer'] ?? null);
            if (!$payload || !empty($payload->config) || isset($payload->template) || isset($payload->widget)) {
                self::deny();
            }
            $page = $payload->page ?? null;
            if ($page !== null && !is_object($page)) { self::deny(); }
            add_action('wp_ajax_' . self::PREVIEW, static function () use ($ticket,$page): void {
                self::preview($ticket, $page);
            }, 50);
            return;
        }
        if (!is_admin() || !wp_doing_ajax()) { self::deny(); }
        $action = $_GET['action'] ?? null;
        if ($action === self::SAVE && ($_REQUEST['action'] ?? '') === self::SAVE) { return; }
        if ($action !== 'yootheme' || ($_REQUEST['action'] ?? '') !== $action
            || ($_GET['yootheme'] ?? '') !== 'customizer' || $method !== 'GET'
            || ($_GET['section'] ?? 'builder') !== 'builder' || ($_GET['return'] ?? '') !== NewsletterAdmin::url()
            || ($_GET['site'] ?? '') !== self::site($ticket)) { self::deny(); }
        add_action('wp_ajax_yootheme', static function () use ($ticket): void {
            self::scope($ticket);
        }, -100);
    }

    /** Native PHP events run only in the signed editor request. No client patch or global editor filter. */
    private static function scope(string $ticket): void
    {
        $record = self::record($ticket, true);
        self::privacy_headers();
        // The builder removes section from the address bar. A refresh starts from stored data.
        if (!isset($_GET['section'])) {
            $location = self::url($record);
            if (!$location || !wp_safe_redirect($location, 303)) { self::deny(); }
            exit;
        }
        // A duplicated URL must not let two editor windows share write authority.
        $ticket = $record['id'] . '.' . $record['revision'] . '.' . bin2hex(random_bytes(16));
        $route = add_query_arg(['action'=>self::SAVE, self::PARAM=>$ticket,
            'yt_news_guard'=>wp_create_nonce(self::key($ticket) . '_save')], admin_url('admin-ajax.php'));
        Event::on('url.route', static fn($pattern)=>$pattern === '' ? $route : null, -100);
        Event::on('customizer.init', static function (): void {
            $config = app(Config::class);
            $panel = $config->get('customizer.panels.builder');
            if (!is_array($panel)) { self::deny(); }
            unset($panel['parent']);
            $panel['title'] = __('Newsletter', 'yt-news');
            $config->set('customizer.panels.builder', $panel);
            $config->set('customizer.sections', ['builder'=>$panel]);
        }, -100);
        // Use the installed stylesheet in the private preview. Do not fetch or rebuild a site style.
        add_action('admin_footer', static function (): void {
            app(Config::class)->set('customizer.config.style', '');
        }, 1);
        Event::on(StylerConfig::class, static function ($config): void {
            $config->set('update', false);
        }, -100);
        Event::on('builder.type', static function (array $type): array {
            if (in_array($type['name'] ?? '', ['headline','text'], true)) {
                $content = $type['fields']['content'];
                unset($content['source']);
                $type['fields'] = ['content'=>$content];
                $type['fieldset'] = ['default'=>['fields'=>['content']]];
            }
            return $type;
        }, -100);
        Event::on(BuilderConfig::class, static function ($config): void {
            $elements = array_intersect_key($config->get('elements'), array_flip(NewsletterLayout::TYPES));
            if (count($elements) !== count(NewsletterLayout::TYPES)) { self::deny(); }
            $config->set('elements', $elements);
        }, -100);
        if (Url::route() !== $route) { self::deny(); }
    }

    private static function decode($encoded): ?object
    {
        if (!is_string($encoded) || strlen($encoded) > 400000) { return null; }
        $raw = base64_decode($encoded, true);
        $data = is_string($raw) ? json_decode($raw, false, 32) : null;
        return is_object($data) ? $data : null;
    }

    private static function collision(array $record): array
    {
        return ['contentHash'=>hash('sha256', $record['id'] . '.' . $record['revision'] . '.' . $record['editor']),
            'modifiedBy'=>__('Newsletter editor', 'yt-news')];
    }

    /** Private POST response for the native editor iframe. Never creates a public WP query. */
    private static function preview(string $ticket, ?object $page): never
    {
        $record = self::record($ticket, true);
        $editing = $page !== null && (array)$page !== [];
        if ($editing && ($page->id ?? 0) !== $record['id']) { self::deny(); }
        $layout = $editing ? ($page->content ?? null) : $record['layout'];
        $unsupported = !NewsletterLayout::valid($layout, $record['theme']);
        // Preserve the unsaved editor state. Only the safe, stored layout may be rendered in this case.
        if ($unsupported) { $layout = $record['layout']; }
        $config = app(Config::class);
        if (!$config->get('app.isCustomizer')) { self::deny(); }
        $builder = app(Builder::class);
        $source = json_encode($layout, JSON_THROW_ON_ERROR);
        // Keep the installed theme's native data binding, IDs and visual rendering. Never run
        // unrelated WordPress content filters, embeds, analytics, site menus or public widgets.
        $config->set('customizer.page', [
            'id'=>$record['id'], 'title'=>$record['title'], 'content'=>$builder->load($source),
            'preview'=>$editing, 'collision'=>self::collision($record),
        ]);
        $config->set('app.isBuilder', true);
        $metadata = app(Metadata::class);
        (new LoadCustomizerData($config, $metadata))->handle();
        $script = $metadata->get('script:customizer-data');
        if (!$script) { self::deny(); }
        $filters = $GLOBALS['wp_filter']['builder_content'] ?? null;
        unset($GLOBALS['wp_filter']['builder_content']);
        try {
            $body = $builder->render($source, ['prefix'=>'page', 'post'=>get_post($record['id'])]);
        } finally {
            if ($filters !== null) { $GLOBALS['wp_filter']['builder_content'] = $filters; }
        }
        self::privacy_headers();
        status_header(200);
        header('Content-Type: text/html; charset=UTF-8');
        $assets = get_template_directory_uri();
        echo '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">';
        echo '<title>' . esc_html__('Private newsletter draft','yt-news') . '</title>';
        foreach (['/css/theme.css','/assets/site/css/customizer.css'] as $css) {
            echo '<link rel="stylesheet" href="' . esc_url($assets . $css) . '">';
        }
        echo '</head><body>';
        if ($unsupported) {
            echo '<div class="uk-alert-warning uk-padding-small" role="alert">'
                . esc_html__('Showing the last saved draft. Undo the unsupported change to save. For this test, edit only the headline and paragraph.', 'yt-news') . '</div>';
        }
        echo '<main id="tm-main" class="tm-main">' . $body . '</main>' . $script . '</body></html>';
        exit;
    }

    public static function save(): never
    {
        self::privacy_headers();
        $ticket = self::ticket();
        $record = self::record($ticket);
        $endpoint = $_GET['yootheme'] ?? '';
        $method = $_SERVER['REQUEST_METHOD'] ?? '';
        $csrf = $_SERVER['HTTP_X_XSRF_TOKEN'] ?? '';
        if (!is_string($csrf) || !wp_verify_nonce($csrf)) { self::deny(); }
        if ($method === 'GET' && in_array($endpoint, ['builder/pages','builder/library','theme/styles'], true)) {
            wp_send_json([]);
        }
        if ($method === 'GET' && $endpoint === 'builder/schema') { wp_send_json((object)[]); }
        if ($method !== 'POST' || $endpoint !== 'page'
            || !preg_match('~^application/json(?:\s*;|$)~i', $_SERVER['CONTENT_TYPE'] ?? '')) { self::deny(); }
        $raw = file_get_contents('php://input', false, null, 0, 500001);
        $request = is_string($raw) && strlen($raw) <= 500000 ? json_decode($raw, false, 8) : null;
        $page = self::decode($request->page ?? null);
        if (!$page || ($page->id ?? null) !== $record['id'] || ($request->overwrite ?? false) !== false) { self::deny(); }
        $expected = self::collision($record);
        if (($page->collision->contentHash ?? null) !== $expected['contentHash']) { self::deny(409); }
        if (!NewsletterLayout::valid($page->content ?? null, $record['theme'])) {
            wp_send_json(__('This first test supports changes to the starter headline and text only. Your earlier draft is intact.', 'yt-news'), 422);
        }
        $saved = NewsletterDrafts::save($record['id'], $record['revision'], $page->content, $record['theme'], hash('sha256', $ticket));
        if (is_wp_error($saved)) { wp_send_json($saved->get_error_message(), 409); }
        wp_send_json(['id'=>$saved['id'], 'collision'=>self::collision($saved)]);
    }
}
