# M01i2 — Installation diagnostics (alpha.22)

Owner requested continued implementation and fewer fragmented manual tests. This candidate consolidates read-only installation checks; no new milestone is authorized.

- Administrator setup and activity permissions both required; no subscriber data changes, automatic repairs, schema changes or email dispatch. Reports contain check identifiers, status and UTC timestamp only. The .invalid suffix check is deliberately conservative; an earlier address outside that suffix can trigger attention without identifying or removing it.
- Checks inspect storage metadata, request protection and suppression key readiness, delivery inhibit state, membership links, erased address/association invariants, status vocabulary, and notice pointers. Database scans may be expensive on large installations. No recovery, concurrency, role/nonce or full runtime proof is supplied.
- Static verification: 21 archive files matched development source blobs at 33ae9689a704b3a4fc58544c1dc8da53ac497654; ZIP CRC passed; only four files changed/added versus alpha.21. No direct outbound/cron invocation found by static scan. PHP CLI unavailable; staging runtime not independently verified. Prior alpha.15–21 runtime confirmation remains incomplete.
- SHA-256: d7d6c7aa581844e64be06e8fa876a9e60a0aff72d81848e79747c9ed39eebbdd.
- Main verified unchanged. Forms4YT untouched. No real emails sent. M01 acceptance remains open and M02 locked.
