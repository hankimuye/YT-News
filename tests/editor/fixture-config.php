<?php
if(PHP_SAPI!=='cli'||!defined('H_ROOT')||getenv('YT_NEWS_DISPOSABLE')!=='yes')exit(126);
$table_prefix=basename(H_ROOT).'_';
define('DB_NAME','yt_news');
define('DB_HOST','127.0.0.1:35078');
define('DB_USER','root');
define('DB_PASSWORD',trim(file_get_contents(getenv('YT_NEWS_TEST_RUNTIME').'/test-password')));
define('DB_CHARSET','utf8mb4');define('DB_COLLATE','');define('WP_ENVIRONMENT_TYPE','local');
define('WP_HOME','https://fixture.example.invalid');define('WP_SITEURL',WP_HOME);
define('WP_DEBUG',true);define('WP_DEBUG_DISPLAY',false);
define('WP_DISABLE_FATAL_ERROR_HANDLER',true); define('DISABLE_WP_CRON',true);define('WP_HTTP_BLOCK_EXTERNAL',true);define('AUTOMATIC_UPDATER_DISABLED',true);
define('FS_METHOD','direct');define('WP_INSTALLING',H_PHASE==='install');define('WP_TEMP_DIR',H_ROOT.'/tmp/');
foreach(['AUTH_KEY','SECURE_AUTH_KEY','LOGGED_IN_KEY','NONCE_KEY','AUTH_SALT','SECURE_AUTH_SALT','LOGGED_IN_SALT','NONCE_SALT'] as $name){define($name,hash_hmac('sha256',$name,file_get_contents(H_ROOT.'/seed')));}
require ABSPATH.'wp-settings.php';
