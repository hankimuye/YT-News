# M04 · WordPress mail plugin compatibility · 21 December 2026

Alpha.79 extends the one-time administrator test to plugins that configure the standard WordPress mailer. YT News uses the site’s existing setup and asks for no second SMTP login. WordPress mail and dedicated SMTP remain the two saved delivery choices. Campaigns, scheduled batches and subscription confirmations remain offline.

## Run a test

1. Install the ZIP over alpha.78 and leave the site’s mail plugins enabled.
2. Open **YT News → Settings → Email delivery**. Keep **WordPress mail** selected. Leave the dedicated SMTP credentials alone.
3. Expand **One-time WordPress email test**. Enter an authorized sender and a single mailbox you control. Choose **Review test email**.
4. Check the displayed delivery method, SMTP host and port when applicable, sender and recipient. If a mail plugin forces a different sender, review that identity before approving. Replies go to the displayed sender.
5. Check the approval box and choose **Send one test email** only when ready for a real attempt. The approval expires after 15 minutes. A mail logger may store the recipient and message. A log entry can appear before transport, so confirm receipt in the mailbox.

If the test is unavailable, expand the panel to read **Mail check**. Keep the site’s existing routing and mail holds in place. The private download and local test remain available independently. An uncertain result can mean a provider received the message. Check the receiving mailbox and server logs before considering another approval.

## Compatibility checks

The [integration runner](../tests/editor/other-mail-trial.py) installs one SMTP plugin at a time alongside WP Mail Logging. It verifies the hashes of these WordPress.org packages. No external plugins ship inside YT News.

| Package or configuration | Result in the isolated test |
| --- | --- |
| Standard WordPress mail with [WP Mail Logging 1.17.1](https://downloads.wordpress.org/plugin/wp-mail-logging.1.17.1.zip) | One PHP mail recorder entry and one log entry |
| [Simple SMTP Mailer 1.1.0](https://downloads.wordpress.org/plugin/simple-smtp-mailer.1.1.0.zip) with the logger | One SMTP handoff and one log entry. A changed server blocks the old approval |
| [Simple SMTP 1.3.4.1](https://downloads.wordpress.org/plugin/simple-smtp.1.3.4.1.zip) with the logger | One SMTP handoff and one log entry. Its mail disable switch blocks the test |
| [WP Mail SMTP Lite 4.11.0](https://downloads.wordpress.org/plugin/wp-mail-smtp.4.11.0.zip) with the logger | One SMTP handoff and one log entry via Other SMTP, with the forced sender and return path |
| [SMTP Mailer 1.1.27](https://downloads.wordpress.org/plugin/smtp-mailer.1.1.27.zip) | Its early delivery hook blocks the form and an older approval. The private preview remains available |

All four supported combinations produced zero messages and zero WP Mail Logging entries during review. A repeat submission produced no second handoff or log. The recorder received exactly one intended recipient, HTML and plain text. The logger observes the initial WordPress arguments and can therefore store the plain-text version.

## What YT News verifies

- Opening Settings checks the installed mail path without invoking mail callbacks. Review uses a temporary mailer without recipients or message content for the sender and configuration hooks. Its sending methods are disabled. The separate WP Mail SMTP integration continues to read the effective connection through the plugin’s configuration interface.
- Confirmation is bound to the administrator, site, method, saved revision, mail callbacks, approved message, recipient and a keyed fingerprint of the effective route. The fingerprint includes the account identity without storing an SMTP username or password in the form or receipt. The real handoff starts only after a committed receipt reserves this request.
- Before calling WordPress, the generic adapter checks the reviewed transport again. It verifies the supplied arguments after mail filters, checks the resulting mailer, supplies the two message formats and rechecks the envelope before dispatch. Changes to the recipient, added copies, attachments, altered content and changes of server, account, encryption or transport stop the test. A nested request cannot borrow this approval or overwrite a successful receipt.
- Unknown replacements for the global mailer or WordPress mail function, unverified early delivery through `pre_wp_mail`, or unsupported mail transports stay blocked. A plugin that handles delivery itself can bypass the point at which the recipient and both message formats are available for inspection. Only the existing verified WP Mail SMTP restore callback is allowed on that early hook. YT News makes no attempt to switch to PHP mail on SMTP failure.
- Existing WordPress plugins execute with their usual site privileges. The checks cover the reviewed handoff. They cannot control independent actions by other plugins or downstream forwarding by a mail provider.

The [hook tests](../tests/editor/mail-hooks-trial.py) cover ordinary filters, sender overrides, success and failure logging, late recipient and connection changes, a nested notification and repeat submissions. The [WP Mail SMTP tests](../tests/editor/wp-mail-smtp-trial.py) also cover late changes to encoding and recipients.

Verification used WordPress 7.0, PHP 8.4.27, MySQL 8.4.13 and YOOtheme Pro 5.0.59 with simulated PHP mail and SMTP recorders. The dedicated SMTP tests used a local TLS receiver. No external email was sent. Live deliverability and other plugin versions remain unverified.

ZIP SHA-256 `1b6a8d4461e0e99cdd780f79283c56454e4e03b31e9ba822223c6032b4e61525`
