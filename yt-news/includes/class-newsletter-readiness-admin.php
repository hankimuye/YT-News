<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/** Show only aggregate checks. No result can start a batch or authorize a delivery. */
final class NewsletterReadinessAdmin
{
    public static function panel(?array $report,bool $requested,\Closure $form): void
    {
        echo '<section id="yt-news-delivery-readiness" class="ytn-readiness" tabindex="-1" aria-labelledby="ytn-readiness-heading"';
        if ($report) { echo ' data-readiness="'.($report['passed']?'passed':'attention').'"'; }
        echo '><div class="ytn-review-head"><h3 id="ytn-readiness-heading">'
            .esc_html__('Delivery readiness','yt-news').'</h3>';
        $form();
        echo '</div>';
        if (!$report) {
            echo '<p>'.($requested
                ? esc_html__('This check link is no longer valid. Run the check again.','yt-news')
                : esc_html__('Check the approved newsletter, current consent and simulation results. No email goes out.','yt-news')).'</p>';
        } else {
            self::results($report);
        }
        echo '</section>';
    }

    private static function results(array $report): void
    {
        $labels=[
            'approval'=>__('Approval record','yt-news'),
            'audience'=>__('Recipients and consent','yt-news'),
            'delivery'=>__('Content and sender','yt-news'),
            'messages'=>__('Individual emails','yt-news'),
            'queue'=>__('Simulation results','yt-news'),
            'automatic'=>__('Automatic simulation','yt-news'),
            'limits'=>__('Sending limits','yt-news'),
        ];
        echo '<p class="ytn-readiness-status" role="status"><strong>'
            .($report['passed'] ? esc_html__('Local checks passed','yt-news') : esc_html__('Action needed','yt-news'))
            .'</strong></p><dl>';
        foreach ($labels as $key=>$label) {
            $result=$report['checks'][$key];
            $status=match ($result) {
                'pass'=>__('Passed','yt-news'),
                'unchecked'=>__('Not checked','yt-news'),
                'wait','running','other'=>__('Wait','yt-news'),
                default=>__('Review','yt-news'),
            };
            echo '<div data-check="'.esc_attr($key).'" data-result="'.esc_attr($result).'"><dt>'
                .esc_html($label).' <span>'.esc_html($status).'</span></dt><dd>'
                .esc_html(self::detail($key,$result,$report['counts'])).'</dd></div>';
        }
        echo '</dl><p><strong>'.esc_html__('Delivery requires separate confirmation.','yt-news').'</strong> '
            .esc_html__('This check sends nothing and uses no sending slots. Use a separate test email to check your inbox.','yt-news').'</p>';
    }

    private static function detail(string $key,string $result,array $counts): string
    {
        if ($result==='unchecked') {
            return __('Resolve the reported issue and run the check again.','yt-news');
        }
        return match ($key.'.'.$result) {
            'approval.pass'=>__('The saved approval matches this newsletter.','yt-news'),
            'approval.access'=>__('Ask an administrator to check your permissions and any restore hold.','yt-news'),
            'approval.changed'=>__('The approval changed during the check. Reopen this mailing.','yt-news'),
            'audience.pass'=>sprintf(__('Approved readers with current consent · %d','yt-news'),$counts['approved']),
            'audience.changed'=>__('The selected audience or its permissions changed. Review current subscribers and approve a new mailing.','yt-news'),
            'delivery.pass'=>__('The content, images, contact page, sender and mail method match the approval.','yt-news'),
            'delivery.sender'=>__('Check the sender, reply and contact addresses in the draft.','yt-news'),
            'delivery.contact'=>__('Choose a published, public page under Settings → Contact.','yt-news'),
            'delivery.images'=>__('A newsletter image changed. Review the draft and approve a new mailing.','yt-news'),
            'delivery.route'=>__('Check Settings → Email delivery and your mail plugin.','yt-news'),
            'delivery.changed'=>__('The approved content or delivery settings changed. Restore them or approve a new mailing.','yt-news'),
            'messages.pass'=>sprintf(__('Emails checked in HTML and plain text · %1$d. Unsubscribe links · %2$d.','yt-news'),
                $counts['messages'],$counts['links']),
            'messages.failed'=>__('Check the individual emails and unsubscribe links. If a message is too large, shorten the draft and try a new mailing.','yt-news'),
            'queue.pass'=>sprintf(__('Readers successfully simulated · %d','yt-news'),$counts['simulated']),
            'queue.missing'=>__('Prepare the delivery queue below, then simulate the whole mailing.','yt-news'),
            'queue.waiting'=>sprintf(__('Simulated %1$d of %2$d. Finish the remaining batches in the delivery queue.','yt-news'),
                $counts['simulated'],$counts['approved']),
            'queue.uncertain'=>__('Wait for the current batch to finish. Review uncertain attempts before choosing Close without retry.','yt-news'),
            'queue.closed'=>__('Some attempts were closed without a result. Use a new mailing for a complete simulation.','yt-news'),
            'queue.skipped'=>__('Some approved readers were skipped. Review current consent and prepare a new mailing.','yt-news'),
            'queue.legacy'=>__('This older simulation lacks individual attempt records. Simulate a new mailing for a complete check.','yt-news'),
            'queue.changed'=>__('The queue changed during this check. Wait for the current batch to finish and check again.','yt-news'),
            'queue.unavailable'=>__('Ask an administrator to check the delivery queue records.','yt-news'),
            'automatic.pass'=>__('No automatic simulation is running.','yt-news'),
            'automatic.running'=>__('Check progress in the delivery queue. If a scheduled check is missing, pause and check WP-Cron.','yt-news'),
            'automatic.other'=>(InterfaceMode::advanced() ? __('Another mailing is running. Open Campaigns to check its progress or pause it.','yt-news') : __('Another mailing is running. Open Saved mailings to check its progress or pause it.','yt-news')),
            'automatic.blocked'=>__('Reopen the mailing. If the problem continues, ask an administrator to check automatic simulation.','yt-news'),
            'limits.pass'=>sprintf(__('Slots available now · %d','yt-news'),$counts['available']),
            'limits.wait'=>sprintf(__('The shared limit is full. Check again at %s or later.','yt-news'),
                wp_date('j M Y, H:i:s \U\T\CP',time()+$counts['wait'],wp_timezone())),
            'limits.unavailable'=>__('Ask an administrator to check the site’s sending limits.','yt-news'),
            default=>__('The approval could not be verified. Reopen the mailing and check the site setup.','yt-news'),
        };
    }
}
