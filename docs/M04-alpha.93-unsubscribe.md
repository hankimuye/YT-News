# M04 · Alpha 93 · Unsubscribe from one list or all newsletters

22 December 2026 · WordPress plugin `0.1.0-alpha.93`

New subscription confirmation emails include a private unsubscribe link in both HTML and plain text. The page shown after confirmation also offers the link. A reader can leave without signing in to WordPress. Opening the link or viewing the choices changes nothing.

## Try it with a spare address

Use a mailbox you control and can retire after the test. This build has no resubscribe action. Install the ZIP over Alpha 92. The upgrade keeps existing records and requires no new database tables. Leave your usual mail plugin active. Check that the contact page under **Settings → Contact** is published and tells visitors how to request help.

1. Follow [Confirm one requested subscription](../README.md#confirm-one-requested-subscription). To test both options, use the same mailbox for two lists and confirm both. Each approved confirmation sends a real message. The normal confirmation limits still apply.
2. Open **Unsubscribe from this list or all newsletters** at the bottom of the first message. Check the list title. Close the page to keep everything as it is. Reopen the link to continue.
3. Choose **Unsubscribe from this list**. In **Subscribers → All subscribers → Manage subscriber → Overview**, check that the first list says **Unsubscribed**. The second list should still say **Confirmed**.
4. To finish the test, reopen either link and select **Unsubscribe from all newsletters**. The site now blocks the address across YT News, including pending subscriptions. The subscriber record shows the time in UTC. Old confirmation links cannot restore a subscription.

| Choice | Effect |
| --- | --- |
| Close the page | No changes. |
| Unsubscribe from this list | Ends the named association and cancels pending confirmations for that list. Other lists stay unchanged. |
| Unsubscribe from all newsletters | Ends all list associations, cancels remaining confirmation requests and prevents new associations and duplicate imports for this address. |

Unsubscribing sends no follow-up message. Repeating the same request leaves the original withdrawal record intact. An unsubscribe keeps the subscriber record and history. Handle a separate request to erase personal data through **Privacy**.

## Older messages and requests for help

An outstanding Alpha 92 confirmation still works within its original 48-hour period. The person sees the unsubscribe link after confirming. Previously delivered emails cannot be changed. For someone who already confirmed or lost the message, verify their request, open **Subscribers → All subscribers → Manage subscriber → Overview** and choose **Unsubscribe options** beside the list. Choose only the scope requested. This works even if the list has since been archived. Reopen the profile to see the result.

The unsubscribe link has no 48-hour expiry. If a mail app drops the part after the # sign, open the original link in a browser or paste that part into **Unsubscribe code**. If the original list has disappeared, the page still offers the site-wide choice. If the address has been erased or the link no longer works, use the contact page. Never forward a personal link or include its code in a support request.

## How the decision is recorded

- The [confirmation mailer](../yt-news/includes/class-opt-in-mail.php) prepares separate confirmation and withdrawal links. A confirmation proof cannot authorize an unsubscribe. Rehearsals use separate keys. The unsubscribe code depends on this installation’s WordPress secure authentication salt, home URL and table prefix. Changing them can invalidate old links.
- The [visitor page](../yt-news/includes/class-withdrawal-page.php) uses HTTPS on a single WordPress site. The initial request leaves the code in the URL fragment. The script removes it from the visible address and posts it for review. A separate submission must name the chosen scope. If the list title changes during review, the reader must reopen the link. Anyone with the full link can act on it. Protect message copies, logs and backups accordingly.
- The [administrator flow](../yt-news/includes/class-withdrawal-admin.php) requires an administrator with audience, consent and setup permissions, a valid nonce for the subscriber and list, and a separate credential tied to the operator and WordPress session. The subscriber overview contains no personal unsubscribe link.
- The [withdrawal service](../yt-news/includes/class-withdrawal.php) locks the subscriber row before writing evidence, removing associations and revoking pending proofs in one transaction. It retains earlier grants as history. List withdrawals use the actual list ID. Site-wide withdrawals use list ID zero and suppress the address. The record distinguishes an administrator from a visitor. Verified private exports contain the decisions and omit private credentials. Verified erasure removes the history and invalidates the link.
- Unsubscribe remains available during a restore hold. Before releasing a restored site, reconcile withdrawals and erasures received since the backup. See [Backup and restore](M03-alpha.64-restore.md).

## Delivery limits

Subscriber newsletter delivery remains disabled. This update adds no scheduled sending, public signup form or automatic confirmation. Preview files, test newsletters and simulated deliveries keep their inactive or test-only links. The subscription confirmation email has no automated one-click unsubscribe header.

## Verification

The [integration tests](../tests/editor/README.md#unsubscribe) used disposable WordPress 7.0 sites with PHP 8.4.27, MySQL 8.4.13 and YOOtheme Pro 5.0.59. Chromium exercised English desktop and Dutch touch layouts. WordPress and WP Mail SMTP Lite 4.11.0 handed messages to local recorders. SMTP tests used simulated servers. No external email was sent. The live Paper Calf site and a physical iPhone were outside these checks.

| Checks | Passed |
| --- | ---: |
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
| Rehearsal review, approval, queue and simulation | 153 |
| Newsletter preview through saved recipients and reopening | 57 |
| Navigation, permissions, forms and Help | 131 |
| Saved mailings, browser reviews and repeated downloads | 121 |
| WP Mail SMTP Lite 4.11.0 sender overrides and file comparisons | 55 |
| Email settings, layout, media, HTML and text | 718 |
| WordPress lifecycle and in-place upgrade | 60 |
| **Total** | **3,429** |

The total covers 75 test groups and excludes repeated runs. All 137 PHP files passed syntax checks. The Dutch catalog compiled with format checks for 1,695 messages. After the final wording changes, the unsubscribe, recovery, administrator, visitor and Help checks ran again.

Installer SHA-256 `946e7a7e8be3a93ad1c04290c03cbab7e2be4cfc133adc41f799b156c8c62d18`.
