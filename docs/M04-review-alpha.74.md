# M04 review · 21 December 2026

**M04 remains open.** Both mail methods passed isolated capture tests. **Run local test** prepares a sample in memory. Only the separate test programs exercise WordPress mail or a local SMTP server. Live sending stays disabled.

## What to do next

1. In the isolated tests, connect the signed Settings request to the selected mailer. Use one sample, one address and no subscriber list. Keep downloads repeatable.
2. Record the attempt before calling the mailer. A double-click or repeated request must show the previous result without sending again. If the reply or final database write is lost, show **Uncertain** and stop. Check these cases with both mailers.
3. I recommend WordPress mail first because it needs no separate SMTP login. Add support for an authorized sender and one nominated real mailbox. Obtain separate approval for the test site, method, address, time window and single attempt before connecting. Check the actual mail path, timing and received message. Keep campaigns off. Dedicated SMTP needs its own approved server and account.

### Why the second step matters

On a disposable site, each method accepted the same signed [local test](../yt-news/includes/class-delivery-test.php) twice and charged one slot. Each rejected a change of mailbox on the repeated request. No mail left the site.

The [shared test allowance](../yt-news/includes/class-rehearsal-budget.php) deliberately permits repeated downloads. A successful reservation alone cannot tell a mailer whether this request has already run.

## Evidence against the plan

The [21 M04 checks](IP-01-implementation-plan-v1.0.md) come from [delivery](DD-06-delivery-provider-contracts-v1.0.md) and [administration](DD-07-administration-security-operations-v1.0.md). Local results apply only to the tested setup.

| Checks | Verified locally | Remaining work |
|---|---|---|
| T01, T30, S15 | [Settings](M04-alpha.69-local-test.md) select one method, reject stale requests and share test limits. | Tie each attempt and its redacted outcome to the exact settings, account and sender. Show readiness separately for each method. |
| T02, T03, T13 | [Campaign](M04-alpha.70-campaign-test.md) and [confirmation](M04-alpha.74-confirmation.md) captures preserved both message bodies for one recipient. Review left consent pending. | Select the confirmation method explicitly. Verify personal unsubscribe links before campaign sending. |
| T04, T05, T06, T07 | [WordPress](M04-alpha.73-wordpress-mail.md) detected changed settings, cleaned up hooks and preserved ordinary mail. Ambiguous results stayed uncertain. | Verify actual handoff and timing. A blocking plugin can exceed the deadline. Keep automatic use disabled. Check Forms mail with M05. |
| T08, T09, T10, T14, S14 | [SMTP](M04-alpha.72-smtp-server.md) used a fresh mailer, checked simulated addresses, verified TLS and classified replies. [Message tests](../tests/editor/test-message.php) rejected header injection. | The host is fixed to `smtp.example.invalid`. Verify real name resolution, connection, certificate and account separately. |
| T11, T12 | [Timeout tests](M04-alpha.71-smtp-timeout.md) covered the whole local SMTP attempt and lost replies. | Demonstrate one committed attempt across repeated requests, interrupted result storage and recovery. |
| S11, S12, S13 | [Login tests](M04-alpha.68-delivery-settings.md) covered restricted access, encryption, tampering, key loss and normal rotation. | Check interrupted rotation, rollback and redaction across exports and logs. |
| T31 | [Campaigns](../yt-news/includes/class-campaigns.php) offer only WordPress mail and dedicated SMTP. | Direct-only scope met. |

## Reviewed build

[Alpha.74](M04-alpha.74-confirmation.md) at `51845b9f9926d8727060636e388dd8182f5c068a` on `m04-email-delivery`. The 79 installer files matched Git. The review checked the existing 1,046 results and repeated the Settings submissions on WordPress 7.0, PHP 8.4.27 and MySQL 8.4.13. No plugin or database changes are required for this review. Existing restore holds remain in force.
