# M01i9 — Journal retention (alpha.29)

18 December 2026. Development candidate only; M01 acceptance and M02 remain locked.

## Scope
Explicit administrator-only cleanup of known test journal entries at least 90 days old. Display total and eligible count in Activity, with a clear empty state and capacity warning. No changes without POST, nonce, setup/activity/privacy capabilities, subscriber readiness and affirmative confirmation that no retention hold applies. The existing site marker lock serializes journal-writing operations. Re-evaluate the cutoff server-side; lock up to 100 oldest eligible known-action rows; delete only those locked IDs matching the age/action/count predicate. Append a new cleanup summary within the same transaction, or roll back. Unknown rows and all non-journal stores remain untouched. No automatic job, schema migration or new setup. No production retention/hold policy qualification: reliance on explicit operator confirmation is intentional in this synthetic staging build. No backup deletion or tamper-proof guarantee. Journal may be full if insufficient old entries are available. No actual cleanup executed.

## Verification
Package: YT_News_0.1.0-alpha.29.zip. SHA-256: 84b6084bfdf4ced6610e779220f90b60db73327e91ffa41aca434e08332bd1b8. Source commit: 76a64a76ebb6afb5537eb21a033c196ab32c143a. All 22 archive files match source Git blobs; CRC and static outbound/scheduling and retention guard/order/confirmation checks pass. PHP CLI and WordPress/MySQL runtime unavailable here. No actual staging modification, runtime qualification or sending. Forms4YT unchanged, main verified unchanged at 473dad14114d13854f14eb3c82188ca8d70b23f8 before this record. No merge or other milestone authorized.
