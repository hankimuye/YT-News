<?php
declare(strict_types=1);
namespace YTNews;
if (!defined('ABSPATH')) { exit; }

/** Campaign controls and an explicit site-wide opt-in. Viewing a page never starts work. */
final class RehearsalAdmin
{
    private const ACTION = 'yt_news_rehearsal_queue';
    private const WORKER = 'yt_news_rehearsal_worker';
    private const OPERATIONS = ['init','setup-stage','stage','drill','run','pause','resume','stop','claim','interrupt','recover'];

    public function __construct(private RehearsalQueue $queue) {}

    public function register(): void
    {
        add_action('admin_post_' . self::ACTION, [$this, 'handle']);
        add_action('admin_post_' . self::WORKER, [$this, 'worker']);
    }

    private static function url(string $campaign): string
    {
        $source = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' ? $_POST : $_GET;
        $cursor = CampaignAdmin::cursor($source) ?: [];
        return add_query_arg(['page'=>CampaignAdmin::SLUG, 'campaign'=>$campaign] + $cursor, admin_url('admin.php')) . '#yt-news-queue';
    }

    private static function field(string $key): string
    {
        $value = $_POST[$key] ?? null;
        return is_string($value) && strlen($value) <= 64 ? wp_unslash($value) : '';
    }

    private static function nonce(string $campaign, string $operation, int $generation, string $request,
        ?int $limit, array $cursor): string
    {
        $scope = implode('|', [self::ACTION, get_current_user_id(), $campaign, $operation, $generation, $request]);
        if ($limit !== null) { $scope .= '|limit=' . $limit; }
        return CampaignAdmin::scope($scope, $cursor);
    }

    private static function workerNonce(string $campaign, string $operation, string $revision, array $cursor): string
    {
        return CampaignAdmin::scope(implode('|', [self::WORKER, get_current_user_id(), $campaign, $operation, $revision]), $cursor);
    }

    private static function fail(string $message, int $status, string $campaign = ''): never
    {
        $html = esc_html($message);
        if ($campaign !== '') {
            $html .= ' <a href="' . esc_url(self::url($campaign)) . '">' . esc_html__('Review the queue', 'yt-news') . '</a>';
        }
        wp_die($html, '', ['response'=>$status]);
        exit;
    }

    public function worker(): never
    {
        NewsletterPreview::headers();
        $campaign = self::field('campaign');
        $operation = self::field('operation');
        $revision = self::field('revision');
        $cursor = CampaignAdmin::cursor($_POST);
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || self::field('action') !== self::WORKER
            || !Campaigns::validId($campaign) || !in_array($operation, ['enable','disable'], true)
            || ($revision !== 'none' && !Campaigns::validId($revision)) || !RehearsalWorker::canManage()
            || $cursor === false || !wp_verify_nonce(self::field('_wpnonce'), self::workerNonce($campaign, $operation, $revision, $cursor))) {
            self::fail(__('Permission denied.', 'yt-news'), 403);
        }
        if ($operation === 'enable' && self::field('ack') !== 'yes') {
            self::fail(__('Confirm automatic processing for all queued test mailings on this site.', 'yt-news'), 422, $campaign);
        }
        if (!RehearsalWorker::configure($operation === 'enable', $revision)) {
            self::fail(__('The schedule could not be confirmed. Refresh the queue and check the current settings.', 'yt-news'), 409, $campaign);
        }
        self::redirect($campaign);
    }

    private static function redirect(string $campaign): never
    {
        if (!wp_safe_redirect(self::url($campaign), 303)) { self::fail(__('Permission denied.', 'yt-news'), 403); }
        exit;
    }

    public function handle(): never
    {
        NewsletterPreview::headers();
        $campaign = self::field('campaign');
        $operation = self::field('operation');
        $request = self::field('request_id');
        $generation = self::field('generation');
        $cursor = CampaignAdmin::cursor($_POST);
        // A newer rate window or a newly due retry can reduce the wait, but
        // may never increase the number the operator agreed to check.
        $limit = null;
        if ($operation === 'run') {
            $raw = self::field('limit');
            $limit = (int) $raw;
            if ((string) $limit !== $raw || $limit < 1 || $limit > RehearsalLedger::BATCH) {
                self::fail(__('Permission denied.', 'yt-news'), 403);
            }
        } elseif (array_key_exists('limit', $_POST)) {
            self::fail(__('Permission denied.', 'yt-news'), 403);
        }
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || self::field('action') !== self::ACTION
            || !Campaigns::validId($campaign) || !Campaigns::validId($request)
            || !RehearsalQueue::permitsAction($operation)
            || !in_array($operation, self::OPERATIONS, true) || (int)$generation < 0 || (string)(int)$generation !== $generation
            || !RehearsalQueue::allowed() || (in_array($operation, ['init','setup-stage'], true) && !Access::can(Access::SETUP))
            || (in_array($operation, ['run','drill'], true) && !RehearsalQueue::canRun())
            || (in_array($operation, ['claim','interrupt','recover'], true) && !RehearsalQueue::canRecover())
            || $cursor === false || !wp_verify_nonce(self::field('_wpnonce'),
                self::nonce($campaign, $operation, (int)$generation, $request, $limit, $cursor))) {
            self::fail(__('Permission denied.', 'yt-news'), 403);
        }
        if (in_array($operation, ['claim','interrupt','recover'], true) && self::field('ack') !== 'yes') {
            self::fail(__('Confirm your choice before continuing.', 'yt-news'), 422, $campaign);
        }
        if ($operation === 'drill' && self::field('ack') !== 'yes') {
            self::fail(__('Confirm the failure drill before queuing this mailing.', 'yt-news'), 422, $campaign);
        }
        if (in_array($operation, ['resume','stop'], true) && self::field('ack') !== 'yes') {
            self::fail(__('Confirm your choice before resuming or stopping the rehearsal.', 'yt-news'), 422, $campaign);
        }
        if ($operation === 'setup-stage') {
            // Only a fresh queue can be set up here. If another request already
            // queued this mailing, the journal checks the original request ID.
            if ($generation !== '0' || array_diff(array_keys($_POST),
                ['action','campaign','operation','generation','request_id','_wpnonce'], array_keys($cursor))) {
                self::fail(__('Permission denied.', 'yt-news'), 403);
            }
            if (get_option(RehearsalStorage::STATE, false) !== false && !is_array($this->queue->status($campaign))) {
                self::fail(__('This request is out of date. Check the current counts before choosing another action.', 'yt-news'), 409, $campaign);
            }
        }
        if ($operation === 'init' || $operation === 'setup-stage') {
            if (!$this->queue->initialize($campaign)) {
                self::fail(__('Rehearsal queue storage is unavailable.', 'yt-news'), 422, $campaign);
            }
            if ($operation === 'init') { self::redirect($campaign); }
            $operation = 'stage';
        }
        $result = $this->queue->apply($campaign, $operation, (int)$generation, $request, $limit ?? RehearsalLedger::BATCH);
        if (!in_array($result, ['ok','replay'], true)) {
            self::fail(match ($result) {
                'rate' => __('The site reached its rehearsal limit. Wait for capacity before running another batch.', 'yt-news'),
                'early' => $operation === 'recover' ? __('The two-minute wait has not ended yet.', 'yt-news')
                    : __('The approved rehearsal time has not arrived yet.', 'yt-news'),
                'waiting' => __('No retries are due yet. Check the next retry time.', 'yt-news'),
                'stale' => __('Pause the rehearsal and review the remaining work before resuming.', 'yt-news'),
                'conflict' => __('This request is out of date. Check the current counts before choosing another action.', 'yt-news'),
                default => __('The action could not be confirmed. Check the queue, audience and images before trying again.', 'yt-news'),
            }, 409, $campaign);
        }
        self::redirect($campaign);
    }

    private static function openForm(string $id, array $fields): void
    {
        echo '<form id="' . esc_attr($id) . '" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        foreach ($fields as $name => $value) {
            echo '<input type="hidden" name="' . esc_attr($name) . '" value="' . esc_attr($value) . '">';
        }
    }

    private static function form(string $campaign, string $operation, int $generation, string $label, ?int $limit = null): void
    {
        $request = wp_generate_uuid4();
        $cursor = CampaignAdmin::cursor($_GET) ?: [];
        $fields = [
            'action'=>self::ACTION, 'campaign'=>$campaign, 'operation'=>$operation,
            'generation'=>(string)$generation, 'request_id'=>$request,
            '_wpnonce'=>wp_create_nonce(self::nonce($campaign, $operation, $generation, $request, $limit, $cursor)),
        ] + $cursor;
        if ($limit !== null) { $fields['limit'] = (string) $limit; }
        self::openForm('yt-news-queue-' . $operation, $fields);
        $ack = match ($operation) {
            'claim' => __('Hold all site rehearsals before the next attempt starts.', 'yt-news'),
            'interrupt' => __('Hold all site rehearsals and leave one attempt permanently uncertain.', 'yt-news'),
            'recover' => __('I reviewed the interruption. Release the site hold without retrying an uncertain attempt.', 'yt-news'),
            'drill' => __('Use the failure drill for this mailing. This choice is permanent.', 'yt-news'),
            'resume' => __('I reviewed the approved time and the remaining work.', 'yt-news'),
            'stop' => __('Cancel all pending work and retries permanently. This rehearsal cannot resume.', 'yt-news'),
            default => '',
        };
        if ($ack !== '') {
            echo '<p><label><input type="checkbox" name="ack" required value="yes"> ' . esc_html($ack) . '</label></p>';
        }
        $class = in_array($operation, ['setup-stage','stage','run'], true) ? 'button button-primary' : 'button';
        echo '<button type="submit" class="' . esc_attr($class) . '" style="white-space:normal;max-width:100%;height:auto;min-height:44px">'
            . esc_html($label) . '</button></form>';
    }

    private static function workerForm(string $campaign, string $revision, string $operation, string $label): void
    {
        $cursor = CampaignAdmin::cursor($_GET) ?: [];
        self::openForm('yt-news-worker-' . $operation, [
            'action'=>self::WORKER, 'campaign'=>$campaign, 'operation'=>$operation, 'revision'=>$revision,
            '_wpnonce'=>wp_create_nonce(self::workerNonce($campaign, $operation, $revision, $cursor)),
        ] + $cursor);
        if ($operation === 'enable') {
            echo '<p><label><input type="checkbox" name="ack" required value="yes"> '
                . esc_html__('Automatically process all current and future queued test mailings on this site.', 'yt-news') . '</label></p>';
        }
        echo '<button type="submit" class="button">' . esc_html($label) . '</button></form>';
    }

    private static function schedule(string $campaign, array $report): void
    {
        echo '<summary><strong>' . esc_html__('Automatic rehearsals across this site', 'yt-news') . '</strong></summary><p>'
            . esc_html__('WP-Cron checks for due batches about once a minute. Site traffic and hosting can delay a check.', 'yt-news') . ' '
            . esc_html__('Mailings that are due share a limit of 20 recipient checks per run. No email is sent.', 'yt-news') . '</p>';
        if ($report['enabled'] && !$report['healthy']) {
            echo '<p><strong>' . esc_html__('Automatic processing needs attention. Check WP-Cron and the permissions of the administrator who enabled it.', 'yt-news') . '</strong></p>';
        }
        if ($report['last']) {
            $result = match ($report['result']) {
                'idle' => __('No due work', 'yt-news'),
                'scanning' => __('More mailings to check on the next run', 'yt-news'),
                'processed' => __('Batch processed', 'yt-news'),
                'blocked' => __('Processing blocked', 'yt-news'),
                'rate' => __('Site limit reached', 'yt-news'),
                'waiting' => __('Waiting for work to become due', 'yt-news'),
                default => __('Unavailable', 'yt-news'),
            };
            echo '<p>' . esc_html__('Last check', 'yt-news') . ' ' . esc_html($report['last']) . ' UTC · ' . esc_html($result) . '</p>';
            if (isset($report['confirmations'], $report['skipped'])) {
                echo '<p>' . sprintf(
                    esc_html__('Test confirmations simulated · %1$d · Skipped · %2$d', 'yt-news'),
                    $report['confirmations'], $report['skipped']
                ) . '</p>';
            }
            if (isset($report['campaigns'], $report['positions'], $report['attempts'])) {
                echo '<p>' . sprintf(
                    esc_html__('Mailings processed · %1$d · Recipients checked · %2$d · Simulated attempts · %3$d', 'yt-news'),
                    $report['campaigns'], $report['positions'], $report['attempts']
                ) . '</p>';
                if ($report['positions'] > $report['attempts']) {
                    echo '<p class="description">' . esc_html__('Checked recipients include those excluded before simulation.', 'yt-news') . '</p>';
                }
            }
        }
        if ($report['enabled'] && $report['next']) {
            echo '<p>' . esc_html__('Next scheduled check', 'yt-news') . ' ' . esc_html($report['next']) . ' UTC</p>';
        }
        if (!RehearsalWorker::canManage()) { return; }
        if ($report['enabled']) {
            self::workerForm($campaign, $report['revision'], 'disable', __('Turn off automatic rehearsals', 'yt-news'));
        }
        if (!$report['enabled'] || !$report['healthy']) {
            self::workerForm($campaign, $report['revision'], 'enable', $report['enabled']
                ? __('Restore schedule under my account', 'yt-news') : __('Turn on automatic rehearsals', 'yt-news'));
        }
    }

    /** The interrupted campaign can be on an older page of the list. */
    public function interruptionNotice(string $campaign = ''): string|false|null
    {
        if (!RehearsalQueue::allowed() || get_option(RehearsalStorage::STATE, false) === false) { return null; }
        $hold = $this->queue->interruption();
        if ($hold === false) {
            echo '<p>' . esc_html__('The site hold could not be verified. New attempts are blocked. Check the rehearsal records.', 'yt-news') . '</p>';
        } elseif (is_string($hold) && $hold !== $campaign) {
            echo '<p>' . esc_html__('An interrupted mailing is blocking new attempts and test downloads across the site.', 'yt-news')
                . ' <a href="' . esc_url(add_query_arg(['page'=>CampaignAdmin::SLUG, 'campaign'=>$hold], admin_url('admin.php')) . '#yt-news-queue')
                . '">' . esc_html__('Review interruption', 'yt-news') . '</a></p>';
        }
        return $hold;
    }

    public function screen(string $campaign, bool $approved): void
    {
        if (!RehearsalQueue::allowed()) { return; }
        $installed = get_option(RehearsalStorage::STATE, false) !== false;
        $status = $installed ? $this->queue->status($campaign) : null;
        if (!$installed && !$approved) { return; }
        $report = $installed ? RehearsalWorker::report() : null;
        if (!$approved && !is_array($status) && !RehearsalWorker::canManage()) { return; }
        echo '<section id="yt-news-queue" aria-labelledby="yt-news-queue-heading" tabindex="-1" '
            . 'style="box-sizing:border-box;max-width:980px;overflow-wrap:anywhere;background:white;padding:20px;margin-bottom:16px;border:1px solid #dcdcde;scroll-margin-top:48px">'
            . '<h2 id="yt-news-queue-heading">' . esc_html__('Rehearsal queue', 'yt-news') . '</h2><p>'
            . esc_html__('This simulation never sends email.', 'yt-news') . '</p>';
        $restoring = RestoreAdmin::warning();
        if ($report && !$restoring) {
            echo '<p><strong>' . esc_html($report['enabled']
                ? __('Automatic processing is on for all queued test mailings on this site.', 'yt-news')
                : __('Automatic processing is off. Batches run only on request.', 'yt-news')) . '</strong></p>';
        }
        $hold = $this->interruptionNotice($campaign);
        if (is_array($status)) {
            self::progress($campaign, $status, $hold, $restoring);
        } elseif ($restoring) {
            // No initialization or new work until the restore review succeeds.
        } elseif (!$installed && Access::can(Access::SETUP)) {
            echo '<p>' . esc_html__('Set up the queue once. At the approved time, choose Simulate next batch to check the results.', 'yt-news') . '</p>';
            self::form($campaign, 'setup-stage', 0, __('Set up and queue rehearsal', 'yt-news'));
            if (Foundation::alpha()) {
                echo '<details style="margin-top:12px"><summary>' . esc_html__('Set up a failure drill instead', 'yt-news') . '</summary><p>'
                    . esc_html__('Set up an empty queue. Then open Optional failure drill to simulate delivery problems.', 'yt-news') . '</p>';
                self::form($campaign, 'init', 0, __('Set up the queue only', 'yt-news'));
                echo '</details>';
            }
        } elseif ($installed && $status === null && $approved) {
            self::form($campaign, 'stage', 0, __('Queue rehearsal', 'yt-news'));
            if (Foundation::alpha() && RehearsalQueue::canRun()) {
                echo '<details style="margin-top:12px"><summary>' . esc_html__('Optional failure drill', 'yt-news') . '</summary><p>'
                    . esc_html__('The first five audience positions simulate a temporary failure followed by success, a permanent failure, an uncertain result, three temporary failures, and a success. The pattern then repeats.', 'yt-news')
                    . '</p><p>' . esc_html__('Only temporary failures can retry, after 5 minutes and then 30 minutes. Uncertain results are never retried.', 'yt-news') . '</p>';
                self::form($campaign, 'drill', 0, __('Queue a failure drill', 'yt-news'));
                echo '</details>';
            }
        } elseif (!$installed || $status === false) {
            echo '<p>' . esc_html__('Rehearsal queue storage is unavailable.', 'yt-news') . '</p>';
        }
        if (!$restoring && $report && ($status !== false || $report['enabled'])) {
            echo '<hr><details' . ($report['enabled'] && !$report['healthy'] ? ' open' : '') . '>';
            self::schedule($campaign, $report);
            echo '</details>';
        }
        echo '</section>';
    }

    /** Only expose queue information to campaign controllers. Read the visible page once. */
    public function summaries(array $campaignIds): array
    {
        if (!RehearsalQueue::allowed() || get_option(RehearsalStorage::STATE, false) === false) { return []; }
        return $this->queue->summaries($campaignIds);
    }

    public static function summary(string $campaign, array|false|null $status): void
    {
        echo '<div class="yt-news-queue-summary" style="margin-top:6px">';
        if (is_array($status)) {
            echo '<a style="display:inline-block;padding:12px 0;line-height:20px" href="' . esc_url(self::url($campaign)) . '">'
                . esc_html__('Rehearsal queue', 'yt-news') . '</a><br><strong>' . esc_html(self::state($status)) . '</strong> · '
                . sprintf(esc_html__('%d remaining', 'yt-news'), $status['pending'] + $status['retry']);
        } else {
            echo esc_html($status === null ? __('Not queued', 'yt-news') : __('Queue status unavailable', 'yt-news'));
        }
        echo '</div>';
    }

    public static function state(array $status): string
    {
        return match ($status['state']) {
            'ready' => match (true) {
                !$status['available'] || $status['stale'] => __('On hold', 'yt-news'),
                $status['scheduled'] => __('Scheduled', 'yt-news'),
                $status['waiting'] => __('Waiting for retry', 'yt-news'),
                !$status['capacity'] => __('On hold', 'yt-news'),
                default => __('Ready', 'yt-news'),
            },
            'held' => __('Recovery required', 'yt-news'),
            'stopping' => __('Stopped · recovery required', 'yt-news'),
            'paused' => __('Paused', 'yt-news'),
            'stopped' => __('Stopped', 'yt-news'),
            'complete' => $status['failed'] || $status['exhausted'] || $status['uncertain']
                ? __('Complete with exceptions', 'yt-news') : __('Complete', 'yt-news'),
            default => __('Unavailable', 'yt-news'),
        };
    }

    private static function drill(string $campaign, int $generation): void
    {
        echo '<details id="yt-news-recovery-drill" style="margin:16px 0;max-width:42em"><summary>'
            . esc_html__('Optional interruption drill', 'yt-news') . '</summary><p>'
            . esc_html__('Choose when to interrupt processing for the next test recipient. All mailings and new test downloads on this site will wait for an administrator to review the interruption after two minutes.', 'yt-news')
            . '</p><p>' . esc_html__('Before an attempt, the recipient returns to pending after recovery. No test slot is used.', 'yt-news') . '</p>';
        self::form($campaign, 'claim', $generation, __('Interrupt before attempt', 'yt-news'));
        echo '<p>' . esc_html__('After an attempt starts, one slot is used. Recovery marks the result uncertain and skips this recipient permanently.', 'yt-news') . '</p>';
        self::form($campaign, 'interrupt', $generation, __('Interrupt after start', 'yt-news'));
        echo '</details>';
    }

    private static function recovery(string $campaign, array $status, bool $verified): void
    {
        $generation = $status['generation'];
        $stopping = $status['state'] === 'stopping';
        $claim = $status['recovery_kind'] === 'claim';
        echo '<div class="notice notice-warning inline" id="yt-news-recovery-hold" style="max-width:42em"><p><strong>'
            . esc_html__('New attempts and test downloads are on hold across the site.', 'yt-news') . '</strong></p><p>'
            . sprintf(esc_html__('Audience position %d', 'yt-news'), $status['position']) . ' · '
            . esc_html($claim ? __('No attempt started.', 'yt-news') : __('An attempt started without a result. It cannot be retried.', 'yt-news')) . '</p><p>';
        if ($stopping) {
            echo esc_html__('This mailing will stay stopped. Recovery cancels an unstarted claim or marks a started attempt uncertain.', 'yt-news');
        } elseif ($claim) {
            echo esc_html__('Recovery returns this recipient to pending. Review the remaining work before resuming.', 'yt-news');
        } else {
            echo esc_html__('Recovery marks this result uncertain. Any remaining work stays paused until you resume.', 'yt-news');
        }
        echo '</p><p>' . sprintf(esc_html__('Earliest recovery time is %s UTC.', 'yt-news'), esc_html($status['recovery_at'])) . '</p>';
        if (!RehearsalQueue::canRecover()) {
            echo '<p>' . esc_html__('An administrator with rehearsal permissions must review this interruption.', 'yt-news') . '</p>';
        } elseif ($verified && $status['recoverable']) {
            self::form($campaign, 'recover', $generation, __('Release site hold', 'yt-news'));
        }
        echo '<p><a href="' . esc_url(self::url($campaign)) . '">' . esc_html__('Refresh status', 'yt-news') . '</a></p></div>';
        if (!$stopping) { self::form($campaign, 'stop', $generation, __('Stop rehearsal', 'yt-news')); }
    }

    /** One label per recipient state, shared by the queue and read-only reports. */
    public static function countLabels(array $status): array
    {
        $labels = ['pending'=>__('Pending', 'yt-news'), 'simulated'=>__('Simulated', 'yt-news'),
            'excluded'=>__('Excluded', 'yt-news'), 'cancelled'=>__('Cancelled', 'yt-news')];
        if ($status['drill']) {
            $labels += ['retry'=>__('Retry scheduled', 'yt-news'), 'failed'=>__('Permanent failures', 'yt-news'),
                'exhausted'=>__('Retries exhausted', 'yt-news'), 'uncertain'=>__('Uncertain', 'yt-news')];
        }
        if ($status['claimed']) { $labels['claimed'] = __('Claimed', 'yt-news'); }
        if ($status['in_progress']) { $labels['in_progress'] = __('In progress', 'yt-news'); }
        if ($status['uncertain']) { $labels['uncertain'] = __('Uncertain', 'yt-news'); }
        return $labels;
    }

    private static function progress(string $campaign, array $status, string|false|null $hold, bool $restoring): void
    {
        if (Access::can(Access::ACTIVITY)) {
            echo '<p><a class="button" href="' . esc_url(RehearsalReports::url(['rehearsal'=>$campaign])) . '">'
                . esc_html__('View report', 'yt-news') . '</a></p>';
        }
        if ($status['drill']) { echo '<p><strong>' . esc_html__('Failure drill', 'yt-news') . '</strong></p>'; }
        echo '<p><strong>' . esc_html(self::state($status)) . '</strong> · ' . esc_html__('Approved time', 'yt-news') . ' '
            . esc_html($status['due']) . ' UTC</p><table class="widefat striped" style="max-width:480px">'
            . '<caption class="screen-reader-text">' . esc_html__('Test recipients by status', 'yt-news') . '</caption><tbody>';
        $labels = self::countLabels($status);
        foreach ($labels as $key => $label) {
            echo '<tr><th scope="row">' . esc_html($label) . '</th><td>' . (int)$status[$key] . '</td></tr>';
        }
        echo '</tbody></table><p>' . esc_html__('Simulated attempts', 'yt-news') . ' · ' . (int)$status['attempts'] . '</p>';
        if ($status['uncertain']) {
            echo '<p>' . esc_html__('Uncertain results are held permanently and cannot be retried.', 'yt-news') . '</p>';
        }
        if ($status['next_retry']) {
            echo '<p>' . esc_html__('Next retry eligible from', 'yt-news') . ' ' . esc_html($status['next_retry']) . ' UTC</p>';
        }
        if ($status['recovery_kind'] !== null) {
            self::recovery($campaign, $status, !$restoring && $hold === $campaign);
            return;
        }
        if (!in_array($status['state'], ['ready','paused'], true)) { return; }
        $generation = $status['generation'];
        $ready = $status['state'] === 'ready';
        if ($restoring) {
            $hold = false;
        } elseif (!$status['available']) {
            echo '<p>' . esc_html__('The approval is unavailable. Pending work cannot run.', 'yt-news') . '</p>';
        } elseif ($ready && $status['stale']) {
            echo '<p>' . esc_html__('More than 24 hours have passed. Pause the rehearsal and review it before resuming.', 'yt-news') . '</p>';
        } elseif ($hold === null && $ready && $status['scheduled']) {
            echo '<p>' . esc_html__('Refresh the status at the approved time to see whether a batch is ready.', 'yt-news') . '</p>';
        } elseif ($hold === null && $ready && !$status['scheduled'] && !$status['waiting'] && !$status['capacity']) {
            if ($status['refresh']) {
                echo '<p>' . sprintf(esc_html__('The site has reached its rehearsal limit. Refresh the status at %s UTC.', 'yt-news'),
                    esc_html($status['refresh'])) . '</p>';
            } else {
                echo '<p>' . esc_html__('The site has no verified capacity for another batch. Check the queue again later.', 'yt-news') . '</p>';
            }
        } elseif ($ready && !$status['waiting'] && $status['late']) {
            echo '<p>' . esc_html__('The next batch is more than five minutes overdue.', 'yt-news') . '</p>';
        }
        echo '<div style="display:flex;flex-wrap:wrap;align-items:center;gap:8px;margin-top:16px">';
        if ($ready) {
            if ($hold === null && $status['capacity'] && $status['due_count'] && RehearsalQueue::canRun()) {
                $limit = min($status['capacity'], $status['due_count']);
                self::form($campaign, 'run', $generation, sprintf(__('Simulate next batch (up to %d)', 'yt-news'), $limit), $limit);
            }
            self::form($campaign, 'pause', $generation, __('Pause rehearsal', 'yt-news'));
        } elseif (!$restoring && $status['available']) {
            self::form($campaign, 'resume', $generation, __('Resume rehearsal', 'yt-news'));
        }
        echo '<a href="' . esc_url(self::url($campaign)) . '">' . esc_html__('Refresh status', 'yt-news') . '</a></div><hr>';
        if (Foundation::alpha() && $ready && $hold === null && !$status['drill'] && $status['capacity'] && $status['due_count']
            && RehearsalQueue::canRecover()) { self::drill($campaign, $generation); }
        self::form($campaign, 'stop', $generation, __('Stop rehearsal', 'yt-news'));
    }
}
