<?php
namespace YTNews;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Owns this increment's schema, readiness and all list persistence.
 * No transport, enrollment, public handler or third-party integration.
 */
final class Foundation
{
    const SCHEMA = 1;
    const STATE = 'yt_news_foundation_state';
    const WIZARD = 'yt_news_first_newsletter_v1';
    const CAP = 'yt_news_manage_audience';
    private $db;
    private $table;

    /** Read the installed plugin header once per request, including after upgrades. */
    public static function build(): string
    {
        static $build = null;
        if ($build === null) {
            $header = get_file_data(dirname(__DIR__) . '/yt-news.php', ['build' => 'Version']);
            $version = $header['build'] ?? '';
            $build = preg_match('/\A[0-9]+\.[0-9]+\.[0-9]+(?:-[a-z]+\.[0-9]+)?\z/', $version) === 1 ? $version : '';
        }
        return $build;
    }

    public static function alpha(): bool
    {
        return preg_match('/-alpha\.[0-9]+\z/', self::build()) === 1;
    }

    public function __construct($db)
    {
        $this->db = $db;
        $this->table = $db->prefix . 'yt_news_lists';
    }

    /** A retired installation has no ordinary reactivation path. */
    public static function retired(): bool
    {
        $state = get_option(self::STATE, []);
        return is_array($state) && ($state['phase'] ?? '') === 'retired';
    }

    public static function activate($network_wide = false): void
    {
        if ($network_wide || is_multisite()) {
            wp_die(esc_html__('YT News M01a supports single-site installations only.', 'yt-news'));
        }
        if (self::retired()) { return; }
        // Preserve existing schema and readiness across deactivation/reactivation.
        $fresh = add_option(self::STATE, ['schema' => 0, 'phase' => 'uninitialized', 'dispatch_inhibited' => true], '', false);
        if ($fresh && add_option(self::WIZARD, ['step'=>'welcome', 'revision'=>wp_generate_uuid4()], '', false)) {
            // Never redirect inside activation, during bulk actions or from the command line.
            if (is_admin() && !wp_doing_ajax() && !(defined('WP_CLI') && WP_CLI)
                && ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && ($_GET['action'] ?? '') === 'activate'
                && ($_GET['plugin'] ?? '') === plugin_basename(dirname(__DIR__) . '/yt-news.php')
                && get_current_user_id()) {
                set_transient('yt_news_welcome_' . get_current_user_id(), 1, 60);
            }
        }
        $role = get_role('administrator');
        if ($role) {
            $role->add_cap(self::CAP);
        }
    }

    public static function deactivate(): void
    {
        if (self::retired()) { return; }
        delete_transient('yt_news_welcome_' . get_current_user_id());
        // Expiry housekeeping is disarmed separately by the plugin deactivation hook.
        $state = get_option(self::STATE, []);
        if (is_array($state)) {
            $state['dispatch_inhibited'] = true;
            update_option(self::STATE, $state, false);
        }
    }

    private function error(string $code, string $message): \WP_Error
    {
        return new \WP_Error($code, $message);
    }

    private function name_valid(): bool
    {
        return strlen($this->table) <= 64 && preg_match('/^[A-Za-z0-9_]+$/D', $this->table) === 1;
    }

    /** Read-only checks. Do not query arbitrary server settings or credentials. */
    public function platform(): array
    {
        global $wp_version;
        $previous = $this->db->suppress_errors(true);
        try {
            $version = (string) $this->db->get_var('SELECT VERSION()');
        } finally {
            $this->db->suppress_errors($previous);
        }
        $maria = stripos($version, 'MariaDB') !== false;
        $parsed = $version;
        if ($maria && strpos($parsed, '5.5.5-') === 0) {
            $parsed = substr($parsed, 6);
        }
        $matched = preg_match('/^(\d+\.\d+\.\d+)/', $parsed, $matches);
        $numeric = $matched ? $matches[1] : '0.0.0';
        $db_ok = $matched && version_compare($numeric, $maria ? '10.11.0' : '8.0.0', '>=');
        // 8.0 is a candidate floor under the approved compatibility adjustment,
        // not an assertion that every 8.0 installation is qualified.
        $checks = [
            'wordpress' => [__('WordPress', 'yt-news'), (string) $wp_version, version_compare((string) $wp_version, '7.0', '>=')],
            'php' => [__('PHP', 'yt-news'), PHP_VERSION, version_compare(PHP_VERSION, '8.3', '>=')],
            'database' => [__('Database server', 'yt-news'), $version ?: __('Unavailable', 'yt-news'), (bool) $db_ok],
            'mysqli' => [__('mysqli extension', 'yt-news'), extension_loaded('mysqli') ? __('Available', 'yt-news') : __('Missing', 'yt-news'), extension_loaded('mysqli')],
            'single_site' => [__('Single site', 'yt-news'), is_multisite() ? __('Multisite', 'yt-news') : __('Single site', 'yt-news'), !is_multisite()],
            'prefix' => [__('Plugin table namespace', 'yt-news'), $this->name_valid() ? __('Valid', 'yt-news') : __('Invalid', 'yt-news'), $this->name_valid()],
        ];
        return $checks;
    }

    private function platform_ok(): bool
    {
        foreach ($this->platform() as $check) {
            if (!$check[2]) {
                return false;
            }
        }
        return true;
    }

    private function state(): array
    {
        $state = get_option(self::STATE, []);
        return is_array($state) ? $state : [];
    }

    private function save_state(string $phase, int $schema, string $reason = ''): bool
    {
        $expected = ['schema' => $schema, 'phase' => $phase, 'dispatch_inhibited' => true, 'reason' => $reason];
        update_option(self::STATE, $expected, false);
        return $this->state() === $expected;
    }

    private function engine()
    {
        return $this->db->get_var($this->db->prepare(
            'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
            $this->table
        ));
    }

    /** Validate our exact initial table shape; no silent repair of unfamiliar installations. */
    private function verified_schema(): bool
    {
        if (!$this->name_valid() || strcasecmp((string) $this->engine(), 'InnoDB') !== 0) {
            return false;
        }
        $collation = $this->db->get_var($this->db->prepare('SELECT TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $this->table));
        if ($collation !== 'utf8mb4_bin') {
            return false;
        }
        $columns = $this->db->get_results('SHOW COLUMNS FROM `' . $this->table . '`', ARRAY_A);
        if (!is_array($columns)) {
            return false;
        }
        $expected = [
            'id' => '/^bigint(?:\(\d+\))? unsigned$/',
            'request_key' => '/^char\(36\)$/',
            'title' => '/^varchar\(191\)$/',
            'description' => '/^text$/',
            'status' => '/^varchar\(16\)$/',
            'purpose_version' => '/^int(?:\(\d+\))? unsigned$/',
            'created_at' => '/^datetime$/',
            'updated_at' => '/^datetime$/',
        ];
        if (count($columns) !== count($expected)) {
            return false;
        }
        foreach ($columns as $column) {
            $field = $column['Field'] ?? '';
            if (!isset($expected[$field]) || preg_match($expected[$field], (string) ($column['Type'] ?? '')) !== 1 || ($column['Null'] ?? '') !== 'NO') {
                return false;
            }
            if ($field === 'id' && stripos((string) ($column['Extra'] ?? ''), 'auto_increment') === false) {
                return false;
            }
        }
        $indexes = $this->db->get_results('SHOW INDEX FROM `' . $this->table . '`', ARRAY_A);
        if (!is_array($indexes)) {
            return false;
        }
        $keys = [];
        foreach ($indexes as $index) {
            $keys[$index['Key_name']][] = [$index['Column_name'], (int) $index['Non_unique'], (int) $index['Seq_in_index'], $index['Sub_part']];
        }
        return ($keys['PRIMARY'] ?? []) === [['id', 0, 1, null]]
            && ($keys['request_key'] ?? []) === [['request_key', 0, 1, null]];
    }

    public function readiness(): array
    {
        $state = $this->state();
        $phase = $state['phase'] ?? 'uninitialized';
        $version = (int) ($state['schema'] ?? 0);
        if (!$this->platform_ok()) {
            return ['ready' => false, 'phase' => 'blocked', 'schema' => $version, 'reason' => 'platform'];
        }
        if ($version !== self::SCHEMA || $phase !== 'ready' || ($state['dispatch_inhibited'] ?? false) !== true) {
            return ['ready' => false, 'phase' => $phase, 'schema' => $version, 'reason' => (string) ($state['reason'] ?? '')];
        }
        $previous = $this->db->suppress_errors(true);
        try {
            $valid = $this->verified_schema();
        } finally {
            $this->db->suppress_errors($previous);
        }
        return ['ready' => $valid, 'phase' => $valid ? 'ready' : 'blocked', 'schema' => $version, 'reason' => $valid ? '' : 'schema'];
    }

    /** Explicit administrator command, protected by a connection-scoped migration lock. */
    public function initialize()
    {
        if (self::retired()) {
            return $this->error('retired', __('YT News is retired. Initialization is disabled.', 'yt-news'));
        }
        if (!Access::can(Access::SETUP)) {
            return $this->error('permission', __('Permission denied.', 'yt-news'));
        }
        if (!$this->platform_ok()) {
            return $this->error('platform', __('Platform requirements are not met.', 'yt-news'));
        }
        $previous = $this->db->suppress_errors(true);
        $lock = 'ytnews_' . substr(hash('sha256', DB_NAME . ':' . $this->table), 0, 48);
        $locked = false;
        try {
            $locked = (string) $this->db->get_var($this->db->prepare('SELECT GET_LOCK(%s, 0)', $lock)) === '1';
            if (!$locked) {
                return $this->error('lock', __('Initialization lock unavailable. No changes were made.', 'yt-news'));
            }
            $state = $this->state();
            $version = (int) ($state['schema'] ?? 0);
            if ($version > self::SCHEMA || ($version !== 0 && $version !== self::SCHEMA)) {
                return $this->error('schema_version', __('Unknown schema version; initialization blocked.', 'yt-news'));
            }
            if ($version === self::SCHEMA && ($state['phase'] ?? '') === 'ready') {
                return $this->verified_schema() ? true : $this->error('schema', __('Existing schema failed verification. No repair attempted.', 'yt-news'));
            }
            if (($state['reason'] ?? '') === 'existing_table' || ($state['reason'] ?? '') === 'transaction_rollback') {
                return $this->error('recovery', __('Recovery review required; no retry attempted.', 'yt-news'));
            }
            if (!$this->save_state('initializing', $version)) {
                return $this->error('state', __('Could not persist migration state.', 'yt-news'));
            }
            $engine = $this->engine();
            if ($engine !== null && ($state['phase'] ?? 'uninitialized') === 'uninitialized') {
                // Do not silently adopt a pre-existing, unregistered table.
                return $this->blocked($version, 'existing_table');
            }
            if ($engine === null && $this->db->last_error === '') {
                $sql = 'CREATE TABLE `' . $this->table . '` (
                    id bigint unsigned NOT NULL AUTO_INCREMENT,
                    request_key char(36) NOT NULL,
                    title varchar(191) NOT NULL,
                    description text NOT NULL,
                    status varchar(16) NOT NULL,
                    purpose_version int unsigned NOT NULL,
                    created_at datetime NOT NULL,
                    updated_at datetime NOT NULL,
                    PRIMARY KEY (id),
                    UNIQUE KEY request_key (request_key)
                ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_bin';
                if ($this->db->query($sql) === false) {
                    return $this->blocked($version, 'create');
                }
            }
            if (!$this->verified_schema()) {
                return $this->blocked($version, 'schema');
            }
            // A real write-and-rollback on the plugin-owned InnoDB table verifies
            // transaction behaviour. No synthetic row is deliberately committed.
            $probe = wp_generate_uuid4();
            $now = gmdate('Y-m-d H:i:s');
            if ($this->db->query('START TRANSACTION') === false) {
                return $this->blocked($version, 'transaction_start');
            }
            try {
                $inserted = $this->db->insert($this->table, [
                    'request_key' => $probe, 'title' => 'YT News rollback probe',
                    'description' => '', 'status' => 'probe', 'purpose_version' => 0,
                    'created_at' => $now, 'updated_at' => $now,
                ], ['%s', '%s', '%s', '%s', '%d', '%s', '%s']);
                $visible = $this->db->get_var($this->db->prepare(
                    'SELECT COUNT(*) FROM `' . $this->table . '` WHERE request_key = %s', $probe
                ));
            } finally {
                $rolled_back = $this->db->query('ROLLBACK') !== false;
            }
            $remaining = $this->db->get_var($this->db->prepare(
                'SELECT COUNT(*) FROM `' . $this->table . '` WHERE request_key = %s', $probe
            ));
            // Any leftover probe from a previously interrupted initialization also blocks.
            $probes = $this->db->get_var('SELECT COUNT(*) FROM `' . $this->table . '` WHERE status = \'probe\'');
            if ($inserted !== 1 || (string) $visible !== '1' || !$rolled_back || (string) $remaining !== '0' || (string) $probes !== '0') {
                return $this->blocked($version, 'transaction_rollback');
            }
            if (!$this->save_state('ready', self::SCHEMA)) {
                return $this->blocked($version, 'state');
            }
            return true;
        } finally {
            if ($locked) {
                $this->db->get_var($this->db->prepare('SELECT RELEASE_LOCK(%s)', $lock));
            }
            $this->db->suppress_errors($previous);
        }
    }

    private function blocked(int $version, string $reason): \WP_Error
    {
        $this->save_state('blocked', $version, $reason);
        return $this->error('initialization', __('Initialization failed a readiness check; audience actions remain disabled.', 'yt-news'));
    }

    private function can_manage(): bool
    {
        return current_user_can(self::CAP) && $this->readiness()['ready'];
    }

    /** Count every active list, including records beyond the first page. */
    public function activeListCount(bool $with_notice = false): ?int
    {
        if (!$this->can_manage()) { return null; }
        $previous = $this->db->suppress_errors(true);
        try {
            $sql = 'SELECT COUNT(*) FROM %i WHERE status=%s' . ($with_notice ? ' AND purpose_version > 0' : '');
            $count = $this->db->get_var($this->db->prepare($sql, $this->table, 'active'));
            return $this->db->last_error === '' && ctype_digit((string)$count) ? (int)$count : null;
        } finally {
            $this->db->suppress_errors($previous);
        }
    }

    public function lists()
    {
        if (!$this->can_manage()) {
            return $this->error('not_ready', __('Audience storage not ready or permission denied.', 'yt-news'));
        }
        $previous = $this->db->suppress_errors(true);
        try {
            $rows = $this->db->get_results('SELECT id,title,description,status,purpose_version,created_at FROM `' . $this->table . '` ORDER BY id DESC LIMIT 100', ARRAY_A);
            return is_array($rows) && $this->db->last_error === '' ? $rows : $this->error('read', __('Lists could not be read.', 'yt-news'));
        } finally {
            $this->db->suppress_errors($previous);
        }
    }

    public function list_text(string $title,string $description)
    {
        // A form textarea can arrive with CRLF on one browser and LF on another.
        // Normalize only whitespace at the boundaries and the newline convention;
        // validate text directly rather than compare against filterable sanitizers.
        $title = trim($title, " \t\r\n");
        $description = trim(str_replace(["\r\n", "\r"], "\n", $description), " \t\n");
        if ($title === '') {
            return $this->error('title_required', __('Enter a mailing-list title.', 'yt-news'));
        }
        if (strlen($title) > 191 || strlen($description) > 2000) {
            return $this->error('text_length', __('Title or description exceeds the byte limit.', 'yt-news'));
        }
        if (preg_match('//u', $title) !== 1 || preg_match('//u', $description) !== 1 ||
            preg_match('/[\x00-\x1f\x7f]/', $title) || preg_match('/[\x00-\x08\x0b-\x1f\x7f]/', $description) ||
            strpbrk($title . $description, '<>') !== false) {
            return $this->error('invalid_text', __('Use valid plain text without markup or control characters.', 'yt-news'));
        }
        return [$title,$description];
    }

    /** Snapshot identifier for edits; not an authorization credential. */
    public static function list_revision(array $row): string
    {
        return hash('sha256',serialize([(string)$row['id'],$row['title'],$row['description'],$row['status'],(string)$row['purpose_version'],$row['updated_at']]));
    }

    public function list_detail(int $id)
    {
        if(!$this->can_manage()||$id<1){return $this->error('not_ready',__('Audience storage not ready or permission denied.','yt-news'));}
        $p=$this->db->suppress_errors(true);
        try{
            $row=$this->db->get_row($this->db->prepare('SELECT id,title,description,status,purpose_version,updated_at FROM `'.$this->table.'` WHERE id=%d',$id),ARRAY_A);
            return is_array($row)&&$this->db->last_error===''?$row:$this->error('list_missing',__('Mailing list unavailable.','yt-news'));
        }finally{$this->db->suppress_errors($p);}
    }

    /** Administrative labels only. Consent-purpose changes remain a separate versioned operation. */
    public function edit_list(int $id,string $title,string $description,string $revision,bool $ack)
    {
        if(!$this->can_manage()||$id<1){return $this->error('not_ready',__('Audience storage not ready or permission denied.','yt-news'));}
        if(!$ack||!preg_match('/^[a-f0-9]{64}$/D',$revision)){return $this->error('list_edit_confirm',__('Confirm the edit is administrative only and reload the form if necessary.','yt-news'));}
        $text=$this->list_text($title,$description);
        if(is_wp_error($text)){return $text;}
        [$title,$description]=$text;
        $p=$this->db->suppress_errors(true);$started=false;$done=false;
        try{
            if($this->db->query('START TRANSACTION')===false){return $this->error('list_edit_failed',__('List edit failed.','yt-news'));}$started=true;
            $row=$this->db->get_row($this->db->prepare('SELECT id,title,description,status,purpose_version,updated_at FROM `'.$this->table.'` WHERE id=%d FOR UPDATE',$id),ARRAY_A);
            if(!is_array($row)||$this->db->last_error!==''||$row['status']!=='active'){return $this->error('list_missing',__('Active mailing list unavailable.','yt-news'));}
            if(!hash_equals(self::list_revision($row),$revision)){return $this->error('list_edit_stale',__('The list changed after you opened the editor. Review its current values.','yt-news'));}
            if($row['title']!==$title||$row['description']!==$description){
                if($this->db->update($this->table,['title'=>$title,'description'=>$description,'updated_at'=>gmdate('Y-m-d H:i:s')],['id'=>$id,'status'=>'active'],['%s','%s','%s'],['%d','%s'])!==1){return $this->error('list_edit_failed',__('List edit failed.','yt-news'));}
            }
            $done=$this->db->query('COMMIT')!==false;
            return $done?true:$this->error('list_edit_uncertain',__('Result uncertain. Review the current list before retrying.','yt-news'));
        }finally{if($started&&!$done){$this->db->query('ROLLBACK');}$this->db->suppress_errors($p);}
    }

    public static function valid_request_key(string $key): bool
    {
        return preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/D', $key) === 1;
    }

    public function list_notices(): PurposeImport
    {
        return new PurposeImport($this->db, new Subscribers($this->db, $this));
    }

    public function create_list(string $title, string $description, string $request_key)
    {
        if (!$this->can_manage()) {
            return $this->error('not_ready', __('Audience storage not ready or permission denied.', 'yt-news'));
        }
        $text=$this->list_text($title,$description);
        if(is_wp_error($text)){return $text;}
        [$title,$description]=$text;
        $request_key = strtolower($request_key);
        if (!self::valid_request_key($request_key)) {
            return $this->error('invalid_request', __('Request identifier is missing or invalid; reload the form.', 'yt-news'));
        }
        $now = gmdate('Y-m-d H:i:s');
        $previous = $this->db->suppress_errors(true);
        try {
            $result = $this->db->insert($this->table, [
                'request_key' => $request_key, 'title' => $title, 'description' => $description,
                'status' => 'active', 'purpose_version' => 0,
                'created_at' => $now, 'updated_at' => $now,
            ], ['%s', '%s', '%s', '%s', '%d', '%s', '%s']);
            if ($result === 1) {
                return true;
            }
            // Capture the failure category before the replay lookup replaces last_error.
            // Never disclose raw SQL, database errors, field values or credentials.
            $write_error = (string) $this->db->last_error;
            // Unique request key means a replay cannot create another list.
            $existing = $this->db->get_row($this->db->prepare(
                'SELECT title,description FROM `' . $this->table . '` WHERE request_key = %s', $request_key
            ), ARRAY_A);
            if (is_array($existing) && $existing['title'] === $title && $existing['description'] === $description) {
                return true;
            }
            if (is_array($existing)) {
                return $this->error('request_conflict', __('This request was already used with different values; reload the form.', 'yt-news'));
            }
            $kind = 'write';
            if (preg_match('/denied|not allowed|permission/i', $write_error)) {
                $kind = 'write_permission';
            } elseif (preg_match('/unknown column|doesn.t exist|no such table/i', $write_error)) {
                $kind = 'write_schema';
            } elseif (preg_match('/character|collation|incorrect string|data too long/i', $write_error)) {
                $kind = 'write_encoding';
            } elseif (preg_match('/duplicate|constraint/i', $write_error)) {
                $kind = 'write_constraint';
            }
            return $this->error($kind, __('List could not be created; nothing was retried.', 'yt-news'));
        } finally {
            $this->db->suppress_errors($previous);
        }
    }

    public function archive_list(int $id)
    {
        if (!$this->can_manage() || $id < 1) {
            return $this->error('not_ready', __('Invalid action or permission denied.', 'yt-news'));
        }
        $previous = $this->db->suppress_errors(true);
        try {
            $changed = $this->db->update($this->table, ['status' => 'archived', 'updated_at' => gmdate('Y-m-d H:i:s')], ['id' => $id, 'status' => 'active'], ['%s', '%s'], ['%d', '%s']);
            if ($changed === 1) {
                return true;
            }
            $status = $this->db->get_var($this->db->prepare('SELECT status FROM `' . $this->table . '` WHERE id = %d', $id));
            return $changed === 0 && $status === 'archived' ? true : $this->error('archive', __('List could not be archived.', 'yt-news'));
        } finally {
            $this->db->suppress_errors($previous);
        }
    }
}

