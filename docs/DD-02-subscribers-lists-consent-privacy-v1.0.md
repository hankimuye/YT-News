# YT News — DD-02 Subscribers, Lists, Consent and Privacy

**Version:** 1.0 — owner approved  
**Date:** 17 December 2026  
**Authority:** REQ-01 v1.0; HLD-01 v1.0; DD-01 v1.0, commit `be743d90e051c05001ca5503c03c0b022c823063`. Owner approved DD01-01–09, then DD02-01–10 including policies and verification plan; DD-03 alone authorized.  
**Status:** Design only. No PHP, SQL, tests, installation, external provider calls, actual enrollment or messages.  
**Limitation:** Exact approved AR-01 N01–N18 and scope reconciliation O01/O08 remain pre-implementation blockers. No claim of complete traceability.

## 1. Scope and sources

Design the Audience service, local identity, list memberships, consent and suppression precedence, double opt-in, import, privacy controls, eligibility and provider synchronization boundaries. DD-03 will design rendering and unsubscribe placeholder integration; DD-04 the versioned Forms4YT action; DD-05 queue/dispatch fences; DD-06 actual transport/provider operations; DD-07 security, authorization matrix, locale and UI; DD-08 exact verification consolidation. No new marketing automations, behavioral tracking, general-purpose CRM, arbitrary custom subscriber fields or full preference centre are proposed.

Privacy design is informed by the [GDPR, Articles 5, 6, 7, 12, 15–21](https://eur-lex.europa.eu/eli/reg/2016/679/oj/eng/), the Dutch AP's [direct marketing guidance](https://autoriteitpersoonsgegevens.nl/nl/onderwerpen/internet-telefoon-tv-en-post/direct-marketing) and [right to object](https://autoriteitpersoonsgegevens.nl/themas/basis-avg/privacyrechten-avg/recht-van-bezwaar), and [ACM spam guidance](https://consument.acm.nl/veilig-online/hoe-voorkom-ik-spam). These inform data minimization, evidence of consent, withdrawal and rights workflows; they do not establish that installing a plugin makes a website legally compliant. The controller must approve purposes, legal basis, privacy text, retention, provider relationships and any further obligations for actual use. Proposed retention values below are product defaults, not statutory deadlines. Consent-first YT News scope is intentionally more restrictive than certain legally possible non-consent marketing scenarios.

Technical references: [RFC 5321 §2.4](https://www.rfc-editor.org/rfc/rfc5321.html) (domain vs local-part case semantics); [RFC 8058](https://www.rfc-editor.org/rfc/rfc8058.html) (one-click mail header protocol, HTTPS POST, DKIM requirements). These do not imply all configured providers support any feature.

## 2. Approved decisions

| ID | Proposed decision | Requirement trace |
|---|---|---|
| DD02-01 | One site-local canonical recipient identity, distinct from WordPress users; validate conservative mailbox syntax, preserve local-part case, canonicalize domain, flag case variants rather than silently merging or sending twice. | 05-01,06-02,16-02 |
| DD02-02 | Independently identified lists, versioned consent purposes and scoped immutable consent evidence; separate memberships from eligibility. | 05-02,06-01–03,08-01–02 |
| DD02-03 | Consent-first operation; verified double opt-in by default for new/re-subscription. No ordinary contact submission, implicit admin action, prechecked consent or import without evidence activates marketing. | 07-01–04,08-01–02,08-04 |
| DD02-04 | Confirm scoped intent with purpose-bound high-entropy single-use tokens, expiry, replay protection, dispatch isolation and bounded abuse controls; GET is read-only and intentional confirmation performs mutation. | 08-01–02,16-02–04,18-01 |
| DD02-05 | Support simple unsubscribe from the associated list(s) and unsubscribe-all for the entire YT News site; effective scoped/global suppression overrides every marketing eligibility route; no account or explanation required. | 04-04,08-03–04,10-04,13-03 |
| DD02-06 | Re-subscription requires new affirmative action plus fresh verified confirmation, after relevant suppression. Clear only explicitly authorized scope, never restore old memberships automatically; hard objections/complaints and uncertain provider status require controlled reconciliation. | 08-01–04,13-03 |
| DD02-07 | Validated staged imports with exact preview/count reconciliation, evidence provenance, idempotency and no automatic confirmation dispatch or reactivation. Explicit separately approved admission of verified legacy consent, with suppression checks. | 05-01–03,08-01–04 |
| DD02-08 | Privacy by design: minimum subscriber fields, purpose-limited evidence, verified export/rectification/erasure workflows, approved retention defaults and pseudonymous suppression marker only where justified. No tracking. | 05-02,08-05,14-03,16-01–04,17-01 |
| DD02-09 | Audience service alone owns consent and eligibility; immutable campaign recipient selection cannot grow after approval; local suppression checked just before handoff; remote suppression reconciled and unsafe launches blocked. | 06-02–03,09-03,10-01/04,13-02–03 |
| DD02-10 | Document application boundaries, atomic transitions, failure behavior, provider precedence and planned verification; no feature execution or external calls until specifically authorized. | 07-03,16-04,17-02,18-01–04 |

Trace notation uses REQ-01.<chapter>-<requirement>, inclusive ranges. All ten decision rows and 27 planned check rows are preserved verbatim from v0.1, owner approved. Proposed defaults in the original text are now approved design choices; remaining deferred qualifications and production controller review are not waived.

## 3. DD02-01 — Identity and canonicalization

A Subscriber identifies a mailbox on this WordPress site, not a WordPress user or a proven natural person. No global installation identity, no cross-site audience sharing, no mandatory user account. Store stable opaque local identifier, validated send address, canonical comparison key, creation/update timestamps and optional preferred language only when intentionally supplied or chosen from site defaults. Name, demographics, arbitrary custom profile fields, contact form content and IP address are not required subscriber fields in 1.0.

Identity rules:
- Trim surrounding input whitespace; reject controls, CR/LF, malformed syntax, multiple addresses, display-name wrappers, unsupported literals/quoted local parts and unsafe lengths. No silent lossy sanitization that turns invalid input into another address.
- Accept conventional ASCII local parts and qualification-tested internationalized domain names converted to canonical DNS A-labels. Preserve exact local-part spelling; lowercase canonical domain. SMTPUTF8/non-ASCII local-part support is explicitly deferred to provider qualification and controlled scope review; reject with actionable message rather than corrupting address.
- Do not strip plus tags or dots, assume provider alias rules, or use DNS/mailbox verification probes as identity authority. Confirmation demonstrates access to a mailbox at a point in time, not identity or ongoing ownership.
- Use binary/comparison semantics consistent with canonicalization for uniqueness. Case-only local-part variants are not automatically merged (may be distinct mailboxes). Maintain an additional collision-detection key; on case-only ambiguity do not send twice or bypass suppression. Quarantine affected new/changed ambiguous identities for explicit resolution with ownership/evidence review, no disclosure to public visitors. A later exact case match follows existing state; conservative matching of suppression variants blocks until resolved rather than silently clearing.
- Rectifying an address is not transfer of consent. Stop affected old-address delivery, verify the new mailbox with fresh scope-specific consent and confirmation, preserve required old-address suppression. Never auto-merge two subscribers or transfer another mailbox's evidence.
- Validate length and charset against the selected transports and qualified database index strategy. Reference design maximum conventional mailbox length 254 octets; use actual provider limits if stricter.

## 4. DD02-02 — Lists, consent purposes and logical records

| Record | Essential logical fields / relationships | Invariant |
|---|---|---|
| Subscriber | Stable ID, address, canonical identity, optional locale, lifecycle metadata | Unique exact canonical key; ambiguous variants blocked |
| Mailing list | Stable list ID, title, description, active/archive status, purpose version | Rename is not identity change; material purpose change needs fresh consent |
| Membership | Subscriber + list IDs, active/removed or pending association, timestamps | Unique pair; membership alone grants no permission |
| Consent purpose | List scope, versioned notice text/reference, controller/site context, language | Preserve reviewed version shown to visitor; material change does not silently expand permission |
| Consent event | Subscriber, list/purpose version, event type, UTC time, source/form or import reference, notice version, confirmation reference when applicable | Append recorded assertion/withdrawal with defined privacy lifecycle; do not overwrite consent history with mutable checkbox |
| Confirmation intent | Scoped ID, subscriber/address identity, purpose version, creation/expiry, token digest, generation and relevant suppression epoch, state | Bound to one action; superseded/expired/consumed intents cannot activate |
| Suppression | Address/identity, scope (specific list or site-wide), reason class, effective time, generation, reconciliation status | Overrides grants; may exist without active subscriber record; clearing requires explicit verified path |
| Suppression privacy marker | Keyed digest, scope, timestamp/reason category, key/canonicalization version, minimum reconciliation data | Not an anonymous identifier merely because hashed; access limited |
| Import session/row outcome | Batch identity, validated row fingerprint, proposed action, source/evidence reference and final classified outcome | Replays do not generate duplicate membership/consent or send confirmation |
| Privacy request | Restricted request identity, type, verification/decision/status and minimal audit evidence | No PII disclosed to unverified requester |
| Reconciliation request | Local scope, provider mapping reference, suppression generation, desired state and verified result | Does not itself send, clear consent or authorize provider launch |

Physical DDL deferred within implementation planning, but relational uniqueness on exact canonical subscriber, subscriber/list membership and request identity is required. Consent and suppression may be journaled as events with a transactionally consistent current projection. No mutable "subscribed = yes" alone may authorize delivery. Archive lists rather than silently deleting historical IDs; deletion/purge separately handles references and privacy. No list recreation with reused identity, no restoring suppressed contacts by list rename/delete/recreate.

Marketing eligibility for a selected set of lists requires: existing valid/canonical non-quarantined address, active listed membership, positive verified current-purpose consent for at least one selected list, no site-wide suppression, no list suppression for the qualifying scope, no unresolved conflicting provider status when that transport is selected. Deduplicate by stable recipient/canonical identity; preserve only the qualifying list origins in recipient snapshot. Unknown is ineligible. A scheduled snapshot can lose eligible recipients, not gain new ones. If all original qualifying scopes become invalid, exclude the recipient even if a different list later becomes eligible.

## 5. DD02-03/04 — Subscription and confirmation contract

### New subscription
1. An explicitly configured subscription entry supplies trusted list identity, validated mailbox, affirmative unchecked-by-default consent action and exact notice/purpose version; server-side validation/spam controls precede Audience. Never trust a browser-supplied list ID, proof boolean or ordinary contact submission. DD-04 specifies authorized versioned Forms4YT contract.
2. Audience validates site/list readiness and scope, normalizes address, checks suppression/collision and existing state. A new accepted request creates pending membership/intent and consent assertion, never marketing eligibility.
3. Create a distinct transactional confirmation notification request addressed to the nominated mailbox only; no promotional content or campaign recipient creation. This is separate from campaign dispatch and requires explicit production readiness and spam abuse controls. DD-05/06 design route and classified outcomes. During development capture/stub only.
4. Visitor opens safe GET landing page, then intentional confirmation action via POST. Link preview/security scanners cannot activate a subscription simply by GET. Verify current token, intended recipient/scope/purpose, generation, expiry, suppression fence. Atomically consume intent and record confirmation/grant, enable specific membership where allowed. Generic response prevents account/list enumeration. No auto sign-in.
5. Existing active membership: idempotent no duplicate grant or unnecessary confirmation. Pending repeat: honor rate limit; issue new intent only if eligible; invalidate previous intent when replaced. Unsubscribed/complaint/blocked state is not silently activated.

### Proposed verification controls / defaults

| Item | Proposed default |
|---|---|
| Confirmation expiry | 48 hours from issuance; configurable shorter within approved bounds, no indefinite pending token |
| Token | 256-bit cryptographically random opaque bearer; store only purpose-bound digest plus scope/expiry/generation metadata; raw token delivered only through approved notification |
| Reuse | Atomic single consumption; superseded, already consumed, wrong-scope, expired or tampered tokens cannot change state |
| Repeat-request throttling | At most one confirmation notification per normalized mailbox and scope per 15 minutes; maximum 3 per mailbox across scopes per rolling 24 hours; bounded site-wide/IP-risk controls qualified DD-04/DD-07 |
| Pending expiry cleanup | Expire intent at 48 hours; delete unnecessary unconfirmed contact data within 30 days unless independent lawful evidence/active membership/suppression requires retention |
| Logging | No raw verification tokens, full confirmation URLs, arbitrary form payloads or default persistent IP history; use minimized transient rate-limit information where needed |
| Endpoint | HTTPS; no cross-origin redirect, no external scripts/referrer leakage; scoped verification and safe generic result; DD-07 abuse and endpoint security review |

Thresholds are proposed product safeguards, not legal requirements. DD-05 must account for transactional outbox, suppression and ambiguity; fail closed if a pending confirmation cannot be safely dispatched. Confirmation tokens are revocable and cannot grant expanded purposes if notice/list changes. Concurrent unsubscribe/confirmation uses an atomic suppression generation check so an older pending intent cannot defeat newer withdrawal. Do not send confirmation mail to a suppressed mailbox except an intentional, allowed, newly requested resubscription flow under section 7.

## 6. DD02-05 — Unsubscribe and suppression

Two scopes:
- **This newsletter/list(s):** remove consent/eligibility for the qualifying list origin(s) associated with the actual message. If overlapping lists contributed to one deduplicated message, the action is clearly labelled and covers all contributing scopes, not unselected lists.
- **Unsubscribe from all:** site-wide marketing suppression across all YT News lists and delivery providers; revoke existing grants for future eligibility. No account, password, explanation, fee or obligatory questionnaire.

Both actions take effect upon validated intentional request and persist before success response; a repeated valid request reports success without harmful duplicate state. Unsubscribe-all is available alongside list-specific action (body and plain text as applicable). A generic link click GET opens a simple accessible landing page; intentional POST performs action without login. Link tokens contain no plaintext email/list personal data, are purpose- and scope-bound, hard to forge, non-promotional, safe to repeat and valid for reasonable ongoing access (not 48-hour confirmation expiry). Token retention and key rotation must preserve a practical unsubscribe route; if an old token cannot be resolved, supply a clear controller contact route or verified suppression mechanism without privacy leakage. An orphaned/deleted list must not block a global objection.

Optional standards-compliant native mail-client one-click header capability is proposed for qualified transports. RFC 8058 requires HTTPS POST without login/cookies and DKIM coverage of the relevant headers; do not advertise it unless provider capability and actual authentication are qualified. DD-03/06 govern artifact, scope mapping and transport headers. Do not claim provider compatibility. Regardless of header capability, human-readable unsubscribe links are required in HTML/plain text. No automatic unsubscribe by link-preview GET, no forced marketing sign-in. Unsubscribe response contains no marketing.

Suppression reasons distinguish subscriber list withdrawal, site-wide withdrawal/objection, confirmed complaint, verified invalid/hard-bounce address, admin protective hold and privacy erasure marker. Severity and provenance preserved. DD-06 qualifies provider evidence; a transient bounce alone cannot be treated as permanent. Administrative hold release cannot clear independent consent withdrawal. A suppression marker applies even if corresponding active subscriber is absent. New signup/import, account changes, list rename, provider switch or restore cannot clear it implicitly.

A local unsubscribe is immediate within controlled local state, not a promise of recall for already accepted or in-flight messages. Pending work must recheck suppression immediately before handoff. Provider-specific sync may be delayed; unsafe affected launches must block until reconciled.

## 7. DD02-06/07 — Resubscription and imports

### Resubscription

For ordinary voluntary prior scoped unsubscribe, require a new explicit subscriber-initiated purpose-specific request with notice and fresh confirmation after the suppression generation. No admin toggle to reinstate consent, no imported active status reopening. A site-wide withdrawal requires explicit acknowledgement that the person is choosing to resume only the newly selected list(s); successful verification may lift ordinary site-wide marketing suppression for that new scope, but all other prior grants remain revoked. Retain withdrawal evidence. Hard complaint, confirmed objection or unresolved provider restriction is not automatically released by form; a controlled, verified subscriber-initiated request and controller/provider review is necessary before any allowed new consent; where review cannot establish permission, stay blocked. No outbound confirmation to complaint/hold state by default. DD-06 resolves exact remote suppression capability and conflict policy.

### CSV import contract

Authorized admin initiates import; default columns address and target list(s) chosen/configured by admin. Source metadata and documented evidence may be supplied. Import must validate, deduplicate, preview counts and classify rows (valid new, existing unchanged, invalid, ambiguous, missing proof, suppressed/blocked). Never use a CSV formula or executable field; safe handling of uploaded data, size/row limits and spreadsheet-safe export DD-07. No arbitrary public uploads.

- Default import is staged and non-eligible without verified consent evidence; no confirmation notification merely because an address was imported. Do not retain raw imported lists unnecessarily; allow review/cleanup of staging.
- Optional documented legacy consent admission is an explicitly reviewed administrator operation, not a general single-opt-in bypass. In-scope evidence must identify current purpose/scope, source, time and substantiated verification; generic checkbox, provider active flag, bare list, purchased data, or matching email alone is insufficient. If verification cannot be established, leave ineligible. Controller attestation and evidence reference required, separately visible as imported provenance, not fabricated local confirmation.
- Validate permissions, current list identity/purpose, effective suppression and collision again on commit. Repeated batch and overlapping lists are idempotent. Imports cannot clear any suppression. Report skipped/rejected rows with non-sensitive reasons and reconciled totals; no silent activation or mass confirmation send. DD-07 specifies administrative review mechanism and file handling.
- Deletion of a list archives identity and invalidates affected pending/active eligibility. Keep only necessary historical relation under policy. An export is read-only, scoped; no full consent tokens or secrets in file.

## 8. DD02-08 — Privacy, retention and rights workflows

Controller must set and document purpose, notice wording, evidence requirements, data retention and actual provider obligations before production. Optional fields require justification. Proposed minimum retention policy:

| Data category | Proposed policy / default |
|---|---|
| Active subscribers and consent | Retain needed address, membership and evidence while validly subscribed; review stale records and changed purposes, no silent expansion |
| Pending intent | 48-hour validity; remove expired secret digest after no longer needed, unnecessary unconfirmed profile within 30 days |
| Import raw file/staging | Discard raw upload after validated processing or cancellation; failed/staged records automatically expire within 7 days unless explicit reviewed extension |
| Identifiable operational delivery diagnostics | 90 days default; aggregate nonidentifying counts afterwards where useful; DD-05/07 ensure still-open uncertain/recovery items remain minimally retained and not replayed |
| Ended consent/withdrawal evidence | Proposed review ceiling of 24 months after end, shorter where purpose no longer warrants; longer only documented legal/operational necessity or specific hold. Do not interpret ceiling as statutory period. |
| Suppression marker | Retain minimum scoped pseudonymous marker only while demonstrably needed to honor withdrawal and prevent re-import/restore; annual necessity review, never automatic expiry that silently permits marketing; explicit controller decision on justified retention or removal, subject to erasure obligations |
| Privacy request evidence | Restricted minimal verification/outcome evidence, 12-month proposed review ceiling; justified legal holds separately documented |
| Backups | Separate controller schedule, proposed 30-day rolling operational backups; protected access; restore quarantine and reapply known erasures/suppression; old backups not used as live audience |

Retention policy must be configurable within validated safe bounds, reviewed before production, enforced by bounded cleanup jobs with failure/status reporting. No destructive purge merely because ordinary boot occurs. Privacy/legal holds narrowly scoped; no indefinite default retention of complete profiles. Purge changes require audit without reproducing personal data.

**Suppression after erasure:** propose keyed HMAC over canonical address and scope with dedicated purpose-specific secret/key version, so re-import can be checked without retaining plaintext address where not necessary. Not an anonymous value; dictionary exposure and key compromise matter. Restrict key access; no export of secret, raw address or public check endpoint. Handle key rotation (candidate keys retained only for approved required matching/reconciliation); do not silently lose ability to honor outstanding suppression. If key missing or restored state uncertain, inhibit affected sending/import activation until reviewed. DD-06/07 must qualify key custody and provider-side retention/erasure separately. The controller must establish lawful necessity for any retained marker, including requests to erase it; if retention not justified, remove it and ensure restored/imported records cannot reactivate without fresh valid evidence. Do not promise universal irreversible anonymity or indefinite lawful retention.

**Rights workflow:** through authorized controller request management; verify identity proportionately and avoid revealing existence publicly. Produce readable, scoped export (subscriber fields, list/purpose/consent status and retained relevant events, campaign/delivery-related data where attributable, provider identification as applicable) via secure expiring retrieval. WordPress integration with privacy tools to be qualified DD-07; also support visitors without WordPress account. Correct inaccurate data without fabricating past consent; address changes require new verification. Withdrawal is distinct from full erasure, both available. Erasure first blocks sending, invalidates pending requests, removes unnecessary identifying fields and references, reconciles applicable provider deletion/suppression and backup restoration obligations; preserve approved necessary minimal records only, with reason. Historical campaign aggregate and immutable content can remain where truly nonidentifying; pseudonymized IDs still personal if linkable. Snapshot recipient/job personal data may be redacted under controlled audit policy without falsifying historical totals or replay. Open privacy requests, data conflicts and failed external deletion reported and blocked as appropriate; no false complete status.

## 9. DD02-09 — Cross-component boundaries and atomicity

Audience owns private storage operations and publishes only narrow commands/read views:
- request/confirm scoped subscription; withdraw scope/all; authorize reviewed resubscription; archive list; import preview and commit; search/status; privacy export/rectification/erasure; receive verified external suppression evidence; calculate eligibility and current suppression generation.
- Campaign receives eligible stable IDs/addresses/qualifying origins and count for explicit selection/approval; no unrestricted audience mutation or copying arbitrary form payload. Freeze approved recipient identities, not mutable global list query. DD-05 defines transactional staging and count consistency.
- Worker rechecks approved scope, latest suppression generation, consent purpose, existing membership, canonical ambiguity and selected provider readiness at send handoff; exclude stale/newly suppressed entries. Independent lifecycle inhibit still applies. Never hold DB transaction across network.
- Mailchimp provider-managed delivery uses local audience eligibility as authorization boundary (H04), not passive trust in provider active flag. Only synchronized explicitly selected eligible addresses allowed; provider-originated unsubscribe/complaint applies conservative local suppression when authenticated and mapped; unknown mapping, freshness failure or inconsistent scope blocks affected launch. No unauthenticated callback, exported list or provider "subscribed" value may grant consent. Local suppression wins over active provider status; genuine new verified consent still requires reviewed reconciliation before external sending. Provider audience ownership/selection technical detail remains DD-06; if cannot enforce scope/eligibility, block that integration rather than expanding target.
- Confirmation intent creation, relevant state transitions, suppression generation, grant update, import-row commitment and privacy inhibit require atomic local operations or durable staged processes with no observable partial eligibility. Unique constraints plus compare-and-set conditions protect concurrent duplicate requests. Every unsafe partial failure remains non-eligible; never rollback suppression because a provider is unavailable.

Do not implement any public endpoint, upload, external calls or database DDL in this stage. Field schemas are logical and will be consolidated with other owners.

## 10. DD02-10 — Planned verification ledger

No assertions have been executed. A01–A27 below are proposed future acceptance checks; incorporate into DD-08 trace. Fixtures use synthetic addresses, isolated clock and capture transport only.

| ID | Scenario and acceptance |
|---|---|
| A01 | Equivalent whitespace/domain case inputs resolve one identity; no duplicate recipient. |
| A02 | Local-part case-only collision not merged silently or dispatched twice; suppression variants fail closed. |
| A03 | Invalid/control/multiple/unsupported EAI address rejected without affected state; qualified IDN domain normalized safely. |
| A04 | Same subscriber on two lists with overlapping selection results in one recipient and correct contributing origins. |
| A05 | List rename/archive and new list creation cannot grant consent or erase suppression/historical evidence. |
| A06 | Material notice/purpose change invalidates old authorization for expanded scope. |
| A07 | Unchecked/missing consent, spam failure, forged list ID and ordinary contact submission create no marketing grant. |
| A08 | New explicit request creates pending state only, one separately captured confirmation request. |
| A09 | Valid scoped POST confirmation enables only intended list/purpose; GET is nonmutating. |
| A10 | Expired/tampered/wrong-purpose/replayed/superseded token cannot activate. |
| A11 | Concurrent confirmation and withdrawal preserve latest suppression; stale intent blocked. |
| A12 | Repeated pending submissions respect proposed cooldown and rolling limit; active subscription repeat is idempotent. |
| A13 | List(s) unsubscribe affects exactly contributing scope; distinct other valid list remains unchanged. |
| A14 | Global unsubscribe disables all lists including future import, and repeated request is safe. |
| A15 | Invalid unsubscribe token leaks no identity; legitimate visitor has accessible alternative route; signed/qualified one-click protocol tested only when supported. |
| A16 | New verified scoped resubscription after ordinary withdrawal activates only intended scope; old grants remain revoked. |
| A17 | Complaint/objection/admin hold or unresolved remote state cannot be bypassed by enrollment/import/provider switch. |
| A18 | Mixed CSV rows preview and commit totals reconcile; rejected/ambiguous/suppressed rows not eligible and zero implicit confirmation mail. |
| A19 | Authorized verified legacy admission evidence distinguished from local confirmation; missing/unverified scope stays ineligible. |
| A20 | Concurrent/repeated import, membership and requests create no duplicate records or unauthorized grant. |
| A21 | Privacy export identity verification and authorized scoping; no token, credential or unrelated subscriber leakage. |
| A22 | Address rectification does not transfer consent, prevents old address delivery and requires fresh verification. |
| A23 | Erasure removes unnecessary identifying data, inhibits pending work, retains only approved necessary marker/evidence; counts preserved without replay. |
| A24 | Retention jobs handle expiry, hold, cleanup failure, key risk and annual suppression review without implicit reactivation. |
| A25 | Local/remote suppression conflict, stale sync, unmapped provider state or unauthenticated event blocks affected launch; no local consent grant from remote flag. |
| A26 | Snapshot recipients can only decrease; withdraw after approval/before transport prevents affected handoff. |
| A27 | Restore after withdrawal/erasure and stale job state uses quarantine, current reconciliation and no unintended messages. |

Primary coverage: REQ-01.04-04, 05-01–03, 06-01–03, 07-01–04, 08-01–05, 09-03, 10-04, 13-02–03, 14-03, 16-01–04, 17-01–02, 18-01–04. Deferred dependency and transport tests are not claimed as completed via DD-02.

## 11. Exit gate and remaining matters

- DD02-01–DD02-10, policies and verification plan owner approved; independent production qualification remains pending.
- O03: local authorization and scoped/global suppression policy proposed here; exact external audience mapping, sync direction/freshness and provider feasibility DD-06.
- O05: proposed consent, resubscription, retention and export/erasure policy here; controller production legal/policy review, admin UI, provider reconciliation and secrets qualification remain mandatory.
- O01/O08 unresolved AR-01 provenance and scope; reconcile before implementation authorization. No automatic next-stage implementation.
- DD-03 alone authorized by explicit owner acceptance; DD-04–08 remain locked.

**Approval record (17 December 2026):** “I approve DD02-01 through DD02-10, including the proposed policies and verification plan. Finalize DD-02 v1.0 and authorize DD-03 — YOOtheme Authoring and Email Rendering only. Do not write implementation code.” Original blob `c2e2da15e10f63fd9d79a807857c2a4f46c930ed`, commit `b38d01bcca4c8889e24f089ff0055c297a5354b0`. DD-03 only; no implementation or live tests authorized.

No implementation, test execution, actual enrollment or mail sending has occurred.
