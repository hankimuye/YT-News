# M04g · SMTP server checks · 21 December 2026

Alpha.72 checks the dedicated SMTP destination and uses a login saved through the WordPress Settings form in an isolated test. There is no new setup step. Saving the form and running a local test in the administrator interface still make no connection.

## What the tests verified

| Condition | Observed result |
|---|---|
| Correct temporary login saved for the site and port | The local server authenticated once over STARTTLS on 587 and once in a separate implicit TLS test on 465. Each test captured one message addressed to one fictional recipient. |
| Missing or incorrect key, altered encrypted record, changed site or mismatched port | Stopped before looking up the server. |
| Unexpected host or port | No lookup or connection. |
| Empty, invalid, private, loopback, link-local, multicast, mixed public and private, or late DNS answer | No connection. |
| Multiple permitted addresses | One lookup. The connection used the first checked numeric address. TLS still verified the original server name. |

The [test setup](../tests/editor/README.md#dedicated-smtp-capture) supplies synthetic IPv4 and IPv6 answers. A repeat lookup would return a loopback address. The test checks that no repeat lookup occurs. After checking the numeric destination, the test connector uses only a local capture server. The connector never opens the supplied public addresses.

This covers the local destination and credential checks for T09, T14, S11, S12 and S14. The tests do not establish live DNS timing, external account acceptance or inbox delivery. M04 remains open. Live sending stays disabled.

The installer passed 902 checks, including 200 SMTP transport checks and 16 saved-login checks. The test site used WordPress 7.0, PHP 8.4.27, MySQL 8.4.13 and YOOtheme Pro 5.0.59. All 116 PHP files passed syntax checks.

ZIP SHA-256 `c69b27430d79d61d5f72c73ca1cbed79b0848476cdbf5d2fe78202eb02e66e35`
