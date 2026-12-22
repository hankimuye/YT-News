# M04 · Alpha 104 · Delivery readiness

23 December 2026 · WordPress plugin `0.1.0-alpha.104`

**Check delivery readiness** gives an operator one place to see whether the approved newsletter still matches the intended readers, settings and simulation results. The report is read-only. Opening it sends no email, reserves no slots, changes no queue entries and schedules no work. **Live newsletter sending remains disabled.**

## Try it

Install the ZIP over Alpha 103. No table migration or change of mail plugin is needed. You can keep WP Mail SMTP active.

1. Go to **YT News → Newsletters → Saved mailings → Open mailing** and open an approved newsletter.
2. Choose **Check delivery readiness** (*Verzendgereedheid controleren*). You need permission to run batches as well as access to the approved mailing.
3. If the report says **Action needed** (*Actie nodig*), follow the instructions in the affected rows. A check can also say **Wait** or **Not checked**.
4. Check again after correcting the issue. **Local checks passed** (*Lokale controles geslaagd*) applies only to the state seen during that check. It never authorizes sending.

For example, if a simulation finishes exactly 20 readers in one minute, it can use the entire site's default minute allowance. The report can show a successful simulation and ask you to wait for a slot at the same time. Run the check at the time shown in the WordPress site time zone. There is no need to repeat the simulation.

## How to read the report

| Check | What a pass means | If it needs attention |
| --- | --- | --- |
| Approval record | The stored approval matches this mailing. | Reopen the correct mailing. Ask an administrator to review permissions or any restore hold. |
| Recipients and consent | The approved selection still matches the current consent review. | Review current subscribers and prepare a new mailing if the audience changed. Respect withdrawals. |
| Content and sender | The approved revision, images, contact page, sender and mail route can still be verified. | Check the draft, public contact page, email settings and any sender override. Restore the reviewed settings or approve a new mailing. |
| Individual emails | YT News rebuilt both formats and checked two unsubscribe links per reader. | Inspect the individual email checks, link setup and message size. |
| Simulation results | Every approved reader has a completed simulation with an individual attempt and result. | Prepare the queue and finish held batches. Review incomplete, skipped or uncertain entries before starting anything new. |
| Automatic simulation | No automatic newsletter run is active on the site and its state could be verified. | Open **Saved mailings** to review the active run. If its schedule is missing, pause and check WP-Cron. |
| Sending limits | At least one slot is currently available in both rolling windows. | Wait until the time shown, or have an administrator check any unavailable limits. The report reserves no capacity. |

A finished queue can contain skipped or closed entries. They remain part of the history and prevent a complete pass. Older simulations from before Alpha 100 can lack separate attempt records. Those results remain visible. To demonstrate a complete simulation in these cases, review the current audience and simulate a new mailing. Never add back a reader who has withdrawn.

If an interruption leaves an **Uncertain** entry, first let any active batch finish and follow [attempt recovery](M04-alpha.100-attempt-recovery.md). Closing the attempt prevents a retry. It does not establish a successful result. For timing and scheduling, see [sending limits](M04-alpha.102-sending-limits.md) and [automatic simulation](M04-alpha.103-automatic-simulation.md).

## Scope and privacy

The signed request is tied to the operator’s WordPress session, the mailing, the approved content and the list position. A successful request redirects to the same mailing. The result link works for up to ten minutes. Each visit recomputes the checks. Edited, expired or unrelated links cannot display an old pass. A normal visit without the link does not run this check.

The report displays counts and instructions. It contains no recipient addresses, unsubscribe URLs, message bodies or mail credentials. The existing approval view still displays the approved newsletter and sender details. YT News builds one private copy at a time and discards it after validation. It checks for changed consent after the copies are built, compares queue state before and after the check, and rechecks the approval, user and restore state.

The report cannot determine whether an SMTP server will accept a real email, whether a host will trigger WP-Cron on time or where a recipient’s inbox will place a message. Check the sender, reply address and layout with a separately authorized test email. No live subscriber route or production schedule has been enabled.

## Verification

The [isolated checks](../tests/editor/README.md#delivery-readiness) use WordPress 7.0, PHP 8.4.27, MySQL 8.4.13, YOOtheme Pro 5.0.59, WP Mail SMTP Lite 4.11.0 and local mail recorders. Chromium covers English desktop and Dutch mobile at 390 pixels wide. The suite uses synthetic subscribers. It makes no live email delivery and runs outside the production site.

On the full automatic run, 50,000 list memberships yielded 10,000 current permissions for 1,000 unique readers. The worker completed 50 simulated batches. The readiness check then validated 1,000 HTML and plain text pairs and 2,000 private links. With 1,000 attempts recorded in the rolling hour, the limits row showed an 11-minute wait. A second check after the allowance cleared passed all seven rows. Both checks left the queue and the allowance unchanged.

The two full-size service checks took 6.1 and 10.6 seconds on the shared test machine, with 76.5 MiB peak PHP memory in each request. These measurements exclude browser rendering and do not predict production response times. A large mailing can take several seconds to check. Reopening a valid link repeats that work.

An Alpha 103 mailing had completed 20 of 22 readers at replacement. Alpha 104 retained its event, history and allowance. Its first inspection reported the remaining work without starting it. The original scheduled task then processed only the final two readers and all seven checks passed. A completed Alpha 99 queue remained readable and was flagged for its missing attempt records. An upgrade with an unresolved attempt preserved the unresolved state.

Changing the forced sender in WP Mail SMTP or changing the dedicated SMTP login triggered a delivery warning. Restoring the reviewed settings and completing the simulation cleared it. Changing the contact page or unsubscribe endpoint, withdrawing consent or exhausting the allowance also invalidated a previous pass. The mail recorders detected no handoff from these checks.

During parallel regression testing, the subscriber filter and newsletter workflow browser groups timed out while navigating. Both passed on separate reruns with the same ZIP, fixtures, assertions and timeouts. The totals count each group once.

| Checks | Passed |
| --- | ---: |
| Continuing an active Alpha 103 run and reviewing an Alpha 99 queue without attempt records | 5 |
| Local readiness, refreshed consent, queue evidence, access and privacy | 21 |
| Readiness controls and results on English desktop and Dutch mobile screens | 16 |
| Upgrade from Alpha 103 with allowance usage and an unresolved attempt | 11 |
| WordPress Cron entry point with the real clock and no manual callback | 6 |
| Automatic batches with WP Mail SMTP and dedicated SMTP under changing settings | 16 |
| Automatic batches, permissions, consent, stale schedules, shared limits and cleanup | 21 |
| Start, pause, resume and finish on English desktop and Dutch mobile screens | 10 |
| Interrupted worker, overlapping requests, deactivation, restore and list controls | 14 |
| Automatic simulation of a full audience across overlapping lists | 8 |
| Alpha 102 upgrade with an interrupted attempt and shared allowance usage | 11 |
| Alpha 101 upgrade with interrupted intent, fresh allowance and no replay | 11 |
| Site-wide attempts across two mailings, interruptions, replays and exact rolling limits | 13 |
| Shared limits for WordPress tests, dedicated SMTP, confirmations and simulated attempts | 19 |
| Budget storage, rollback, concurrent requests, policy changes and restore review | 10 |
| Transaction interrupted by lock loss or restore marker | 5 |
| Database query comparison on Alpha 100 and Alpha 104 with separate commits and fresh consent | 7 |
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
| Navigation, permissions, forms and Help | 137 |
| Saved mailings, browser reviews and repeated downloads | 121 |
| WP Mail SMTP Lite 4.11.0 sender overrides and file comparisons | 55 |
| Email settings, layout, media, HTML and text | 718 |
| WordPress lifecycle and in-place upgrade | 60 |
| **Total** | **4,126** |

The total covers 125 test groups and excludes repeat runs. All 149 PHP files passed syntax checks. The Dutch catalog compiled with format checks for 1,923 messages. The installer contains 108 plugin files.

Installer SHA-256 `263381f6238d5b120afc263301aa31cc74d9d4966f07331594dea77999188362`.
