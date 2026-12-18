# M03b · Audience rehearsal · alpha.48

This supersedes the provisional alpha.48 checkpoint for isolated staging. It does not accept M03, approve a campaign or authorize live mail. The M03 branch remains separate from main.

## What changed

- Select up to ten active lists with published notices. Review aggregate counts and save the reviewed candidate. There is a single-request ceiling of 100 selected associations and 200 relevant consent events per scope. Exceeding a limit fails the review.
- A .invalid address needs confirmed local or reviewed legacy evidence for a current selected purpose. Adding or importing a subscriber alone is insufficient. The reader validates event sequence, time, actor, intent, purpose, generation and withdrawal or hold state. Duplicate qualifying memberships count once per identity.
- Snapshot version 2 uses keyed fingerprints separated by campaign, with stable subscriber IDs for private export and erasure. These are sensitive records. Provisional version 1 remains readable only for privacy work.
- A verified test erasure removes that person's entries from affected snapshots and permanently retires them. Other people's records remain available for their own export and erasure. All writes through the audit entry use the original MySQL session. Export stops at 1,000 snapshots per person. Erasure uses ten-row batches with no export cap.
- The saved review records a consistent historical view. A change committed while the transaction runs can make it immediately stale. A later save recomputes eligibility. Any approval must independently revalidate under locks.

## Evidence from the final package

WordPress 7.0, PHP 8.4.28, MySQL 8.4.13 and YOOtheme Pro 5.0.59 on disposable single sites. No active 5.0.58 theme. The migration case uses historical layout data. Mail and external provider calls disabled. Current run only, with expanded suites counted once.

| Checks | Passed |
|---|---:|
| M01 isolated access, contact, expiry, consent, retention and retirement | 665 |
| M01 InnoDB | 179 |
| M02 content, layout, media, profile, HTML, text, render | 709 |
| Storage, native editor, preview and historical layout upgrade | 50 + 81 + 93 + 34 |
| WordPress lifecycle and replacement from alpha.47 | 60 |
| Campaign preparation from alpha.46 | 42 |
| Audience plan and proof | 27 + 65 |
| Audience integration from alpha.47 | 55 |
| Total | 2,060 |

Four forced connection losses covered candidate insertion and erasure at the subscriber update, audit insert and commit. The three erasure cases compared seven tables via an independent connection and checked a subsequent single successful retry. The run also covered a concurrent list edit, copied campaigns, renewed consent and 1,001-snapshot erasure. Additionally, 80 PHP files passed lint, both public fragment forms passed checks and 1,065 Dutch keys passed format and gettext round-trip checks.

Package YT_News_0.1.0-alpha.48.zip contains 52 files and 292,736 bytes. SHA-256 `311f14ec648ec53fe36704b3c531bdc816eabaf5092a989851c947c4f04a9aff`. ZIP CRC and byte parity verified.

## Staging and remaining work

Back up all tables, private keys and WordPress data. On an isolated copy, replace alpha.47, open a prepared campaign and initialize audience storage. Check a test identity on two lists, withdraw one consent, then review again. The original candidate remains historical. Do not use the M01-only recovery, reset or retirement actions with M03 tables. No browser interaction, mail client, SMTP, live provider, MariaDB or production installation was tested. Next step is explicit rehearsal approval with fresh eligibility and asset checks. No jobs or dispatch in this build.
