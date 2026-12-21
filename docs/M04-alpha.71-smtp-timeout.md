# M04f · SMTP timeout · 21 December 2026

The dedicated SMTP adapter uses one 10-second deadline for an attempt. A delay at one step leaves less time for the rest. The adapter measures elapsed time with a monotonic clock and limits each wait to the time remaining. No administrator setting or extra service is required.

## What happened on the local server

| Server behaviour | Result |
|---|---|
| TLS handshake stalled | Stopped before login. |
| Recipient response stalled | No message body submitted. |
| Several short waits together exceeded 10 seconds | One message captured. The attempt ended after 10.001 seconds with an uncertain result. |
| The final reply arrived in two parts within the deadline | Accepted once the entire reply arrived. |
| The server sent part of a success reply and stalled | Uncertain. No retry or fallback. |
| The server accepted the message and stalled during disconnect | Acceptance preserved. No retry. |

The [isolated SMTP checks](../tests/editor/README.md#dedicated-smtp-capture) exercised STARTTLS and implicit TLS. The shorter 1.2-second tests finished in 1.201–1.203 seconds. A separate local socket check stopped a blocked write after 0.400 seconds with a 0.4-second limit.

The test connector uses a fixed loopback address and honours the remaining connection timeout. Timing on a live host, DNS resolution, external SMTP accounts and the WordPress mail path still require separate qualification. Server acceptance alone cannot establish inbox delivery. M04 remains open and live sending stays disabled.

The installer passed 862 checks, including 176 for SMTP. The test environment used WordPress 7.0, PHP 8.4.27, MySQL 8.4.13 and YOOtheme Pro 5.0.59. All 116 PHP files passed syntax checks.

ZIP SHA-256 `e55840543d1a53390c56e410d4c630c2757550e7fc61b49087ad3fb269059d86`
