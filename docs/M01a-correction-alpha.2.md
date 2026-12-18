# M01a correction alpha.2 — list creation diagnostic

Owner screenshot 17 December 2026 shows mailing-list form accessible, no lists and generic failed notice after submission. This is negative runtime evidence: activation and list screen rendering observed, creation not accepted. The exact original failure is unknown. The displayed papercalf.com domain requires owner to reconfirm isolated staging before installing or testing corrected build. No direct site access.

Correction: use plugin-prefixed form input names, normalize boundary whitespace and textarea CRLF, validate UTF-8/length/control characters/markup directly rather than compare filterable sanitizer output, normalize request UUID case; preserve authorization, nonce, unique request key, schema, readiness and escaped output. Propagate allowlisted reason codes, including database failure classifications without SQL/PII; no automatic retry. No schema migration, deletion, subscribers, email, scheduling, Forms4YT or new milestone. Source review and ZIP integrity/form mapping checks passed, PHP runtime/lint unavailable. Owner must retest exact simple title, then archive and persistence. No ledger pass claimed.

Package YT_News_0.1.0-alpha.2.zip, 22650 bytes, SHA-256 3242c986ad79d46b1b94b7f5d03ebf2cb21ebe8b6875f81a6f8351cac061226f.
