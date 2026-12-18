<?php
declare(strict_types=1);
namespace YTNews;
if (!defined('ABSPATH')) { exit; }

/** Campaign-local controls for the manual simulation. No worker runs on page load. */
final class RehearsalAdmin
{
    private const ACTION = 'yt_news_rehearsal_queue';
    private const OPERATIONS = ['init','stage','run','pause','resume','stop'];

    public function __construct(private RehearsalQueue $queue) {}

    public function register(): void
    {
        add_action('admin_post_' . self::ACTION, [$this, 'handle']);
    }

    private static function url(string $campaign): string
    {
        return add_query_arg(['page'=>CampaignAdmin::SLUG, 'campaign'=>$campaign], admin_url('admin.php')) . '#yt-news-queue';
    }

    private static function field(string $key): string
    {
        $value = $_POST[$key] ?? null;
        return is_string($value) && strlen($value) <= 64 ? wp_unslash($value) : '';
    }

    private static function nonce(string $campaign, string $operation, int $generation, string $request): string
    {
        return implode('|', [self::ACTION, get_current_user_id(), $campaign, $operation, $generation, $request]);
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

    public function handle(): never
    {
        NewsletterPreview::headers();
        $campaign = self::field('campaign');
        $operation = self::field('operation');
        $request = self::field('request_id');
        $generation = self::field('generation');
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || self::field('action') !== self::ACTION
            || !Campaigns::validId($campaign) || !Campaigns::validId($request)
            || !in_array($operation, self::OPERATIONS, true) || (int)$generation < 0 || (string)(int)$generation !== $generation
            || !RehearsalQueue::allowed() || ($operation === 'init' && !Access::can(Access::SETUP))
            || ($operation === 'run' && !RehearsalQueue::canRun())
            || !wp_verify_nonce(self::field('_wpnonce'), self::nonce($campaign, $operation, (int)$generation, $request))) {
            self::fail(__('Permission denied.', 'yt-news'), 403);
        }
        if (in_array($operation, ['resume','stop'], true) && self::field('ack') !== 'yes') {
            self::fail(__('Confirm your choice before resuming or stopping the rehearsal.', 'yt-news'), 422, $campaign);
        }
        if ($operation === 'init') {
            if (!$this->queue->initialize($campaign)) {
                self::fail(__('Rehearsal queue storage is unavailable.', 'yt-news'), 422, $campaign);
            }
        } else {
            $result = $this->queue->apply($campaign, $operation, (int)$generation, $request);
            if (!in_array($result, ['ok','replay'], true)) {
                self::fail(match ($result) {
                    'rate' => __('The site reached its rehearsal limit. Wait for capacity before running another batch.', 'yt-news'),
                    'early' => __('The approved rehearsal time has not arrived yet.', 'yt-news'),
                    'stale' => __('Pause the rehearsal and review the remaining work before resuming.', 'yt-news'),
                    'conflict' => __('This request is out of date. Check the current counts before choosing another action.', 'yt-news'),
                    default => __('The action could not be confirmed. Check the queue, audience and images before trying again.', 'yt-news'),
                }, 409, $campaign);
            }
        }
        if (!wp_safe_redirect(self::url($campaign), 303)) { self::fail(__('Permission denied.', 'yt-news'), 403); }
        exit;
    }

    private static function form(string $campaign, string $operation, int $generation, string $label): void
    {
        $request = wp_generate_uuid4();
        $fields = [
            'action'=>self::ACTION, 'campaign'=>$campaign, 'operation'=>$operation,
            'generation'=>(string)$generation, 'request_id'=>$request,
            '_wpnonce'=>wp_create_nonce(self::nonce($campaign, $operation, $generation, $request)),
        ];
        echo '<form id="yt-news-queue-' . esc_attr($operation) . '" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        foreach ($fields as $name => $value) {
            echo '<input type="hidden" name="' . esc_attr($name) . '" value="' . esc_attr($value) . '">';
        }
        $ack = match ($operation) {
            'resume' => __('I reviewed the approved time and the remaining work.', 'yt-news'),
            'stop' => __('Cancel all pending work permanently. This rehearsal cannot resume.', 'yt-news'),
            default => '',
        };
        if ($ack !== '') {
            echo '<p><label><input type="checkbox" name="ack" required value="yes"> ' . esc_html($ack) . '</label></p>';
        }
        $class = in_array($operation, ['stage','run'], true) ? 'button button-primary' : 'button';
        echo '<button type="submit" class="' . esc_attr($class) . '">' . esc_html($label) . '</button></form>';
    }

    public function screen(string $campaign, bool $approved): void
    {
        if (!RehearsalQueue::allowed()) { return; }
        $installed = get_option(RehearsalStorage::STATE, false) !== false;
        $status = $installed ? $this->queue->status($campaign) : null;
        if (!$approved && !is_array($status)) { return; }
        echo '<section id="yt-news-queue" aria-labelledby="yt-news-queue-heading" tabindex="-1" '
            . 'style="max-width:980px;background:white;padding:20px;margin-bottom:16px;border:1px solid #dcdcde;scroll-margin-top:48px">'
            . '<h2 id="yt-news-queue-heading">' . esc_html__('Rehearsal queue', 'yt-news') . '</h2><p>'
            . esc_html__('Batches run only when requested. This simulation never sends email.', 'yt-news') . '</p>';
        if (is_array($status)) {
            self::progress($campaign, $status);
        } elseif (!$installed && Access::can(Access::SETUP)) {
            self::form($campaign, 'init', 0, __('Initialize rehearsal queue storage', 'yt-news'));
        } elseif ($installed && $status === null) {
            self::form($campaign, 'stage', 0, __('Queue the approved test audience', 'yt-news'));
        } else {
            echo '<p>' . esc_html__('Rehearsal queue storage is unavailable.', 'yt-news') . '</p>';
        }
        echo '</section>';
    }

    private static function progress(string $campaign, array $status): void
    {
        $state = match ($status['state']) {
            'ready' => match (true) {
                !$status['available'] || $status['stale'] || (!$status['scheduled'] && !$status['capacity']) => __('On hold', 'yt-news'),
                $status['scheduled'] => __('Scheduled', 'yt-news'),
                default => __('Ready', 'yt-news'),
            },
            'paused' => __('Paused', 'yt-news'),
            'stopped' => __('Stopped', 'yt-news'),
            'complete' => __('Complete', 'yt-news'),
            default => __('Unavailable', 'yt-news'),
        };
        echo '<p><strong>' . esc_html($state) . '</strong> · ' . esc_html__('Approved time', 'yt-news') . ' '
            . esc_html($status['due']) . ' UTC</p><table class="widefat striped" style="max-width:480px">'
            . '<caption class="screen-reader-text">' . esc_html__('Test recipients by status', 'yt-news') . '</caption><tbody>';
        $labels = ['pending'=>__('Pending', 'yt-news'), 'simulated'=>__('Simulated', 'yt-news'),
            'excluded'=>__('Excluded', 'yt-news'), 'cancelled'=>__('Cancelled', 'yt-news')];
        foreach ($labels as $key => $label) {
            echo '<tr><th scope="row">' . esc_html($label) . '</th><td>' . (int)$status[$key] . '</td></tr>';
        }
        echo '</tbody></table>';
        if (!in_array($status['state'], ['ready','paused'], true)) { return; }
        $generation = $status['generation'];
        $ready = $status['state'] === 'ready';
        if (!$status['available']) {
            echo '<p>' . esc_html__('The approval is unavailable. Pending work cannot run.', 'yt-news') . '</p>';
        } elseif ($ready && $status['stale']) {
            echo '<p>' . esc_html__('More than 24 hours have passed. Pause the rehearsal and review it before resuming.', 'yt-news') . '</p>';
        } elseif ($ready && !$status['scheduled'] && !$status['capacity']) {
            if ($status['refresh']) {
                echo '<p>' . sprintf(esc_html__('The site has reached its rehearsal limit. Refresh the status at %s UTC.', 'yt-news'),
                    esc_html($status['refresh'])) . '</p>';
            } else {
                echo '<p>' . esc_html__('The site has no verified capacity for another batch. Check the queue again later.', 'yt-news') . '</p>';
            }
        } elseif ($ready && $status['late']) {
            echo '<p>' . esc_html__('The next batch is more than five minutes overdue.', 'yt-news') . '</p>';
        }
        echo '<div style="display:flex;flex-wrap:wrap;align-items:center;gap:8px;margin-top:16px">';
        if ($ready) {
            if ($status['capacity'] && RehearsalQueue::canRun()) {
                $limit = min(RehearsalLedger::BATCH, $status['pending']);
                self::form($campaign, 'run', $generation, sprintf(__('Simulate next batch (up to %d)', 'yt-news'), $limit));
            }
            self::form($campaign, 'pause', $generation, __('Pause rehearsal', 'yt-news'));
        } elseif ($status['available']) {
            self::form($campaign, 'resume', $generation, __('Resume rehearsal', 'yt-news'));
        }
        echo '<a href="' . esc_url(self::url($campaign)) . '">' . esc_html__('Refresh status', 'yt-news') . '</a></div><hr>';
        self::form($campaign, 'stop', $generation, __('Stop rehearsal', 'yt-news'));
    }
}
