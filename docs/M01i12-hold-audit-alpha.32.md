# M01i12 — Hold-change auditing (alpha.32)

18 December 2026. Development candidate only; M01 acceptance and M02 remain locked.

## Scope
Site and individual hold changes require initialized journal and InnoDB core options storage. Under the existing marker lock, write only the two dedicated non-autoloaded option keys via SQL with exact prior-value constraint, read back and insert redacted event in the same transaction. No WordPress option update hooks during transaction; option cache invalidated after outcome. Failed write rolls back; uncertain commit explicitly reported. Action, actor ID, UTC timestamp, random correlation and count one only; Activity projects action/time/count, no subscriber target. Ordinary event cap 10,000 unchanged; hold actions allowed to 12,000 total subject to reserving capacity for release of every currently active hold (at most 1001). Retention whitelist adds the four new event types. Existing holds are preserved, no retroactive evidence invented; journal unavailable blocks changes, not existing hold enforcement. No live operations, full legal-hold, backup/partial-restore or PHP runtime qualification.

## Verification
Package: YT_News_0.1.0-alpha.32.zip. SHA-256: 140956626ca77ddc4636a386b841d003d9f014e7022f72d318600156dab35b5c. Source commit: 7f0d76c7a0db9f6cff7c027d37a9d6ce1baca560. All 23 archive files match source Git blobs; CRC and static transaction ordering, reserve arithmetic and no outbound checks pass. PHP CLI and WordPress/MySQL runtime unavailable here. No actual staging modification, runtime qualification or sending. Forms4YT unchanged, main verified unchanged at 473dad14114d13854f14eb3c82188ca8d70b23f8 before this record. No merge or other milestone authorized.

## Remaining M01 work (estimate, not scope reduction)
Consolidate remaining controlled data removal and backup/recovery safeguards; consolidated capability, security, lifecycle, compatibility and functional verification against the approved 50 primary IDs with explicit treatment of later-integration dependencies and any open baseline requirements; formal M01 review and owner acceptance before separately authorizing M02. Verification can require corrections and additional work; no implied deferral or passed checks. Owner prefers fewer larger packages and straightforward practical verification.
