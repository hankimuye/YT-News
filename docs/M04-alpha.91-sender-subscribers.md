# M04 · Alpha 91 · Save sender and subscriber addresses

22 December 2026 · WordPress plugin `0.1.0-alpha.91`

You can prepare a newsletter with your own sender details and start a list using inboxes you control. **Saving, importing and assigning a list send no email.** Subscriber delivery and automatic confirmations stay disabled. A one-time test still requires explicit approval and a single recipient.

## Try it

Install the ZIP over Alpha 90. The update adds no tables, capabilities or scheduled jobs. Refresh any open forms and preview any unfinished CSV import again.

1. Leave your usual mail plugin enabled. In **Newsletters → Drafts → Preview email → Email settings**, save the sender name and addresses for the sender, replies and footer contact. Use the same address in all three fields if appropriate. For a practice draft, use three addresses ending in `.invalid`.
2. Reopen **Preview email** and check the saved details. Open **Send a test of this draft** and enter one personal inbox. Choose **Review test email**. A mail plugin may override the sender. The saved real reply address and contact remain in place. A practice draft uses the test sender for both. Choose **Cancel** to finish without sending.
3. In **Subscribers → All subscribers**, enter an address you may store. Choose **Add unverified subscriber**. The record opens directly. Select **Add to list (pending consent)** under an active mailing list. Return to the directory and try the **Real addresses** and **Test addresses** filters.
4. For several addresses, open **Subscribers → Consent & Import**. Select the list and save its notice first. Upload one column headed `email` with up to 100 data rows and 64 KiB. Review the address types and skipped rows. Confirm within 30 minutes. Existing addresses keep their original lists and status.

A real address remains unverified. A pending association records which list you chose. It grants no permission to send. Only fictional `.invalid` addresses can use the consent test tools. A mixed list contributes only test records to rehearsal counts, consent evidence and saved recipient selections. Older approvals stay rehearsal-only.

## Data handling

- Both address types share the 5,000-subscriber limit. A blocked address still counts. An erased address no longer counts. The limit remains 1,000 unique eligible test recipients per rehearsal.
- The directory handles internationalized domains through PHP intl, with ASCII input supported separately. It retains local-part spelling. Searching ignores case. An attempted duplicate with different capitalization before the @ sign flags the existing record for review.
- Open **Manage subscriber → Privacy → Open privacy requests** to export or correct a real record. Verify the requester independently and choose **Record verification**. Only the requesting operator can use the resulting download once. An address correction blocks the old address and creates an unverified record of the same type without transferring lists or consent.
- Erasure also requires prior suppression, an enabled journal, a protected key outside the web root and no applicable retention hold. Back up that key separately. A keyed fingerprint prevents re-import. The privacy journal distinguishes test and real operations without storing email addresses.
- The cleanup for unused test addresses ignores real records. The offline test reset is blocked when real subscribers exist. Diagnostics now check for test consent attached to a real address. The report uses `test_consent_isolated` in place of `test_addresses_only`.

Use only inboxes you control for this alpha. Keep the installer and a matching backup before upgrading. Once you have saved ordinary addresses, earlier versions cannot manage those records correctly. Preserve any subsequent blocks or erasures if restoring a backup.

## Verification

The [new checks](../tests/editor/README.md#stored-addresses-and-privacy) use WordPress 7.0, PHP 8.4.27, MySQL 8.4.13 and YOOtheme Pro 5.0.59. Chromium exercises English desktop and Dutch mobile layouts. WP Mail SMTP Lite 4.11.0 uses a local mail recorder. The dedicated SMTP checks simulate server responses. Testing used isolated data on reserved domains. No external mail was sent. The live Paper Calf installation, physical iPhone and external delivery remain untested for this build.

| Checks | Passed |
| --- | ---: |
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
| **Total** | **3,269** |

The total covers 68 test groups and excludes repeated runs. All 130 PHP files passed syntax checks. The Dutch catalog compiled with format checks for 1,632 messages. The final language change localized the build label to **Alfa 91**. The newsletter and subscriber browser checks, Help, sender, privacy and upgrade tests passed again with that change.

Installer SHA-256 `1896fa34e531c0c5ae715c9b781e01ed963ae0883881e2a21b1eaca3fa8bec29`.
