<?php
declare(strict_types=1);

namespace YOOtheme {
    /** Exercise the real prerender callbacks without installing a theme or making a request. */
    final class Builder
    {
        public static string $mode = 'normal';
        public static int $loads = 0;
        public static int $marked = 0;
        public array $hooks = [];
        public function getTypes(): array { return []; }
        public function addTransform(string $stage, callable $fn, int $priority): void
        {
            if ($stage !== 'prerender') { throw new \LogicException('Unexpected stage'); }
            $this->hooks[$priority][] = $fn;
        }
        public function load(string $source, array $params): ?object
        {
            ++self::$loads;
            if ($params !== ['context'=>'render','prefix'=>'page']) { throw new \LogicException('Wrong context'); }
            if (self::$mode === 'exception') { throw new \RuntimeException('private failure details'); }
            if (self::$mode === 'empty') { return null; }
            $layout = json_decode($source, false, 36, JSON_THROW_ON_ERROR);
            ksort($this->hooks);
            if (self::$mode === 'overflow') {
                for ($i=0; $i<=2*\YTNews\NewsletterLayout::MAX_NODES; ++$i) {
                    $this->hooks[0][0]($layout);
                }
            }
            $this->render($layout);
            return $layout;
        }
        private function render(object $node): void
        {
            $placeholder = match ($node->type) {
                'code' => ['props'=>['content'=>'Example code']],
                'slideshow' => ['children'=>[['type'=>'slideshow_item']]],
                default => [],
            };
            $params = ['type'=>(object)['title'=>ucfirst($node->type), 'placeholder'=>$placeholder]];
            $node->props = (array)($node->props ?? []);
            if (($node->source->props->_yt_news_post_id->name ?? '') === 'id') {
                ++self::$marked;
                $id = str_starts_with($node->source->query->name, 'pages.') ? 2 : 1;
                $node->props['_yt_news_post_id'] = self::$mode === 'missing' ? 99 : $id;
                $node->props['content'] = $GLOBALS['posts'][$id]->post_title;
            }
            foreach ($this->hooks as $hooks) { foreach ($hooks as $fn) { $fn($node, $params); } }
            foreach ($node->children ?? [] as $child) { $this->render($child); }
        }
    }
    function app(string $class): Builder
    {
        if ($class !== Builder::class) { throw new \LogicException('Unexpected service'); }
        static $builder;
        return $builder ??= new Builder();
    }
}

namespace {
    use YOOtheme\Builder;
    use YTNews\{NewsletterArticles as Articles,NewsletterLayout as Layout,NewsletterPage as Page,
        NewsletterProfile as Profile,NewsletterRenderer as Renderer};

    if (PHP_SAPI !== 'cli' || defined('ABSPATH')) { exit(1); }
    define('ABSPATH', __DIR__.'/');
    const THEME = '5.0.59';
    foreach (['visitor-contact','newsletter-profile','newsletter-content','newsletter-layout','newsletter-media',
        'newsletter-articles','newsletter-projection','email-html','email-text','newsletter-renderer'] as $name) {
        require_once __DIR__.'/../../yt-news/includes/class-'.$name.'.php';
    }

    final class WP_Error {
        public function __construct(public string $code, public string $message) {}
        public function get_error_message(): string { return $this->message; }
    }
    final class WP_Post {
        public function __construct(public int $ID, public string $post_title, public string $post_type = 'post',
            public string $post_status = 'publish', public string $post_password = '') {}
    }
    $posts = [
        1=>new WP_Post(1,'Published story'), 2=>new WP_Post(2,'Published page','page'),
        3=>new WP_Post(3,'Private','post','private'), 4=>new WP_Post(4,'Protected','page','publish','password'),
        5=>new WP_Post(5,'Hidden'), 6=>new WP_Post(6,'Unreadable'), 7=>new WP_Post(7,'Restricted by policy'),
    ];
    $filters = [];
    $deny = '';
    function __(string $s, string $domain): string { return $s; }
    function esc_html__(string $s, string $domain): string { return htmlspecialchars($s); }
    function is_wp_error(mixed $v): bool { return $v instanceof WP_Error; }
    function current_user_can(string $cap, int $id=0): bool { return $cap !== $GLOBALS['deny'] && $id !== 6; }
    function wp_parse_url(string $url, int $part=-1): mixed { return parse_url($url, $part); }
    function home_url(string $path='/'): string { return 'https://example.org'.$path; }
    function get_permalink(int|WP_Post $post): string { return home_url('/story/'.(is_int($post) ? $post : $post->ID)); }
    function is_post_publicly_viewable(WP_Post $p): bool { return $p->ID !== 5; }
    function post_password_required(WP_Post $p): bool { return $p->post_password !== ''; }
    function wp_strip_all_tags(string $s, bool $breaks=false): string { return strip_tags($s); }
    function get_posts(array $args): array {
        return apply_filters('the_posts',array_intersect_key($GLOBALS['posts'],array_flip($args['post__in'])));
    }
    function add_filter(string $name, Closure $fn, int $priority): void {
        $GLOBALS['filters'][$name][$priority][spl_object_id($fn)] = $fn;
    }
    function remove_filter(string $name, Closure $fn, int $priority): void {
        unset($GLOBALS['filters'][$name][$priority][spl_object_id($fn)]);
    }
    function apply_filters(string $name, mixed $value, int $id=0): mixed {
        if ($name === 'yt_news_article_public') { return $id !== 7; }
        foreach ($GLOBALS['filters'][$name] ?? [] as $hooks) {
            foreach ($hooks as $hook) { $value = $hook($value); }
        }
        return $value;
    }
    function check(bool $ok, string $label): void {
        if (!$ok) { throw new RuntimeException($label); }
        echo "PASS $label\n";
    }
    function element(string $type, array $props=[]): object {
        return (object)['type'=>$type,'props'=>(object)$props];
    }
    function design(object ...$items): object {
        $layout = Layout::starter(THEME);
        $layout->children[0]->children[0]->children[0]->children = $items;
        return $layout;
    }
    function mapped(string $query, string $field='title'): object {
        $node = element('headline');
        $node->source = (object)['query'=>(object)['name'=>$query], 'props'=>(object)['content'=>(object)['name'=>$field]]];
        return $node;
    }
    function mailFor(object $layout): ?object {
        return Renderer::render(['id'=>7, 'revision'=>3, 'theme'=>THEME, 'layout'=>$layout,
            'profile'=>Profile::defaults('Weekly')],[])['artifact'];
    }

    $legacy = design(element('text',['content'=>'Plain draft']));
    $code = design(element('code',['content'=>'A < B','class'=>'editor-only','css'=>'editor-setting']));
    foreach (['edit_theme_options','unfiltered_html'] as $deny) {
        check(!Page::available() && is_wp_error(Page::prepare($code,THEME,true))
            && Page::prepare($legacy,THEME)===$legacy && Builder::$loads===0,
            'Native rendering requires '.$deny.' while legacy layouts remain usable');
    }
    $deny = '';
    check(Page::available() && Page::body($legacy)===$legacy && Page::data($legacy)===null
        && Layout::storedIssue($legacy,THEME)==='' && mailFor($legacy)!==null && Builder::$loads===0,
        'Legacy drafts need neither a body envelope nor a builder load');

    $saved = Page::prepare($code,THEME);
    check(!is_wp_error($saved) && Layout::storedIssue($saved,THEME)==='' && Layout::valid($saved,THEME)
        && Page::body($saved)==$code && Page::data($saved)->dynamic===false && Page::data($saved)->refs===[]
        && !Articles::hasArticles($saved), 'An editable body round-trips separately from its email projection');
    $loads = Builder::$loads;
    $email = mailFor($saved);
    check($email && str_contains($email->html,'A &lt; B') && str_contains($email->text,'A < B')
        && !str_contains($email->html.$email->text,'editor-') && !str_contains($email->html.$email->text,$saved->yt_news_body)
        && Builder::$loads===$loads, 'Email uses the frozen projection without native settings or reevaluation');
    check(is_wp_error(Page::prepare($saved,THEME,true)) && is_wp_error(Page::prepare($code,'5.0.58',true))
        && is_wp_error(Page::prepare([],THEME,true)) && Builder::$loads===$loads,
        'Nested envelopes, version mismatches and invalid inputs stop before the builder');

    $post = mapped('posts.customPosts');
    $page = mapped('pages.customPage');
    $body = design($post,$page,mapped('posts.customPost'));
    $snapshot = json_encode($body);
    $dynamic = Page::prepare($body,THEME);
    $refs = [['id'=>1,'url'=>get_permalink(1)],['id'=>2,'url'=>get_permalink(2)]];
    check(!is_wp_error($dynamic) && Page::data($dynamic)->dynamic===true && Builder::$marked===3
        && Page::data($dynamic)->refs===$refs && Articles::references($dynamic)===$refs
        && json_encode($body)===$snapshot && json_encode(Page::body($dynamic))===$snapshot,
        'Public posts and pages get distinct ordered references without mutating source mappings');
    $posts[1]->post_title = 'Later edit';
    $loads = Builder::$loads;
    $frozen = mailFor($dynamic);
    check($frozen && substr_count($frozen->text,'Published story')===2 && str_contains($frozen->html,'Published page')
        && !str_contains($frozen->html.$frozen->text,'Later edit') && Builder::$loads===$loads,
        'Later changes do not silently replace previously reviewed copy');
    $posts[1]->post_status = 'draft';
    check(is_wp_error(Articles::checkReferences($refs)) && is_wp_error(Page::prepare($body,THEME)),
        'References are checked again when a story is withdrawn');
    $posts[1]->post_status = 'publish';
    check(Page::visible(fn()=>apply_filters('the_posts',$posts))===[$posts[1],$posts[2]]
        && apply_filters('the_posts',$posts)===$posts,
        'Visibility excludes private, protected, hidden, unreadable and policy-blocked content only while resolving');

    $selectedPost = mapped('posts.customPost');
    $selectedPost->source->query->arguments = (object)['id'=>'1'];
    $selectedPage = mapped('pages.customPage');
    $selectedPage->source->query->arguments = (object)['id'=>2];
    $selections = design($selectedPost,$selectedPage);
    check(Page::selections($selections) && Articles::references(Page::prepare($selections,THEME))===$refs,
        'Nested individual post and page selections preserve both public references');
    $loads = Builder::$loads;
    foreach ([3,'4',5,6,7,99,-1,'bad'] as $id) {
        $selection = $id==='4' ? $selectedPage : $selectedPost;
        $original = $selection->source->query->arguments->id;
        $selection->source->query->arguments->id = $id;
        if (Page::selections($selections) || !is_wp_error(Page::prepare($selections,THEME))) {
            throw new RuntimeException('Unexpected single selection accepted');
        }
        $selection->source->query->arguments->id = $original;
    }
    check(Builder::$loads===$loads,'Private, protected, unavailable and malformed selections stop before builder lookup');

    $picture = mapped('posts.customPosts');
    foreach (['image'=>'featuredImage.url','image_alt'=>'featuredImage.alt','meta'=>'featuredImage.caption'] as $key=>$name) {
        $picture->source->props->$key = (object)compact('name');
    }
    check(!is_wp_error(Page::prepare(design($picture),THEME))
        && is_wp_error(Page::prepare(design(mapped('posts.customPosts','featuredImage.private')),THEME)),
        'Native featured image URL, alt text and caption are public mappings');
    $field = mapped('posts.customPosts');
    $field->source->query->field = 'secret';
    $inline = mapped('pages.customPages');
    $inline->source->data = (object)['content'=>'private'];
    $children = mapped('pages.customPage');
    $children->source->children = [];
    $reserved = mapped('posts.customPosts');
    $reserved->source->props->_yt_news_post_id = (object)['name'=>'id'];
    $forged = element('headline',['content'=>'Fake article','_yt_news_post_id'=>1]);
    $unnamed = mapped('posts.customPost','author.email');
    unset($unnamed->source->query);
    $loads = Builder::$loads;
    foreach ([$field,$inline,$children,$reserved,$forged,$unnamed,mapped('','title'),
        mapped('users.currentUser'),mapped('thirdparty.collection'),
        mapped('posts.customPosts','author.email'),mapped('#parent','customField')] as $blocked) {
        if (!is_wp_error(Page::prepare(design($blocked),THEME))) { throw new RuntimeException('Unexpected custom source'); }
    }
    check(Builder::$loads===$loads,'Private fields, custom queries, injected data and reserved mappings never execute');

    foreach (['code','slideshow'] as $kind) {
        $empty = design(element($kind));
        $problem = Page::prepare($empty,THEME);
        $editable = Page::prepare($empty,THEME,true);
        check(is_wp_error($problem) && str_contains($problem->get_error_message(),ucfirst($kind))
            && !is_wp_error($editable) && Page::body($editable)==$empty && $editable->children===[]
            && Layout::storedIssue($editable,THEME)==='' && !Layout::valid($editable,THEME)
            && Page::data($editable)->issue!=='' && Page::data($editable)->refs===[] && !mailFor($editable),
            ucfirst($kind).' placeholders stay editable without ever becoming sendable content');
    }
    $editable->children = $legacy->children;
    check(Layout::storedIssue($editable,THEME)!=='' && !mailFor($editable),
        'An incomplete design cannot fall back to a previously approved email');
    $requiresPage = design(element('text',['content'=>'Before']),element('widget'),element('text',['content'=>'After']));
    $blocked = Page::prepare($requiresPage,THEME);
    check(is_wp_error($blocked) && str_contains($blocked->get_error_message(),'Widget'),
        'A widget between valid elements is reported instead of being silently dropped');
    foreach (['missing','empty','exception','overflow'] as $mode) {
        Builder::$mode = $mode;
        $failure = Page::prepare($body,THEME);
        check(is_wp_error($failure) && !str_contains($failure->get_error_message(),'private failure details')
            && apply_filters('the_posts',$posts)===$posts && !YOOtheme\app(Builder::class)->hooks,
            'Builder '.$mode.' stops preparation and leaves no global filters or transforms');
    }
    Builder::$mode = 'normal';

    $bad = clone $dynamic;
    $payload = json_decode(base64_decode($dynamic->yt_news_body), true);
    $altered = [];
    foreach (['dynamic'=>1, 'issue'=>str_repeat('x',2049), 'body'=>['type'=>'layout','version'=>'5.0.58'],
        'refs'=>[['id'=>1,'url'=>'http://example.org/']], 'unknown'=>true] as $key=>$value) {
        $altered[] = base64_encode(json_encode([$key=>$value]+array_diff_key($payload,[$key=>true])));
        // Keep the original key order as well, so value checks are exercised independently.
        $altered[] = base64_encode(json_encode(array_replace($payload,[$key=>$value])));
    }
    foreach (array_merge($altered,[null,12,'!','Zg==',base64_encode('{}'),$dynamic->yt_news_body."\n",
        str_repeat('A',Layout::MAX_BYTES+1)]) as $value) {
        $bad->yt_news_body = $value;
        if (Page::data($bad)!==null || Layout::storedIssue($bad,THEME)==='' || mailFor($bad)) {
            throw new RuntimeException('Bad body accepted');
        }
    }
    check(Articles::references($bad)===[['id'=>0,'url'=>'']],
        'Malformed, noncanonical, oversized, mismatched and invalid-reference envelopes fail closed');

    $chain = element('text');
    for ($i=0;$i<13;++$i) { $chain=(object)['type'=>'fragment','children'=>[$chain]]; }
    $restyle = new ReflectionMethod(Articles::class, 'styledArticle');
    $old = design(element('headline',['content'=>'Old story','title_style'=>'heading-large']));
    $new = design(element('headline',['content'=>'Updated story']));
    $updated = $restyle->invoke(null,$old->children[0],$new->children[0]);
    $title = $updated->children[0]->children[0]->children[0]->props;
    check($title->content==='Updated story' && $title->title_style==='heading-large'
        && str_contains(json_encode($old),'Old story')
        && $restyle->invoke(null,$old->children[0],design(element('headline'),element('text'))->children[0])===null,
        'Article refresh preserves native styling and stops on a changed structure');
    $big = design(...array_fill(0,Layout::MAX_NODES,element('text')));
    check(!Page::node($chain) && !Page::node($big) && !Page::node(element('invalid type'))
        && !Page::node(element('code'),true) && !Page::node((object)['type'=>'layout','source'=>'custom'])
        && !Page::node((object)['type'=>'layout','children'=>[1=>element('code')]])
        && !Page::node(element('code',['content'=>str_repeat('x',Layout::MAX_BYTES)])),
        'Structural validation bounds depth, nodes, bytes, source shape, names and child indexes');
}
