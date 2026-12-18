# YT News — M01 consolidated verification, alpha.33
18 December 2026 | M01 candidate, not final acceptance

## Identity and results
- Package: YT_News_0.1.0-alpha.33.zip; SHA-256 7be932a6ca2e72a0b9fe2c975858228549333a33130587af50f5f99efae8e7d0.
- Source: hankimuye/YT-News, m01-foundation-audience, product commit 58e8ca5fde5901c9c876fcdd524aab8ada1204a5; draft PR #14. No product changes in this review.
- ZIP CRC: passed; 24/24 file contents identical to workspace and remote Git blobs at product commit.
- PHP 8.4.29 CLI: 22/22 plugin files linted successfully, and the standalone test harness linted successfully.
- Isolated PHP tests: 93 passed, 0 failed. WordPress capabilities and selected DB reads are stubbed; no real WordPress bootstrap, SQL execution, networking or email. Tests include rejection of malformed addresses and notices, evidence metadata, capability mapping, malformed hold state, request windows, journal capacity and reset gate. They are not 93 requirements or end-to-end checks.
- Static scan found no direct calls to wp_mail, mail, wp_remote_get/post/request, curl_exec, wp_schedule_event or wp_schedule_single_event in plugin PHP. This is limited static evidence, not a network monitor.
- Owner's earlier staging reports: list creation/archive, subscriber creation/search, pending association, CSV and notice flows, synthetic confirmation, withdrawal, suppression, protected blocking and other local workflows. Earlier alpha.7 owner reported invalid/reused and expired token and deactivate/reactivate tests. These are owner-reported, not a complete alpha.33 regression.
- Staging target remains owner-reported WordPress 7.2, PHP 8.5, Apache, YOOtheme Pro 5.0.59, MySQL 8.0.46-37. PHP 8.5/MySQL runtime, migration, concurrency, recovery, actual ordinary-role end-to-end and host key custody not verified here. Earlier non-synthetic-looking mailbox was observed; no current inventory certification.
- No actual fixture reset, destructive purge, real email, Forms4YT modification or main merge performed.

## Requirement review
This updates the 50-ID M01-FR-01 ledger; partial means evidence exists but the full criterion is not certified. Dependency means later integration is required, not a pass. Open means a required capability is missing. Synthetic consent is never actual consent.

| ID | Status | Current evidence / unresolved element |
|---|---|---|
| P02 | Partial | No builder; absent/incompatible theme runtime scenario untested. |
| P03 | Partial | Forms4YT untouched; missing/unsupported integration runtime untested. |
| P04 | Partial | Prior owner activation evidence; fresh activation and no external side effects not independently exercised. |
| P05 | Partial | Namespaced tables, stub nondefault prefix; real collision test absent. |
| P06 | Dependency | Campaign storage/artifact approval M02/M03. |
| P07 | Partial | Unique stored identities and lock paths; actual concurrency untested. |
| P08 | Partial | Transaction and failure guards; DB failure injection untested. |
| P09 | Partial | Lock/version and readiness checks; interrupted migration recovery untested. |
| P10 | Partial | Prior upgrades observed; downgrade and future-schema test absent. |
| P11 | Partial | Prior owner deactivate/reactivate pass; later dispatch integration not present. |
| P12 | Partial | Preservation by default; uninstall/reinstall with other data untested. |
| P13 | Partial | Guarded offline synthetic reset exists; complete retirement purge remains unimplemented. No reset performed. |
| P15 | Partial | Redacted diagnostics/activity and protected keys; seeded real leak/host custody verification absent. |
| P17 | Partial | Dispatch inhibit and no mailer; actual transport stop and restoration handshake not tested. |
| A01 | Partial | Canonical cases passed in isolated harness; real stored uniqueness not fully verified. |
| A02 | Partial | Folded collision/suppression checks present; actual concurrent variant/dispatch checks absent. |
| A03 | Partial | ASCII and A-label validation tested, Unicode IDN conversion not implemented; EAI rejected. |
| A04 | Dependency | Overlapping campaign selection M03. |
| A05 | Partial | List create/archive, notice versions and management; full historic/runtime cases not certified. |
| A06 | Partial | Version/scope guards; actual consent/changed notice race not verified. |
| A07 | Partial | Explicit synthetic action; actual public consent and spam tests absent. |
| A08 | Partial | Inert scoped intent capture; no actual public enrollment or actual mailbox proof. |
| A09 | Partial | Synthetic confirmation; no actual scoped grant or public scanner-safe GET. |
| A10 | Partial | Earlier token negative checks owner-reported; runtime replay/fencing/tamper/concurrency incomplete. |
| A11 | Partial | Serialized local state changes; actual concurrent confirmation/withdrawal untested. |
| A12 | Partial | Mailbox cooldown and rolling limit, owner throttle evidence; full timing/concurrency suite absent. |
| A13 | Partial | Synthetic list withdrawal and independent scope; real subscriber protocol absent. |
| A14 | Partial | Synthetic global withdrawal and suppression; actual subscriber protocol absent. |
| A15 | Open | No public unsubscribe token or visitor alternative flow. |
| A16 | Partial | Synthetic selected-scope re-request and confirmation; no real verified resubscription. |
| A17 | Partial | Synthetic protective block reasons, retention holds, no automatic release; real provider/reconciliation tests absent. |
| A18 | Partial | Prior CSV test owner-reported; fully reconciled mixed/concurrent import not verified. |
| A19 | Partial | Synthetic reviewed evidence metadata tested; actual legacy admission absent. |
| A20 | Partial | Atomic guards and constraints; SQL concurrency and actual grant absent. |
| A21 | Partial | Scoped synthetic privacy request export; actual identity verification absent. |
| A22 | Partial | Synthetic correction with old identity blocked; actual verified correction absent. |
| A23 | Partial | Keyed suppression, verified synthetic erasure, holds, legacy tombstones; recovery/reconciliation and real rights workflow absent. |
| A24 | Partial | Manual bounded cleanup and age proxies/holds; full retention policy, automation and qualification incomplete. |
| S01 | Partial | Isolated capability mapping tests; real WordPress role and cross-plugin checks absent. |
| S02 | Partial | Distinct mapped capabilities tested with stubs; actual delegated roles/revocation untested. |
| S03 | Partial | Scope guards and revision tests; live cross-object and replay suite incomplete. |
| S04 | Partial | POST/nonce guards present; live forged nonce tests absent. |
| S05 | Partial | Validation cases and prepared/escaped patterns; actual hostile-input end-to-end suite absent. |
| S07 | Partial | Synthetic token paths; no public endpoint/GET or concurrent actual grant. |
| S08 | Partial | Local withdrawal and independent protections; public protocol/quotas untested. |
| S09 | Partial | Request budgets and bounded risk slots tested in isolation; public network/host and concurrency unverified. |
| S20 | Partial | Redacted privacy/hold journal and activity; full audit coverage and live leak checks missing. |
| S21 | Partial | Synthetic export/erasure/correction; actual identity verification and complete policy absent. |
| S22 | Partial | Hold fail-closed paths, key storage, bounded cleanup, checkpoint; actual restored custody/reconciliation unverified. |
| S24 | Partial | Prior deactivation/reactivation; guarded reset available, full purge/reinstall and restore evidence missing. |

47 partial, 1 open, 2 dependency, 0 fully certified. This is not a failure of all 50 requirements: it means complete prescribed acceptance evidence has not yet been obtained.

## Gate disposition
Hold formal M01 acceptance. M02 remains locked. Outstanding implementation gaps must be completed or explicitly dispositioned under approved change governance, not silently deferred: complete retirement purge versus guarded reset, public confirmation/unsubscribe and actual consent/identity workflows (without real sending), IDN conversion, retention and audit coverage. Dependencies and remaining live checks must be mapped to the approved plan. A diagnostics report is a simple next staging checkpoint, not a substitute for these missing tests or capabilities.

Owner next action: with alpha.33 installed, open YT News > Diagnostics, expand Copy diagnostic report, copy its text and paste in chat. No recovery reset, privacy deletion, key sharing or email. This is read-only.
