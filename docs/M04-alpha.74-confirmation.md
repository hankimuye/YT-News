# M04i · Subscription confirmation emails · 21 December 2026

Alpha.74 tests a private subscription confirmation through WordPress mail and dedicated SMTP. The administrator still downloads the confirmation as an `.eml` file. No settings have changed and live sending remains disabled.

The [22 integration checks](../tests/editor/README.md#subscription-confirmation-captures) start with a pending subscription on a disposable WordPress site. Each method runs separately against the same request. WordPress captures the message in memory. A local SMTP server captures the English test over STARTTLS on port 587 and the Dutch test over implicit TLS on port 465.

| Action | Result |
|---|---|
| Capture using the original address | Each method produced one message for one fictional recipient. The decoded HTML and plain text matched the private download byte for byte. Both contained the same single review link. |
| Change the address | WordPress stopped before mail hooks ran. SMTP stopped before server lookup. |
| Reject the recipient at the SMTP server | The attempt stopped before sending the message body. There was no retry or fallback. |
| Open the review page | The subscription stayed pending and ineligible for campaigns. |
| Confirm on the review page | The subscriber became eligible for the selected list. The original request could no longer produce another confirmation. |

The existing 15-minute window for preparing a test message is separate from the 48-hour visitor deadline. Neither the capture nor the review extends either deadline.

## Verification

The installer passed 1,046 checks across 26 test groups on WordPress 7.0, PHP 8.4.27, MySQL 8.4.13 and YOOtheme Pro 5.0.59. All 116 PHP files passed syntax checks. The upgrade from alpha.73 kept sending disabled.

Chromium verified the English desktop and Dutch touch downloads. WebKit was unavailable for this run. No external provider or inbox was involved. M04 remains open.

ZIP SHA-256 `47cba34aa07944a5046eedb4da329044be18cc04b140a24a9e5baca9f7a3169b`
