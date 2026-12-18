<?php
/** Private CLI fixture. No WordPress installation, network, image library or external media required. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || defined('ABSPATH')) { exit(2); }
define('ABSPATH', __DIR__);
define('WP_CONTENT_DIR', sys_get_temp_dir() . '/yt-news-' . bin2hex(random_bytes(10)));
require dirname(__DIR__, 2) . '/yt-news/includes/class-newsletter-content.php';
require dirname(__DIR__, 2) . '/yt-news/includes/class-newsletter-media.php';

use YTNews\NewsletterMedia as Media;

function __($s, $domain) { return $s; }
function wp_parse_url($s) { return parse_url($s); }
function home_url($path) { return 'https://fixture.example.invalid' . $path; }
function content_url() { return home_url('/sub/wp-content'); }
function wp_get_upload_dir() {
    return ['baseurl'=>content_url() . '/uploads', 'basedir'=>WP_CONTENT_DIR . '/uploads', 'error'=>false];
}
function attachment_url_to_postid($url) { return $GLOBALS['found'] && $url === $GLOBALS['url'] ? 9 : 0; }
function get_post($id) { return $GLOBALS['posts'][$id] ?? null; }
function get_post_meta($id, $key, $single) { return $GLOBALS['attached']; }
function wp_get_attachment_url($id) { return $GLOBALS['returned']; }
function wp_get_attachment_metadata($id, $raw) { return $GLOBALS['metadata']; }
function is_post_publicly_viewable($p) { return $p->visible; }

function image_fixture(string $ext, string $data): object
{
    global $found, $url, $returned, $attached, $metadata, $posts, $file;
    $mime = ['png'=>'image/png', 'gif'=>'image/gif', 'jpg'=>'image/jpeg'][$ext];
    $found = true;
    $attached = '2026/12/demo.' . $ext;
    $url = $returned = content_url() . '/uploads/' . $attached;
    $file = WP_CONTENT_DIR . '/uploads/' . $attached;
    file_put_contents($file, $data);
    clearstatcache();
    $metadata = ['file'=>$attached, 'width'=>16, 'height'=>16];
    $posts = [
        9=>(object)['post_type'=>'attachment', 'post_status'=>'inherit', 'post_password'=>'', 'post_parent'=>0,
            'post_mime_type'=>$mime, 'visible'=>true],
        5=>(object)['post_type'=>'page', 'post_status'=>'publish', 'post_password'=>'', 'visible'=>true],
    ];
    return (object)['type'=>'image', 'props'=>(object)['image'=>'wp-content/uploads/' . $attached]];
}

$count = 0;
function verify_media(bool $ok, string $name): void
{
    global $count;
    if (!$ok) { throw new RuntimeException('FAIL ' . $name); }
    ++$count;
    echo "PASS $name\n";
}

// 16 × 16 flat RGB swatches, all generated for this fixture.
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAABAAAAAQCAIAAACQkWg2AAAAGklEQVR42mPUqNjHQApgYiARjGoY1TB0NAAAYNoBfpfVQJ8AAAAASUVORK5CYII=');
$gif = base64_decode('R0lGODdhEAAQAIEAACh4vgAAAAAAAAAAACwAAAAAEAAQAEAIHQABCBxIsKDBgwgTKlzIsKHDhxAjSpxIsaLFgQEBADs=');
$jpg = base64_decode('/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAAgGBgcGBQgHBwcJCQgKDBQNDAsLDBkSEw8UHRofHh0aHBwgJC4nICIsIxwcKDcpLDAxNDQ0Hyc5PTgyPC4zNDL/2wBDAQkJCQwLDBgNDRgyIRwhMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjL/wAARCAAQABADASIAAhEBAxEB/8QAFQABAQAAAAAAAAAAAAAAAAAAAAX/xAAUEAEAAAAAAAAAAAAAAAAAAAAA/8QAFAEBAAAAAAAAAAAAAAAAAAAABv/EABQRAQAAAAAAAAAAAAAAAAAAAAD/2gAMAwEAAhEDEQA/AI4BWLP/2Q==');
$dir = WP_CONTENT_DIR . '/uploads/2026/12';
if (!mkdir($dir, 0700, true)) { throw new RuntimeException('Temporary directory unavailable'); }
try {
    verify_media(Media::inspect((object)['type'=>'text']) === ['images'=>[], 'issue'=>''], 'R13 no media required');
    foreach (['png'=>$png, 'jpg'=>$jpg, 'gif'=>$gif] as $ext=>$data) {
        $image = image_fixture($ext, $data);
        $posts[9]->post_parent = 5;
        $result = Media::inspect((object)['type'=>'layout', 'children'=>[$image]]);
        $asset = $result['images'][0] ?? [];
        verify_media($result['issue'] === '' && $asset['attachment_id'] === 9 && $asset['url'] === $url
            && $asset['src'] === $image->props->image && $asset['sha256'] === hash('sha256', $data)
            && $asset['width'] === 16 && $asset['height'] === 16 && !str_contains(json_encode($asset), WP_CONTENT_DIR),
            "R13 static $ext local metadata and fingerprint");
        verify_media(Media::issue(image_fixture($ext, substr($data, 0, -2))) !== '', "R13 truncated $ext");
    }
    $image = image_fixture('png', $png);
    foreach ([$url, '/sub/wp-content/uploads/' . $attached] as $path) {
        $image->props->image = $path;
        verify_media(Media::issue($image) === '', 'R13 exact URL or rooted path');
    }
    $image->props->image_width = '320';
    $image->props->image_height = 320;
    verify_media(Media::issue($image) === '', 'R13 proportional size');
    foreach ([50, 1, 9000] as $bad) {
        $image->props->image_height = $bad;
        verify_media(Media::issue($image) !== '', 'R13 distortion or bad display size');
    }
    $image = image_fixture('png', $png);
    $bad = clone $image;
    $bad->props = clone $image->props;
    foreach (['//other.example.invalid/x.png', 'http://fixture.example.invalid/wp-content/uploads/x.png',
        $url . '?token=foo', $url . '#frag', $url . '/..', 'data:image/png;base64,abc',
        str_replace('fixture.', 'remote.', $url), str_replace('/2026/12/', '/private/', $url),
        str_replace('.png', '-80x80.png', $url), str_replace('.png', '.svg', $url)] as $path) {
        $bad->props->image = $path;
        $result = Media::inspect((object)['type'=>'layout', 'children'=>[$image, $bad]]);
        verify_media($result['images'] === [] && str_starts_with($result['issue'], 'Image 2.')
            && !str_contains($result['issue'], $path), 'R12 invalid or unqualified URL blocks all images');
    }
    foreach ([['post_type','page'], ['post_status','private'], ['post_status','trash'], ['post_password','pass'],
        ['visible',false], ['post_parent',88], ['post_parent',9], ['post_mime_type','image/jpeg']] as [$field,$value]) {
        $image = image_fixture('png', $png);
        $posts[9]->$field = $value;
        verify_media(Media::issue($image) !== '', "R13 rejected attachment $field");
    }
    foreach ([['post_status','draft'], ['post_status','trash'], ['post_password','protected'], ['visible',false]] as [$field,$value]) {
        $image = image_fixture('png', $png);
        $posts[9]->post_parent = 5;
        $posts[5]->$field = $value;
        verify_media(Media::issue($image) !== '', "R13 rejected parent $field");
    }
    $image = image_fixture('png', $png);
    $found = false;
    verify_media(Media::issue($image) !== '', 'R13 unregistered image');
    $found = true;
    $returned .= '?signed';
    verify_media(Media::issue($image) !== '', 'R13 changed public URL');
    $returned = $url;
    $metadata['height']++;
    verify_media(Media::issue($image) !== '', 'R13 metadata mismatch');
    $metadata['height']--;
    $metadata['file'] = 'another.png';
    verify_media(Media::issue($image) !== '', 'R13 metadata path mismatch');
    $image = image_fixture('png', $png);
    $attached = 'different.png';
    verify_media(Media::issue($image) !== '', 'R13 file mismatch');
    $image = image_fixture('png', $png);
    unlink($file);
    verify_media(Media::issue($image) !== '', 'R13 missing file');
    file_put_contents($dir . '/replacement.png', $png);
    symlink($dir . '/replacement.png', $file);
    verify_media(Media::issue($image) !== '', 'R13 symlink');
    unlink($file);
    verify_media(Media::issue(image_fixture('png', $jpg)) !== '', 'R13 wrong raster MIME');
    verify_media(Media::issue(image_fixture('png', '<svg><script/></svg>')) !== '', 'R13 renamed SVG');
    verify_media(Media::issue(image_fixture('png', substr_replace($png, "\0", 45, 1))) !== '', 'R13 corrupt PNG checksum');
    verify_media(Media::issue(image_fixture('jpg', $jpg . $jpg)) !== '', 'R13 trailing JPEG bytes');
    $tiny = image_fixture('png', substr_replace($png, pack('NN', 1, 1), 16, 8));
    $metadata['width'] = $metadata['height'] = 1;
    verify_media(Media::issue($tiny) !== '', 'R13 tracking pixel');
    $large = image_fixture('png', substr_replace($png, pack('NN', 6000, 6000), 16, 8));
    $metadata['width'] = $metadata['height'] = 6000;
    verify_media(Media::issue($large) !== '', 'R13 pixel budget');
    $frame = substr($gif, strpos($gif, ','), -1);
    verify_media(Media::issue(image_fixture('gif', substr($gif, 0, -1) . $frame . ';')) !== '', 'R13 animated GIF');
    verify_media(Media::issue(image_fixture('png', substr_replace($png, pack('N', 8) . 'acTL' . str_repeat("\0", 12), 33, 0))) !== '', 'R13 APNG');
    $image = image_fixture('png', $png);
    $handle = fopen($file, 'a');
    ftruncate($handle, 10485761);
    fclose($handle);
    clearstatcache();
    verify_media(Media::issue($image) !== '', 'R19 file budget');
    $image = image_fixture('png', $png);
    $first = Media::inspect($image)['images'][0]['sha256'];
    $chunk = 'tEXt' . "Name\0Test";
    $image = image_fixture('png', substr_replace($png, pack('N', strlen($chunk) - 4) . $chunk . pack('N', crc32($chunk)), 33, 0));
    verify_media(Media::inspect($image)['images'][0]['sha256'] !== $first, 'R14 replacement fingerprint changes');
    $chunk = 'tEXt' . "Name\0" . str_repeat('T', 262144);
    $image = image_fixture('png', substr_replace($png, pack('N', strlen($chunk) - 4) . $chunk . pack('N', crc32($chunk)), 33, 0));
    $collection = (object)['type'=>'column', 'children'=>array_fill(0, 127, $image)];
    verify_media(count(Media::inspect($collection)['images']) === 127, 'R19 repeated references retained');
    $collection->children[] = $image;
    verify_media(Media::issue($collection) !== '', 'R19 combined budget counts repeated images');
} finally {
    foreach (glob($dir . '/*') as $path) { unlink($path); }
    for ($i = 0; $i < 4; ++$i) { rmdir($dir); $dir = dirname($dir); }
}
echo "MEDIA: $count passed, 0 failed\n";
