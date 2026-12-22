<?php
declare(strict_types=1);
namespace YTNews;
if (!defined('ABSPATH')) { exit; }

/** Manifest at zero, up to 1,000 readers, then two reserved event ranges. No mailbox or message data. */
final class NewsletterQueueStorage
{
    public const STATE = 'yt_news_newsletter_queue_schema';
    private const READY = ['version'=>1, 'phase'=>'ready'];
    private readonly string $table;

    public function __construct(private $db)
    {
        $this->table = $db->prefix . 'yt_news_newsletter_queue';
    }

    public function table(): string { return $this->table; }

    private function validName(): bool
    {
        return preg_match('/\A[A-Za-z0-9_]{1,64}\z/', $this->table) === 1;
    }

    private function meta(): ?array
    {
        return $this->db->get_row($this->db->prepare(
            'SELECT ENGINE,TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',
            $this->table
        ), ARRAY_A);
    }

    private function verified(): bool
    {
        $meta = $this->meta();
        if (!$meta || $this->db->last_error !== '' || strcasecmp((string) $meta['ENGINE'], 'InnoDB') !== 0
            || $meta['TABLE_COLLATION'] !== 'utf8mb4_bin') { return false; }
        $expected = [
            'campaign_id'=>'char\(36\)', 'ordinal'=>'smallint(?:\(\d+\))? unsigned',
            'state'=>'varchar\(12\)', 'scope_mask'=>'smallint(?:\(\d+\))? unsigned',
            'checked_at'=>'datetime', 'seal'=>'char\(64\)',
        ];
        $columns = $this->db->get_results('SHOW FULL COLUMNS FROM `' . $this->table . '`', ARRAY_A);
        if (!is_array($columns) || $this->db->last_error !== '' || array_column($columns, 'Field') !== array_keys($expected)) { return false; }
        foreach ($columns as $column) {
            $field = $column['Field'];
            $collation = in_array($field, ['ordinal','scope_mask','checked_at'], true) ? null : 'utf8mb4_bin';
            if (!preg_match('/\A' . $expected[$field] . '\z/', $column['Type']) || $column['Null'] !== 'NO'
                || $column['Default'] !== null || $column['Extra'] !== '' || $column['Collation'] !== $collation) { return false; }
        }
        $indexes = $this->db->get_results('SHOW INDEX FROM `' . $this->table . '`', ARRAY_A);
        if (!is_array($indexes) || count($indexes) !== 2 || $this->db->last_error !== '') { return false; }
        $key = [];
        foreach ($indexes as $index) {
            if ($index['Key_name'] !== 'PRIMARY' || (int) $index['Non_unique'] !== 0 || $index['Sub_part'] !== null
                || $index['Index_type'] !== 'BTREE' || $index['Collation'] !== 'A'
                || ($index['Visible'] ?? 'YES') !== 'YES' || ($index['Ignored'] ?? 'NO') !== 'NO') { return false; }
            $key[(int) $index['Seq_in_index']] = $index['Column_name'];
        }
        ksort($key, SORT_NUMERIC);
        return $key === [1=>'campaign_id', 2=>'ordinal'] && Retirement::safe_table($this->db, $this->table);
    }

    public function absent(): bool
    {
        return $this->validName() && get_option(self::STATE, false) === false
            && $this->meta() === null && $this->db->last_error === '';
    }

    public function ready(): bool
    {
        if (!$this->validName() || get_option(self::STATE, false) !== self::READY) { return false; }
        $old = $this->db->suppress_errors(true);
        try { return $this->verified(); }
        finally { $this->db->suppress_errors($old); }
    }

    /** After locking the queue range, confirm its write safety for this transaction.
     * Full column and index inspection runs at admission and at the batch boundaries.
     */
    public function writable(): bool
    {
        if (!$this->validName() || get_option(self::STATE,false)!==self::READY) { return false; }
        $db=$this->db;
        $safe=$db->get_var($db->prepare(
            "SELECT COUNT(*) FROM information_schema.TABLES
             WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s AND ENGINE='InnoDB' AND TABLE_COLLATION='utf8mb4_bin'
             AND NOT EXISTS (SELECT 1 FROM information_schema.TRIGGERS
                 WHERE TRIGGER_SCHEMA=DATABASE() AND EVENT_OBJECT_TABLE=%s)
             AND NOT EXISTS (SELECT 1 FROM information_schema.KEY_COLUMN_USAGE
                 WHERE (TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s AND REFERENCED_TABLE_NAME IS NOT NULL)
                    OR (REFERENCED_TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_NAME=%s))",
            $this->table,$this->table,$this->table,$this->table));
        return $db->last_error==='' && (string)$safe==='1';
    }

    private function ownsLock(string $session, string $lock): bool
    {
        return (string) $this->db->get_var($this->db->prepare(
            'SELECT IS_USED_LOCK(%s)=CONNECTION_ID() AND ' . Retirement::session_condition($session), $lock
        )) === '1' && $this->db->last_error === '';
    }

    public function initialize(): bool
    {
        if (!$this->validName() || !Access::can(Access::SETUP) || !NewsletterApprovals::allowed()
            || !RestoreGuard::open($this->db)) { return false; }
        $old = $this->db->suppress_errors(true);
        $lock = 'ytnews_news_queue_' . substr(hash('sha256', DB_NAME . ':' . $this->table), 0, 44);
        $locked = false;
        try {
            $session = (string) $this->db->get_var('SELECT CONNECTION_ID()');
            if (!preg_match('/\A[1-9][0-9]{0,19}\z/', $session)) { return false; }
            $locked = (string) $this->db->get_var($this->db->prepare('SELECT GET_LOCK(%s,0)', $lock)) === '1';
            if (!$locked || !$this->ownsLock($session, $lock)) { return false; }
            if ($this->ready()) { return true; }
            // Leave any existing, interrupted or unknown schema untouched.
            if (!$this->absent() || !$this->ownsLock($session, $lock)) { return false; }
            $initial = ['version'=>0, 'phase'=>'initializing'];
            if (!add_option(self::STATE, $initial, '', false) || get_option(self::STATE, false) !== $initial
                || !$this->ownsLock($session, $lock)) { return false; }
            $sql = 'CREATE TABLE `' . $this->table . '` (
                campaign_id char(36) NOT NULL, ordinal smallint unsigned NOT NULL,
                state varchar(12) NOT NULL, scope_mask smallint unsigned NOT NULL,
                checked_at datetime NOT NULL, seal char(64) NOT NULL,
                PRIMARY KEY (campaign_id,ordinal)
            ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_bin';
            if ($this->db->query($sql) === false || !$this->verified() || $this->db->query('START TRANSACTION') === false) { return false; }
            try {
                $inserted = $this->db->query($this->db->prepare(
                    'INSERT INTO %i (campaign_id,ordinal,state,scope_mask,checked_at,seal)
                     SELECT %s,0,%s,0,%s,%s WHERE ' . Retirement::session_condition($session),
                    $this->table, wp_generate_uuid4(), 'paused', gmdate('Y-m-d H:i:s'), str_repeat('0', 64)
                ));
            } finally {
                $rolled = $this->db->query('ROLLBACK') !== false;
            }
            if ($inserted !== 1 || !$rolled || (string) $this->db->get_var('SELECT COUNT(*) FROM `' . $this->table . '`') !== '0'
                || $this->db->last_error !== '' || !$this->ownsLock($session, $lock)) { return false; }
            update_option(self::STATE, self::READY, false);
            return $this->ready() && $this->ownsLock($session, $lock);
        } finally {
            if ($locked) { $this->db->get_var($this->db->prepare('SELECT RELEASE_LOCK(%s)', $lock)); }
            $this->db->suppress_errors($old);
        }
    }
}
