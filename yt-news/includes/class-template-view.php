<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/** Newsletter-only screens. Shared website templates are never opened for writing. */
final class TemplateView
{
    private static function anchor(string $url, string $label, string $class='button'): void
    {
        echo '<a class="' . esc_attr($class) . '" href="' . esc_url($url) . '">' . esc_html($label) . '</a>';
    }

    public static function link(): void
    {
        echo '<p>';
        self::anchor(TemplateAdmin::url('library'), __('My templates','yt-news'));
        echo '</p>';
    }

    public static function draftLink(int $id): void
    {
        self::anchor(TemplateAdmin::url('save',['draft'=>$id]), __('Save as template','yt-news'));
    }

    public static function library(): void
    {
        $items = NewsletterTemplates::all();
        echo '<h2>' . esc_html__('My templates','yt-news') . '</h2>';
        if (isset($_GET['saved'])) {
            echo '<div class="notice notice-success inline"><p>' . esc_html__('Template saved. Each newsletter you create from it will have its own editable copy.', 'yt-news') . '</p></div>';
        }
        echo '<p>' . esc_html__('Design a newsletter in YOOtheme, then choose Save as template beside the saved draft. You can include recent posts and handpicked articles.', 'yt-news') . '</p>';
        self::anchor(NewsletterAdmin::url(),__('Back to drafts','yt-news'));
        if (!$items) {
            echo ' ';
            self::anchor(NewsletterAdmin::url().'&new=1',__('New newsletter','yt-news'),'button button-primary');
            return;
        }
        echo '<div class="ytn-template-grid">';
        foreach ($items as $item) {
            $params = ['template'=>$item['id']];
            echo '<article class="ytn-template-card"><h2><bdi>' . esc_html($item['name']) . '</bdi></h2>';
            echo '<p>' . esc_html(sprintf(__('Layout sections: %1$d · Article groups: %2$d','yt-news'),
                count($item['layout']->children), count($item['rules']))) . '</p>';
            if ($item['theme'] === NewsletterEditor::version()) {
                echo '<div class="ytn-actions">';
                self::anchor(TemplateAdmin::url('use',$params),__('Use template','yt-news'),'button button-primary');
                self::anchor(TemplateAdmin::url('edit',$params),__('Edit template','yt-news'));
            } else {
                echo '<p>' . esc_html__('Reopen this draft with the builder version that saved it.', 'yt-news') . '</p><div class="ytn-actions">';
            }
            self::anchor(TemplateAdmin::url('delete',$params),__('Delete','yt-news'),'button-link');
            echo '</div></article>';
        }
        echo '</div>';
    }

    private static function button(string $task,string $label,bool $primary=false): void
    {
        echo '<button type="submit" name="task" value="' . esc_attr($task) . '" class="button'
            . ($primary?' button-primary':'') . '">' . esc_html($label) . '</button>';
    }

    private static function open(string $view,array $source): void
    {
        $request = wp_generate_uuid4();
        $attributes = [
            'ajax'=>admin_url('admin-ajax.php'), 'search-nonce'=>wp_create_nonce('yt_news_post_lookup'),
            'changed'=>__('Your selection changed. Review the articles again before creating the draft.', 'yt-news'),
            'up'=>__('Move up','yt-news'), 'down'=>__('Move down','yt-news'), 'remove'=>__('Remove','yt-news'),
            'empty'=>__('No matching public posts.','yt-news'), 'failed'=>__('Search failed. Try again.','yt-news'),
            'duplicate'=>__('This article is already selected.','yt-news'), 'limit'=>__('Choose up to ten articles per group.','yt-news'),
        ];
        echo '<form method="post" class="ytn-template-form" action="' . esc_url(admin_url('admin-post.php')) . '"';
        foreach ($attributes as $key=>$value) { echo ' data-' . esc_attr($key) . '="' . esc_attr($value) . '"'; }
        echo '>';
        $fields = ['action'=>'yt_news_template','request'=>$request,'view'=>$view,
            ($view==='save'?'draft':'template')=>$source['id'],
            '_wpnonce'=>wp_create_nonce(TemplateAdmin::nonce($view,$source,$request))];
        foreach ($fields as $key=>$value) {
            echo '<input type="hidden" name="' . esc_attr($key) . '" value="' . esc_attr((string)$value) . '">';
        }
    }

    public static function form(string $view,array $source,string $title,array $rules,array|\WP_Error|null $result): void
    {
        self::anchor(TemplateAdmin::url('library'),__('My templates','yt-news'));
        self::open($view,$source);
        $issue = $view === 'use';
        $heading = match ($view) {
            'save'=>__('Save as template', 'yt-news'), 'edit'=>__('Edit template','yt-news'),
            'delete'=>__('Delete template','yt-news'), default=>__('Use template','yt-news'),
        };
        echo '<h2>' . esc_html($heading) . ' · <bdi>' . esc_html($source['name'] ?? $source['title']) . '</bdi></h2>';
        if ($view === 'delete') {
            echo '<p>' . esc_html__('Your existing newsletters are independent and will stay in place.', 'yt-news') . '</p>';
            echo '<p><label><input type="checkbox" name="confirm" value="1" required> ' . esc_html__('Permanently remove this template.', 'yt-news') . '</label></p>';
            self::button('delete',__('Delete template','yt-news'));
            echo '</form>';
            return;
        }
        if ($view === 'edit') {
            echo '<details><summary>' . esc_html__('Change the design in YOOtheme','yt-news') . '</summary><p>'
                . esc_html__('Open the base layout as a new draft. After saving it in YOOtheme, return here, choose the revised draft below and save the template. The article groups stay separate.', 'yt-news') . '</p>';
            self::button('design',__('Open a copy of the layout','yt-news'));
            echo '<p><label>' . esc_html__('Replace the base layout when saving','yt-news') . '<select name="replacement"><option value="">'
                . esc_html__('Keep the current design','yt-news') . '</option>';
            foreach (NewsletterDrafts::recent() as $item) {
                if ($item['theme'] === $source['theme']) {
                    echo '<option value="' . (int)$item['id'] . '.' . (int)$item['revision'] . '">'
                        . esc_html($item['title']) . ' (#' . (int)$item['id'] . ')</option>';
                }
            }
            echo '</select></label></p></details>';
        }
        echo '<p>' . ($issue
            ? esc_html__('Changes here apply to this issue only. Review the articles, then open the draft to edit the newsletter in YOOtheme.', 'yt-news')
            : esc_html__('This saves the entire layout and its text, plus any article groups you add below. Recipients, sender settings and delivery history stay separate.', 'yt-news')) . '</p>';
        echo '<label>' . ($issue ? esc_html__('Draft title','yt-news') : esc_html__('Template name','yt-news')) .
            '<input required maxlength="160" type="text" name="' . ($issue?'title':'name') . '" value="' . esc_attr($title) . '"></label>';
        self::groups($source['layout'],$rules);
        if ($issue) {
            if (is_wp_error($result)) {
                echo '<div role="alert" class="notice notice-error inline"><p>' . esc_html($result->get_error_message()) . '</p></div>';
            } elseif (is_array($result)) {
                self::review($result,$rules);
                echo '<input type="hidden" name="stamp" value="' . esc_attr($result['stamp']) . '">';
            }
            echo '<div class="ytn-actions"><button type="submit" class="button ytn-review-button" name="task" value="review" formaction="'
                . esc_url(TemplateAdmin::url('use',['template'=>$source['id']])) . '">' . esc_html__('Review articles','yt-news') . '</button>';
            if (is_array($result)) { self::button('create',__('Create and open draft','yt-news'),true); }
            echo '</div>';
        } else {
            echo '<div class="ytn-actions">';
            self::button('save',__('Save template','yt-news'),true);
            if ($view === 'edit') { self::button('copy',__('Save as a new template','yt-news')); }
            echo '</div>';
        }
        echo '</form>';
    }

    private static function terms(string $taxonomy,string $label): array
    {
        $terms = get_terms(['taxonomy'=>$taxonomy,'hide_empty'=>false,'orderby'=>'name','fields'=>'id=>name']);
        return [0=>$label] + (is_array($terms) ? $terms : []);
    }

    private static function groups(object $layout,array $rules): void
    {
        $positions = [];
        foreach ($layout->children as $i=>$section) {
            $positions[$i] = sprintf(__('Before section %d','yt-news'), $i+1) . (empty($section->name)?'':' · '.$section->name);
        }
        $positions[] = __('After the last section','yt-news');
        $options = [
            'position'=>$positions, 'category'=>self::terms('category',__('All categories','yt-news')),
            'tag'=>self::terms('post_tag',__('All tags','yt-news')),
            'mode'=>['latest'=>__('Recent posts','yt-news'),'manual'=>__('Handpicked articles','yt-news')],
            'columns'=>[1=>__('One column','yt-news'),2=>__('Two columns','yt-news')],
            'count'=>array_combine(range(1,10),range(1,10)),
        ];
        $choices = NewsletterArticles::search('');
        foreach ($rules as $rule) {
            if ($rule['mode'] !== 'manual') { continue; }
            $picked = NewsletterArticles::resolve($rule);
            if (is_array($picked)) { foreach ($picked as $post) { $choices[$post['id']] = $post['title']; } }
        }
        echo '<h3>' . esc_html__('Article groups','yt-news') . '</h3><p>'
            . esc_html__('Add up to six groups between your layout sections. The article title always links to the original post.', 'yt-news') . '</p>';
        echo '<div id="ytn-groups">';
        foreach ($rules as $index=>$rule) { self::group($index,$rule,$options,$choices); }
        echo '</div><button type="button" class="button ytn-add-group">' . esc_html__('Add article group','yt-news') . '</button>';
        $default = ['mode'=>'latest','ids'=>[],'category'=>0,'tag'=>0,'count'=>3,'columns'=>1,'heading'=>'',
            'position'=>count($layout->children),'image'=>true,'date'=>false,'excerpt'=>true,'button'=>true,'label'=>__('Read more','yt-news')];
        echo '<template id="ytn-group-prototype">';
        self::group(-1,$default,$options,$choices);
        echo '</template>';
    }

    private static function group(int $index,array $rule,array $options,array $choices): void
    {
        $field = static function(string $key) use ($index): string {
            return ' data-field="' . esc_attr($key) . '"' .
                ($index<0 ? '' : ' name="rules[' . $index . '][' . esc_attr($key) . ']"');
        };
        $select = static function(string $name,string $label) use ($field,$rule,$options): void {
            echo '<label>' . esc_html($label) . '<select' . $field($name) . '>';
            if (!isset($options[$name][$rule[$name]])) {
                echo '<option selected value="">' . esc_html__('Choose a replacement','yt-news') . '</option>';
            }
            foreach ($options[$name] as $value=>$text) {
                echo '<option value="' . esc_attr((string)$value) . '"' . selected($rule[$name],$value,false) . '>' . esc_html((string)$text) . '</option>';
            }
            echo '</select></label>';
        };
        echo '<fieldset class="ytn-article-group"><legend>' . esc_html__('Article group','yt-news')
            . ' <span class="ytn-group-number">' . ($index+1) . '</span></legend><div class="ytn-template-fields">';
        echo '<label>' . esc_html__('Heading (optional)','yt-news') . '<input type="text" maxlength="160"' . $field('heading')
            . ' value="' . esc_attr($rule['heading']) . '"></label>';
        $select('position',__('Position','yt-news'));
        $select('mode',__('Choose articles','yt-news'));
        $select('columns',__('Layout','yt-news'));
        echo '</div><div class="ytn-latest ytn-template-fields">';
        $select('category',__('Category','yt-news'));
        $select('tag',__('Tag','yt-news'));
        $select('count',__('Number of posts','yt-news'));
        echo '</div><div class="ytn-manual"><div class="ytn-posts"><label>' . esc_html__('Search by title','yt-news')
            . '<input type="search" class="ytn-search" maxlength="128" autocomplete="off"></label><label>'
            . esc_html__('Public posts','yt-news') . '<select class="ytn-post-picker">';
        foreach ($choices as $id=>$text) {
            echo '<option value="' . (int)$id . '">' . esc_html($text) . ' (#' . (int)$id . ')</option>';
        }
        echo '</select></label><button class="button ytn-pick-post" type="button">' . esc_html__('Add article','yt-news') . '</button></div>';
        echo '<p class="ytn-search-status" aria-live="polite"></p><ol class="ytn-picked"></ol><label class="ytn-ids">'
            . esc_html__('Article IDs in order, separated by commas','yt-news') . '<input type="text"' . $field('ids') .
            ' value="' . esc_attr(implode(',',$rule['ids'])) . '"></label></div>';
        $labels = ['image'=>__('Featured image','yt-news'),'date'=>__('Date','yt-news'),
            'excerpt'=>__('Excerpt','yt-news'),'button'=>__('Button','yt-news')];
        echo '<div class="ytn-show-fields">';
        foreach ($labels as $key=>$name) {
            echo '<label><input type="checkbox" value="1"' . $field($key) . checked($rule[$key],true,false) . '> ' . esc_html($name) . '</label>';
        }
        echo '</div><p><label>' . esc_html__('Button label','yt-news') . '<input type="text" maxlength="128"' . $field('label')
            . ' value="' . esc_attr($rule['label']) . '"></label></p><button class="button-link ytn-remove-group" type="button">'
            . esc_html__('Remove group','yt-news') . '</button></fieldset>';
    }

    private static function review(array $result,array $rules): void
    {
        if (!$result['groups']) { return; }
        echo '<div class="ytn-review"><h2>' . esc_html__('Articles in this issue','yt-news') . '</h2><p>'
            . esc_html__('Check the order and links. The saved draft keeps these stories even when new posts appear.', 'yt-news') . '</p>';
        foreach ($result['groups'] as $index=>$posts) {
            $rule = $rules[$index];
            if ($rule['heading'] !== '') { echo '<h3>' . esc_html($rule['heading']) . '</h3>'; }
            foreach ($posts as $post) {
                echo '<div class="ytn-story">';
                if ($post['image']) {
                    echo '<img src="' . esc_url($post['image']->props->image) . '" alt="' . esc_attr($post['image']->props->image_alt) . '">';
                }
                echo '<div><strong><a target="_blank" rel="noopener noreferrer" href="' . esc_url($post['url']) . '">' . esc_html($post['title']) . '</a></strong>';
                foreach (['date','excerpt'] as $key) {
                    if ($rule[$key] && $post[$key] !== '') { echo '<p>' . esc_html($post[$key]) . '</p>'; }
                }
                if ($rule['image'] && !$post['image']) {
                    echo '<p class="description">' . esc_html__('No compatible featured image. This story will appear without a picture.', 'yt-news') . '</p>';
                }
                echo '</div></div>';
            }
        }
        echo '</div>';
    }
}
