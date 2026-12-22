<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/** Private, read-only history of the site's recent test results. */
final class EmailTestReports
{
    private static function allowed(): bool
    {
        return Access::can(Access::ACTIVITY) && DeliverySettings::allowed() && Access::can(Access::TEST)
            && in_array('administrator', wp_get_current_user()->roles, true);
    }

    /** Used only on delivery screens that have already passed the restore check. */
    public static function link(): void
    {
        if (!self::allowed()) { return; }
        echo '<a id="yt-news-email-results-link" href="'
            . esc_url(admin_url('admin.php?page=yt-news-activity#yt-news-email-results')) . '">'
            . esc_html__('Recent email tests', 'yt-news') . '</a>';
    }

    public static function screen($db): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET' || !self::allowed() || !RestoreGuard::open($db)) { return; }
        $activity = RehearsalBudget::testActivity($db);
        $state = $activity === null ? 'unavailable' : ($activity['entries'] ? 'ready' : 'empty');
        echo '<section id="yt-news-email-results" tabindex="-1" aria-labelledby="ytn-email-results-title" data-state="'
            . esc_attr($state) . '"><div class="ytn-results-heading"><h2 id="ytn-email-results-title">'
            . esc_html__('Recent email tests', 'yt-news') . '</h2><a id="yt-news-email-settings-link" href="'
            . esc_url(admin_url('admin.php?page=yt-news-settings#yt-news-delivery-settings')) . '">'
            . esc_html__('Email delivery settings', 'yt-news') . '</a></div>';
        if ($activity === null) {
            echo '<p>' . esc_html__('Test history is unavailable. Check your inbox and mail logs before trying again.', 'yt-news') . '</p>';
        } else {
            if ($activity['entries']) {
                self::results($activity['entries']);
            } else {
                echo '<p>' . esc_html__('No email test results recorded in the last hour.', 'yt-news') . '</p>';
            }
            if ($activity['hour']) {
                echo '<p class="description ytn-test-slots">' . sprintf(
                    esc_html__('This site used %1$d of %2$d test slots in the last minute and %3$d of %4$d in the last hour.', 'yt-news'),
                    $activity['minute'], $activity['minute_limit'], $activity['hour'], $activity['hour_limit']
                );
                if ($activity['hour'] > count($activity['entries'])) {
                    echo ' ' . esc_html__('Downloads and confirmation rehearsals also use slots.', 'yt-news');
                }
                echo '</p>';
            }
        }
        echo '</section>';
    }

    private static function results(array $entries): void
    {
        $labels = [
            'accepted'=>__('Accepted', 'yt-news'),
            'failed'=>__('Failed', 'yt-news'),
            'uncertain'=>__('Uncertain', 'yt-news'),
            'local'=>__('Local checks', 'yt-news'),
        ];
        $counts = array_count_values(array_column($entries, 'result'));
        $counts['local'] = ($counts['local-wordpress'] ?? 0) + ($counts['local-smtp'] ?? 0);
        echo '<p class="description">' . esc_html__('Site-wide results from the last hour', 'yt-news') . '</p>'
            . '<dl class="ytn-result-counts">';
        foreach ($labels as $key=>$label) {
            echo '<div><dt>' . esc_html($label) . '</dt><dd>' . (int)($counts[$key] ?? 0) . '</dd></div>';
        }
        echo '</dl>';
        if (isset($counts['uncertain'])) {
            echo '<p class="ytn-test-warning">' . esc_html__('An uncertain test may still be running or may have gone through. Check the inbox and mail logs before starting another test.', 'yt-news') . '</p>';
        }
        if (isset($counts['accepted'])) {
            echo '<p>' . esc_html__('Accepted means the mail service took the message for processing. Check the inbox or spam folder to confirm delivery.', 'yt-news') . '</p>';
        }
        if (isset($counts['failed'])) {
            echo '<p>' . esc_html__('For a failed test, check the saved delivery method and mail settings.', 'yt-news') . '</p>';
        }
        $labels['local-wordpress'] = __('Local check · WordPress mail', 'yt-news');
        $labels['local-smtp'] = __('Local check · Dedicated SMTP', 'yt-news');
        $zone = wp_timezone();
        echo '<details id="yt-news-test-history"><summary>' . esc_html__('View test history', 'yt-news') . '</summary>';
        if ($counts['local']) {
            echo '<p>' . esc_html__('Local checks prepare a sample without sending email.', 'yt-news') . '</p>';
        }
        echo '<table class="widefat striped"><caption>' . sprintf(
            esc_html__('Start times in the site time zone (%s)', 'yt-news'), esc_html($zone->getName())
        ) . '</caption><thead><tr><th scope="col">' . esc_html__('Started', 'yt-news') . '</th><th scope="col">'
            . esc_html__('Result', 'yt-news') . '</th></tr></thead><tbody>';
        foreach ($entries as $entry) {
            $stamp = $entry['time'];
            echo '<tr data-result="' . esc_attr($entry['result']) . '"><td><time datetime="'
                . esc_attr(gmdate('Y-m-d\TH:i:s\Z', $stamp)) . '">'
                . esc_html(wp_date('j M Y, H:i:s', $stamp, $zone)) . '</time></td><td>'
                . esc_html($labels[$entry['result']]) . '</td></tr>';
        }
        echo '</tbody></table></details>';
    }
}
