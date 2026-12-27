# M06 preparation · Evidence and remaining checks

**Private candidate.** The [editor change](M06-RC3.md) is a narrow exception to the feature freeze for newsletter authoring. The [RC7 results](M06-RC7.md) cover YT News 1.0.0-rc.7 with [YT Forms 1.1.0-rc.2](https://github.com/hankimuye/Forms4YT/commit/2495f2eb4b5251cb53a81691d772abf9482f1540). [RC6](M06-RC6.md) is the upgrade source. The candidate is available for private tests. Public release is pending. This inventory covers 61 requirements and 166 distinct checks. An ID records what needs evidence. A group of passing assertions cannot establish that every case under an ID passed.

The [RC7 run](https://github.com/hankimuye/YT-News/actions/runs/52081149491) passed 489 fresh install, 493 upgrade and 60 lifecycle checks on each of three databases after a MySQL 8.0 retry. The [template check record](M06-RC7.md#intermittent-template-check) describes the initial failure and subsequent test-only refinement. The [separate WordPress checks](M06-RC7.md#installed-theme-checks) cover seven language options, mixed locales and preserved subscriber wording. Native-speaker review remains open.

The [isolated RC6 run](https://github.com/hankimuye/YT-News/actions/runs/52076908198) passed 489 fresh install, 493 upgrade and 60 lifecycle checks on each database with a substitute theme. The [installed theme checks](M06-RC6.md#installed-theme-checks) used YOOtheme Pro 5.0.59 with the newsletter body, dynamic post mappings, template reuse and responsive email previews. The site owner subsequently confirmed that the Pro presets loaded on Paper Calf. Actual email-client checks remain open.

The [isolated RC5 run](https://github.com/hankimuye/YT-News/actions/runs/52046999577) passed 489 fresh, 493 upgrade and 60 lifecycle checks per database using WordPress 7.0, PHP 8.3.6, a substitute theme and blocked outbound mail. Separately, the private WordPress site with YOOtheme Pro 5.0.59, PHP 8.4.27 and MariaDB 11.8.9 exercised the actual Grid and List controls. Chromium checks covered the default and narrow preview at six widths with a 1,200 × 600 image. Physical device and real mailbox checks remain open.

The [isolated RC4 run](https://github.com/hankimuye/YT-News/actions/runs/52043163580) passed 473 fresh, 477 upgrade and 60 lifecycle checks on each of three databases. Those runs used WordPress 7.0, PHP 8.3.6, synthetic readers, a theme substitute and blocked outbound mail. A separate recorder logged 1,000 distinct handoffs. PHP 8.5.14 covered syntax and selected suites. RC4 also passed 200 local SMTP checks. Earlier private RC3 theme checks used YOOtheme Pro 5.0.59, WordPress 7.0, SQLite and PHP 8.4.29. Keep these environments separate when assessing compatibility.

## Release decisions still open

| Area | Required observation or decision |
| --- | --- |
| Installation | Record the exact candidate, host, runtime, database and theme combinations tested and supported. [CR-02](CR-02-database-compatibility-staging.md) added an 8.0 family target alongside MySQL 8.4 and MariaDB 10.11. The [three RC7 database runs](M06-RC7.md) cover isolated installations. They cannot establish how an individual host, mail service or theme configuration will behave. [Alpha 46](M02-alpha.46-builder-upgrade.md) records the owner's move to YOOtheme 5.0.59 for active editing. Keep older draft rendering separate. |
| Recovery | A restored site must remain isolated until independent records account for later withdrawals, erasures and all accepted or uncertain attempts. Require zero repeat handoffs. Missing records, keys or a mismatched backup must prevent release of the affected work. |
| Actual delivery | Verify a nominated recipient, authorized sender, selected mail path, TLS where applicable, time bounds and the received message. Compare both MIME parts with the approved content and check list and global withdrawal. Confirm site-specific notices, retention, identity and backup policy before production use. |
| Rendering and usability | Record real phone and desktop editor results, signup, confirmation, subscriber pages and withdrawal. Record client and OS versions, image loading on and off, light and dark mode, readable text, links and layout. DD-03 targets Gmail web and mobile, Apple Mail on macOS and iOS, Outlook classic and new or web, and Thunderbird. |
| Scope and approval | Keep the [feature freeze](M05-alpha.129-article-review.md). Review the exact installer, licences, support matrix, inherited gaps and candidate acceptance separately from public release. The [M01](M01-acceptance-M02-entry.md) and [M02](M02-acceptance-M03-entry.md) acceptance notes and [M03 completion review](M03-completion-review.md) describe earlier builds. A Forms candidate is a separate product decision. No connected operation follows from this ledger. |

## Evidence by primary milestone

“Local” means the cited isolated result was observed on its recorded revision. “Partial” means the cited result covers part of the required scenario. “Open” means no complete candidate result is attached. “Conditional” applies only to the stated option. For exact versions, fixtures and any original failures, follow the linked records. Reassess inherited evidence when behavior or dependencies change. The check definitions are in [DD-01](DD-01-platform-composition-storage-lifecycle-v1.0.md) (P), [DD-02](DD-02-subscribers-lists-consent-privacy-v1.0.md) (A), [DD-03](DD-03-yootheme-authoring-email-rendering-v1.0.md) (R), [DD-04](DD-04-yt-forms-integration-v1.0.md) (F), [DD-05](DD-05-campaign-management-delivery-queue-v1.0.md) (Q), [DD-06](DD-06-delivery-provider-contracts-v1.0.md) (T) and [DD-07](DD-07-administration-security-operations-v1.0.md) (S).

| Owner | Checks | Evidence and limit |
| --- | --- | --- |
| M01 | P02 P03 P17 | Partial. [Foundation](M01-consolidated-verification-alpha.42.md), [builder](M02-alpha.46-builder-upgrade.md) and [paired tests](M05-staging-acceptance.md) cover missing peers and separate permissions. Check combined holds on the target system. |
| M01 | P04 P05 P07 P08 P09 P10 P11 P12 | Local. [Lifecycle and storage](M01-consolidated-verification-alpha.42.md) covered isolated initialization, prefixes, races, rollback, migration and reinstall. [Alpha 130](M05-staging-acceptance.md) also exercised replacement and preservation of records. |
| M01 | P06 A04 | Local. [Campaign approval](M03-alpha.49-rehearsal-approval.md) and [audiences](M03-alpha.48-audience-verification.md) cover private saved copies and an overlapping selection. |
| M01 | P13 S24 | Partial. [Fixture retirement](M01-alpha.41-retirement.md) and [alpha reset](M05-alpha.121-full-reset.md) are test tools. [Release controls](M05-alpha.130-release-review.md) disable them. Verify the final retention and deletion policy independently of test cleanup. |
| M01 | A01 A02 A03 A05 A06 A18 A19 A20 | Local. [Audience ledger](M01-consolidated-verification-alpha.42.md) covers collisions, international domains, list changes, mixed imports, fictional legacy evidence and competing requests. |
| M01 | A07 A08 A09 A10 A11 A12 S07 S09 | Local. [Consent and replay](M01-consolidated-verification-alpha.42.md) and [paired requests](M05-staging-acceptance.md) tested pending status, nonce and token handling, concurrent requests, withdrawal and throttling. |
| M01 | A13 A14 A15 A16 A17 S08 | Partial. [Withdrawal](M04-alpha.93-unsubscribe.md) and [consent evidence](M01-consolidated-verification-alpha.42.md) cover scoped and global blocks, invalid links and fresh consent. Verify the contact route and received links on the intended site. |
| M01 | A21 A22 A23 A24 S21 S22 | Partial. [Privacy ledger](M01-consolidated-verification-alpha.42.md) records scoped export, correction, holds, erasure, expiry and retained blocks. Exercise post-backup erasure, key custody and current controller policy. |
| M01 | P15 S01 S02 S03 S04 S05 S20 | Partial. [Administration checks](M01-consolidated-verification-alpha.42.md) covered roles, request conflicts, invalid input and redaction. Recheck newer actions, exports, diagnostics and host logs on the candidate. |
| M02 | R01 R02 R03 R04 R24 | Partial. [Private editor](M02-alpha.43-private-editor.md) and [theme transition](M02-alpha.46-builder-upgrade.md) cover the builder and draft preservation. Check an ordinary page, unrelated extensions and protected URLs on each supported installation. |
| M02 | R05 R06 R07 R08 R09 R10 R11 R12 R13 R14 R15 R16 R19 | Partial. [Layouts](M02-alpha.44-newsletter-layouts.md) and [renderer](M02-alpha.45-email-rendering.md) provide structural, HTML, text and asset fixtures. Repeat relevant cases for linked articles, RTL, size limits and real media. |
| M02 | R17 R18 R20 S06 | Partial. [Preview and email](M02-alpha.45-email-rendering.md), [campaign approval](M03-alpha.49-rehearsal-approval.md) and [article review](M05-alpha.129-article-review.md) cover preview isolation and immutable content. Verify a received copy against the same approval. |
| M03 | Q01 Q02 Q03 Q04 Q05 Q06 Q07 S16 | Partial. [Rehearsal approval](M03-alpha.49-rehearsal-approval.md), [delivery approval](M04-alpha.96-newsletter-approval.md) and [limits](M03-alpha.62-limits.md) cover audience, schedule and immutable choices. Recheck interrupted creation and ambiguous times. |
| M03 | P16 A26 Q08 Q09 Q10 Q11 Q12 Q13 Q14 Q15 S17 S18 | Partial. [Queue review](M03-completion-review.md) and [background delivery](M04-alpha.116-background-delivery.md) cover due time, pause, worker budget and consent rechecks. Real scheduler delays, races and slow adapters remain host-specific. |
| M03 | Q16 Q17 Q18 Q19 Q20 Q21 S19 | Partial. [Interruption drills](M03-alpha.58-interruption-recovery.md) and [worker tests](M04-alpha.116-background-delivery.md) distinguish temporary refusals, final failures and uncertain results. Verify recovery without replay after restoring durable state. |
| M03 | Q23 Q24 Q25 Q26 Q28 | Partial. [Confirmation queue](M03-alpha.63-confirmation-queue.md), [allowances](M04-alpha.102-sending-limits.md) and [delivery reports](M04-alpha.108-delivery-reports.md) address test recipients, rates and result counts. Confirm competing work and redaction under the final configuration. |
| M03 | Q29 | Partial. [Capacity](M03-completion-review.md) records the agreed 5,000 subscriber and 1,000 recipient limits. [Alpha 130](M05-staging-acceptance.md) recorded 1,000 distinct handoffs locally. Record resource bounds on the chosen host. DD-05's earlier 10,000 snapshot target is outside the agreed site limit. |
| M04 | T01 T02 T03 T13 T30 S15 | Partial. [Mail routes](M04-alpha.78-mail-routes.md) and [personal messages](M04-alpha.97-individual-emails.md) cover isolated addressing and both message bodies. Verify the actual sender, selected account, substitutions and nominated test inbox. |
| M04 | T04 T05 T06 T07 | Partial. [Mail plugin tests](M04-alpha.79-mail-plugins.md) cover WordPress hooks, changed routes and uncertainty. [Earlier owner receipt](M04-alpha.78-mail-routes.md) used native mail with WP Mail SMTP off. Recheck the effective route, timing and unrelated mail. |
| M04 | T08 T09 T10 T11 T12 T14 S14 | Partial. [TLS fixtures](M04-alpha.78-mail-routes.md) and [deadlines](M04-alpha.71-smtp-timeout.md) exercised replies, failed authentication and lost acknowledgements locally. Real DNS, certificate, account, interruption and total time still need route-specific evidence. |
| M04 | S11 S12 S13 | Partial. [Credential tests](M04-alpha.68-delivery-settings.md) and [interim review](M04-review-alpha.74.md) cover key loss, tampering and normal rotation. Require interrupted rotation, rollback and end-to-end redaction evidence. |
| M04 | T31 | Local. The [transport review](M04-review-alpha.74.md) found only the two direct routes. Check the final package again with S26. |
| M05 | F01 F02 F03 F22 F23 S10 | Local. [Dependency tests](M05-staging-acceptance.md) retained the stable Forms archive and exercised both load orders, missing and incompatible peers, downgrade and stale requests. |
| M05 | F04 F05 F06 F07 F08 F09 F10 F11 F12 F13 F24 F25 | Partial. [Builder and form fixtures](M05-staging-acceptance.md) covered the two signup modes, ordinary contact isolation, mapping, stale tokens, locale, keyboard and Forms regressions. Confirm saved mappings and mobile appearance on the installed theme. |
| M05 | F14 F15 F16 F17 F18 F19 F20 F21 F26 | Partial. [Anonymous journeys](M05-staging-acceptance.md) cover validation, minimal data, duplicate and suppressed requests, captured confirmation, mixed outcomes and withdrawal. Connected challenges, inbox evidence and staging cleanup remain separate. |
| M06 | P01 | Partial. [RC7 database runs](M06-RC7.md) cover fresh installs and upgrades with WordPress 7.0. Compare the [entry targets](Q0-entry-qualification-record-v0.2.md) with the final supported runtime, client and theme combinations. Include transaction and unsupported-mode checks. |
| M06 | P14 A27 Q27 S23 | Partial. [Rehearsal recovery](M03-alpha.64-restore.md) covered a later withdrawal. [RC2](M06-RC2.md) repeated the Alpha 131 checks for later suppression, a missing key, stale markers and accepted and uncertain attempts. Full-site migration with later erasures, deactivation during recovery and independent provider records still require evidence. |
| M06 | R21 | Partial. [RC4 captures](M06-RC4.md) compare decoded WordPress, SMTP and downloadable previews. Four synthetic personalized copies preserved the approved content and separate withdrawal links. Check MIME decoding, sender, destinations and permitted substitutions through each approved real route. |
| M06 | R22 | Open. [Browser previews](M05-staging-acceptance.md) cannot establish actual mail client rendering. Record the client matrix above. |
| M06 | R23 | Conditional. Leave one-click headers unavailable without independent authentication and protocol qualification. Ordinary HTML and plain text unsubscribe still require verification. |
| M06 | S25 | Partial. [RC2](M06-RC2.md) checked English and Dutch layouts, catalog placeholders and narrow screens. [RC7](M06-RC7.md) checked seven language choices, regional fallbacks, preserved consent wording and mobile footers. Check native wording, keyboard and RTL flows. |
| M06 | S26 | Partial. [Direct routes](M04-review-alpha.74.md) and [scope](CR-01-direct-delivery-scope-amendment.md) define the boundary. The [RC7 package review](M06-RC7.md) includes targeted file and marker checks. Review the final code paths for managed interfaces, jobs and tracking. |
| M06 | P18 Q30 S27 | Partial. The [RC7 test record](M06-RC7.md) binds the archive to its source, test environment, deviations and limitations. Review the remaining evidence and record the owner’s decision. Keep connected testing and release approval separate. |

## Requirement index

The labels summarize [REQ-01 v1.1](REQ-01-requirements-baseline-v1.1.md). The IDs preserve the mappings in [DD-08 section 5](DD-08-design-consolidation-pre-implementation-review-v1.0.md). Every active check has one primary owner above under [IP-01 section 5](IP-01-implementation-plan-v1.0.md), even when several requirements depend on it. For the last three requirements retain the additional ledger, release gate and recorded approvals respectively. The section 13 Mailchimp requirements and checks A25, Q22 and T15–T29 are deferred by [CR-01](CR-01-direct-delivery-scope-amendment.md). Read A17, Q13 and Q21 within the local and direct scope. [CR-03](CR-03-newsletter-templates-and-posts.md) adds the [template](M05-alpha.123-newsletter-templates.md), [article](M05-alpha.124-builder-articles.md) and [refresh](M05-alpha.129-article-review.md) scenarios without renumbering the baseline. Keep [subscriber page](M05-alpha.128-subscription-pages.md) and [wizard](M05-alpha.122-first-newsletter.md) results alongside the inherited tests.

| Requirement | Subject | Checks |
| --- | --- | --- |
| REQ-01.01-01 | Distribution and licence | P01 P05 P18 S01 S27 |
| REQ-01.01-02 | YOOtheme minimum and safe failure | P02 R03 R04 R24 |
| REQ-01.01-03 | Supported installations | P01 P17 P18 |
| REQ-01.01-04 | Optional Forms dependency | P03 F02 F03 S10 |
| REQ-01.02-01 | Private builder round trip | R01 R02 R04 R24 |
| REQ-01.02-02 | Supported elements and warnings | R05 R06 R07 R08 R19 |
| REQ-01.02-03 | Style mapping | R09 R10 R20 |
| REQ-01.03-01 | Private drafts and sender | R01 R02 R17 |
| REQ-01.03-02 | Starter content and columns | R05 R06 R07 R08 |
| REQ-01.03-03 | Independent approved revision | R20 Q06 |
| REQ-01.04-01 | Deterministic HTML and text | R05 R10 R11 R15 |
| REQ-01.04-02 | Inline styles and absolute URLs | R09 R12 R13 R14 |
| REQ-01.04-03 | Preview and export fidelity | R17 R21 T03 |
| REQ-01.04-04 | Footer and unsubscribe | A13 A14 A15 R15 R16 R23 S08 |
| REQ-01.04-05 | Email client rendering | R22 |
| REQ-01.05-01 | Identity and deduplication | P07 A01 A02 A03 A20 Q03 |
| REQ-01.05-02 | Subscriber administration | S01 S02 A21 |
| REQ-01.05-03 | Safe import | A18 A19 A20 |
| REQ-01.06-01 | List membership | P06 P07 A04 A05 |
| REQ-01.06-02 | Explicit audience and overlap | A04 Q03 Q15 |
| REQ-01.06-03 | List changes and history | A05 A26 Q14 Q15 |
| REQ-01.07-01 | Subscription contract | F03 F10 F14 F15 F16 |
| REQ-01.07-02 | List and field mapping | F04 F07 F09 F10 F11 F12 F13 |
| REQ-01.07-03 | Stable Forms compatibility | F01 F22 F23 F25 F26 |
| REQ-01.07-04 | Contact form isolation | F05 F06 F08 F19 F20 F21 |
| REQ-01.08-01 | Double opt-in | A07 A08 A09 F16 F17 Q23 |
| REQ-01.08-02 | Consent evidence | A06 A09 A10 A11 A12 S07 S09 |
| REQ-01.08-03 | Withdrawal and suppression | A13 A14 A15 S08 |
| REQ-01.08-04 | Resubscription after withdrawal | A16 A17 A18 A19 F18 |
| REQ-01.08-05 | Privacy policy and retention | A21 A22 A23 A24 A27 S21 S22 |
| REQ-01.09-01 | Separate test send | Q01 Q24 T13 |
| REQ-01.09-02 | Approval and selection | Q02 Q03 Q04 S16 |
| REQ-01.09-03 | Frozen campaign | Q05 Q06 Q15 T01 |
| REQ-01.09-04 | Scheduling and stop controls | Q07 Q09 Q12 Q13 S17 |
| REQ-01.09-05 | Transport change | Q13 Q21 T01 |
| REQ-01.10-01 | Atomic job claims | P07 P08 Q05 Q08 Q16 Q18 |
| REQ-01.10-02 | Batch and time limits | Q10 Q11 Q25 Q29 T07 T12 |
| REQ-01.10-03 | Bounded retry and uncertainty | Q17 Q19 Q20 T04 T10 T11 |
| REQ-01.10-04 | Last consent check | A11 A26 Q14 Q15 |
| REQ-01.10-05 | Interrupted work | Q12 Q17 Q18 Q21 Q27 S18 S19 |
| REQ-01.11-01 | WordPress delivery | T02 T04 T05 T06 T07 Q29 |
| REQ-01.11-02 | Acceptance and failure labels | T04 T30 Q26 S20 |
| REQ-01.12-01 | Dedicated SMTP isolation | T08 T09 T14 S11 S12 S14 |
| REQ-01.12-02 | SMTP failure handling | T09 T10 T12 T14 S13 S14 |
| REQ-01.12-03 | Nominated test | Q24 T13 S15 |
| REQ-01.14-01 | Outcome reporting | Q26 T30 S18 |
| REQ-01.14-02 | Actionable diagnostics | R07 Q28 S05 S18 S19 S20 |
| REQ-01.14-03 | No tracking | R12 R13 R21 Q26 T31 S26 |
| REQ-01.15-01 | Administration | S01 S02 S16 S17 |
| REQ-01.15-02 | Locale and authored text | R06 R16 F24 S25 |
| REQ-01.16-01 | Privileges | S01 S02 S03 S04 |
| REQ-01.16-02 | Input and output handling | R11 R12 R18 F11 S05 S06 S07 |
| REQ-01.16-03 | Redaction and secrets | P15 T30 S11 S12 S20 |
| REQ-01.16-04 | Independent readiness checks | P17 Q02 Q14 T01 S02 S07 S14 S17 |
| REQ-01.17-01 | Migration and recovery | P09 P10 P14 A27 Q27 S23 |
| REQ-01.17-02 | Lifecycle and deletion | P11 P12 P13 Q27 S24 |
| REQ-01.17-03 | Scheduler limitations | P16 Q09 Q10 Q29 S18 |
| REQ-01.18-01 | Development isolation | P04 R24 F26 Q30 T30 S27 |
| REQ-01.18-02 | Traceability | P18 Q30 S27 |
| REQ-01.18-03 | Stable release qualification | P18 R22 F25 F26 Q29 Q30 T30 S23 S27 |
| REQ-01.18-04 | Approval history | P18 Q30 S27 |
