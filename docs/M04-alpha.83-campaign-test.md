# M04 · Alpha 83 · Test a saved campaign

21 December 2026 · WordPress plugin `0.1.0-alpha.83`

Alpha 82 introduced a one-recipient test of a saved newsletter. The site owner confirmed receipt in Apple Mail. Alpha 83 adds the same option to a campaign, using the copy stored when the campaign was created. Editing or deleting the original newsletter leaves that copy intact.

Replace Alpha 82 in place and reopen any outstanding review forms. The upgrade uses the existing campaign storage, permissions, mail settings and test receipts. It adds no tables or scheduled jobs.

## Try it

1. Open **YT News → Newsletters → Campaigns** and select **Review campaign draft** for the campaign you want to test.
2. If you have no campaign yet, select a saved newsletter and choose **Review newsletter**. For a site using WP Mail SMTP, leave the plugin enabled and select **WordPress mail**. Choose **Create private campaign draft**. No audience is required.
3. Expand **Send a test of this campaign**. Check the sender and delivery method. Enter one address you control and choose **Review test email**.
4. Check the campaign reference, revision, subject, sender, recipient and plain text. **Cancel** returns to the campaign. To send a real test, select the approval checkbox and choose **Send one test email**.
5. The result appears once when you return to the campaign. Acceptance means the service took the message for processing. Check your inbox and spam folder for **[YT News test]**. If the result is uncertain, check the mailbox and mail log before starting another test.

To check the version that will be tested, change the original newsletter after creating a campaign. The campaign test should still contain the earlier article. To include later changes, prepare another campaign. You can also use **Download campaign preview (.eml)** to open the saved content without sending mail. The **Help** tab explains both options in English and Dutch.

## What changes in a test

YT News keeps the stored HTML and plain-text articles. It adds the test prefix to the subject and uses the reviewed sender for the test, replies and footer, with a test notice in the saved newsletter language. Unsubscribe links remain inactive. Article links work and email apps can load remote images. The test stops if a saved image has changed or disappeared. Image URLs can still serve different content after delivery. A logging plugin may record the message and recipient.

The campaign keeps the choice of WordPress mail or dedicated SMTP even when the site default changes. Each review checks the current configuration for that method. If the connection fails, YT News does not try a different method.

## What approval covers

The test requires an administrator on an eligible HTTPS site with campaign preparation, mail settings and test permissions. The server checks the campaign, both message versions, account, single recipient, sender and delivery settings. Substituting another campaign with identical content invalidates approval. The server verifies the saved content and mail method again while reserving the one-time receipt, then releases the database lock before contacting the mailer. Repeating an approval cannot submit another copy. The form lasts 15 minutes. Shared limits are 5 tests per minute and 50 per hour.

No test adds a subscriber or changes audience selection, campaign approval, schedule or queue. Subscriber delivery and live subscription confirmations remain disabled.

## Isolated verification

The checks used WordPress 7.0, PHP 8.4.27, MySQL 8.4.13 and YOOtheme Pro 5.0.59. The core upgrade check used WordPress without a theme. Browser checks used headless Chromium, including a 1366-pixel English desktop and a 390-pixel Dutch touch layout. The mail tests used local recorders and a loopback TLS receiver. No live site was updated and no email left the test environment. Receipt on a physical phone and live provider delivery remain unverified for Alpha 83.

| Checks | Passed |
| --- | ---: |
| Existing Alpha 82 campaigns, signed review, images, receipt, list position and queued rehearsal | 40 |
| Campaign test review and cancellation with keyboard and touch | 10 |
| Offline campaign preview and browser downloads | 35 |
| Saved newsletter tests and browser review | 41 |
| WP Mail SMTP Lite 4.11.0 with a recorder, including saved campaigns and forced sender fields | 45 |
| Dedicated SMTP settings, changes to the site default, simulated connection refusal and no fallback | 17 |
| Dedicated SMTP with a loopback TLS receiver, including campaign bodies on ports 465 and 587 | 89 |
| WordPress mail, concurrent approvals, interrupted outcomes, rate limits and preservation of old results | 63 |
| Other SMTP plugins, logging and WordPress mail hooks with the sample | 51 |
| Help, including 38 administrator questions, and tab permissions | 56 |
| HTML, plain text, multilingual content, footer boundaries and size limits | 127 |
| WordPress lifecycle and audience preservation during the Alpha 82 upgrade | 60 |
| **Total** | **634** |

All 128 PHP files passed syntax checks. The Dutch catalog compiled with format checks. The installer contains only the 88 plugin files under `yt-news/`. See the [test instructions](../tests/editor/README.md) for reproduction.

Installer SHA-256 `654ea04828f581c92d389f51cb8bf790816ade7304792243dcf85e0db69ac9e9`.
