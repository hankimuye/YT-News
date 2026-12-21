# M04 · One-time WordPress email test · 21 December 2026

Alpha.77 adds one administrator-approved test through standard WordPress mail. Each confirmation can start at most one attempt. Installing the plugin, saving settings, downloading a preview and opening the review screen never start an attempt. Campaigns, subscription confirmations, scheduled workers and dedicated SMTP cannot send real mail.

## Run an authorized test

1. On the approved HTTPS test site, open **YT News → Settings → Email delivery** as an administrator. The saved method must be **WordPress mail**.
2. Expand **One-time WordPress email test**. Enter a name, an address you are authorized to send from and one mailbox you control. The sender also receives replies. The fictional preview addresses are rejected.
3. Choose **Review test email**. Check the site, sender, recipient, subject, plain text and UTC expiry. The form lasts 15 minutes from when Settings opened. **Cancel** returns to Settings without a send.
4. Only when you intend to send a real message, check the approval box and choose **Send one test email**. This approves that sample on that site through WordPress for that recipient only.
5. Check the recipient’s inbox and spam folder for a subject starting with `[YT News test]`. Check the sender, reply address and content. The message includes HTML and plain text with inactive unsubscribe links. The test makes no subscription or settings change.

The test uses the standard WordPress mail function and bundled mailer. A site with an overridden mail function, custom mail hooks, a preempting transport or unavailable PHP mail may offer only the private preview. YT News leaves those integrations in place. It does not switch transports.

## Interpret the result

| Result | Meaning |
| --- | --- |
| WordPress accepted the test | WordPress returned success. The receiving mailbox still needs to confirm delivery. |
| Blocked | YT News could not safely start the handoff. Check the method, permissions, storage and restore status. |
| Uncertain | WordPress returned an ambiguous result, took too long, or the final result could not be stored. Check the mailbox and site logs. YT News never retries that request. |

Approval covers the administrator, site, method, settings revision, mail path, exact sender, recipient and message. A changed form, configuration or expired approval cannot authorize an altered send. Each new attempt shares the five-per-minute and 50-per-hour limits with the other tests. A repeat submission returns its recorded outcome. A new review is a separate authorization.

The private receipt contains the request ID, time, keyed digest and outcome. The plugin does not retain addresses or message contents in that receipt. The host mail system can keep its own logs. Alpha.76 receipts remain usable. If downgrading after an accepted manual test, use the matching pre-upgrade backup on an isolated site. Alpha.76 cannot interpret the new acceptance result.

## Verification

The [WordPress runner](../tests/editor/wordpress-trial.py) passed 61 checks. Two concurrent confirmations made one call to the local recorder. False returns, lost replies and failed outcome writes remained uncertain on resubmission. A failed initial write prevented any call. The checks also covered altered addresses, unauthorized fields, changed plugins, revoked permissions, a restore hold, a prior WordPress mailer, rate limits and the upgrade from alpha.76.

The [browser runner](../tests/editor/wordpress-trial-browser.py) passed ten checks in offline Chromium, using an English desktop window and a Dutch 390-pixel touch viewport. Both required a separate approval before the recorder received a message. Reloading the result page made no second call.

All 1,538 checks in 27 groups passed on WordPress 7.0, PHP 8.4.27, MySQL 8.4.13 and YOOtheme Pro 5.0.59. All 119 PHP files passed syntax checks. The installer contains 80 plugin files. Native mail and remote connections were disabled in the WordPress fixture. No external message was sent.

M04 remains open. Actual host handoff, sender authentication, delivery timing, inbox appearance and dedicated SMTP still need separate qualification. The ten-second check classifies late returns as uncertain. It cannot interrupt a blocking PHP mail call.

ZIP SHA-256 `e73c2b47ef1595cdedbf7eacf7bbc19a0cfc493247ada81b8a2a4abcb491a58e`
