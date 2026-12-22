# M04 · Alpha 101 · Fewer database queries per batch

23 December 2026 · WordPress plugin `0.1.0-alpha.101`

A simulation of 20 eligible readers used 922 database queries, down from 3,731 in Alpha 100. YT News still checks each reader’s consent twice and saves the attempt and its result separately. **Live newsletter delivery remains disabled.**

## Continue a saved mailing

1. Install the ZIP over Alpha 100. Existing queues and approvals need no migration. Leave WP Mail SMTP or your usual mail plugin active.
2. Open **YT News → Newsletters → Saved mailings → Open mailing**. Use **Check queue** to review eligibility without advancing the simulation.
3. Choose **Simulate next batch** (*Volgende batch simuleren*) to process up to 20 waiting readers. The batch keeps its 20-second processing budget.
4. If the browser loses its connection, reopen the same mailing. Wait for any active request to finish. If an **Uncertain** reader remains, follow the [recovery instructions](M04-alpha.100-attempt-recovery.md). **Close without retry** permanently excludes that unresolved attempt from this simulation.
5. Continue until **Queue complete** appears. A simulated result means the local check passed. It gives no evidence of delivery to an inbox.

## Measured database work

The [comparison](../tests/editor/README.md#batch-database-work) ran the same 20 eligible readers from a 22-reader queue against separate WordPress installations. Counters covered the batch call only. The test recorded counts without storing query text.

| Operation | Alpha 100 | Alpha 101 |
| --- | ---: | ---: |
| All WordPress database queries | 3,731 | 922 |
| Platform and schema queries within that total | 2,431 | 215 |
| Consent history reads | 40 | 40 |
| Transactions started and committed | 40 | 40 |
| Attempt and result records inserted | 40 | 40 |

Total queries fell by 75.3%. Checks for server version and table structure accounted for most of the difference. Query counts measure how often WordPress called the database. Elapsed time also depends on the work each query does and the hosting environment.

### A mailing at the 1,000-reader limit

The capacity test used 5,000 synthetic subscribers with 50,000 list memberships. The selection had 1,000 unique readers with ten eligible memberships each. Three readers were suppressed before checking the queue. Two more were suppressed after a form opened, one before the first batch and one before the last.

| Result | Alpha 100 | Alpha 101 |
| --- | ---: | ---: |
| Database queries across 50 batches | 185,828 | 45,954 |
| Most queries in one batch | 3,731 | 922 |
| Simulated | 995 | 995 |
| Skipped | 5 | 5 |
| Waiting or unresolved | 0 | 0 |

The 50 batches required 139,874 fewer database queries (75.3% fewer). Both builds rejected a repeated request and a 51st batch. Neither run sent mail or scheduled a background task.

## What changed inside a batch

- The batch checks the full storage configuration at its boundaries. Intermediate transactions check whether the queue table is still safe to write. A single locking read rechecks the approved newsletter, selection, receipt, site state and contact page against the values admitted for this request.
- YT News reads consent under lock before saving the attempt and again before recording the local result. It checks operator permissions, the database session, the site lock and the restore guard before committing.
- Each transaction compares the locked queue with the previous committed state. YT News recalculates the signed rows for the affected reader and the queue summary, then reads them back. The last transaction verifies the entire queue.
- A change to the stored selection, approval, route, contact setting, site state or an earlier result pauses processing. If the first transaction succeeded and the second was interrupted, the original attempt stays unresolved. The next request cannot repeat it automatically.

## Verification

The suite used disposable WordPress 7.0 sites with PHP 8.4.27, MySQL 8.4.13 and YOOtheme Pro 5.0.59. It included WP Mail SMTP Lite 4.11.0, local mail capture, English and Dutch browser tests, and an upgrade from Alpha 100 with an interrupted attempt. No production site, physical phone or external inbox was involved.

| Checks | Passed |
| --- | ---: |
| Transaction interrupted by lock loss or restore marker | 5 |
| Database query comparison on Alpha 100 and Alpha 101 with separate commits and fresh consent | 7 |
| Changed foundation, contact setting, result integrity, route, approval and selection between readers | 8 |
| Upgrade with an interrupted Alpha 100 attempt and one reader waiting | 10 |
| Competing operator and PHP process exit before the second reader’s result commit | 7 |
| Durable attempts, interruption before and after commit, tampering and safe closure | 22 |
| Interrupted queue and operator recovery on English desktop and Dutch touch screens | 16 |
| Alpha 99 simulation history and continuing with untouched readers | 7 |
| Batch timing, late loss of a list permission and integrity of completed entries | 7 |
| Upgrade from a prepared Alpha 98 queue with a previous skip | 7 |
| Fifty simulated batches across 1,000 original readers and 10,000 permissions | 6 |
| Interrupted batch, competing operators, permissions, replay and site holds | 16 |
| Manual batch simulation in English and Dutch on desktop and touch layouts | 18 |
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
| **Total** | **3,928** |

The total covers 110 test groups and excludes repeat runs. All 145 PHP files passed syntax checks. The Dutch catalog compiled with format checks for 1,826 messages. The installer contains 104 plugin files.

Installer SHA-256 `a051e07b108b7aa0189edd4982faab32ec3b03785adaefa040eea3ebbfa1c6b8`.
