<?php
declare(strict_types=1);
namespace YTNews;
if (!defined('ABSPATH')) { exit; }

/** Explicit, site-local storage for the simulated queue's append-only journal. */
final class RehearsalStorage
{
    public const STATE = 'yt_news_rehearsal_queue_schema';
    private const READY = ['version'=>1, 'phase'=>'ready'];
    private readonly string $table;

    public function __construct(private $db)
    {
        $this->table = $db->prefix . 'yt_news_rehearsal_queue';
    }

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
            'campaign_id'=>'char\(36\)', 'generation'=>'int(?:\(\d+\))? unsigned', 'request_id'=>'char\(36\)',
            'actor_id'=>'bigint(?:\(\d+\))? unsigned', 'action'=>'varchar\(12\)', 'occurred_at'=>'datetime',
            'units'=>'int(?:\(\d+\))? unsigned', 'digest'=>'char\(64\)', 'payload'=>'longtext',
        ];
        $columns = $this->db->get_results('SHOW FULL COLUMNS FROM `' . $this->table . '`', ARRAY_A);
        if (!is_array($columns) || $this->db->last_error !== '' || array_column($columns, 'Field') !== array_keys($expected)) { return false; }
        foreach ($columns as $column) {
            $field = $column['Field'];
            $collation = in_array($field, ['generation','actor_id','occurred_at','units'], true) ? null : 'utf8mb4_bin';
            if (!preg_match('/\A' . $expected[$field] . '\z/', $column['Type']) || $column['Null'] !== 'NO'
                || $column['Default'] !== null || $column['Extra'] !== '' || $column['Collation'] !== $collation) { return false; }
        }
        $indexes = $this->db->get_results('SHOW INDEX FROM `' . $this->table . '`', ARRAY_A);
        if (!is_array($indexes) || count($indexes) !== 5 || $this->db->last_error !== '') { return false; }
        $keys = [];
        foreach ($indexes as $index) {
            if ($index['Sub_part'] !== null || $index['Index_type'] !== 'BTREE' || $index['Collation'] !== 'A'
                || ($index['Visible'] ?? 'YES') !== 'YES' || ($index['Ignored'] ?? 'NO') !== 'NO') { return false; }
            $keys[$index['Key_name']][(int) $index['Seq_in_index']] = [$index['Column_name'], (int) $index['Non_unique']];
        }
        foreach ($keys as &$key) { ksort($key, SORT_NUMERIC); }
        unset($key);
        ksort($keys, SORT_STRING);
        return $keys === [
            'PRIMARY'=>[1=>['campaign_id',0], 2=>['generation',0]],
            'budget'=>[1=>['occurred_at',1], 2=>['units',1]],
            'request_id'=>[1=>['request_id',0]],
        ] && Retirement::safe_table($this->db, $this->table);
    }

    /** A newsletter test is also available on sites that have never initialized campaigns. */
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

    private function ownsLock(string $session, string $lock): bool
    {
        return (string) $this->db->get_var($this->db->prepare(
            'SELECT IS_USED_LOCK(%s)=CONNECTION_ID() AND ' . Retirement::session_condition($session), $lock
        )) === '1' && $this->db->last_error === '';
    }

    public function initialize(): bool
    {
        if (!$this->validName() || !Access::can(Access::SETUP) || !CampaignApprovals::allowed()) { return false; }
        $old = $this->db->suppress_errors(true);
        $lock = 'ytnews_queue_' . substr(hash('sha256', DB_NAME . ':' . $this->table), 0, 44);
        $locked = false;
        try {
            $session = (string) $this->db->get_var('SELECT CONNECTION_ID()');
            if (!preg_match('/\A[1-9][0-9]{0,19}\z/', $session)) { return false; }
            $locked = (string) $this->db->get_var($this->db->prepare('SELECT GET_LOCK(%s,0)', $lock)) === '1';
            if (!$locked || !$this->ownsLock($session, $lock)) { return false; }
            if ($this->ready()) { return true; }
            // Leave any existing, interrupted or unknown schema untouched.
            if (get_option(self::STATE, false) !== false || $this->meta() !== null || $this->db->last_error !== ''
                || !$this->ownsLock($session, $lock)) { return false; }
            $initial = ['version'=>0, 'phase'=>'initializing'];
            if (!add_option(self::STATE, $initial, '', false) || get_option(self::STATE, false) !== $initial
                || !$this->ownsLock($session, $lock)) { return false; }
            $sql = 'CREATE TABLE `' . $this->table . '` (
                campaign_id char(36) NOT NULL, generation int unsigned NOT NULL, request_id char(36) NOT NULL,
                actor_id bigint unsigned NOT NULL, action varchar(12) NOT NULL, occurred_at datetime NOT NULL,
                units int unsigned NOT NULL, digest char(64) NOT NULL, payload longtext NOT NULL,
                PRIMARY KEY (campaign_id,generation), UNIQUE KEY request_id (request_id), KEY budget (occurred_at,units)
            ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_bin';
            if ($this->db->query($sql) === false || !$this->verified() || $this->db->query('START TRANSACTION') === false) { return false; }
            try {
                $inserted = $this->db->query($this->db->prepare(
                    'INSERT INTO %i (campaign_id,generation,request_id,actor_id,action,occurred_at,units,digest,payload)
                     SELECT %s,1,%s,0,%s,%s,0,%s,%s WHERE ' . Retirement::session_condition($session),
                    $this->table, wp_generate_uuid4(), wp_generate_uuid4(), 'probe',
                    gmdate('Y-m-d H:i:s'), str_repeat('0', 64), '{}'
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
