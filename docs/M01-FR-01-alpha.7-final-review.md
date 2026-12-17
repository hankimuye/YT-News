# M01-FR-01 — Final review of alpha.7 (reviewed, NOT accepted)

17 December 2026. Owner expressly reported all three practical checks passed (invalid/reused tokens, expired tokens, deactivation/reactivation), and requested final M01 review. Record as owner-reported on staging; not an independent DB/log verification. Earlier positive screenshot/JSON evidence is retained in M01a–f records. In the exact three-test instructions replacement-token, changed-purpose, archive/removal scope, integrated privacy test-history cleanup and ordinary-role rejection were not separately requested; do not infer those passed. No implementation change authorized by this review.

## Authority and identity
IP-01 v1.0 §4 M01 and §5 50 primary IDs; DD-01 v1.0, DD-02 v1.0, DD-07 v1.0; prospective adopted DD-08 v1.0, CR-01 direct-only, CR-02 candidate MySQL adjustment. Historical AR-01 exception preserved. Repository hankimuye/YT-News, branch m01-foundation-audience, reviewed tip 445176db2d1290237f23401df43b1c23a0314f92, draft PR #14 stacked on Q0; main remains 473dad14114d13854f14eb3c82188ca8d70b23f8 before this documentation commit. Candidate alpha.7 SHA256 2c2b0dea93997b3a927323a6d371d5833dc091b74ce79f30c04f33072294c48c. All 11 ZIP member CRCs and exact local bytes verified and all 11 Git blob SHAs match remote candidate. No PHP CLI/WordPress/DB runtime in build workspace, no automated dynamic suite. Owner WP 7.2/PHP 8.5/Apache/YOOtheme 5.0.59/MySQL 8.0.46-37, candidate only, not blanket compatibility certification. Q0 owner-directed entry record is not a full runtime/recovery certificate; backup/reset proof still not supplied. Earlier screenshots showed a non-synthetic-looking mailbox; cannot certify synthetic-only staging inventory. Stop adding real addresses; arrange controlled cleanup or clean isolated fixture and verify recovery snapshot before further testing. No actual user address copied or modified here.

## Check ledger (50/50 reviewed; NOT 50 passes)
Partial = at least limited staging, static or implementation evidence but full prescribed criterion unfinished/unverified; open = missing capability or material evidence; dependency = later integration required. No full check marked passed on incomplete evidence. Practical walkthrough results stand independently.

| ID | Disposition | Evidence / gap |
|---|---|---|
| P02 | Partial | No builder exists; absence/incompatible theme runtime scenario not executed. |
| P03 | Partial | No Forms integration or source change; absent/unsupported Forms runtime case not executed. |
| P04 | Partial | Owner first-run list readiness and later test flows work; no scheduler/mailer in source. Full clean activation assertions not captured. |
| P05 | Partial | Namespaced prefixes and tables checked statically; nondefault prefix and collision fixture untested. |
| P06 | Dependency | Campaign storage/artifact approval does not yet exist; M02/M03 integration. |
| P07 | Partial | Unique list request and audience keys; no concurrent runtime fixture. |
| P08 | Partial | Initialization rollback checks and transaction paths exercised indirectly; injected multi-record failure not tested. |
| P09 | Partial | Named locks and blocked state; interruption/concurrent migration recovery not run. |
| P10 | Partial | Repeated ZIP upgrades preserve observed data; newer-schema downgrade and future migrations untested. |
| P11 | Partial | Owner reports deactivate/reactivate preservation; dispatch absent; queue/uncertainty check later. |
| P12 | Partial | No uninstall purge in package; uninstall/reinstall with other data not tested. |
| P13 | Open | Explicit owner-scoped purge not implemented. |
| P15 | Open | No mail secrets in this build; no seeded diagnostic leak suite or protected audit path. |
| P17 | Partial | Inhibit required for readiness and no transport path; independent future campaign stop and recovery gate not testable. |
| A01 | Partial | Canonical normalization and unique keys present; separate equivalent-input/selection fixture unreported. |
| A02 | Partial | Case-folded collisions blocked by source; re-add blocked reported, specific case-variant and dispatch dedup tests unreported. |
| A03 | Partial | Invalid CSV address reported generally; complete malformed/IDN/EAI verification and approved IDN conversion not complete. |
| A04 | Dependency | Overlapping campaign selection not implemented; M03 dependency. |
| A05 | Partial | List create/archive works; notice history works, rename and full historic consent/suppression cases absent. |
| A06 | Partial | Versioned notices and scope check exist; material change/stale-token rejection not separately reported; no actual grant. |
| A07 | Partial | Explicit simulated checkbox/nonce present; real consent and Forms/spam scenarios not implemented. |
| A08 | Partial | Synthetic pending record and local test token; no actual captured confirmation intent lifecycle. |
| A09 | Partial | Scope-bound test POST worked, remains ineligible; actual scoped grant and public scanner GET not implemented. |
| A10 | Partial | Owner reports wrong/used/expired tests passed; token replacement/wrong-purpose/tamper/concurrency not independently covered; simulator only. |
| A11 | Partial | Transaction lock and scope guards present; no concurrent confirmation/withdrawal test or actual grant. |
| A12 | Open | No approved mailbox cooldown or rolling limit. |
| A13 | Partial | Admin pending membership removal exists; actual scoped withdrawal and multi-list grant independence absent. |
| A14 | Partial | Global administrative suppression plus re-add block shown; no actual subscriber global withdrawal protocol. |
| A15 | Open | No unsubscribe token or visitor alternative flow. |
| A16 | Open | Verified resubscription not implemented; irreversible local test suppression only. |
| A17 | Partial | Local suppression check works; reason/provenance and differentiated complaint/objection/hold not implemented. |
| A18 | Partial | Owner reported CSV worked; no fully evidenced mixed count/reconciliation with case/suppressed variants. |
| A19 | Open | No reviewed legacy admission/evidence workflow. |
| A20 | Partial | Unique constraints, atomic writes and repeat guards present; concurrent execution and actual grant absent. |
| A21 | Partial | Owner JSON validates synthetic local scope; verified request identity and secure expiring retrieval missing. |
| A22 | Open | Address rectification/new verification absent. |
| A23 | Partial | Synthetic removal and re-add blocking observed; unkeyed folded digest, no production erasure/hold/backup reconciliation; test-history removal not separately evidenced. |
| A24 | Open | No retention jobs, key-risk/hold, annual review or cleanup verification. |
| S01 | Partial | Administrator capability granted in source; normal-role and cross-plugin checks not reported. |
| S02 | Open | Single audience capability plus admin checks; approved distinct delegated groups and tests absent. |
| S03 | Partial | Scoped nonces/keys/guards; revoked role, cross-object, stale revision, replay suite incomplete. |
| S04 | Partial | Server POST/nonce checks in source; missing/forged nonce tests not reported. |
| S05 | Partial | Prepared queries, escaping, bounded CSV, field validation; comprehensive hostile payload suite unexecuted. |
| S07 | Partial | Synthetic invalid/reused/expired token checks passed by owner; actual public confirmation/GET/concurrency absent. |
| S08 | Partial | Admin suppression/membership removal present; real list/global withdrawal protocol and quota behavior absent. |
| S09 | Open | Cooldown, risk rate limits and bounded request retention absent. |
| S20 | Open | No formal redacted audit ledger or log/access suite. |
| S21 | Partial | Local export and removal observed; identity verification, expiring delivery, rectification and full privacy policy absent. |
| S22 | Open | No approved retention, keyed suppression, holds, restore/reconciliation implementation. |
| S24 | Partial | Owner reports deactivation/reactivation preservation; explicit purge and full reinstall/reset fixture missing. |

Totals: 36 partial, 12 open, 2 dependency, 0 fully certified. Earlier screenshots and owner statements demonstrate useful alpha functionality; they do not prove concurrency, permission boundaries or release compatibility. Actual consent grants cannot be inferred from simulated consent history.

## Review decision
**HOLD M01 full acceptance.** IP-01 includes scoped intent/confirmation/withdrawal, verified resubscription, durable suppression, privacy/retention and abuse protections in M01; prior increments only built limited local simulation and synthetic removal. No transport may be connected. No implicit deferral or reduction of approved requirements. The owner may accept alpha.7 as an interim staging checkpoint only, not M01 completion, or authorize remaining M01 work. Recommended: finish M01, avoiding public production exposure and real mail.

## Proposed corrective sequence (not yet implemented)
M01g — Local audience domain: proper scoped pending intent and grant/revocation transitions with inert confirmation capture; approved validity/cooldown and rolling limits, scope-specific unsubscribe, global withdrawal, consent generations, differentiated protective holds and verified subscriber-initiated resubscription; verified legacy import provenance; distinct synthetic fixture vs actual local evidence. No external enrollment or dispatch. Test approved token/security rules and scope/concurrency.

M01h — Privacy/lifecycle: keyed scoped suppression marker with version/custody and safe migration of existing synthetic tombstones, verified privacy request and identity/rectification/erasure/expiring export, bounded retention and holds, cleanup failure/recovery reporting, protected audit, explicit enumerated purge, local restore safeguards. Preserve existing records; no destructive migration or production data qualification without separate controlled review. A SHA-256-only legacy marker is sensitive and not equivalent to approved keyed HMAC; no silent reactivation/drop.

M01i — Qualification: capability groups and normal-role negatives, nonce/forged request/oversized input, transactional/concurrent/migration failure tests, nondefault prefix, dependency absence, lifecycle/uninstall/restore evidence and localized English/Dutch source strings. Close all M01-local criteria; explicitly carry later integration evidence without mislabeling as passed. User-operated isolated staging with synthetic data; package-to-source exact identity. Q0 recovery evidence and final acceptance separate. No main merge, Forms4YT modification, mail, M02 code or subsequent milestone until explicit authorization.
