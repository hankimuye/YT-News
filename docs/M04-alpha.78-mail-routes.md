# M04 · One-time email tests · 21 December 2026

Alpha.78 supports three configurations through two saved delivery methods. The WordPress option follows the supported mail setup on the site. The dedicated option uses an independent YT News connection. An administrator can confirm one real sample. Campaigns, scheduled batches and subscription confirmations remain disabled for delivery.

## Choose a method

| Site configuration | Selection in YT News | What the review should show |
| --- | --- | --- |
| Standard WordPress mail | WordPress mail | WordPress mail |
| WP Mail SMTP Lite 4.11.0 using Other SMTP | WordPress mail | WP Mail SMTP and the configured server and port |
| Separate YT News account | Dedicated SMTP | Dedicated SMTP and the saved server and port |

1. Install over alpha.77 or the diagnostic alpha.77.1. Open **YT News → Settings → Email delivery** on the HTTPS test site as an administrator.
2. Keep WP Mail SMTP enabled if it handles site mail. Leave the separate SMTP login fields alone. If you change the selected method, save it before testing.
3. Expand **One-time WordPress email test** or **One-time SMTP email test**. Confirm that you recognize the method shown. Check the sender and use one recipient mailbox you control.
4. Choose **Review test email**. Check the site, method, sender, recipient and message. Only check the approval box and choose **Send one test email** when you want a real send. Cancel to leave without sending. The form expires 15 minutes after opening Settings.
5. Check the recipient mailbox and spam folder for a subject starting with `[YT News test]`. Acceptance means the service accepted the handoff. Only a received copy verifies inbox delivery. If the result is uncertain, check the mailbox and server logs before considering a new test.

**Run local test** and **Download preview (.eml)** remain separate offline controls. Saving credentials, opening a form and reviewing a sample do not start a mail connection.

## Existing WP Mail SMTP connection

The integration uses WordPress `wp_mail()` and a fresh instance of the plugin’s mailer for this message. It respects the configured SMTP connection, forced From name and address, and return path. The sender receives replies. YT News leaves the password with WP Mail SMTP. It checks a keyed account identifier and the route again at confirmation. It restores the previous WordPress mailer after the call.

This build covers immediate sending via **Other SMTP** with TLS or SSL. API mailers, paused sending, queued sending and additional mail callbacks outside the checked path can block the test. The Mail check line explains the reason. No plugin is disabled and no secondary method is tried. Plugin and host logs may retain test details. The ten-second threshold classifies late returns as uncertain. It cannot interrupt a blocking third-party call.

## Dedicated SMTP

The site needs OpenSSL, DNS and secure sockets, plus a separate `YT_NEWS_SMTP_KEY` supplied in server configuration. The key must be 32 random bytes encoded in base64. Keep it outside the database and back it up separately. This key is unnecessary for either WordPress configuration.

Use one authorized public SMTP hostname, STARTTLS on port 587 or implicit TLS on port 465, and a login supporting AUTH LOGIN. The encrypted login is bound to the site, server and port. Changing the server or port requires fresh credentials. An old offline profile can still be tested locally. It cannot supply credentials for a real connection.

The dedicated mailer uses a single checked numeric destination, verifies the original DNS name and certificate and requires TLS 1.2 or 1.3 before login. Mixed public and non-public address sets are rejected. The ten-second budget includes resolution and communication. A slow synchronous DNS call can return late, at which point the connection is refused. Only a complete final 250 reply after message data counts as acceptance.

## Scope of verification

The site owner previously confirmed receipt of the alpha.77 native WordPress sample with WP Mail SMTP deactivated. The alpha.78 checks use a disposable WordPress site and local mail receivers. No test contacted an external SMTP provider. A connected test with WP Mail SMTP enabled remains open.

- The [plugin integration test](../tests/editor/wp-mail-smtp-trial.py) uses the official WP Mail SMTP Lite 4.11.0 ZIP. Only the socket transport is replaced. Its 20 checks cover the actual WordPress and plugin calls, both message formats, a single recipient, forced and editable sender fields, account and server changes, plugin removal, disabled or queued sending, extra recipients, rejection and resubmission.
- The [phone layout test](../tests/editor/wp-mail-smtp-browser.py) passed six checks at 390 × 844 in Chromium. It verifies the displayed route, read-only sender controls, review page and initially unchecked consent.
- The [dedicated settings test](../tests/editor/smtp-trial-settings.py) passed 11 checks covering an upgrade with old credentials, host binding, signed review, a restore hold, connection refusal and replay. The [loopback test](../tests/editor/smtp-trial.py) passed 61 checks with both TLS modes and synthetic DNS, including failed authentication, invalid certificates, lost replies and final acceptance.
- The [standard WordPress test](../tests/editor/wordpress-trial.py) passed 61 checks. The [browser test](../tests/editor/wordpress-trial-browser.py) passed ten checks across English desktop and Dutch touch layouts.

Every route shares the existing limit of five tests per minute and 50 per hour. A committed receipt prevents duplicate submissions of the same approval. The receipt contains no address, login or message body. The separate campaign approval and worker rules are unchanged.

ZIP SHA-256 `69703bc1ec17a7406b6e0e499e9052ecf00869933ea264d3b62a7967b3420f19`
