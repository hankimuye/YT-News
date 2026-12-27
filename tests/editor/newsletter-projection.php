<?php
declare(strict_types=1);

use YTNews\{NewsletterProfile, NewsletterRenderer, NewsletterProjection, NewsletterCollections};
if (PHP_SAPI !== 'cli' || defined('ABSPATH')) { exit(1); }
define('ABSPATH', __DIR__.'/');
foreach (['newsletter-profile','newsletter-content','newsletter-layout','newsletter-media','newsletter-articles',
    'newsletter-collections','email-html','email-text','newsletter-renderer','newsletter-projection'] as $file) {
    require_once __DIR__.'/../../yt-news/includes/class-'.$file.'.php';
}
class WP_Error {
    public function __construct(public string $code, public string $message) {}
}
function __(string $s, string $domain): string { return $s; }
function wp_strip_all_tags(string $s, bool $strip_breaks = false): string { return strip_tags($s); }
function home_url(string $path): string { return 'https://example.org'.$path; }
function check(bool $ok, string $message): void {
    if (!$ok) { throw new RuntimeException($message); }
    echo "PASS $message\n";
}
function n(string $type, array $props = [], array $children = []): object {
    return (object)compact('type','props','children');
}
function body(array $blocks): object {
    return n('layout', [], [n('section', [], [n('row', [], [n('column', [], $blocks)])])]);
}
function project(object $body): object {
    $out = NewsletterProjection::convert($body, '5.0.59');
    if ($out instanceof WP_Error) { throw new RuntimeException($out->message); }
    return $out;
}
function render(object $layout, array $images = []): object {
    $record = ['id'=>7, 'revision'=>3, 'theme'=>$layout->version, 'layout'=>$layout, 'profile'=>NewsletterProfile::defaults('Weekly')];
    $result = NewsletterRenderer::render($record,$images);
    if ($result['issue'] !== '') { throw new RuntimeException($result['issue']); }
    return $result['artifact'];
}

$cover = 'wp-content/uploads/2026/12/test.jpg';
$images = [['src'=>$cover,'url'=>home_url('/'.$cover),'mime'=>'image/jpeg','attachment_id'=>1,
    'height'=>320,'width'=>640,'variant'=>'full','sha256'=>hash('sha256','Cover'),'bytes'=>12290]];
$headline = n('headline',['content'=>'The weekly','title_element'=>'h1','text_color'=>'#123456','text_align'=>'center']);
$headline->props = (object)$headline->props;
$blocks = [
    $headline,
    n('text',['content'=>'<div class="uk-hidden">A <span style="font-size:2em">big</span> <a href="/news">story</a>.</div>','text_style'=>'lead']),
    n('html',['content'=>'<p>First line</p><a href="/issue"><img src="'.$cover.'" alt="Cover" width="300"></a><p>Last line</p>']),
    n('fragment', [], [n('row', [], [n('column', [], [n('overlay',['title'=>'Nested overlay','meta'=>'23 December','link'=>'feature'])])])]),
    n('slideshow',[],[n('slideshow_item',['title'=>'Slide one']),n('slideshow_item',['title'=>'Slide two','video'=>'https://example.org/clip'])]),
    n('panel-slider',[],[n('panel-slider_item',['title'=>'Panels'])]),
    n('overlay-slider',[],[n('overlay-slider_item',['title'=>'Overlays'])]),
    n('switcher',[],[n('switcher_item',['label'=>'Tab A','title'=>'Tab title','content'=>'Tab copy'])]),
    n('table',['table_head_title'=>'City','table_head_content'=>'Opening hours','show_meta'=>false],[
        n('table_item',['title'=>'Berlin','content'=>'Weekdays','meta'=>'Ignored detail'])]),
    n('map',[],[n('map_item',['location'=>'Trafalgar Square','title'=>'London'])]),
    n('popover',[],[n('popover_item',['title'=>'Visitor info','link'=>'/visit'])]),
    n('social',[],[n('social_item',['link'=>'https://social.example.org/feed','icon'=>'social'])]),
    n('icon',['icon'=>'heart','link'=>'/donate','link_aria_label'=>'Support us']),
    n('subnav',[],[n('subnav_item',['link'=>'/subscription','content'=>'Plans'])]),
    n('video',['video'=>'https://example.org/video','video_title'=>'Watch today']),
    n('countdown',['date'=>'2027-01-01T10:00:00+07:00']),
    n('code',['content'=>"Hello\nworld"]),
    n('button',[],array_map(static fn($i)=>n('button_item',['content'=>'Action '.$i,'link'=>'/action-'.$i]),range(1,3))),
    n('text',['content'=>'Ignored draft','status'=>'disabled']),
];
$body = body($blocks);
$body->children[0]->props = ['style'=>'muted','animation'=>'shake','image'=>$cover];
$body->children[0]->children[0]->children[0]->props = ['background_color'=>'#fefefe'];
$before = serialize($body);
$out = project($body);
$mail = render($out, $images);
check(serialize($body) === $before && !str_contains(json_encode($out),'shake'), 'Native body stays separate and unmodified');
check(stripos($mail->html, '#fefefe') !== false && stripos($mail->html, '#123456') !== false
    && substr_count($mail->html, $cover) === 1, 'Column and heading colors survive without duplicating decorative backgrounds');
check(str_contains(render(project(n('layout', [], [n('section', ['image'=>$cover,'image_alt'=>'Front page'])])), $images)->text,
    'Front page'), 'Media-only section stays visible');
foreach (['html','text'] as $format) {
    $value = $mail->$format;
    foreach (['The weekly','story','https://example.org/news','First line','Cover','Last line','Nested overlay','23 December',
        'https://example.org/feature','Slide one','Slide two','https://example.org/clip','Panels','Overlays','Tab A','Tab title','Tab copy',
        'City','Berlin','Opening hours','Weekdays','Trafalgar Square','London','Visitor info','https://social.example.org/feed',
        'Support us','Plans','Watch today','https://example.org/video','2027-01-01 10:00:00 +07:00','Hello','world','Action 3'] as $part) {
        if (!str_contains($value, $part)) { throw new RuntimeException("Missing $format $part"); }
    }
    check(!preg_match('/uk-hidden|Ignored draft|Ignored detail|font-size:2em|<script|<iframe/', $value), "$format keeps visible content and destinations without page behavior");
}
check(strpos($mail->text, 'First line') < strpos($mail->text, 'Cover') && strpos($mail->text, 'Cover') < strpos($mail->text, 'Last line'), 'Embedded image keeps reading order');

foreach (range(2,7) as $count) {
    $columns = array_map(static fn($i)=>n('column',[],[n('text',['content'=>'Column '.$i])]), range(1,$count));
    $out = project(n('layout',[],[n('section',[],[n('row',[], $columns)])]));
    $rows = $out->children[0]->children;
    $last = render($out);
    check(count($rows) === ($count > 6 ? $count : 1)
        && count($rows[0]->children) === ($count > 6 ? 1 : $count)
        && str_contains($last->text,'Column '.$count) && str_contains($last->html,'Column '.$count),
        "$count columns project in full");
}

foreach (['grid','list'] as $type) {
    $url = 'https://example.org/story';
    $fields = ['link'=>$url, $type === 'grid' ? 'title' : 'content'=>'Story'];
    $rule = ['order'=>'newest','count'=>1,'offset'=>0,'category'=>0,'tag'=>0,'image'=>false,'date'=>false,'excerpt'=>false,'link'=>true];
    ksort($fields);
    $ref = ['type'=>$type,'rule'=>$rule,'refs'=>[['id'=>1,'url'=>$url]],'snapshot'=>hash('sha256',json_encode([$fields]))];
    $props = ['yt_news_posts'=>base64_encode(json_encode($ref, JSON_UNESCAPED_SLASHES))];
    $item = n($type.'_item',$fields + ['class'=>'ignored']);
    $collection = n($type,$props,[$item]);
    $out = project(body([$collection]));
    $saved = $out->children[0]->children[0]->children[0]->children[0];
    check(NewsletterCollections::source($saved) === $ref, "Existing $type article references survive page projection");
    $item->props['link'] = 'https://example.org/other';
    check(NewsletterProjection::convert(body([$collection]), '5.0.59') instanceof WP_Error, "Edited $type cannot reuse saved article snapshot");
}
foreach ([
    'unsafe link'=>n('html',['content'=>'<a href="javascript:alert(1)">Read</a>']),
    'embed'=>n('html',['content'=>'<iframe src="/embed"></iframe>']),
    'script'=>n('text',['content'=>'Before<script>1</script>After']),
    'private file'=>n('image',['image'=>'wp-admin/private.jpg']),
    'external image'=>n('image',['image'=>'https://cdn.example.org/wp-content/uploads/cover.jpg']),
    'page anchor'=>n('icon',['icon'=>'top','link'=>'#top']),
    'dialog'=>n('button',[],[n('button_item',['content'=>'Open'])]),
    'unknown block'=>n('custom_widget',['title'=>'Missing']),
    'empty collection'=>n('slideshow'),
] as $failure=>$node) {
    $error = NewsletterProjection::convert(body([$headline,$node]),'5.0.59');
    check($error instanceof WP_Error && $error->message !== '', "Reject $failure rather than dropping it");
}
check(NewsletterProjection::convert(body([n('totop')]),'5.0.59') instanceof WP_Error, 'A body with only navigation cannot become a blank mail');
