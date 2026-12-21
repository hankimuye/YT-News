<?php
// The installed plugins own the mail setup. Native mail and all external transports are disabled.
if (PHP_SAPI !== 'cli' || !defined('H_ROOT') || !defined('H_PHASE') || getenv('YT_NEWS_DISPOSABLE') !== 'yes'
    || function_exists('mail') || function_exists('stream_socket_client') || function_exists('fsockopen')
    || function_exists('pfsockopen') || function_exists('socket_connect') || function_exists('curl_exec')
    || ini_get('sendmail_path') !== '/bin/false' || ini_get('allow_url_fopen')) { exit(126); }
$guards = $GLOBALS['wp_filter']['pre_wp_mail']->callbacks ?? [];
$guard = array_values($guards[-999] ?? [])[0]['function'] ?? null;
if (array_keys($guards) !== [-999] || count($guards[-999]) !== 1 || !$guard instanceof Closure
    || (new ReflectionFunction($guard))->getFileName() !== H_ROOT . '/wp-content/mu-plugins/guard.php'
    || !remove_filter('pre_wp_mail', $guard, -999)) { exit(126); }

// Public configuration interfaces of Simple SMTP and Simple SMTP Mailer. Activate one at a time.
define('SMTP_HOST', file_exists(H_ROOT . '/changed-host') ? 'changed.example.org' : 'smtp.example.org');
define('SMTP_PORT', 587);
define('SMTP_USER', 'offline-user');
define('SMTP_PASS', 'offline-password');
define('SMTP_AUTH', true);
define('SMTP_SEC', 'tls');
define('SSMTP_MAILER', [
    'host'=>SMTP_HOST, 'port'=>SMTP_PORT, 'username'=>SMTP_USER, 'password'=>SMTP_PASS, 'security'=>SMTP_SEC,
]);

// Install a recorder below PHPMailer after the active plugin configured its transport.
add_action('phpmailer_init', static function ($mailer) {
    require_once ABSPATH . WPINC . '/PHPMailer/SMTP.php';
    $mailer->setSMTPInstance(new class extends \PHPMailer\PHPMailer\SMTP {
        private bool $active = false;
        private bool $secured = false;
        private bool $authorized = false;
        private string $sender = '';
        private array $recipients = [];
        public function connect($host, $port = null, $timeout = 30, $options = [])
        {
            if (H_PHASE !== 'post' || ($_POST['step'] ?? '') !== 'confirm' || ($_POST['approve'] ?? '') !== '1'
                || $host !== 'smtp.example.org' || (int)$port !== 587 || $this->active) { exit(125); }
            return $this->active = true;
        }
        public function connected() { return $this->active; }
        public function hello($host = '') { return true; }
        public function startTLS() { return $this->secured = true; }
        public function authenticate($username, $password, $authtype = null, $OAuth = null)
        {
            if (!$this->secured || $username !== 'offline-user' || $password !== 'offline-password') { exit(125); }
            return $this->authorized = true;
        }
        public function mail($from)
        {
            if (!$this->authorized || $this->sender !== '') { exit(125); }
            $this->sender = $from;
            return true;
        }
        public function recipient($address, $dsn = '') { $this->recipients[] = $address; return true; }
        public function data($msg_data)
        {
            $file = H_ROOT . '/other-mail.jsonl';
            $record = ['from'=>$this->sender, 'to'=>$this->recipients, 'wire'=>$msg_data];
            if (is_link($file) || !file_put_contents($file, json_encode($record, JSON_THROW_ON_ERROR) . "\n", FILE_APPEND | LOCK_EX)) {
                exit(125);
            }
            return true;
        }
        public function quit($close_on_error = true) { $this->close(); return true; }
        public function close() { $this->active = false; }
    });
}, 90);
