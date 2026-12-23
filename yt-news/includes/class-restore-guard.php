<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/**
 * Ordinary scheduling uses a signed WordPress option. Only an explicit backup
 * operation writes a private marker. Existing protected sites still require
 * both halves of the record, including after an interrupted restore.
 */
final class RestoreGuard
{
    private const OPTION = 'yt_news_restore_v1';
    private const FILE = 'rehearsal-v1.marker';
    // Bound a corrupt file read. Only a held site needs the additional evidence.
    private const MAX_BYTES = 4_194_304;

    public static function canManage(): bool
    {
        return RehearsalWorker::canManage() && Access::can(Access::PRIVACY);
    }

    private static function site($db): string
    {
        return implode("\0", ['yt-news-restore-v1', DB_HOST, DB_NAME, $db->prefix,
            (string) realpath(ABSPATH), home_url('/'), site_url('/'), wp_get_environment_type()]);
    }

    /** No private marker is required for a normal WordPress schedule. */
    private static function marker(string $dir): string|false|null
    {
        $path = $dir . DIRECTORY_SEPARATOR . self::FILE;
        clearstatcache(true);
        if (!@file_exists($dir) && !@is_link($dir)) { return null; }
        if (!SuppressionKeys::secureDirectory($dir)) { return false; }
        if (!@file_exists($path) && !@is_link($path)) { return null; }
        if (@is_link($path) || !@is_file($path) || @realpath($path) !== $path
            || (@fileperms($path) & 0777) !== 0600 || @filesize($path) > self::MAX_BYTES) { return false; }
        $bytes = @file_get_contents($path, false, null, 0, self::MAX_BYTES + 1);
        return is_string($bytes) && strlen($bytes) <= self::MAX_BYTES && CampaignAudiencePlan::hex(substr($bytes, 0, 64))
            ? $bytes : false;
    }

    private static function signature($db, string $marker, string $fields): string
    {
        return hash_hmac('sha256', self::site($db) . "\0" . $marker . "\0" . $fields, wp_salt('auth'));
    }

    /**
     * Never accept a cached option. Inside a transaction this is a current read,
     * so an eligibility check cannot establish a stale audience snapshot.
     */
    private static function read($db, bool $inspect = false, ?SuppressionKeys $keys=null, string $session=''): ?array
    {
        if ((!$inspect && self::forced()) || is_multisite()) { return null; }
        $dir = (new SuppressionKeys($db))->privateDirectory();
        $select='SELECT option_name,autoload,IF(OCTET_LENGTH(option_value)<=192,option_value,NULL) AS record ';
        if ($keys===null) {
            $sql=$db->prepare($select.'FROM %i WHERE option_name=%s LOCK IN SHARE MODE',$db->options,self::OPTION);
        } else {
            // The one-row left side distinguishes an absent option (one NULL row)
            // from a lost site lock or a failed query (no valid row).
            $sql=$db->prepare($select.'FROM (SELECT 1 AS present) g LEFT JOIN %i o ON o.option_name=%s WHERE ',
                $db->options,self::OPTION).$keys->lockCondition($session).' LOCK IN SHARE MODE';
        }
        $rows=$db->get_results($sql,ARRAY_A);
        if ($db->last_error !== '' || !is_array($rows) || count($rows)>1) { return null; }
        if ($keys!==null) {
            if (!$rows) { return null; }
            if ($rows[0]===['option_name'=>null,'autoload'=>null,'record'=>null]) { $rows=[]; }
        }
        $marker = $dir === null ? null : self::marker($dir);
        if (!$rows && $marker === null) {
            return ['state'=>'open', 'revision'=>hash('sha256', self::site($db)), 'record'=>null, 'dir'=>$dir];
        }
        $row = $rows[0] ?? null;
        if (!$row || $row['option_name'] !== self::OPTION || $row['autoload'] !== 'no'
            || !is_string($row['record'])) { return null; }
        // A missing file can never turn an existing file-backed record into a local one.
        if ($marker === null && hash_equals(self::localRecord($db), $row['record'])) {
            return ['state'=>'open', 'revision'=>hash('sha256', $row['record']), 'record'=>$row['record'], 'dir'=>$dir];
        }
        if (!is_string($marker) || !preg_match('/\A((open|held)\|[1-9][0-9]{0,19}\|[1-9][0-9]{0,19}\|(-|[a-f0-9]{64}))\|([a-f0-9]{64})\z/', $row['record'], $parts)
            || (($parts[2] === 'open') !== ($parts[3] === '-'))
            || !hash_equals(self::signature($db, $marker, $parts[1]), $parts[4])) { return null; }
        $index = null;
        if ($parts[2] === 'held') {
            $index = json_decode(substr($marker, 64), true, 4);
            if (!is_array($index['generations'] ?? null) || !is_array($index['pending'] ?? null)) { return null; }
        } elseif (strlen($marker) !== 64) { return null; }
        return ['state'=>$parts[2], 'revision'=>hash('sha256', $row['record']), 'record'=>$row['record'],
            'dir'=>$dir, 'proof'=>$parts[3], 'index'=>$index];
    }

    public static function forced(): bool
    {
        return defined('YT_NEWS_RESTORE_HOLD') && YT_NEWS_RESTORE_HOLD !== false;
    }

    /** Read-only inspection under the independent wp-config.php override. */
    public static function matchedHold($db): bool
    {
        if (!self::canManage() || !self::forced()) { return false; }
        $old = $db->suppress_errors(true);
        try { return (self::read($db, true)['state'] ?? '') === 'held'; }
        finally { $db->suppress_errors($old); }
    }

    public static function status($db): array
    {
        $old = $db->suppress_errors(true);
        try {
            $value = self::read($db);
            return ['state'=>$value['state'] ?? 'blocked', 'revision'=>$value['revision'] ?? ''];
        } finally { $db->suppress_errors($old); }
    }

    public static function open($db): bool
    {
        return self::status($db)['state'] === 'open';
    }

    /** Check both the current restore record and the worker lock on the same connection. */
    public static function openForQueue($db,SuppressionKeys $keys,string $session): bool
    {
        return (self::read($db,false,$keys,$session)['state']??'')==='open';
    }

    private static function localRecord($db): string
    {
        return 'local|' . self::signature($db, '', 'local');
    }

    /** Cron requires an explicit opt-in bound to the current installation. */
    public static function automatic($db): ?string
    {
        $value = self::read($db);
        return $value && $value['state'] === 'open' && $value['record'] !== null ? $value['revision'] : null;
    }

    /** The caller holds the worker lock. Serialize first enrollment with manual attempts and holds. */
    public static function enroll($db, string $session): bool
    {
        if (!RehearsalWorker::canManage()) { return false; }
        $keys = new SuppressionKeys($db);
        if (!$keys->acquire()) { return false; }
        try {
            $current = self::read($db);
            if (!$current || $current['state'] !== 'open') { return false; }
            if ($current['record'] !== null) { return true; }
            return Retirement::safe_table($db, $db->options)
                && self::save($db, $session, $current, self::localRecord($db));
        } finally { $keys->release(); }
    }

    /** The optional backup action must not disarm a schedule on a restricted host. */
    public static function backupAvailable($db): bool
    {
        $dir = (new SuppressionKeys($db))->privateDirectory();
        return $dir !== null && function_exists('fsync') && (@is_dir($dir)
            ? SuppressionKeys::secureDirectory($dir) && @is_writable($dir)
            : !@is_link($dir) && @is_writable(dirname($dir)));
    }

    public static function change(bool $hold, string $revision): bool
    {
        global $wpdb;
        if (!self::canManage() || !CampaignAudiencePlan::hex($revision) || !self::backupAvailable($wpdb)) { return false; }
        $keys = new SuppressionKeys($wpdb);
        $old = $wpdb->suppress_errors(true);
        try {
            $session = (string) $wpdb->get_var('SELECT CONNECTION_ID()');
            if (!ctype_digit($session) || !$keys->acquire()) { return false; }
            $current = self::read($wpdb);
            if (!$current || $current['state'] !== ($hold ? 'open' : 'held')
                || !hash_equals($current['revision'], $revision)) { return false; }
            $index = $hold ? ['generations'=>[], 'pending'=>[]] : $current['index'];
            $proof = self::proof($wpdb, $index, $hold);
            if ($proof === null || (!$hold && (!hash_equals($current['proof'], $proof)
                || !self::reviewable($wpdb, $keys)))) { return false; }
            // Invalidate pre-hold forms and disarm copied settings before either transition.
            // Neither action can clear a campaign pause or an interruption marker.
            if (!NewsletterDispatch::disarmForRestore() || !NewsletterWorker::disarmForRestore() || !RehearsalWorker::disarmForRestore() || !self::canManage()
                || self::read($wpdb) !== $current) { return false; }
            return self::replace($wpdb, $session, $current, $hold ? 'held' : 'open', $hold ? $proof : '-', $hold ? $index : null);
        } finally {
            $keys->release();
            $wpdb->suppress_errors($old);
        }
    }

    private static function reviewable($db, SuppressionKeys $keys): bool
    {
        $foundation = new Foundation($db);
        if (!$foundation->readiness()['ready']) { return false; }
        if (get_option(Subscribers::STATE, false) !== false) {
            return (new Subscribers($db, $foundation))->readiness()['ready']
                && in_array($keys->status(), ['ready','uninitialized'], true);
        }
        // A newsletter-only installation may have no subscriber or key storage yet.
        $count = $db->get_var($db->prepare(
            'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN (%s,%s)',
            $db->prefix . 'yt_news_subscribers', $db->prefix . 'yt_news_memberships'
        ));
        return $db->last_error === '' && (string)$count === '0' && get_option(SuppressionKeys::STATE, false) === false
            && (new RehearsalStorage($db))->absent();
    }

    /** Only still-pending requests from this backup may remain queued. Expiry
     * and verified erasure may remove them. Store no address, ID or visitor token. */
    private static function notices($db, array &$index, bool $capture): bool
    {
        $table = LocalConsent::privacy_table($db);
        if ($table === false) { return false; }
        if ($table === null) { return true; }
        $allowed = $capture ? [] : array_fill_keys($index['pending'], true);
        $after = 0;
        $now = gmdate('Y-m-d H:i:s');
        do {
            $rows = $db->get_results($db->prepare(
                "SELECT id,digest FROM %i WHERE id>%d AND kind='notice' AND state='queued'
                 AND expires_at>%s ORDER BY id LIMIT 256", $table, $after, $now
            ), ARRAY_A);
            if (!is_array($rows) || $db->last_error !== '') { return false; }
            foreach ($rows as $row) {
                if ((int)$row['id'] <= $after || !CampaignAudiencePlan::hex($row['digest'])) { return false; }
                $after = (int)$row['id'];
                $key = hash('sha256', $after . '|' . $row['digest']);
                if ($capture) {
                    if (count($index['pending']) >= intdiv(self::MAX_BYTES, 64)) { return false; }
                    $index['pending'][] = $key;
                } elseif (!isset($allowed[$key])) { return false; }
            }
        } while (count($rows) === 256);
        return true;
    }

    /**
     * Replay each complete chain in bounded pages. The signed cutoff for each
     * campaign distinguishes a missing pre-backup stop from a permitted later
     * pause or stop. No other transition may appear during a hold.
     */
    private static function proof($db, array &$index, bool $capture): ?string
    {
        if (!self::notices($db, $index, $capture)) { return null; }
        $receipts = RehearsalBudget::receiptProof($db);
        $delivery = DeliveryBudget::proof($db);
        $single = NewsletterSingleRecord::proof($db);
        if ($receipts === null || $delivery === null || $single === null) { return null; }
        if ($single !== '') { $receipts .= '|single|' . $single; }
        // Preserve existing holds when no delivery budget has been created.
        if ($delivery !== '') { $receipts .= '|attempts|' . $delivery; }
        $storage = new RehearsalStorage($db);
        if ($storage->absent()) {
            return RehearsalRecovery::unmarked($db, false) ? hash('sha256', 'absent|' . $receipts) : null;
        }
        if (!$storage->ready() || !(new CampaignApprovalStorage($db))->ready()
            || RehearsalRecovery::current($db) === false) { return null; }
        $hash = hash_init('sha256');
        hash_update($hash, 'queue|' . $receipts);
        $campaign = '';
        $generation = 0;
        $checked = 0;
        do {
            $rows = $db->get_results($db->prepare(
                'SELECT ' . RehearsalBudget::COLUMNS . ' FROM %i
                 WHERE campaign_id>%s OR (campaign_id=%s AND generation>%d)
                 ORDER BY campaign_id,generation LIMIT 128',
                $db->prefix . 'yt_news_rehearsal_queue', $campaign, $campaign, $generation
            ), ARRAY_A);
            if ($db->last_error !== '' || !is_array($rows)) { return null; }
            foreach ($rows as $row) {
                if ($row['campaign_id'] !== $campaign) {
                    $campaign = $row['campaign_id'];
                    if (!Campaigns::validId($campaign)) { return null; }
                    $ledger = new RehearsalLedger($campaign);
                    $key = hash('sha256', $campaign);
                    if ($capture) {
                        if (count($index['generations']) >= intdiv(self::MAX_BYTES, 64)) { return null; }
                    } elseif (!isset($index['generations'][$key])) { return null; }
                    ++$checked;
                }
                $ledger = $ledger->restore($row);
                if (!$ledger) { return null; }
                $generation = $ledger->generation();
                if ($capture) { $index['generations'][$key] = $generation; }
                if ($generation <= $index['generations'][$key]) {
                    hash_update($hash, $row['digest']);
                } elseif (!in_array($row['action'], ['pause','stop'], true)) { return null; }
            }
        } while (count($rows) === 128);
        return $checked === count($index['generations']) ? hash_final($hash) : null;
    }

    /** File first. A failed SQL write leaves a mismatch, never a successful release. */
    private static function replace($db, string $session, array $current, string $state,
        string $proof = '-', ?array $index = null): bool
    {
        if (!function_exists('fsync') || !Retirement::safe_table($db, $db->options) || !$session
            || (string)$db->get_var('SELECT CONNECTION_ID()') !== $session) { return false; }
        $dir = $current['dir'];
        if (!@is_dir($dir) && !@mkdir($dir, 0700)) { return false; }
        if (!SuppressionKeys::secureDirectory($dir)) { return false; }
        try { $marker = bin2hex(random_bytes(32)); }
        catch (\Throwable $e) { return false; }
        if ($index !== null) {
            $json = json_encode($index);
            if (!is_string($json) || strlen($json) + 64 > self::MAX_BYTES) { return false; }
            $marker .= $json;
        }
        $fields = $state . '|' . get_current_user_id() . '|' . time() . '|' . $proof;
        $record = $fields . '|' . self::signature($db, $marker, $fields);
        $path = $dir . DIRECTORY_SEPARATOR . self::FILE;
        $tmp = $path . '.' . wp_generate_uuid4();
        $mask = umask(0077);
        try { $handle = @fopen($tmp, 'xb'); }
        finally { umask($mask); }
        if (!$handle) { return false; }
        try {
            try { $ok = @fwrite($handle, $marker) === strlen($marker) && @fflush($handle) && @fsync($handle); }
            finally { fclose($handle); }
            if (!$ok || self::read($db) !== $current || !@rename($tmp, $path)) { return false; }
        } finally { if (@is_file($tmp)) { @unlink($tmp); } }
        return self::marker($dir) === $marker && self::save($db, $session, $current, $record);
    }

    private static function save($db, string $session, array $current, string $record): bool
    {
        $fence = Retirement::session_condition($session);
        $sql = $current['record'] === null
            ? $db->prepare("INSERT INTO %i (option_name,option_value,autoload) SELECT %s,%s,'no' WHERE $fence",
                $db->options, self::OPTION, $record)
            : $db->prepare("UPDATE %i SET option_value=%s WHERE option_name=%s AND BINARY option_value=%s AND $fence",
                $db->options, $record, self::OPTION, $current['record']);
        $changed = $db->query($sql);
        wp_cache_delete(self::OPTION, 'options');
        wp_cache_delete('notoptions', 'options');
        return $changed === 1 && (self::read($db)['record'] ?? null) === $record
            && (string)$db->get_var('SELECT CONNECTION_ID()') === $session;
    }
}
