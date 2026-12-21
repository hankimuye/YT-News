# M04e · Campaign test email · 21 December 2026

1. In **YT News → Campaigns**, choose **Review campaign draft**.
2. Expand **Test this campaign** and leave the recipient set to `preview@example.invalid`.
3. Choose **Download test email (.eml)** and open the file in a mail app. Keep it private. Unsubscribe links are inactive. Your mail app may load external images.

The file contains the sender, subject, HTML and plain text saved when you created the campaign. Later edits to the newsletter leave that version unchanged. The campaign keeps its own delivery method even when the default for new campaigns changes.

WordPress mail needs no SMTP login. Dedicated SMTP requires access to the [saved test login](M04-alpha.68-delivery-settings.md). If the login is unavailable, the SMTP test stops. After replacing the login, reopen the campaign. No recipient list, campaign approval or queue is needed. The download shares the existing limit of five tests per minute and 50 per hour with newsletter downloads and [Settings tests](M04-alpha.69-local-test.md).

Both methods prepare the file locally. No site mail hook runs and no mail server is contacted. M04 remains open. Provider authentication, actual handoff and inbox delivery require separate verification.

## Verification

The [isolated tests](../tests/editor/README.md) used WordPress 7.0, PHP 8.4.27, MySQL 8.4.13 and YOOtheme Pro 5.0.59. Both methods preserved the UTF-8 headers and both message bodies after edits to the original newsletter. Chromium downloaded one file and stayed on the campaign review page in English at 1366 pixels and Dutch at 390 pixels.

All 795 checks passed, including 35 new campaign download checks. Tests with earlier builds covered campaign preparation, names, approvals and staged work. All 116 PHP files passed syntax checks. The installer contains 79 plugin files.

ZIP SHA-256 `ccb376a0ce79b8b7fd56e9d428e07007fe0d787e60a6b34bb54ed7ab1c83f0d1`
