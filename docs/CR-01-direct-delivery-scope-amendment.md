# YT News — CR-01 Direct delivery scope amendment

**Date:** 17 December 2026  
**Authority:** Owner directed: “forget about mailchimp, it is taking too much of our time. We can add it later.”  
**Status:** Owner-directed scope removal recorded; revised DD-06 v0.2 awaits design approval. Documentation only.

## 1. Controlling product scope

Version 1.0 supports exactly two delivery routes: WordPress mail (including the site's already configured mail transport if qualified), and independently configured dedicated SMTP. Both send individually addressed HTML/plain-text mail via YT News' local durable queue. Local subscriber records, verified consent, lists, double opt-in, suppression, unsubscribe, content, campaign approvals, scheduling, and privacy controls remain authoritative. Existing approved numerical queue limits, fences, rate limits and conservative uncertain-outcome handling remain unchanged.

Mailchimp Marketing integration, audience mapping/synchronization, external enrolment, managed segments and campaign launches, remote consent reconciliation, provider webhooks, API credentials/endpoints, native merge tags, managed content rewriting/qualification and associated UI/metrics/tests are deferred. They are not hidden features or disabled stubs in 1.0. No managed launch work type, future-specific database tables, API clients, account qualifications or external integration test work is required. Do not equate an existing WordPress SMTP plugin routing site mail through a third party with a YT News Mailchimp integration.

Retain only a small internal delivery adapter boundary for WordPress and SMTP (immutable direct request, qualified configuration identity, classified result). Later extensions require their own scope/design/security qualification; no speculative managed interface or implementation now.

## 2. Baseline and traceability disposition

[REQ-01 v1.1](REQ-01-requirements-baseline-v1.1.md) supersedes v1.0 for current scope: all 65 requirement identifiers retained; 58 unchanged active, 08-04/09-03/10-04 narrowed to local/direct scope, 13-01 through 13-04 deferred verbatim (61 active). No feature addition or relaxation of consent, safety or rendering policies.

Earlier approved documents remain immutable historical baselines. This amendment governs wherever their text conflicts with the narrower scope, including diagrams, data models, interfaces, trace matrices and acceptance criteria; do not treat historical managed-provider wording as active work. Preserve all unaffected decisions and acceptance evidence requirements.

| Baseline | Controlling amendment |
|---|---|
| HLD-01 v1.0 | H04 local audience authority alone; H07 direct-recipient work plus approved confirmation/test work; H08 two direct route adapters only. Remove managed campaign, remote account/audience mappings, external synchronization and launch states from active architecture. Preserve local eligibility and direct uncertainty recovery. |
| DD-01 v1.0 | DD01-03/04/07/08 apply to direct/local storage, composition and lifecycle only; no managed campaign records, remote mappings or managed cleanup/recovery work. |
| DD-02 v1.0 | DD02-06/09 local suppression, consent, hard complaint handling and privacy intact. Exclude remote event/identity mappings and reconciliation requests; A25 deferred; A17 retained for local/direct policy. A direct transport error is not itself proof of consent or revocation; apply the approved local evidence rules. |
| DD-03 v1.0 | Keep approved element manifest, style profile, HTML/plain-text fidelity, typed local substitutions, protected local unsubscribe links and conditional RFC 8058 qualification. No Mailchimp merge tags, external footer/rewrite or managed account content qualification. |
| DD-04 v1.0 | All local Forms4YT integration and version/contract gates persist. Remove only references to external managed service scope; no Forms4YT modifications, release or implementation authorized. |
| DD-05 v1.0 | DD05-01/02/03/04/06/07/08/09 direct-only: local jobs, direct uncertainty handling, frozen adapter identity, local eligibility and approved queue limits. Q22 (managed work) deferred; all mixed tests retain direct portions, including Q13 and Q21. No managed launch job, independent remote preparation budget or external launch reconciliation. |
| DD-06 v0.1 | Superseded as a design candidate by [DD-06 v0.2](DD-06-delivery-provider-contracts-v0.2.md); DD06-05–08 deferred, DD06-01–04/09–10 revised direct-only. T15–29 deferred; T01–14 and T30 retained with direct-only clarification; T31 checks absence of managed scope. |

Open O03 external audience reconciliation is removed from the v1.0 gate and deferred with Mailchimp; local-only consent authority remains mandatory. O04 direct adapter qualification remains open; O01/O08 final AR-01 reconciliation remains a pre-implementation blocker. Carry these dispositions into DD-07/DD-08 when separately authorized.

## 3. Governance and exit

Owner's direction authorizes narrowing, not implementation or a subsequent design stage. DD-06 v0.2 must be approved before finalization and DD-07 authorization. Preserve previous approvals, requirement numbering and provenance; do not rewrite historical decisions as if Mailchimp had never been proposed. Future managed delivery requires a separate controlled amendment, a new capability contract, source/account verification and explicit owner approval.

No production data, credentials, connected tests, configuration changes, sending, implementation code, Forms4YT changes or main-branch merge authorized by this amendment.
