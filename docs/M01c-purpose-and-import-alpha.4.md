# M01c — alpha.4 staging candidate

2026-12-17. Owner reports working alpha.3. Screenshot shows pending association to active list and no consent; removal and other negative cases not independently demonstrated. Scope remains M01 only, no main merge.

Added explicit purpose schema qualification, immutable versioned notice records with controller and locale, list version pointer, bounded preview/confirm CSV import, and missing-active-list hint. No actual consent grant, verification, privacy/suppression workflow, campaign or sending. Imports create new unverified records with pending association only; existing records untouched. No Forms4YT modification. CSV limit 100 data rows / 64 KiB; preview bound to user/site/list/version, expires in 30 minutes. No automatic retries. Plain text en/nl only in this increment.

ZIP: YT_News_0.1.0-alpha.4.zip, SHA256 30833d05ac0d920ef695db428ab32a0736a29da7734c8cc2e3a265e83b98fee5 (9 files, archive CRC and exact source bytes verified; static scan no sending entry points). PHP CLI and WordPress/MySQL runtime unavailable in build workspace; syntax and runtime still require staging qualification. Owner must keep outbound mail blocked and use only synthetic addresses.

Owner checks: replace alpha.3; lists and subscribers preserved; initialize purpose storage; active list notice v1, unchanged resave stays v1, changed notice v2; CSV preview no writes; new/invalid/duplicate counts; explicit commit creates unverified pending records only; repeated import skips existing; changed purpose or archive between preview/commit blocks import; case conflict skips; no email. Record errors and do not reset storage. M01 remains open pending further work and formal acceptance.
