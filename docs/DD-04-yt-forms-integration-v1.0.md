# YT News — DD-04 YT Forms Integration

**Version:** 1.0 — owner approved  
**Date:** 17 December 2026  
**Authority:** REQ-01 v1.0; HLD-01 v1.0; DD-01–03 v1.0; DD-03 commit `180d4e12b96961f170698cb7d1686ff07e3ae1f1`. Owner approved DD04-01–10, integration contract and verification plan; DD-05 only authorized.  
**Status:** Design only. No PHP, JavaScript, SQL, tests, changes to Forms4YT, connected WordPress tests, provider calls, actual enrollment or sending.  
**Limitation:** Exact approved AR-01 N01–N18 and v1.0 scope reconciliation O01/O08 remain pre-implementation blockers. No claim that an integration API is already available in Forms4YT 1.0.0.

## 1. Scope and source inspection

Design an additive, versioned server-side subscription contract between independent WordPress plugins; explicit form mapping and visitor consent; capability negotiation, current configuration validation, submission action order, failure/partial outcome, replay and privacy, standalone and integration qualification. YT News owns all subscriber, grant, suppression, confirmation intent and delivery state under DD-02. YT Forms owns its builder and existing contact submission pipeline, including validation, conditional fields, spam checks, notification/storage/redirect actions.

Source inspected read-only, with stable commit identified as [Forms4YT release 1.0.0, 232ce14d58370fa97695c1e40e826385204d0f2c](https://github.com/hankimuye/Forms4YT/commit/232ce14d58370fa97695c1e40e826385204d0f2c), 17 December 2026. Relevant source blobs fetched at that revision and confirmed:

| Source at stable revision | Blob SHA | Observed behavior |
|---|---|---|
| [forms.php](https://github.com/hankimuye/Forms4YT/blob/232ce14d58370fa97695c1e40e826385204d0f2c/yt-forms/includes/forms.php) | 7d52ff54f71a16b511736180b26b652c65d8ae11 | Generates positional field IDs (f1, f2...), validates schema, conditioned visibility, uploads and values; maps first valid email to reply-to; validates checkboxes accepting affirmative raw value 1; returns validated values/body/reply. Submit path validates request, token, spam challenge, fields and applicable rate limits before actions. |
| [actions.php](https://github.com/hankimuye/Forms4YT/blob/232ce14d58370fa97695c1e40e826385204d0f2c/yt-forms/includes/actions.php) | ad749aa0f6b6fd7caa0e5ac8633b2f92837ddca1 | Fixed built-in actions; storage optional; always attempts owner notification; existing visitor confirmation sent after owner mail success; reports delivery/storage/partial/sent plus success redirect. No general subscription interface in this pipeline. |
| [contact.php](https://github.com/hankimuye/Forms4YT/blob/232ce14d58370fa97695c1e40e826385204d0f2c/yt-forms/includes/contact.php) | 0221f01c469e2168f053914be96e9a0f26abf689 | AES-GCM protected configured form token (v1), expiry seven days, configuration validation; ordinary contact and configurable form paths separated. Token expiry alone is not instant revocation of a changed subscription binding. |
| [module.php](https://github.com/hankimuye/Forms4YT/blob/232ce14d58370fa97695c1e40e826385204d0f2c/yt-forms/module.php) | 11aec439942c7ac2ca60e8d73cd9181972d3e9e4 | Registers existing ytf_contact, ytf_form and ytf_field builder types. |
| [release record](https://github.com/hankimuye/Forms4YT/blob/232ce14d58370fa97695c1e40e826385204d0f2c/docs/release-1.0.md) | Release documentation | WordPress 6.1/PHP 7.4 minimum with OpenSSL AES-256-GCM; YOOtheme 5.0.58 floor, 5.0.59 source-reviewed; no upper gate. Existing confirmation is **not mailbox verification**; rate limits best effort. Tests used stubs/actual theme classes and owner development checks, not independent exhaustive live verification. |

Therefore a hook that simply accepts all successful form submissions, owner-mail result or reply-to fields is insufficient. New action must be explicit, validate authoritative binding against currently saved form configuration, produce independent subscription outcomes and never rely on visitor-supplied list ID, arbitrary callback or human-readable checkbox value.

## 2. Approved decisions

| ID | Proposed decision | Requirement trace |
|---|---|---|
| DD04-01 | Two independent plugins; propose additive YT Forms 1.1.0 release with versioned subscription interface v1, separately reviewed/authorized in Forms4YT repo; preserve existing 1.0.0 tag, source and ZIP. No forced update or hard dependency for either plugin. | 01-04,07-01/03; H01,H05 |
| DD04-02 | Narrow purpose-specific in-process contract, positive version/capability negotiation, no public subscription RPC from arbitrary forms, no broad callback framework or direct shared table access. | 07-01/04,16-01/04; H05,H09 |
| DD04-03 | Add subscription-capable form variant/preset using existing YT Forms field editor; explicit Subscribe action and fixed administrator-selected list, independent mapped email and affirmative checkbox. Subscription-only mode avoids mandatory owner email; optional contact-plus-opt-in mode explicitly enabled. | 07-01–04,08-01–02; H05 |
| DD04-04 | Server-owned stable form instance and binding revision; secure versioned token bound to current authorized saved configuration and consent notice; reject stale/reordered/copied/tampered or revoked binding, no trust in positional ID alone. | 07-02,08-02,16-01–04; H05,H09 |
| DD04-05 | Invoke subscription only after current validation, spam, rate and applicable upload checks; minimal typed data projection; explicit independent action ordering and idempotent request handling. | 05-01,07-01/04,08-01–02/04; H04,H05 |
| DD04-06 | YT News owns pending/verified consent, temporary confirmation intent and transaction outcome; existing YT Forms confirmation email is unrelated and cannot confirm the newsletter. No automatic marketing send or provider call from form. | 08-01–04,09-01,18-01; H04,H05 |
| DD04-07 | Versioned independent result codes, generic visitor feedback, safe mixed-mode partial outcomes and retry behavior; no redirect or success claim masking unsuccessful subscription-only processing. | 07-01,08-01/02,14-02,16-04; H05,H10 |
| DD04-08 | Privacy and scope protection: send only mapped email/explicit consent/context, never complete contact body, file or storage record; locale, accessibility, abuse controls and restricted diagnostics. | 07-02/04,08-05,15-02,16-01–04; H05,H09 |
| DD04-09 | Degrade safely on absence, mismatch, downgrade, retired action or unavailable list; existing ordinary forms remain usable; separate release, migration and compatibility qualification. | 01-02/04,07-03,17-01–02; H01,H11 |
| DD04-10 | Regress all stable YT Forms behaviors and qualify cross-plugin positive, negative, concurrency and recovery paths using stubs/capture and separately approved practical verification. No code or product changes yet. | 07-03,18-01–04; H11,H12 |

Trace notation uses REQ-01.<chapter>-<requirement>, inclusive ranges. All ten design decision rows and 26 planned check rows preserved verbatim from v0.1 and approved. Version 1.1.0 and interface v1 are approved proposed identifiers, not existing releases; neither is authorized for implementation or release.

## 3. DD04-01/02 — Ownership and capability negotiation

| Party | Owns | Must not do |
|---|---|---|
| YT Forms | Existing form structure, validated fields/visibility, builder workflow, binding identity and versioned token, request origin and spam/rate checks, ordinary actions and visitor presentation | Own subscriber state, mint News confirmation tokens, query News tables, send campaigns, infer consent from contact data |
| YT News | List availability, purpose/notice versions, subscriber identity, consent evidence, suppression, confirmation/re-subscription intent, transactional receipt, delivery readiness | Run ordinary Form actions, consume entire submission, infer opt-in without current validated binding, change Forms release |
| Narrow bridge | Capability metadata, authorized list/notice projection, validated binding verification and minimal enrollment request/result | Generic third-party callback mechanisms, REST endpoint accepting arbitrary enrollments, credentials or provider routing |
| WordPress/YOOtheme | Platform, existing editor and authorized configuration surface | Authority for consent solely because page exists or request reaches admin/ajax |

Propose interface major version 1 for explicit Subscribe action; product/plugin versions independent. Use a single narrow server-side capability discovery and callable service through qualified WordPress/plugin integration, not broad event payload. Contract includes version and capability identifier, supported input/result schema and readiness state. Validate identity/capability, contract major version, required methods and compatible semantics at runtime; unknown fields/extensions are not automatically accepted as authority. A later major requires new qualification and approval. No arbitrary callable names supplied by form layout or visitor.

Either plugin may load first. Register/discover after required components ready; no fatal errors on missing libraries, optional plugin inactive or incompatible. YT Forms retains its 6.1/7.4 minimum and YOOtheme 5.0.58 gate; bridge only active when both meet YT News's approved modern platform baseline. No API invocation or enrollment merely from discovery, activation, preview or rendering. Contract is an internal trust boundary among installed PHP plugins, not proof against already-compromised server plugins. Never expose a public endpoint that accepts bridge commands or trust a client-supplied "validated" claim.

## 4. DD04-03 — Authoring and explicit configuration

Within real YOOtheme editor and existing YT Forms library, offer an additive **Newsletter Subscription** form preset/variant using existing familiar field builder. New variant uses distinguishable builder type and token schema (exact identifier deferred to qualification) so older stable versions do not silently interpret it as ordinary contact form. No replacement of published form types, no automatic conversion. An explicit copy/convert existing draft operation may be qualified, but creates separate new binding and remains disabled until verified; never silently enroll when editing existing contact layout.

### Proposed modes

| Mode | Required fields / behavior |
|---|---|
| Subscription only (default of new preset) | One unconditional required email field and one unconditional required unchecked-by-default consent checkbox; single configured list. Optional heading/description. Owner notification off by default; no ordinary visitor confirmation, attachments or submission storage enabled by default. Successful request creates pending News intent, not ordinary owner email. |
| Contact plus optional newsletter opt-in (explicit new variant mode) | Preserve selected ordinary contact actions, including existing owner mail/storage behavior. One unconditional required mapped email and one unconditional optional unchecked consent checkbox; only affirmative checked invokes Subscribe. Unchecked still submits ordinary contact action. Optional unrelated fields and uploads allowed only after existing validation; none sent to News. |
| Existing ordinary form/contact | Existing behavior unchanged; no Subscribe action, no enrollment from general consent checkbox, matching email, notification or storage. |

One bound list per new action in 1.0; multiple independent subscription forms may target different lists. No visitor-controlled list IDs, dynamic target list, arbitrary consent mapping, or combined opt-in to unrelated purposes. Multiple email fields may exist only with explicit mapping to a valid required unconditional email field; never use first valid reply-to as enrollment target. Consent field must be real affirmative checkbox, not free text, hidden/conditional field, prechecked input or general privacy acknowledgment. The newsletter notice must accurately state that chosen list/purpose and confirmation requirement; if mixed contact, separate and optional consent so contact purpose is not conditioned on marketing agreement. No marketing-only notice inferred from an arbitrary checkbox label.

### Configuration projection
Proposed editor controls: enable Subscribe action, choose list from authorized current News list catalog, choose email field, choose consent checkbox, view exact list purpose/version and approved notice text/locale, preview clear labels, choose mode/ordinary mail settings, save and validate. New list creation belongs to YT News administration, not form submission. List catalog is admin-only and filtered to configured site; reveal no subscriber counts, recipients, tokens, provider API keys or suppression details to visitor or unauthenticated routes. Display appropriate public purpose/notice within form from server-selected version. Existing form confirmation feature documented as ordinary message, not double opt-in. The dedicated preset must not generate a dummy administrator email recipient just to satisfy legacy config validation; only new variant has mode-aware validation. Legacy required owner recipient and action behavior remain unchanged.

## 5. DD04-04 — Authoritative binding and stale-token contract

### Source-specific risk
Existing Forms positional IDs (f1, f2...) change on reorder/deletion. Its seven-day protected token can authenticate an earlier config but does not prove that the configured action/list is still authorized after editing or revocation. Secret signing alone is insufficient. Existing old contact/forms token semantics must remain compatible.

New subscription-capable variant requires durable server-owned form-instance identity, current binding revision and current saved context. Authoritative binding includes site ID, source document/layout instance identity, variant/mode, action ID, configured list stable ID, mapped field identity/type/required/conditional status, expected consent notice and purpose version/locale, field schema fingerprint, revision and enabled state. Actual YOOtheme authoring/save/publication integration and persistent registry must be qualified; no public form UID or editor label acts as sole authority. Provide a server-derived opaque binding handle; exact field persistence, source instance mapping and hooks deferred to implementation planning after capability qualification.

- Use stable generated field IDs for new variant if qualified; otherwise bind explicit positional ID plus schema fingerprint to immutable revision, detect reorder/relabel/duplicate/deletion/type/condition changes and invalidate action until remapped. Never guess based on label/email order. Copy form creates new instance and disabled binding requiring explicit reauthorization. Reuse/duplicate instance IDs fail closed; global templates/dynamic layout contexts need qualified instance identity or remain unsupported for subscription.
- Authoritative binding created/changed only by authorized saved configuration, not render-time visitor mutation. Disable/delete/list archive/notice-purpose change revokes old binding immediately at server verification. Effectively enforce current revision against current saved form and list purpose; if registry and current document cannot be reconciled, no subscription. Save/cancel semantics DD-03 precedent where relevant; builder preview cannot create binding or send.
- New variant token format/version distinguishes it from legacy v1; binds site, current binding handle/revision, configured mappings and schema, expiry and protected request context. Qualify against existing AES-GCM mechanisms without weakening old tokens; use version/purpose separation, exact schemas, size limits. Legacy stable must reject new tokens rather than downgrade action to ordinary mail. Actual encryption/key details qualified with Forms security review. Token is reusable configuration authorization, not evidence that consent was checked and not News confirmation token.
- Cache stale HTML/old token: reject new subscription action until fresh rendering/current configuration; safe visitor guidance "reload and try again". No automatic execution of previously valid old list/notice. Form action cannot use admin-preview token, cross-site cloned/stolen binding or draft-only configuration. Cache purge guidance on change; no reliance on cache invalidation for security.
- Token downgrade, retired interface, plugin inactive or lost mapping cannot fall back to ordinary contact behavior for a subscription-only form. The new form variant should be deliberately unknown to stable old release; qualify downgrade behavior and advise disabling affected forms before downgrade. If actual YOOtheme context cannot guarantee distinct type/current binding, stop and request redesign.

## 6. DD04-05/06 — Submission pipeline and contract payload

Logical order for new variant:

1. Verify actual request context and protected new-variant token. Resolve current server-owned binding/version and configured source; verify variant eligibility, list readiness/purpose/notice and current schema. Existing legacy submissions use unchanged route/pipeline (new variant gets distinct protected recognition).
2. Existing YT Forms checks: origin/request validation, allowed field map, honeypot, configured spam challenge (including selected Turnstile only in approved staging), conditional visibility, type/required/size and upload checks where applicable, rate controls. No action may run due to a merely rendered element, visitor field named subscription, forged hidden field or failed validation. For subscription-only initial mode, no file input. Mixed mode retains existing file safeguards; do not pass attachments to News.
3. Derive email from exact configured **validated** required field; derive affirmative boolean from validated raw checkbox state, not localized string Yes/No, template expansion, label or reply-to. If mixed optional checkbox unchecked, skip Subscribe while ordinary actions continue. If standalone required consent missing, validation fails and no action.
4. Verify current action binding again immediately before subscription command; enforce separate News readiness, DD-02 authority, normalization, consent purpose, existing suppression/complaint/collision and confirmation limits. If validated source unknown/stale, fail closed. Only bounded minimal request enters News.
5. News atomically records idempotent pending/eligibility outcome and distinct transactional confirmation intent when allowed. It may acknowledge durable pending request, not promise that confirmation is sent or subscriber is active. No actual provider call from Forms; later queue contracts DD-05/06.
6. In mixed mode, ordinary actions remain independently governed by existing Forms behavior; subscription action result and ordinary action result are distinct. No automatic rollback of already durable consent intent because contact mail failed; no automatic retry of contact mail because subscription result failed. Use the independent result model below. No subscription call after invalid submission or failed required spam/upload validation.

### Minimal logical v1 payload

| Field | Authority / constraint |
|---|---|
| Contract version/capability | Qualified in-process bridge, not visitor input |
| Site + current form binding identity/revision/action ID | Server-owned authoring/current context and current protected token |
| Selected list ID, purpose version, notice reference/locale | Resolved and verified current approved binding/News purpose |
| Validated mailbox | Exactly mapped field, validated by Forms and revalidated/canonicalized by News |
| Explicit affirmative consent assertion | Derived from typed validated checkbox state; false means no subscription call |
| Request identity and source context | Server-issued/validated scoped request correlation, no arbitrary external callback or public API token |

No visited page URL with PII query, whole form schema/body, name/message, first reply address, uploads, stored submission ID/payload, token, spam challenge answer, raw IP or provider credentials forwarded. News records event time and own evidence, not client time. Optional admin diagnostics use opaque correlation ID and non-sensitive result. Provenance of current form notice/action recorded under DD-02 retention. Actual field names/types and error representation frozen in implementation contract later; no API code authored.

### Idempotency and abuse
Request identity bound to validated source/binding and logical subscription intent, not unconditional client UUID or form token shared by cached page visitors. Same request with changed email/scope is conflict, not replay. Retries after ambiguous local completion reconcile through News receipt; unique canonical subscriber/list and pending intent constraints guard parallel/repeated submissions. A new valid voluntary request can be subject to DD-02 cooldown (15 min, max 3 per mailbox per rolling 24h) rather than generate unlimited confirmation notifications. Forms existing rate limit is best effort; News independently enforces durable scoped admission and abuse checks; don't rely on client widget or generic form success. Raw token/nonce and personal values never logged. Stage pending and notification intent atomically or unpublished staged equivalent; if no durable record, no successful subscription claim. If News cannot establish whether request committed, report uncertainty, do not auto-repeat side effect. Request/result retention follows DD-02 privacy/operational review.

## 7. DD04-07 — Outcome, mixed mode and recovery

### Normalized action outcomes (logical names; implementation strings deferred)

| Internal result | Meaning | Visitor-safe behavior |
|---|---|---|
| Accepted pending | News durably accepted verified request for pending intent; notification queued/subject to readiness, not promised sent | Generic "If your request is eligible, follow the confirmation instructions." No active claim |
| Existing/no action needed | Existing pending/active or duplicate request handled safely | Same generic acknowledgement; do not disclose membership |
| Restricted/ineligible | Suppressed, collision, rate/complaint or other current eligibility restriction | Same generic safe acknowledgement where appropriate; no enrollment, non-enumerating operational status |
| Skipped by choice | Optional consent unchecked | Ordinary submission outcome only; no subscription request |
| Binding invalid/stale or integration unavailable | Action cannot be executed or verified | Generic action not available/reload guidance; admin diagnostic without membership disclosure |
| Retryable local failure | Confirmed no durable action; explicit later attempt only under rate limits | Generic problem, no success or automatic retry |
| Uncertain local completion | Cannot establish commit status | Do not say successful or auto-repeat. Reconcile receipt; safe request help/retry path |
| Invalid request | Invalid validation/spam/security input | Existing Forms error behavior; no subscription or ordinary action on invalid request |

Subscription-only: legacy owner-mail result not required; no owner mail, storage, generic confirmation or redirect automatically enabled. Success message must not imply active subscription or actual delivered confirmation; no success redirect hiding failure. Safe user feedback remains accessible and translated. A separately configured qualified redirect may occur only under documented safe result policy; no personal values in URL. Keep mixed-result UI honest: use separate contact-submission and subscription feedback. If ordinary mail failed after pending intent accepted, report ordinary failure and generic independent subscription result; if contact succeeded and subscription unavailable, warn subscription request could not be completed (no public membership detail). If optional consent unchecked, existing ordinary result unchanged. No combined "all successful" or generic delivery error that encourages repeating a succeeded independent action. Explicit user retry of a contact form may repeat ordinary mail under existing legacy rules; no claim of end-to-end exactly-once ordinary mail. Qualification must verify new variant safe action requirements; if reliable independent outcome not possible, initially restrict to subscription-only variant and request owner amendment for mixed mode, not silently change behavior.

## 8. DD04-08/09 — Privacy, lifecycle and release coordination

- Source notice and affirmative consent action explicit; administrator cannot make ordinary contact access conditional on newsletter opt-in in mixed mode. No prechecked/default consent. Use localized accessible label/input/error and status announcement. Consent text actual purpose (DD-02) and privacy links available; when notice/purpose revision changes, stale consent forms blocked until current mapping approved.
- Forms storage remains optional and governed by its existing retention, independently of News. In subscription-only no duplicate general submission storage or owner-mail copy by default; in mixed mode admin privacy review must cover ordinary submission retention and avoid storing marketing token or raw secret; News receives only its own minimal fields. News privacy export/erasure affects News-owned records, not automatically Forms storage; provide controller linkage/guidance for separate action without cross-table mutation.
- News absent/inactive/wrong interface: new subscription-only form displays unavailable state and does not send owner mail or enrollment, cached POST fails closed. Mixed mode ordinary contact can continue if genuinely optional and current form validated; visibly communicate unavailable opt-in. Existing ordinary Forms remain unchanged. Forms absent/incompatible: News core and administration stay independent; no orphan enrollment or auto replay on reactivation.
- List archive/no permission, notice superseded, configuration retired, migration/recovery inhibit, stale source binding or unqualified provider/confirmation route: News returns appropriate safe unavailable or pending outcome under DD-02/05; do not infer send merely because WP mail configured. Already recorded pending intents handled only by News; no replay of form submission on reactivation.
- Proposed separate Forms4YT 1.1.0 additive release, keeps GPL v3 and existing platform minimums. Actual version, release and installable ZIP require separate Forms4YT review and explicit owner authorization. No commit, branch, issue, release, ZIP or source modification in Forms4YT during this stage. Stable 1.0.0 remains as published. Design review in YT News does not authorize implementation in either project. When implementation later authorized: pin stable revision and archive/hash, review minimal change boundaries, create dedicated Forms development branch only after separate permission, regress old artifact/source, review compatible candidate with News stubs and actual separately tested pair, accept/tag/release separately. Document downgrade/new variant unsupported behavior and migration safeguards; no mutation of old form types or token formats.

## 9. DD04-10 — Planned qualification and regression ledger

### Baseline regression

Stable release record identifies PHP tests for compatibility, contact, actions, notification/export, copies, conditional fields, file uploads, spam, Turnstile, rendering/locale; JS editor, frontend, conditions, upload/spam/Turnstile/accessibility tests; translations/branding and actual reviewed YOOtheme builder class registration. At later implementation entry, obtain exact suite/test counts, tool versions and stable ZIP/source identity. Re-run unchanged stable suite first, then candidate same tests plus new checks. Preserve supported legacy v1 token processing, existing action result codes and redirects, storage retention/CSV/access control, upload temp cleanup, translations, native icons and editor field behavior. Underlying WP 6.1/PHP 7.4 legacy floor still independent; no new dependencies in ordinary form path. Run separate modern DD-01 matrix for both plugins; no live provider calls or email without explicit permission. Actual WordPress/YOOtheme editor, cache invalidation, accessibility, site locale and isolated capture must be demonstrated; stub tests alone insufficient.

### Planned checks (F01–F26), not executed

| ID | Scenario / planned acceptance criterion |
|---|---|
| F01 | Stable Forms 1.0.0 revision/ZIP and existing tests retained unchanged; exact evidence recorded before change. |
| F02 | Forms alone, News alone, both absent/incompatible and either load order: no fatal dependency, ordinary/core features unaffected. |
| F03 | Unsupported major/minor capability or missing method fails safe, no endpoint/callback invocation. |
| F04 | Actual YOOtheme preset/variant uses existing field controls, saved mapping reopens; no existing form auto-conversion. |
| F05 | Subscription-only mode receives no default owner mail/storage or ordinary confirmation; one pending News request with approved scoped fields. |
| F06 | Mixed optional unchecked submits ordinary valid form, zero subscription command; no prechecked default. |
| F07 | Mixed explicitly checked sends precisely mapped validated email, irrespective of reply-to or additional email field. |
| F08 | Ordinary contact/form generic checkbox, email, storage or notification never triggers subscription. |
| F09 | Bad/unrequired/conditional/hidden consent/email mapping rejected; forged hidden values and ambiguous field choice blocked. |
| F10 | Visitor supplied list, purpose, consent proof or callback target cannot override current binding. |
| F11 | Protected token invalid, malformed, expired, wrong site, wrong variant or legacy downgrade fails closed for new action. |
| F12 | Reorder/delete/rename/retype fields and duplicate/copy binding cannot route consent to different identity; remap current revision required. |
| F13 | Disabled/deleted/archived list, changed purpose/notice or revoked binding invalidates cached old token immediately at server. |
| F14 | Honeypot/spam/rate/origin/token/field/upload failure creates no News intent; existing Forms validation retained. |
| F15 | Minimum request projection excludes body, names, arbitrary fields, attachments, IP, challenge and credentials. |
| F16 | Valid request creates pending, never active, with separately staged confirmation request; Forms ordinary confirmation cannot verify News. |
| F17 | Repeat/concurrent valid same-scope requests yield one logical pending/grant action, DD-02 notification throttle enforced. |
| F18 | Suppressed/complaint/collision request cannot reactivate via public form; non-enumerating response. |
| F19 | News local failure/uncertain result cannot be presented as confirmed delivery or cause blind retry; receipt reconciliation. |
| F20 | Mixed independent partial outcomes honest across owner mail failure and News failure; no automatic replay or cross-service rollback. |
| F21 | Subscription-only failure produces no false success redirect/owner mail fallback; valid acknowledgement generic. |
| F22 | News disabled after render/activation: stale submission fails safe; ordinary forms intact; no replay on re-enable. |
| F23 | Downgrade stable older version cannot silently route new variant/token to legacy contact submission; preserve existing old tokens. |
| F24 | Localization, keyboard/accessibility, notice and unchecked state preserved in editor/visitor; no personal diagnostic leak. |
| F25 | Existing Forms storage/CSV, templates, uploads, conditions, spam, redirect, confirmation and editor/frontend suite passes unchanged; qualified modern integration pair. |
| F26 | Isolated staging capture shows no unapproved real recipients/provider calls and exact test version/evidence; dependency/recovery behavior verified. |

Primary coverage REQ-01.01-04, 05-01, 07-01–04, 08-01–05, 09-01, 14-02, 15-02, 16-01–04, 17-01–02, 18-01–04. DD-02 audience owns actual confirmation/withdrawal and privacy policies; DD-05/06 confirmation dispatch and uncertainty; DD-07 UI/security; no claim of performed verification.

## 10. Exit gate and open matters

- O07: source review identifies need for additive versioned contract and separate Forms4YT release, not proof of actual new variant or binding save capability. Qualify exact current YOOtheme source/context hooks, stable instance/field identity, token version and downgrade behavior before implementation acceptance. Infeasible safe binding is a blocker.
- O01/O08: reconcile final AR-01 decisions and scope before implementation authorization. New subscription-capable variant and optional mixed mode/owner notification controls are owner-approved design refinements; not assumed existing behavior.
- DD-05: queue/campaign approval, durable confirmation notification intent, operator controls, retry/idempotency and handoff uncertainty.
- DD-06: transport settings and provider reconciliation; no Mailchimp or SMTP contact from bridge.
- DD-07: permission matrix, endpoint and token/key policy, UI/status/locale, privacy coordination and security tests.
- DD-08: exact cross-repository test trace, standards, release plan and implementation gate.

**Approval record (17 December 2026):** “I approve DD04-01 through DD04-10, including the proposed integration contract and verification plan. Finalize DD-04 v1.0 and authorize DD-05 — Campaign Management and Delivery Queue only. Do not write implementation code or modify Forms4YT.” Original blob `1fadb24818ec8b2d4bc17b7c0d7918101a39ab41`, commit `447c5922ebd27e44a4b7bf442bda13bd0ed4bbce`. DD-05 alone authorized; DD-06 onward locked. O01/O08 remain pre-implementation blockers. Forms4YT untouched.

No implementation, release changes, connected tests, enrollment or mail sending have occurred.
