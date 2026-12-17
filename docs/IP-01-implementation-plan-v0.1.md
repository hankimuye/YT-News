# YT News — IP-01 Implementation Plan

**Version:** 0.1 — proposed for owner approval  
**Date:** 17 December 2026  
**Authority:** Owner-approved DD-08 v1.0 controlling prospective architecture, REQ-01 v1.1, CR-01 direct-only scope, HLD-01 v1.0, DD-01–07 v1.0. Owner expressly authorized IP-01 planning only.  
**Status:** No plugin code, test code, dependencies, installation, runtime execution, connected tests, credentials, actual enrollment/sending, delegation to Forms4YT modification or merge. This is a plan, not an implementation authorization.

## 1. Objective and decisions for approval

Build one useful, stable, standalone YT News WordPress plugin, free GPLv3 and distributed via GitHub. Start with one local site and the smallest working end-to-end feature. Preserve original editable YOOtheme layouts; render exactly the approved email-safe subset; deliver local, consented newsletters via individually addressed WordPress mail or dedicated SMTP. No Mailchimp or other managed service. Use native WordPress administration and actual qualified YOOtheme extension; do not copy proprietary code/UI, modify theme core or change Forms4YT without independent owner authorization. No speculative framework or service abstraction beyond approved boundaries.

| ID | Proposed plan decision |
|---|---|
| IP01-01 | Freeze approved direct-only requirements and design baseline; retain historic AR-01 provenance exception, no renewed historical reconciliation required without newly discovered conflict. |
| IP01-02 | Establish entry qualification Q0 separately from coding: exact repository, environment, licensing, isolation and recovery evidence. Inspect native editor feasibility early, before expensive authoring work. |
| IP01-03 | Build milestones M01–M07 in the dependency order below; M01 has a small installable foundation and audience demonstration. Keep every milestone subject to explicit approval, no blanket authorization. |
| IP01-04 | Use practical traceable verification: 166 existing active check IDs, 17 deferred, targeted inherited regressions and user-facing demos; no new parallel testing framework or certification claim based on unexecuted tests. |
| IP01-05 | Preserve local consent and suppression precedence, immutable campaign, direct-only bounded queue, conservative uncertainty, independent credential and transport policy; no shortcuts or live mail during ordinary development. |
| IP01-06 | Preserve Forms4YT stable 1.0.0, develop and release any additive integration independently only after owner authorizes that exact repository change. |
| IP01-07 | Gate connected staging and release separately; exact verified revisions, license notices, supported matrix, rollback/recovery and practical acceptance before distribution as 1.0. |
| IP01-08 | On plan approval, separately authorize Q0 only unless user expressly authorizes a bounded implementation milestone contingent on Q0 success. Do not start implementation on plan approval alone. |

## 2. Scope control and acceptance baseline

DD-08 v1.0 owner explicitly adopted as controlling architecture, replacing unavailable historical AR-01 text for prospective work. Historical exception remains recorded; no claim exact text was recovered. O01/O08 prospective gate is satisfied. If original text is later found and conflicts, record a change request before modifying approved work.

61 active requirements; four REQ-01.13-01–04 deferred. 166 active planned checks across seven ledgers, 17 deferred (A25, Q22, T15–29), no check executed. CR-01 supersedes historic managed-specific references. WordPress mail and dedicated SMTP direct routes only; no managed campaign work type, account/audience/segment sync, remote reconciliation, webhook, API, credentials, provider stubs or tracking. A17, Q13 and Q21 are local/direct only; preserve local complaint/suppression, transport identity and ambiguous outcome handling.

DD-01–07 remain normative for fields, policies, limits, lifecycle, errors, security and acceptance. This plan specifies order, not changes to those decisions. Core boundaries: platform and composition; authoring; pure renderer; audience; narrow optional integration; campaigns; queue; transports; administration/configuration; read-only status/recovery commands. Do not create a second audience authority, public newsletter page or renderer path. Forms4YT is optional at runtime, but if the specified subscription integration has not been built and verified, stable 1.0 scope is incomplete unless owner explicitly approves its deferral.

## 3. Q0 — Entry qualification (non-product-code, proposed)

Only after explicit approval of Q0. Read-only inventory and preparation of isolated qualification environment, not a connected production WordPress check. No real subscriber data, secrets, actual email, Forms change, network/provider calls, or product/test code. No installation or archive extraction until owner confirms licensed inputs and destination; if an isolated environment is not accessible here, present one compact request for the missing material, never fabricate a working runtime.

| Gate | Required result |
|---|---|
| E01 | Record exact owner-authorized repository/source and design tip; compare main/stacked branches, confirm only docs so far. Freeze approved docs on candidate branch; optional documentation-only merge to main only when separately approved. Track source SHA, baseline, clean status/recoverable snapshot. |
| E02 | Select available isolated WordPress environment, no live site. Inventory actual PHP, WP, database family/version, InnoDB/transaction support, extension and permissions, YOOtheme version/license; no secret values. Compare approved minimums and stop for explicit change if incompatible. |
| E03 | Verify access to licensed YOOtheme theme and the stable Forms4YT 1.0.0 source/tag/ZIP (read-only identification/hash). Do not redistribute proprietary source or change Forms files. Identify candidate documented/supported editor integration approach and existing compatibility assumptions. Actual private builder proof M02, not presumed at Q0. |
| E04 | Record dependency and distribution license constraints (GPLv3 News, WP-bundled/qualified mailer, YOOtheme user-supplied); no unnecessary third-party packages, prohibited copy, or credentials in Git. |
| E05 | Isolated DB/site fixture and local capture strategy selected with outbound sends blocked by default, synthetic recipient addresses only; verified no production connectivity or shared DB; isolated backup/snapshot and reset instructions. If setup needed, use separately approved local/sandbox operation; connected site remains locked. |
| E06 | Record feasible test and qualification tooling, available reference host/client versions, missing environments and exact limitations. Choose standard tools already available; no custom orchestration unless real need. Produce concise entry record, recommend go/no-go for M01. |

Reference design floors: WP 7.0 (maintained patch); PHP 8.3; MariaDB 10.11 or MySQL 8.4 with transactional InnoDB; YOOtheme Pro 5.0.58 minimum, no artificial upper gate; HTTPS for production. Candidate matrix includes WP 7.0/7.1/7.2 when available, both DB families independently, continued maintained PHP versions and YOOtheme 5.0.58/5.0.59/current selected later version. These are approved design targets, not claims about installed or available versions. Verify exact version availability during Q0 and runtime qualification later; if owner intended older hosting, surface the actual discrepancy first and seek controlled adjustment. Do not install or activate an inaccessible/unlicensed theme or ask for actual SMTP credentials at Q0.

A Q0 report is a prerequisite record, not proof product works. P01/P18 remain implementation/integration checks. Owner may separately approve a bounded M01 contingent on all E01–E06 being satisfied; any unresolved essential entry gate stops coding and returns to owner with minimal remedy. No automatic authorization after Q0 unless expressly stated.

## 4. Implementation milestones and tangible deliverables

All milestones are future work. For each, owner approval before coding; one candidate branch from exact accepted predecessor, a stable rollback point, changes only for the authorized increment; practical demonstration and exact evidence before asking for acceptance/merge. Within a milestone, small commits and runnable steps, not repetitive approval for trivial edits. Later milestones locked by default. Milestone numbers preserve prior DD-08 sequence. Early read-only editor feasibility review may happen in Q0; M02 may begin only with separate authorization after foundation or specific approved reordering.

### M01 — Plugin foundation and local audience

**Entry:** accepted Q0; explicit M01 authorization, isolated site/capture environment, no external traffic or actual recipients.  
**Work:** 
- M01a minimal plugin package, activation/deactivation, namespaced bootstrap/composition, one private admin menu, capability and readiness gates, persistent dispatch inhibit, schema lifecycle/migrations and transactional storage. Dependency absence degraded safely. No mailer, worker, theme editor or public marketing endpoint yet.
- M01b local subscriber/list and consent domain: normalized identity, unique memberships, explicit list/notice, pending intent and confirmation/withdrawal transitions, durable suppression, verified resubscription, staged CSV import. Local capture or synthetic confirmation intent only; no transport. Admin list/search/import/consent/suppression views with server capability checks, secure input/intent, audit redaction; English/Dutch source strings/translation progression.
- M01c implement local privacy and retention policy (verified requests, scoped export, rectification/erasure, cleanup, protected evidence, backup/purge safeguards), token/request abuse protections. Exercise private synthetic confirmation/withdrawal endpoint in isolated fixture if authorized within local environment, no real marketing enrollment and no connection to Forms4YT. Confirmation jobs produced as inert/local server intent; actual queue/delivery hooks later.
**Deliverable:** installable development ZIP for isolated site; open YT News, create list, stage sample CSV, inspect counts and pending/suppressed records, synthetic confirm and suppress, deactivate/reactivate proving persistence and no dispatch. Demonstrate ordinary WP roles blocked and no plugin side effects. DD01/DD02/DD07 primary; later cross-component checks rerun with actual queue/provider/Forms where needed. No new public integration or test send.
**Primary ledgers:** 50 assigned IDs (section 5), plus exact Q0 entry. Mark checks needing later integration partially evidenced/blocked until demonstrated; no false pass.

### M02 — Native authoring and rendering

**Entry:** accepted M01; licensed isolated actual YOOtheme version and verified private editor entry.  
**First increment:** prove actual native editor opens/saves/reopens an isolated private newsletter draft with a Headline and Text and leaves normal YOOtheme editing unaffected. If neither approved authoring route qualifies, stop immediately; no mock builder, live-page workaround or core edit. 
**Then:** extend only approved Section/Row/Column (one/two-column) and Headline, Text, Image, Button, Divider; safe explicit manifest and separate style profile; canonical HTML/plain-text, immutable artifact digest and render diagnostics, required localized footer, inert preview/export and public image/link policy. Renderer no execution, fetch, send or consent change. 
**Deliverable:** visually build newsletter in YOOtheme, preview canonical result, export inert HTML and text-equivalent artifact, show unsupported element/hostile content blocked and edits produce new immutable versions. Verify actual installed builder private behavior; later mail-client display assessed M04/M06 under separate connected authorization. 22 primary IDs.

### M03 — Campaign and delivery queue

**Entry:** accepted M02; local audience and immutable artifact interfaces verified.  
**Work:** campaign review, deduped staged selection and frozen count/artifact/route/time; suppressed/blocking eligibility checks; explicit schedule, pause/stop, separate test and confirmation intents; durable direct work, atomic fenced claims, finite persistent rate reservation, classified results, fairness, retry/recovery and evidence-based status. Use deterministic clock and transport stubs/capture only; no real handoff and no production schedule. Numeric DD05 limits unchanged: 60s nominal, one worker, batch 20 (1–50), worker 20s (max 30), permit 120s, direct 20/min and 1000/h default, initial + safe retries 5/30min, >24h stale hold; lower qualified limits win. DD05 synthetic 10k staged selection and 1k zero-network workload (65-min target) retained; one representative run when implementation ready, not repeated unnecessarily.
**Deliverable:** prepare/approve sample campaign, simulate queue without sending, show suppressed recipient removed, due-time behavior, pause, failure classifications/uncertain hold, and no duplicates after retry/reload/competing claim. No automatic route enable. 33 primary IDs.

### M04 — Direct transports and test send

**Entry:** accepted M03, capture interfaces verified.  
**Work:** implement WordPress mail adapter isolated to News messages with configured path respected only when qualified. Dedicated SMTP independent mailer/configuration, verified TLS, endpoint allowlist, encrypted credential write-only storage and key rotation under DD06/DD07. No global WordPress mail mutation, SMTP fallback or provider switch. Confirm exact one-recipient HTML/plain-text MIME, handoff not delivery, finite call deadline and phase-specific safe outcomes, timeout/lost acceptance held. First use local transport stubs/capture and isolated local SMTP service if authorized; no real network/provider/recipient calls until separate explicit connected qualification authorization. Never obtain a real password in this chat; owner supplies credentials through approved target-site secret setup only under that later authorization. 
**Deliverable:** admin settings/readiness and nominated synthetic test, both route behaviors observed in capture; ordinary WP mail unchanged. A route unable to preserve canonical payload, security or bounded call is unavailable. Actual WP mail path, external dedicated SMTP identity, TLS, sender authentication/recipient/mail-client display require separately approved qualification. 21 primary IDs.

### M05 — Optional YT Forms subscription integration

**Entry:** accepted core milestones, and separate explicit authorization for exact Forms4YT repository/branch (new additive candidate, proposed 1.1.0). Preserve stable 1.0.0 tag, archive and existing tests. No changes whatsoever to Forms4YT before this distinct authorization, even while developing News. 
**Work:** implement versioned narrow capability negotiation and form binding; stable form identity/config revision and consent notice, existing field mapping/validation/spam safeguards; subscription-only and optional mixed mode, independent outcomes and explicit checked consent, never infer from contact submission. Only pending News intent with minimal fields; News owns confirmation, lists and suppression. Separate Forms regression and release candidate; test cross-plugin pair in isolated site, never on live site without owner approval. 
**Deliverable:** actual YOOtheme Forms editor config for subscription, synthetic submission becomes pending, test confirmation/withdrawal flow, ordinary contact form still works and no implicit enrollment, absent/older Forms degrades safely; independent Forms release only if owner accepts. 27 primary IDs. If owner defers M05, News core remains usable but release scope amendment required before claiming full planned v1.0.

### M06 — Integrated release candidate and qualification

**Entry:** M01–05 accepted or controlled scope amendment; explicit candidate authorization. 
**Work:** trace all 61 active requirements and 166 check IDs, close cross-component evidence rather than re-running each test mechanically. Confirm privacy/permissions/locale/security/recovery, supported host/client/theme matrix, queue resource limits, immutable artifacts and direct transport behavior. Run isolated backup/restore after suppression and accepted/uncertain work, preserve inhibit and no replay. Review GPLv3 distribution and dependency notices; package reproducible ZIP, installation/upgrade notes, permission guide, sender/transport and limitations, privacy/retention, troubleshooting and recovery. No credentials in package. Actual connected qualification needs separate approval listing site or isolated host, selected accounts/route, nominated test mailboxes, time window and allowed operations. No actual subscriber lists or real campaigns. Controller/site production policy and sender/domain authorization reviewed before enabling production; no claim of legal compliance or inbox placement. 
**Deliverable:** versioned candidate ZIP, practical walkthrough, evidence ledger and limitations; 13 primary IDs plus all partial/blocked checks and relevant regression. A missing mandatory advertised capability blocks full scope release; do not count unsupported/untested as passed. Disclose actual supported versions and limitations. Conditional features (e.g. RFC 8058 one-click) enabled only if qualified and otherwise documented unavailable, with ordinary unsubscribe mandatory.

### M07 — Version 1.0 release

**Entry:** accepted M06 at exact candidate revision and explicit release authorization. No implementation features added. Any change to candidate requires impact review, targeted re-verification and new acceptance as appropriate. Verify source-to-ZIP identity, install/upgrade/uninstall preserve records unless separately purged, package metadata/locales/notices, GitHub release/tag and checksum, restore point. Explicit merge acceptance and exact approved GitHub revision before tagging/release. Free GPLv3 release on GitHub only. Forms4YT published separately only by its own approved release process. Actual production enable, real subscription/campaign activation and external send remain separate owner operations, outside development/release approval. No Mailchimp.
**Deliverable:** accepted YT News 1.0 release ZIP/checksum, docs, verified revision and release notes; no marketing claims beyond evidence.

## 5. Verification ownership and efficiency policy

Existing DD ledgers and DD-08 full matrix remain controlling; below assigns exactly one primary milestone to each active check, not exclusive execution. Start earlier where useful, complete later when dependency is real; never report completed if only stub evidence exists for actual host/editor/mail behavior. Every check may cover multiple natural cases. 166 unique assigned, 17 deferred. No new assertion count targets.

| Primary milestone | Count | Assigned IDs |
|---|---:|---|
| M01 | 50 | P02 P03 P04 P05 P06 P07 P08 P09 P10 P11 P12 P13 P15 P17 A01 A02 A03 A04 A05 A06 A07 A08 A09 A10 A11 A12 A13 A14 A15 A16 A17 A18 A19 A20 A21 A22 A23 A24 S01 S02 S03 S04 S05 S07 S08 S09 S20 S21 S22 S24 |
| M02 | 22 | R01 R02 R03 R04 R05 R06 R07 R08 R09 R10 R11 R12 R13 R14 R15 R16 R17 R18 R19 R20 R24 S06 |
| M03 | 33 | P16 A26 Q01 Q02 Q03 Q04 Q05 Q06 Q07 Q08 Q09 Q10 Q11 Q12 Q13 Q14 Q15 Q16 Q17 Q18 Q19 Q20 Q21 Q23 Q24 Q25 Q26 Q28 Q29 S16 S17 S18 S19 |
| M04 | 21 | T01 T02 T03 T04 T05 T06 T07 T08 T09 T10 T11 T12 T13 T14 T30 T31 S11 S12 S13 S14 S15 |
| M05 | 27 | F01 F02 F03 F04 F05 F06 F07 F08 F09 F10 F11 F12 F13 F14 F15 F16 F17 F18 F19 F20 F21 F22 F23 F24 F25 F26 S10 |
| M06 | 13 | P01 P14 P18 A27 R21 R22 R23 Q27 Q30 S23 S25 S26 S27 |
| **Total** | **166** | **All active planned IDs** |

Deferred A25, Q22, T15–29: no code, tests or pass status. Preserve A17/Q13/Q21 direct-only interpretation. M07 release acceptance is a governance gate, not a newly invented numerical verification target.

Use one concise evidence ledger with existing IDs grouped by scenario; record exact revision, environment, setup/fixture, expected vs actual, result and evidence pointer. Distinguish planned, blocked, failed, passed, and deferred/conditional. No broad suite rerun after unrelated documentation edit; run targeted affected checks and inherited regression relevant to risk, followed by full relevant release candidate verification. Reuse existing platform/tooling, avoid duplicate scripts, complex orchestration, screenshots for every minor assertion, and long redundant log output. Test automation only where it reduces effort or proves critical invariant; prefer local reproducible small fixtures and actual UI/behavior. Do not waive mandatory security/privacy, adverse consent, race/uncertainty, restore or release tests. Preserve failed evidence and correction; if critical failure, hold relevant mechanism and report a focused fix/change review.

Each milestone acceptance report: (1) exact source/branch and package identity, (2) what user can now do, (3) verification passed/failed/blocked with relevant IDs and minimal evidence, (4) known limitations/deferred items, (5) backup/restore/rollback status, (6) exact next authorization requested. No fabricated results; actual testing only when authorized. Keep practical owner test short, describe expected observation and one concise setup path, avoid repeatedly requesting the same terminal commands.

## 6. Risk and hold policy

| Risk | Earliest check / required decision |
|---|---|
| Unsupported environment floor or unavailable licensed YOOtheme | Q0 inventory; no compatibility downgrade without owner approval. |
| Native builder cannot open a qualified private context | M02 first increment; stop before renderer expansion, no public hidden-page or imitation workaround. |
| Consent/duplicate defect or unsafe replay | M01/M03; hold campaign execution until corrected, protect local suppression. |
| Host schedule/transport cannot satisfy time/security/privacy limits | M03/M04; route unavailable, no fallback, review controlled adjustment only if needed. |
| Credentials/PII leak, missing key or unsafe outbound path | M01/M04/M06; fail closed, redact, no live access until qualification. |
| New Forms release regressions/incompatible theme | M05 independent gate; preserve old stable release and no forced update. |
| Stale backup, missing post-backup outcomes or suppression evidence | M06; hold/abandon unresolved work, no replay. |
| Missing client/environment evidence or licensing | Q0/M06; incomplete compatibility claim explicitly disclosed; mandatory scope gate not silently waived. |

O02 actual editor, O04 runtime/transport, O05 controller review, O06 security/locale/client, O07 separate Forms remain open as DD-08. O03 remains deferred; O01/O08 prospective baseline satisfied by owner, historical text exception retained. No closed runtime qualification claimed in IP-01.

## 7. Repository and release coordination

Existing GitHub main baseline observed in DD-08: 473dad14114d13854f14eb3c82188ca8d70b23f8; stacked design draft PRs preserve historical proposals and approvals. No merges or source changes to main during planning. After owner approvals, identify exact current main and design branch, verify documentation-only diff and approved docs, then obtain explicit authorization for baseline merge/freeze (or work on approved candidate branch if merge deferred). Work in isolated branches named by milestone; no concurrent edits to YOOtheme or Forms4YT. Create rollback tag/snapshot only with authorized operation and preserve exact accepted predecessor. On each milestone owner decides acceptance/merge; avoid duplicate PRs when one bounded candidate is sufficient. Code license GPLv3, no secretly bundled YOOtheme/proprietary files or passwords, no marketing automation or remote integrations. Never alter stable Forms4YT release, tag, repository or install as an incidental effect of News work.

## 8. Exit and next approval

IP-01 awaits approval. Plan acceptance alone grants no implementation or connected tests. Q0 entry qualification is the next proposed limited authorization; to save an extra turn, the owner may additionally authorize M01 **contingent on** success of all Q0 entries and explicit local environment preparation approval. If any gate is not satisfied, stop and request specific missing material or amendment. All M02–M07, connected staging, Forms4YT modification and main merge remain locked. 

**Suggested approval (bounded first work):** “I approve IP01-01 through IP01-08 and the milestone plan. Finalize IP-01 v1.0 and authorize Q0 — Entry Qualification only, including read-only repository/environment/licence inventory and isolated environment preparation where explicitly approved. Do not write implementation code or modify Forms4YT.” 

**Optional additional explicit authorization, if owner wishes to avoid another turn:** “After Q0 is verified and all entry gates are satisfied, I also authorize M01 — Plugin Foundation and Local Audience only, in the isolated environment. No live sending, connected production testing, Forms4YT modification, main merge or later milestones.” This optional instruction is not implied by plan approval or Q0 authorization.

## 9. Controlling documentation

DD-08 v1.0 finalized at commit 3b433bc8bfdfa71c84a687303dd007ec25a2bfeb; current architecture is its section 3 and matrix in section 5. REQ-01 v1.1, HLD-01 v1.0, DD-01–07 v1.0 and CR-01 referenced there. IP-01 affects implementation sequencing only. Exact repository/environment evidence will be recorded at Q0, not guessed here.
