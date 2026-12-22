# M04 · Alpha 100 · Recover an interrupted simulation

22 December 2026 · WordPress plugin `0.1.0-alpha.100`

A browser losing its connection does not tell you how far WordPress got. **Reopen the saved mailing before trying again.** Each reader now has a separate result, so the first nineteen readers can be finished even if the twentieth was interrupted.

**Live newsletter delivery remains disabled.** Only the local simulator sees the private email. This release adds no SMTP connection, scheduled event or background send.

## Try it in WordPress

1. Install the ZIP over Alpha 99. Leave your mail plugin active. Existing approvals and queues need no migration.
2. Open **YT News → Newsletters → Saved mailings → Open mailing**. Use an existing [prepared queue](M04-alpha.98-delivery-queue.md) or choose **Prepare delivery queue** on an approved mailing. The site needs one-time setup only if queue storage has never been initialized.
3. Choose **Simulate next batch**. This reviews up to 20 waiting readers and saves each result. A normal run needs no extra clicks.
4. If interrupted, wait for any active request to finish and reopen the same mailing. Another operator may briefly see an unfinished attempt while the first request still has control.
5. If **Uncertain** remains, choose **Close without retry** to permanently leave the unresolved reader out of this simulation. This action requires permission to operate delivery. If you leave the attempt open, this mailing stays paused.
6. Continue with **Simulate next batch** until **Queue complete** appears. **Check queue** reviews the waiting readers without advancing the simulation or clearing unresolved attempts.

| English | Nederlands | What the number means |
| --- | --- | --- |
| Held | In de wacht | Readers still waiting for a turn |
| Simulated | Gesimuleerd | Readers whose private copies passed the local check |
| Skipped | Overgeslagen | Readers who no longer qualified |
| Uncertain | Uitkomst onzeker | Attempts with no recorded result |
| Closed | Afgesloten | Unresolved attempts permanently excluded by an operator |

These five outcomes add up to **Total**. The attempt count appears separately. A reader who lost permission after the start of an attempt can have both an attempt record and a **Skipped** outcome. Results from Alpha 99 stay in **Simulated** without adding invented attempts.

## Example

A newsletter has 22 waiting readers. The first 19 checks finish. WordPress records the twentieth attempt and stops before saving its result.

| Step | Held | Simulated | Skipped | Uncertain | Closed |
| --- | ---: | ---: | ---: | ---: | ---: |
| Reopen the mailing | 2 | 19 | 0 | 1 | 0 |
| Choose Close without retry | 2 | 19 | 0 | 0 | 1 |
| One waiting reader unsubscribes and the last batch runs | 0 | 20 | 1 | 0 | 1 |

If WordPress had finished saving the twentieth result before the browser disconnected, the first row would show 20 simulated and zero uncertain. The next batch would still start with reader 21.

## What survives an interruption

| Point of interruption | Next request |
| --- | --- |
| Before the intent commits | The reader remains waiting. No copy reached the recorder. |
| After the intent commits and before a result commits | The queue refuses another batch. An operator can close the unresolved attempt without retrying it. |
| After the result commits, including a lost reply | The recorded result remains final. Replaying a previous form cannot process the next group. |
| During closure | Reopen the mailing. An uncommitted closure leaves the attempt uncertain. A committed closure is permanent. |
| Evidence fails verification | The queue remains unavailable. Check storage and restore status before continuing. |

The [queue service](../yt-news/includes/class-newsletter-queue.php) holds the site lock across the separate commits. It verifies the operator, connection, current approval, sender settings and queue revision. Each new transaction locks the relevant [reader records](../yt-news/includes/class-campaign-audience.php) before checking consent. The second check can narrow the original list permissions or cancel the copy if no qualifying permission remains. New permissions never expand the original selection. The request keeps the 20-second admission budget. A blocked database call can outlast that budget.

The [ledger](../yt-news/includes/class-newsletter-ledger.php) uses the existing queue primary key. Position zero is the signed summary. Positions 1–1,000 are the original readers. The corresponding position plus 1,000 stores the intent and plus 2,000 stores the disposition. The disposition binds the intent to the same approval, site and position. Both ranges are insert-only. The reader state and summary change in the same transaction as each new record. The queue stores no new email address, subscriber ID, message body, private link or mail credentials. Removing or altering one record fails verification. A restore of an entire older, internally consistent backup still requires separate recovery controls.

The [operator forms](../yt-news/includes/class-newsletter-approval-admin.php) bind each POST to its action, user session, approved mailing and exact revision. An interrupted attempt cannot be forced back into circulation. Closure does not infer a successful or failed delivery. If an operator closes an attempt after delivery settings change, continuing the other readers still requires the approved settings.

## Scope of verification

This increment exercises the local parts of [DD05-04 to DD05-08](DD-05-campaign-management-delivery-queue-v1.0.md). The in-memory recorder runs under the final consent locks and immediately discards the private message. An external adapter would need a separate boundary outside the transaction. Real sending still needs explicit release authorization, shared rate reservations, transport-specific evidence and a recovery policy for uncertain handoffs. A local attempt record cannot guarantee exactly-once delivery by a mail provider.

The [test suite](../tests/editor/README.md#interrupted-simulation-recovery) uses disposable WordPress 7.0 sites, PHP 8.4.27, MySQL 8.4.13 and YOOtheme Pro 5.0.59. It includes local tests with WP Mail SMTP Lite 4.11.0 and a dedicated SMTP profile. Chromium exercises the English desktop and 390-pixel Dutch touch layouts. No live website, physical phone or external inbox was used.

### Test results and limits

Of 106 groups, 103 passed on the first run. With eight parallel runners, the capacity check stopped on batch 37, a click on Help timed out and the rehearsal page did not show Complete before its deadline. All three groups passed when repeated with the same installer and unchanged time limits under lower load. The initial capacity assertion did not isolate the cause. The table counts each group once, using the successful rerun where needed.

The capacity fixture had 5,000 subscribers, 50,000 memberships and 1,000 selected readers with ten permissions each. Three readers were skipped at the initial consent review and two after that. Across 50 batches the queue recorded exactly 995 intents and 995 corresponding results. Five readers were skipped, nobody was waiting and a 51st request could not repeat the work.

The largest measurements on the successful capacity run were 5.479 seconds, 3,731 database queries and 70.5 MiB of peak PHP memory per batch. These maxima need not have occurred in the same batch. Repeating the approval checks and verifying the queue across each commit carries a substantial database cost. Measure and reduce that cost before using a live adapter on shared hosting. No production throughput is implied.

| Checks | Passed |
| --- | ---: |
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
| **Total** | **3,898** |

The total covers 106 test groups and excludes repeat runs. All 145 PHP files passed syntax checks. The Dutch catalog compiled with format checks for 1,826 messages. The installer contains 104 plugin files.

Installer SHA-256 `b4235b661d5bd4e3e138749a596bd93d74b18be58226b1f1e90e6a77c60b4215`.
