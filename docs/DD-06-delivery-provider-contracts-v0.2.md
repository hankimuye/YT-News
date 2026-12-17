# YT News — DD-06 Delivery Provider Contracts

**Version:** 0.2 — revised proposal for owner review  
**Date:** 17 December 2026  
**Authority:** [CR-01](CR-01-direct-delivery-scope-amendment.md), REQ-01 v1.1; HLD-01 and DD-01–05 v1.0 as amended. Supersedes DD-06 v0.1 proposal.  
**Status:** Design only. No code, dependency installation, production or connected tests, credentials, actual messages or Forms4YT modification. O01/O08 remain pre-implementation blockers.

## 1. Scope

Two direct routes only: WordPress mail through the site's qualified effective mail path, and isolated dedicated SMTP. DD-05 owns queue timing/fences/rate/retries/recovery; DD-02 owns consent and suppression; DD-03 owns canonical rendering. DD-07 security/UI and DD-08 consolidation remain locked pending separate approval.

Retain a minimal common adapter boundary for these two routes. Mailchimp and managed provider services are deferred without stubs, managed schema or API qualification. Direct provider docs previously reviewed for DD-06 v0.1: [WordPress wp_mail](https://developer.wordpress.org/reference/functions/wp_mail/), [PHPMailer](https://github.com/PHPMailer/PHPMailer), [RFC 5321](https://www.rfc-editor.org/rfc/rfc5321.html), [RFC 8314](https://www.rfc-editor.org/rfc/rfc8314.html), [RFC 8058](https://www.rfc-editor.org/rfc/rfc8058.html). These are not evidence of actual site/account readiness.

## 2. Decisions for approval

| ID | Proposed direct-only decision |
|---|---|
| DD06-01 | Two separately qualified direct adapter capabilities, explicitly selected configuration identity; no automatic fallback, cross-provider retry or global setting changes. |
| DD06-02 | Strict immutable direct request/result contract; MIME HTML/plain-text, sole intended recipient, validated sender and protected substitutions; no tracking or extra recipients. |
| DD06-03 | Use qualified site wp_mail path, honoring existing site SMTP/plugin configuration only where scoped, bounded, dual-format and privacy-safe. Return boolean not actual delivery; no retry after ambiguous errors. |
| DD06-04 | Dedicated SMTP with separate restricted settings and independent mailer instance, verified TLS, explicit auth and protocol-stage result evidence. Never mutate WordPress-wide mail state. |
| DD06-05–08 | Deferred in full under CR-01; historical IDs retained, no design work authorized for these features. |
| DD06-09 | Restrict direct credentials and outbound destinations; explicit readiness, transport timeout/rate limits, recovery and privacy audit controls. |
| DD06-10 | Document qualification matrix and classified results; isolated stubs/capture and separately approved connected testing; no production readiness inference or implementation authorization. |

## 3. Common direct provider contract

| Capability | WordPress mail | Dedicated SMTP |
|---|---|---|
| Execution unit | One nominated mailbox | One nominated mailbox |
| Configuration | Effective site mail path and qualified identity | Explicit isolated host/port/TLS/auth/sender |
| Campaign HTML/text | MIME alternative, scoped substitution | MIME alternative, scoped substitution |
| Test send | One nominated address | One nominated address |
| Transactional confirmation | Separately selected qualified direct configuration | Separately selected qualified direct configuration |
| Result | Site handoff, known failure, uncertain | SMTP acceptance/rejection/uncertainty |
| Limits | Host/configured path and DD-05 limits | Host/server and DD-05 limits |

Provider receives immutable authorized work/attempt identity, approved adapter/account/configuration identity, intended recipient, sender, subject, canonical artifact digest and prepared payload/substitution context, deadlines/rate reservations/authorization and readiness. No arbitrary caller-provided endpoints/custom headers, BCC/CC, extra recipients, attachments or embedded media in 1.0. Transport cannot read drafts, enumerate subscriber lists independently, alter consent, bypass local suppression/fences or change unsubscribe scope. Test and confirmation routes explicitly selected, never silently switched.

Direct message: UTF-8 multipart/alternative HTML + plain text, one envelope recipient and one intended To; validated From display name/address and reply-to, no CR/LF or header injection, approved DKIM path where supported. Same canonical content/typed escaped scope-specific unsubscribe substitutions; one message ID per logical work for correlation where supported, not an idempotency guarantee. No hidden tracking, link wrapping, extra footer or identity changes; unintended transport rewriting blocks qualification. Sender must be configured/authorized for actual domain/account; no impersonation, automatically manufactured address or false verification. Document operator requirements for SPF/DKIM/DMARC and actual account/mailbox-provider policies; do not claim plugin makes domain authenticated. Manual HTML and text unsubscribe mandatory; RFC 8058 native one-click only if HTTPS POST and actual DKIM coverage qualified. No promise of inbox placement.

Common normalized result:
- **Accepted:** trustworthy evidence of site handoff or SMTP final DATA acceptance. Evidence level and sanitized correlation recorded; never proof of recipient delivery.
- **Safe transient nonacceptance:** conclusive no side effect; retry allowed within DD-05 caps/backoff. Unknown boolean/error alone not sufficient.
- **Permanent/preflight failure:** invalid authorized config/recipient/auth/protocol or explicitly permanent rejection, no retry; hold affected adapter if systemic.
- **Uncertain:** any ambiguous side effect, timeout/lost response, malformed/system interruption/commit loss. Relate to durable intent; do not resend; reconcile independently.
- **Confirmed delivery:** separate evidence only if actually available and mapped to recipient/operation/time; not inferred from success. Unsupported metrics unavailable; no marketing open/click analytics.

Result includes classified status, outcome stage, safe reason code, operation/attempt identity, sanitized transport reference if available, evidence timestamp/type and allowable retry-after where conclusively safe. No raw headers/body, recipient lists, tokenized links or credentials in logs. Queue owns result transition; adapter cannot mutate campaign directly.

## 4. WordPress mail (DD06-03)

Use one separately addressed wp_mail request per direct job through actual site's chosen configured mail path. May transit host mail, existing SMTP plugin or other configured site integration; qualify effective identity/path, hooks, actual headers/recipient, MIME alternative, time bounds and return semantics. Do not override global WordPress mail settings, install another SMTP plugin, change site sender or remove unrelated hooks. Proposed per-message scoped context for HTML+plain text and headers via documented mailer hook when necessary; prove hook applies only to intended message, cleans/restores all modified state on success/failure/exception/short circuit, never leaks into reentrant/nested mail or other plugins. If site uses alternative preempting transport, require equivalent supported dual-format/recipient/content evidence and safe finite bounds; no hidden fallback to raw mail or separate SMTP.

wp_mail true = site method accepted/processed, not final SMTP acceptance or delivery. false/exception may be classified safe only if qualified path proves no prior acceptance; otherwise uncertain. Capture exact qualified path and effective sender/account binding, no swapping due to plugin changes after approval; detect configuration/plugin drift and require requalification. A site may intentionally configure its mail adapter to its preferred SMTP service: this is WordPress mode, not dedicated YT News SMTP mode. Normal unrelated WordPress mail, password reset and YT Forms messages remain unchanged.

DD-05 requires qualified call bound (10s target per direct attempt, finite within 20s worker budget; no overrun start). Site plugins may block or route asynchronously; core return alone neither guarantees timeout nor end-to-end handoff nor independent multipart content. Verify actual path and timer/failure behavior on isolated host, including preemption, nested mail, exception and long blocking call. If no enforceable qualified bound/fidelity exists, mark WordPress adapter unavailable for automatic operation and return for decision; do not claim all WP mail configurations work or loosen approved queue rules. A verified finite time does not remove uncertainty after network acceptance.

## 5. Dedicated SMTP (DD06-04)

Separate native configuration profile: enabled, host (verified operator-owned/authorized submission endpoint), port, TLS mode, username and protected credential reference, From sender identity/reply-to, actual provider identity, capability/timeout/rate policy and qualification record. Initial public endpoint defaults: 587 explicit STARTTLS required, or 465 implicit TLS. No plaintext fallback, trust-all certificate option, insecure authentication, arbitrary destination or automatically switched port/host. Additional port/private endpoint only after explicit security/host qualification; no default connection to loopback/private/link-local/metadata addresses or DNS-rebinding/redirect bypass. Verify DNS/host certificate identity and TLS negotiation; require supported secure TLS versions on qualified runtime, no disabled verification. Basic credential authentication over validated TLS (where provider permits); OAuth-only provider or alternative auth methods deferred pending separately approved capability. No user passwords in logs or site theme settings.

Prefer separate PHPMailer instance using platform-bundled qualified class/version if appropriate (not WordPress global mailer singleton); if alternate bundled dependency required, review exact source/version, licence notices, dependency collision and vulnerability/update policy separately before implementation. Never custom-build SMTP protocol or copy proprietary libraries. No mutation of wp_mail configuration/hook, global PHPMailer instance, other plugins' credentials or relay setting. One independently addressed MIME alternative, no connection-sharing across site/account or unauthorized recipient; first release fresh connection for each approved direct attempt, measure overhead. Do not change global PHP/socket settings or force fallback to site mail. Test independent route, no ordinary WordPress communication changes.

SMTP classification based on observable protocol phase and final server reply (not socket success). Final positive completion after message data = SMTP server accepted responsibility, not inbox. Explicit transient rejection/no prior acceptance may retry within DD-05; permanent rejection terminal/hold, contextual auth/cert/config issue holds whole adapter. Connection loss before proven acceptance phase only safe if no message acceptance possible; timeout/lost final DATA acknowledgement or disagreement = uncertain. Do not use message-ID as dedupe guarantee. PHPMailer per-phase timeout alone is not hard whole-attempt bound; verify independently bounded connect, TLS/auth/read/write and total attempt deadline in qualified host. If cannot meet DD-05 call/budget contract, keep automatic adapter unavailable pending decision.

## 6. Credential, endpoint and operational controls (DD06-09)

Only authorized admin sees/edits configuration. Dedicated SMTP secret write-only UI (masked configured-state only after save), no browser/API echo or secret in general WordPress options exports, campaign/artifact, YOOtheme settings, Forms4YT data or logs. Propose encrypted-at-rest credentials using authenticated encryption and dedicated versioned key held outside DB (host-managed environment/config secret or qualified secure equivalent). DD-07 must qualify key provisioning, rotation, backups, restore quarantine, key separation from DD-02 suppression digests, authorization/access and redaction. Avoid plaintext fallback if key/crypto unavailable. Do not claim encryption protects against compromised administrator/server. Explicit operator revoke/rotate and account identity reverify; no automatic secret extraction/import from existing WP SMTP plugin. Stale or changed credential/account holds affected work; no fallback.

Dedicated SMTP exact authorized hostname/port, TLS verification, prevent arbitrary/private/link-local/metadata destinations by default and DNS rebinding; separately reviewed private relay exception if required. No test connection on page load or unauthenticated input. Limited server-side diagnostics, sanitized references, no raw response body containing address/token/credential. Avoid verbose SMTP debug logs. No secret copied into work or backed up in plaintext; store opaque config and secret reference/version, least necessary access. WordPress path qualification observes effective site transport without taking ownership of its credentials. Any security uncertainty or unexpected endpoint/account identity blocks sending.

## 7. Planned verification (DD06-10)

Retain direct checks T01–14 and common T30, with T14 applying to direct endpoints and T30 to direct configurations. T15–29 are explicitly deferred and not counted as passed. Add T31 against scope creep. No checks have been executed.

| ID | Acceptance check |
|---|---|
| T01 | Adapter capability/config identity explicit; no fallback across providers on failure. |
| T02 | Direct payload exactly one intended envelope/To, MIME HTML/text, validated sender/reply-to, no CC/BCC/extra content. |
| T03 | Canonical content/protected substitutions match captured message; unwanted rewrite or headers block. |
| T04 | WP mail true classified site handoff, not inbox/delivery; unknown false/exception uncertain unless proven safe. |
| T05 | WP mail preemption/hook/SMTP plugin path qualified or unavailable; actual sender/recipient/alternative content verified. |
| T06 | Scoped WordPress hook/state cleanup and nested exception/non-News mail preserve ordinary WordPress and YT Forms behaviors. |
| T07 | WordPress path timeout/long block and drift detection; unqualified finite bound holds automatic mode. |
| T08 | Dedicated SMTP fresh mailer preserves global WP mailer/settings and existing ordinary mail. |
| T09 | TLS STARTTLS/implicit, DNS/hostname/cert/auth failures no plaintext fallback or credential leakage. |
| T10 | Explicit SMTP transient/permanent replies and final acceptance mapped with protocol stage, no acceptance inference. |
| T11 | Dropped final reply/timeout/DB failure after intent is uncertain, no blind resend. |
| T12 | SMTP call aggregate deadline qualified, rate/call budget enforced and uncertain recovery safe. |
| T13 | Confirm/test direct route explicit, only nominated mailbox, no campaign/consent side effects. |
| T14 | Unauthorized SMTP private endpoint, malicious hostname/DNS rebinding and header injection blocked. |
| T30 | Recorded exact revision/account capabilities, direct credential protection/redaction and sanitized evidence; no actual send in unapproved development; unsupported metrics remain unavailable. |
| T31 | Only two direct adapters exposed; no managed API, remote audience/campaign records, synchronization jobs, webhook routes, managed account configuration or hidden third provider. Historic deferred documentation is not implementation. |

16 active checks, 15 deferred. Start with deterministic fault injection/stubs and local capture; inspect actual MIME and evidence transitions. Separately approve isolated real-host/SMTP testing and nominated mailboxes before connected calls; qualify exact site mail path and dedicated SMTP independently, including isolation from ordinary mail and Forms4YT messages. No actual subscriber list needed. Capture sanitized configuration revision, runtime/dependency versions, timing, protocol stage, outcome and regression evidence. A failed gate holds affected route; do not loosen approved queue rules. No unsupported readiness claim.

## 8. Exit gate

O03 external provider reconciliation deferred under CR-01; local suppression checks remain. O04 direct adapter timing/rate and actual site/SMTP qualification incomplete. O01/O08 final AR-01 reconciliation remains mandatory before implementation. DD-07 Administration, Security and Operations may begin only with separate explicit authorization after DD-06 approval; DD-08 remains locked.

**Suggested approval:** “I approve revised DD06-01 through DD06-04 and DD06-09 through DD06-10, including the direct-only verification plan. Finalize DD-06 v1.0 and authorize DD-07 — Administration, Security and Operations only. Do not write implementation code or modify Forms4YT.”
