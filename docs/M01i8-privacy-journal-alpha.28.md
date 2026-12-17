# M01i8 — Privacy journal (alpha.28)

18 December 2026. Development candidate only; M01 acceptance and M02 remain locked.

## Scope
An explicit setup, independently versioned InnoDB store with a rollback probe and no automatic DDL. Journal entries for completed synthetic erasure, email correction and nonempty unused-profile cleanup; write on the owning connection before the existing transaction commit. Failure blocks the operation and follows the existing rollback path. Entry contains actor ID, enumerated action, UTC timestamp, random correlation and count. No subscriber ID, address, digest, token or evidence payload is stored. Activity grants show only action, UTC time and count; setup requires setup, activity and privacy capabilities and POST nonce. Diagnostics show storage and inventory. No retroactive entries, full audit trail, production claim, tamper-proof guarantee, automatic purge or complete retention policy. The 10,000-entry cap is enforced under existing marker serialization. This test store retains actor IDs until a qualified retention policy is implemented.

## Verification
Package: YT_News_0.1.0-alpha.28.zip. SHA-256: 9ed85629b6fae657ff70e8c96d450a01f913f3276fbd22ad703a5395baa22556. Source commit: 3980f7805f8be85ed936992fb2669375e6483128. 22 archive files match source blobs, CRC passes, static mail/scheduling scan and three journal-before-commit guards passed. PHP CLI and WordPress/MySQL runtime unavailable here, no live database operations, no actual privacy modification or sending performed. Staging installation and runtime regression remain pending. Forms4YT unchanged, main remains 473dad14114d13854f14eb3c82188ca8d70b23f8 before this record, no merge. No later milestone authorized.
