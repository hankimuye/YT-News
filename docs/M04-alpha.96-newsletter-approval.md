# M04 · Alpha 96 · Final newsletter approval

22 December 2026 · WordPress plugin `0.1.0-alpha.96`

You can now review the saved newsletter and its recipients together, then record your approval. **No newsletter goes out.** Approval creates a private receipt. It puts nothing into a queue and grants no permission for automatic delivery in a later version.

## Try it in WordPress

Install the ZIP over Alpha 95 and leave your usual mail plugin active. For this test use addresses you control. Choose a published help page in **Settings → Contact**. The saved newsletter needs a real sender email, reply address and footer contact. If the saved copy still uses example addresses ending in `.invalid`, save the correct details in the draft and select recipients from its new preview.

1. Go to **YT News → Newsletters → Saved mailings → Open mailing**. Choose a group under **Saved subscriber selections**. If you have no group yet, follow the [selection steps](M04-alpha.95-subscriber-selection.md#try-it-in-wordpress).
2. If the selection still matches, choose **Final review**. If someone joined, left or changed permissions, choose **Review current subscribers**, check the changes and save a fresh selection.
3. Check the subject and **From** line. If WP Mail SMTP forces a different sender, the review shows that sender and explains the change. Check **Reply to**, **Footer contact** and **Delivery method** separately.
4. Check the list names and unique recipient count. One reader confirmed on two selected lists counts once. Choose **Back to recipients** to check individuals. Read the HTML preview and expand **Plain text**. The saved preview shows image descriptions in place of remote images.
5. On first use, an administrator chooses **Set up newsletter approvals**. This creates a separate table and returns to the review. No approval has been recorded yet.
6. Tick the confirmation box and choose **Approve newsletter**. YT News checks the group again before recording the time in UTC, the count and the revision.
7. Reopen the mailing under **Saved mailings** to see the receipt. Each copy can be approved once. After a later change, open **Drafts → Preview email → Select recipients** and prepare a new copy. The original decision stays on file.

The [Help tab](../yt-news/includes/class-help-topics.php) includes these steps in English and Dutch. The separate rehearsal workflow still uses fictional addresses. A saved mailing used for a rehearsal approval cannot also receive a newsletter approval.

## What the checks protect

Suppose 50 subscribers qualified. One withdraws and another confirms between opening the review and clicking **Approve newsletter**. The total is still 50. YT News refuses the old review because the people changed. It also refuses if a reader leaves one selected list while still qualifying through another.

- **Permissions.** The reviewer needs access to prepare and control mailings, manage subscribers and review consent. Site setup and access to a dedicated SMTP profile have their own permissions.
- **Message and sender.** The [review](../yt-news/includes/class-newsletter-approval-admin.php) uses the frozen newsletter revision. Editing the original draft leaves the saved copy unchanged. YT News checks the saved images, help page, selected mail method and effective sender. If it cannot verify the setup, approval stays unavailable. No live SMTP connection or inbox placement check takes place.
- **Consent.** The [approval service](../yt-news/includes/class-newsletter-approvals.php) checks the submitted review against the server copy. Within a transaction it locks the mailing, selection, contact settings, dedicated SMTP settings when used, and the [subscriber and consent records](../yt-news/includes/class-campaign-approval-locks.php). It repeats the eligibility comparison before inserting the decision. An error rolls back the insert.
- **Receipt.** The site-prefixed `yt_news_newsletter_approvals` table stores a signed decision with references to the mailing, selection, request and approving account. It contains no recipient addresses, subscriber identifiers, message body, passwords or unsubscribe links. Retrying the same request returns the same receipt. A competing review cannot replace it.
- **Later changes.** Opening the receipt checks whether the approval still matches. Withdrawal, erasure or an incompatible mail configuration can make it historical. The original count remains on the receipt. A future delivery step will need its own consent check and individual unsubscribe links.

## Verification

The [automated checks](../tests/editor/README.md#newsletter-approval) used disposable WordPress 7.0 sites, PHP 8.4.27, MySQL 8.4.13 and YOOtheme Pro 5.0.59. Chromium exercised English desktop and Dutch touch layouts. The tests used WP Mail SMTP Lite 4.11.0 with a forced sender and a separate simulated SMTP relay with a changed login. They used local mail recorders. No external email, physical phone or live site was involved.

Upgrading an Alpha 95 site preserved the original subscriber selection. Its existing unsubscribe link invalidated the new approval. Verified erasure removed the identity from the saved selection and retained the historical count.

The largest approval checked 1,000 readers with 10 permissions each across 50,000 memberships and 30,000 consent events. Blocking the last reader made the receipt out of date and stopped approval of another saved mailing.

| Checks | Passed |
| --- | ---: |
| Final review, consent changes, competing approvals, transaction failure and WP Mail SMTP | 36 |
| Full approval at capacity and a later suppression | 4 |
| English desktop and Dutch touch review, approval and receipt | 24 |
| Dedicated SMTP profile, cached credentials and account changes | 8 |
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
| **Total** | **3,634** |

The total covers 86 test groups and excludes repeat runs. All 140 PHP files passed syntax checks. The Dutch catalog compiled with format checks for 1,772 messages. The final installer was checked again for sender display, SMTP settings, approval at capacity, rehearsal access and in-place upgrades.

Installer SHA-256 `ff40803febbae99845b715401e8324d236dfb47e176b927c93ce1db33dab5018`.
