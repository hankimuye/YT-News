# M03n · Queued test confirmations

A test confirmation can now wait in a queue until an administrator or the automatic rehearsal worker processes it. The simulation verifies that the request still qualifies and records the outcome. It sends no email. The subscriber still has to confirm through the original visitor link.

## Try it without a campaign

1. On an isolated HTTPS test site, open **YT News → Subscribers**. Choose **Consent** for a fictional `.invalid` address with a pending membership and a published notice. Enable request protection if it has not been initialized.
2. Check the agreement box for that list and select **Queue test confirmation**. Keep the private link from the resulting page if you intend to use the visitor flow later. The plugin cannot retrieve the link after you leave this page.
3. Reload the page. Under **Latest confirmation rehearsal**, select **Simulate confirmation now**. The notice changes to **Simulated**. The subscription stays pending.
4. Open the saved link and review the notice. Only the visitor's explicit confirmation grants test consent for that list and notice version. If you confirm before processing the queue, the simulation is skipped and uses no test slot.

The original **Create test confirmation link** control still offers an [immediate private email download](M03-alpha.57-confirmation-email.md). That choice creates no queued simulation. Both paths use the existing request protection, including a 15-minute cooldown per scope, a maximum of three requests per address in 24 hours and a 48-hour expiry.

## Automatic processing

To process queued requests automatically, enable **Automatic rehearsals** in the campaign queue. The automatic worker still needs its usual campaign and approval storage. It can process a queued confirmation while there is no due campaign. Manual processing is available independently.

Each scheduled opportunity checks up to five queued confirmations, oldest first. A successful simulation uses a shared test slot. Test captures and simulated confirmations together can use five slots per rolling minute and 50 per hour. They also count toward the site limits of 20 attempts per minute and 1,000 per hour. Campaigns can use the remaining capacity.

A full test window leaves a request queued. An expired, replaced, withdrawn, already confirmed or otherwise ineligible request is skipped without a charge. An unresolved interruption blocks attempts across the site. No retry creates a new confirmation link. The worker reports simulated and skipped confirmations separately from campaign attempts.

## What is stored

The visitor assertion, pending intent and single linked notification are written in one transaction. The new record uses the existing local consent table. It holds a keyed check of the reviewed request and no message body, address copy or reusable visitor token. The check covers the original mailbox, list, consent notice, request, operator, site and expiry. The actual message is validated at creation. Subsequent processing simulates an attempt using that check. It cannot reconstruct an email for delivery.

The worker and manual controls lock the subscriber and job, recheck current eligibility and record the outcome and receipt in one transaction. Receipt data contains no mailbox or visitor token. A failed write rolls back both changes. A completed notice has no active proof and cannot run again. Notification history is separate from campaign eligibility evidence. Private export includes the status without the proof, and verified erasure removes the record. Expiry cleanup clears old queued proofs without increasing the reported consent count.

## Verification

The [maintainer tests](../tests/editor/README.md) use WordPress 7.0, PHP 8.4.29, MySQL 8.4.13 and YOOtheme Pro 5.0.59. All addresses were synthetic and outbound delivery was disabled.

| Scenario | Observed outcome |
|---|---|
| Six confirmations and a 22-person campaign | The first minute processed five confirmations and 15 campaign positions. The next processed one confirmation and seven campaign positions. |
| A manual action during the automatic receipt write | The second process could not claim the same notice. Repeated callbacks added no attempts. |
| Failed request, receipt or completion write | No partial request, extra charge or false success survived. |
| Interruption hold | Both queues waited for explicit recovery. |
| Visitor confirmation before or after processing | Only the explicit visitor action established the grant. |
| English Chromium and Dutch touch WebKit | The controls fit the viewport. The private link disappeared on reload, and the outcome persisted. |

| Coverage | Passed |
|---|---:|
| Regression checks, including the [subscriber and campaign limits](M03-alpha.62-limits.md) | 3,629 |
| Additional expiry and rollback checks | 6 |
| Manual processing, consent changes, export and erasure | 30 |
| Scheduled processing, shared capacity and competing requests | 19 |
| Desktop and touch controls | 10 |
| **Total** | **3,694** |

The 71 plugin files in `YT_News_0.1.0-alpha.63.zip` match the candidate source. The archive has 382,267 bytes and SHA-256 `2152bbd777a3bbb26221f5a73a8d446ad57af8652e5b2245e0dd02c99befde45`.

This increment covers the offline confirmation and scheduling cases in DD-05 Q23 and Q25. Restore safeguards and readiness for an actual delivery adapter require separate verification. The release includes no live transport, provider integration or changes to YT Forms.
