# M04b · Dedicated SMTP · 21 December 2026

Alpha.67 adds an isolated SMTP adapter using the PHPMailer library bundled with WordPress. Each attempt uses a new mailer and connection. The test server runs locally, accepts only synthetic messages and never relays them. No site action supplies credentials or opens a connection. Delivery remains disabled.

## What passed

| Test | Result |
|---|---|
| STARTTLS on 587 and implicit TLS on 465 | Both authenticated over TLS and captured one message for one recipient. Both UTF-8 parts matched the preview byte for byte. |
| Missing STARTTLS, untrusted certificate or wrong hostname | Stopped before login. |
| Authentication rejected | No message submitted. |
| Temporary or permanent rejection | The adapter distinguished the two outcomes at the recipient and final message stages. |
| Server disconnected or timed out after receiving the message | Outcome marked uncertain. No retry or fallback through WordPress. |

Server acceptance means the SMTP server took responsibility for the message. Inbox delivery remains unverified.

## Build record

The [local tests](../tests/editor/README.md) passed 109 SMTP checks and 387 WordPress, message and queue checks. The setup used PHP 8.4.27, WordPress 7.0, MySQL 8.4.13 and YOOtheme Pro 5.0.59. All 113 PHP files passed syntax checks. The archive contains 76 plugin files.

SHA-256 `964907587a636ea590a6b484972e0ef4cd157e1b8fa3e0c0f99524cffed614f0`

M04 remains open. Next comes the administrator's delivery settings and protected SMTP credentials. The current build accepts only the fictional test host. Public server qualification, a hard limit on total attempt time and live sending remain outside this build.
