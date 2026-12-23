# Alpha 114 · Delivery to 100 subscribers

Each saved mailing can reach up to 100 confirmed subscribers. Install over Alpha 113 and reopen any group confirmation page. Earlier results carry over. An old confirmation cannot send another copy.

## Choose the recipients

1. In **Review and send**, check the newsletter, sender and reply address. Tick the approval box if shown.
2. For the complete selection of 1 to 100 subscribers, choose **Review saved selection**. The private confirmation lists the addresses alphabetically. To choose a subset or control the order, expand **Send to a small group** and enter 2 to 100 confirmed addresses, one per line. For just one address use **Choose one subscriber**.
3. Keep the page open during the checks. They send no email. Check all recipients and the count on the final button. Choose **Back without sending** to cancel. To send real copies, tick the final box and confirm.

With a selection of more than 100 subscribers, choose the recipients explicitly. YT News never takes the first 100 automatically. The first attempt fixes the group and order for that mailing. You cannot use a second group to extend it.

## Allow time for checks and delivery

At the default site allowance of 20 attempts per minute and 1,000 per hour, a new 100-person selection needs 100 checks and up to 100 individual email attempts. Allow several minutes for each stage. Other mailings, tests and subscription confirmations share that allowance.

The ten-minute confirmation window starts after the checks. With JavaScript, keep the page open for progress and automatic batches of up to five copies. The page shows when a short wait for an available slot will end. Without JavaScript, review and confirm each batch separately.

**Pause delivery** prevents the next batch from starting. The current one can finish. If the review expires or you close the page, reopen the mailing. The original sender can choose **Review remaining recipients** once capacity is available and the approval is still current. Check the remaining addresses before confirming. Previously accepted copies are skipped. For a failure or uncertain result, check the mail log before taking further action. See [delivery and recovery](M04-alpha.112-group-progress.md#when-delivery-pauses).

## Implementation and verification

Delivery, reports and restore checks now use the same 2,048-byte upper bound for a signed result record. The format stays the same and contains selection positions and outcomes without email addresses. Group confirmation signatures cover the current group and batch limits. No new tables or background delivery jobs are required.

The [offline suites](../tests/editor/README.md#review-saved-selection) ran against the extracted installer with PHP 8.3.0-dev from WordPress Playground, a memory database, WordPress test doubles, a local mail recorder and simulated browser controls in Node.

| Suite | Passed | Coverage |
| --- | ---: | --- |
| Saved and manual selection | 43 | All 100 checks and handoffs, 100 full-length addresses, rejection at 101, Dutch fallback |
| Delivery and upgrade | 45 | 100 chosen from 1,000, quota waits, withdrawal, expiry at 40, restore proof and Alpha 113 recovery |
| JavaScript controller | 18 | 20 automatic batches, pause during a wait, progress, timeouts and missing responses |
| History | 8 | Signed results for 20 and 100 in Reports and saved mailings, invalid records and oversized groups |
| **Total** | **114** | **No external email sent** |

All 110 plugin PHP files passed syntax parsing. Both Dutch catalogs cover 2,124 messages. The installer contains 118 plugin files. WordPress with MySQL and YOOtheme Pro, browser rendering and delivery to live inboxes remain unverified for this build.

Installer SHA-256

`46def17f7115d5805645455cb456e6b7076e1f01835607b7cb1be3f1949c492c`
