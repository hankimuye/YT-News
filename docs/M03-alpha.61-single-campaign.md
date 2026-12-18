# M03l · Larger audiences in one campaign

**One campaign can now include up to 1,000 selected memberships across ten active lists.** Previously, the limit was 100. The limit applies before deduplication and exclusions. For example, two lists of 500 with 100 people in common use all 1,000 memberships. If everyone qualifies, the campaign will have 900 recipients.

## Upgrade and use

1. Back up the isolated staging site's database, files and private keys. Replace [alpha.60](M03-alpha.60-audience-workload.md) in place. There is no table migration. Keep outbound delivery disabled and use fictional addresses ending in `.invalid`.
2. In **YT News → Campaigns**, open a prepared campaign and choose the lists. Select **Review selected audience**. Check the totals for unique recipients, duplicates and exclusions. If the selection exceeds 1,000 memberships, the entire selection is refused. Choose fewer lists and review again.
3. Save the audience, check the message and time, and approve the rehearsal. A change to qualifying evidence can require a new review even when the recipient count stays the same.
4. Choose **Queue the approved test audience**. Use **Simulate next batch** or enable automatic rehearsals. At 20 positions per batch, 1,000 eligible recipients need at least 50 batches. Other campaigns, retries, site limits and missed scheduler calls can extend the elapsed time.

**Rollback requires care.** After saving a selection above 100 memberships, older builds cannot reliably read the resulting audience and queue records. To return to an earlier version, restore the matching pre-upgrade backup. The 100-row CSV import limit remains separate from the campaign limit.

## One campaign with 1,000 unique recipients

The upgrade test started on alpha.60 with a paused 100-person queue. The original build refused the combined selection. The new build preserved every existing snapshot, approval, queue event and paused count. The test then used the signed WordPress administrator controls to save, approve, queue, pause and resume the combined audience.

The saved snapshot held all 1,000 expected identities in order and occupied 326,352 bytes. Repeating the queue command created no new positions. A late subscriber brought the source lists to 1,001 memberships. A fresh review offered no partial save. The original approved audience resumed with precisely 1,000 positions.

| Test | Result |
|---|---|
| Automatic batches on a controlled clock | 50 groups of 20 |
| Charged attempts | 1,000 |
| Final positions | 1,000 simulated, zero pending |
| Repeat callback in the same minute | Zero additional attempts |
| Unrelated paused campaign | Unchanged |
| Final person's private export | Included the original and combined audience records |
| Verified erasure | Removed that person, preserved the other 999 and retired the affected approval |

The 50 measured worker callbacks took 11.439 seconds of cumulative execution time. The longest took 337 ms. They used 18,099 database queries in total, at most 362 per callback, and peaked at 44.5 MiB of PHP allocation. These numbers exclude setup, administrator actions and time between scheduler opportunities. They describe the local harness. Real scheduler frequency, mail transport and host capacity remain unmeasured.

## Overlapping lists and changed consent

A second test combined ten lists with 808 memberships. It excluded one invalid address and one suppressed subscriber and counted the shared recipient once. A new qualifying origin brought the selection to 809 memberships while the unique count stayed at 805. The original approval request failed. The new review recorded the changed evidence.

After approval, one person retained another originally qualifying membership. A global withdrawal excluded a second person. A third lost the original qualifying membership and acquired a different one. That new membership could not restore the original position. A new subscriber remained outside the frozen audience. The first 20 positions produced 18 attempts and two exclusions, leaving 785 pending.

## Storage and compatibility

The snapshot ceiling rises from 256 to 512 KiB. Selection reads one extra membership so an oversized result cannot silently truncate. The same selection bound applies during the final approval check. The limit of 200 relevant consent events per membership, the 20-position batch and the rolling attempt limits remain unchanged.

Queue records retain the 1 KiB ceiling. Decisions through 100 positions keep their existing text representation. Longer stage, drill and resume decisions store their length and Base64-encoded bytes, with the first decision in the most significant bit. The reader rejects invalid lengths, nonzero padding and alternate representations. Replay regenerates and compares the entire journal entry. Existing short entries require no rewrite. The large campaign's stage, pause and resume payloads occupied 360, 250 and 424 bytes.

## Verification

The [maintainer tests](../tests/editor/README.md) ran on disposable WordPress 7.0 sites with PHP 8.4.29, MySQL 8.4.13 and YOOtheme Pro 5.0.59. The browser checks used Chromium and touch WebKit. All campaign attempts used the disabled local adapter. No live mail was sent.

| Coverage | Passed |
|---|---:|
| Regression checks, including updated limit assertions and the 200-recipient scheduler exercise | 3,509 |
| Additional snapshot and privacy checks | 5 |
| Additional decision encoding and replay checks | 28 |
| Ten-list overlap and consent changes | 11 |
| In-place upgrade and one 1,000-person campaign | 30 |
| **Total** | **3,583** |

The previous multi-campaign 10,000-recipient measurement remains in the alpha.60 record. This release qualifies a single selection of up to 1,000 memberships for rehearsals. Larger individual campaigns and real transport remain outside this build.

Separate checks verified syntax in 105 PHP files, the 1,230-entry Dutch catalog, both public GET forms and all 70 files in the release ZIP against the Git tree. The 373,146-byte archive `YT_News_0.1.0-alpha.61.zip` has SHA-256 `1000c5f15f3d1dac15048bf2457bfbc6496ffc791102d3765718425de8cde0a4`.
