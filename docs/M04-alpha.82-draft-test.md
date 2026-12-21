# M04 · Alpha 82 · Test a saved newsletter

21 December 2026 · WordPress plugin `0.1.0-alpha.82`

Replace Alpha 81 in place. Reopen any preview or test form that was open during the upgrade. This version uses the existing mail settings, roles and test receipts. It adds no tables or scheduled jobs.

## Try it

1. Save a draft in YOOtheme. Choose **YT News → Newsletters → Drafts → Preview email**.
2. Open **Send a test of this draft**. Check the sender and delivery method. Enter one address you control. Keep the existing site mail plugin enabled if it handles your WordPress mail.
3. Choose **Review test email**. Check the saved revision, subject, effective sender, recipient and plain text. **Cancel** returns to the same preview. Neither opening the form nor reviewing it submits the newsletter to a mail server.
4. To send a real test, select the approval checkbox and choose **Send one test email**. The preview shows the result once. Acceptance means the service took the message for processing. Check your inbox and spam folder for **[YT News test]**. If the result is uncertain, check the mailbox and mail log before starting a new test.

The test includes HTML and plain text. It uses the approved sender for replies and the footer. The saved newsletter keeps its original subject and addresses. Article links work, remote images can load and the unsubscribe links are inactive. A site logging plugin may record the test message and recipient.

To check the layout without sending mail, use **Test in a mail app (.eml)**. The garden sample remains available under **Settings → Email delivery**. Help covers both workflows in English and Dutch.

## Scope of approval

Only an administrator with newsletter, mail settings and testing permissions can perform this operation on an eligible HTTPS site. A delegated editor with test access can still download the private email file. The draft test uses the selected WordPress or dedicated SMTP method. It never switches providers or adds subscribers. Campaigns, scheduled batches and subscription confirmations remain offline.

The preview identifies the saved draft, revision and digest including the inspected image files. The server rebuilds the proposed copy from that saved version, then binds approval to the specific copy, account, address, mail settings and transport. A changed image, deleted draft or new revision invalidates the review. The stored revision is checked again under a row lock while reserving the existing one-time receipt. The lock is released before handoff. A repeated approval cannot create a second handoff. A missing result stays uncertain. The existing 15-minute window and shared limits of 5 tests per minute and 50 per hour apply.

## Isolated verification

The installer was checked with WordPress 7.0, PHP 8.4.27, MySQL 8.4.13 and YOOtheme Pro 5.0.59. The upgrade fixture used WordPress core without a theme. The browser checks used headless Chromium at 1366 pixels in English and a simulated 390-pixel Dutch touch layout. No website was updated and no message went to an external address. A physical phone, live SMTP accounts and inbox delivery remain unverified for this build.

| Checks | Passed |
| --- | ---: |
| Saved draft, media, signed approval, single use, blocked changes, deletion, result and unchanged records | 33 |
| Draft preview, review and cancellation on desktop and phone layouts | 8 |
| WordPress mail, concurrent approvals, interrupted outcomes, rate limits and preservation of earlier downloads | 63 |
| WP Mail SMTP Lite 4.11.0 using a local recorder, including forced and editable sender names | 31 |
| Dedicated SMTP settings, signed draft review, simulated connection failure and no fallback | 13 |
| Dedicated SMTP with a loopback TLS receiver, including draft bodies on ports 465 and 587 | 75 |
| Alpha 81 upgrade, WordPress lifecycle and preserved audience records | 60 |
| Help, including 37 administrator questions, search and destinations | 28 |
| Other SMTP plugins and WP Mail Logging with the garden sample | 30 |
| WordPress mail hooks, including sender overrides, logging, recipient changes and nested notifications | 21 |
| **Total** | **362** |

All 128 PHP files in the plugin and tests passed syntax checks. The Dutch catalog compiled with format checks. The ZIP contains the 88 plugin files under `yt-news/`.

Installer SHA-256 `41468c1e3561c0d8f9a19edb4541d47b04886effcac498046bcd6449e65a7bf0`.
