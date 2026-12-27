<?php
/** PHP built-in server router for disposable editor requests. Never serve files or arbitrary actions. */
declare(strict_types=1);
$guard=getenv('RC_EDITOR_GUARD')?:'';
$work=getenv('YT_NEWS_WP_WORK')?:'';
if (PHP_SAPI!=='cli-server' || defined('ABSPATH') || function_exists('mail')
    || getenv('YT_NEWS_DISPOSABLE')!=='yes' || getenv('RC_WIZARD')!=='yes' || getenv('RC_THEME_MODE')!=='stub'
    || !preg_match('/^[a-f0-9]{64}$/D',$guard) || !hash_equals($guard,$_SERVER['HTTP_X_RC_GUARD']??'')
    || ($_SERVER['REMOTE_ADDR']??'')!=='127.0.0.1' || ($_SERVER['SERVER_NAME']??'')!=='127.0.0.1'
    || ($_SERVER['HTTP_HOST']??'')!=='127.0.0.1:'.($_SERVER['SERVER_PORT']??'')
    || !preg_match('/^rcwp_[a-f0-9]{12}$/D',basename($work)) || realpath($work)!==$work
    || ($_SERVER['DOCUMENT_ROOT']??'')!==$work.'/empty-root' || !chdir($work)) {
    http_response_code(403);
    exit;
}
if ($_SERVER['REQUEST_METHOD']==='GET' && $_SERVER['REQUEST_URI']==='/ready') {
    http_response_code(204);
    exit;
}
if (parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH)!=='/wp-admin/admin-ajax.php'
    || ($_GET['action']??'')!=='yt_news_builder' || !isset($_GET['yt_news_editor'],$_GET['yt_news_guard'])
    || !in_array($_GET['yootheme']??'',['builder/library','yt-news/articles','yt-news/posts','yt-news/template','page'],true)
    || !in_array($_SERVER['REQUEST_METHOD'],['GET','POST','DELETE'],true)
    || (int)($_SERVER['CONTENT_LENGTH']??0)>1153434) {
    http_response_code(400);
    exit;
}
unset($guard,$_SERVER['HTTP_X_RC_GUARD']);
define('RC_EDITOR_LOOPBACK',true);
require __DIR__.'/fixture.php';
