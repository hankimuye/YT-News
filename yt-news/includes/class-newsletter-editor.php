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
                || !class_exists(\YOOtheme\Html\Html::class) || !class_exists(\WP_HTML_Tag_Processor::class)
                || !class_exists(Event::class) || !class_exists(Url::class)
                || !class_exists(LoadCustomizerData::class) || !class_exists(BuilderConfig::class)) {
                return '';
            }
            $config = app(Config::class);
            $version = $config->get('theme.version');
            if ($config->get('theme.template') !== get_template() || !is_string($version)
                || !preg_match('/\A[0-9]+\.[0-9]+\.[0-9]+\z/', $version)
                || version_compare($version, '5.0.59', '<')) { return ''; }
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
        if (!self::allowed() || $record['theme'] !== self::version()
            || (isset($record['layout']->yt_news_body) && !NewsletterPage::available())) { return ''; }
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
        if (!$record || $record['theme'] !== self::version()
            || (isset($record['layout']->yt_news_body) && !NewsletterPage::available())
            || NewsletterLayout::storedIssue($record['layout'], $record['theme']) !== '') {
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
            $panel['cls'] = [$panel['cls'] ?? '', 'yt-news-builder'];
            $config->set('customizer.panels.builder', $panel);
            $config->set('customizer.sections', ['builder'=>$panel]);
        }, -100);
        // YOOtheme 5.0.59 still inserts its Home panel above a parentless builder.
        // Keep the header space for the native save bar. A nested element adds a
        // sibling panel, so its Back link remains available through the usual UI.
        add_action('admin_head-yootheme-customizer', static function () use ($route): void {
            NewsletterEditorLibrary::assets($route);
            echo '<style id="yt-news-editor-navigation">
                .yo-customizer > .yo-sidebar:has(> .yo-sidebar-content > .yt-news-builder):not(:has(> .yo-sidebar-content > .yt-news-builder ~ .yo-sidebar-section:not(.v-leave-active)))
                > .yo-sidebar-header > .yo-sidebar-breadcrumb > a {
                    visibility: hidden !important;
                    pointer-events: none;
                }
            </style>';
        });
        // Use the installed stylesheet in the private preview. Do not fetch or rebuild a site style.
        add_action('admin_footer', static function (): void {
            app(Config::class)->set('customizer.config.style', '');
        }, 1);
        Event::on(StylerConfig::class, static function ($config): void {
            $config->set('update', false);
        }, -100);
        if (NewsletterPage::available()) {
            // Use the site's builder registry, default fieldsets, custom elements and native source mappings.
            Event::on('builder.type', static fn(array $type): array => self::newsletterFields($type), -100);
            if (Url::route() !== $route) { self::deny(); }
            return;
        }
        Event::on('builder.type', static fn(array $type): array => self::fields($type), -100);
        Event::on(BuilderConfig::class, static function ($config): void {
            $elements = array_intersect_key($config->get('elements'), array_flip(NewsletterLayout::TYPES));
            if (array_diff(NewsletterLayout::CORE, array_keys($elements))) { self::deny(); }
            foreach (NewsletterElements::ITEMS as $parent=>$item) {
                if (!isset($elements[$parent], $elements[$item])) { unset($elements[$parent], $elements[$item]); }
            }
            $config->set('elements', $elements);
        }, -100);
        if (Url::route() !== $route) { self::deny(); }
    }

    /** Keep existing newsletter shortcuts alongside the native Content, Settings and Advanced tabs. */
    private static function newsletterFields(array $type): array
    {
        $name = $type['name'] ?? '';
        if (!in_array($name, ['section','grid','list'], true)
            || !is_array($type['fieldset']['default']['fields'][0]['fields'] ?? null)) { return $type; }
        $panel = &$type['fieldset']['default']['fields'][0]['fields'];
        if ($name === 'section') {
            $type['fields']['yt_news_article'] = ['type'=>'yt-news-article', 'label'=>__('Insert an article', 'yt-news')];
            $panel[] = 'yt_news_article';
        } else {
            $type['fields']['yt_news_posts'] = ['type'=>'yt-news-posts', 'label'=>__('Newsletter posts', 'yt-news')];
            $type['fields']['content']['show'] = '!yt_news_posts';
            array_unshift($panel, 'yt_news_posts');
        }
        return $type;
    }

    /** Restrict the installed controls only while serializing this private customizer. */
    private static function fields(array $type): array
    {
        $names = match ($type['name'] ?? '') {
            'section', 'column' => [],
            'row' => ['layout'],
            'headline' => ['content','title_element','link','text_align'],
            'text' => ['content','text_align'],
            'image' => ['image','image_alt','image_width','link','text_align'],
            'button' => ['content','text_align'],
            'button_item' => ['content','link','button_style'],
            'divider' => ['divider_style','divider_align'],
            default => NewsletterElements::controls($type['name'] ?? ''),
        };
        if ($names === null) { return $type; }
        $name = $type['name'];
        $items = NewsletterElements::ITEMS[$name] ?? null;
        if (in_array($name, ['grid','gallery'], true)) { $type['defaults']['grid_medium'] = '2'; }
        $fields = [];
        foreach ($names as $key) {
            $field = $type['fields'][$key] ?? null;
            if (!is_array($field)) { self::deny(); }
            unset($field['source'], $field['media']);
            if ($key === 'layout') {
                $field['options'] = array_intersect_key($field['options'] ?? [],
                    array_flip(['', '1-2,1-2', '1-3,2-3', '2-3,1-3']));
                if (count($field['options']) !== 4) { self::deny(); }
            }
            $values = match ($key) {
                'title_element' => ['h1','h2','h3','h4','h5','h6'],
                'text_align','divider_align' => ['','left','center','right'],
                'divider_style' => ['','small'],
                'button_style' => ['default','primary','secondary'],
                default => null,
            };
            if ($values !== null) {
                $field['options'] = array_intersect($field['options'] ?? [], $values);
                if (count($field['options']) !== count($values)) { self::deny(); }
            }
            if ($key === 'content' && $items !== null) {
                if (($field['item'] ?? '') !== $items) { self::deny(); }
                if ($name === 'accordion') {
                    $field['description'] = __('In email all answers are shown expanded.', 'yt-news');
                } elseif ($name === 'grid' || $name === 'gallery') {
                    $field['description'] = __('Email shows up to two items per row. Inside a split column, items are stacked.', 'yt-news');
                }
            }
            if ($key === 'link') {
                // A media/file link picker can turn absolute URLs into site-relative links.
                $field = ['label'=>__('Link (HTTPS)', 'yt-news'), 'attrs'=>['placeholder'=>'https://example.org/']];
            } elseif ($key === 'image') {
                unset($field['enable']);
                $field['attrs']['readonly'] = true;
                $field['mediapicker'] = ['type'=>['image/jpeg','image/png','image/gif'], 'photos'=>false, 'multiple'=>false];
                $field['description'] = __('Choose a public JPEG, PNG or static GIF from this site’s Media Library. Use the full-size file.', 'yt-news');
            } elseif ($key === 'image_alt') {
                $field['description'] = __('Describe the image for readers who cannot see it. Leave blank to use the WordPress Media Library alt text.', 'yt-news');
            } elseif ($key === 'image_width') {
                $field['label'] = __('Display width in pixels (optional)', 'yt-news');
                $field['attrs'] = ['placeholder'=>'auto', 'min'=>16, 'max'=>8192];
            } elseif ($key === 'content' && $type['name'] === 'button') {
                if (($field['item'] ?? '') !== 'button_item') { self::deny(); }
                $field['label'] = __('Buttons (one or two)', 'yt-news');
            } elseif ($key === 'text_align') {
                unset($field['description']);
            }
            $fields[$key] = $field;
        }
        // The control inserts ordinary sibling elements and never stores picker state in props.
        if ($type['name'] === 'section') {
            $fields['yt_news_article'] = ['type'=>'yt-news-article', 'label'=>__('Insert an article', 'yt-news')];
            $names[] = 'yt_news_article';
        }
        if ($name === 'grid' || $name === 'list') {
            $fields['yt_news_posts'] = ['type'=>'yt-news-posts', 'label'=>__('Dynamic Content', 'yt-news')];
            $fields['content']['show'] = '!yt_news_posts';
            array_unshift($names, 'yt_news_posts');
        }
        unset($type['panels']);
        $type['fields'] = $fields;
        $type['fieldset'] = ['default'=>['fields'=>$names]];
        return $type;
    }

    private static function decode($encoded): ?object
    {
        if (!is_string($encoded) || strlen($encoded) > 1048576) { return null; }
        $raw = base64_decode($encoded, true);
        $data = is_string($raw) ? json_decode($raw, false, 32) : null;
        return is_object($data) ? $data : null;
    }

    private static function collision(array $record): array
    {
        return ['contentHash'=>hash('sha256', $record['id'] . '.' . $record['revision'] . '.' . $record['editor']),
            'modifiedBy'=>__('Newsletter editor', 'yt-news')];
    }

    /** Use only the selected, validated original file in this canvas. No thumbnail cache or external resolver. */
    private static function canvas(object $builder, string $source, int $id, array $images): string
    {
        $files = array_column($images, null, 'src');
        $image = static function ($element) use ($files) {
            $file = $files[(string)$element->attr('src')] ?? null;
            if (!$file) { self::deny(); }
            $w = (int)$element->attr('width');
            $h = (int)$element->attr('height');
            $width = $w ?: ($h ? (int)round($file['width'] * $h / $file['height']) : $file['width']);
            $height = $h ?: (int)round($file['height'] * $width / $file['width']);
            return \YOOtheme\Html\Html::img([
                'src'=>$file['url'], 'alt'=>(string)$element->attr('alt'), 'width'=>$width,
                'height'=>$height, 'class'=>'el-image', 'referrerpolicy'=>'no-referrer',
                'style'=>'max-width:100%;height:auto',
            ]);
        };
        $filters = $GLOBALS['wp_filter']['builder_content'] ?? null;
        unset($GLOBALS['wp_filter']['builder_content']);
        $native = NewsletterPage::available();
        if (!$native) { Event::on('html.image', $image, PHP_INT_MAX); }
        try {
            $render = static fn()=>$builder->render($source, ['prefix'=>'page', 'post'=>get_post($id)]);
            $html = $native ? NewsletterPage::visible($render) : $render();
        } finally {
            if (!$native) { Event::off('html.image', $image); }
            if ($filters !== null) { $GLOBALS['wp_filter']['builder_content'] = $filters; }
        }

        // Preserve the URL in the editable model. Clicking on a button or text in the
        // working canvas must not navigate away or contact the destination.
        $tags = new \WP_HTML_Tag_Processor($html);
        while ($tags->next_tag('A')) {
            $tags->remove_attribute('href');
            $tags->remove_attribute('target');
            $tags->set_attribute('aria-disabled', 'true');
        }
        return $tags->get_updated_html();
    }

    /** Private POST response for the native editor iframe. Never creates a public WP query. */
    private static function preview(string $ticket, ?object $page): never
    {
        $record = self::record($ticket, true);
        $editing = $page !== null && (array)$page !== [];
        if ($editing && ($page->id ?? 0) !== $record['id']) { self::deny(); }
        $native = NewsletterPage::available();
        $saved = NewsletterPage::body($record['layout']);
        $layout = $editing ? ($page->content ?? null) : $saved;
        if ($native) {
            $inspection = ['images'=>[]];
            $issue = NewsletterPage::node($layout, true) ? '' : __('Check the newsletter body and reopen the saved version if needed.', 'yt-news');
        } elseif ($editing) {
            $inspection = NewsletterMedia::editorInspection($layout, $record['theme']);
            $issue = $inspection['issue'];
        } else {
            $issue = NewsletterLayout::issue($layout, $record['theme']);
            if ($issue === '') {
                $inspection = NewsletterMedia::inspect($layout);
                $issue = $inspection['issue'];
            }
        }
        // Never pass rejected input to the native renderer or expose it in the page metadata.
        if ($issue !== '') {
            $layout = $saved;
            $inspection = $native ? ['images'=>[], 'issue'=>''] : NewsletterMedia::inspect($layout);
            if ($inspection['issue'] !== '') {
                wp_die(esc_html($inspection['issue']), '', ['response'=>422]);
            }
        }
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
        try {
            if ($native && !NewsletterPage::selections($layout)) { throw new \UnexpectedValueException(); }
            $body = self::canvas($builder, $source, $record['id'], $inspection['images']);
        } catch (\Throwable) {
            // Preserve the model in the sidebar so an unfinished element can still be removed.
            $body = '<div class="uk-alert-warning uk-padding-small">' . esc_html__('Check the elements and their content sources. The builder could not display this design.', 'yt-news') . '</div>';
        }
        self::privacy_headers();
        status_header(200);
        header('Content-Type: text/html; charset=UTF-8');
        $assets = get_template_directory_uri();
        $nonce = bin2hex(random_bytes(16));
        if ($native) {
            header("Content-Security-Policy: default-src 'self'; script-src 'nonce-$nonce'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; font-src 'self' data:; frame-src 'none'; form-action 'none'; object-src 'none'; base-uri 'none'");
            $script = preg_replace('/<script\\b/i', '<script nonce="' . $nonce . '"', (string)$script, 1);
        }
        echo '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">';
        echo '<title>' . esc_html__('Private newsletter draft','yt-news') . '</title>';
        foreach (['/css/theme.css','/assets/site/css/customizer.css'] as $css) {
            echo '<link rel="stylesheet" href="' . esc_url($assets . $css) . '">';
        }
        if ($native) {
            echo '<style>#tm-main img{max-width:100%;height:auto}#tm-main form{pointer-events:none}</style>';
            foreach (['uikit.min.js','uikit-icons.min.js'] as $file) {
                echo '<script nonce="' . $nonce . '" src="' . esc_url($assets . '/vendor/assets/uikit/dist/js/' . $file) . '"></script>';
            }
        }
        echo '</head><body>';
        echo '<div class="uk-padding-small uk-text-center uk-text-small">'
            . '<a target="_blank" rel="noopener noreferrer" href="' . esc_url(NewsletterPreview::url($record['id'])) . '">'
            . esc_html__('Preview saved email in a new tab', 'yt-news') . '</a><br>'
            . esc_html__('Edit a section to insert an article. Use Library → My Layouts → Save Layout for a new newsletter template. Choose Insert to keep your sections when loading a design.', 'yt-news')
            . '</div>';
        if ($native && !$editing && !empty($record['layout']->yt_news_body)) {
            $reason = NewsletterPage::data($record['layout'])->issue;
            if ($reason !== '') {
                echo '<div class="uk-alert-warning uk-padding-small" role="alert">' . esc_html__('Design saved. Email preview needs attention.', 'yt-news') . ' ' . esc_html($reason) . '</div>';
            }
        }
        if ($issue !== '') {
            echo '<div class="uk-alert-warning uk-padding-small" role="alert">' . esc_html($issue) . '<br>'
                . esc_html__('Showing the last saved draft until you finish or undo this change.', 'yt-news') . '</div>';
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
        if (NewsletterPage::available() && is_string($endpoint)) {
            NewsletterPageLibrary::route($method, $endpoint, $record['theme']);
        }
        if ($method === 'GET' && $endpoint === 'builder/library') {
            wp_send_json(NewsletterEditorLibrary::layouts($record['theme']));
        }
        if ($method === 'GET' && $endpoint === 'yt-news/posts') {
            NewsletterCollections::editor($record['theme']);
        }
        if ($method === 'GET' && $endpoint === 'yt-news/articles') {
            NewsletterEditorLibrary::articles($record['theme']);
        }
        if ($method === 'GET' && in_array($endpoint, ['builder/pages','theme/styles'], true)) {
            wp_send_json([]);
        }
        if ($method === 'GET' && $endpoint === 'builder/schema') { wp_send_json((object)[]); }
        if ($method !== 'POST' || !in_array($endpoint, ['page','yt-news/template'], true)
            || !preg_match('~^application/json(?:\s*;|$)~i', $_SERVER['CONTENT_TYPE'] ?? '')) { self::deny(); }
        if ($endpoint === 'yt-news/template') {
            NewsletterEditorLibrary::create($record['theme']);
        }
        $raw = file_get_contents('php://input', false, null, 0, 1153435);
        $request = is_string($raw) && strlen($raw) <= 1153434 ? json_decode($raw, false, 8) : null;
        $page = self::decode($request->page ?? null);
        if (!$page || ($page->id ?? null) !== $record['id'] || ($request->overwrite ?? false) !== false) { self::deny(); }
        $expected = self::collision($record);
        if (($page->collision->contentHash ?? null) !== $expected['contentHash']) { self::deny(409); }
        $layout = NewsletterPage::prepare($page->content ?? null, $record['theme'], true);
        $issue = is_wp_error($layout) ? $layout->get_error_message() : '';
        // Only the layout/media validators produce this envelope. They describe the
        // offending element without echoing draft content, file paths or submitted URLs.
        if ($issue !== '') { wp_send_json(['code'=>'yt_news_draft_invalid', 'message'=>$issue], 422); }
        $saved = NewsletterDrafts::save($record['id'], $record['revision'], $layout, $record['theme'], hash('sha256', $ticket));
        if (is_wp_error($saved)) { wp_send_json($saved->get_error_message(), 409); }
        $reply = ['id'=>$saved['id'], 'collision'=>self::collision($saved)];
        $reason = NewsletterPage::data($layout)->issue ?? '';
        if ($reason !== '') { $reply['emailIssue'] = $reason; }
        wp_send_json($reply);
    }
}
