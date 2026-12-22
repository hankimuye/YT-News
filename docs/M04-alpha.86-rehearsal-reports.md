# M04 · Alpha 86 · Rehearsal results

22 December 2026 · WordPress plugin `0.1.0-alpha.86`

Open **YT News → Reports** to see your queued newsletter rehearsals together. You can check progress, find exclusions and return to the right queue. Reading the report leaves the queue unchanged. A rehearsal sends no email. Subscriber delivery and live scheduling remain disabled.

Install over Alpha 85 and reopen the Reports tab. The plugin reads existing queues without a migration. The update adds no tables, scheduled jobs or permissions. It keeps the consent and privacy sections on the main Reports page.

## Try it

1. Choose **Reports → Rehearsal results**. The ten most recently queued mailings appear first. Use **Older rehearsals** and **Newer rehearsals** for the rest. If the list is empty, [queue a rehearsal](M04-alpha.85-rehearse.md#try-it) using fictional recipients. A saved draft, approved selection or one-time inbox test alone has no queue.
2. Choose **View report** for a mailing. Check its name, newsletter revision and queue time. Times are in UTC. Compare the test recipient count with the individual outcomes below it.
3. Choose **Open rehearsal** to check the same mailing in its queue. Use **View report** there to return. **All rehearsals** opens the first page of results.

## Reading the counts

Each person in the approved selection has one position. A retry adds another attempt for that same position. For example, the upgrade test started with 22 fictional recipients and finished after 35 attempts. Nine were simulated successfully, five failed permanently, four ran out of retries and four had an uncertain outcome. Those four uncertain positions stay closed to further attempts.

An excluded recipient qualified when you approved the mailing and failed a later eligibility check. For example, a subscriber who withdraws consent before the first attempt stays in the total, with one exclusion and zero attempts. Stopping a rehearsal cancels the remaining work. A completed simulation gives no evidence of inbox delivery.

## Access and privacy

Viewing results requires permission to view activity, prepare mailings and control rehearsals. Running a batch still requires separate operator access. The report shows the mailing name, revision, timing and totals. It omits the recipient list, addresses and consent evidence. If a queue event fails validation, the affected result shows **Queue status unavailable** and hides its counts. Other valid reports remain readable.

## Isolated verification

Tests ran with WordPress 7.0, PHP 8.4.27, MySQL 8.4.13 and YOOtheme Pro 5.0.59. The core upgrade test ran without YOOtheme. Chromium exercised a 1,366-pixel English desktop and a 390-pixel Dutch touch layout. Mail tests used local recorders. No live website was changed and no email was sent. Physical iPhone rendering and live provider delivery remain unverified for this build.

| Checks | Passed |
| --- | ---: |
| Rehearsal report navigation, permissions, privacy and isolation | 26 |
| Report links and layout in English and Dutch | 19 |
| Report outcomes and unfinished rehearsals upgraded from Alpha 85 | 21 |
| Queue history, batch planning, failure outcomes and recovery | 316 |
| Rehearsal approval, eligibility, timing, holds and upgrade from Alpha 85 | 85 |
| First-use queue setup, replay and access | 20 |
| Review, approval, queuing and manual simulation in the browser | 23 |
| Queue navigation, saved selections and batch processing | 25 |
| Newsletter preview through saved recipients and reopening on desktop and mobile | 57 |
| Navigation, permissions and Help | 118 |
| Existing mailings, test reviews and offline message downloads | 93 |
| WP Mail SMTP Lite 4.11.0 with sender overrides | 45 |
| HTML, plain text, language and size limits | 127 |
| WordPress lifecycle and Alpha 85 in-place upgrade | 60 |
| **Total** | **1035** |

All 129 PHP files passed syntax checks. The Dutch catalog compiled with format checks for 1,577 messages. The installer contains the 89 plugin files under `yt-news/`. See the [test instructions](../tests/editor/README.md) for reproduction.

Installer SHA-256 `40270916fd7f7991d8cd9f1ab51845f67327b51fe1db09e5700cb59c10416b12`.
