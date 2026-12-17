# YT News — DD-05 Campaign Management and Delivery Queue

**Version:** 1.0 — owner approved  
**Date:** 17 December 2026  
**Authority:** REQ-01 v1.0; HLD-01 v1.0; DD-01–04 v1.0; DD-04 commit `39b399006f8cba654959a24b84c24d50f09f8881`. Owner approved DD05-01–10, policies and verification plan; DD-06 alone authorized; Forms4YT modification explicitly prohibited.  
**Status:** Design only. No PHP, SQL, JavaScript, cron provisioning, tests, installation, external API calls, enrollment or mail dispatch.  
**Limitation:** Exact approved AR-01 N01–N18 and v1.0 scope reconciliation O01/O08 remain pre-implementation blockers. Provider capabilities, worker timing and host capacity remain unqualified.

## 1. Scope and source

Design Campaign and Delivery orchestration: explicit approval and immutable content/recipient selection, scheduling and durable work, worker claims and fences, bounded batches, safe retries/uncertainty, pause/stop, transactional confirmation and test-send isolation, operational reporting and recovery. DD-06 owns actual WordPress mail, dedicated SMTP and Mailchimp APIs, timeouts, authentication, provider normalization and reconciliation details; DD-07 owns complete capability matrix/security/UI; DD-08 exact cross-design test trace and release implementation plan.

WordPress [Cron handbook](https://developer.wordpress.org/plugins/cron/), [system scheduler integration](https://developer.wordpress.org/plugins/cron/hooking-wp-cron-into-the-system-task-scheduler/) and [recurring event reference](https://developer.wordpress.org/reference/functions/wp_schedule_event/) establish a request-dependent trigger surface and an operator-supported system scheduler alternative. They do not guarantee exact-minute running, single concurrent callback, sufficient host resources or durable business queue behavior. All proposed numeric limits/benchmarks below are product design choices, not measured WordPress performance or delivery SLA. No environment configured.

## 2. Approved decisions

| ID | Proposed decision | Requirement trace |
|---|---|---|
| DD05-01 | Campaign approval is explicit and distinct from draft/preview/test; freeze exact canonical artifact, sender, selected audience origins, provider/configuration identity, UTC not-before and approval evidence. | 03-03,04-03,09-01–03/05; H03,H06 |
| DD05-02 | Prepare deduplicated staged recipient snapshot from eligible selected scopes, review counts/digest before approval, publish atomically; later eligibility can only remove original recipient/scope, never add. | 05-01,06-02–03,08-03–04,09-02–03,10-04; H04,H06 |
| DD05-03 | Separate campaign intent, scheduling and derived execution status; explicit bounded pause/resume, cancel/stop, no recall of handed-off mail, no silent transport switch or delayed mass sending. | 09-04–05,10-05,17-02; H06,H07 |
| DD05-04 | Durable distinct direct-recipient jobs, provider-managed launch work, confirmation notifications and isolated test sends; stable logical work identity and append-only attempt evidence, not scheduler state. | 09-01/03,10-01/05,13-01/04; H06,H07,H08 |
| DD05-05 | WordPress-native scheduler trigger and optional operator system scheduler/authorized bounded manual run; single site-wide worker permit, due-time DB query and persistent readiness/rate guards, no daemon or separate dependency. | 10-01–02,17-02–03; H07,H11 |
| DD05-06 | Durable atomic fenced claim and dispatch intent; final current scope/suppression/campaign/readiness checks, no network in DB transaction; stale/in-flight ambiguity inhibits unsafe takeover. | 08-03,10-01/04–05,16-04; H04,H07,H09 |
| DD05-07 | Classified outcomes, conservative retries with bounded backoff only on demonstrated safe nonacceptance or qualified idempotency; uncertain attempts quarantined, verified reconciliation only. | 09-05,10-03/05,13-04,14-01; H07,H08,H10 |
| DD05-08 | Explicit per-site resource, batch, rate and capacity design defaults; fair work arbitration, confirmation expiry, no unrestricted catch-up after outage. | 10-02–03,17-03; H07,H11 |
| DD05-09 | Evidence-based counts and read-only projections, scoped safe operator recovery, lifecycle/restore privacy and controlled dispatch readiness; no tracking. | 14-01–03,16-01–04,17-01–02; H09,H10,H11 |
| DD05-10 | Verify campaign/queue correctness with deterministic clock and transport stubs, concurrency/fault injection, bounded synthetic workload and later separately approved host qualification. No production actions or implementation authorized. | 18-01–04,17-03; H11,H12 |

Trace notation uses REQ-01.<chapter>-<requirement>, inclusive ranges. All ten design decision rows and 30 planned checks preserved verbatim from v0.1 and approved. Original proposed defaults are accepted design choices, not measured provider/host compatibility.

## 3. DD05-01/02 — Approval, snapshot and publication

### Lifecycle before approval
- Authorized administrator creates private draft, qualifies canonical artifact (DD-03) and sender/subject/reply-to, explicit transport/configuration version, readiness, selected mailing lists and requested schedule. No recipient job created merely on edit, preview, export, test or list selection.
- Prepare audience snapshot in staged storage. Obtain current eligible identities, exact qualifying list/purpose origins, validated address and applicable suppression generation under DD-02. Dedupe by exact stable canonical identity, block ambiguity. Snapshot counts distinguish selected memberships, unique eligible recipients, duplicates, excluded/ineligible/unresolved and planned unique recipients. Unknown is not eligible. No unapproved public subscriber details in preview.
- Bounded snapshot preparation may span requests; version/consistency fences detect changes in relevant selection, grant/purpose/identity and suppression state. Stage rows under unique candidate identity; do not pretend long collection is an atomic database snapshot unless qualified. Before publication verify complete stage, expected counts, source selection/eligibility versions and digest; if stale/incomplete, invalidate candidate and show updated review. New consent or an unsubscribe between count and approval must not silently add recipient or change the reviewed plan. If material data changes before approval, require renewed reviewed count/snapshot.
- Review exact artifact digest/HTML/plain text, diagnostics, sender identity, intended audience/list origins, unique count, selected transport semantics, applicable limits, schedule local zone/UTC offset and explicit approval. Zero eligible recipients, invalid artifact, unknown capability, blocked audience or incompatible provider semantics cannot be approved for launch. An administrator may save incomplete draft; cannot send from it.
- Publish approved record and complete recipient snapshot as an atomic local transaction or durable staged workflow with single publication fence. If job materialization is chunked, keep campaign blocked in Preparing until all approved work exists and verifies; later retry of materialization is idempotent and cannot dispatch unfinished scope.

### Immutable approved record
Identity, source draft/revision, canonical artifact digest and version, frozen HTML/plain text and asset manifest, subject/sender/reply-to, exact selected mailing list IDs and represented purpose versions, deduplicated recipient snapshot identity/digest/count, approval actor/time, selected adapter and configuration identity/version (no secret), execution mode, approved not-before instant and local zone context, explicitly reviewed fallback diagnostics and capacity estimate. Content/address change, new provider configuration semantics or audience expansion require new review/new campaign identity; not mutation. Ordinary key rotation may be accepted only if DD-06 proves same approved transport/sender/provider account binding and no change of delivery semantics; otherwise hold.

Before actual handoff, recheck current eligibility for original qualifying scopes only. A scope can disappear (withdrawal, archive, changed purpose) and recipient still eligible through another originally approved scope; footer substitution must reflect remaining qualifying original origins, not introduce new scopes. Scope changes and excluded recipients recorded as safety removals, not hidden additions. Identity/address change after approval makes original recipient ineligible; never route approved job to new address. Newly subscribed contacts cannot join approved campaign. Asset validity and stable references rechecked according to DD-03; unexpected change blocks affected launch; content bytes are frozen, remote public image bytes are not guaranteed immutable.

Provider-managed mode uses the identical locally approved snapshot as authorization boundary (DD-02). Must prove provider selection can be constrained to allowed current intersection, with suppression reconciliation and appropriate unsubscribe scope. Exact provider representation/counts/evidence DD-06. No local per-recipient direct jobs for provider launch and no silent expansion via live remote audience/list. If provider cannot enforce reviewed snapshot semantics, block launch and return for design review.

## 4. DD05-03 — Schedule and operational state

Store time as explicit UTC instant with the chosen local IANA zone/offset for display and audit. For ambiguous DST times require selection of offset, reject nonexistent local time, warn if site timezone changes after approval; do not silently reschedule. "Send now" is explicit approval with not-before current time and queued work; it means eligible for next qualified worker, not immediate delivery promise. Scheduling/editing before approval permitted. After approval a material schedule change requires review of same immutable content/audience and new recorded schedule authorization; never replace frozen approval invisibly or duplicate work. Store superseding control event/revision; original approval history retained. Do not schedule into past without explicit now decision.

Campaign state has independent axes:
- Content/approval: draft (outside Campaign), preparing, approved, cancelled before approval.
- Control intent: scheduled/runnable, paused, stop requested/stopped; independently gate maintenance, environment quarantine, provider and consent readiness. No control clears unrelated inhibit.
- Derived execution: no work started, queued/due, running, delayed, held/uncertain, complete (all logical work classified), complete with exceptions/stopped. A provider-managed accepted launch is not a claim that every recipient was delivered; report provider-level evidence independently.

Pause: persist control generation, prevent new claims and starts; already in-progress irreversible dispatch may finish or become uncertain. Resume: authorized explicit operation on same reviewed snapshot and adapter, verify gates/remaining eligibility/staleness; pending safe work only. Retained work under pause does not bypass expiration/suppression. Stop: irreversible for that campaign's unstarted work, cancel remaining jobs and future launch; already accepted work cannot be recalled, continuing remote provider work requires separately qualified provider cancellation capability DD-06 (do not promise cancellation). A stopped campaign cannot resume; another campaign requires fresh approval and prominently warn prior accepted/uncertain recipients, no automatic replacement or resend. Changing transport requires new approval, never duplicate old work; if actual prior acceptance/uncertainty unresolved, block unsafe repeat and require explicit reviewed disposition.

### Late dispatch
Default proposal: alert when due worker opportunity >5 minutes overdue; no silent automatic launch of a campaign never started when not-before is >24 hours past due, or resume a partially sent campaign after >24h without successful worker opportunity/explicit reviewed pause. Hold remaining work, show approved time/counts and require explicit resume/review; no reset to all recipients. Confirmation notifications have stricter expiry under DD-02. These are safeguards, not SLA.

## 5. DD05-04 — Durable information model

| Record | Logical identity and ownership | Required invariant |
|---|---|---|
| Campaign/approved revision | Campaign ID + approval generation, Campaign owner | Immutable approval data; separate append-only control events |
| Candidate/approved recipient snapshot | Snapshot identity + recipient canonical stable ID and original qualifying origins | Unique recipient per campaign; unpublished incomplete snapshot never dispatches |
| Direct recipient work | Campaign + recipient ID + execution mode; Delivery owner | Exactly one logical job per approved direct recipient; no duplicate jobs from scheduler/reload/retries |
| Provider-managed launch work | Campaign + frozen selected provider/configuration identity + launch request correlation | One logical launch intent; provider operation/campaign ID persisted; no per-recipient direct send duplicate |
| Confirmation notice work | Audience-confirmation intent/generation ID + notification purpose | Unique transactional notification intent; expiry, suppression and re-subscription policy applied |
| Test-send work | Authorized test request identity, one nominated address and artifact | Separate type, no audience enrollment, campaign/job generation or live subscriber tokens |
| Worker permit | Site + permit generation/owner nonce + lease, heartbeat, dispatch-in-progress marker | At most one qualified active transport execution path per site; unsafe expiry blocked |
| Work claim/attempt | Work ID, attempt sequence/identity, claim generation, lease and transition evidence | Durable intent precedes side effect; compare-and-set on state/generation |
| Outcome evidence | Work/attempt identity, normalized result, provider correlation, safe times/diagnostic | No rewriting history or inferring acceptance without evidence; provider-specific reconciliation DD-06 |
| Rate reservation/worker run | Site and transport budget context, timestamp, attempt and reservation identity | Persist rate before handoff; interrupted/uncertain attempts consume reservation, cannot bypass by page reload |
| Operations projection | Derived counts, holds, health and audit data | Read-only, reconciled, privacy bounded per DD-02 |

Proposed relational unique keys on these logical identities, indexed state/due time and lease queries, no cache-only locks or WP-Cron event as queue authority. Distinct states in section 7. Physical schema/final index details consolidated during DD-08/implementation contract; no DDL written. All durable records remain under DD-01 migration/recovery rules. Avoid personally identifiable address in unrelated logs; protected address needed to dispatch retained per DD-02.

### Confirmation and test isolation

Audience atomically records pending grant/confirmation intent plus durable unique notification outbox (or staged nonpublished state). No successful subscription claim unless pending intent durable. Notification must route to exactly nominated address, only confirmation purpose, no campaign association, no provider-managed marketing launch. Transport for transactional confirmations/test has explicit qualified direct-delivery route and settings under DD-06; no fallback to another route. Recheck intent validity, expiry (48h), supersession, allowed ordinary/new voluntary resubscription, suppression/complaint and cooldown. Do not send expired/revoked confirmations or create replacement intent automatically. Unknown acceptance cannot auto-retry; explicit new user-initiated scoped request follows DD-02 rate rules and supersession. No general contact response from News.

Test-send is deliberate authorized action using one explicit nominated test mailbox, previewed candidate artifact and synthetic safe substitution context; does not add subscriber, alter consent, create campaign jobs or issue real unsubscribe tokens for other subscribers. Captured test routes default during development; actual staged test requires separate explicit authorization and isolated address. Test unsubscribe links must be inert or scoped to isolated fixture, clearly indicated, never modify live recipient state. Qualify provider-specific test route DD-06; unavailable capability blocks test, no direct fallback pretending to test Mailchimp. Shared worker limits and no bypass apply to all actual direct handoffs.

## 6. DD05-05/08 — Scheduler and operational limits

Use one namespaced WP-Cron recurring trigger per site, nominal 60-second interval, created idempotently after lifecycle readiness and cleaned on deactivation. A cron event is an opportunity, not authoritative queue item; each run queries durable eligible due work. Repeated/concurrent/manual callbacks do not create or duplicate jobs. Ordinary page render never directly performs unbounded bulk dispatch. No separate daemon or dependency such as a third-party scheduler plugin required for v1.0. On qualified hosting, operator can configure real system scheduler to invoke WordPress cron at approximately one-minute intervals; document host-specific guidance, never edit global WordPress scheduler configuration automatically or assume shell access. Optional explicitly authorized bounded "Process due work" command invokes identical worker with same clocks, fences, rate limits, permission checks and no bypass of hold/consent. No unauthenticated direct send endpoint. Cron missing/disabled, loopback failure, stale heartbeat or no requests shown as delayed/unavailable with remediation, not claim of exact execution time.

| Limit | Proposed default and bounds |
|---|---|
| Worker concurrency | One active site-wide worker/transport execution path; no parallel direct worker in v1.0 |
| Scheduler opportunity | 60 seconds nominal; no guarantee actual host runs that often |
| Batch items | 20 logical work attempts per run default; configurable 1–50, always bounded by remaining time/rate and host qualification |
| Worker budget | 20 seconds default, maximum proposed 30 seconds; stop starting new work before budget minus qualified call bound; not a hard interruption guarantee |
| Adapter call budget | 10-second target upper bound per direct attempt, configurable only within qualified host/adapter policy and overall run budget. If adapter cannot guarantee finite bounded call, no automatic mode until reviewed. DD-06 must qualify actual timeout behavior, including WP mail hooks. |
| Permit/claim lease | 120 seconds default (greater than worker and call budgets plus recovery grace); never assume expiry means unsent. Config changes require requalification. |
| Direct message rate | 20 attempted direct handoffs per rolling 60 seconds site-wide default, configurable 1–60 with lower transport/host quota prevailing; 1,000 per rolling hour default, adjustable only within qualified sending policy. Count test/confirmation/retry/unknown handoffs too. Not a provider quota or guarantee. |
| Managed launch work | One logical provider launch attempt at a time; separate configured provider API budget and provider readiness, no conversion of remote recipient count into local direct rate. Remote speed may be provider controlled. |
| Retry | Maximum 3 total automatic attempts per logical work, initial then safe retry at 5 and 30 minutes after prior safe failure; honor longer qualified provider throttling, never past expiry/staleness; no immediate loop. |
| Work fairness | Transactional confirmation preferred when due, reserve up to 5 of 20 default batch opportunities (scaled to actual limit); alternate remaining eligible lanes/campaigns by age/due order with bounded round-robin; unused capacity reusable. Test sends do not starve live queue. |
| Delay notice/hold | Due work warning >5 min overdue; review hold after >24h stale launch/worker gap as section 4. Confirmation expiry 48h. |

No assumption these defaults fit every host. Host/provider lower ceilings ALWAYS apply; absent trustworthy rate/timeout and readiness information hold affected adapter or use reviewed explicit configuration. Persist atomic reservation before handoff, charge even uncertain attempt; do not reset rate on process restart, plugin reload, cron retry or provider switch. A call may overrun a PHP deadline or trigger remote side effect; worker budget is admission control, not process killing/recall. If a timeout/worker cannot be bounded safely, hold uncertain work and stop auto takeover. Avoid busy loops and per-recipient scheduler events. Changes to numeric limits apply to future permitted work without altering approved content, cannot increase previously reviewed delivery semantics silently; operational changes recorded and authorized.

Reference qualification workload (synthetic capture only): 10,000 staged unique recipients with overlaps, invalid/suppressed rows and one or more campaigns; verify counts/uniqueness/staging. 1,000 due direct sends through zero-network deterministic stubs, including two competing triggers, delay, rate/retry and interruption cases. Under controlled one-minute schedule and sufficiently fast stubs, target first due opportunity within 2 minutes and 1,000 dispatch classifications within 65 minutes without exceeding any configured limits; measure actual run time, memory, query behavior, outstanding work and missed-trigger recovery. This is a planned synthetic target, not a production estimate/SLA; if host fails, qualify smaller limits or obtain approved adjustment. Slow adapter calls reduce actual throughput; at nominal 20/minute and 1,000/hour ceiling a 10,000 direct campaign cannot complete faster than about 10 hours absent revised approved limits, and may take much longer. Managed provider launch timing distinct. Admin estimate explicitly conditional on queue/rate and qualified host, not prediction of inbox delivery.

## 7. DD05-06/07 — Claim, handoff and outcome contract

### Work states and transitions
| State | Meaning / permissible transition |
|---|---|
| Staged | Work generated but unpublished; no claim until complete approval/queue verification |
| Pending/due | No attempt presently in progress; only when due and approved/eligible claim |
| Claimed | Exclusive logical work claim and site permit/fence; no external effect yet |
| Dispatch-intent/in progress | Durable attempt intent recorded; external side effect may have begun; no other worker may start this work |
| Accepted | Positive normalized provider handoff/acknowledgement; no automatic resend; confirmed delivery is separate evidence |
| Retry-wait | Proven safe nonacceptance or qualified same-operation idempotency; due only after bounded backoff and renewed gates |
| Failed permanent/exhausted | No automatic retry; report cause and safe reviewed disposition |
| Uncertain | Cannot establish acceptance or safe retry; quarantine with correlation/evidence, no auto replay |
| Suppressed/cancelled/expired | No handoff allowed by current policy; terminal for original work unless reviewed recovery establishes new permissible action (not implicit) |

Every transition uses conditional state/generation checks and current site/campaign control. Worker eligible due query cannot alone claim; stage publication, not-before, recipient scope, lifecycle inhibits, rate budget and adapter readiness independently enforced.

### Dispatch sequence
1. Acquire exclusive durable site worker permit with generation and lease via atomic transition; competitor returns without new execution. Heartbeat while bounded. Stale permit without durable in-progress marker may be safely superseded only if fenced old worker cannot start; marker/unknown requires recovery hold. Never overlap ambiguous worker merely because lease expired.
2. Select one permitted due work item (or bounded iterator) and acquire conditional claim including generation. Observe allowed remaining run time and global/site/provider limits.
3. Prepare from frozen artifact and original recipient/origin data. Validate current list/purpose/identity, latest suppression generation, consent, campaign control generation, site inhibit, adapter/configuration, asset/placeholder validity, not-before and expiry. Provider-managed work requires verified target/suppression freshness and exact allowed selection under DD-06. If unavailable, block rather than guess.
4. Commit atomic durable dispatch-intent/attempt and rate reservation with current fence and final eligibility check. Before calling adapter, re-check local current fence/control/recipient suppression at last practical boundary; if changed before actual handoff, record demonstrably unstarted/cancelled or held, no dispatch. Keep gap as small as possible; do not hold DB transaction during transport. A distributed race exists between final check and irreversible handoff: no promise of instantaneous recall or atomic local consent+remote send. Stop/suppression effective for unstarted work at local authority; in-flight outcome tracked. If fence invalid or ambiguous, do not start.
5. Call exactly selected qualified adapter once under attempt correlation. No alternative provider or blind retries inside worker. Validate normalized outcome contract; preserve provider-assigned IDs and sanitized diagnostic. Conditional durable result transition uses fenced identity. If outcome known but DB commit unavailable, recovery marks uncertain; never interpret no record as no send.
6. Release claim/permit after durable terminal/retry transition; process further eligible work within budget. Failure to release not a send permission. Recovery examines durable state and actual evidence; a stale claim that provably never recorded intent and cannot start may return pending; dispatch-intent without conclusive result becomes uncertain and holds unsafe takeover until old process isolated/reconciled.

### Retry classification
Only conclusively safe transient preacceptance failure or qualified provider-enforced idempotency of same logical operation may schedule retry (same logical work/adapter, stable operation idempotency context; new attempt identity). DD-06 defines exact supported evidence and transport behavior. SMTP/WordPress mail do not acquire exactly-once semantics by adding local unique key. Timeout, lost response, crash after intent, transport boolean without adequate semantic evidence, inconsistent response or DB commit loss is uncertain if acceptance could have happened. Do not blindly retry, even if retry count zero.

Permanent invalid destination/configuration, policy/suppression and exhausted safe retries produce classified non-retryable outcome; permanent config issue can hold affected campaign rather than mark every pending recipient failed. Provider rate/temporary rejection may be safely retryable only with known nonacceptance/idempotency and due backoff; honor longer retry-after, remain within approval and expiry. Uncertain operator may reconcile through verified provider evidence, conclude accepted/not accepted only with supporting evidence and explicitly authorize safe continuation if still eligible, or leave unresolved/abandon; never one-click force all uncertain sends. If no authoritative proof, no automatic or routine manual resend of same campaign job. New campaign targeting prior accepted/uncertain audience must warn and require explicit owner review of duplicate risk; no hidden replacement.

## 8. DD05-09 — Reporting, maintenance and recovery

For direct campaigns report approved unique count, staged/queued/pending/retry-wait/claimed/in-flight, accepted, permanently failed/exhausted, uncertain, suppressed/cancelled/expired, and evidence-supported confirmed delivery separate from mutually exclusive work-count bucket (confirmed is not an additive extra). Reconcile counts to approved snapshot and unique logical job identities; materialization incomplete shown Preparing with count, never claim complete. Display attempts/retries separately from unique recipient count. Campaign completion means all work accounted for, may have failure/uncertain exceptions; no success claim or redelivery based on absent inbox evidence. Provider-managed projection: local approved intended count, excluded/current allowed, provider launch status and supported provider-reported counts with identity/source/time; don't manufacture per-recipient jobs or equate provider aggregate to exact local recipients. Tracking/ opens/click metrics excluded.

Operational diagnostics show due backlog, last attempted/successful worker opportunity, next due/retry, configured limits, delay/hold/inhibit reason, per-adapter readiness and sanitized correlation. Distinguish "accepted by transport" from "confirmed delivery" and actual inbox receipt. Safe operator commands via owning service only: pause/resume/stop, inspect/reconcile uncertainty and retry safe work when due. No direct editing job rows. Authorize commands, validate scope/current generation and record actor/time/outcome. Never disclose PII beyond approved permission, raw confirmation/unsubscribe URLs, credentials or message bodies in ordinary logs. DD-07 designs screens/capability matrix.

DD-01 deactivation, upgrade, backup and restore fences persist across restart; do not schedule new work when inactive or schema unready. Explicit recovery quarantine inhibits actual send on copied/restored site independently of copied DB settings, rebuild only derived scheduling state, reconcile remote provider status and withdrawals after backup, preserve uncertain work, validate snapshot/job identities and counts; do not re-materialize approved work into duplicate jobs. DD-02 erasure suppresses first and prevents stale jobs/recovery replay; redact identifying history under approved privacy policy, retain only necessary nonidentifying counts/evidence, never purging a job makes it unsent. Auditable retention review/cleanup must not drop unresolved uncertainty/suppression safeguards without controlled disposition.

## 9. DD05-10 — Planned verification ledger

No tests executed. All fixtures synthetic with controlled clock and no-network transport stubs; later host/provider qualification separately authorized. Q01–Q30 are DD-05 check IDs (distinct from DD-01 qualification matrix by document prefix).

| ID | Scenario / planned acceptance criterion |
|---|---|
| Q01 | Draft/edit/preview/export/test never creates approved campaign or subscriber delivery work. |
| Q02 | Missing prerequisite preview, subject/sender, eligible selection/count, transport, explicit approval or valid schedule blocks publication. |
| Q03 | Overlapping lists dedupe exact identities and retain only approved contributing origins; excluded rows/counts reconcile. |
| Q04 | Stale candidate due to membership/consent/purpose change requires review, no new unseen recipient. |
| Q05 | Interrupted partial snapshot/job materialization stays unpublished; replay creates one logical item per intended recipient. |
| Q06 | Draft/profile/theme/sender/asset or config change after approval does not mutate frozen campaign; unexpected asset change holds as qualified. |
| Q07 | UTC scheduling, DST ambiguity/nonexistent time and timezone change safe; no early handoff; now means due not delivered. |
| Q08 | Duplicate trigger/page reload/manual run and concurrent workers do not duplicate jobs or start same work. |
| Q09 | Missing/delayed scheduler diagnosed; overdue >24h stale case holds; no hidden catch-up or premature send. |
| Q10 | Batch/worker time budget prevents new starts past bounds; slow or unbounded adapter triggers appropriate hold. |
| Q11 | Persistent site rate reservation counts retries/tests/confirmations/uncertainty; restart/competing worker cannot reset. |
| Q12 | Site/campaign fence and pause race: no new start after detected pause, in-flight recorded, safe resume only pending. |
| Q13 | Stop irreversible for unstarted work; no recall claim; reselect provider/change does not silently resend. |
| Q14 | Suppression/erasure after snapshot before handoff blocks affected recipient or scope; new contacts cannot join. |
| Q15 | Case ambiguity/address mutation/purpose/archive changes fail closed; scope intersection for unsubscribe placeholders. |
| Q16 | Crash before committed intent with fenced old worker may safely release claim; no false attempt. |
| Q17 | Crash/timeout after committed intent or lost acknowledgement/result commit classified uncertain; no automatic retry. |
| Q18 | Permit expiry with in-progress marker cannot enable unsafe takeover; explicit recovery disposition. |
| Q19 | Proven transient nonacceptance retries at 5/30 min, obey lower limits/retry-after and maximum 3 attempts. |
| Q20 | Permanent/exhausted/restricted outcomes terminal or appropriate hold; no rapid repeated attempt. |
| Q21 | Unknown provider/operation status blocks retry; authoritative reconciliation evidence can safely resolve without fabricated result. |
| Q22 | Provider launch one logical intent, exact selected snapshot intersection and current reconciliation; no direct duplicate jobs; ambiguous remote result holds. |
| Q23 | Transactional confirmation intent unique, expiring/superseded/throttled/revoked cannot send; no campaign or marketing side effect. |
| Q24 | Test only nominated address, safe fixture placeholders, no audience/campaign/grant mutation or provider fallbacks. |
| Q25 | Fairness with competing campaigns and confirmation work, unused slots reusable, confirmation not starved, all quotas respected. |
| Q26 | Known fixture bucket counts reconcile exactly; confirmed subset distinguished; provider unsupported metrics unavailable; no tracking. |
| Q27 | Migration/deactivation/reactivation/restore quarantine blocks actual dispatch; backup stale withdrawals and attempts reconciled; no replay. |
| Q28 | Sanitized diagnostics/capability checks/authorized operator control; direct bypass attempt rejected. |
| Q29 | 10,000 snapshot / 1,000 stub workload qualification targets, memory/time/query evidence, no exceeding batch/rate or duplicate identities. |
| Q30 | Maintain exact revision/platform/clock/fixture and results; separate staging permission and evidence, no actual sending during development. |

Primary coverage REQ-01.03-03,04-03/04,05-01,06-02–03,08-01–05,09-01–05,10-01–05,11-01–02,12-01–03,13-01–04,14-01–03,16-01–04,17-01–03,18-01–04. Provider, UI and end-to-end gates later; no tests executed and no claim of measured throughput.

## 10. Exit gate and open matters

- O04: WP-Cron / system scheduler trigger, numeric bounds, workload and delay targets approved; actual isolated host and provider timeout/rate feasibility DD-06/08 qualification. If WordPress mail cannot meet required transport/recovery bounds, block automatic adapter operation pending design review rather than silently bypassing bound.
- O03: local audience snapshot and suppression precedence approved DD-02; provider-managed exact selection/count/suppression synchronization DD-06 mandatory.
- O05: confirmation outbox and current intent gates; privacy retention approved DD-02; DD-07 exact UI/key/security.
- O01/O08: full AR-01 source and scope reconciliation before implementation authorization. No automatic authorization of Forms4YT changes.
- DD-06: delivery provider contracts for WordPress mail, dedicated SMTP and Mailchimp, including supported result semantics, idempotency/timeout, configuration identity, actual provider limits, unsubscribe and provider suppression evidence. No external API tests or real sending without separate staging approval.
- DD-07/08: admin/security/operations detail, complete trace/standards and release verification.

**Approval record (17 December 2026):** “I approve DD05-01 through DD05-10, including the proposed policies and verification plan. Finalize DD-05 v1.0 and authorize DD-06 — Delivery Provider Contracts only. Do not write implementation code or modify Forms4YT.” Original blob `00f7fa253a53e5417bf6d74811d9df85a2c37345`, commit `67811a0a7cd938f1f56754ed0f3ca3141d766bc0`. DD-06 alone authorized; DD-07/08 locked; O01/O08 remain pre-implementation blockers. Forms4YT untouched.

No implementation, tests, cron provisioning, provider calls, enrollment or actual dispatch performed.
