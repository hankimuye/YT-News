<?php
// The harness provides a disposable site with all network and native mail transports disabled.
if (PHP_SAPI !== 'cli' || !defined('H_ROOT') || !defined('H_PHASE') || getenv('YT_NEWS_DISPOSABLE') !== 'yes'
    || function_exists('mail') || function_exists('stream_socket_client') || function_exists('fsockopen')
    || function_exists('pfsockopen') || function_exists('socket_connect') || function_exists('curl_exec')
    || ini_get('sendmail_path') !== '/bin/false' || ini_get('allow_url_fopen')) { exit(126); }
$guards = $GLOBALS['wp_filter']['pre_wp_mail']->callbacks ?? [];
$guard = array_values($guards[-999] ?? [])[0]['function'] ?? null;
if (array_keys($guards) !== [-999] || count($guards[-999]) !== 1 || !$guard instanceof Closure
    || (new ReflectionFunction($guard))->getFileName() !== H_ROOT . '/wp-content/mu-plugins/guard.php'
    || !remove_filter('pre_wp_mail', $guard, -999)) { exit(126); }

// The public WP Mail SMTP configuration API owns all mail settings for this route.
define('WPMS_ON', true);
define('WPMS_MAILER', 'smtp');
define('WPMS_SET_RETURN_PATH', true);
define('WPMS_MAIL_FROM', 'garden@example.org');
define('WPMS_MAIL_FROM_FORCE', true);
define('WPMS_MAIL_FROM_NAME', 'Sample Garden');
define('WPMS_MAIL_FROM_NAME_FORCE', true);
define('WPMS_SMTP_HOST', 'smtp.example.org');
define('WPMS_SMTP_PORT', 587);
define('WPMS_SSL', 'tls');
define('WPMS_SMTP_AUTH', true);
define('WPMS_SMTP_USER', 'offline-user');
define('WPMS_SMTP_PASS', 'offline-password');

// Only swap the SMTP socket implementation, after the real plugin prepared its MIME message.
add_action('wp_mail_smtp_mailcatcher_smtp_send_before', static function ($mailer) {
    if (H_PHASE !== 'post' || $_SERVER['REQUEST_METHOD'] !== 'POST'
        || !$mailer instanceof \WPMailSMTP\MailCatcherV6 || $mailer->Mailer !== 'smtp'
        || $mailer->SMTPSecure !== WPMS_SSL || !$mailer->SMTPAuth) { exit(126); }
    $mailer->setSMTPInstance(new class extends \PHPMailer\PHPMailer\SMTP {
        private bool $active = false;
        private bool $tls = false;
        private bool $authenticated = false;
        private string $sender = '';
        private array $recipients = [];
        public function connect($host, $port = null, $timeout = 30, $options = [])
        {
            $this->tls = WPMS_SSL === 'ssl';
            $expected = ($this->tls ? 'ssl://' : '') . WPMS_SMTP_HOST;
            if ($host !== $expected || (int)$port !== WPMS_SMTP_PORT || $this->active) { exit(126); }
            return $this->active = true;
        }
        public function connected() { return $this->active; }
        public function hello($host = '') { return true; }
        public function startTLS() { return $this->tls = true; }
        public function authenticate($username, $password, $authtype = null, $OAuth = null)
        {
            if (!$this->tls || $username !== WPMS_SMTP_USER || $password !== WPMS_SMTP_PASS) { exit(126); }
            return $this->authenticated = true;
        }
        public function mail($from)
        {
            if (!$this->authenticated || $this->sender !== '') { exit(126); }
            $this->sender = $from;
            return true;
        }
        public function recipient($address, $dsn = '') { $this->recipients[] = $address; return true; }
        public function data($msg_data)
        {
            $out = H_ROOT . '/wpms.jsonl';
            $record = ['from'=>$this->sender,'to'=>$this->recipients,'wire'=>$msg_data];
            if (is_link($out) || !file_put_contents($out, json_encode($record, JSON_THROW_ON_ERROR) . "\n", FILE_APPEND | LOCK_EX)) {
                exit(126);
            }
            return !defined('FIXTURE_REJECT');
        }
        public function quit($close_on_error = true) { $this->close(); return true; }
        public function close() { $this->active = false; }
    });
});

// Record the ordinary WordPress mailer before the administrative request.
if (H_PHASE === 'post') {
    add_action('admin_init', static function () {
        $mailer = $GLOBALS['phpmailer'];
        $state = get_object_vars($mailer);
        $validator = $mailer::$validator;
        register_shutdown_function(static function () use ($mailer, $state, $validator) {
            if (($GLOBALS['phpmailer'] ?? null) !== $mailer || $state !== get_object_vars($mailer)
                || $validator !== $mailer::$validator) {
                throw new RuntimeException('WP Mail SMTP mailer changed');
            }
        });
    }, PHP_INT_MAX);
}
