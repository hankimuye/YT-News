# Alpha 112 · One confirmation for group delivery

Install over Alpha 111. Close any group review left open during the upgrade and reopen the mailing. Prior results stay in place. An old confirmation cannot start a new send.

## Send and follow progress

1. In **Review and send**, expand **Send to a small group**. Enter 2 to 20 confirmed addresses from the saved selection in the order you want to send. Choose **Review group delivery**. The preliminary checks send no email.
2. Check the subject, sender, reply address, delivery method and every selected address. The button gives the exact number covered by the confirmation. Choose **Back without sending** to cancel.
3. To send real emails, tick the final box and press the send button once. When more than five copies remain, leave the tab open. Each batch covers at most five people. The progress bar shows the total accepted by the mail service after each batch. This count includes copies accepted before a pause. Inbox delivery remains unconfirmed.
4. Choose **Open mailing** when finished. Under **Show individual results**, recipients follow the original order. **View recipients and results** shows the addresses privately while the approval is current. Reports omit addresses.

For a group of twelve, the usual progress is 5, 10 and 12 accepted. A site limit or a slow handoff can shorten a batch. With five or fewer copies left, the standard confirmation sends one batch and returns to the mailing. Without JavaScript the standard form offers at most five at a time, with a separate confirmation for each batch.

## When delivery pauses

- **Pause delivery** stops the next batch. The current batch can still finish. Closing the tab also stops further batches. No background job takes over.
- Reopen the mailing under **Newsletters → Saved mailings** in Easy or **Campaigns → Open campaign** in Advanced. Let the current batch finish and check the results. Only the original administrator can choose **Review remaining recipients** and confirm the waiting copies. The membership and order stay fixed.
- A short wait for a sending slot shows a local restart time. The page can continue automatically within the original ten-minute window. If the wait is too long, reopen the mailing later and review the remaining copies.
- Changes to consent, settings, access or the saved selection can stop delivery. Check the current approval before continuing. An uncertain, pending or failed attempt blocks the rest of that mailing. If the connection drops, check the mailing and the mail log before acting. YT News never retries a handoff automatically.

## Implementation

The automatic form and single-batch fallback have distinct WordPress nonces. Each authenticated admin POST remains limited to five copies and uses the existing per-recipient reservation and final consent checks. The server issues a continuation only for a verified, accepted prefix. The next request is bound to the exact result record, the original session, mailing, sender, recipients, restore revision and review time. The client holds continuation data in memory, sends no addresses in a continuation and schedules no retries. It cancels the next timer on pause or page exit.

The existing signed delivery record is unchanged. Full-list delivery and scheduled newsletter sending stay disabled. The separate **Check a small group** simulation remains limited to two to five participants.

## Verification

The [isolated tests](../tests/editor/README.md#one-confirmation-for-group-delivery) ran against the extracted installer. PHP 8.3.0-dev from WordPress Playground ran the plugin code with local doubles for WordPress, database operations and mail. The JavaScript tests used Node with simulated controls, timers and requests connected to the PHP fixture.

| Suite | Passed | Coverage |
| --- | ---: | --- |
| PHP delivery and upgrade | 40 | Ordered groups through 20, no-script fallback, stale forms, changed consent or permissions, quota waits, uncertain outcomes and an Alpha 111 upgrade |
| JavaScript controller | 20 | One confirmation, progress, Dutch pause and resume, double submission, page exit, slot waits, missing and malformed responses |
| Total | 60 | All handoffs went to the local recorder |

All 110 plugin PHP files passed syntax parsing. The Dutch catalog has 2,114 translated messages. The 118 installer files match the plugin source. The full WordPress, MySQL and YOOtheme integration suite, browser rendering and external mail delivery were not verified for this build.

Installer SHA-256

`a931875092172af4bf0a96694fcc1a2c4a4ae0dbd35fce3d2e78d3980e1fbf89`
