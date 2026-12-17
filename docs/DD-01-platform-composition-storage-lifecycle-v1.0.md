# YT News — DD-01 Platform, Composition, Storage and Lifecycle

**Version:** 1.0 — owner approved  
**Date:** 17 December 2026  
**Authority:** REQ-01 v1.0 (65 owner-approved requirements), HLD-01 v1.0 (H01–H12 and DD sequence approved), HLD commit `e905694552f860e76f4719cf831228282243b905`. Owner approved DD01-01–DD01-09 including platform minimums, single-site scope and verification plan; DD-02 alone is now authorized.  
**Status:** Design only. No plugin code, DDL, test implementation, runtime installation, connected WordPress tests, provider calls, actual enrollment or sending.  
**Known limitation:** O01/O08 final AR-01 provenance and scope remain open. No implementation authorization until reconciled or explicitly dispositioned.

## 1. Design boundary

Specify platform eligibility, plugin composition, persistence ownership, schema/migration framework, lifecycle and recovery gates. Define cross-component invariants for future detailed design. Do not select concrete subscriber identity/token rules (DD-02), YOOtheme authoring extension and manifest (DD-03), Forms4YT integration (DD-04), worker implementation and delivery leases/retries (DD-05), provider API/credentials contract (DD-06), full permissions/UX/localization (DD-07) or final test suite (DD-08).

### Sources consulted (17 December 2026)

- [WordPress server requirements](https://en-gb.wordpress.org/about/requirements/): recommended PHP 8.3+, MariaDB 10.11+ or MySQL 8.4+, HTTPS. These are upstream recommendations, not YT News test results.
- [WordPress release archive](https://wordpress.org/download/releases/) and [WordPress News](https://wordpress.org/news/): 7.2 released 8 December 2026; 7.0/7.1 also listed. Exact patch builds must be pinned when qualifying.
- [YOOtheme Pro WordPress introduction](https://yootheme.com/docs/wordpress/introduction): platform and GD extension requirement; no evidence here of a newsletter authoring extension.
- [Forms4YT stable README](https://github.com/hankimuye/Forms4YT/blob/main/README.md) and [plugin readme](https://github.com/hankimuye/Forms4YT/blob/main/yt-forms/readme.txt): 1.0.0, WP 6.1/PHP 7.4 minimum, theme 5.0.58; 5.0.59 also previously source-reviewed. Existing support contract is independent of YT News.
- [WordPress table creation handbook](https://developer.wordpress.org/plugins/creating-tables-with-plugins/): platform storage and versioned upgrade guidance; custom prefix and collation.
- [Activation/deactivation](https://developer.wordpress.org/plugins/plugin-basics/activation-deactivation-hooks/) and [uninstall](https://developer.wordpress.org/plugins/plugin-basics/uninstall-methods/) guidance: distinguish temporary cleanup from removal of persistent data.
- [WP-Cron handbook](https://developer.wordpress.org/plugins/cron/): request-dependent scheduling can delay due work. DD-05 must qualify worker strategy rather than promise execution at exact wall-clock time.

## 2. Approved decisions

| ID | Decision | Trace |
|---|---|---|
| DD01-01 | Adopt a modern, explicitly qualified WordPress/PHP/database floor for YT News 1.0 and single-site WordPress installation. Preserve minimum YOOtheme 5.0.58 with no upper version gate and independent Forms4YT compatibility. | REQ-01.01-01–04; H01,H11 |
| DD01-02 | Separate bootstrap/composition from domain services. Build one composition root with explicit owned interfaces, no service-locator-driven domain, no plugin-wide mutable shared business state. | 01-04, 16-01, 16-04; H01,H09 |
| DD01-03 | Use hybrid platform storage: private WordPress-owned editable draft records where qualified, small plugin settings in platform options, relational plugin-owned transactional records for consent, campaigns, queue, evidence and mappings. No public page required. | 03-01,03-03,05-01,06-03,09-03,10-01,17-01; H02,H04,H06,H07 |
| DD01-04 | Define database identity/namespace, constraints, storage encoding/version, explicit local transaction boundaries and separation from remote side effects. Keep logical immutable campaign snapshots separate from editable content. | 05-01,06-02,09-03,10-01,10-05,16-02; H04,H06,H07,H09 |
| DD01-05 | Version schema independently of plugin release; resumable, exclusive, validated migrations; block unsafe feature access while schema unavailable or incompatible; no unreviewed destructive changes or blind downgrade. | 17-01,16-04; H09,H11 |
| DD01-06 | Lifecycle gates for install, activation, ordinary boot, degraded dependency, update, deactivation, reactivation and uninstall. No sending or enrollment merely because plugin boots. Persistent data retained by default; deletion explicitly authorized separately. | 01-02,01-04,09-02,17-02,18-01; H01,H06,H11 |
| DD01-07 | Establish durable readiness, dispatch inhibit/fence and environment isolation. Define bounded background execution requirements, defer exact worker/retry mechanism and capacity thresholds to DD-05. | 09-04,10-01–05,17-03,18-01; H07,H11 |
| DD01-08 | Separate credentials and privacy-sensitive data, minimize operational retention, and require consistent backups, restore quarantine and reconciliation. | 08-05,16-01–04,17-01–02; H09,H10,H11 |
| DD01-09 | Require exact-version qualification, reproducible environment matrix and test ledger; no claim of support solely from version checks. DD-01 design acceptance cannot authorize implementation. | 01-02–04,17-03,18-01–04; H11,H12 |

Trace shorthand within rows is REQ-01.<chapter>-<requirement>; ranges are inclusive. All nine decision rows and eighteen planned check rows are preserved verbatim from v0.1 and approved by the owner. The word “proposed” in preserved design statements denotes the original decision text, now accepted; mechanisms explicitly deferred to later DD stages remain deferred.

## 3. DD01-01 — Platform and deployment contract

### Proposed YT News v1.0 minimums

| Layer | Proposed floor / boundary | Qualification |
|---|---|---|
| WordPress | 7.0, with maintained security/maintenance patch | Test latest available patches of 7.0, 7.1 and 7.2 at qualification time; record exact version. A lower floor requires an explicit design adjustment and qualification. |
| PHP | 8.3 | Qualify 8.3 and later actively supported versions in planned matrix; no upper bound promise. Confirm required extensions, notably GD for theme and OpenSSL for qualified cryptographic paths. |
| Database | MariaDB 10.11 or MySQL 8.4; transactional InnoDB tables | Both families tested independently, actual engine, privileges, charset/collation and transaction semantics checked. No unsupported storage-engine fallback. |
| HTTPS | Required on production subscription, confirmation and admin surfaces | Verify canonical site origin, migration from staging URL and secure operation before production readiness. |
| YOOtheme Pro | 5.0.58 minimum, no upper gate | 5.0.58 and 5.0.59 qualification candidates based on related plugin; current later version tested separately; missing theme or failed readiness disables authoring, not core. |
| YT Forms | Optional; 1.0.0 stable baseline remains untouched | Contract-enabled future version requires DD-04 and regression evidence. Plain 1.0.0 must not be presented as subscription-capable. |
| Deployment | One ordinary WordPress site per install; no network activation, multisite data-sharing or cross-site dispatch in 1.0 proposal | Detect unsupported network/multisite operation before creating/mutating plugin-owned state; no change to other plugins or sites. If the owner needs site-local multisite support, amend scope deliberately. |
| Hosting | Ordinary shared or managed WordPress hosting; no daemon, separate service or shell requirement for routine use | Require durable database, reachable necessary endpoints, sufficient resources, qualified background trigger; precise scheduling depends on host. |
| Browser | Admin editor supported by qualified current browsers | DD-03/DD-07 select browser/client matrix; no universal visual fidelity claim. |

These minimums are deliberately stronger than YT Forms 1.0.0. They are a new proposal for YT News and not a change to that established plugin. If an intended installation runs an older WordPress/PHP/database release, decide compatibility before freezing DD-01, not by weakening runtime checks later.

### Reference qualification matrix (planned, not executed)

- Q01: WP 7.0 latest maintained patch, PHP 8.3, MariaDB 10.11, YOOtheme 5.0.58.
- Q02: WP 7.1 latest maintained patch, PHP 8.3, MySQL 8.4, YOOtheme 5.0.59.
- Q03: WP 7.2 latest maintained patch, PHP 8.3, both database families (independent runs), reference qualified YOOtheme.
- Q04: current maintained WordPress + later supported PHP and YOOtheme versions; exact combinations pinned, not presumed.
- Q05: no theme, below-minimum theme, incompatible later theme, no YT Forms, stable YT Forms without contract, qualified future bridge.
- Q06: below-floor PHP/WP, unsupported database/engine, missing permissions/extensions, multisite/network operation, broken scheduler, incomplete migration, newer incompatible schema.
- Q07: shared/managed hosting profile and operator-configured scheduled trigger profile; prove delayed work diagnostics and bounded resource use in DD-05.
- Q08: isolated backup/restore and clone with dispatch disabled; fresh install, upgrade, downgrade attempt, deactivate/reactivate, uninstall retain and explicit purge exercise.

Not an exhaustive Cartesian product; targeted boundary and representative cross-product tests are required. No package is declared compatible on the basis of these planned rows alone.

## 4. DD01-02 — Composition and entry points

One bootstrap establishes platform readiness, versions, site identity, schema state, deployment mode and global inhibit. Build services in explicit dependency order:

1. Platform/clock/site context and read-only compatibility probing.
2. Persistence readiness, versioned settings and lifecycle coordinator.
3. Application services: audience, authoring, renderer, campaign, delivery orchestration.
4. Integration boundaries: WordPress/YOOtheme, optional YT Forms, selected provider adapter; register only qualified capabilities.
5. Admin, scoped public endpoints and scheduled trigger entry points; operations reporting.

Use ordinary WordPress interfaces and small internal dependency contracts; no external DI framework or custom event bus. Platform calls remain at integration boundaries. Application owns domain validation; no UI handler, scheduler or transport bypass to direct business-state mutation. A repository is the sole persistence write path for each record group. Multi-record invariants are coordinated by the owning use case, not by ad hoc nested independent commits. No authority is granted by merely being called from WP admin, REST, cron or a form.

Capability readiness is independent: platform/storage incompatibility blocks dependent mutations globally; missing authoring adapter blocks editor/render actions relying on it; missing Forms adapter blocks subscription integration alone; transport not ready blocks affected sending. Read-only diagnostics remain available wherever safe. Do not delete records, auto-enroll subscribers or schedule dispatch because a component becomes available.

## 5. DD01-03/04 — Persistence and invariants

### Storage ownership map

| Group | Proposed persistence | Authorized owner / special constraints |
|---|---|---|
| Editable newsletter and layout metadata | Private WordPress record (custom post type or qualified equivalent) and registered metadata, revisions where supported | Authoring; no public query/archive, no unsolicited REST exposure or editor dependence for safe data preservation. Actual YOOtheme record compatibility DD-03. |
| Approved render artifact and campaign snapshots | Plugin-owned relational records plus immutable versioned content payloads | Campaign; preserved content/subject/sender/recipient selection/renderer identity. No reference-only dependency on mutable WordPress draft. |
| Subscriber identities, memberships, consent, confirmation and suppression | Plugin-owned relational records | Audience; identity uniqueness, independent membership and consent, suppression durable. DD-02 determines actual field model and scoped uniqueness. |
| Direct jobs, provider launch work, attempt/outcome journal | Plugin-owned relational records | Delivery; unique logical identity, conditional fenced state change, work due query and append evidence. DD-05/DD-06 specify schema and indexes. |
| External identity/reconciliation mappings | Plugin-owned relational records | Provider adapter supplies evidence through audience/delivery services; scoped provider/configuration identity. |
| Settings and installed schema state | Small namespaced WordPress options or equivalent platform storage | Configuration/lifecycle; stored without credentials in public, autoloaded or exported data; distinguish installed schema/version and migration state. |
| Secret references and secret material | Dedicated restricted configuration boundary | Configuration; adapter-only access. DD-06/DD-07 select storage/encryption/key rotation and backup policy; no plaintext in generic options exports or logs. |
| Operational and migration events | Bounded redacted records | Operations/lifecycle; data minimization, retention/erasure constraints, non-secret context. |

Physical table definitions, key types, field lengths and payload format are deferred to owning DD increments. Use site-specific platform prefix and unique plugin namespace (proposal: yt_news); no fixed wp_ prefix or cross-plugin table reuse. Validate all identifiers. Use utf8mb4-capable qualified database encoding, actual collation tested for identity policy; don't infer email normalization from locale-insensitive database collation. Store timestamps as unambiguous UTC instants with explicit display-time-zone conversion. Separate stable logical identity from mutable labels. Persist payload/version metadata sufficient for future readers, migration and recovery.

### Transaction and concurrency contract

- Atomic creation or transition of related plugin-owned records where invariants require it; unique constraints enforce logical identities rather than a read-then-insert race. Service checks alone do not ensure uniqueness.
- A draft save may use platform storage semantics; campaign approval must capture and validate the specific revision and persist the approved artifact/snapshot under an atomic plugin-owned boundary or a durable staged workflow. Never claim WordPress callbacks and plugin transactions form one atomic unit without qualification.
- Large snapshot/import work may be resumable with an unpublished staging state. Only complete, validated snapshots become eligible to dispatch. No unfinished audience count can be approved silently.
- Persist durable dispatch intent/claim before irreversible side effect; never hold a DB transaction open across SMTP, WordPress mail or remote provider requests. Unknown outcomes become uncertain, not transaction rollback plus blind resend.
- No use of options, cache/transients, request globals or a scheduler event as authoritative queue state. Cache is derived, disposable and invalidated by owned state transitions.
- Prevent cross-context identity confusion and cross-site dispatch. Database privilege or integrity failure is a blocking condition, not permission to fall back to unverified storage.
- Data protection constraints apply to historical snapshots, logs and backups. Actual erasure/tombstone/suppression policy DD-02; immutable approval facts do not override approved privacy obligations.

## 6. DD01-05 — Schema and migration contract

Schema version is independent of release version. A migration record includes source/target schema, exclusive run identity, progress/checkpoint, completion criteria, sanitized error and verification state. The migration mechanism must be qualified on both database families, including partial DDL execution and interrupted requests. Use platform-assisted table creation/upgrade where suitable; do not rely on any schema diff helper alone as proof of data correctness.

States: uninitialized → preflight → migrating → verifying → ready; failure/incompatible/newer-schema → maintenance/read-only or blocked. Serialize migrations through durable ownership/lease with safe takeover or explicit recovery; no competing requests both alter schema. Do not start business writes, enrollment or dispatch while migration pending.

Rules:
1. Check runtime, exact required privileges, storage capacity, schema/readability and backup/recovery prerequisites before migration. First install has no historical data to back up.
2. Prefer additive changes, expand → migrate/verify → contract only with separately reviewed destructive migration policy. Maintain readable old records until conversion verified. Do not assume transactional DDL.
3. Each step is rerunnable or has explicit resume/reconciliation; verify schema, indexes, key invariants, record counts and representative payload equality. Do not advance version until verification succeeded.
4. Permanently suppress real dispatch during migration and re-check restored/interrupted work before resuming; activation cannot lift an operator or recovery inhibit.
5. Downgrade to incompatible older plugin version blocks mutations and sending. Rollback uses reviewed compatible code/data path or restore from known consistent backup; do not blindly reverse DDL or lose post-backup changes.
6. Retain sanitized diagnostics and manual recovery guidance. Do not silently drop unfamiliar columns/tables or remap existing identities. No automatic destructive changes.

## 7. DD01-06 — Lifecycle and state transitions

| Event | Required proposed outcome |
|---|---|
| Install/activation | Preflight platform/site mode; initialize only owned structures/defaults, verify schema; default sending disabled. No subscriber data or sample campaign automatically enrolled. |
| Ordinary boot | Check capability, schema and persistent dispatch inhibit; register qualified entry points; no migration race or business side effect solely from page views. |
| Dependency degraded | Retain data and safe unrelated administration; affected entry point returns explicit diagnostic. Theme recovery does not trigger a send. |
| Upgrade | Enter inhibited maintenance; record migration; verify and explicitly establish readiness before permitted work resumes; unknown prior attempts reconciled. |
| Deactivate | Fence new dispatch, unregister scheduled triggers, retain data and configuration; record in-flight ambiguity where necessary. A process already inside irreversible handoff may complete; no promise of recall. |
| Reactivate | Verify schema, readiness and prior fence/uncertain state; preserve explicit stop and recovery inhibit; never reinterpret an abandoned attempt as unsent. |
| Delete plugin / uninstall | Preserve plugin-owned persistent records by default; remove temporary hooks/triggers. A separately authorized explicit purge workflow is required to remove persistent data. Exact UX and privacy interactions DD-02/DD-07. |
| Purge | Require authorized explicit intent and verified backup/export disposition, no active sending, enumerated plugin-only data scope. Do not delete WordPress, YOOtheme, YT Forms or other plugin data. Avoid silent loss of suppression if restored/reinstalled. |

Lifecycle status and campaign status are distinct. A user pause/stop, staging isolation, migration inhibit and recovery quarantine must remain independent gates; clearing one cannot accidentally clear another. If plugin is inactive workers must not start new work. Deactivation is not an instantaneous distributed cancellation. Restore and new deployment operate in inhibited mode regardless of copied prior settings.

## 8. DD01-07/08 — Execution readiness, backups and recovery

### Execution

No background daemon requirement. Persistent job state is authoritative; WordPress scheduling may act as a trigger but cannot serve as sole queue or precise clock. DD-05 selects and qualifies WP-Cron/hosting scheduler/manual due-work mechanism and non-overlapping claims with time bounds. The user must see last successful worker opportunity, delayed due-work status and a safe operating recommendation if scheduling unavailable. No real send via a test or diagnostic. An operator-configured scheduler cannot bypass readiness, authorization, consent or queue fence.

Resource limits are required, not yet approved numerically. DD-05 must propose representative workload size, batch limits, retry/backoff, processing budget, due-work recovery tolerance, and concurrency/failure benchmarks on Q07 reference hosts. DD-01 mandates measurement and degraded behavior; actual numbers are unresolved O04, not a promised SLA.

### Backup / restore

- Backup inventory covers plugin tables, private draft/meta and approved artifacts, settings and required secret-key material under separate protection; preserve schema/plugin version, site context and snapshot consistency.
- Export of subscribers alone is not disaster recovery. Verify restore with matching version and integrity/uniqueness/consent/campaign/job checks in isolated environment.
- Quarantine before restore/clone: enforce independently of copied DB settings, no external traffic, no real mail, no inherited scheduler. Verify environment identity and explicit operator approval before production readiness.
- Reconcile any work whose status could have changed since backup, including provider-side events and unsubscribes; never replay blindly. A backup may be stale relative to recipient consent or remote acceptance.
- Nothing in backup/recovery policy authorizes disclosure of credentials or indefinite retention of personal data. DD-02/DD-06/DD-07 specify privacy and secret handling.
- Operational readiness report separates code/runtime support, schema integrity, authoring/integration availability, scheduler readiness, selected transport readiness, dispatch inhibit and stale recovery issues. Redact secrets and personal detail.

## 9. DD01-09 — Planned acceptance ledger

These are design acceptance targets for later implementation verification, not executed tests. IDs are permanent candidates; DD-08 will integrate the exact test plan and expand as needed.

| ID | Planned check | Pass criterion |
|---|---|---|
| P01 | Minimum and tested runtime matrix | Exact qualified combinations pass; unsupported floor/engine/site mode safely blocked without plugin data mutation. |
| P02 | Missing/incompatible YOOtheme | Authoring marked unavailable, existing private drafts preserved; unrelated permitted core screens safe. |
| P03 | Missing/stable unsupported YT Forms | No subscription integration advertised; no regression or source mutation of stable plugin. |
| P04 | Fresh activation | Own schema verified once; no real send, enrollment or duplicate scheduler trigger; readiness inhibited by default. |
| P05 | Namespacing | With non-default table prefix, non-ASCII authoring and colliding external labels, only intended site records are accessed. |
| P06 | Storage separation | Edit/delete draft after mock approval; stored campaign facts unchanged. |
| P07 | Concurrent logical creation | Parallel creation produces one intended logical identity/work item; contention safely handled. |
| P08 | Transaction failure | Inject failure during multi-record write; no partially published eligible snapshot or broken invariant. |
| P09 | Migration interruption and concurrency | Only one migration owner; recovery resumes or remains blocked; version advances only after validation. |
| P10 | Upgrade/downgrade | Supported upgrade preserves fixture records; newer schema with older code does not mutate or dispatch. |
| P11 | Failure/deactivation and reactivation | No new dispatch while inhibited; stopped/uncertain work stays unchanged; no auto resend. |
| P12 | Uninstall default | No deletion of durable data; triggers removed; other plugin/site data unaffected. |
| P13 | Explicit purge | Only authorized enumerated plugin-owned data removed; no other plugin data touched; deletion and recovery limitations disclosed. |
| P14 | Restore quarantine | Restored or cloned site emits zero external dispatch before explicit readiness; stale attempts require reconciliation. |
| P15 | Secrets and diagnostics | Seed nonproduction markers; inspect frontend, reports, render artifacts, ordinary settings export and logs; no secret leakage. |
| P16 | Scheduling readiness | Simulated late/missing trigger displays actionable status; no premature send; measured boundaries defined in DD-05. |
| P17 | Independent gates | Removing theme/migration/recovery block cannot clear campaign stop or environment isolation; direct bypass attempt rejected. |
| P18 | Reproducibility | Ledger records exact code/runtime/DB versions, fixture identity, results and deviations; no live tests without authorization. |

Primary requirement coverage: REQ-01.01-01–04; 03-01/03; 05-01; 06-02/03; 08-05; 09-02–04; 10-01–05; 16-01–04; 17-01–03; 18-01–04. DD-01 provides foundational constraints for later chapters and is not their acceptance review.

## 10. Open matters and exit gate

- O01/O08: obtain exact AR-01 N01–N18 and v1.0 scope; reconcile before implementation authorization.
- O04: platform minimums and deployment scope in DD01-01 are owner approved. Worker strategy, throughput/latency and resource budgets remain DD-05. Exact qualification executions unperformed.
- DD-02: identity, consent/suppression scope, retention, privacy/export/erasure, confirmation policy; do not design those here.
- DD-03: qualify actual YOOtheme editor extension, private record and manifest.
- DD-04: qualify additive Forms4YT subscription contract without stable-release modifications.
- DD-06/07: credentials, capability matrix, provider behavior, lifecycle admin UX.
- DD-08: full exact requirement/test traceability, development standards and implementation plan gate.

**Approval record (17 December 2026):** “I approve DD01-01 through DD01-09, including the proposed platform minimums, single-site scope and verification plan. Finalize DD-01 v1.0 and authorize DD-02 — Subscribers, Lists, Consent and Privacy only. Do not write implementation code.” Original blob `2b79211d6cb5c380eac1b5cf97dc8349ac853402`, commit `7ae42d2dfae8c304693b6145fac73c897d5bb969`. DD-02 alone authorized; DD-03 and later remain locked. O01/O08 remain explicit pre-implementation blockers. No qualification checks have been executed.

No code, DDL, connected tests, external provider calls or email dispatch performed.
