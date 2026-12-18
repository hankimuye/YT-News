# M03h · Review a test confirmation in a mail app

Alpha.57 adds an offline confirmation email to the existing **Local Consent** screen. The [newsletter preview](M03-alpha.56-offline-test-email.md) still works independently. No email is sent. Only the confirmation test contains a working visitor link, so keep the file and link private.

## Try it on staging

Use an isolated HTTPS single site with fictional data and outbound mail disabled. Back up the database, site files and private keys before replacing alpha.56 in place. Existing requests still work and require no conversion. Only newly created visitor requests offer the download.

1. In **YT News → Subscribers**, open a fictional subscriber such as `reader@example.invalid` and choose **Consent**. Use an active list with a published notice and a pending association. Initialize local consent storage and request protection if prompted.
2. Tick the box for the simulated agreement and choose **Create test confirmation link**. The manual token test is separate.
3. Choose **Download confirmation email (.eml)** directly below the link within 15 minutes. Returning later through the menu will not recover the private form. You can still use the link if you saved it privately.
4. Open `yt-news-confirmation.eml` in a mail app. The saved notice determines whether the message is in Dutch or English. Both the HTML and plain-text versions identify the list and organization, state the expiry in UTC and contain the same review link.
5. Open the link to review the request. The subscription stays pending until you explicitly confirm on the visitor page. The resulting grant applies only to this simulated list and notice. No real mailbox is verified.

The original link lasts up to 48 hours from creation. Downloading again never extends it. Confirmation, withdrawal, replacement, removal from the list, suppression or a changed notice can end the test early. Use plain text for the list and organization names. If they contain a link or the subscriber address, the screen explains why only the visitor link is available.

## Access, data and limits

The download requires the same administrator session that requested the link, with setup, consent review and test privileges. The plugin adds no role or permission. A signed POST binds the actor, site, issue time, original token and an opaque request identifier. The mailbox, notice, controller and site review address are covered by a keyed digest. The handler rechecks the active list, pending membership, request generation, original assertion, subscriber, suppression and current notice under the site lock and transaction. The attachment is withheld if the reservation fails. A retry checks eligibility again.

The sender is `confirmation@example.invalid`. There is no editable recipient, newsletter content, remote image or tracking link. The only link returns to the same test site's visitor page. The token is in the URL fragment. This is a private credential for the test, including when the message is stored by a mail app.

One new download uses one of the shared five tests per rolling minute and 50 per hour. Tests and campaign rehearsals together have 20 places per minute and 1,000 per hour. Repeating a still-valid download produces the same bytes and consumes no further place. The existing non-autoloaded option `yt_news_test_receipts_v1` holds only an opaque identifier, reservation time and keyed digest for each download. It stores no mailbox, token or message. No campaign record or scheduler job is created.

## Scope

This exercises the local confirmation and shared quota portions of DD-05 Q11 and Q23–Q25. A durable notification outbox, priority for due confirmations, uncertain handoff recovery, restore safeguards and large workload tests remain open. Audience selection still has the 100-membership limit. Live delivery, provider connections and YT Forms integration remain disabled or outside this build.

## Verification

The [maintainer suite](../tests/editor/README.md) uses disposable WordPress 7.0 installations with PHP 8.4.28, MySQL 8.4.13 and YOOtheme Pro 5.0.59 for editor and campaign checks. The upgrade exercise started with an outstanding visitor request on alpha.56. The original link remained usable after replacement, with no new request or download form. The M01 database suite passed its disconnect and retirement check on this run. The earlier intermittent failure on alpha.56 remains unexplained.

| Coverage | Passed |
|---|---:|
| Existing regression suites repeated on alpha.57 | 3,083 |
| English and Dutch message encoding, address, label and URL checks | 76 |
| Upgrade, review, explicit confirmation, withdrawal, suppression and expiry | 28 |
| Permissions, request integrity, storage failures, replay and competing work | 23 |
| English desktop Chromium and Dutch touch WebKit | 8 |
| **Total** | **3,218** |

The test clock allowed a download at 899 seconds and refused it at 900. The visitor could still review the request then. A replacement superseded the earlier link. The replacement could be reviewed one second before the 48-hour deadline. At the deadline even a previously opened review could no longer confirm.

One confirmation download plus four newsletter downloads left 15 of 20 places for the automated campaign. A new sixth download was refused. A repeat of the original returned the same file and left the queue unchanged. The next automated pass processed 15 of 22 recipients. A competing lock and an unsuccessful receipt insert both withheld the file and preserved the full allowance. In the separate 20-campaign workload, the first pass used 5,870 database queries in 3.569 seconds and the last campaign used 399 in 0.210 seconds. These are isolated measurements. The query count remains high.

Chromium saved a byte-identical attachment. Touch WebKit at 390 × 844 verified the localized control and the intercepted attachment response. No physical phone or installed mail app was tested. PHP lint passed on 103 files, the Dutch catalog passed all 1,202 entry checks, and both public GET forms passed separately.

The 69-file ZIP contains only the plugin and matches the staged source. Its size is 365,223 bytes. SHA-256 is `777336ea05c56dec47e0a9425524be46a636cfcdc118bf01913157eb02bf6866`.
