# M01 — cumulative staging verification gate (alpha.7)

2026-12-17. Candidate YT_News_0.1.0-alpha.7.zip SHA256 2c2b0dea93997b3a927323a6d371d5833dc091b74ce79f30c04f33072294c48c. No code change. Owner staging WP 7.2, PHP 8.5, YOOtheme Pro 5.0.59, Apache, MySQL 8.0.46-37 compatibility adjustment; no outbound delivery and synthetic-only tests. No Forms4YT modification, main merge, later milestone approval.

## Prior observed/reported evidence
- CV01 platform activation and list storage: owner reported create/archive working; screenshot evidence for list creation.
- CV02 subscriber creation and pending list association: owner reported working and screenshot shows pending association, no consent.
- CV03 CSV import and versioned notice management: owner reported appears to work; alpha.5 reported everything works. Counts and negative paths not individually evidenced.
- CV04 global suppression and local export: owner reported working; local JSON showed one synthetic subscriber, pending association, empty consent evidence, no eligibility. Removed address shown and re-add blocked. Remaining negative/privacy integration tests pending.
- CV05 consent simulation: owner screenshot shows confirmed version 2 exercise with timestamps and explicit ineligibility; not real consent or verification.

## Open checks (owner-operated)
- CV06 Create new synthetic .invalid subscriber, pending membership to active test list with published notice. Generate token A. Wrong token such as 64 zeroes must be refused. Generate replacement B, A refused, B accepted; browser reload/re-submit of confirmation must be refused as used. Actual status remains unverified/pending.
- CV07 Generate token for another fresh synthetic subscriber and wait at least 16 minutes before confirming. Expired token refused; replacement may be issued. Keep raw tokens private.
- CV08 Generate another pending token against a disposable test list, amend notice then try original confirmation (browser Back to previously open confirmation form); reject changed scope, new notice version available. Archive or remove pending association before confirmation in separate exercise: must reject. No production lists.
- CV09 Download successful synthetic exercise JSON and inspect consent_evidence empty, simulated_consent_tests confirmed, no digest or token. Suppress then remove test data, export again: no mailbox, no memberships, simulation history empty; manual and CSV re-add blocked including folded variant. Verify unrelated test data unaffected.
- CV10 Deactivate and reactivate plugin (not delete/uninstall); list, subscriber, notice, simulation history and suppression remain. Overview readiness remains passing; no mail or unexpected errors. Review any PHP logs locally without sharing addresses or credentials.

## Limits and gate
No local PHP CLI/WordPress/DB runtime suite; packaged source byte/CRC verification and static checks not runtime qualification. Current consent exercise is a staging-only simulator, not actual consent issuance, public confirmation, evidence ledger or delivery authorization. Privacy removal restricted to suppressed .invalid records; folded SHA-256 digest remains sensitive, production keyed matching/retention, full privacy integration, audit and production consent are unqualified. Exact historical AR-01 unavailable and DD08 adopted as controlling; no invented claim of exhaustive 65-requirement coverage. Review those gaps against approved M01 scope before final acceptance; M01 stays open unless user separately approves any needed deferral and formally accepts after checks. No progression or merge.
