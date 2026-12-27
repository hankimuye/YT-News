<?php
declare(strict_types=1);

/** Offline checks of the signed editor's library dispatch after authorization. No WordPress or theme install needed. */
namespace {
    if (PHP_SAPI !== 'cli' || defined('ABSPATH')) { exit(1); }
    define('ABSPATH', __DIR__ . '/');
}

namespace YOOtheme {
    function app(string $service): object { return new $service(); }

    final class Builder
    {
        private bool $save = false;
        public function withParams(array $params): self
        {
            $copy = clone $this;
            $copy->save = ($params['context'] ?? '') === 'save';
            return $copy;
        }
        public function load(string $raw): object
        {
            $node = json_decode($raw, false, 64, JSON_THROW_ON_ERROR);
            // Give the tests a way to distinguish a native transform from an echo of the input.
            if ($this->save) { $node->version = '5.0.59'; }
            if ($node->name === 'Invalid transform') { $node->children = ['invalid']; }
            return $node;
        }
    }

    final class Storage
    {
        // A write or any request for unrelated theme state fails this fixture.
        public function get(string $key, mixed $default): array
        {
            if ($key !== 'library') { throw new \RuntimeException('Unexpected site storage lookup'); }
            return [
                'original'=>['type'=>'panel', 'name'=>'Shared site design'],
                'broken'=>['type'=>'panel', 'name'=>'Invalid transform'],
            ];
        }
    }
}

namespace YOOtheme\Builder {
    final class Source
    {
        public function queryIntrospection(): self { return $this; }
        public function toArray(): array { return ['data'=>['__schema'=>['queryType'=>['name'=>'Query']]]]; }
    }
}

namespace YTNews {
    final class NewsletterEditorLibrary
    {
        public static function layouts(string $theme): object
        {
            return (object)['yt-news-template-example'=>(object)['type'=>'layout', 'name'=>'Weekly', 'version'=>$theme]];
        }
    }

    // Serve the request body to this namespace only. Do not register any process-wide stream hooks.
    function file_get_contents(string $uri, bool $include, mixed $context, int $offset, int $length): string
    {
        if ($uri !== 'php://input') { throw new \RuntimeException('Nonlocal read'); }
        return substr($GLOBALS['body'], $offset, $length);
    }
}

namespace {
    use YTNews\NewsletterPageLibrary;

    require_once __DIR__ . '/../../yt-news/includes/class-newsletter-layout.php';
    require_once __DIR__ . '/../../yt-news/includes/class-newsletter-page-library.php';

    final class JsonReply extends RuntimeException
    {
        public function __construct(public mixed $data, public int $status) { parent::__construct("HTTP $status"); }
    }
    function wp_send_json(mixed $value, int $status = 200): never { throw new JsonReply($value, $status); }
    function wp_json_encode(mixed $value, int $flags = 0, int $depth = 512): string
    {
        return json_encode($value, $flags | JSON_THROW_ON_ERROR, $depth);
    }
    function __(string $value, string $domain): string { return $value; }
    function wp_slash(string $text): string { return addslashes($text); }
    function wp_unslash(string $text): string { return stripslashes($text); }
    function get_current_user_id(): int { return $GLOBALS['user']; }
    function current_user_can(string $capability, mixed ...$args): bool
    {
        return $capability === 'read_post' || ($capability === 'list_users' && get_current_user_id() === 4);
    }
    function get_user_meta(int $user, string $key, bool $single): array
    {
        if ($single || $key !== '_yt_news_builder_presets') { throw new RuntimeException('Unexpected user meta read'); }
        return $GLOBALS['meta'][$user][$key] ?? [];
    }
    function add_user_meta(int $user, string $key, string $value, bool $unique): int|false
    {
        if (!$unique || get_user_meta($user, $key, false)) { return false; }
        $GLOBALS['meta'][$user][$key] = [wp_unslash($value)];
        return 1;
    }
    function update_user_meta(int $user, string $key, string $value, string $previous): bool
    {
        if ($GLOBALS['conflict'] || get_user_meta($user, $key, false) !== [$previous]) { return false; }
        $GLOBALS['meta'][$user][$key] = [wp_unslash($value)];
        return true;
    }
    final class WP_Post
    {
        public function __construct(public int $ID, public string $post_title, public string $post_status = 'publish',
            public string $post_password = '') {}
    }
    function get_posts(array $args): array
    {
        if ($args['post__in'] !== [7] || $args['post_status'] !== 'publish' || $args['has_password']
            || $args['suppress_filters'] || $args['posts_per_page'] !== 20) { throw new RuntimeException('Unexpected post query'); }
        // A provider can accidentally return more than requested. Recheck visibility.
        return [new WP_Post(7,'Harbour'), new WP_Post(8,'Hidden','private'),
            new WP_Post(9,'Protected','publish','fixture'), new WP_Post(10,'Restricted')];
    }
    function is_post_publicly_viewable(WP_Post $post): bool { return $post->post_status === 'publish'; }
    function apply_filters(string $filter, bool $allow, int $id): bool
    {
        return $filter === 'yt_news_article_public' && $allow && $id !== 10;
    }
    function get_users(array $args): array
    {
        if ($args['search_columns'] !== ['display_name'] || $args['search'] !== '*Editor*'
            || $args['fields'] !== ['ID','display_name'] || $args['number'] !== 20) {
            throw new RuntimeException('Unexpected user query');
        }
        return [(object)['ID'=>4, 'display_name'=>'Editor', 'user_email'=>'private@example.invalid']];
    }

    function check(bool $ok, string $label): void
    {
        if (!$ok) { throw new RuntimeException($label); }
        echo "PASS $label\n";
    }
    function request(string $verb = 'GET', string $endpoint = 'builder/library', array $params = [], mixed $payload = null): ?JsonReply
    {
        $_GET = $params;
        $_SERVER['CONTENT_TYPE'] = 'application/json';
        $GLOBALS['body'] = is_string($payload) ? $payload : wp_json_encode($payload);
        try { NewsletterPageLibrary::route($verb, $endpoint, '5.0.59'); }
        catch (JsonReply $response) { return $response; }
        return null;
    }
    function save(string $id, array $element): JsonReply
    {
        return request('POST', 'builder/library', [], compact('id', 'element'));
    }

    $meta = [];
    $conflict = false;
    $user = 4;
    $site = 'yt-news-site-' . hash('sha256', 'original');
    $template = 'yt-news-template-example';
    $initial = (array)request()->data;
    check(count($initial) === 2 && $initial[$site]->name === 'Shared site design'
        && $initial[$template]->name === 'Weekly', 'Merge site and newsletter designs and drop invalid transformed output');
    $node = ['type'=>'panel','name'=>'Édition','props'=>['title'=>"What's new?",'content'=>'A & B']];
    $encoded = request('POST','builder/encode',[],['layout'=>$node]);
    check($encoded->status === 200 && $encoded->data->version === '5.0.59' && !$meta,
        'Encoding uses the builder save transform without persisting an element');
    check(request('POST','builder/encode',[],['layout'=>['type'=>'panel','children'=>'bad']])->status === 422
        && request('POST','builder/encode',[],['layout'=>['type'=>'panel','name'=>'Invalid transform']])->status === 422,
        'Validate nodes both before and after the native transform');
    check(request('POST','builder/library',[],'{')->status === 400
        && request('POST','builder/library',[],str_repeat('x',540000))->status === 413 && !$meta,
        'Reject malformed and over-limit request bodies without writing');
    check(request('POST','builder/image',[],['src'=>'https://example.invalid/story.jpg'])->status === 422
        && request('POST','page') === null, 'Refuse remote media imports and leave the draft route untouched');
    check(request('GET','builder/schema')->data === ['queryType'=>['name'=>'Query']],
        'Serve the installed builder schema envelope');
    check(request('GET','wordpress/posts',['ids'=>'7'])->data === [['id'=>7,'title'=>'Harbour']]
        && request('GET','wordpress/posts',['ids'=>['bad']])->status === 400,
        'Post picker returns eligible labels only and rejects malformed IDs');
    check(request('GET','wordpress/users',['search'=>'Editor'])->data === [['id'=>4,'title'=>'Editor']],
        'User picker limits the search and output to public display labels');
    $id = 'P6x_T-9B';
    check(save($id, ['type'=>'layout','name'=>'Wrong route'])->status === 403
        && save('toString', $node)->status === 403 && save($site, $node)->status === 403
        && save($template, $node)->status === 403 && !$meta, 'Protect shared keys and reject misplaced layout saves');
    check(save($id, $node)->status === 200 && request()->data->$id == $encoded->data,
        'Save and reload a private preset with Unicode and quotes');
    $user = 9;
    check((array)request()->data == $initial && request('DELETE','builder/library',['id'=>$id])->status === 403
        && request('GET','wordpress/users')->status === 403, 'Keep presets scoped to the current editor and enforce user lookup rights');
    $user = 4;
    $conflict = true;
    $renamed = ['name'=>'Updated'] + $node;
    check(save($id, $renamed)->status === 409 && request()->data->$id->name === 'Édition',
        'Conflicting writes preserve the stored version');
    $conflict = false;
    check(save($id, $renamed)->status === 200 && request()->data->$id->name === 'Updated',
        'Allow the owner to rename a private preset');
    check(request('DELETE','builder/library',['id'=>$template])->status === 403
        && request('DELETE','builder/library',['id'=>$site])->status === 403
        && request('DELETE','builder/library',['id'=>$id])->status === 200
        && (array)request()->data == $initial, 'Delete only the owner’s private copy and preserve both shared libraries');
    $user = 0;
    check(request()->status === 403, 'An anonymous request cannot read personal presets');
}
