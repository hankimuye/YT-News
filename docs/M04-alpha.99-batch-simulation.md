# M04 · Alpha 99 · Simulate a newsletter batch

22 December 2026 · WordPress plugin `0.1.0-alpha.99`

**No newsletter goes out.** You can now work through a prepared mailing in groups of up to 20 readers, check the results and return later. YT News checks each reader’s consent, builds the email privately in HTML and plain text and discards both copies.

## Try it in WordPress

1. Install the ZIP over Alpha 98. Existing queues and approvals stay in place. There is no new database setup. You can leave WP Mail SMTP active.
2. Open **YT News → Newsletters → Saved mailings → Open mailing**. Use a newsletter with a [prepared delivery queue](M04-alpha.98-delivery-queue.md). If this is the first queue on the site, an administrator must set it up once.
3. Choose **Simulate next batch**. This requires permission to operate delivery as well as the existing approval permissions. In Dutch the button is **Volgende batch simuleren**.
4. Look at **Held**, **Simulated** and **Skipped**. Together they add up to **Total**. Repeat until **Held** reaches zero and **Queue complete** appears.
5. You can close the page between batches. If a connection drops or a second administrator works on the same mailing, reopen it to see the last saved totals. A form from an earlier batch cannot start a later one.

**Check queue** reviews waiting readers without advancing the simulation. The batch also checks each reader on its own, so there is no need to run both actions before every step. Automatic rehearsals do not process this queue.

## Read the results

Suppose a newsletter has 43 readers. One leaves every relevant list before the first batch. Another leaves only one of two qualifying lists and still qualifies. No other permissions change.

| Stage | Held | Simulated | Skipped | Total |
| --- | ---: | ---: | ---: | ---: |
| Queue prepared | 43 | 0 | 0 | 43 |
| First batch | 23 | 19 | 1 | 43 |
| Second batch | 3 | 39 | 1 | 43 |
| Last batch | 0 | 42 | 1 | 43 |

**Held** means waiting. **Simulated** means the reader qualified when their turn came and both formats passed the local check. **Skipped** means they no longer qualified before their turn. A later withdrawal remains effective and cannot change a historical result into permission to send. Neither a new signup nor a new address can take a waiting reader’s place.

If a batch cannot finish, check the approval, delivery settings, contact page and original selection. A verified erasure retires the affected selection. If the selection is unusable, return to the draft to prepare a new mailing. No failed batch should be treated as evidence that an email was sent.

## How the simulation works

- The [receipt](../yt-news/includes/class-newsletter-approval-admin.php) binds each form to the operator, action, approval and exact current queue revision. An older form cannot advance a different group, even when two updates happen in one second.
- The [queue](../yt-news/includes/class-newsletter-queue.php) selects the first 20 waiting positions in their approved order. It skips past completed entries. It checks the signed record and original sender configuration, uses a site-wide lock, and verifies the database connection through the transaction.
- The [audience service](../yt-news/includes/class-campaign-audience.php) locks the relevant current list definitions, memberships, identities and [consent records](../yt-news/includes/class-campaign-approval-locks.php) before reading evidence. The [reader check](../yt-news/includes/class-subscriber-review.php) retains only original permissions that still match the approved mailbox, confirmation and purpose. A newly lost permission can only narrow the choices in the footer.
- For each eligible reader, the [message builder](../yt-news/includes/class-newsletter-message.php) creates and verifies two private links using the surviving lists. It discards the message in memory. The queue retains the position, outcome, list positions, timestamp and integrity evidence. No address, email body or unsubscribe token is added to the queue.
- A batch writes a summary and at most 20 reader outcomes together. Before committing, YT News rereads the complete set and verifies it. A failed check, expired 20-second processing budget or failed write rolls back the batch. The budget limits when work may proceed. It cannot interrupt an already blocked database call.
- Untouched Alpha 98 rows remain readable with their original integrity checks. Once a batch has progressed, the signed summary also binds completed positions and individual timestamps. A full rollback of all data to an older consistent backup still requires separate recovery evidence.

## What this proves

This tests the local part of [DD05-05, DD05-06 and DD05-08](DD-05-campaign-management-delivery-queue-v1.0.md). The simulation makes no external handoff. Its results cannot be used to release a newsletter. A live worker will need a separate authorization, a fresh check for every handoff, rate limits, a durable attempt record and recovery when the mail service’s response is unknown.

The [tests](../tests/editor/README.md#newsletter-batch-simulation) use disposable WordPress 7.0 sites, PHP 8.4.27, MySQL 8.4.13 and YOOtheme Pro 5.0.59. Mail tests use local recorders and disabled external transports. They include WP Mail SMTP Lite 4.11.0 and dedicated SMTP. Chromium checks the English desktop and 390-pixel Dutch touch layouts. No live site, physical phone or external inbox was used.

The capacity test started with 5,000 subscribers, 50,000 memberships and 1,000 qualifying readers, each with ten permissions. The queue check skipped three readers before the first batch. Two more lost permission while waiting. Processing the 997 remaining positions took 50 batches, with 17 readers in the last one. The run finished with 995 simulated, five skipped and zero waiting. A further request left the completed queue unchanged.

| Checks | Passed |
| --- | ---: |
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
| **Total** | **3,846** |

The total covers 102 test groups and excludes repeat runs. All 144 PHP files passed syntax checks. The Dutch catalog compiled with format checks for 1,814 messages. The installer contains 103 plugin files.

Installer SHA-256 `e41b7c56af9de23c11a8e1681fabfca6d1790639f49b05bc0fa19afd93b96f6d`.
