<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/** Read-only summaries. These actions navigate to existing pages and never repeat a handoff. */
final class NewsletterDeliveryReports
{
    public static function link(): void
    {
        global $wpdb;
        if (!NewsletterDeliveryHistory::allowed() || !RestoreGuard::open($wpdb)) { return; }
        echo '<p><a id="yt-news-delivery-results-link" href="'
            . esc_url(admin_url('admin.php?page=yt-news-activity#yt-news-delivery-results')) . '">'
            . esc_html__('View newsletter deliveries', 'yt-news') . '</a></p>';
    }

    private static function label(string $status): string
    {
        return match ($status) {
            'group' => __('Group delivery', 'yt-news'),
            'dispatch' => __('Background delivery', 'yt-news'),
            'queued' => __('Scheduled', 'yt-news'),
            'paused' => __('Paused', 'yt-news'),
            'complete' => __('Finished', 'yt-news'),
            'cancelled' => __('Cancelled', 'yt-news'),
            'held' => __('Needs review', 'yt-news'),
            'skipped' => __('Skipped', 'yt-news'),
            'transient' => __('Temporary failure', 'yt-news'),
            'waiting' => __('Not attempted', 'yt-news'),
            'accepted' => __('Accepted by mail service', 'yt-news'),
            'pending' => __('Awaiting a result', 'yt-news'),
            'uncertain' => __('Outcome uncertain', 'yt-news'),
            'blocked' => __('Blocked before sending', 'yt-news'),
            'stopped' => __('Stopped before sending', 'yt-news'),
            'rejected' => __('Mail service reported failure', 'yt-news'),
            default => __('Result unverified', 'yt-news'),
        };
    }

    public static function badge(string $status): void
    {
        echo '<span class="ytn-delivery-status" data-delivery-status="' . esc_attr($status) . '">'
            . esc_html(self::label($status)) . '</span>';
    }

    public static function screen($db): void
    {
        if (!NewsletterDeliveryHistory::allowed() || !RestoreGuard::open($db)) { return; }
        $entries = NewsletterDeliveryHistory::recent($db);
        $state = $entries === false ? 'unavailable' : ($entries ? 'ready' : 'empty');
        echo '<section id="yt-news-delivery-results" tabindex="-1" aria-labelledby="ytn-deliveries-title" data-state="'
            . esc_attr($state) . '"><h2 id="ytn-deliveries-title">' . esc_html__('Newsletter deliveries', 'yt-news') . '</h2>';
        if ($entries === false) {
            echo '<p role="alert">' . esc_html__('Delivery history is unavailable. Check the mail log before taking further action.', 'yt-news') . '</p>';
        } elseif (!$entries) {
            echo '<p>' . esc_html__('No newsletter delivery attempts recorded. Test emails and rehearsals are listed separately.', 'yt-news') . '</p>';
        } else {
            echo '<p>' . esc_html__('Up to 10 recent mailings, newest first. Group deliveries show each recipient separately. Test emails and rehearsals are excluded.', 'yt-news') . '</p>';
            $shown = 0;
            foreach ($entries as $id => $entry) {
                if ($shown === 3) {
                    echo '<details class="ytn-earlier"><summary>'
                        . sprintf(esc_html__('Earlier attempts (%d)', 'yt-news'), count($entries) - 3) . '</summary>';
                }
                self::result($id, $entry);
                $shown++;
            }
            if ($shown > 3) { echo '</details>'; }
        }
        echo '</section>';
    }

    private static function result(string $id, array $entry): void
    {
        $status = $entry['status'];
        echo '<article class="ytn-result ytn-delivery" data-delivery-status="' . esc_attr($status) . '">';
        if ($status === 'invalid') {
            echo '<h3>' . esc_html(self::label($status)) . '</h3><p>'
                . esc_html__('The record could not be verified. Check the mail log before taking further action.', 'yt-news')
                . '</p></article>';
            return;
        }
        echo '<div class="ytn-results-heading"><h3><bdi>' . NewsletterPreview::literal($entry['name']) . '</bdi></h3>';
        self::badge($entry['state']??$status);
        $route = $entry['route'] === 'wordpress' ? __('WordPress mail', 'yt-news') : __('Dedicated SMTP', 'yt-news');
        echo '</div><p class="description">' . sprintf(esc_html__('Revision %d', 'yt-news'), $entry['revision'])
            . ' · ' . esc_html($route) . ' · ' . ($status==='dispatch' ? esc_html__('Confirmed', 'yt-news') : esc_html__('Started', 'yt-news')) . ' <time dir="ltr" datetime="'
            . esc_attr(gmdate('Y-m-d\TH:i:s\Z', $entry['started'])) . '">'
            . esc_html(gmdate('Y-m-d H:i:s', $entry['started'])) . ' UTC</time></p>';
        if ($status === 'group') { NewsletterGroupDelivery::results($entry['results']); }
        if ($status === 'dispatch') { NewsletterDispatchAdmin::results($entry); }
        $note = match ($status) {
            'group','dispatch' => '',
            'accepted' => __('The mail service accepted the newsletter for processing. Inbox delivery is unconfirmed.', 'yt-news'),
            'pending' => __('Check again later. If the result stays unknown, check the mail log before taking further action.', 'yt-news'),
            'stopped' => __('The final checks stopped this attempt before sending. Review the approval and current consent.', 'yt-news'),
            'blocked' => __('The mail setup blocked this attempt before sending. Check the delivery settings.', 'yt-news'),
            'rejected' => __('The mail service reported a failure. Check the mail log before taking further action.', 'yt-news'),
            default => __('The result is uncertain. The newsletter may have gone out. Check the mail log before taking further action.', 'yt-news'),
        };
        if ($note !== '') { echo '<p>' . esc_html($note) . '</p>'; }
        echo '<a class="ytn-delivery-open" href="'
            . esc_url(CampaignAdmin::reviewUrl($id) . '#yt-news-single-delivery') . '">'
            . (InterfaceMode::advanced() ? esc_html__('Open campaign', 'yt-news') : esc_html__('Open mailing', 'yt-news'))
            . '<span class="screen-reader-text"> ' . NewsletterPreview::literal($entry['name']) . '</span></a></article>';
    }
}
