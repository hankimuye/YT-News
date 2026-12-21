# M04h · WordPress mail changes · 21 December 2026

The [isolated WordPress test](../tests/editor/README.md#wordpress-mail-capture) now compares a new request with an earlier successful capture. It uses WordPress’s existing mail setup, including a simulated site SMTP plugin. Dedicated YT News SMTP remains independent.

| What changed | What the test observed |
|---|---|
| A fresh request used the same mail setup | The comparison passed even with a new mailer object. |
| A mail callback appeared, disappeared or its source file changed | The adapter stopped before calling WordPress mail. |
| The effective mail method, server, port, account, TLS settings, envelope sender or timeout changed | The adapter blocked the test before capture. A fresh explicit capture could establish a new comparison. |
| A plugin replaced the mailer | Neither object captured a message. The original mailer and WordPress hook stack were restored. |
| A plugin delayed preparation beyond the time limit | No message was captured. |
| A WordPress callback delayed the return after capture | One capture, uncertain result and no retry. |

The comparison uses two site-specific keyed digests. One covers mail callbacks, their order and source files. The other covers the effective mail settings after WordPress plugins run. The comparison excludes SMTP passwords and private signing keys. The test runner supplies the earlier digests on subsequent requests. The plugin saves no permanent approval.

## What remains

WordPress runs other plugins synchronously. A 10-second budget lets YT News detect an overrun when control returns. It cannot interrupt another plugin mid-call. Automatic WordPress delivery therefore stays disabled. A live site still needs separate checks of its mail path, timing and actual handoff. The Settings screen continues to prepare a sample locally without invoking site mail hooks.

## Verification

The installer passed 927 checks, including 56 on the WordPress mail path. The test site used WordPress 7.0, PHP 8.4.27, MySQL 8.4.13 and YOOtheme Pro 5.0.59. All 116 PHP files passed syntax checks. The upgrade from alpha.72 kept sending disabled.

ZIP SHA-256 `2b314e1404153c80bcdc7fc1b8202716e3f3b461f9bd61f7d674811cf283d25a`
