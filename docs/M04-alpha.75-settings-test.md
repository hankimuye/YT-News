# M04 · Repeated Settings tests · 21 December 2026

Alpha.75 connects the signed **Run local test** form to WordPress mail and dedicated SMTP in the isolated test environment. On an installed site the button still prepares the sample locally. It opens no connection. Live sending remains disabled.

## What happens on a double-click

YT News records the request before calling the test mailer. A second submission of the same form uses the saved result and consumes no extra slot. If the first attempt is still running, its result is uncertain until it finishes. Opening a fresh form creates a new request.

The [isolated tests](../tests/editor/README.md#repeat-submissions-from-settings) used the same Settings form and saved delivery method as the administrator.

| Test | Result |
|---|---|
| Two WordPress processes submitted one SMTP request | One connection, one message and one slot. The second process saw an uncertain result while the first was waiting. A later repeat returned the saved success. |
| WordPress mail ran with a second submission inside the first | Only the original reached the mailer. The HTML, plain text and single recipient matched the sample. |
| Saving the initial request failed | The mailer never ran. |
| The mailer lost its reply, or the database could not save the final result | The result stayed uncertain. A repeat made no second attempt. |
| The server refused the recipient | The test failed before sending the message body. No fallback occurred. |

Campaign and confirmation downloads remain repeatable. Their receipts still use three fields. Settings tests add a fourth field for the result. The record contains no address, login or message body. Alpha.75 reads earlier receipts. For a downgrade to alpha.74, restore the matching pre-upgrade test database because that build cannot read the extra field.

## Scope

This addresses repeated submissions from the [M04 review](M04-review-alpha.74.md). The tests used an in-memory WordPress mailer and a local SMTP server with temporary credentials. A real mailbox, sender and site mail configuration still need separate approval and testing. No campaign or subscriber list was needed.

## Verification

The installer passed 1,150 checks across 30 test groups on WordPress 7.0, PHP 8.4.27, MySQL 8.4.13 and YOOtheme Pro 5.0.59. These included 24 WordPress and 44 SMTP checks of the Settings request. The upgrade test preserved existing receipts and rejected the old form. All 117 PHP files passed syntax checks. All 79 packaged files matched the repository.

ZIP SHA-256 `c1a6364096642b0244aac16956338888ce5c10f5dc28f4e46f5998e80902e1ec`
