# Alpha 110 · Send to a small group

Install over Alpha 109. An administrator can send an approved newsletter to one person or to a group of two to five confirmed subscribers. Both Easy and Advanced offer this choice. The first real attempt fixes the delivery choice for the saved mailing. Existing attempts stay closed. Updating the plugin never sends a newsletter.

## First run

Use two confirmed inboxes you control. Keep the site's usual WordPress mail plugin enabled if it handles delivery. You can also use the dedicated SMTP connection selected for the mailing.

1. Preview the draft and choose **Select recipients**. Choose lists, **Review subscribers** and **Save selection**. Include both inboxes. Check the HTML and plain text.
2. Under **Review and send**, expand **Send to a small group**. Type two to five different confirmed addresses from the selection, one per line, in the order you want to see in results.
3. Approve this newsletter if prompted. Choose **Review group delivery**. Leave the page open while YT News completes any outstanding checks for the full selection. Checks use the site allowance and send nothing. Existing completed checks carry over.
4. Review the subject, sender, reply address, delivery method and each address. This private confirmation lasts ten minutes. Choose **Back without sending** to cancel. If you edit the group, review it again.
5. To send, tick the final checkbox and choose the send button showing the recipient count. Only the listed people receive individual copies. Each message has its own message ID and personal unsubscribe links.

**Advanced checks → Check a small group** still runs the [Alpha 109 simulation](M04-alpha.109-small-group-checks.md). Completing a simulation never starts delivery. There is no automatic follow-up to the rest of the list.

## Find the results

Open **Reports → Newsletter deliveries**. The report shows recent mailings and a separate numbered result for each group member, in the order confirmed. It omits email addresses. For an older result open **Newsletters → Saved mailings → Open mailing** in Easy or **Campaigns → Open campaign** in Advanced. Choose **View recipients and results** to see the addresses privately while the approval is current.

**Accepted by mail service** means the mail service took the message for processing. Only the recipient can confirm inbox arrival. For a first run, compare both messages, check the reply address and open the personal unsubscribe pages to verify the available choices. Opening a page leaves the subscription unchanged.

## When delivery pauses

- After a successful handoff, YT News can pause before the next person if the time allowance or site limit is reached. Wait for capacity if necessary. The administrator who started the group can reopen the mailing, choose **Review remaining recipients**, check the remaining addresses and confirm again. No earlier attempt is repeated.
- If a message was rejected, its result is missing or uncertain, or a check stopped the attempt, the group stops. Check the mail log before taking any further action. Refreshing the page cannot resend a copy. There is no automatic retry or fallback mail method.
- A changed approval, permission, subscriber consent or sender can block delivery. A restore hold also blocks sending. Resolve the underlying issue and inspect recorded results before considering a new mailing. A new mailing has separate delivery records, so first exclude anyone who might already have received the message.

## How the limit is enforced

The single and group paths share one protected delivery record per mailing. The first committed attempt fixes the ordered group. The record uses references to the approved subscribers and stores no additional email addresses. Each attempt reserves its own allowance and records its intent before contacting the mail service. The next person can be attempted only after a recorded acceptance. A clean pause leaves the remaining people untouched.

The group uses the existing storage and approval checks. YT News checks consent and mail settings again before each handoff. A previous confirmation cannot override an updated result or restore state. Full-list and scheduled delivery remain disabled.

## Verification

The installable ZIP passed 421 checks in 21 targeted test groups, including fixture setup. The five new group delivery tests account for 84 of those checks. This is a focused regression run. Live delivery to external mail servers remains untested.

- Separate runs for three, four and five of 22 subscribers handed off only the chosen copies, in the confirmed order. The local recorder captured distinct envelopes, message IDs and unsubscribe links. A separate two-person run verified that withdrawing consent closed the private address view while preserving the recorded results.
- Concurrent group and single submissions, repeated or expired forms, changed permissions, lost transport replies, a failed write and an interrupted second attempt did not initiate additional copies. Reducing the available allowance to one slot paused after one acceptance. A new review could send only the second copy.
- Upgrading from Alpha 109 preserved previous simulations without sending. The restore test advanced the local timer after the first acceptance, blocked the stale form, resumed only the untouched reader after review and kept an incomplete restore on hold.
- WP Mail SMTP 4.11.0 applied the forced sender and retained the original reply address. Dedicated SMTP produced separate envelopes with no fallback. Changes to the sender or connection after review prevented handoff. Local recorders handled all mail. No external email was sent.
- Offline Chromium 156 covered English Easy on desktop with JavaScript disabled and Dutch Advanced on a mobile viewport with touch controls. The single-recipient browser test initially failed when opening Advanced checks after a cancellation. The test now waits for navigation to the expected return link to finish before opening the section. The disposable site used WordPress 7.0, YOOtheme Pro 5.0.59, PHP 8.4.27 and MySQL 8.4.13.

All 110 PHP files passed syntax checks. The Dutch catalog contains 2,099 translated messages. All 117 installer files matched the checked sources. See [test instructions](../tests/editor/README.md#delivery-to-a-small-group).

| Test group | Passed |
| --- | ---: |
| `help-browser` | 55 |
| `interface-mode-browser` | 14 |
| `newsletter-delivery-history` | 13 |
| `newsletter-delivery-reports` | 13 |
| `newsletter-delivery-reports-browser` | 16 |
| `newsletter-group` | 23 |
| `newsletter-group-browser` | 18 |
| `newsletter-group-delivery` | 25 |
| `newsletter-group-delivery-browser` | 20 |
| `newsletter-group-delivery-faults` | 18 |
| `newsletter-group-delivery-routes` | 11 |
| `newsletter-group-delivery-upgrade` | 10 |
| `newsletter-group-faults` | 16 |
| `newsletter-group-timing` | 6 |
| `newsletter-guided` | 19 |
| `newsletter-optimization-upgrade` | 11 |
| `newsletter-single` | 17 |
| `newsletter-single-browser` | 16 |
| `newsletter-single-faults` | 12 |
| `newsletter-single-routes` | 28 |
| `wp-upgrade` | 60 |
| **Total** | **421** |

Installer SHA-256

`5037fa43cff1fd55ab52509ef07f1b6010d7e3aa51b4c95d12daa2ea96574154`
