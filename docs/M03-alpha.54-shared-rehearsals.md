# M03f · Shared campaign rehearsals

## Using the queue

Back up the isolated site's database, plugin files and private keys. Replace alpha.53 in place. No new table or setup step is required. Existing queues, approvals and the site-wide automatic setting carry over. Keep outbound mail disabled and use synthetic data only.

Under **YT News → Campaigns**, users with campaign control see the status and remaining recipient count after queue storage has been initialized. Remaining work includes pending positions and scheduled retries. Use **Rehearsal queue** to see details for that campaign. **Older campaigns** and **Newer campaigns** page through 20 drafts at a time. Renaming a campaign from an older page returns to that page.

If automatic rehearsals are on, the campaign detail screen shows totals for the most recent automatic check across the site. **Recipients checked** counts positions processed across campaigns. The same person in two independent campaigns can count twice. **Simulated attempts** excludes positions that no longer qualify. Manual actions appear in the individual campaign history. The automatic figures can be absent immediately after upgrade or when a check is interrupted. Open the individual campaigns to verify progress.

To try this, queue two approved synthetic campaigns of at least ten recipients each and leave the site budget free. With both due, automatic rehearsals enabled and no other work pending, the next successful check should show two campaigns and 20 recipient checks. A withdrawal can reduce the attempt count. No email goes out.

## Allocation and recovery

- Each callback checks one rotating window of up to 20 campaign histories. It skips paused and stopped campaigns. Completed histories can occupy places in the scan. A partial scan can therefore defer work to another minute. A scan result alone cannot establish that the entire site is idle.
- One UTC planning time determines which positions are due. The oldest actionable campaign goes first. Equal times retain the rotating order. Each campaign receives one place per round until it runs out of due work or the site allocation is full. For example, demand of 1, 2 and 22 gets 1, 2 and 17. Within a campaign, due retries keep their existing precedence.
- Each campaign gets at most one journal entry in a callback. The plan cannot authorize a write. The worker rechecks the campaign generation, worker permission, remaining rate capacity, approval, eligible positions, consent evidence, images and database session before committing. A changed generation can shrink the work actually done. The manual control shows at most the number due within verified capacity.
- The worker retains a 20-second admission budget. Each pass checks at most 20 positions. Only simulated attempts consume the shared rolling limits of 20 per minute and 1,000 per hour. Exclusions consume positions. No compensating burst follows a missed opportunity.
- The worker records its start before touching any queue. Each campaign commits independently. An ambiguous write ends the pass without publishing aggregate totals. Already committed results remain authoritative. A later check resumes from the journals. Administrators can repair a malformed worker record through the existing schedule restoration control. Repair does not simulate a batch.
- List summaries replay the displayed journals in ordered pages and compare active approval, snapshot and artifact fingerprints. The list never authorizes processing. Detail and execution reopen the original records. Queue status is omitted for preparation-only accounts. Neither the new totals nor the campaign navigation links contain recipient addresses or tokens.

## Verification

The [maintainer tests](../tests/editor/README.md) used single-site WordPress 7.0, YOOtheme Pro 5.0.59, PHP 8.4.28 and MySQL 8.4.13. The upgrade fixture began on alpha.53 with automatic rehearsals enabled. It preserved the existing event, prior check time and journal while leaving unknown historical totals blank. No real scheduler, transport, owner site or actual recipients were used.

| Scenario | Observed result |
|---|---|
| Two equal queues of 22 | Each processed 10, then 10, then 2. No duplicate work on a repeated or early callback. |
| Three queues with unequal demand | The two small queues finished and the largest received 17 positions in the same check. |
| Withdrawals before processing | Six positions were excluded across two queues. The other 14 used the shared attempt budget. |
| Manual and automatic competition | Two manual runs used 19 places each in different minutes. The two waiting campaigns took turns using the last place. |
| Interrupted second write | The first campaign kept its result. The next check processed only the remaining campaign. No unverified totals appeared. |
| Mixed scenarios | Independent journal replay checked unique requests and all 125 simulated attempts. Original approvals, snapshots and website state were unchanged. |
| Twenty-one queued campaigns | The first window processed 20, the next processed one. Older-page access, signed rename return and navigation in both directions passed with identical creation timestamps. |

The checks contribute to DD-05 Q08–Q12, Q14, Q25, Q26 and Q28. They cover campaign competition only. The remaining work includes independent test and confirmation intents, arbitration with those types of work, durable handoff fencing and recovery, restore quarantine, and the planned 10,000-position staging and 1,000-attempt workload qualification. The staging audience limit stays at 100 selected memberships. This build does not qualify an email transport, authorize sending or close M03.

### Findings during verification

An initial fault injection set the saved worker revision to an empty string. The parser accepted the rest of the heartbeat and allowed work to start. The corrected code requires the exact active revision for current records. A valid previous configuration can still be superseded. The regression checks reject an empty revision, impossible totals and a future timestamp. A separate repair test verifies that the authorized administrator can clear an unreadable record without changing the journal.

The earlier rename fixture compared two status objects across the upgrade. The new version exposes two additional calculated values, the beginning of the current wait and the number due. The fixture now checks those values explicitly while comparing every original field and all frozen records.

The first 20-campaign pass required 8,089 database queries. Reusing the pre-lock approval read within the same worker and checking images when opening the campaign reduced this to 5,849. The transaction still reopens the decision and checks the current audience and images before committing. This query volume remains a performance concern on slower hosts.

### Final results

| Suite | Passed |
|---|---:|
| Previous regression coverage through scheduling and recovery, including two new repair checks | 2,622 |
| Rename and preservation | 68 |
| Clean installation and diagnostics | 56 + 5 |
| Browser navigation and renaming | 6 + 4 |
| Round-robin allocation | 51 |
| Shared automatic rehearsals and recovery | 68 |
| Campaign pages and 21-queue scan | 12 |
| **Total** | **2,892** |

The corrected ZIP passed the full run. The final 20-campaign callback took 8.116 seconds and the following one-campaign callback took 0.520 seconds in the isolated fixture. Peak memory for each PHP request was 40,370,176 bytes. These timings do not predict performance on the owner's hosting. PHP lint covered 96 files. Both public fragment form checks and the Dutch catalog's 1,185 keys passed separate validation.

The installable ZIP contains 64 files, 347,972 bytes. SHA-256 `c242dc20c6bc0340bbbc97e84caf60bf6cbabd6b33cf7d8d496a876a4d367089`.

A separate browser check opened a ready 22-recipient campaign from the list in desktop Chromium and touch WebKit at 390 pixels wide. The shortcut stayed inside the viewport and opened that campaign's queue with a 20-position manual limit. This used local WordPress styles and intercepted PHP screens. No physical phone or live website was involved.
