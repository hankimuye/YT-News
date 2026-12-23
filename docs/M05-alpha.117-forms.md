# Alpha 117 · Optional newsletter signup through YT Forms

Install YT News 0.1.0-alpha.117 and the separate [YT Forms 1.1.0-rc.1 candidate](https://github.com/hankimuye/Forms4YT/tree/yt-news-subscriptions) on an isolated test site. Use WordPress 7.0 or newer, PHP 8.3 or newer with Sodium and OpenSSL, HTTPS and YOOtheme Pro 5.0.59. The previous Forms 1.0.0 release has no subscription action. No change to an existing Contact Form or Blank Form enrolls a visitor.

## Configure the pair

1. In YT News, choose an active list, publish a current Dutch or English consent notice and select a visitor contact page. Initialize confirmation storage and request protection under **Subscribers → Manage subscriber → Confirm a subscription** if necessary.
2. On a WordPress page or post, open YOOtheme’s **Forms** tab. Choose **Newsletter Subscription** for just a mailbox and explicit consent. Choose **Contact + Newsletter** to keep the contact message independent and opt-in optional.
3. Select the list and review the positions of the required email and separate unchecked checkbox. Count input fields, skipping display-only headings and descriptions. Both mapped fields must be unconditional.
4. Publish the page. In WordPress **Settings → Newsletter forms**, enter its ID, review the notice and field mapping and authorize the form. Saving an edited page invalidates the earlier approval. A changed notice requires selecting its new version and approving the page again. Use a fresh preset for a new instance. Clear stale caches and keep the page cache lifetime below 24 hours.
5. Open **YT News → Subscribers → All subscribers → Form requests awaiting review**. The oldest 50 current requests are listed first. An administrator has 48 hours to review and issue each confirmation email. The recipient has a separate 48 hours to confirm. Opening the link alone grants no consent.
6. Use **Disable form** on the WordPress settings screen to stop new requests. Existing grant and withdrawal records remain in YT News. Before downgrading Forms, replace the candidate elements. The stable release does not interpret them as contact messages.

## What the request does

The protected page token refers to the approved document, instance and revision. It expires after a day. The handler checks the current saved document, approver rights, field mapping, validation, rate limits and applicable spam and upload rules. A mixed-mode ticket issued without a visible newsletter notice can never gain newsletter permission after the fact.

The in-process interface accepts a validated mailbox, an affirmative choice, site and scope identifiers and a request identity bound to the protected render and submitted mailbox. It does not receive contact messages, attachments or delivery settings. The subscription-only action sends no mail. In mixed mode the configured contact actions can still send ordinary notifications. Their outcome is displayed separately.

News rechecks the list, consent notice, suppression markers, withdrawals, account collisions, capacity, cooldown and request limits. A permitted submission records an unverified subscriber, a pending list association and a paired confirmation request in the same transaction. An address that already exists, a suppressed address and an eligible new request receive the same generic public response. No form can grant campaign eligibility. An administrator reviews the current request and authorizes a single confirmation through the existing double opt-in workflow.

## Evidence from the extracted installers

| Offline checks | Passed |
| --- | ---: |
| News admission, duplicate prevention, rollback, limits and the 5,000-record boundary | 79 |
| Paired Forms AJAX handler and News admission | 15 |
| Administrator review, recipient confirmation, campaign eligibility, withdrawal and expiry | 30 |
| Forms builder, field mapping, authorization, submission, renderer, controller and translations | 140 |
| News delivery, 1,000-recipient capacity, recovery, reports, personalization and Alpha 116 upgrade | 159 |
| **Total** | **423** |

The local recorder received all 1,000 distinct background copies in 50 simulated one-minute opportunities. The tests used PHP 8.3.0-dev from WordPress Playground, SQLite in memory, WordPress fixtures, the supplied YOOtheme 5.0.59 Builder classes, Node and local mail recorders. The PHP runtime lacked Sodium and OpenSSL. Token fixtures were local to the test process where required. Chromium was unavailable. The tests do not establish live WordPress behavior, MySQL concurrency, production token handling, browser rendering, connected SMTP, or inbox delivery. No real email was sent.

The two ZIPs contain 121 News files and 44 Forms files. All 141 PHP files passed syntax parsing. The Dutch catalogs include 2,176 News messages and 333 Forms messages. The original Forms 1.0.0 tag and download remain unchanged. This development build has no public release authorization.

## Remaining qualification

Verify the published layout and optional checkbox in the live builder on an isolated site. Exercise fresh and cached submissions, reapproval, cancellation, the 48-hour windows, personal confirmation and withdrawal in browsers with a local mail sink. Check MySQL locking, cron timing, production token handling, the upgrade and the release checklist. Connected mail tests and stable releases require separate approval.

| Installer | SHA-256 |
| --- | --- |
| YT_News_0.1.0-alpha.117.zip | `a6aa95deb3415ac83bacaefc7da27dcfe19e4059961b574961f2b45d5596202a` |
| YT_Forms_1.1.0-rc.1.zip | `46f9c62b7e5dc85c0e9ad0936bdb4373093887ef1c9dd790449e553f036eb064` |
