# Alpha 116 · Background delivery and scheduling

Install over Alpha 115 on an isolated test site. Reopen any outstanding confirmation pages. A mailing that has already started from an open page keeps its existing delivery method. Earlier results and completed checks carry over. No database migration is needed.

## Queue a mailing

1. Open **Newsletters → Saved mailings → Open mailing** in Easy mode or **Campaigns → Open campaign** in Advanced mode. Choose **Review and send** and review one subscriber, a group or the full saved selection of up to 1,000 people.
2. Keep the page open through the automatic checks. These checks send no email. The checks and delivery share the site limits. With the default allowance, plan for about an hour of checks for a new 1,000-person selection and another hour for sending on a regularly scheduled site.
3. On the private confirmation page check the sender, subject, delivery method and addresses. Within ten minutes, expand **Send in the background or schedule for later**. Choose the next WordPress batch or enter a future date and time in the site time zone. The plugin rejects local times that occur twice or do not exist when clocks change.
4. Tick the separate authorization and choose **Queue newsletter**. This permits real email to the reviewed recipients. After the status is **Queued** you can close the page. Closing the browser has no effect on queued work.
5. Reopen the saved mailing to refresh progress or use **Reports → Newsletter deliveries**. The report shows the original start time, current state, accepted count and individual outcomes. An accepted message can still fail to reach the inbox.

## Pause, cancel and recover

- **Pause delivery** stops subsequent batches. A copy already in progress may finish. Only the original administrator can resume the reviewed mailing. Resuming keeps the original recipient order, completed outcomes and any retry delay.
- **Cancel remaining delivery** permanently closes unstarted work. It cannot recall accepted copies.
- WordPress checks due mail once per minute when WP-Cron runs. On a quiet site, a visit or an existing site scheduler may be needed. A warning appears after five minutes of delay. More than 24 hours overdue pauses the mailing for explicit review. If the scheduled event is missing, review the status, pause and resume to register a new event.
- The worker checks the original administrator, saved mailing, delivery settings, completed checks and recipient consent. It skips a verified withdrawal. If only some approved list memberships remain before preparation, the links apply only to those remaining memberships. A change during preparation can stop the handoff.
- A confirmed temporary SMTP refusal can be retried after five minutes and then 30 minutes, with at most three attempts in total. A permanent refusal closes that recipient. A missing final result or interrupted handoff puts the mailing on hold. Inspect the mail log before taking further action. The worker never automatically resends a copy with an uncertain outcome.

## Implementation and verification

One signed record per mailing is shared by foreground and background delivery. It stores the reviewed positions, authorization metadata and outcomes without email addresses, message bodies or unsubscribe links. The cron event contains the mailing ID, generation and operator ID. The worker runs without logging in as the sender. Pause, cancellation and reactivation invalidate old callbacks. A restore hold or deactivation disarms queued events.

Each callback can process up to 20 positions. It stops starting new copies after a 20-second work budget. The site allowance defaults to 20 handoffs per rolling minute and 1,000 per rolling hour. A durable pending result and the allowance reservation are recorded together before calling the mail adapter. A fresh check precedes the handoff. The database transaction ends before transport I/O.

The [offline suites](../tests/editor/README.md#background-delivery-and-scheduling) ran against the extracted installer. The recorder received 1,000 distinct copies in the confirmed order across 50 simulated one-minute opportunities, including a duplicate-callback check. The last batch started 49 simulated minutes after the first. Actual timing depends on the scheduler, host and mail service.

| Offline suite | Checks passed |
| --- | ---: |
| Scheduled delivery to 1,000, including competing confirmations and final reports | 7 |
| Scheduling, permissions, consent, interruptions and recovery | 21 |
| Signed queue, current consent and transport responses | 26 |
| Foreground groups and Alpha 115 upgrade | 45 |
| Saved and manual recipient selection | 43 |
| Reports and mailing history | 14 |
| HTML and plain-text personalization for 1,000 recipients | 3 |
| **Total** | **159** |

The run used PHP 8.3.0-dev from WordPress Playground, a simulated clock, WordPress and database test doubles and a local recorder. The PHP build lacks Sodium, so the link tests used local token fixtures. The package contains 120 files, including 112 PHP files that passed syntax checks. The Dutch catalogs contain 2,169 translated messages.

Live WP-Cron timing, database concurrency, the browser workflow with YOOtheme, production unsubscribe tokens and connected mail acceptance still need qualification. No live messages were sent. This alpha does not change Forms4YT or authorize a public release.

Installer SHA-256

`c3e7c8192d95f86b6e542e22182a5dc734f8f52ecf0d1af9303560ed16d78778`
