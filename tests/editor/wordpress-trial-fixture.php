<?php
// Injected into the disposable CLI site only. Native mail and sockets must already be disabled.
if (PHP_SAPI !== 'cli' || !defined('H_ROOT') || !defined('H_PHASE') || getenv('YT_NEWS_DISPOSABLE') !== 'yes'
    || function_exists('mail') || function_exists('stream_socket_client') || function_exists('fsockopen')
    || ini_get('sendmail_path') !== '/bin/false' || ini_get('allow_url_fopen')) {
    exit(126);
}

$guards = $GLOBALS['wp_filter']['pre_wp_mail']->callbacks ?? [];
$guard = array_values($guards[-999] ?? [])[0]['function'] ?? null;
if (array_keys($guards) !== [-999] || count($guards[-999]) !== 1 || !$guard instanceof Closure
    || (new ReflectionFunction($guard))->getFileName() !== H_ROOT . '/wp-content/mu-plugins/guard.php') {
    exit(126);
}

if (!defined('TRIAL_CASE')) { define('TRIAL_CASE', 'normal'); }
if (H_PHASE === 'post') {
    $path = H_ROOT . '/trial.json';
    if (is_link($path)) { exit(126); }
    $mask = umask(0077);
    $ready = file_put_contents($path, '[]', LOCK_EX) === 2 && chmod($path, 0600);
    umask($mask);
    if (!$ready) { exit(126); }
}

// A conditional declaration keeps the native function check above meaningful.
if (!function_exists('mail')) {
    function mail($to, $subject, $body, $headers = '', $params = ''): bool
    {
        if (H_PHASE !== 'post' || $_SERVER['REQUEST_METHOD'] !== 'POST') { exit(126); }
        $path = H_ROOT . '/trial.json';
        $calls = json_decode(file_get_contents($path), true, 8, JSON_THROW_ON_ERROR);
        $calls[] = compact('to', 'subject', 'body', 'headers');
        $json = json_encode($calls, JSON_THROW_ON_ERROR);
        if (file_put_contents($path, $json, LOCK_EX) !== strlen($json)) { exit(126); }
        if (TRIAL_CASE === 'overlap') {
            rename($path, H_ROOT . '/waiting.json');
            $deadline = hrtime(true) + 8_000_000_000;
            while (!is_file(H_ROOT . '/resume')) {
                if (hrtime(true) > $deadline) { throw new RuntimeException('Fixture wait'); }
                usleep(10000);
            }
        }
        if (TRIAL_CASE === 'lost') { throw new RuntimeException('Lost reply'); }
        return TRIAL_CASE !== 'failure';
    }
}
if (!remove_filter('pre_wp_mail', $guard, -999)) { exit(126); }

if (H_PHASE === 'post') {
    add_action('admin_init', static function () {
        if (TRIAL_CASE === 'existing') {
            require_once ABSPATH . WPINC . '/PHPMailer/PHPMailer.php';
            require_once ABSPATH . WPINC . '/PHPMailer/Exception.php';
            require_once ABSPATH . WPINC . '/class-wp-phpmailer.php';
            $ordinary = new WP_PHPMailer(true);
            $ordinary->Subject = 'Ordinary WordPress email';
            $ordinary->addAddress('ordinary@example.invalid');
            $GLOBALS['phpmailer'] = $ordinary;
        }
        $before = $GLOBALS['phpmailer'] ?? null;
        $state = $before ? get_object_vars($before) : [];
        $hooks = static function (): array {
            $callbacks = [];
            foreach (['wp_mail','pre_wp_mail','wp_mail_from','wp_mail_from_name','wp_mail_content_type',
                      'wp_mail_charset','wp_mail_embed_args','phpmailer_init','wp_mail_failed','wp_mail_succeeded'] as $name) {
                $callbacks[$name] = $GLOBALS['wp_filter'][$name]->callbacks ?? [];
            }
            return $callbacks;
        };
        $original = $hooks();
        register_shutdown_function(static function () use ($before, $state, $hooks, $original) {
            if (($GLOBALS['phpmailer'] ?? null) !== $before || ($before && get_object_vars($before) !== $state)
                || $hooks() !== $original) {
                throw new RuntimeException('WordPress mail state changed');
            }
        });
    }, PHP_INT_MAX);

    if (in_array(TRIAL_CASE, ['reserve', 'write'], true)) {
        add_filter('query', static function ($sql) {
            if (str_contains($sql, "'yt_news_test_receipts_v1'")
                && (str_starts_with($sql, 'INSERT INTO ') || str_starts_with($sql, 'UPDATE '))) {
                $called = file_get_contents(H_ROOT . '/trial.json') !== '[]';
                if ((TRIAL_CASE === 'write') === $called) { return $sql . ' AND 0=1'; }
            }
            return $sql;
        });
    }
}
