<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/** Newsletter templates live separately. The native picker can additionally show read-only website designs. */
final class NewsletterEditorLibrary
{
    /** Register the local section field before the customizer mounts. No post data is embedded. */
    public static function assets(string $route): void
    {
        $config = [
            'url'=>add_query_arg('yootheme', 'yt-news/articles', $route),
            'postsUrl'=>add_query_arg('yootheme', 'yt-news/posts', $route),
            'posts'=>[
                'manual'=>__('Manual items', 'yt-news'),
                'source'=>__('WordPress posts', 'yt-news'),
                'category'=>__('Category', 'yt-news'),
                'tag'=>__('Tag', 'yt-news'),
                'all'=>__('All', 'yt-news'),
                'order'=>__('Order', 'yt-news'),
                'newest'=>__('Newest first', 'yt-news'),
                'oldest'=>__('Oldest first', 'yt-news'),
                'title'=>__('Title (A–Z)', 'yt-news'),
                'start'=>__('Start', 'yt-news'),
                'count'=>__('Quantity', 'yt-news'),
                'link'=>__('Link to article', 'yt-news'),
                'include'=>__('Show with the post title', 'yt-news'),
                'apply'=>__('Apply posts', 'yt-news'),
                'replace'=>__('Replace manual items with posts', 'yt-news'),
                'disconnect'=>__('Keep current items as manual items', 'yt-news'),
                'hint'=>__('New issues use the latest matching posts. To update a saved draft, choose Refresh articles in Preview email.', 'yt-news'),
                'applied'=>__('Posts applied. Save the draft to keep these changes.', 'yt-news'),
                'missing'=>__('Some posts have no suitable featured image.', 'yt-news'),
                'invalid'=>__('Choose a starting position from 1 to 101 and a quantity from 1 to 10.', 'yt-news'),
                'failed'=>__('Could not load posts. Check your selection and try again.', 'yt-news'),
                'pending'=>__('Choose Apply posts to update this element.', 'yt-news'),
            ],
            'templateUrl'=>add_query_arg('yootheme', 'yt-news/template', $route),
            'nonce'=>wp_create_nonce(),
            'template'=>[
                'title'=>__('Save as newsletter template', 'yt-news'),
                'name'=>__('Template name', 'yt-news'),
                'hint'=>__('Save the entire layout as a new design, including your current edits. Grid and List post selections update when you reuse the template. Other items stay fixed.', 'yt-news'),
                'save'=>__('Save template', 'yt-news'),
                'saving'=>__('Saving…', 'yt-news'),
                'cancel'=>__('Cancel', 'yt-news'),
                'saved'=>__('Template saved in My Layouts. Save the draft separately to keep your edits in this issue.', 'yt-news'),
                'reload'=>__('Template saved. Reopen the editor to see it in My Layouts.', 'yt-news'),
                'failed'=>__('Could not confirm the save. Check My templates in YT News before trying again.', 'yt-news'),
                'conflict'=>__('Draft not saved. Copy your edits before reopening the latest revision from YT News.', 'yt-news'),
                'attention'=>__('Design saved. Email preview needs attention.', 'yt-news'),
                'unsaved'=>__('Draft not saved.', 'yt-news'),
                'unconfirmed'=>__('Could not confirm the save. Check your connection and keep this editor open.', 'yt-news'),
                'invalid'=>__('Draft not saved. Check the layout and images in the preview, then save again.', 'yt-news'),
            ],
            'labels'=>[
                'search'=>__('Search', 'yt-news'),
                'query'=>__('Article title', 'yt-news'),
                'results'=>__('Matching articles', 'yt-news'),
                'choose'=>__('Choose an article', 'yt-news'),
                'insert'=>__('Insert below this section', 'yt-news'),
                'oneline'=>__('Search published posts by title, or leave the search blank for recent articles.', 'yt-news'),
                'image'=>__('Featured image', 'yt-news'),
                'date'=>__('Publication date', 'yt-news'),
                'excerpt'=>__('Excerpt', 'yt-news'),
                'button'=>__('Read more button', 'yt-news'),
                'loading'=>__('Loading articles…', 'yt-news'),
                'empty'=>__('No public articles found. Try a different title.', 'yt-news'),
                'failed'=>__('Could not load the article. Search again or reopen the draft.', 'yt-news'),
                'inserted'=>__('Article inserted. Review it and save the draft.', 'yt-news'),
                'missingImage'=>__('No suitable featured image was available.', 'yt-news'),
            ],
        ];
        $src = plugins_url('assets/editor-articles.js', dirname(__DIR__) . '/yt-news.php');
        echo '<script id="yt-news-articles-config" type="application/json">'
            . wp_json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)
            . '</script>';
        echo '<script src="' . esc_url(add_query_arg('ver', Foundation::build(), $src)) . '"></script>';
        $posts = plugins_url('assets/editor-posts.js', dirname(__DIR__) . '/yt-news.php');
        echo '<script src="' . esc_url(add_query_arg('ver', Foundation::build(), $posts)) . '"></script>';
        $template = plugins_url('assets/editor-template.js', dirname(__DIR__) . '/yt-news.php');
        echo '<script src="' . esc_url(add_query_arg('ver', Foundation::build(), $template)) . '"></script>';
    }

    /** This endpoint creates a new, independent base design. It cannot address an existing record. */
    public static function create(string $theme): never
    {
        $limit = NewsletterLayout::MAX_BYTES + 8192;
        $raw = file_get_contents('php://input', false, null, 0, $limit + 1);
        if (!is_string($raw) || strlen($raw) > $limit) { wp_send_json(null, 413); }
        $request = json_decode($raw, false, 32);
        if (!$request instanceof \stdClass || count((array)$request) !== 2
            || !is_string($request->name ?? null) || !($request->layout ?? null) instanceof \stdClass) {
            wp_send_json(null, 400);
        }
        $layout = NewsletterPage::prepare($request->layout, $theme);
        if (is_wp_error($layout)) { wp_send_json(['message'=>$layout->get_error_message()], 422); }
        $saved = NewsletterTemplates::save($request->name, $layout, $theme, [], requireNewName: true);
        if (is_wp_error($saved)) {
            $status = match ($saved->get_error_code()) {
                'template_denied'=>403,
                'template_write','template_exists','template_limit'=>409,
                default=>422,
            };
            wp_send_json(['message'=>$saved->get_error_message()], $status);
        }
        $element = clone NewsletterPage::body($saved['layout']);
        $element->name = $saved['name'];
        wp_send_json(['key'=>'yt-news-template-' . $saved['id'], 'element'=>$element], 201);
    }

    /**
     * My Layouts reads the entire collection at startup. Bound the work on a site with many
     * recurring issues. Every template remains available for individual review in YT News.
     */
    public static function layouts(string $theme): object
    {
        $entries = [];
        $remaining = 2 * 1024 * 1024;
        $stories = 64;
        foreach (NewsletterTemplates::all() as $template) {
            if ($template['theme'] !== $theme) { continue; }
            // The editor can load the original design directly. Do not query all native sources at library startup.
            if (isset($template['layout']->yt_news_body)) {
                if (!NewsletterPage::available()) { continue; }
                if (!$template['rules']) {
                    $node = NewsletterPage::body($template['layout']);
                    $node->name = $template['name'];
                    $size = strlen(wp_json_encode($node));
                    if ($size <= $remaining) {
                        $remaining -= $size;
                        $entries['yt-news-template-' . $template['id']] = $node;
                    }
                    continue;
                }
            }
            $cost = 0;
            foreach ($template['rules'] as $rule) {
                $cost += ($rule['mode'] ?? '') === 'manual' && is_array($rule['ids'] ?? null)
                    ? count($rule['ids']) : min(10, max(1, (int)($rule['count'] ?? 10)));
            }
            foreach (NewsletterArticles::sources($template['layout']) as $data) {
                if (isset($data['type'])) { $cost += $data['rule']['count']; }
            }
            if ($cost > $stories) { continue; }
            $stories -= $cost;
            // compose rechecks public access, duplicates, the layout manifest and local media.
            $copy = TemplateAdmin::compose($template, $template['rules']);
            if (is_wp_error($copy)) { continue; }
            $node = clone NewsletterPage::body($copy['layout']);
            // This display name belongs to the library entry and is removed by the layout importer.
            $node->name = $template['name'];
            $size = strlen(wp_json_encode($node));
            if ($size > $remaining) { continue; }
            $remaining -= $size;
            $entries['yt-news-template-' . $template['id']] = $node;
        }
        // Even the empty response must be a keyed object for the native loader.
        return (object)$entries;
    }

    /** Called only after the editor ticket, revision, capabilities and both nonces have passed. */
    public static function articles(string $theme): never
    {
        if (isset($_GET['q'])) {
            $query = is_string($_GET['q']) ? wp_unslash($_GET['q']) : null;
            if (isset($_GET['id']) || $query === null || strlen($query) > 256
                || preg_match('/[\p{Cc}]/u', $query) !== 0) { wp_send_json(null, 400); }
            $items = [];
            foreach (NewsletterArticles::search($query) as $id=>$title) {
                $items[] = compact('id', 'title');
            }
            wp_send_json(compact('items'));
        }

        $id = $_GET['id'] ?? null;
        if (!is_string($id) || (int)$id < 1 || (string)(int)$id !== $id) { wp_send_json(null, 400); }
        $rule = ['mode'=>'manual', 'ids'=>[(int)$id], 'columns'=>1];
        foreach (['image','date','excerpt','button'] as $key) {
            $value = $_GET[$key] ?? null;
            if (!in_array($value, ['0','1'], true)) { wp_send_json(null, 400); }
            $rule[$key] = $value === '1';
        }
        // A post can become unavailable between search and insertion. Never substitute a newer one.
        $posts = NewsletterArticles::resolve($rule);
        if (is_wp_error($posts)) { wp_send_json(null, 404); }
        $section = NewsletterArticles::section($posts, $rule);
        $layout = (object)['type'=>'layout', 'version'=>$theme, 'children'=>[$section]];
        if (NewsletterLayout::issue($layout, $theme) !== '' || NewsletterMedia::issue($layout) !== '') {
            wp_send_json(null, 422);
        }
        $missingImage = $rule['image'] && !$posts[0]['image'];
        wp_send_json(compact('section', 'missingImage'));
    }
}
