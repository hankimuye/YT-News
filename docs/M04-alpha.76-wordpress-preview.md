# M04 · Private WordPress email preview · 21 December 2026

Alpha.76 lets an administrator inspect a sample addressed to one person. The plugin builds a private file locally. It does not call WordPress mail, contact an SMTP server or send a campaign.

## Check the sample

1. Open **YT News → Settings → Email delivery** with **WordPress mail** saved as the default. A fresh installation already uses it.
2. Under **Preview a WordPress email**, enter a sender name, a sender email and one test recipient. The prefilled fictional addresses work. You can also use ordinary email addresses in this form.
3. Choose **Download preview (.eml)** and open the file in your mail app. Check the recipient, sender and reply address. The sender address also appears in the footer as the contact in both HTML and plain text.
4. Keep the file private. The unsubscribe links are inactive. Reload Settings to try different details after a download.

The form accepts a single address per field, using a simple ASCII mailbox and domain. Plus addresses are supported. The sender name can contain Unicode. YT News does not verify ownership or deliverability. The separate **Run local test** still requires a fictional recipient ending in `@example.invalid`.

## Repeat downloads and privacy

Each form is valid for 15 minutes. A new download uses one of the shared five tests per minute and 50 per hour. Submitting the same details again returns identical bytes without spending another slot. A different sender, recipient, message or saved delivery configuration requires a fresh form. A restore hold blocks downloads.

The receipt contains a request ID, a time and a keyed digest. YT News saves neither address, the name nor the message body in the receipt. No subscriber lookup, consent change or settings update is needed. The download does not establish a successful mail test or authorize a later send. No database migration is required.

## Verification

The 25 automated test groups passed 1,467 checks, including 52 [preview and upgrade checks](../tests/editor/wordpress-preview.py) and six [browser checks](../tests/editor/wordpress-preview-browser.py). The isolated installation used WordPress 7.0, PHP 8.4.27, MySQL 8.4.13 and YOOtheme Pro 5.0.59. Chromium downloaded the file at desktop width in English and in a 390-pixel Dutch touch viewport. The checks parsed the message and both alternatives. A physical phone, a mail app and live delivery remain untested.

The upgrade from alpha.75 preserved existing Settings results, audience associations and suppression. Both mail adapters still passed their isolated tests. All 117 PHP files passed syntax checks. The installer contains only the 79 plugin files.

ZIP SHA-256 `947f68d068a311934e70f1b0b6adb30e9471b5fcd1f26f9c2d25e60e5c6e56fd`
