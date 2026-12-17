# YT News — proposed architecture (draft 0.1)

17 December 2026. **Pending owner review.** This is a design document, not a feature claim or permission to send actual email.

## Goals

1. Build an HTML newsletter using the YOOtheme editor and a defined subset of elements.
2. Maintain newsletter lists and subscriptions in WordPress. Support a validated opt-in action from Forms4YT.
3. Deliver campaigns via batched WordPress mail, dedicated SMTP, and a Mailchimp adapter. Additional adapters should not require rewriting the newsletter editor.
4. Distribute as a separate free GPL v3 plugin through GitHub. Follow the site/user locale where appropriate; preserve authored content.
5. Keep YOOtheme core untouched and retain the established minimum 5.0.58/no upper gate policy. Verify actual compatibility upon new releases.

## Architectural decisions for review

| ID | Proposed decision |
| --- | --- |
| N01 | YT News owns subscriber, campaign and delivery state. It operates independently of Forms4YT; Forms4YT is optional for building subscription forms. |
| N02 | Newsletter drafts are private, editable WordPress records associated with YOOtheme layouts. Campaign approval freezes an immutable content revision, subject, sender, and recipient selection. No public page is needed to render or send an email unless the owner explicitly publishes an archive. |
| N03 | Use a separate deterministic email renderer over the supported YOOtheme layout schema, not a screenshot or blind copy of frontend markup. Generate HTML and plain-text alternatives, inline allowed styles, use absolute image/link URLs, and report unsupported elements visibly. No arbitrary JavaScript or remote rendering. |
| N04 | Own normalized subscriber/list membership records and consent evidence; double opt-in by default, verified confirmation, unsubscribe and durable suppression. Imports never silently reactivate unsubscribed contacts. Select a retention policy and implement export/erasure workflows before production. |
| N05 | Forms4YT submits through a narrowly scoped, versioned server-side subscription interface after its validation and spam checks. Require an explicit list, mapped email field and consent input. Do not trust visitor-supplied list IDs or silently interpret general contact submissions as marketing consent. |
| N06 | Delivery is an adapter contract, initially WordPress mail, then dedicated SMTP and Mailchimp. Separate direct-per-recipient delivery from provider-managed campaigns, with explicit provider capabilities and error outcomes. A provider change cannot silently resend a campaign. |
| N07 | Queue individual delivery jobs with atomic claiming, bounded configurable batch sizes and timeouts, retry/backoff for transient failures, a pause/stop control, and idempotency keys. Do not recreate jobs on page reload or retry ambiguous transport outcomes blindly. Recheck suppression immediately before dispatch. |
| N08 | Draft and test-send flow is distinct from campaign launch. Administrator explicitly selects recipients, previews final output, checks counts, approves and schedules a campaign. Test messages go only to a nominated test address. Track accepted, failed, uncertain and confirmed delivery outcomes separately; acceptance is not inbox receipt. |
| N09 | Separate admin permissions, nonce-protected state changes, prepared database operations, sanitized and escaped content, secret redaction, fail-closed provider calls, and no credentials in newsletter HTML or logs. Provide migration/version rollback planning, safe deactivation, and explicit data deletion. |
| N10 | No real campaigns, external API calls, tracking pixels or automatic marketing enrollment during development. Test with local stubs, fixtures, isolated test accounts and explicit staging approval before live sending. Tracking is out of the initial scope. |

## Component boundaries

- **Authoring:** newsletter draft editor, YOOtheme adapter, supported-element manifest, preview and diagnostics.
- **Rendering:** portable email intermediate representation, HTML and text renderers, links, personalization and unsubscribe placeholders; no mail sending.
- **Audience:** subscribers, lists/memberships, permissions, consent, confirmation and suppression.
- **Campaign:** immutable revisions, audience snapshot and approval, schedule and cancellation.
- **Queue:** durable jobs, worker, rate limits, delivery outcome reconciliation.
- **Providers:** WordPress mail, isolated SMTP configuration, Mailchimp integration. Provider-specific authentication and capabilities stay inside adapters.
- **Integration:** optional Forms4YT adapter; dependency detection and version negotiation.
- **Administration:** Dashboard, Newsletters, Subscribers, Mailing Lists, Campaigns, Sending Queue, Settings.

## Renderer qualification

Start with heading, text, image, button and divider plus simple columns. Panel and grid are later bounded additions. Interactive elements such as maps, sliders and accordions require explicit static transformations or are rejected with a clear warning. Preview must use the same rendered output as actual dispatch. Validate supported email clients and mobile layouts with real test mail, not only browser preview. Agree how YOOtheme styling tokens are mapped to email-specific design settings before implementing this adapter.

## Forms4YT integration gate

Forms4YT 1.0.0 is a published stable plugin. Its current source does not expose a generalized subscription action contract. Inspect and qualify an additive extension interface separately; **do not modify Forms4YT 1.0.0 in place**. Version and test a compatible Forms4YT update only after the integration contract is approved. YT News can develop and test its subscription service independently first.

## Implementation stages

| Stage | Deliverable and gate |
| --- | --- |
| 0.1 | Subscriber and list foundation: schema, migration, permissions, consent, suppression and admin tests. No mail sending. |
| 0.2 | Opt-in confirmation and Forms4YT integration contract; additive Forms4YT update separately reviewed. |
| 0.3 | YOOtheme draft authoring and first supported email-rendering subset. |
| 0.4 | Preview, HTML export and deliberately isolated test-send workflow. |
| 0.5 | Approved campaign snapshots, durable queue and WordPress batched mail transport. |
| 0.6 | Dedicated SMTP adapter and safe credential settings. |
| 0.7 | Mailchimp adapter with provider-managed campaigns and suppression reconciliation. |
| 0.8 | Delivery outcomes, reporting, operational recovery, locale integration and acceptance. |
| 1.0 | Reviewed stable release with practical staging evidence and documented limitations. |

## Open decisions before implementation

- Is the default source of truth our local subscriber lists for every provider, or should externally managed Mailchimp audiences be selectable? Reconcile opt-outs in either direction before production.
- What is the approved first newsletter element subset and authoring experience? Decide after inspecting the installed YOOtheme version and its supported extension surface.
- Establish supported WordPress/PHP baseline, database schema, worker strategy, and provider API contracts from official documentation and staged tests.
- Decide presence of a public newsletter archive, multilingual campaigns, subscriber preference centre and analytics; none are required for the initial prototype.

**Next review:** approve or amend N01–N10 and the version 0.1 acceptance scope. No implementation or production sends before the review.
