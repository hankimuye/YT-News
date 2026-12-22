<?php
declare(strict_types=1);
namespace YTNews;
if (!defined('ABSPATH')) { exit; }

/** Explicit, site-local storage for one decision per mailing, in physically separate tables. */
final class CampaignApprovalStorage
{
    public const STATE = 'yt_news_rehearsal_approval_schema';
    public const NEWSLETTER_STATE = 'yt_news_newsletter_approval_schema';
    private readonly string $state;
    private const READY = ['version'=>1, 'phase'=>'ready'];
    private readonly string $table;

    public function __construct(private $db, bool $newsletter=false)
    {
        $this->table = $db->prefix . ($newsletter ? 'yt_news_newsletter_approvals' : 'yt_news_rehearsal_approvals');
        $this->state = $newsletter ? self::NEWSLETTER_STATE : self::STATE;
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
            'campaign_id'=>'char\(36\)', 'snapshot_id'=>'char\(36\)', 'request_id'=>'char\(36\)',
            'actor_id'=>'bigint(?:\(\d+\))? unsigned', 'approved_at'=>'datetime',
            'digest'=>'char\(64\)', 'payload'=>'longtext',
        ];
        $columns = $this->db->get_results('SHOW FULL COLUMNS FROM `' . $this->table . '`', ARRAY_A);
        if (!is_array($columns) || $this->db->last_error !== '' || array_column($columns, 'Field') !== array_keys($expected)) { return false; }
        foreach ($columns as $column) {
            $field = $column['Field'];
            $collation = in_array($field, ['actor_id','approved_at'], true) ? null : 'utf8mb4_bin';
            if (!preg_match('/\A' . $expected[$field] . '\z/', $column['Type']) || $column['Null'] !== 'NO'
                || $column['Extra'] !== '' || $column['Collation'] !== $collation) { return false; }
        }
        $indexes = $this->db->get_results('SHOW INDEX FROM `' . $this->table . '`', ARRAY_A);
        if (!is_array($indexes) || count($indexes) !== 2 || $this->db->last_error !== '') { return false; }
        $keys = [];
        foreach ($indexes as $index) {
            if ((int) $index['Non_unique'] !== 0 || (int) $index['Seq_in_index'] !== 1 || $index['Sub_part'] !== null) { return false; }
            $keys[$index['Key_name']] = $index['Column_name'];
        }
        ksort($keys, SORT_STRING);
        return $keys === ['PRIMARY'=>'campaign_id','request_id'=>'request_id'] && Retirement::safe_table($this->db, $this->table);
    }

    public function absent(): bool
    {
        return $this->validName() && get_option($this->state,false)===false
            && $this->meta()===null && $this->db->last_error==='';
    }

    public function ready(): bool
    {
        if (!$this->validName() || get_option($this->state, false) !== self::READY) { return false; }
        $old = $this->db->suppress_errors(true);
        try { return $this->verified(); }
        finally { $this->db->suppress_errors($old); }
    }

    public function initialize(): bool
    {
        if (!$this->validName() || !Access::can(Access::SETUP) || !Access::can(Access::CONTROL) || !Campaigns::canPrepare()) { return false; }
        $old = $this->db->suppress_errors(true);
        $lock = 'ytnews_approval_' . substr(hash('sha256', DB_NAME . ':' . $this->table), 0, 44);
        $locked = false;
        try {
            $session = (string) $this->db->get_var('SELECT CONNECTION_ID()');
            if (!preg_match('/\A[1-9][0-9]{0,19}\z/', $session)) { return false; }
            $locked = (string) $this->db->get_var($this->db->prepare('SELECT GET_LOCK(%s,0)', $lock)) === '1';
            if (!$locked || (string) $this->db->get_var('SELECT CONNECTION_ID()') !== $session) { return false; }
            if ($this->ready()) { return true; }
            // Leave any existing, interrupted or unknown schema untouched.
            if (get_option($this->state, false) !== false || $this->meta() !== null || $this->db->last_error !== '') { return false; }
            $initial = ['version'=>0, 'phase'=>'initializing'];
            if (!add_option($this->state, $initial, '', false) || get_option($this->state, false) !== $initial) { return false; }
            $sql = 'CREATE TABLE `' . $this->table . '` (
                campaign_id char(36) NOT NULL, snapshot_id char(36) NOT NULL, request_id char(36) NOT NULL,
                actor_id bigint unsigned NOT NULL, approved_at datetime NOT NULL,
                digest char(64) NOT NULL, payload longtext NOT NULL,
                PRIMARY KEY (campaign_id), UNIQUE KEY request_id (request_id)
            ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_bin';
            if ($this->db->query($sql) === false || !$this->verified() || $this->db->query('START TRANSACTION') === false) { return false; }
            try {
                $inserted = $this->db->query($this->db->prepare(
                    'INSERT INTO %i (campaign_id,snapshot_id,request_id,actor_id,approved_at,digest,payload)
                     SELECT %s,%s,%s,0,%s,%s,%s WHERE ' . Retirement::session_condition($session),
                    $this->table, wp_generate_uuid4(), wp_generate_uuid4(), wp_generate_uuid4(),
                    gmdate('Y-m-d H:i:s'), str_repeat('0', 64), '{}'
                ));
            } finally {
                $rolled = $this->db->query('ROLLBACK') !== false;
            }
            if ($inserted !== 1 || !$rolled || (string) $this->db->get_var('SELECT COUNT(*) FROM `' . $this->table . '`') !== '0'
                || $this->db->last_error !== '' || (string) $this->db->get_var('SELECT CONNECTION_ID()') !== $session) { return false; }
            update_option($this->state, self::READY, false);
            return $this->ready();
        } finally {
            if ($locked) { $this->db->get_var($this->db->prepare('SELECT RELEASE_LOCK(%s)', $lock)); }
            $this->db->suppress_errors($old);
        }
    }
}
