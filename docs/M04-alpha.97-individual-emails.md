# M04 · Alpha 97 · Check individual emails

22 December 2026 · WordPress plugin `0.1.0-alpha.97`

After approval, YT News can now prepare and check the exact HTML and plain-text copies for each reader. **Newsletter delivery remains disabled.** Each copy exists in memory for the check and is discarded immediately afterwards.

## Try it in WordPress

Install the ZIP over Alpha 96. Your existing newsletter approvals stay in place. There is no new database setup. You can leave WP Mail SMTP active.

1. Choose **YT News → Newsletters → Saved mailings → Open mailing**. Use a currently approved newsletter. If necessary, follow the [approval steps](M04-alpha.96-newsletter-approval.md#try-it-in-wordpress) first.
2. Choose **Check individual emails** on the receipt. YT News checks that the saved newsletter, sender and subscribers still match the approval. It prepares each reader’s email in both formats and checks the approval again.
3. Look for **Check complete**. The first number counts individual emails. The second counts private unsubscribe links. A single reader on several lists counts once. Every reader has two links. The same links appear in HTML and plain text.
4. The preview keeps its links inactive. The result remains visible on that return page for up to ten minutes while the approval is current. Refreshing does not repeat the check. Open the mailing again to run a fresh check whenever needed.

If the receipt is out of date, return to **Drafts → Preview email → Select recipients** and prepare a new mailing. If a check fails, verify the sender and delivery method, the contact page, the saved images and the list permissions. A finished HTML email must fit within 100 KiB. The [Help tab](../yt-news/includes/class-help-topics.php) includes both English and Dutch instructions.

## What readers can choose

Suppose a reader has confirmed **Garden news**, **Summer tips** and **Book reviews**. You select the first two lists for an issue. YT News prepares one email. The footer offers two choices.

| Link | What happens after the reader confirms |
| --- | --- |
| Unsubscribe from these lists | The review names Garden news and Summer tips. A single confirmation leaves both. Book reviews stays active. |
| Unsubscribe from all lists | The reader stops all newsletters from this site, including Book reviews. Any outstanding requests are cancelled. |

If only one subscription qualified the reader, the first link covers just that list. Each link opens a review of its own action. No account is needed. Simply opening the email, following the link or closing the page makes no change. Repeating a confirmed choice adds no duplicate withdrawal. Existing subscription confirmation emails from earlier versions still offer either choice on one page.

## How preparation works

- The [approval service](../yt-news/includes/class-newsletter-approvals.php) checks the signed receipt, saved revision, effective sender, mail settings and exact audience before preparing copies. It checks them again afterwards. A changed permission blocks the result even if the same number of people would still qualify.
- The [recipient check](../yt-news/includes/class-subscriber-review.php) groups confirmed origins by reader. It checks current evidence and suppression. The normal administrator screen never receives the private copies. No recipient address or personal link appears in the check result or its return URL.
- The [message builder](../yt-news/includes/class-newsletter-message.php) replaces the generated preview footer in both formats and keeps the approved articles, subject, reply address and footer contact. The effective From identity respects supported mail plugin overrides. The footer language follows the saved newsletter.
- The [two protected links](../yt-news/includes/class-unsubscribe-token.php) bind a reader, the original set of contributing lists and one action. They reuse the existing private review page. A changed action or a confirmation from another review is rejected. The [withdrawal service](../yt-news/includes/class-withdrawal.php) updates all contributing lists in one transaction. If a later list fails, the earlier changes roll back too.
- The private result contains totals only. It creates no job, schedule, stored email, stored link or future sending permission. No mail server is contacted. The next delivery stage must recheck consent and create fresh copies before handoff.

This implements the two choices in [DD02-05](DD-02-subscribers-lists-consent-privacy-v1.0.md#6-dd02-05--unsubscribe-and-suppression) and the controlled footer in [DD03-08](DD-03-yootheme-authoring-email-rendering-v1.0.md). Mail-client one-click headers remain outside this build.

## Verification

The [automated checks](../tests/editor/README.md#individual-newsletter-emails) use isolated WordPress 7.0 sites, PHP 8.4.27, MySQL 8.4.13 and YOOtheme Pro 5.0.59. Mail tests use local recorders and disabled external transports. They cover WP Mail SMTP Lite 4.11.0 with a forced sender and a separate dedicated SMTP configuration. Chromium exercises English desktop and Dutch touch layouts, including the actual unsubscribe links in synthetic newsletters. No live site, physical phone or external inbox was used.

A simulated failure while leaving the second list rolled back the first change as well. A successful retry removed both contributing subscriptions and preserved a third unrelated subscription. The site-wide choice then stopped the third subscription too.

The largest run uses 5,000 subscribers and 50,000 memberships. Exactly 1,000 readers have 10,000 qualifying permissions between them. The check prepares 1,000 messages with 2,000 distinct private links, matched across both formats.

| Checks | Passed |
| --- | ---: |
| Link compatibility, action and list limits, and isolation from old confirmation codes | 10 |
| Opening both links from the HTML message and confirming the selected action in Chromium | 12 |
| Individual messages, protected links, membership changes and read-only checks | 27 |
| Existing Alpha 96 approval, Dutch content and a withdrawal during preparation | 7 |
| Individual preparation for 1,000 readers and 10,000 confirmed list memberships | 3 |
| Private check and withdrawal on English desktop and Dutch touch layouts | 18 |
| Final review, consent changes, competing approvals, transaction failure and WP Mail SMTP | 38 |
| Full approval at capacity and a later suppression | 4 |
| English desktop and Dutch touch review, approval and receipt | 24 |
| Dedicated SMTP profile, cached credentials and account changes | 10 |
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
| Navigation, permissions, forms and Help | 131 |
| Saved mailings, browser reviews and repeated downloads | 121 |
| WP Mail SMTP Lite 4.11.0 sender overrides and file comparisons | 55 |
| Email settings, layout, media, HTML and text | 718 |
| WordPress lifecycle and in-place upgrade | 60 |
| **Total** | **3,715** |

The total covers 92 test groups and excludes repeat runs. All 142 PHP files passed syntax checks. The Dutch catalog compiled with format checks for 1,787 messages. The installer contains 101 plugin files.

Installer SHA-256 `767df4bc0f336c58c8a939cb88e3db3bea8f2c487199808bd8607596aaec3519`.
