# M03i · Recover an interrupted campaign rehearsal

Alpha.58 lets an administrator rehearse a worker interruption at two points. The test affects one position in the frozen audience. **New campaign attempts and new test email downloads on the entire site wait for explicit recovery.** The interruption is simulated locally. No email is sent.

Use an isolated HTTPS site with fictional subscribers, outbound mail disabled and a full backup of the database, site files and private keys. Replace [alpha.57](M03-alpha.57-confirmation-email.md) in place. There is no table conversion. Earlier builds cannot interpret the new recovery events. Do not downgrade a site that has recorded a drill. To return to the previous build, restore the matching pre-test backup on an isolated site.

## Try the drill

1. Queue an approved ordinary test campaign with at least two eligible recipients. For a predictable exercise, leave automatic processing off until you finish. An administrator with campaign and rehearsal permissions can open **YT News → Campaigns → Rehearsal queue** and expand **Optional interruption drill**. It appears only while a position is due and site capacity is available. The existing failure drill is a different exercise.
2. Choose one of the two scenarios below. Read and tick the box for that scenario, then press its button. If the next recipient has become ineligible, the queue excludes that position without charging a slot or creating an interruption.
3. Check the audience position, the counts and the earliest recovery time in UTC. You can leave this page. **Review interruption** on the campaign list returns to the affected queue, including when it is on another page.
4. After two minutes choose **Refresh status**. Review what happened, tick the box and choose **Release site hold**. Time passing alone never releases a hold.
5. If the campaign is paused, review the remaining work before choosing **Resume rehearsal**. Other queued campaigns can use new opportunities once the site hold is released. A campaign with no remaining work finishes immediately.

| Scenario | While on hold | After recovery |
|---|---|---|
| **Interrupt before attempt** | One recipient reserved, zero attempts charged | The recipient returns to pending. Eligibility is checked again on resume. |
| **Interrupt after start** | One attempt recorded and one shared slot charged | That position remains uncertain permanently. Further batches skip it. |

**Stop rehearsal** cancels the other pending positions immediately. It leaves the interrupted position on hold until review. Recovery then cancels an unused reservation or records the started attempt as uncertain. The campaign stays stopped. Losing the original approval can prevent a resume without preventing a safe release.

## What is recorded

The queue uses a new event format only for interruption and recovery records. Ordinary batches and prior failure drills replay as before. The event binds the action, operator, original request, approved audience position, time and previous event digest. Existing controls check the signed POST, current account, campaign, queue generation and request ID. The drill additionally requires setup and operation privileges. A stale form cannot advance the queue. An exact repeat returns the prior result without another attempt.

The journal event and the non-autoloaded site option `yt_news_rehearsal_hold_v1` commit in the same InnoDB transaction under the shared site lock. The option contains a campaign reference, request reference and digest. Neither record needs a mailbox, message body or visitor token. Recovery verifies the pair, replays the full campaign history, appends the disposition and conditionally removes the matching site option in one transaction. Failed writes roll back both changes. A missing or mismatched half blocks new work. Do not clear the option or edit the journal manually.

The worker checks the site option against outstanding journal entries before planning a pass. It rechecks the indexed option for every reservation under the site lock. Manual attempts and new test captures check both records. Previously charged, still-valid identical downloads can replay without starting another test. An interruption after start uses one place in the existing rolling limits of 20 attempts per minute and 1,000 per hour. The interrupted attempt stays charged for the remainder of its window. Recovery itself uses no place.

## Limits

This drill exercises the local decisions in DD-05 Q16–Q18, Q21 and Q26. It simulates a missing result by deliberately stopping at a durable boundary. It never starts a transport or claims that a message was accepted or delivered. There is no attempt to classify uncertain work as successful without evidence. Physical process termination during a real handoff, provider reconciliation, production recovery, a durable notification outbox and the large workload qualification remain open. The 100-membership selection limit is unchanged.

## Verification

The [maintainer checks](../tests/editor/README.md) ran on disposable WordPress 7.0 installations with PHP 8.4.28 and MySQL 8.4.13. Editor and campaign tests used YOOtheme Pro 5.0.59. The upgrade exercise began on alpha.57 with three queued campaigns, including a 22-recipient campaign, a second due campaign and a future start. The tests advanced a private clock. Outbound mail and external requests were blocked.

| Coverage | Passed |
|---|---:|
| Existing tests repeated on alpha.58, including the corrected rename comparison | 3,218 |
| Journal replay, interrupted positions, charge accounting and recovery | 85 |
| WordPress upgrade, permissions, timing, competing actions, stop and resume | 66 |
| Failed writes, permission loss and damaged or missing hold records | 21 |
| English desktop Chromium and Dutch touch WebKit | 8 |
| **Total** | **3,398** |

Both interruptions blocked competing manual batches, scheduled work and new newsletter downloads. An attempted release at 119 seconds failed. At 120 seconds a scheduler callback left the hold intact for review. After the operator recovered and resumed, 22 charged attempts reconciled to 21 simulated successes and one permanently uncertain position. A later callback left the same result. A separate stop test ended with one uncertain result, one cancellation and no resumption. Withdrawal before the interruption excluded that recipient with zero attempts.

Rejected option writes and a loss of operating permission before commit rolled back the corresponding event. A mismatched or removed site option blocked both the competing campaign and the recovery command. Restoring the exact matching record in the disposable fixture allowed the original release once.

The first alpha.52 rename upgrade comparison expected only the scheduling fields added in earlier builds. The updated test also checks that all six new recovery fields initially report no interruption. All 68 rename checks passed on the unchanged ZIP in a fresh installation, including exact comparisons of the original audience, approval and journal. The failed run is excluded from the count.

The 20-campaign pass used 5,913 database queries in 4.065 seconds and the final campaign used 404 in 0.218 seconds. The site reconciliation query can scan journal history. The high query count and growing history need measurement at scale. These local timings are not a hosting estimate. Browser checks used intercepted local requests and WordPress styles, with a 390 × 844 touch viewport for Dutch. No physical phone was tested.

PHP lint passed on 105 files. All 1,230 Dutch catalog entries and both public GET forms were checked separately. The plugin archive contains 70 files and is 372,465 bytes. SHA-256 is `89e3b3d1c62f5a9e92802b507075e276b4cb13847a251336a4262fdacf7efecb`.
