# YT News — HLD-01 High-Level Design

**Version:** 1.0 — owner approved  
**Date:** 17 December 2026  
**Entry:** REQ-01 v1.0, owner-approved 65 requirements; documentation commit `f241d729b4478200032127051f7a6d5a84e60850`.  
**Authorization:** Owner approved H01–H12 and DD-01–DD-08 sequence, and authorized DD-01 only. No implementation code, deployment, actual enrollment, external provider calls or email sending authorized.  
**Limitation:** Exact approved AR-01 N01–N18 text remains unavailable. Preserve REQ-01 O01/O08 as architecture traceability debt; substantive conflict or missing scope requires owner-approved amendment. No assertion of full AR-01 coverage.

## 1. Design objectives

Use one standalone WordPress plugin with distinct internal components. Treat WordPress and the qualified YOOtheme editor as platform integration surfaces, not as the owners of campaign, consent, job or delivery state. Prefer ordinary platform APIs and narrowly scoped boundaries; no separate service, custom framework, public frontend requirement or dependency on YT Forms for core operation is proposed.

The high-level design fixes responsibility and failure boundaries without selecting database DDL, class names, event/hook names, scheduler technology, external API calls, concrete UI layouts or implementation details. Those belong to separately reviewed detailed design. Qualification against actual versions and supported extension surfaces is mandatory.

## 2. Component and dependency structure

| Component | Owns | Depends on / calls | Must not do |
|---|---|---|---|
| Platform/bootstrap | Dependency readiness, lifecycle, migration coordination, capability availability | WordPress platform interfaces | Send, enroll, silently migrate destructive data |
| Administration | Authorized commands, screens, presentation of validated results | Application services for authoring, audience, campaign, operations, configuration | Direct database mutation, raw transport invocation |
| Authoring | Private editable draft, YOOtheme layout revision, supported-element manifest | YOOtheme adapter, platform draft storage contract | Approve or dispatch, modify YOOtheme core |
| Renderer | Validation, deterministic projection from supported layout to email HTML and text, diagnostics | Read-only layout, email-style settings, permitted render context | Database identity/membership mutation, networking, dispatch |
| Audience | Local subscriber identity, lists, memberships, consent, suppression, authorized imports and privacy workflows | Persistence, optional confirmation notification request | Launch campaigns, delegate consent authority to a form or transport |
| Integration | Forms4YT action adapter and readiness/version negotiation; explicit public confirmation/unsubscribe entry | Audience service only for subscription transitions | Trust visitor list/consent authority; mutate tables directly; modify existing release |
| Campaign | Approval, immutable content/selection/transport snapshot, schedule, pause intent | Audience eligibility, validated renderer output, delivery orchestration | Re-read editable draft to send; render arbitrary frontend HTML |
| Delivery orchestration | Durable dispatch work, claims, rate/batch bounds, retry classification, reconciliation, outcome journal | Campaign control, audience suppression/eligibility, selected adapter | Recreate work on reload, auto-retry ambiguous acceptance |
| Provider adapters | Capability declaration, selected transport mapping, provider-specific configuration and normalized outcomes | Approved transport boundary, credential service | Alter consent/campaign ownership, switch providers, invent delivery evidence |
| Configuration/secrets | Authorized settings, redacted access and provider readiness | Platform storage and approved secret policy | Return credentials to browser/editor, logs or newsletter contents |
| Operations/reporting | Read-only projections, diagnostics, recovery requests through owning services | Campaign/delivery/audience read views, redaction | Mutate jobs through reports, infer inbox delivery |
| Persistence | Durable records, constraints, atomic transition and migration facilities | Qualified WordPress database/storage | Decide business eligibility or automatically resubmit work |

Dependency direction: Administration and public/integration entry points → owning application service → persistence and approved platform/adapter boundaries. Campaign reads audience and renderer; queue reads campaign and audience and calls one provider. Providers return normalized outcomes, never mutate audience directly. A verified provider suppression notification/reconciliation request flows via the audience service. No circular ownership or duplicate source of truth.

### Operational flow (logical)

1. Authoring → validated renderer → identical preview/export artifact.
2. Audience → eligible count and selected recipient proposal.
3. Explicit authorized approval → immutable campaign snapshot and selected adapter contract.
4. Schedule/due trigger → durable direct work or provider-managed launch work.
5. Worker validates current campaign fence, dependency/provider readiness and suppression; passes only the intended data to the chosen adapter.
6. Adapter returns classified result → durable outcome, retry schedule only if demonstrably safe, otherwise reconciliation.
7. Operations presents reconciled status; operator decisions are authorized, auditable commands, never direct edits to persisted job rows.

The logical state boundaries are independent of admin navigation and page loads.

## 3. Approved design decisions

| ID | Proposed high-level design decision | Key requirement trace |
|---|---|---|
| H01 | Modular single plugin; platform/bootstrap and optional adapters are separate from application ownership. No YOOtheme core modification and no mandatory Forms4YT dependency. | 01, 02, 07, 15, 17 |
| H02 | Private editable newsletter model; qualified YOOtheme extension adapter; explicit versioned manifest and email-style mapping; rendering is separate and deterministic. | 02, 03, 04 |
| H03 | Email preview/export/dispatch share the same canonical approved artifact and versioned render context. Unsupported content is diagnosable and blocks launch unless an explicitly qualified transformation applies. | 02, 03, 04, 09 |
| H04 | Canonical local identity, list membership, consent evidence and suppression owned by Audience. Distinguish membership from eligibility and use a derived eligible set; do not make a provider authoritative by default. | 05, 06, 08, 13 |
| H05 | Explicit subscription action and confirmation/unsubscribe entry points; Forms4YT integration is optional and its stable 1.0.0 remains unchanged. Confirmation delivery is an explicitly scoped transactional workflow, not a marketing campaign. | 07, 08, 16, 18 |
| H06 | Immutable approved content, recipient selection/snapshot, sender, adapter and configuration identity; launch requires explicit approval of counts and readiness. Suppression can remove an approved recipient, never add one. | 03, 06, 09, 10 |
| H07 | Durable direct jobs and logically separate provider-managed campaign launch work. Stable logical identity, atomic fenced claims, bounded batches, classified outcomes, no automatic retry after uncertain provider acceptance. | 09, 10, 11, 12, 13, 14, 17 |
| H08 | Adapter selection explicit and frozen. WordPress and dedicated SMTP direct delivery isolated from one another; Mailchimp provider-managed campaign workflow with capability and reconciliation gate. No fallback or automatic resend. | 09, 11, 12, 13 |
| H09 | Authorization and state validation in owning application services, not solely UI; dedicated secrets boundary, sanitized inputs and outputs, fail-closed readiness and redacted events. | 05, 07, 08, 09, 12, 15, 16 |
| H10 | Status projections distinguish scheduled, pending, accepted, failed, uncertain and confirmed only when evidence supports them. Audit/recovery retains history; privacy policy governs retained data, not unlimited logging. | 08, 10, 14, 16, 17 |
| H11 | Explicit installation/activation/deactivation/upgrade/recovery contracts, no destructive defaults; qualified runtime matrix and worker limits; staged verification without production side effects. | 01, 10, 17, 18 |
| H12 | Requirements-led detailed design; separate qualification and implementation approvals; all 65 requirements traced and no coding or live external activity until expressly authorized. O01/O08 retained as pre-implementation blockers. | 01–18 |

References in this table refer to whole REQ-01 chapter groups, not to AR-01 decision numbering. H01–H12 are owner-approved design decisions. Their table and the detailed design sequence are preserved verbatim from v0.1.

## 4. Logical information model

These are domain concepts, not table or class definitions. Persistence selection is deferred to detailed design.

| Record | Identity / relationship | Invariant |
|---|---|---|
| Draft | Draft identifier; owner/editor permissions; editable layout and settings | Private; revisions may change without altering approved campaigns |
| Render artifact | Draft revision + renderer/manifest version + approved settings/locale context | Stable HTML, plain text, diagnostics; recipient placeholders only where approved |
| Subscriber | Local stable identity; normalized email identity policy | No unintended duplicate identity or direct campaign delivery |
| Mailing list | Independent list identity | Changes do not invalidate historical snapshots |
| Membership | Subscriber + list | Membership is not consent or current eligibility |
| Consent evidence | Subscriber, relevant scope, source, status, event | Confirmation required by default; immutable evidence subject to retention policy |
| Suppression | Subscriber/address identity and approved suppression scope | Import/sync cannot implicitly clear; immediate effect within locally controlled dispatch boundary |
| Confirmation request | Subscription intent, mapped scope, verification material, validity/state | No reactivation without approved explicit path; expiry/one-time verification policy to be designed |
| Campaign | Campaign identity, immutable approved artifact, sender, selected audience, adapter/configuration version | Approval is separate from edit; no silent change of content, recipients or transport |
| Recipient snapshot | Campaign + local identity + approved selection evidence | Direct send can remove now-ineligible contacts; cannot add late subscribers |
| Direct job | Campaign + unique intended recipient + work identity | Duplicate logical jobs forbidden; attempts/outcomes journaled |
| Provider launch work | Campaign + selected provider identity + stable correlation identity | At most one logical launch intent; duplicate requests reconcile existing outcome |
| Attempt/outcome | Logical work + attempt identity + normalized evidence | Ambiguity explicitly represented; only confirmed evidence may label delivery confirmed |
| Provider mapping | Approved local/provider correlation identities | Mapping is not consent authority; ambiguity blocks affected activity |
| Configuration | Versioned non-secret settings and controlled credential references | Secret not copied into campaign, render, logs or browser; material changes require review |
| Operational event | Actor/operation/time, logical target and redacted result | Minimal retained evidence, authorization and retention policy |

Audience snapshots and operational records must be designed with export/erasure and retention constraints; immutability means no silently edited approved facts, not indefinite retention of personal data. Credential rotation and config changes require explicit readiness/reconciliation without silently changing the selected provider or approved sender identity.

## 5. Lifecycle contracts

### Subscription / suppression

- Submission: validated configured action → pending confirmation (unless a separately approved consent policy establishes a different route). Never infer marketing consent from a contact form.
- Confirmation: verify scoped, valid confirmation intent → eligible only if consent/membership and suppression policy permit. Repeated and invalid requests safe; no user account dependence proposed.
- Unsubscribe: immediate durable suppression at the appropriate approved scope; repeats safe. No import or external sync can silently clear it.
- Re-subscription: explicit, reviewed policy; pending design. No implicit reactivation by repeated ordinary forms.
- Confirmation notification: distinct transactional request, scoped to requested address and confirmation purpose, no promotional content or campaign-job creation. Transport route, abuse controls, retry and token validity must be specified during detailed design. During development use capture only.

Eligibility is derived from approved list selection, consent, confirmation and effective suppression. Global versus list-level unsubscribe semantics and handling of provider conflicts remain O03/O05; no release or implementation of the affected workflows until their precise semantics are approved.

### Newsletter / campaign

- Draft editable → validated preview → proposed selection/count → explicit approval → scheduled or ready for authorized dispatch.
- Approved snapshot has fixed artifact, subject, sender, selected audience and adapter. Later draft edit creates no mutation. Material change requires new review, not editing an approved execution.
- Test send: explicit destination, separate workflow, no campaign launch, no list expansion.
- Due/ready → running → completed/partially failed/uncertain or paused/stopped. Terminal outcomes are derived from actual work, not a single UI checkbox.
- Pause prevents new claims, invalidates unstarted stale claims where possible, exposes in-flight work. Stop prevents future dispatch and cannot recall already accepted work. Resume only if policy permits and evidence allows; ambiguous work requires reconciliation.
- Scheduled execution cannot precede approved time. UTC storage/display conversion and clock behavior await detailed design.
- Direct recipients approved at snapshot time may later be excluded, but new contacts are not silently added. For provider-managed launches, design must prove the intended selection and suppression can be enforced at provider boundary.

### Delivery work

| State | Meaning / permissible next action |
|---|---|
| Pending or scheduled | Not attempted; claim when due and authorized |
| Claimed | Bounded lease/fence; stale claim cannot start new work |
| Dispatch in progress | External side effect possibly started; track intent durably before transport |
| Accepted | Provider/transport acknowledged handoff; do not resend merely because inbox not confirmed |
| Failed transient, safe to retry | Retry only with evidence no prior acceptance or contractually safe idempotency; bounded backoff |
| Failed permanent | Terminal or explicitly reviewed correction; no automatic retry |
| Uncertain | Unknown whether side effect occurred; stop automatic retry and reconcile |
| Suppressed/cancelled | Not dispatched because eligibility or campaign intent no longer permits |
| Confirmed delivery | Report only as separate evidence-supported outcome; do not equate to accepted handoff |

Atomic local state claims do not create an atomic distributed email delivery transaction. A crash or timeout can occur after actual acceptance but before durable result. The design prioritizes avoiding unintended duplicate sends over automatic completion; uncertain items remain visible. Exact lease, idempotency, job and journal semantics await detailed design.

At dispatch, recheck campaign controls, current suppression, applicable membership/consent, and selected provider readiness. Define the smallest defensible race window and fence before irreversible handoff. No promise of recall or atomic suppression across a remote provider. If authority or reconciliation cannot be established, fail closed for affected work. Provider operations already in flight are tracked and limitations documented.

## 6. Delivery adapter model

| Capability | WordPress mail | Dedicated SMTP | Mailchimp |
|---|---|---|---|
| Execution semantics | Direct individually addressed delivery | Direct individually addressed delivery via separately configured transport | Provider-managed campaign launch |
| Work unit | One intended recipient | One intended recipient | One logical campaign launch/identified operation |
| Isolation | No alternate fallback; preserve ordinary WP behavior | No global mail configuration mutation; isolated credentials/settings | Provider-specific credentials, mapping and capability contract |
| Evidence | Normalized handoff/error/uncertainty | Normalized handoff/error/uncertainty | Provider operation correlation and supported outcomes |
| Suppression | Local recheck before handoff | Local recheck before handoff | Reconciliation and verified selection before launch; block on ambiguity |
| Qualification | Captured local fixture then separate staged approval | Captured local fixture and controlled settings/errors | Stub first; separately approved isolated-account API contract qualification |

This is a required design model, not an assertion that any particular version of an API or transport supplies these capabilities. Missing provider capabilities cannot be replaced by invented metrics or unsafe approximations. The Mailchimp audience source of truth and exact provider snapshot/segment/campaign behavior remain O03; if qualified constraints cannot uphold requirements, return for design revision rather than weakening them.

All dispatch requests return normalized outcome classes and safe diagnostics; adapter-owned mapping to actual provider results is qualified in detailed design. Never send provider credentials to client-side code or renderer.

## 7. Authoring and rendering boundaries

Authoring uses the qualified YOOtheme extension surface to edit supported layout content. Renderer consumes a validated, versioned subset and limited email-specific settings, produces canonical HTML and plain text plus diagnostics; unsupported interactive elements must not accidentally become executable or silently vanish. Start qualification with heading, text, image, button, divider and simple columns; no implied Panel/Grid inclusion until approved.

Images and links become absolute validated URLs; style mapping explicitly defines what is supported. No remote rendering, JavaScript in resulting mail or blind copy of browser markup. Rendering is side-effect-free with respect to network and delivery. Preview and dispatch share the artifact; if recipient substitutions exist, their permitted scope and encoding must be explicitly specified. Unsubscribe tokens must not expose secrets or recipient identities. Rich authoring fidelity is subordinate to email compatibility. Test responsive email clients, not just web previews.

## 8. Security, operations and platform

- Enforcement at entry and owning services: capability checks; state/intent validation, applicable nonce checks; untrusted form fields cannot choose authoritative list IDs. Public confirmation/unsubscribe endpoints have narrowly scoped verification and abuse controls.
- Persistence operations use platform-safe mechanisms, constraints and atomic transitions. No direct UI or transport mutation of domain records.
- Send only through a selected ready provider; no application logs, emails, diagnostics or browser payloads containing credentials. Redact error data and minimize personal information. Exact secret storage and redaction policy must be approved in detailed design.
- Install/upgrade versioned; explicit supported platform and database environment matrix, safe deactivation stops new work and preserves records, reactivation reconciles uncertain work. No destructive automatic uninstall/migration default. Backup/restore, erase/export and recovery must be exercised before release.
- Admin surfaces provide draft, list/subscriber, campaign, settings, queue/status and safe recovery operations, independent of authoring dependency where possible. Locale follows approved policy, authored text unchanged.
- Worker mechanism, scheduling reliability on qualified hosting, resource budgets and numeric acceptance limits are deferred to detailed design under O04, not assumed.
- Default development isolated: deterministic fixtures, stubs, capture mail and no real recipients, external APIs or actual enrollment. Stage qualification with explicit permission. No telemetry or marketing analytics introduced.

## 9. Coverage and verification model

All 65 requirement rows have at least one provisional HLD owner at chapter granularity. This is coverage by responsibility, not proof of implementation or final AR-01 traceability.

| REQ-01 group | Count | HLD decisions | Planned evidence class |
|---|---:|---|---|
| 01 | 4 | H01,H11,H12 | Plugin boundary, dependency and compatibility qualification |
| 02 | 3 | H01,H02,H03 | Editor manifest and warning fixtures |
| 03 | 3 | H02,H03,H06 | Private draft/revision workflow |
| 04 | 5 | H02,H03 | Renderer artifact comparisons and email-client checks |
| 05 | 3 | H04,H09 | Audience identity, roles and import cases |
| 06 | 3 | H04,H06 | Membership overlap/snapshot cases |
| 07 | 4 | H01,H05,H09 | Form contract and existing Forms4YT regression |
| 08 | 5 | H04,H05,H09,H10 | Consent, confirmation, unsubscribe, privacy |
| 09 | 5 | H03,H06,H07,H08,H09 | Approval, test isolation, scheduling and control races |
| 10 | 5 | H06,H07,H10,H11 | Concurrency, failure, retry and recovery |
| 11 | 2 | H07,H08 | WordPress capture, status semantics |
| 12 | 3 | H08,H09 | SMTP isolation and failure fixtures |
| 13 | 4 | H04,H07,H08 | Provider contract/reconciliation scenarios |
| 14 | 3 | H07,H10 | Outcome projections, redaction and no tracking |
| 15 | 2 | H01,H09,H10 | Admin/locale checks |
| 16 | 4 | H05,H09,H10 | Security and privacy adversarial checks |
| 17 | 3 | H07,H10,H11 | Upgrade, recovery and worker qualification |
| 18 | 4 | H11,H12 | Documentation, staging authorization, governance and release |
| **Total** | **65** | | **Planned only** |

Detailed design must expand this table to exact requirement and test IDs, reference environment and measurable thresholds. Release gates cannot be inferred from happy-path demos.

## 10. Approved detailed design work sequence

After HLD acceptance, authorize each design increment separately or explicitly as a bounded set. Do not select mechanisms prematurely.

| ID | Design increment | Decisions and evidence to resolve |
|---|---|---|
| DD-01 | Platform, composition, storage and lifecycle | WP/PHP/database/hosting support matrix; ownership interfaces; persistence and migration transaction boundaries; activation/deactivation; O04 |
| DD-02 | Audience, lists, consent, privacy | Identity normalization; membership/suppression scope; confirmation/resubscription; retention/export/erasure; O03/O05 |
| DD-03 | YOOtheme authoring and rendering | Inspect qualified editor surface, manifest, supported style/element transformations, artifact and locale contract, email-client matrix; O02/O06 |
| DD-04 | YT Forms integration | Inspect stable version; version-negotiated additive contract, failure mapping, regression corpus; no stable release modifications; O07 |
| DD-05 | Campaign and queue | Snapshot/fence semantics, due/schedule and worker choice, claims, safe retries, limits/recovery; resolve O04 |
| DD-06 | Provider contracts | WordPress/dedicated SMTP isolation, Mailchimp identity/selection/reconciliation qualification; O03; no external calls without staging approval |
| DD-07 | Administration, security, operations | Capability matrix, public endpoint security, secret handling, report projections, locale, recovery UX; O06 |
| DD-08 | Consolidation, verification and development standards | Exact 65-row trace, acceptance test plan, qualification matrix, build/release/recovery, technical risks and formal gates; O01/O08 |

O01 and O08 can be resolved sooner if source is recovered; design work must not imply implementation authorization. Development standards and implementation plan require separate review after detailed design. If actual dependency constraints contradict approved requirements, stop the affected design and submit a change proposal.

## 11. Approval record and exit gate

Owner approval, 17 December 2026: “I approve H01–H12 and the proposed detailed design sequence. Finalize HLD-01 v1.0 and authorize DD-01 — Platform, Composition, Storage and Lifecycle only. Do not write implementation code.”

Source: HLD-01 v0.1 blob `00bb565ce9529b8cbbf8a4005327d3f672155f93`, commit `822312896b8f8b6a0197ad82796bdf056a416793`. No approved decision or work-sequence row changed. O01/O08 remain pre-implementation blockers until reconciled or explicitly dispositioned. DD-01 alone is authorized; DD-02 onward require separate approval. No implementation, deployment, external provider requests or actual sending.
