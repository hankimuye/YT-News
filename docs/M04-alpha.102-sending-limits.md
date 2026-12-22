# M04 · Alpha 102 · Shared sending limits

23 December 2026 · WordPress plugin `0.1.0-alpha.102`

YT News now counts attempts across all saved newsletter simulations, one-time test emails and subscription confirmation emails on a site. By default it allows **20 attempts in any 60 seconds** and **1,000 in any hour**. Changing the mailing, operator or mail route leaves the count unchanged.

**Subscriber newsletters are still simulations.** Only an explicitly approved test email or requested confirmation can leave the site. YT News does not intercept unrelated WordPress messages or measure retries inside a mail provider.

## Continue a mailing

Install the ZIP over Alpha 101. Leave WP Mail SMTP or your usual mail plugin active. No schema migration or new setup step is needed. The new allowance starts with the first attempt after the upgrade. Earlier approvals, results and unresolved readers remain in the queue. Existing test and confirmation limits still apply.

1. Open **YT News → Newsletters → Saved mailings → Open mailing** and find **Delivery queue**.
2. With readers on hold and permission to run batches, you can see the number of attempts used in the last minute and hour. Choose **Simulate next batch** to process up to 20 waiting positions.
3. If YT News pauses, the queue shows the earliest time you can try again in the WordPress site time zone. Completed results stay saved. You may still choose **Check queue** to review consent.
4. At or after the time shown, choose **Refresh availability** (*Beschikbaarheid controleren*). Another operator may have used newly available slots. Refreshing loads the latest totals and never runs a batch.
5. Choose **Simulate next batch** (*Volgende batch simuleren*) when it appears. Repeat until **Queue complete**. No background attempt is scheduled.

An **Uncertain** reader needs a separate decision. Wait for any active request to finish, then follow the [interruption instructions](M04-alpha.100-attempt-recovery.md). Waiting for a slot never authorizes a retry of an unresolved attempt.

### Which actions count?

| Action | Effect on this shared limit |
| --- | --- |
| Start a simulation for an eligible reader | One attempt, regardless of the number of matching lists |
| Approve a WordPress or dedicated SMTP test for handoff | One attempt |
| Approve a confirmation email for handoff | One attempt |
| Mail fails, a reply goes missing or consent changes after the attempt was saved | The original attempt stays counted |
| Close an uncertain attempt or submit the same completed request again | No new attempt and no refund |
| Check the queue, skip a reader before recording an attempt or download a preview | No shared attempt |

For example, a test email at 09:00:00 leaves room for 19 new attempts at 09:00:10. If all 19 are used then, the first slot opens at 09:01:00. The other 19 reopen at 09:01:10, assuming no other activity and enough room in the hourly limit. The clock never resets the entire allowance at the start of a minute.

Tests and downloads still have a separate rehearsal allowance. The older synthetic rehearsal workflow keeps its own limits. The cooldown and mailbox limits for confirmations remain in effect.

## Host configuration

No change is needed for the defaults. If your hosting plan requires a lower rate, a site maintainer can set integer constants in `wp-config.php`. For example, the following values allow up to 10 attempts in a rolling minute and 250 in a rolling hour.

```php
define('YT_NEWS_ATTEMPTS_PER_MINUTE', 10);
define('YT_NEWS_ATTEMPTS_PER_HOUR', 250);
```

The accepted ranges are 1–60 per minute and 1–1,000 per hour. Each manual batch remains limited to 20 positions and a 20-second processing budget. Invalid values block new reservations. Reducing a limit preserves the existing history and can extend the wait. Choose values that leave room for other mail using the same host or provider.

## How YT News accounts for an attempt

The [shared counter](../yt-news/includes/class-delivery-budget.php) stores up to 1,000 UTC timestamps with a checksum in one non-autoloaded option. It stores no addresses, message bodies, tokens, subscriber IDs or mailing IDs. Expired timestamps stop counting at the exact boundary and are removed on the next successful reservation. Reading the counter never rewrites it.

- An attempt takes its slot inside the same database transaction as its initial record. All three paths share the site lock and read the current row directly. A rejected reservation rolls back the tentative change.
- A new attempt must fit both rolling limits. If a lower host limit applies, the wait lasts until enough previous attempts expire. No request waits in a loop for a new slot.
- Confirmations retain any previously valid proof when a new attempt is refused. Replayed tests return their saved result. An interrupted simulation keeps the original attempt charged, even if an operator closes it.
- A damaged or future-dated record blocks new attempts. Restore review checks the stored record even when the timestamps have expired. Existing holds from earlier versions remain verifiable when the new record is absent.

## Verification

The [isolated tests](../tests/editor/README.md#site-wide-limits) used WordPress 7.0, PHP 8.4.27, MySQL 8.4.13, YOOtheme Pro 5.0.59, WP Mail SMTP Lite 4.11.0 and local mail recorders. Chromium covered English desktop and Dutch 390-pixel touch layouts. No production site, physical phone or external mailbox was used.

One test started with 998 attempts in the previous hour. The first batch used the last two slots and left 20 readers on hold. Those readers were still waiting at 3,599 seconds. At 3,600 seconds, the oldest 20 attempts expired and the remaining readers could proceed. A separate test combined a lost WordPress reply with a partial batch and a confirmation. When a lower host limit blocked a replacement confirmation after the mailbox cooldown, the reader could still use the original link.

| Measured workload | Alpha 101 | Alpha 102 |
| --- | ---: | ---: |
| Database queries for 20 eligible readers | 922 | 1,002 |
| Consent reads for those 20 readers | 40 | 40 |
| Separate commits for those 20 readers | 40 | 40 |
| Database queries across 50 batches | 45,954 | 49,934 |
| Readers simulated out of 1,000 | 995 | 995 |
| Readers skipped after suppression | 5 | 5 |

The new reservations cost four additional queries per eligible reader. Alpha 102 still used 73.1% fewer queries than Alpha 100 on the 20-reader fixture. The [Alpha 101 figures](M04-alpha.101-batch-queries.md) are the previous measurements. The Alpha 102 capacity run advanced the test clock by 60 seconds between manual batches. No email was sent or scheduled. These counts describe database calls in the test environment and do not predict provider throughput.

A missing import interrupted one test. Editing the local runner during the first run also interrupted reporting for some groups. All affected groups ran again against the same ZIP. The totals below use the clean results and count each group once.

| Checks | Passed |
| --- | ---: |
| Alpha 101 upgrade with interrupted intent, fresh allowance and no replay | 11 |
| Site-wide attempts across two mailings, interruptions, replays and exact rolling limits | 13 |
| Shared limits for WordPress tests, dedicated SMTP, confirmations and simulated attempts | 19 |
| Budget storage, rollback, concurrent requests, policy changes and restore review | 10 |
| Transaction interrupted by lock loss or restore marker | 5 |
| Database query comparison on Alpha 100 and Alpha 102 with separate commits and fresh consent | 7 |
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
| **Total** | **3,984** |

The total covers 114 test groups and excludes repeat runs. All 146 PHP files passed syntax checks. The Dutch catalog compiled with format checks for 1,837 messages. The installer contains 105 plugin files.

Installer SHA-256 `516859167b939b932e36f8f3148c5859741d4524be805b240488a608728dc93f`.
