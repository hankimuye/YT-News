# YT News — REQ-01 Requirements Baseline

**Version:** 1.1 (CR-01 scope reduction; architectural traceability exception open)  
**Date:** 17 December 2026  
**Authority:** Owner approved AR-01, N01–N18, version 1.0 scope and development governance; subsequently approved all 65 REQ-01 requirements and proposed refinements, expressly authorized finalization of REQ-01 v1.0 and the next design stage only.  
**Status:** Documentation only. CR-01 changes the frozen v1.0 baseline to 61 active requirements and 4 explicitly deferred requirements; no renumbering. Full AR-01 provenance reconciliation remains open (O01/O08); no architecture completeness claim. No implementation, deployment, external provider calls or actual sending authorized.

## 1. Authority and traceability

The owner approval is recorded as supplied. The controlling full AR-01 decision text and its final version 1.0 boundary are not available in the repository or retrieved previous context. The source that can be audited is [architecture-draft.md](architecture-draft.md), commit `473dad14114d13854f14eb3c82188ca8d70b23f8` (blob `cc5437743acf00806b35cf1afe0087a85b59cc05`). It contains ten *proposed* decisions. References **D01–D10** below mean N01–N10 of that earlier document, not a claim that the final approved numbering or wording is unchanged. **G** means its goals, **R** renderer qualification, **F** Forms4YT integration gate, **S** implementation roadmap, **U** its open decisions. **P** marks a refinement proposed in v0.1 and now explicitly approved by the owner as part of the 65 requirements. It does not silently settle open architecture questions or add unstated features.

The owner directly specified integration with YT Forms, authoring with YOOtheme elements and converting to email HTML, batched WordPress sending, own SMTP and Mailchimp. These constituted the original product goals and all 65 rows were approved in v1.0. On 17 December 2026 the owner directed removal of Mailchimp from version 1.0: “forget about mailchimp, it is taking too much of our time. We can add it later.” See [CR-01](CR-01-direct-delivery-scope-amendment.md). 58 requirement rows remain verbatim active, three directly affected rows are narrowed, and four Mailchimp rows are deferred verbatim (61 active; IDs retained). They remain subject to provenance reconciliation against final AR-01 N01–N18; if a conflict or omission is discovered, a controlled amendment is required, not a unilateral rewrite. No coverage for final N11–N18 is claimed. The owner expressly authorized the next design stage, not implementation.

**Approval record (17 December 2026):** “I approve all 65 requirements and the proposed refinements. Finalize REQ-01 v1.0 and proceed with the next design stage. Do not write implementation code.” Approved source: v0.1 blob `d82bfb6c6612eb1b625bbce9c15dc1efa289439c`, commit `77c1f70c88a09b3cfc58237d620a0e860e55500e`. The requirements are accepted for design; the earlier completeness condition cannot be independently established. O01/O08 remain explicit blockers to implementation authorization until reconciled or explicitly dispositioned by the owner. This is not a waiver of missing evidence.

## 2. Product outcome and boundary

An administrator builds a newsletter with supported YOOtheme elements, previews its email-specific HTML, selects an eligible audience, approves the campaign, and dispatches through one selected transport. A visitor can subscribe via an explicitly configured YT Forms action, confirm consent, and unsubscribe. YT News owns newsletter and local audience state independently of YT Forms; all version 1.0 delivery is individually addressed direct delivery. The plugin is a separate free GPL v3 project distributed through GitHub.

**Approved requirements scope (subject to O01/O08):** core authoring/rendering; lists, subscribers and consent; optional YT Forms integration; confirmation and unsubscribe; campaign approval/scheduling; durable queue and two delivery paths (WordPress mail and dedicated SMTP); operational reporting, security, localization, maintenance and verification.

**Additional approved exclusion (CR-01):** Mailchimp and all managed marketing-provider campaign, audience synchronization, webhook and external campaign orchestration functions are deferred until separately authorized. Preserve a minimal direct adapter interface, not speculative provider implementation.

**Proposed exclusions:** tracking pixels and analytics, arbitrary frontend JavaScript in email, universal support for all YOOtheme elements, public newsletter archive, multilingual campaign orchestration, subscriber preference centre beyond necessary unsubscribe, marketing automations and arbitrary additional providers. The last three open product decisions and any other exclusions must be confirmed against approved AR-01, not treated as settled from the draft alone.

## 3. Actors and workflows

- Administrator: configure supported dependencies and transport; manage lists, subscribers and newsletter drafts; preview, nominate test address, approve and schedule/launch campaigns; monitor and stop eligible work.
- Subscriber: use a configured subscription form, receive confirmation when allowed, confirm and later unsubscribe.
- Worker: select due, permitted work; check current suppression and eligibility; record outcome; retry only safe, classified failures.
- Direct transport: accept only one intended dispatch according to qualified adapter capability; expose trustworthy handoff/error outcomes. Local Audience owns consent and suppression.
- Maintainer: qualify compatibility, review changes, test with fixtures, maintain releases and perform recovery.

Normal flow: Draft → render and preview → choose audience and delivery mode → validate → explicit approval and immutable revision → due campaign execution → reviewed outcomes. A test send is separate from campaign execution. Subscription confirmation and suppression must not depend on the presence of the YOOtheme editor.

## 4. Approved normative requirements and acceptance evidence

Of the 65 permanent requirement IDs, 61 are active for version 1.0 and four in chapter 13 are deferred; P identifies formerly proposed refinements now accepted. The word “candidate” in a preserved row denotes a design choice still to be qualified, not a withheld requirement approval. Acceptance evidence is planned, not executed. IDs are permanent; changes require controlled approval and retained history. Do not select implementation mechanisms solely from these statements.

### REQ-01.01 — Product and compatibility

| ID | Candidate requirement | Acceptance evidence | Source |
|---|---|---|---|
| REQ-01.01-01 | Distribute YT News as a separate free GPL v3 WordPress plugin through GitHub; do not modify YOOtheme core. | Release artifact and licence inspection; core files unchanged. | G |
| REQ-01.01-02 | Use minimum YOOtheme Pro 5.0.58, no artificial upper gate; unsupported or unavailable authoring dependency is reported without fatal error or data loss. | Test absent, below-minimum and qualified supported installations; preserve existing drafts. | G, D01 |
| REQ-01.01-03 | Specify qualified WordPress/PHP/database versions and supported deployment modes before implementation acceptance; do not claim compatibility solely from an unbounded version check. | Approved compatibility matrix and staged evidence. | U, P |
| REQ-01.01-04 | YT Forms is optional for YT News core operation; missing or incompatible integration disables only its dependent functionality. | Disable YT Forms; local draft/audience/queue administration remains available. | D01, F |

### REQ-01.02 — YOOtheme integration

| ID | Candidate requirement | Acceptance evidence | Source |
|---|---|---|---|
| REQ-01.02-01 | Author newsletters through a qualified YOOtheme editor extension surface, preserving the original editable layout. | Create, save and reopen an authored fixture with equivalent content. | D02, G |
| REQ-01.02-02 | Use an explicit supported-element manifest; show actionable warnings for unsupported elements or properties and prevent silently incomplete output from launch. | Unsupported interactive fixture produces diagnosis; launch cannot silently discard it. | D03, R, P |
| REQ-01.02-03 | Define and qualify the mapping between applicable YOOtheme design settings and email-compatible styles. | Approved fixture matrix demonstrates supported mappings and explicit omissions. | R, U |

### REQ-01.03 — Newsletter authoring

| ID | Candidate requirement | Acceptance evidence | Source |
|---|---|---|---|
| REQ-01.03-01 | Save private editable drafts with subject and sender details; no public WordPress page is required. | Anonymous access denied; authorized editor can reopen and render. | D02 |
| REQ-01.03-02 | Candidate initial element set: heading, text, image, button, divider and simple columns. Panel/grid additions require qualification; final 1.0 element boundary awaits AR-01 reconciliation. | Manifest and one valid and one invalid fixture per selected element. | R, U |
| REQ-01.03-03 | Editing a draft after campaign approval does not change the approved revision. | Change subject, content, sender and audience on draft; compare frozen campaign and rendered artifacts. | D02 |

### REQ-01.04 — Rendering and preview

| ID | Candidate requirement | Acceptance evidence | Source |
|---|---|---|---|
| REQ-01.04-01 | Render supported layout data deterministically to HTML and plain text without dependence on copied browser frontend markup or arbitrary JavaScript. | Same input/settings give same canonical output; malicious/unsupported content cannot execute. | D03 |
| REQ-01.04-02 | Inline permitted styles; resolve image/link URLs to absolute URLs; apply explicit email-safe transformations. | Compare rendered output to approved fixtures, including malformed URL and unsupported property. | D03 |
| REQ-01.04-03 | Preview and HTML export use the same rendered revision as dispatch, with only documented per-recipient substitutions; no hidden alternative template. | Compare preview/export and captured dispatch content before personalization. | D03, S |
| REQ-01.04-04 | Include functional unsubscribe links and meaningful plain-text content. Report invalid required content before launch. | Render both formats; validate unsubscribe in an isolated test and missing required field rejection. | D03, D04 |
| REQ-01.04-05 | Qualify representative desktop, webmail and mobile rendering; identify supported clients and documented limitations rather than promising pixel-identical rendering everywhere. | Approved client matrix with screenshots or recorded observations using controlled test accounts. | R |

### REQ-01.05 — Subscribers

| ID | Candidate requirement | Acceptance evidence | Source |
|---|---|---|---|
| REQ-01.05-01 | Maintain normalized local subscriber identity and avoid unintended duplicate records/deliveries. | Repeat equivalent subscription and import fixtures; verify one intended identity and no duplicate dispatch. | D01, D04 |
| REQ-01.05-02 | Authorized administrators manage, inspect and search subscriber status and associated consent evidence. | Allowed and denied role fixtures; inspect status and recorded evidence. | D04, D09 |
| REQ-01.05-03 | Import validates records, reports rejected rows, and never silently reactivates suppressed contacts. | Mixed valid/invalid/duplicate/suppressed fixture with reconciled counts and unchanged suppression. | D04 |

### REQ-01.06 — Lists

| ID | Candidate requirement | Acceptance evidence | Source |
|---|---|---|---|
| REQ-01.06-01 | Maintain independently identifiable lists and membership records associated with subscribers. | Create two lists, one shared subscriber, change only intended membership. | D01, D04 |
| REQ-01.06-02 | Audience selection is explicit; overlapping membership cannot cause duplicate direct delivery within a campaign. | Select two overlapping lists, verify unique preview and planned recipients. | D02, D08, P |
| REQ-01.06-03 | Deleting or changing a list must not invalidate immutable campaign evidence or reactivate any suppressed contact. | Remove a list after approval and inspect historical snapshot and suppression. | D02, D04, P |

### REQ-01.07 — YT Forms integration

| ID | Candidate requirement | Acceptance evidence | Source |
|---|---|---|---|
| REQ-01.07-01 | Provide a versioned narrowly scoped server-side subscription contract; integrate only after YT Forms validation and spam checks. | Valid submission enters subscription flow; invalid/spam-rejected submission creates no enrollment. | D05, F |
| REQ-01.07-02 | Require a configured list, email mapping and explicit consent mapping; never accept visitor-supplied list IDs as authority. | Tamper with public values; correct configured list remains authoritative or request is rejected. | D05 |
| REQ-01.07-03 | Preserve published Forms4YT 1.0.0 unchanged; separately review, version and regress any additive update. | Existing release/tag unchanged; compatibility and prior form behavior tested on separately approved update. | F |
| REQ-01.07-04 | General contact submissions do not enroll contacts without the explicitly configured subscription action. | Submit ordinary contact form and inspect zero new subscriber records. | D05 |

### REQ-01.08 — Consent and suppression

| ID | Candidate requirement | Acceptance evidence | Source |
|---|---|---|---|
| REQ-01.08-01 | Default to double opt-in; pending subscription is not eligible for marketing delivery until verified confirmation. | Pending/confirmed fixtures; only confirmed eligible contacts appear for dispatch. | D04 |
| REQ-01.08-02 | Record consent source, status, relevant consent evidence and confirmation event; verify unauthorized, expired or reused confirmations safely. Token lifetimes and exact retained fields require design approval. | Valid and invalid confirmation scenarios; no unintended enrollment. | D04, P |
| REQ-01.08-03 | Provide accessible unsubscribe and persist suppression immediately; repeat requests are safe; no user account prerequisite is proposed. | Unsubscribe twice; later dispatch attempt suppressed; valid recipients unaffected. | D04, P |
| REQ-01.08-04 | An import never silently clears suppression; explicit resubscription policy requires approval. | Reimport suppressed address; no implicit reactivation. | D04, U, CR-01 |
| REQ-01.08-05 | Obtain an approved retention, data export and erasure policy before production; preserve required suppression with minimal retained data according to that policy. | Approved policy and staged export/erasure exercise, including suppression behavior. | D04 |

### REQ-01.09 — Campaign control

| ID | Candidate requirement | Acceptance evidence | Source |
|---|---|---|---|
| REQ-01.09-01 | Keep draft and test-send separate from campaign launch; test targets only a nominated address and cannot create campaign delivery jobs. | Capture test message and verify no subscriber receives it, no campaign launch. | D08 |
| REQ-01.09-02 | Require explicit recipient selection, preview, displayed counts, sender/subject and final approval before actual campaign dispatch. | Omit each prerequisite in turn; launch prevented. | D02, D08 |
| REQ-01.09-03 | Freeze approved revision, subject, sender, audience selection and chosen direct transport. | Edit source values; approved campaign remains fixed. | D02, D06, D08, CR-01 |
| REQ-01.09-04 | Allow explicit schedule and stop/pause operation; show that already accepted messages cannot be recalled. | Scheduled fixture not dispatched early; pause prevents new claims, in-flight/result recorded. | D07, D08 |
| REQ-01.09-05 | Switching transport must not silently redeliver approved or completed work. | Change provider at each campaign state; verify blocked or explicit reviewed operation, no hidden resend. | D06 |

### REQ-01.10 — Queue and execution

| ID | Candidate requirement | Acceptance evidence | Source |
|---|---|---|---|
| REQ-01.10-01 | Persist direct-delivery jobs and claim atomically across competing workers; repeated requests/reloads do not recreate jobs. | Concurrent workers and repeated job creation; reconcile unique IDs and dispatch attempts. | D07 |
| REQ-01.10-02 | Apply bounded configurable batches and timeouts with safe validation. Numeric limits and worker mechanism require separate approval. | Small approved batch fixture; no worker exceeds configured job count or timeout policy. | D07, U |
| REQ-01.10-03 | Classify transient/permanent/ambiguous outcomes; retry only eligible transient failures with bounded backoff and stable identity. | Scripted outcome fixtures demonstrate retry timing, terminal failures and no blind retry on uncertainty. | D07 |
| REQ-01.10-04 | Recheck local consent and suppression immediately before direct dispatch; block when eligibility cannot be established. | Suppress after snapshot but before dispatch; no delivery for that contact. | D07, U, P, CR-01 |
| REQ-01.10-05 | Preserve enough job and outcome evidence for pause, interruption and recovery; operator-visible uncertain status instead of a promise of exactly-once delivery. | Simulate process loss before/after provider acceptance; no automatic ambiguous resend. | D07, D08 |

### REQ-01.11 — WordPress delivery

| ID | Candidate requirement | Acceptance evidence | Source |
|---|---|---|---|
| REQ-01.11-01 | Use a WordPress mail delivery adapter for separately addressed, batched direct delivery. | Controlled mail stub records only the intended recipient for each message. | D06, S |
| REQ-01.11-02 | Distinguish handoff acceptance from inbox receipt; classify failure and uncertainty without exposing recipient lists or secrets. | Simulated acceptance/failure/unknown results and event inspection. | D06, D08, D09 |

### REQ-01.12 — Dedicated SMTP

| ID | Candidate requirement | Acceptance evidence | Source |
|---|---|---|---|
| REQ-01.12-01 | Supply isolated dedicated SMTP settings and adapter, independent of global WordPress mail configuration. | Capture newsletter dispatch and unrelated WordPress mail; latter remains unchanged. | D06, S |
| REQ-01.12-02 | Validate transport settings and fail safely on authentication, connection or certificate failures; no silent downgrade or fallback. | Controlled error fixtures; no message or credential exposure to unintended transport. | D06, D09, P |
| REQ-01.12-03 | Expose deliberately initiated test-send operation without changing campaign state. | Dedicated test fixture targets only nominated test address. | D08 |

### REQ-01.13 — Mailchimp (DEFERRED; not a version 1.0 release gate)

All four rows below are retained for historical traceability/future scope review. They are **not active** requirements or implementation/test authorization.

| ID | Candidate requirement | Acceptance evidence | Source |
|---|---|---|---|
| REQ-01.13-01 | Treat Mailchimp provider-managed campaign delivery as a distinct adapter capability, not a per-recipient SMTP imitation. | Stub records provider campaign workflow exactly once, separate from direct jobs. | D06, S |
| REQ-01.13-02 | Qualify supported API operations, provider identity mapping, credentials and error semantics before implementation; do not silently assume external and local audience equivalence. | Approved integration contract and authorized isolated-account evidence. | U, D06 |
| REQ-01.13-03 | Respect and reconcile unsubscribe/suppression in both directions before production; unresolved discrepancy or unavailable reconciliation blocks affected sending. | Conflicting local/remote fixture; no suppressed contact included. | D04, U, P |
| REQ-01.13-04 | Record provider campaign identity and supported status outcomes; ambiguous or duplicate launch responses require reconciliation, not automatic new campaign creation. | Stub simulates duplicate callback and ambiguous request; one logical campaign, no blind relaunch. | D06, D07 |

### REQ-01.14 — Reporting

| ID | Candidate requirement | Acceptance evidence | Source |
|---|---|---|---|
| REQ-01.14-01 | Present counts and status for pending, accepted, failed, uncertain and confirmed delivery only where evidence exists; acceptance is not confirmed inbox receipt. | Known fixture counts reconcile; unsupported confirmed metric remains unavailable. | D08 |
| REQ-01.14-02 | Report actionable sending and rendering errors with redaction, campaign identity and safe operator recovery actions. | Introduce failure; operator sees diagnostic, credentials absent. | D03, D07, D09 |
| REQ-01.14-03 | No tracking pixels or automatic marketing analytics in initial scope. | Inspect HTML, network stub and installed capabilities. | D10 |

### REQ-01.15 — Administration and locale

| ID | Candidate requirement | Acceptance evidence | Source |
|---|---|---|---|
| REQ-01.15-01 | Provide coherent admin access to drafts, subscribers, mailing lists, campaigns, queue, settings and status. Exact navigation proposed for design review. | Authorized administrator locates each function; unauthorized role denied. | draft component boundaries, D09 |
| REQ-01.15-02 | Use site/user locale where appropriate; preserve authored text; user-facing confirmation and unsubscribe language policy requires approval. | Switch qualified locale and compare authored text and interface language. | G, P |

### REQ-01.16 — Security and privacy

| ID | Candidate requirement | Acceptance evidence | Source |
|---|---|---|---|
| REQ-01.16-01 | Separate admin permissions and enforce authorization for every privileged action; validate nonce/intent for applicable state changes and never rely on hidden UI alone. | Direct unauthorized requests rejected with no state change. | D09 |
| REQ-01.16-02 | Validate input, use prepared DB operations as applicable, sanitize and escape appropriately, reject untrusted executable newsletter content. | Injection, malformed data and content safety fixtures. | D03, D09 |
| REQ-01.16-03 | Redact provider secrets and sensitive diagnostic content; never expose credentials in email HTML, logs or unauthorized UI. | Seed recognizable nonproduction secrets; scan captured outputs and forbidden views. | D09 |
| REQ-01.16-04 | Fail closed where permissions, consent, rendering validity or provider readiness cannot be established. | Fail each precondition; no unauthorized state transition or dispatch. | D09, D07, P |

### REQ-01.17 — Lifecycle and recovery

| ID | Candidate requirement | Acceptance evidence | Source |
|---|---|---|---|
| REQ-01.17-01 | Version and qualify data migrations; define backup and rollback policy before release, with no silent destructive migration. | Upgrade and failed-upgrade exercise on fixtures with verified data preservation/restoration. | D09 |
| REQ-01.17-02 | Deactivation stops new background work safely and preserves data; explicit separate deletion policy. Reactivation must not blindly resend interrupted ambiguous work. | Deactivate/reactivate during staged queue; verify persisted data and dispatch behavior. | D09, D07 |
| REQ-01.17-03 | Document worker availability, operational limits and delayed execution behavior; define measurable capacity and latency targets for qualified hosts during design. | Approved reference environment, scheduling and batch workload evidence. | D07, U, P |

### REQ-01.18 — Verification and release

| ID | Candidate requirement | Acceptance evidence | Source |
|---|---|---|---|
| REQ-01.18-01 | No real campaigns, external API calls or automatic enrollment during unapproved development; use isolated fixtures and stubs, with separately authorized staging for live tests. | Test network and captured output evidence; explicit authorization before live provider checks. | D10 |
| REQ-01.18-02 | Maintain traceable tests for requirements, negative scenarios and inherited regressions; no acceptance claim based only on screenshots or unexecuted tests. | Test ledger with requirement IDs, exact revision/environment, results and dispositions. | S, P |
| REQ-01.18-03 | Ship stable 1.0 only after reviewed integration, compatibility, security, practical staging, documentation, recovery and release acceptance evidence. | Explicit owner approval of verified release candidate; docs specify installation, dependencies, transport configuration and limitations. | S |
| REQ-01.18-04 | Keep subsequent implementation locked until separately authorized; changes to approved scope require recorded approval. | Review status and repository history show documentation-only work at REQ-01. | Owner instruction, P |

## 5. Requirements verification strategy

All evidence is planned. No tests have been executed. Use deterministic synthetic fixtures, local capture transports, negative/security cases and isolated staging after separate authorization. Evidence categories: document inspection, automated functional/integration/security/regression, practical YOOtheme editor and email-client checks, staged provider qualification, recovery, release review. Every eventual test shall reference the originating requirement(s) and tested revision; a requirement must not be marked accepted just because one path passed. Distinguish accepted handoff from confirmed delivery and preserve any unsupported metrics or limitations.

Critical release blockers: unauthorized dispatch or enrollment, consent/suppression bypass, loss of campaign immutability, duplicated or blindly retried uncertain deliveries, credential disclosure, destructive migration, regression in ordinary YT Forms operation, unqualified direct transport, missing recovery evidence. These are approved risk-derived gates, not replacements for the approved governance.

## 6. Open items and mandatory reconciliation

| ID | Item | Blocking point |
|---|---|---|
| O01 | Recover exact approved AR-01 decisions N01–N18, v1.0 scope and governance; compare each row, add missing requirements, remove conflicts, map final decision IDs. | Before implementation authorization |
| O02 | Final supported element manifest, style support, editor extension surface and version policy; determine Panel/Grid scope. | Authoring design |
| O03 | Local audience authority and scoped/global opt-out remain approved by DD-02. External audience/remote reconciliation is deferred, not a version 1.0 gate. | Closed for local-only scope; deferred for future provider review |
| O04 | Supported WordPress/PHP/database and hosting modes, worker behavior, rate/batch limits, retry policy and measurable operational thresholds. | Platform/queue design |
| O05 | Confirmation lifetime, consent evidence, re-subscription, unsubscribe scope, retention and deletion/export policy. | Audience design and production |
| O06 | Role/capability matrix, translation and localization scope, client matrix, staging environments and data handling. | Detailed design |
| O07 | Separate YT Forms version and approved additive integration contract; existing stable release protected. | Integration implementation |
| O08 | Resolve exact v1.0 inclusions/exclusions from approved AR-01 (including archive, personalization, preferences, analytics, multilingual campaigns and any other scope not available). | Before implementation authorization |

No new decision is accepted by implication. Open technical questions may remain for design only if the approved AR-01 and the requirements specify their constraints and disposition.

## 7. Next gate

- Owner approval and freeze of 65 original requirements recorded above; CR-01 reduces active version 1.0 to 61, deferring 4.
- Reconcile exact AR-01 record and accepted scope; record any amendments and obtain completeness review or explicit owner disposition before any implementation authorization (O01/O08 remain open).
- Prepare the next design-stage proposal under the approved requirements; a design decision is not accepted until explicitly approved. DD-06 v0.2 is a revised candidate; DD-07 remains locked pending review.
- No coding, live provider calls or deployment are authorized.

This document is documentation-only. It does not claim that any functionality has been implemented, tested or released.
