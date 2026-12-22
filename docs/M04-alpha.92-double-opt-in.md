# M04 · Alpha 92 · Double opt-in by email

22 December 2026 · WordPress plugin `0.1.0-alpha.92`

An administrator can send a confirmation to one person who has asked to join one mailing list. The recipient must review the notice and confirm the subscription. No newsletter is sent. Adding a person, assigning a list, importing a CSV or installing the update never sends a confirmation.

## Try it with your own inbox

1. Keep a current backup and install the ZIP over Alpha 91. No new table, scheduled task or role is added on upgrade. Keep your normal mail plugin enabled. Open **Settings → Email delivery** to check the selected method. WP Mail SMTP Lite uses **WordPress mail** with a supported Other SMTP connection.
2. In **Settings → Contact**, select a published page with a way to contact the site owner. The site needs HTTPS and PHP sodium. Under **Subscribers → Consent & Import**, select your list and save its consent notice. The notice language determines the message language.
3. Open **Subscribers → All subscribers → Manage subscriber**. Select a real address you control. On **Overview**, add it to the list if necessary. Under **Confirm a subscription**, choose **Set up confirmations** if prompted. This initializes the existing consent records and request limits without sending anything.
4. Enter an authorized sender name and address under the requested list. Choose **Review confirmation email**. The address for this confirmation is independent of newsletter drafts. The review shows any sender override. Replies go to the effective sender. Check the recipient, sender, method, organization and notice. **Cancel** returns to the profile without a submission.
5. Only for a requested signup, tick the approval checkbox and choose **Send confirmation email**. This step sends one real email. The review expires 15 minutes after opening the initial form. An accepted handoff means the mail service took the request. Check the receiving inbox.
6. In the message, follow **Review subscription**. The page shows the current consent notice. Choose **Confirm my subscription**. Reopen the subscriber in WordPress. **Confirmed** should appear beside just that list. Other lists are unchanged.

If the email app strips the part after the # sign, open the original link in a browser or paste that part into **Confirmation code**. Keep it private. Without the code, contact the owner through the configured help page.

## Limits and failure handling

- A link is single-use and expires after 48 hours. A newer request replaces the earlier link. Wait at least 15 minutes per list. The site allows up to three requests per address in a rolling 24-hour window. Shared protection also limits requests by site and network source.
- A change to the recipient, delivery route or notice invalidates approval. A changed notice, archived list, removed membership, suppression or erasure blocks confirmation. A restore hold suspends both requests and confirmation. Reopen the profile to review current information.
- Check spam and mail logs if a message is missing. **Delivery uncertain** means a submission may have reached the service. Repeating the approval cannot send a second copy. A new request invalidates the first link even if the second submission fails. Never forward a confirmation link to another person.
- This build supports one manually approved signup request at a time. Public signup through Forms4YT, automatic confirmation from a queue, self-service withdrawal for real subscriptions and subscriber newsletter delivery are outside this build. Use **Remove** to end a list association or **Block subscriber** for a permanent global block. A removed association cannot be reactivated in this version. Use only your own mailboxes for alpha testing.

## Implementation and privacy

[The administrator form](../yt-news/includes/class-opt-in-admin.php) binds the recipient record, list, version, actor, mail settings and sender to the review. The address comes from the current database record. An administrator attests to the original request. [The service](../yt-news/includes/class-opt-in.php) reserves a single attempt in the consent ledger before the mailer runs. A failed reservation rolls back the intent. A crash or uncertain reply cannot trigger an automatic retry. [The mailer](../yt-news/includes/class-opt-in-mail.php) prepares matching plain text and HTML with no promotional content or test marker.

[The visitor page](../yt-news/includes/class-opt-in-page.php) uses a private URL fragment, clears it from the visible URL, and submits a read-only review. A GET, scanner visit or review alone cannot grant consent. An explicit POST rechecks the current scope and consumes the proof in the same transaction as the grant. The link proves access to the message. Keep it out of screenshots and logs. A provider or plugin with access to the completed message may retain the link.

Real evidence uses source `double_opt_in`. The original account status and list association remain administrative records. The current notice and grant determine the display for each list. No grant changes the newsletter delivery lock. The simulation path accepts only its own test records. Verified privacy exports include event types, states, timestamps and references. They exclude internal digests and raw proofs. Verified erasure removes the events. Expiry maintenance can discard expired proof digests. Link validity never depends on a scheduled cleanup.

## Verification

The [integration scripts](../tests/editor/README.md#double-opt-in) ran against disposable WordPress 7.0, PHP 8.4.27, MySQL 8.4.13 and YOOtheme Pro 5.0.59. Chromium exercised English desktop and Dutch touch layouts. WordPress and WP Mail SMTP Lite 4.11.0 used local recorders. Dedicated SMTP checks used simulated servers. No external message was sent. The live Paper Calf site and physical iPhone were outside these checks.

| Checks | Passed |
| --- | ---: |
| Individual confirmation, repeated approvals, mail plugins, replacements and expiry | 50 |
| Administrator approval and cancellation in English and Dutch | 10 |
| Public review, confirmation, manual entry and replay in English and Dutch | 10 |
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
| Navigation, permissions, forms and Help | 128 |
| Saved mailings, browser reviews and repeated downloads | 121 |
| WP Mail SMTP Lite 4.11.0 sender overrides and file comparisons | 55 |
| Email settings, layout, media, HTML and text | 718 |
| WordPress lifecycle and in-place upgrade | 60 |
| **Total** | **3,350** |

The total covers 72 test groups and excludes repeated runs. All 134 PHP files passed syntax checks. The Dutch catalog compiled with format checks for 1,675 messages. The final mobile field adjustment was verified by rerunning both opt-in browser tests, the subscriber browser checks, opt-in and recovery.

Installer SHA-256 `548ef5c507446acd13df0db8a91ca84d6641217282eb37b787293a73c75666a7`.
