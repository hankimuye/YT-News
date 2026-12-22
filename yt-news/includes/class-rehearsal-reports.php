<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/** Read-only projections of the queue. Never infer delivery from a simulation. */
final class RehearsalReports
{
    private const PAGE_SIZE = 10;

    public static function url(array $query = []): string
    {
        return add_query_arg(['page'=>'yt-news-activity'] + $query, admin_url('admin.php')) . '#yt-news-rehearsals';
    }

    /** The first event fixes queue order even as later batches arrive. Read only the visible page. */
    private static function page($db, array $query): array|false
    {
        $single = isset($query['rehearsal']);
        $newer = isset($query['newer']);
        $id = $query ? reset($query) : null;
        if (count($query) > 1 || ($query && (!is_string($id) || !Campaigns::validId($id)))) { return false; }
        $storage = new RehearsalStorage($db);
        if ($storage->absent()) { return $query ? false : []; }
        $foundation = new Foundation($db);
        $campaigns = new Campaigns($db, $foundation);
        if (!$storage->ready() || !$campaigns->readiness()) { return false; }
        $queueTable = $db->prefix . 'yt_news_rehearsal_queue';
        $mailTable = $db->prefix . 'yt_news_campaigns';
        $condition = '';
        $args = [$queueTable, $mailTable];
        if ($single) {
            $condition = ' AND q.campaign_id=%s';
            $args[] = $id;
        } elseif ($query) {
            $time = $db->get_var($db->prepare(
                'SELECT occurred_at FROM %i WHERE campaign_id=%s AND generation=1', $queueTable, $id
            ));
            if (!is_string($time) || $db->last_error !== '') { return false; }
            $op = $newer ? '>' : '<';
            $condition = " AND (q.occurred_at $op %s OR (q.occurred_at=%s AND q.campaign_id $op %s))";
            array_push($args, $time, $time, $id);
        }
        $order = $newer ? 'ASC' : 'DESC';
        $args[] = self::PAGE_SIZE + 1;
        $rows = $db->get_results($db->prepare(
            "SELECT q.campaign_id AS id,q.occurred_at,c.subject,c.draft_revision
             FROM %i q JOIN %i c ON c.id=q.campaign_id
             WHERE q.generation=1 AND c.state='draft' $condition
             ORDER BY q.occurred_at $order,q.campaign_id $order LIMIT %d", ...$args
        ), ARRAY_A);
        if (!is_array($rows) || $db->last_error !== '') { return false; }
        if (!$rows) { return $query ? false : []; }
        $more = count($rows) > self::PAGE_SIZE;
        if ($more) { array_pop($rows); }
        if ($newer) { $rows = array_reverse($rows); }
        foreach ($rows as $row) {
            if (!Campaigns::validId($row['id'])) { return false; }
        }
        // Reuse the queue's journal verification, including its isolation of a damaged event.
        $audience = new CampaignAudience($db, $foundation, $campaigns);
        $approvals = new CampaignApprovals($db, $campaigns, $audience);
        $queue = new RehearsalQueue($db, $campaigns, $audience, $approvals);
        $statuses = $queue->summaries(array_column($rows, 'id'));
        return [
            'rows'=>$rows, 'statuses'=>$statuses,
            'older'=>!$single && ($newer || $more), 'newer'=>!$single && ($newer ? $more : (bool)$query),
        ];
    }

    public static function filters(array $input): array
    {
        return array_intersect_key($input, ['older'=>true, 'newer'=>true, 'rehearsal'=>true]);
    }

    /** A filtered report has its own view, separate from the site's unrelated journal controls. */
    public static function screen($db, array $input): bool
    {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET' || !Access::can(Access::ACTIVITY)
            || !RehearsalQueue::allowed()) { return false; }
        $query = self::filters($input);
        $old = $db->suppress_errors(true);
        try { $page = self::page($db, $query); }
        finally { $db->suppress_errors($old); }
        echo '<section id="yt-news-rehearsals" tabindex="-1" aria-labelledby="ytn-results-title">'
            . '<div class="ytn-results-heading"><h2 id="ytn-results-title">' . esc_html__('Rehearsal results', 'yt-news') . '</h2>';
        if ($query) {
            echo '<a href="' . esc_url(self::url()) . '">' . esc_html__('All rehearsals', 'yt-news') . '</a>';
        }
        echo '</div>';
        if ($page === false) {
            echo '<p>' . (InterfaceMode::advanced() ? esc_html__('These results are unavailable. Check the mailing under Campaigns.','yt-news') : esc_html__('These results are unavailable. Check the mailing under Saved mailings.', 'yt-news')) . '</p>';
        } elseif (!$page) {
            echo '<p>' . esc_html__('No rehearsals queued yet. Approve a saved selection and add it to the queue to see results here.', 'yt-news') . '</p>';
            if (get_option(Campaigns::STATE, false) !== false) {
                echo '<a class="button" href="' . esc_url(admin_url('admin.php?page=' . CampaignAdmin::SLUG)) . '">'
                    . esc_html(CampaignAdmin::historyLabel()) . '</a>';
            }
        } else {
            echo '<p>' . esc_html__('These counts describe a simulation. No email was sent to subscribers.', 'yt-news') . '</p>';
            $rows = $page['rows'];
            $single = isset($query['rehearsal']);
            foreach ($rows as $row) {
                self::result($row, $page['statuses'][$row['id']] ?? false, $single);
            }
            if ($page['newer'] || $page['older']) {
                echo '<nav aria-label="' . esc_attr__('Rehearsal results', 'yt-news') . '">';
                if ($page['newer']) {
                    echo '<a class="button" href="' . esc_url(self::url(['newer'=>$rows[0]['id']])) . '">'
                        . esc_html__('Newer rehearsals', 'yt-news') . '</a>';
                }
                if ($page['older']) {
                    echo '<a class="button" href="' . esc_url(self::url(['older'=>end($rows)['id']])) . '">'
                        . esc_html__('Older rehearsals', 'yt-news') . '</a>';
                }
                echo '</nav>';
            }
        }
        echo '</section>';
        return (bool)$query;
    }

    private static function result(array $row, array|false $status, bool $single): void
    {
        $id = $row['id'];
        $name = RecordNames::read('campaign', $id, $row['subject'])['name'];
        echo '<article class="ytn-result" id="yt-news-rehearsal-' . esc_attr($id) . '">'
            . '<div class="ytn-results-heading"><h3><bdi>' . NewsletterPreview::literal($name) . '</bdi></h3>';
        if (!$status) {
            echo '<strong>' . esc_html__('Queue status unavailable', 'yt-news') . '</strong></div></article>';
            return;
        }
        echo '<strong class="ytn-result-status">' . esc_html(RehearsalAdmin::state($status)) . '</strong></div>'
            . '<p class="description">' . sprintf(esc_html__('Revision %d', 'yt-news'), (int)$row['draft_revision'])
            . ' · ' . esc_html__('Queued', 'yt-news') . ' <bdi dir="ltr">' . esc_html($row['occurred_at']) . ' UTC</bdi>';
        if ($status['drill']) { echo ' · <strong>' . esc_html__('Failure drill', 'yt-news') . '</strong>'; }
        echo '</p>';
        // Only mutually exclusive recipient states contribute to the total. Attempts include retries.
        $labels = RehearsalAdmin::countLabels($status);
        $total = array_sum(array_intersect_key($status, $labels));
        echo '<dl class="ytn-result-counts"><div><dt>' . esc_html__('Test recipients', 'yt-news') . '</dt><dd>' . (int)$total . '</dd></div>';
        foreach ($labels as $key=>$label) {
            if (!$single && !$status[$key] && !in_array($key, ['pending','simulated','excluded'], true)) { continue; }
            echo '<div><dt>' . esc_html($label) . '</dt><dd>' . (int)$status[$key] . '</dd></div>';
        }
        echo '</dl>';
        if ($single) {
            echo '<p>' . esc_html__('Approved time', 'yt-news') . ' · <bdi dir="ltr">' . esc_html($status['due']) . ' UTC</bdi>'
                . ' · ' . esc_html__('Simulated attempts', 'yt-news') . ' · ' . (int)$status['attempts'] . '</p>';
            if ($status['retry'] || $status['drill']) {
                echo '<p>' . esc_html__('A retry adds an attempt without adding another recipient.', 'yt-news') . '</p>';
            }
            if ($status['excluded']) {
                echo '<p>' . esc_html__('Excluded recipients qualified at approval but no longer qualified when checked again.', 'yt-news') . '</p>';
            }
            if ($status['uncertain']) {
                echo '<p>' . esc_html__('Uncertain results are held permanently and cannot be retried.', 'yt-news') . '</p>';
            }
        }
        echo '<div class="ytn-result-links">';
        if (!$single) {
            echo '<a href="' . esc_url(self::url(['rehearsal'=>$id])) . '">' . esc_html__('View report', 'yt-news') . '</a>';
        }
        echo '<a href="' . esc_url(CampaignAdmin::reviewUrl($id) . '#yt-news-queue') . '">'
            . esc_html__('Open rehearsal', 'yt-news') . '</a></div></article>';
    }
}
