<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/** Templates resolve to a new regular draft. The queue never loads a template or runs an article query. */
final class TemplateAdmin
{
    public static function register(): void
    {
        add_action('admin_post_yt_news_template', [self::class, 'submit']);
        add_action('wp_ajax_yt_news_post_lookup', [self::class, 'search']);
        add_action('admin_enqueue_scripts', static function (): void {
            if (($_GET['page'] ?? '') !== NewsletterAdmin::SLUG || !isset($_GET['templates'])) { return; }
            $assets = plugins_url('assets/', dirname(__DIR__) . '/yt-news.php');
            wp_enqueue_style('yt-news-templates', $assets . 'templates.css', [], Foundation::build());
            wp_enqueue_script('yt-news-templates', $assets . 'templates.js', [], Foundation::build(), true);
        });
    }

    private static function input(array $data, string $key): string
    {
        return is_string($data[$key] ?? null) ? wp_unslash($data[$key]) : '';
    }

    public static function search(): never
    {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !NewsletterEditor::allowed()
            || !wp_verify_nonce(self::input($_POST, '_wpnonce'), 'yt_news_post_lookup')) {
            wp_send_json_error(null, 403);
        }
        $items = [];
        foreach (NewsletterArticles::search(self::input($_POST, 'term')) as $id=>$title) {
            $items[] = compact('id', 'title');
        }
        wp_send_json_success($items);
    }

    private static function number(string $raw, int $min = 0, int $max = PHP_INT_MAX): int
    {
        $n = (int)$raw;
        return (string)$n === $raw && $n >= $min && $n <= $max ? $n : -1;
    }

    private static function rules(int $sections): array|\WP_Error
    {
        $error = new \WP_Error('rule', __('Check the article selection, text and position of each group.', 'yt-news'));
        $input = $_POST['rules'] ?? [];
        if (!is_array($input) || !array_is_list($input) || count($input) > NewsletterTemplates::MAX_RULES) { return $error; }
        $rules = [];
        foreach ($input as $row) {
            if (!is_array($row)) { return $error; }
            $mode = self::input($row, 'mode');
            $position = self::number(self::input($row, 'position'), 0, $sections);
            $columns = self::number(self::input($row, 'columns'), 1, 2);
            $heading = trim(self::input($row, 'heading'));
            $label = trim(self::input($row, 'label')) ?: __('Read more', 'yt-news');
            if (!in_array($mode, ['manual','latest'], true) || $position < 0 || $columns < 0
                || strlen($heading) > 160 || strlen($label) > 128 || !NewsletterContent::plain($label)
                || ($heading !== '' && !NewsletterContent::plain($heading))) { return $error; }
            $ids = [];
            $category = $tag = 0;
            $count = 3;
            if ($mode === 'manual') {
                $list = trim(self::input($row, 'ids'));
                if (strlen($list) > 220) { return $error; }
                foreach (explode(',', $list) as $raw) {
                    $id = self::number(trim($raw), 1);
                    if ($id < 1 || in_array($id, $ids, true) || count($ids) === 10) {
                        return new \WP_Error('picks', __('Choose one to ten different public articles or check your post filters.', 'yt-news'));
                    }
                    $ids[] = $id;
                }
            } else {
                $category = self::number(self::input($row,'category'));
                $tag = self::number(self::input($row,'tag'));
                $count = self::number(self::input($row,'count'), 1, 10);
                if (min($category,$tag,$count) < 0 || ($category && !term_exists($category,'category'))
                    || ($tag && !term_exists($tag,'post_tag'))) { return $error; }
            }
            $rule = compact('mode','position','columns','heading','label','ids','count','category','tag');
            foreach (['date','excerpt','button','image'] as $name) {
                $rule[$name] = self::input($row,$name) === '1';
            }
            $rules[] = $rule;
        }
        return $rules;
    }

    /** Preview and creation both materialize the selection. Refuse creation if the review no longer matches. */
    public static function compose(array $template, array $rules): array|\WP_Error
    {
        if (!NewsletterEditor::allowed() || $template['theme'] !== NewsletterEditor::version()
            || count($rules) > NewsletterTemplates::MAX_RULES) {
            return new \WP_Error('version', __('Reopen this draft with the builder version that saved it.', 'yt-news'));
        }
        $native = isset($template['layout']->yt_news_body);
        if ($native && !NewsletterPage::available()) { return new \WP_Error('access', __('Permission denied.', 'yt-news')); }
        $layout = NewsletterArticles::refreshCollections(NewsletterPage::body($template['layout']));
        if (is_wp_error($layout)) { return $layout; }
        $base = $layout->children;
        $groups = $at = $seen = [];
        foreach ($rules as $i=>$rule) {
            $position = $rule['position'] ?? -1;
            if (!is_int($position) || $position < 0 || $position > count($base)) {
                return new \WP_Error('position', __('Choose a position within the saved layout.', 'yt-news'));
            }
            $posts = NewsletterArticles::resolve($rule);
            if (is_wp_error($posts)) { return $posts; }
            foreach ($posts as $post) {
                if (isset($seen[$post['id']])) {
                    return new \WP_Error('duplicate', sprintf(__('“%s” appears in more than one group. Change a selection to avoid repeating the article.', 'yt-news'), $post['title']));
                }
                $seen[$post['id']] = true;
            }
            $section = NewsletterArticles::section($posts, $rule);
            $at[$position][] = [$section, $i, $posts];
        }
        $layout->children = [];
        for ($pos=0; $pos<=count($base); ++$pos) {
            foreach ($at[$pos] ?? [] as [$section,$index,$posts]) {
                $layout->children[] = $section;
                $groups[$index] = $posts;
            }
            if (isset($base[$pos])) { $layout->children[] = $base[$pos]; }
        }
        if ($native) {
            $layout = NewsletterPage::prepare($layout, $template['theme']);
            if (is_wp_error($layout)) { return $layout; }
        }
        $issue = NewsletterLayout::issue($layout,$template['theme']);
        if ($issue !== '') { return new \WP_Error('layout', $issue); }
        $media = NewsletterMedia::inspect($layout);
        if ($media['issue'] !== '') { return new \WP_Error('media', $media['issue']); }
        $stamp = hash_hmac('sha256', serialize([$template['id'],$template['revision'],$layout,
            array_map(static fn($items)=>array_column($items, 'id'), $groups),$media['images']]), wp_salt('nonce'));
        return compact('layout','groups','stamp');
    }

    public static function url(string $view, array $params = []): string
    {
        return add_query_arg(['templates'=>$view]+$params, NewsletterAdmin::url());
    }

    /** Scope authorization to this screen, source revision and submission. */
    public static function nonce(string $view, array $record, string $request): string
    {
        return 'yt_news_template_' . $view . '_' . $record['id'] . '_' . $record['revision'] . '_' . $request;
    }

    private static function verify(string $view, array $source): void
    {
        $request = self::input($_POST,'request');
        if (!wp_is_uuid($request,4) || !wp_verify_nonce(self::input($_POST,'_wpnonce'),self::nonce($view,$source,$request))) {
            NewsletterEditor::deny();
        }
    }

    private static function source(string $view, array $data): ?array
    {
        if ($view === 'save') {
            $id = self::number(self::input($data,'draft'),1);
            return $id > 0 ? NewsletterDrafts::find($id) : null;
        }
        return NewsletterTemplates::find(self::input($data,'template'));
    }

    public static function screen(): void
    {
        $view = self::input($_GET,'templates');
        echo '<div class="ytn-templates">';
        if ($view === 'library') {
            TemplateView::library();
        } elseif (in_array($view,['save','edit','use','delete'],true) && ($source=self::source($view,$_GET))) {
            $rules = $source['rules'] ?? [];
            $title = $source['name'] ?? $source['title'] ?? '';
            $result = null;
            if ($view === 'use') {
                if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
                    self::verify($view,$source);
                    $input = self::rules(count($source['layout']->children));
                    $title = self::input($_POST,'title');
                    if (is_wp_error($input)) { $result = $input; }
                    else { $rules = $input; }
                }
                $result ??= self::compose($source,$rules);
            }
            TemplateView::form($view,$source,$title,$rules,$result);
        } else {
            echo '<p>' . esc_html__('This template or draft is unavailable. Reopen the newsletter list.', 'yt-news') . '</p>';
        }
        echo '</div>';
    }

    private static function problem(string $message): never
    {
        wp_die(esc_html($message),'',['response'=>409,'back_link'=>true]);
        exit;
    }

    /** Claim a single submission. No message is sent or scheduled from this screen. */
    private static function claim(): void
    {
        $key = 'ytn_template_' . hash('sha256', self::input($_POST,'request'));
        if (get_transient($key) || !set_transient($key,1,DAY_IN_SECONDS)) {
            self::problem(__('Check your saved work before submitting this form again.', 'yt-news'));
        }
    }

    public static function submit(): never
    {
        global $wpdb;
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !NewsletterEditor::allowed()
            || !RestoreGuard::open($wpdb)) { NewsletterEditor::deny(); }
        $view = self::input($_POST,'view');
        $task = self::input($_POST,'task');
        $allowed = ['save'=>['save'], 'edit'=>['save','copy','design'], 'use'=>['create'], 'delete'=>['delete']];
        if (!in_array($task,$allowed[$view] ?? [],true) || !($source=self::source($view,$_POST))) { NewsletterEditor::deny(); }
        self::verify($view,$source);
        $id = (string)$source['id'];
        $to = self::url('library');
        if ($task === 'delete') {
            if (self::input($_POST,'confirm') !== '1' || !NewsletterTemplates::remove($id,$source['revision'])) {
                self::problem(__('The template could not be removed. Check the confirmation and reopen your templates.', 'yt-news'));
            }
        } else {
            if ($source['theme'] !== NewsletterEditor::version()) { NewsletterEditor::deny(); }
            $layout = $source['layout'];
            if ($task === 'save' && $view === 'edit' && ($choice = self::input($_POST,'replacement')) !== '') {
                $parts = explode('.', $choice);
                $replacement = count($parts) === 2 ? NewsletterDrafts::find(self::number($parts[0],1)) : null;
                if (!$replacement || (string)$replacement['revision'] !== $parts[1] || $replacement['theme'] !== $source['theme']) {
                    self::problem(__('The replacement draft has changed. Check its latest revision before saving.', 'yt-news'));
                }
                $layout = $replacement['layout'];
            }
            if ($task === 'design') {
                $rules = [];
            } else {
                $rules = self::rules(count($layout->children));
                if (is_wp_error($rules)) { self::problem($rules->get_error_message()); }
            }
            $source['layout'] = $layout;
            $out = self::compose($source,$rules);
            if (is_wp_error($out)) { self::problem($out->get_error_message()); }
            if ($task === 'create' || $task === 'design') {
                if ($task === 'create' && !hash_equals($out['stamp'], self::input($_POST,'stamp'))) {
                    self::problem(__('The article selection has changed. Go back and choose Review articles before creating the draft.', 'yt-news'));
                }
                $title = $task === 'design' ? $source['name'] : self::input($_POST,'title');
                self::claim();
                $draft = NewsletterDrafts::create($title, $out['layout'], $source['theme']);
                if (is_wp_error($draft)) { self::problem($draft->get_error_message()); }
                if ($task === 'create' && Access::can(Access::SETUP) && (get_option(Foundation::WIZARD,[])['step'] ?? '') === 'draft') {
                    update_option(Foundation::WIZARD,['step'=>'done','revision'=>wp_generate_uuid4()],false);
                }
                try { $to = NewsletterEditor::url($draft) ?: NewsletterAdmin::url(); }
                catch (\Throwable $e) { $to = NewsletterAdmin::url(); }
            } else {
                $update = $task === 'save' && $view === 'edit';
                self::claim();
                $saved = NewsletterTemplates::save(self::input($_POST,'name'),$layout,$source['theme'],$rules,
                    $update ? $id : '', $update ? $source['revision'] : '');
                if (is_wp_error($saved)) { self::problem($saved->get_error_message()); }
                $to = self::url('library',['saved'=>$saved['id']]);
            }
        }
        wp_safe_redirect($to,303);
        exit;
    }
}
