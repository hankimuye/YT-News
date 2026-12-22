# M04 · Alpha 98 · Prepare the delivery queue

22 December 2026 · WordPress plugin `0.1.0-alpha.98`

**Newsletter delivery is disabled.** You can save the queue, leave WordPress and come back later to check which readers still qualify. Preparing the queue never schedules a send. Automatic rehearsals do not process these entries.

## Try it in WordPress

1. Install the ZIP over Alpha 97. Leave WP Mail SMTP active if you use it. Existing approvals stay in place.
2. Open **YT News → Newsletters → Saved mailings → Open mailing**. Use a currently [approved newsletter](M04-alpha.96-newsletter-approval.md). If you have not prepared its queue and the recipients have changed, review a fresh selection first.
3. On the first visit, an administrator chooses **Set up delivery queue**. This creates one private table for this site and checks that writes can be rolled back. It leaves the mailing untouched.
4. Choose **Prepare delivery queue**. The plugin checks the approved sender, content and recipients, including [both email formats](M04-alpha.97-individual-emails.md). A separate run of **Check individual emails** is optional.
5. The result shows the **Total**, **Held** and **Skipped** counts. Reopening the mailing shows the last successful check and its UTC time. Choose **Check queue** to update the counts, even when the approval now shows that the original selection changed.

The Dutch buttons are **Verzendwachtrij instellen**, **Verzendwachtrij voorbereiden** and **Wachtrij controleren**. The Help tab covers both languages.

## What the counts mean

Suppose Ann confirmed both Garden news and Summer tips. Ben confirmed Garden news only. Both lists were approved for this issue. Each row below shows the result after the next successful check.

| Event | Total | Held | Skipped |
| --- | ---: | ---: | ---: |
| Prepare the queue | 2 | 2 | 0 |
| Ann leaves Garden news and still qualifies through Summer tips | 2 | 2 | 0 |
| Ben leaves Garden news | 2 | 1 | 1 |
| A new reader joins Garden news | 2 | 1 | 1 |
| Ann stops all newsletters | 2 | 0 | 2 |

The original total stays fixed. Held means the reader still qualified at the last check. A skipped entry stays skipped for this mailing. A later signup or replacement address cannot take its place. If you want to include new subscribers, prepare a new mailing.

A sender or delivery configuration change can block the check. A verified privacy erasure retires the affected selection. In either case, the last counts may be out of date. Review the current settings and prepare a fresh mailing if needed. No manual database edits are required.

## Implementation and limits

- [Queue storage](../yt-news/includes/class-newsletter-queue-storage.php) checks the schema, uniqueness, transactional behavior and site permissions. Installation and ordinary page views never provision the queue. A partial or unexpected schema is left untouched.
- The [queue](../yt-news/includes/class-newsletter-queue.php) binds each entry to an immutable position in the signed selection. A unique key on mailing and position prevents duplicate jobs. Position zero holds the signed summary. A check verifies every position and the complete ordered set. The table stores no subscriber ID, mailbox, message, link or SMTP secret.
- [Approval](../yt-news/includes/class-newsletter-approvals.php) checks the effective mail route and individual copies outside the write transaction. Inside it, [the audience service](../yt-news/includes/class-campaign-audience.php) locks and checks the original selection and current consent. Preparation requires the exact approval. Publication uses batches of up to 100 rows in one transaction. An interruption rolls them all back.
- On recheck, [each reader](../yt-news/includes/class-subscriber-review.php) retains only the original permissions that still match the approved address, list, purpose and confirmation evidence. The stored list positions can only shrink. Archiving, a changed purpose, withdrawal or suppression can remove permissions. Later permissions cannot restore a lost one.
- [The admin screen](../yt-news/includes/class-newsletter-approval-admin.php) requires separate signed requests for setup, preparation and rechecking. A repeated preparation cannot reset the original check time or restore a skipped entry. A queue check cannot create or silently repair a queue.

This covers the paused preparation stage of [DD05-02, DD05-04 and DD05-06](DD-05-campaign-management-delivery-queue-v1.0.md). A stored result gives no permission to send. A future delivery worker must verify each reader again immediately before committing a handoff, rebuild both links for the remaining original lists and record an attempt before contacting the mail service. It must also guard against overlapping workers, uncertain outcomes and a database restored from an older backup. A complete rollback to an older valid queue or the loss of all rows cannot be detected from the queue alone. This build has no release control, delivery worker or newsletter send schedule.

## Verification

The [test suite](../tests/editor/README.md#paused-newsletter-queue) runs on isolated WordPress 7.0 sites with PHP 8.4.27, MySQL 8.4.13 and YOOtheme Pro 5.0.59. Local recorders cover WP Mail SMTP Lite 4.11.0 and dedicated SMTP. Chromium checks the English desktop and 390-pixel Dutch touch layouts. No live site, physical phone or external inbox was used.

The largest test uses 5,000 subscribers with 50,000 list memberships. The 1,000 qualifying readers have 10,000 permissions. A simulated failure during the sixth database write leaves zero entries. Retrying creates one entry per reader. Suppressing reader 1,000 and rechecking leaves 999 held and one skipped.

| Checks | Passed |
| --- | ---: |
| Concurrent queue publication, overlapping scopes, list changes and replay | 10 |
| Upgrade from Alpha 97, address changes, unsubscribe and verified erasure | 8 |
| Rollback and queue checks with 1,000 readers and 10,000 permissions | 4 |
| Queue setup, access, integrity, failed transactions and restore hold | 23 |
| Queue workflow on English desktop and Dutch touch layouts | 22 |
| Link compatibility, action and list limits, and isolation from old confirmation codes | 10 |
| Opening both links from the HTML message and confirming the selected action in Chromium | 12 |
| Individual messages, protected links, membership changes and read-only checks | 27 |
| Existing Alpha 96 approval, Dutch content and a withdrawal during preparation | 7 |
| Individual preparation for 1,000 readers and 10,000 confirmed list memberships | 3 |
| Private check and withdrawal on English desktop and Dutch touch layouts | 18 |
| Final review, consent changes, competing approvals, transaction failure and WP Mail SMTP | 40 |
| Full approval at capacity and a later suppression | 4 |
| English desktop and Dutch touch review, approval and receipt | 24 |
| Dedicated SMTP profile, cached credentials and account changes | 12 |
| Alpha 95 upgrade, prior selection, original unsubscribe link and verified erasure | 8 |
| Saving real selections, checking changes, permissions, isolation, private export and erasure | 35 |
| Existing Alpha 94 confirmations, rehearsal history and unsubscribe link after an upgrade | 5 |
| All ten lists, late confirmation and suppression at capacity | 4 |
| Saving, checking and reopening with English keyboard and Dutch touch input | 26 |
| Individual subscriber selection, overlap, permissions, withdrawal, prior confirmations, capacity and limits | 36 |
| Private review, filters and list selection on English desktop and Dutch touch layouts | 18 |
| Individual and site-wide withdrawal, upgrades, erasure and WP Mail SMTP | 33 |
| Subscriber unsubscribe pages, manual codes, replay and mobile choices | 14 |
| Administrator assistance, rollback, private export and concurrent confirmation | 15 |
| Individual confirmation, repeated approvals, mail plugins, replacements and expiry | 52 |
| Administrator approval and cancellation in English and Dutch | 18 |
| Public review, confirmation, manual entry and replay in English and Dutch | 14 |
| Setup, interrupted writes, verified privacy requests and expired proof cleanup | 11 |
| Saving sender, reply and footer details with WordPress and WP Mail SMTP | 25 |
| Alpha 90 upgrade, mixed CSV imports, list isolation and recovery | 30 |
| Subscriber directory, filters and profiles on English desktop and Dutch mobile | 20 |
| Identity verification, export, corrections, erasure and holds for real addresses | 24 |
| Concurrent creation, import limits and subscriber capacity | 26 |
| Subscriber data, access, retention, cleanup and recovery services | 671 |
| Audience, consent, privacy and recovery with MySQL | 179 |
| Reviewed file, matching message bodies, approval and replay | 41 |
| Email history, access and time limits | 31 |
| Mail status and method settings | 30 |
| Delivery settings, login protection and local tests | 69 |
| WordPress test reviews, approval and plugin callbacks | 104 |
| Dedicated SMTP settings upgraded from Alpha 90 | 19 |
| Offline previews and one-time draft tests | 96 |
| Message headers, recipients and content checks | 34 |
| Confirmation simulations and test-only eligibility | 156 |
| Rehearsal reports and simulated outcomes | 66 |
| Audience selection, batch planning, failure outcomes and recovery | 356 |
| Rehearsal review, approval, queue and simulation | 154 |
| Newsletter preview through saved recipients and reopening | 57 |
| Navigation, permissions, forms and Help | 134 |
| Saved mailings, browser reviews and repeated downloads | 121 |
| WP Mail SMTP Lite 4.11.0 sender overrides and file comparisons | 55 |
| Email settings, layout, media, HTML and text | 718 |
| WordPress lifecycle and in-place upgrade | 60 |
| **Total** | **3,789** |

The total covers 97 test groups and excludes repeat runs. All 144 PHP files passed syntax checks. The Dutch catalog compiled with format checks for 1,808 messages. The installer contains 103 plugin files.

Installer SHA-256 `6381faac88d2f49098762e6f6c4fd201e92cb275f9021f1d0d351a9741177499`.
