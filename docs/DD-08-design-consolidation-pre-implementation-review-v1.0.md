# YT News — DD-08 Design Consolidation and Pre-Implementation Review

**Version:** 1.0 — owner approved  
**Date:** 17 December 2026  
**Authority:** Owner approved DD07-01 through DD07-10, policies and verification plan; DD-08 completed; owner approved DD08-01 through DD08-08, explicitly adopted the consolidated architecture in place of unavailable exact AR-01 text and authorized IP-01 only. REQ-01 v1.1, HLD-01 v1.0, DD-01–07 v1.0, CR-01 direct-only scope amendment.  
**Status:** All seven component detailed designs and consolidated review approved; IP-01 planning only authorized. No implementation code, test code, installation, connected qualification, actual enrollment/sending, modifications to Forms4YT, or main-branch merge authorized.

## 1. Review conclusion

Design baseline: 65 original requirement identifiers (61 active, 4 deferred), H01–H12, 65 active detailed design decisions across DD-01–07 (four DD06 decision identifiers deferred). The design ledgers contain 166 active planned checks and 17 deferred checks. These are check identifiers, not test execution counts or assurance of implementation readiness. All active requirements have design references and planned evidence below; all active check identifiers appear in that matrix. Actual runtime feasibility is not yet demonstrated.

The architecture-draft source and later owner approvals establish the scope and detailed technical decisions. The exact final AR-01 v0.1 text is not present in the retrieved repository; a targeted Library search did not return a matching YT News document. A conversation-context retrieval recovered original decision topics and approval provenance (17 Dec 2026, 15:12:26 UTC prior review and 15:15:43 UTC owner approval), but did not return the full decision wording, scope or governance. Consequently O01/O08 cannot be declared historically reconciled. Section 3 is the explicitly owner-approved prospective replacement of missing architecture authority, not a reconstruction of exact historical language. Use the consolidated baseline going forward; retain the historic provenance exception. O01/O08 prospective architecture/scope gate satisfied by owner approval; exact historical source remains unrecovered. If it is later found, compare and submit any conflict for controlled change review.

GitHub comparison before this review: main at commit 473dad14114d13854f14eb3c82188ca8d70b23f8; stacked design branch ahead with documentation-only additions. Main stays untouched; after approval of DD-08 and the implementation plan, any documentation merge/freeze requires owner authorization and verified exact revision. Retain historical proposed documents as superseded; CR-01 applies to all older managed-provider wording. Do not treat old proposals as extra active requirements.

## 2. Approved decisions

| ID | Approved review disposition |
|---|---|
| DD08-01 | Adopt section 3 as the prospective controlling architecture/scope baseline; explicit owner approval of this replacement is necessary to satisfy O01/O08 for future work without pretending missing historical wording was recovered. |
| DD08-02 | Consolidate known approved boundaries, requirements and component design contracts; CR-01 controls scope. Keep decisions and identifiers unchanged except documented supersession/clarifications. |
| DD08-03 | Adopt full 65-row requirement-to-design/check matrix and seven verification ledgers; retain deferred IDs without implementing or counting them as passing. |
| DD08-04 | Accept risk register and ordered qualification gates; native authoring, host/runtime, direct transport and controller privacy limitations must be proven, not assumed. |
| DD08-05 | Preserve Forms4YT stable release unchanged. YT News standalone foundation comes first; additive Forms work has its own approval, independent branch/release and regression gate. |
| DD08-06 | Use incremental, small demonstrable milestones and stop on failed prerequisite. No speculative framework features, expensive test infrastructure or managed-provider stubs. |
| DD08-07 | Adopt proposed governance/release gates in section 7; separate design, implementation planning, implementation, connected staging and release approvals. |
| DD08-08 | On approval of DD-08 authorize IP-01 — Implementation Plan only, not coding, connected tests, merge or Forms4YT changes. |

## 3. Controlling prospective architecture and scope baseline (owner approved)

Historical topics N01–N18 were retrieved as summaries rather than full text. The following crosswalk gives current controlling technical choices from the approved downstream designs, not quotations or a claim that the historical N-numbering/formulations are exact.

| Historical topic | Current controlling specification |
|---|---|
| N01 independent plugins | H01, DD01, DD04: independent YT News; Forms4YT optional. |
| N02 authoring/revisions | H02/H06, DD03/DD05: private native editable layout and immutable approved artifact. |
| N03 email rendering | H03/DD03: deterministic email HTML/plain text, safe manifest, shared preview/export/dispatch. |
| N04 subscribers/consent | H04/H05, DD02: local normalized subscribers, scoped verified consent, lists and withdrawal/suppression. |
| N05 Forms integration | DD04: versioned server-side subscription contract; separate additive release and regression approval. |
| N06 delivery providers | CR-01/H08/DD06: WordPress mail or dedicated SMTP, separately qualified, no fallback. |
| N07 queue/reliability | H07/DD05: immutable direct jobs, fenced claims, finite batches and safe retries, ambiguity held. |
| N08 campaign approval | H06/DD05: explicit snapshot, sender/subject, preview, scope/counts, schedule and immutable approval. |
| N09 security/lifecycle | H09/H11/DD01/DD07: capabilities, safe boundaries, protected secrets, lifecycle and restore quarantine. |
| N10 development safeguards | H12/REQ chapter 18/DD07/DD08: synthetic fixtures first, explicit approvals, no real sending/automatic enrollment during unapproved work. |
| N11 data ownership | DD02: News owns local audience and evidence; Forms only submission adapter, no mirrored remote authority. |
| N12 supported elements | DD03: five qualified native elements and simple section/row/column layout; block unsupported active semantics. |
| N13 storage architecture | DD01/DD02/DD05: namespaced local transactional records, unique identities, migrations and minimal retention. |
| N14 scheduling architecture | DD05: native WP scheduling with optional operator trigger and bounded worker, no external daemon. |
| N15 email deliverability | DD03/DD06: one intended recipient, MIME HTML/text, sender and TLS policy, acceptance not delivery; actual qualification. |
| N16 compatibility/dependencies | DD01/DD03/DD04: explicit WP/PHP/DB/YOOtheme floors, independent optional dependencies, no assumed future compatibility. |
| N17 privacy/data lifecycle | DD02/DD07: verified requests, bounded retention, suppression continuity and protected backups. |
| N18 localization | DD03/DD04/DD07: English and Dutch UI, authored language retained, explicit campaign and transactional locales. |

**Included for 1.0:** Free GPLv3 standalone GitHub-distributed WordPress plugin; single-site; private native YOOtheme authoring; Headline, Text, Image, Button, Divider; sections/rows/columns with the DD-03 one/two-column restrictions; approved style profile; canonical HTML/plain-text, preview and inert HTML export; local subscribers and lists, CSV import, default double opt-in, scoped/global unsubscribe, durable suppression, verified privacy workflows; optional versioned YT Forms subscription action only when separately approved and qualified; explicit campaign selection/approval/scheduling, pause/stop, durable bounded queue; WordPress mail and isolated SMTP, nominated test send; redacted status, admin permissions, English/Dutch and documented recovery.

**Excluded/deferred:** Mailchimp and other managed integrations, remote campaigns/segments/sync/webhooks/credentials, unsupported elements including native signup element within an email, arbitrary Panel/Grid or rich dynamic content, raw executable HTML/JS, attachments/embedded media, automated marketing workflows, arbitrary subscriber profiles/personalization (only protected necessary recipient/scope substitutions), tracking pixels/open-click analytics, full preference centre, public newsletter archive, per-recipient multilingual campaign orchestration, multisite/shared audience/network activation, third-party services, automatic fallback or bulk retries of uncertain outcomes. Owner explicitly confirmed this consolidated scope, including public archive and panel/grid deferral, in place of unavailable complete AR-01 scope. Future changes require controlled amendment; not implied by retained adapter interfaces.

WordPress 7.0 / PHP 8.3 / MariaDB 10.11 or MySQL 8.4 with InnoDB, YOOtheme Pro 5.0.58 minimum, no artificial upper gate, HTTPS production. These are approved design floors, not current installed/version-availability claims. Verify actual maintained versions, extensions, host and licenses before claiming readiness; unavailable planned combinations are recorded as unqualified, not invented. If intended host is below floor, owner must approve amendment before support is claimed. YT Forms 1.0.0 existing independent support unaffected.

## 4. Consolidated responsibility and invariant review

| Boundary | Invariant / dependency |
|---|---|
| Platform and composition | Boot/migrate lifecycle separately from business work; persisted inhibit; dependency failures localize; no unrelated WP/theme/Forms mutations. |
| Authoring and renderer | Own editable source separated from approved immutable artifact; renderer pure, no remote fetch/send/enroll; local public images only approved; no unsupported output launched. |
| Audience and integration | Audience owns all grants, withdrawals and eligibility, Forms may submit minimal verified intent only. Pending is not eligible. Snapshot may shrink, never grow. |
| Campaign and delivery | Campaign freezes artifact/sender/scope/config; queue owns atomic claims and outcomes; adapter cannot create recipient list, consent, campaigns or retry independently. |
| Direct adapter and secrets | Single intended recipient, MIME alternative, scoped substitutions, distinct route identity, no global mail mutation or fallback; accepted handoff not inbox receipt; ambiguous acceptance held. |
| Administration and operations | Commands through authorized owning service, no direct status edits, hidden bypass, bulk uncertain resend or unauthenticated admin operations. |
| Lifecycle and privacy | Stable suppression and evidence survive ordinary lifecycle; restore quarantine rechecks post-backup withdrawals and accepted/uncertain work, never replay stale work. |

Controlling numerical policies remain in own DDs, not redefined here: DD02 48h confirmation, 15 min cooldown and max 3 notices/mailbox/24h, retention by approved policy; DD07 additional bounded site/risk admission and protected credentials. DD05 60s nominal scheduler, single site-wide worker, default batch 20 (1–50), 20s budget (max 30), 120s lease, qualified direct call target 10s, 20/min and 1000/h default site-wide rate (lower host quota wins), max 3 safe total attempts at initial/5/30min, >24h stale hold; tests/confirmations/retries/uncertainty consume budget. No production throughput guarantee. 10,000 staged recipients and 1,000 stub workload with approved 65-minute synthetic target unchanged. DD02 and DD07 privacy retention, exception and review policies govern records; actual controller approval still needed before production.

CR-01 specifically supersedes managed-provider branches in H04/H07/H08 and DD01–06; no remote-specific storage, job type, API, reconciliation, tracking or fixtures implemented. Historic documents keep their wording for provenance. DD07 and consolidated baseline use direct-only policy. No changes to DD01–07 limits or state semantics intended. Q13, Q21, A17 are read direct/local only; remote portions not executed; no dilution of local hard complaint, suppression or uncertainty checks.

## 5. Requirements coverage and consolidated checks

Status Planned means not executed and not a passed result. DD references identify primary owning designs; cross-component checks remain required even where a check appears under more than one requirement. Source documents retain full normative requirement/check definitions and acceptance evidence. The following matrix is the review mapping; exact requirements remain REQ-01 v1.1.

| Requirement | Design | Planned evidence IDs | Status |
|---|---|---|---|
| REQ-01.01-01 | DD01, DD07 | P01 P05 P18 S01 S27 | Planned |
| REQ-01.01-02 | DD01, DD03 | P02 R03 R04 R24 | Planned |
| REQ-01.01-03 | DD01 | P01 P17 P18 | Planned |
| REQ-01.01-04 | DD01, DD04 | P03 F02 F03 S10 | Planned |
| REQ-01.02-01 | DD03 | R01 R02 R04 R24 | Planned |
| REQ-01.02-02 | DD03 | R05 R06 R07 R08 R19 | Planned |
| REQ-01.02-03 | DD03 | R09 R10 R20 | Planned |
| REQ-01.03-01 | DD03 | R01 R02 R17 | Planned |
| REQ-01.03-02 | DD03 | R05 R06 R07 R08 | Planned |
| REQ-01.03-03 | DD03, DD05 | R20 Q06 | Planned |
| REQ-01.04-01 | DD03 | R05 R10 R11 R15 | Planned |
| REQ-01.04-02 | DD03 | R09 R12 R13 R14 | Planned |
| REQ-01.04-03 | DD03, DD06 | R17 R21 T03 | Planned |
| REQ-01.04-04 | DD02, DD03 | A13 A14 A15 R15 R16 R23 S08 | Planned |
| REQ-01.04-05 | DD03 | R22 | Planned |
| REQ-01.05-01 | DD01, DD02, DD05 | P07 A01 A02 A03 A20 Q03 | Planned |
| REQ-01.05-02 | DD02, DD07 | S01 S02 A21 | Planned |
| REQ-01.05-03 | DD02 | A18 A19 A20 | Planned |
| REQ-01.06-01 | DD01, DD02 | P06 P07 A04 A05 | Planned |
| REQ-01.06-02 | DD02, DD05 | A04 Q03 Q15 | Planned |
| REQ-01.06-03 | DD02, DD05 | A05 A26 Q14 Q15 | Planned |
| REQ-01.07-01 | DD04 | F03 F10 F14 F15 F16 | Planned |
| REQ-01.07-02 | DD04 | F04 F07 F09 F10 F11 F12 F13 | Planned |
| REQ-01.07-03 | DD04 | F01 F22 F23 F25 F26 | Planned |
| REQ-01.07-04 | DD04 | F05 F06 F08 F19 F20 F21 | Planned |
| REQ-01.08-01 | DD02, DD04 | A07 A08 A09 F16 F17 Q23 | Planned |
| REQ-01.08-02 | DD02, DD07 | A06 A09 A10 A11 A12 S07 S09 | Planned |
| REQ-01.08-03 | DD02, DD07 | A13 A14 A15 S08 | Planned |
| REQ-01.08-04 | DD02 | A16 A17 A18 A19 F18 | Planned |
| REQ-01.08-05 | DD02, DD07 | A21 A22 A23 A24 A27 S21 S22 | Planned |
| REQ-01.09-01 | DD05, DD06 | Q01 Q24 T13 | Planned |
| REQ-01.09-02 | DD05, DD07 | Q02 Q03 Q04 S16 | Planned |
| REQ-01.09-03 | DD03, DD05, DD06 | Q05 Q06 Q15 T01 | Planned |
| REQ-01.09-04 | DD05 | Q07 Q09 Q12 Q13 S17 | Planned |
| REQ-01.09-05 | DD05, DD06 | Q13 Q21 T01 | Planned |
| REQ-01.10-01 | DD01, DD05 | P07 P08 Q05 Q08 Q16 Q18 | Planned |
| REQ-01.10-02 | DD05, DD06 | Q10 Q11 Q25 Q29 T07 T12 | Planned |
| REQ-01.10-03 | DD05, DD06 | Q17 Q19 Q20 T04 T10 T11 | Planned |
| REQ-01.10-04 | DD02, DD05 | A11 A26 Q14 Q15 | Planned |
| REQ-01.10-05 | DD05, DD07 | Q12 Q17 Q18 Q21 Q27 S18 S19 | Planned |
| REQ-01.11-01 | DD05, DD06 | T02 T04 T05 T06 T07 Q29 | Planned |
| REQ-01.11-02 | DD06, DD07 | T04 T30 Q26 S20 | Planned |
| REQ-01.12-01 | DD06, DD07 | T08 T09 T14 S11 S12 S14 | Planned |
| REQ-01.12-02 | DD06, DD07 | T09 T10 T12 T14 S13 S14 | Planned |
| REQ-01.12-03 | DD05, DD06 | Q24 T13 S15 | Planned |
| REQ-01.13-01 | Deferred — CR-01 | Deferred — no implementation or tests | Deferred |
| REQ-01.13-02 | Deferred — CR-01 | Deferred — no implementation or tests | Deferred |
| REQ-01.13-03 | Deferred — CR-01 | Deferred — no implementation or tests | Deferred |
| REQ-01.13-04 | Deferred — CR-01 | Deferred — no implementation or tests | Deferred |
| REQ-01.14-01 | DD05, DD07 | Q26 T30 S18 | Planned |
| REQ-01.14-02 | DD03, DD05, DD07 | R07 Q28 S05 S18 S19 S20 | Planned |
| REQ-01.14-03 | DD03, DD06, DD07 | R12 R13 R21 Q26 T31 S26 | Planned |
| REQ-01.15-01 | DD07 | S01 S02 S16 S17 | Planned |
| REQ-01.15-02 | DD03, DD04, DD07 | R06 R16 F24 S25 | Planned |
| REQ-01.16-01 | DD07 | S01 S02 S03 S04 | Planned |
| REQ-01.16-02 | DD03, DD04, DD07 | R11 R12 R18 F11 S05 S06 S07 | Planned |
| REQ-01.16-03 | DD01, DD06, DD07 | P15 T30 S11 S12 S20 | Planned |
| REQ-01.16-04 | DD01–07 | P17 Q02 Q14 T01 S02 S07 S14 S17 | Planned |
| REQ-01.17-01 | DD01, DD02, DD07 | P09 P10 P14 A27 Q27 S23 | Planned |
| REQ-01.17-02 | DD01, DD05, DD07 | P11 P12 P13 Q27 S24 | Planned |
| REQ-01.17-03 | DD05, DD07 | P16 Q09 Q10 Q29 S18 | Planned |
| REQ-01.18-01 | DD01–07 | P04 R24 F26 Q30 T30 S27 | Planned |
| REQ-01.18-02 | DD01–07 | P18 Q30 S27 plus consolidated ledger | Planned |
| REQ-01.18-03 | DD01–07 | P18 R22 F25 F26 Q29 Q30 T30 S23 S27 plus release gate | Planned |
| REQ-01.18-04 | DD01–08 | P18 Q30 S27 plus recorded stage approvals | Planned |

Verification inventory:
| Ledger | Active IDs | Active | Deferred |
|---|---|---:|---|
| DD-01 | P01–P18 | 18 | None |
| DD-02 | A01–A24, A26–A27 | 26 | A25 |
| DD-03 | R01–R24 | 24 | None |
| DD-04 | F01–F26 | 26 | None |
| DD-05 | Q01–Q21, Q23–Q30 | 29 | Q22 |
| DD-06 | T01–T14, T30–T31 | 16 | T15–T29 |
| DD-07 | S01–S27 | 27 | None |
| **Total** | **166 planned** | **166** | **17 deferred** |

No tests performed. One check may require multiple cases/fixtures and inherited regressions; counts are distinct ledger IDs, not a target for inflated assertion numbers. Keep exact IDs and record revision/environment, scenario/fixture, expected/observed result, evidence reference and disposition (not run/pass/fail/blocked/deferred). When a test is conditional, record qualification and applicability explicitly; absence of evidence is not pass. Use existing Forms4YT test suite intact and independent installed-theme regressions as relevant; prioritize representative unit/service and real-flow evidence over duplicative scripts. Tests must protect real data, deny outbound network in default development, and avoid using actual subscriber mail. Connected staging is separate approval.

## 6. Open issues and qualification register

| Item | Disposition | Gate and evidence |
|---|---|---|
| O01/O08 | Historical exact wording unavailable; prospective gate satisfied by explicit owner approval of section 3. | Preserve historic provenance exception, use this baseline; any newly discovered conflict requires controlled change review. |
| O02 | Manifest/style approved, native authoring route unqualified. | Prove qualified extension on private draft, save/reopen, validation and ordinary YOOtheme page unaffected. If unsupported, hold authoring and seek change, never use live-page workaround. |
| O03 | External reconciliation deferred with Mailchimp; local eligibility approved. | No external tests/code; local withdrawal/consent checks mandatory. |
| O04 | Platform/queue policies approved; actual versions, environment, bounded WP/SMTP calls and host capacity unqualified. | Pin exact supported runtime, WP mail effective route including hooks, independent SMTP/TLS/deadline and resource tests; failed route unavailable. |
| O05 | Consent/retention policy approved; controller/site notices, identity, privacy rights and deployment remain to qualify. | Before real enrollment/production controller confirms policy and exercises rights, suppression, backup/restore. Do not infer legal compliance. |
| O06 | Admin/capabilities/locale/security design approved; runtime/client matrix/staging not qualified. | Negative permission tests, capture security/redaction/recovery, actual representative client/browser evidence. |
| O07 | Separate additive Forms release not authorized. | Stable source/ZIP/version pinned; contract and backwards compatibility proof; exact approval before Forms modification; release independent of News. |

Additional entry gate: license audit of dependencies, versions/notices and distribution rights; keep GPLv3 decision; no bundling proprietary YOOtheme source. Verify repository documentation-only baseline, clean recoverable branch/main snapshot and exact source revisions. No credentials, account access, installation, tests on real site or implementation code in DD-08. Do not merge any draft PR automatically. Require separately reviewed plan and authorization. 

## 7. Approved development governance and milestone sequence

Use small increments with practical evidence. Plan first, authorize one milestone at a time (or a single explicitly bounded group), use versioned source and rollback point; no coding until IP-01 and first implementation authorization. Stop when design assumptions fail, identify actual blocker and seek minimal correction; preserve prior approved scope, update traceability and regress affected dependencies. No hardcoded site details, no duplicated ownership, no silent workaround/unsupported route, no speculative future feature. Verify actual user workflows, not only scripts. No connected tests or production data without explicit authorization. Main protected by explicit merge acceptance; stable release only after owner-approved candidate, trace/evidence review, documented limitations and recovery. No claims of deployed compatibility before evidence. 

The following is a planning sequence, not implementation authorization or an alternative to IP-01:
1. **Entry/qualification planning:** pin repositories/license/host and architecture baseline, finalize IP-01 with bounded milestones. Authorize isolated environment separately.
2. **Foundation and audience:** minimal plugin lifecycle, tested storage/permissions, local subscriber/list/consent/suppression. No sending. Demonstrate ordinary admin flows and data persistence.
3. **Native authoring and renderer:** qualify actual integration first; private draft and small supported element fixture to canonical HTML/text and preview. No sending. If gate fails, review design before expanding.
4. **Campaign and local queue:** immutable artifact/audience, scheduling, synthetic capture, stop/recovery and bounded classification; no real recipient.
5. **Direct routes:** WordPress and isolated SMTP separately, test evidence initially through controlled capture, actual nominated mailboxes only after staging authorization; site mail unchanged. Avoid overlong qualification scripts; use representative concrete verification.
6. **Optional YT Forms integration:** separate design-derived authorization, isolated additive candidate and independent release; prove normal contact forms unchanged. If not authorized, core News work remains valid, subscription integration cannot be claimed available.
7. **Integrated candidate:** security/rights/locales, operational limits, recovery, actual allowed client/host and test-mail matrix, regression, packaging/release docs. Separate owner release authorization; no live campaigns before ready/approved.

IP-01 may reorder independent qualification and development work to minimize wasted effort, without weakening dependencies, scope or gates. No commitment to schedule or version numbers for increments at this stage.

## 8. Exit recommendation and owner decision

The approved detailed designs and controlling prospective architecture now authorize preparation of IP-01 only. All open qualification gates above remain mandatory where applicable. Do not certify complete historical AR-01 reconciliation or implementation readiness. 

**Owner approval, 17 December 2026 (verbatim):** “I approve DD08-01 through DD08-08, including the consolidated direct-only version 1.0 scope, requirement and verification matrix, risk dispositions and development governance.

I explicitly adopt the consolidated architecture as the controlling baseline in place of the unavailable exact AR-01 text and authorize IP-01 — Implementation Plan only.

Do not write implementation code or modify Forms4YT.”

## 9. Controlling documentation index (verified source blobs)

| Document | Blob |
|---|---|
| architecture-draft.md (historical proposed) | cc5437743acf00806b35cf1afe0087a85b59cc05 |
| REQ-01 v1.1 | a2a04e4fde26f528dd1666aa42b3077d685f4824 |
| HLD-01 v1.0 | f00c559f634c2278bcda4da9289be6450e029338 |
| DD-01 v1.0 | 4b5bc2cca7836a1ac1bc83ba60182aae472e84f8 |
| DD-02 v1.0 | cc676838fc37c9d557bd3948e1b73672df6b7c73 |
| DD-03 v1.0 | 4a32b706471e0a36d33d8e5680f96c2aa6e95ed2 |
| DD-04 v1.0 | 2f5024b0f29afbb43772e803acb4dfc8087e6216 |
| DD-05 v1.0 | 00c776a27626f5946fc62814144fe11fff0f657a |
| DD-06 v1.0 | b41fe5d4305c5201ab49426d9a67d36708b68 |
| DD-07 v1.0 | DD-07 finalization commit d3a0ad925ef752160f148926ae8b05bff897e6c3 |
| CR-01 | deb3e123360646dcc03e1052506431e0793601e4 |
