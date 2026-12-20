# M04a · WordPress mail capture · 21 December 2026

Alpha.66 starts from the [completed M03 build](M03-completion-review.md). The first M04 test passes a newsletter through WordPress `wp_mail()` on a disposable site. The test mailer captures the result in memory before any handoff. The installed plugin keeps its existing private email download. Campaigns and confirmations cannot send mail.

## Result

The envelope and To header each contained the same single fictional address. Both UTF-8 alternatives matched the preview byte for byte. WordPress normally replaces some emoji in HTML with external images. The adapter passes the plain text through WordPress first, checks the resulting message, then adds the original HTML to that message only.

Extra recipients, attachments, altered content and unexpected headers blocked the test. A preempted call, false return or lost result gave no proof of success and caused no retry. Ordinary WordPress messages stayed plain before, during and after the test. The temporary hook was removed.

## Verification

The [isolated tests](../tests/editor/README.md) passed 387 checks on WordPress 7.0, PHP 8.4.27, MySQL 8.4.13 and YOOtheme Pro 5.0.59.

| Coverage | Passed |
|---|---:|
| WordPress mail capture | 31 |
| Fresh installation, alpha.65 upgrade and diagnostics | 121 |
| Test and confirmation message formats | 110 |
| Private newsletter downloads, restore holds and confirmation queue | 107 |
| Restricted shared hosting | 18 |

All 110 PHP files passed syntax checks. The ZIP contains 74 plugin files. SHA-256 `47a6f43c7baad356a082668f3208dcfa8d8e21d0b5dc11371160ae9d2685d4af`.

M04 remains open. Next comes isolated SMTP testing. The site's actual mail setup, time limits, external accounts and delivery have not been tested.
