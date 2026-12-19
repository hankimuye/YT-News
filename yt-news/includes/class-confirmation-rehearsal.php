<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/** Offline only. A receipt and its final outcome commit together, with no external handoff. */
final class ConfirmationRehearsal
{
    public const WINDOW = 5;

    private static function allowed(int $actor): bool
    {
        return $actor > 0 && is_ssl() && !is_multisite() && !Foundation::retired()
            && wp_parse_url(admin_url(), PHP_URL_SCHEME) === 'https'
            && user_can($actor, Access::SETUP) && user_can($actor, Access::CONSENT)
            && user_can($actor, Access::TEST);
    }

    /** The signed Local Consent control can process only this subscriber's named request. */
    public static function manual(string $id, int $list, int $version, int $intent): string
    {
        global $wpdb;
        if (!self::allowed(get_current_user_id())) { return 'notice_unavailable'; }
        return self::process($wpdb, $id, $list, $version, $intent, null);
    }

    /** Process the oldest requests first. A full test window leaves them pending. */
    public static function automatic($db, RehearsalWorker $worker): ?array
    {
        $totals = ['confirmations'=>0, 'skipped'=>0];
        if (!$worker->permitsNotices($db)) { return null; }
        if (!self::allowed($worker->operator())) { return $totals; }
        $table = LocalConsent::privacy_table($db);
        if (!is_string($table)) { return null; }
        $rows = $db->get_results($db->prepare(
            "SELECT subscriber_id,list_id,version,ref_id FROM %i
             WHERE kind='notice' AND source='fixture' AND state='queued' ORDER BY id LIMIT %d",
            $table, self::WINDOW
        ), ARRAY_A);
        if (!is_array($rows) || $db->last_error !== '') { return null; }
        foreach ($rows as $row) {
            $result = self::process($db, $row['subscriber_id'], (int)$row['list_id'], (int)$row['version'],
                (int)$row['ref_id'], $worker);
            if ($result === 'notice_wait') { break; }
            if ($result === 'notice_gone') { continue; }
            if ($result === 'notice_simulated') { ++$totals['confirmations']; }
            elseif ($result === 'notice_skipped') { ++$totals['skipped']; }
            else { return null; }
        }
        return $totals;
    }

    private static function process($db, string $id, int $list, int $version, int $intent,
        ?RehearsalWorker $worker): string
    {
        $blocked = 'notice_unavailable';
        $operator = $worker ? $worker->operator() : get_current_user_id();
        if (!Subscribers::valid_id($id) || min($list,$version,$intent)<1 || !self::allowed($operator)
            || ($worker && !$worker->permitsNotices($db))) { return $blocked; }
        $old = $db->suppress_errors(true);
        $keys = new SuppressionKeys($db);
        $started = false;
        try {
            $session = (string)$db->get_var('SELECT CONNECTION_ID()');
            $sub = new Subscribers($db, new Foundation($db));
            $consent = new LocalConsent($db, $sub, new PurposeImport($db, $sub));
            $table = $db->prefix.'yt_news_local_consent';
            if (!ctype_digit($session) || !$keys->acquire() || !$consent->readiness()['ready']
                || (new RequestBudget($db))->status()!=='ready' || !Retirement::safe_table($db, $db->options)
                || !Retirement::safe_table($db, $table) || !RehearsalRecovery::unmarked($db, false)
                || (string)$db->get_var('SELECT CONNECTION_ID()') !== $session
                || $db->query('SET TRANSACTION ISOLATION LEVEL READ COMMITTED')===false
                || $db->query('START TRANSACTION')===false) { return $blocked; }
            $started = true;
            // All consent writers first lock this parent, including redemption and withdrawal.
            $person = $db->get_row($db->prepare(
                'SELECT email,status,canonical_key,folded_key FROM %i WHERE id=%s FOR UPDATE',
                $db->prefix.'yt_news_subscribers', $id
            ), ARRAY_A);
            if ($db->last_error !== '') { return $blocked; }
            $jobs = $db->get_results($db->prepare(
                "SELECT * FROM %i WHERE subscriber_id=%s AND list_id=%d AND version=%d
                 AND ref_id=%d AND kind='notice' LIMIT 2 FOR UPDATE", $table,$id,$list,$version,$intent
            ), ARRAY_A);
            if (!is_array($jobs) || $db->last_error!=='' || count($jobs)>1) { return $blocked; }
            if (!$jobs || $jobs[0]['state']!=='queued') { return $worker ? 'notice_gone' : $blocked; }
            $job = $jobs[0];
            if (!$person || $job['source']!=='fixture' || $job['kind']!=='notice'
                || (int)$job['id'] <= $intent || !CampaignAudiencePlan::hex($job['digest'])
                || !is_string($job['expires_at']) || $job['created_at']>gmdate('Y-m-d H:i:s')) { return $blocked; }
            $eligible = $consent->noticeEligible($job, $person);
            if ($eligible===null) { return $blocked; }
            if ($eligible) {
                $marker = $keys->match($person['email']);
                if ($marker===null) { return $blocked; }
                $eligible = !$marker && self::allowed((int)$job['actor_id']);
            }
            if ($eligible) {
                // A stable, domain-specific opaque receipt contains no address or reusable token.
                $binding = hash_hmac('sha256','notice-v1|'.$job['digest'],wp_salt('nonce'));
                $request = substr($binding,0,8).'-'.substr($binding,8,4).'-4'.substr($binding,13,3)
                    .'-8'.substr($binding,17,3).'-'.substr($binding,20,12);
                $result = RehearsalBudget::reserveTest($db, time(), $session, $request, $binding);
                if ($result===429) { return 'notice_wait'; }
                if ($result!==200 || !LocalConsent::intent_unexpired($job['expires_at'],gmdate('Y-m-d H:i:s'))) {
                    return $blocked;
                }
            }
            $state = $eligible ? 'simulated' : 'skipped';
            $guard = Retirement::session_condition($session);
            if ($db->query($db->prepare(
                "UPDATE %i SET state=%s,digest='' WHERE id=%d AND state='queued' AND digest=%s AND $guard",
                $table,$state,$job['id'],$job['digest']
            ))!==1 || !self::allowed($operator)
                || ($worker ? !$worker->permitsNotices($db) : $operator!==get_current_user_id())
                || !($worker ? $worker->currentGuard() : RestoreGuard::open($db))
                || ($eligible && !LocalConsent::intent_unexpired($job['expires_at'],gmdate('Y-m-d H:i:s')))
                || (string)$db->get_var('SELECT CONNECTION_ID()')!==$session
                || $db->query('COMMIT')===false) { return $blocked; }
            $started = false;
            if ($eligible) { RehearsalBudget::invalidate(); }
            return (string)$db->get_var('SELECT CONNECTION_ID()')===$session ? 'notice_'.$state : $blocked;
        } finally {
            if ($started) { $db->query('ROLLBACK'); }
            $keys->release();
            $db->suppress_errors($old);
        }
    }
}
