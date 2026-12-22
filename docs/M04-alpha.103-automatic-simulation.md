# M04 · Alpha 103 · Automatic newsletter simulation

23 December 2026 · WordPress plugin `0.1.0-alpha.103`

One click can now run a prepared newsletter through all its remaining batches. You can close the page and check progress later. **No newsletter goes to subscribers.** Each eligible reader gets a private check of the HTML and plain text versions. A separately approved test or requested subscription confirmation can still send mail.

## Try it on a saved mailing

Install the ZIP over Alpha 102. Keep WP Mail SMTP or your usual mail plugin active. The upgrade needs no table migration. It keeps approvals, queue positions, results, unresolved attempts and the [shared sending limits](M04-alpha.102-sending-limits.md). Installing or opening a newsletter starts no work.

1. Open **YT News → Newsletters → Saved mailings → Open mailing**. Choose an approved mailing. If necessary, [prepare its delivery queue](M04-alpha.98-delivery-queue.md).
2. Under **Delivery queue**, choose **Start automatic simulation** (*Automatische simulatie starten*). The first check is due one minute later. You can leave the page.
3. Return to **Saved mailings → View progress**. Choose **Refresh progress** (*Voortgang vernieuwen*) to see the latest counts and the next check in the site time zone. Refreshing never runs a batch.
4. **Held** means waiting. **Simulated** counts readers whose messages passed the local checks. **Skipped** includes readers who no longer qualify. When **Queue complete** appears, the schedule ends.

One mailing can run automatically per site. Choose **Pause automatic simulation** (*Automatische simulatie pauzeren*) in the queue or on **Saved mailings** to switch mailings or return to manual controls. Let any current batch finish. **Resume automatic simulation** (*Automatische simulatie hervatten*) continues with the remaining readers. The separate automatic rehearsal setting for test addresses has no effect here.

## How long will it take?

WP-Cron can process at most one batch of 20 waiting readers per minute. The default allowance is 20 attempts in any 60 seconds and 1,000 in any hour. One-time tests, confirmations and other simulations use the same allowance. Lower site limits apply automatically. A full queue of 1,000 eligible readers needs at least 50 checks.

WP-Cron needs site visits or a working scheduled trigger on the host. A quiet site can take longer. A late check handles just one batch. When slots are full the worker waits for an opening. It never makes up for lost time by running several batches in a burst.

## If progress stops

| What you see | What to do |
| --- | --- |
| The next check is late | After five minutes the page flags a delay. Check whether visits or a host trigger are running WP-Cron. Refresh progress. |
| The scheduled check is missing | Pause the simulation, check WP-Cron and resume. A replayed or missing event cannot authorize a new batch. |
| The simulation paused | Check the approval, contact page, delivery settings and operator permissions. Review before resuming. A check more than a day after the last active check or start requires a fresh decision. |
| A reader is **Uncertain** | Wait for any active batch to finish. Pause and inspect the queue. Follow [interruption recovery](M04-alpha.100-attempt-recovery.md). **Close without retry** ends that attempt permanently for this mailing. |
| The mailing will not open | Use **Pause automatic simulation** on **Saved mailings**. Review the newsletter and its settings before starting again. |

A subscriber who withdraws from every selected list before their turn will be skipped. A person still eligible through another selected list can qualify once. New signups remain outside the approved selection.

## Implementation notes

The administrator starts a run for a specific approval and queue revision using a signed form. The recurring WordPress hook `yt_news_newsletter_simulation_tick` receives one random identifier. Its site-bound record in `yt_news_newsletter_worker_v1` is excluded from autoload and contains no addresses, newsletter text, personal links or credentials.

The callback runs anonymously. It checks the initiating account's current permissions, the approved settings and the restore state. It cannot sign in as that account or take over a different mailing. The automatic and manual paths use the same queue, eligibility checks, transaction history and allowance. The worker takes the site lock and records a claim before processing any reader. An overlapping callback cannot make a second claim. A crash leaves the next check to pause for review. An attempt with an unknown outcome is never retried automatically.

Completion and pause revoke the active identifier before clearing its schedule. Deactivation and a restore hold also disarm automatic work. Releasing the hold or reactivating the plugin does not resume a run. If the stored authorization cannot be verified, processing stops. Background jobs require HTTPS on a single-site installation. A mail plugin that presents different settings to WP-Cron and the administrator may require a new review.

## Verification

The [isolated checks](../tests/editor/README.md#automatic-newsletter-simulation) use WordPress 7.0, PHP 8.4.27, MySQL 8.4.13, YOOtheme Pro 5.0.59, WP Mail SMTP Lite 4.11.0 and local mail recorders. Chromium covers English desktop and a Dutch 390-pixel touch layout. The large runs use a controlled clock and WordPress event functions. A separate check uses the real clock and the unmodified WordPress `wp-cron.php` entry point. They do not measure a production host's trigger frequency or email delivery. No live site, external inbox or physical phone was used.

The upgrade test opened an Alpha 102 queue with a committed attempt and no result. Alpha 103 kept its approval, revision, history and existing allowance usage. After the operator closed the uncertain attempt, just the waiting reader consumed another slot. The manual 1,000-reader case finished with 995 simulated and five skipped across 50 batches. The 20-reader manual benchmark used 1,003 database queries, including 40 consent reads and 40 separate commits.

The automatic capacity test started with 50,000 list memberships, including 10,000 eligible permissions for 1,000 unique readers. Across 50 scheduled checks, each of those readers had exactly one recorded simulation. The event was removed after the last batch. Replaying it after the hour's allowance had cleared left the queue unchanged.

The WordPress entry point left a future event alone, ran it once when it became due and completed the mailing without leaving another event. The next request left the queue unchanged. A separate failure drill stopped PHP after an attempt was committed and before the result was saved. The next scheduled check paused the run and kept the reader uncertain.

The WP Mail SMTP Lite fixture retained its forced sender during a successful automatic simulation. Changing the sender between approval and Cron paused the queue before it used an attempt. The dedicated SMTP fixture also paused after a password change or withdrawal of the operator’s permission to use the stored account. Both finished after the reviewed configuration and permissions were restored and the operator resumed the run. The local recorders detected no mail handoff.

The isolated database fixture initially lacked the WordPress functions for the site address and schedule cleanup. Adding those functions let all 179 database checks finish. The scheduling fixture also needed its synthetic clock aligned with WordPress recurrence calculations. The real-clock check uses neither a clock override nor a recurrence filter.

| Checks | Passed |
| --- | ---: |
| WordPress Cron entry point with the real clock and no manual callback | 6 |
| Automatic batches with WP Mail SMTP and dedicated SMTP under changing settings | 12 |
| Automatic batches, permissions, consent, stale schedules, shared limits and cleanup | 21 |
| Start, pause, resume and finish on English desktop and Dutch mobile screens | 10 |
| Interrupted worker, overlapping requests, deactivation, restore and list controls | 14 |
| Automatic simulation of a full audience across overlapping lists | 6 |
| Alpha 102 upgrade with an interrupted attempt and shared allowance usage | 11 |
| Alpha 101 upgrade with interrupted intent, fresh allowance and no replay | 11 |
| Site-wide attempts across two mailings, interruptions, replays and exact rolling limits | 13 |
| Shared limits for WordPress tests, dedicated SMTP, confirmations and simulated attempts | 19 |
| Budget storage, rollback, concurrent requests, policy changes and restore review | 10 |
| Transaction interrupted by lock loss or restore marker | 5 |
| Database query comparison on Alpha 100 and Alpha 103 with separate commits and fresh consent | 7 |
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
| Navigation, permissions, forms and Help | 134 |
| Saved mailings, browser reviews and repeated downloads | 121 |
| WP Mail SMTP Lite 4.11.0 sender overrides and file comparisons | 55 |
| Email settings, layout, media, HTML and text | 718 |
| WordPress lifecycle and in-place upgrade | 60 |
| **Total** | **4,064** |

The total covers 121 test groups and excludes repeat runs. All 147 PHP files passed syntax checks. The Dutch catalog compiled with format checks for 1,867 messages. The installer contains 106 plugin files.

Installer SHA-256 `6c705f410ea1199f27f721342ef6084cd0d8c4b785b01a26aed59192e0060bfc`.
