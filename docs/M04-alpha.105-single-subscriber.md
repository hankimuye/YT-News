# M04 · Alpha 105 · Delivery to one subscriber

23 December 2026 · WordPress plugin `0.1.0-alpha.105`

An administrator can now send an approved newsletter to one explicitly chosen subscriber. **This is a real email.** The message includes the approved subject, both HTML and plain text, and personal unsubscribe links. Each saved mailing allows one attempt. No other reader is scheduled or contacted.

Install over Alpha 104. Keep your WordPress mail plugin active. The update preserves approvals, queues, simulations and sending limits. It needs no table migration and sends nothing on installation. Bulk delivery, automatic newsletter delivery and retries remain disabled.

## First run

Use a subscription you control and have already confirmed. A small, separate list makes it easy to check what happens. For an ordinary sample, use **Send a test of this mailing** before approval. That workflow labels the message as a test.

1. Go to **YT News → Newsletters → Saved mailings → Open mailing**. Use a newsletter with an approved subscriber selection. A rehearsal uses fictional addresses and cannot send a newsletter.
2. Finish the simulation. Choose **Check delivery readiness** (*Verzendgereedheid controleren*). All [seven checks](M04-alpha.104-delivery-readiness.md#how-to-read-the-report) must pass. If the simulation used the last available slot, wait until the time shown, then check again.
3. Under **Delivery to one subscriber**, type the exact email address of an eligible subscriber in the approved selection. There is no default recipient. Choose **Review recipient** (*Ontvanger controleren*). This step sends nothing and uses no slot.
4. Check the recipient, subject, sender, reply address and delivery method. A site mail plugin may control the sender. Choose **Back without sending** (*Terug zonder te verzenden*) to leave the review.
5. To send, tick the box and choose **Send newsletter to one subscriber** (*Nieuwsbrief naar één abonnee verzenden*) within ten minutes. Reopen the mailing to see the result.

Check the inbox and spam folder. Make sure the sender, reply address, subject, links and formatting match the approved newsletter. Opening an unsubscribe link displays choices. Confirming one changes the actual subscription. Keep private links out of screenshots and forwarded mail.

## Delivery results

| Result | What to do |
| --- | --- |
| Accepted | The mail service accepted the email for processing. Check the mailbox to confirm delivery. |
| Pending | Let the active request finish and reopen the mailing. If it remains pending, check the mail log. A missing result can mean that the message went out. |
| Stopped | Final checks prevented dispatch. Review the approval, settings and consent. |
| Blocked | The mail setup prevented dispatch. Check the selected method and any sender or recipient overrides. |
| Rejected | The relay reported failure. Check the mail log. |
| Uncertain | A definitive result is unavailable. The message may have gone out. Check the mail log and mailbox before taking further action. |
| Unverifiable | The record cannot be checked. Sending stays unavailable. Preserve the record while investigating. |

Every recorded attempt uses the mailing’s only opportunity, including stopped, blocked, rejected and interrupted attempts. The outcome remains separate from the simulation totals. Refreshing, using Back, confirming an older review or submitting a different recipient cannot reopen the mailing for delivery. Avoid creating a second mailing to work around an unknown result.

## Checks and storage

- The controls require HTTPS, a single site, an administrator with the relevant setup, test, subscriber, consent and delivery permissions, and an installation open for operation. Cron and AJAX cannot enter this workflow.
- The selection is resolved from the approved audience on each request. The final form carries an opaque choice tied to the site, session, operator, approval, queue, link issuer and review time. The form accepts no new address. The recipient is shown on a private review page and stays out of the URL.
- The confirmation request repeats readiness checks. An exclusive worker and the existing consent locks protect preparation. A transaction reserves one shared slot and inserts one pending record under a unique option name. A failed insertion rolls back the reservation.
- The mail adapter checks the exact message, saved route and effective sender. WordPress delivery repeats the locked consent and queue checks after mail setup hooks and immediately before PHPMailer hands off the prepared message. Dedicated SMTP checks before submission. No database transaction stays open across a network call. Once handoff begins, a later unsubscribe cannot recall an email.
- A result can replace only its own pending record. The non-autoloaded option stores the request identifier, position in the approved selection, administrator ID, timestamps, outcome and integrity tag. It contains no email address, message body or unsubscribe link. The position can be related to the original selection by an authorized operator. A mail provider or site logging plugin may retain message data independently.
- The [protected restore](M03-alpha.64-restore.md) checks the delivery records before releasing a hold. The protection depends on using the hold and preserving the external marker. An unprotected rollback to an older database can discard the history needed to prevent duplicates.

## Verification

The [isolated checks](../tests/editor/README.md#delivery-to-one-subscriber) use WordPress 7.0, PHP 8.4.27, MySQL 8.4.13, YOOtheme Pro 5.0.59 and WP Mail SMTP Lite 4.11.0. Browser checks use Chromium on an English desktop and a Dutch mobile viewport. Native mail, a compatible SMTP hook, the WP Mail SMTP plugin and dedicated SMTP use local recorders or scripted server responses. No production account, live SMTP server or subscriber mailbox was used. External delivery, inbox placement and the configuration of individual sites still require a controlled live check.

The full-size fixture contained 50,000 list memberships, 1,000 eligible subscribers and ten permissions per eligible subscriber. Fifty automated batches simulated all 1,000 messages. With the default hourly allowance exhausted, readiness reported an 11-minute wait. Once the allowance cleared, an operator reviewed subscriber 1,000 at no cost. Confirming that address produced exactly one recorded message for that reader, one charged slot and no further schedule. All 3,001 simulation rows remained unchanged.

Two competing PHP requests chose different subscribers. Only the first reached the recorder. A withdrawal during mail setup stopped the message before SMTP even though another list still had consent. Losing the final response and failing to store an outcome both prevented retries. A separate upgrade test preserved a completed Alpha 104 queue and refused to release a protected restore when the single delivery result was missing.

| Checks | Passed |
| --- | ---: |
| Completed Alpha 104 mailing, earlier confirmation and a protected restore with a missing delivery record | 9 |
| One selected recipient, confirmation, message contents and repeat submissions | 17 |
| Stale approval, interrupted requests, delivery outcomes and concurrent submissions | 12 |
| WordPress mail plugins and dedicated SMTP with isolated transports | 28 |
| English desktop and Dutch mobile recipient review and confirmation | 16 |
| Alpha 104 upgrade with a pending simulation and budget history | 11 |
| Continuing an active Alpha 103 run and reviewing an Alpha 99 queue without attempt records | 5 |
| Local readiness, refreshed consent, queue evidence, access and privacy | 21 |
| Readiness controls and results on English desktop and Dutch mobile screens | 16 |
| Upgrade from Alpha 103 with allowance usage and an unresolved attempt | 11 |
| WordPress Cron entry point with the real clock and no manual callback | 6 |
| Automatic batches with WP Mail SMTP and dedicated SMTP under changing settings | 16 |
| Automatic batches, permissions, consent, stale schedules, shared limits and cleanup | 21 |
| Start, pause, resume and finish on English desktop and Dutch mobile screens | 10 |
| Interrupted worker, overlapping requests, deactivation, restore and list controls | 14 |
| Full simulation across overlapping lists and a single confirmation for reader 1,000 | 11 |
| Alpha 102 upgrade with an interrupted attempt and shared allowance usage | 11 |
| Alpha 101 upgrade with interrupted intent, fresh allowance and no replay | 11 |
| Site-wide attempts across two mailings, interruptions, replays and exact rolling limits | 13 |
| Shared limits for WordPress tests, dedicated SMTP, confirmations and simulated attempts | 19 |
| Budget storage, rollback, concurrent requests, policy changes and restore review | 10 |
| Transaction interrupted by lock loss or restore marker | 5 |
| Database query comparison on Alpha 100 and Alpha 105 with separate commits and fresh consent | 7 |
| Changed foundation, contact setting, result integrity, route, approval and selection between readers | 8 |
| Upgrade with an interrupted Alpha 100 attempt and one reader waiting | 11 |
| Competing operator and PHP process exit before the second reader’s result commit | 7 |
| Durable attempts, interruption before and after commit, tampering and safe closure | 22 |
| Interrupted queue and operator recovery on English desktop and Dutch touch screens | 16 |
| Alpha 99 simulation history and continuing with untouched readers | 7 |
| Batch timing, late loss of a list permission and integrity of completed entries | 7 |
| Upgrade from a prepared Alpha 98 queue with a previous skip | 7 |
| Fifty simulated batches across 1,000 original readers and 10,000 permissions | 6 |
| Interrupted batch, competing operators, permissions, replay and site holds | 16 |
| Manual batch simulation in English and Dutch on desktop and touch layouts | 20 |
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
| Final review, consent changes, competing approvals, transaction failure and WP Mail SMTP | 41 |
| Full approval at capacity and a later suppression | 4 |
| English desktop and Dutch touch review, approval and receipt | 24 |
| Dedicated SMTP profile, cached credentials and account changes | 14 |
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
| Navigation, permissions, forms and Help | 140 |
| Saved mailings, browser reviews and repeated downloads | 121 |
| WP Mail SMTP Lite 4.11.0 sender overrides and file comparisons | 55 |
| Email settings, layout, media, HTML and text | 718 |
| WordPress lifecycle and in-place upgrade | 60 |
| **Total** | **4,225** |

The total covers 131 test groups and excludes repeat runs. All 152 PHP files passed syntax checks. The Dutch catalog compiled with format checks for 1,952 messages. The installer contains 111 plugin files.

Installer SHA-256 `0850a6ccd2e019eeed20262355e2cca226aa8e38e9896076892f5959ff0bf572`.
