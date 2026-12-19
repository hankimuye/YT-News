# M03 completion review · 19 December 2026

**M03 complete in alpha.65.** A new site can run manual and scheduled campaign rehearsals using WordPress alone. Delivery remains disabled. No email was sent.

## What passed

| Everyday task | Observed result | Evidence |
|---|---|---|
| Prepare and approve a campaign | Changes to the reviewed message, schedule or audience required a fresh review. Overlapping lists counted each eligible person once. | [Approval](M03-alpha.49-rehearsal-approval.md) · Q01–Q07, S16 |
| Stay within the agreed limits | Subscriber 5,001 and recipient 1,001 were refused. A 1,000-person campaign completed in 50 batches of 20 without duplicates. | [Limits](M03-alpha.62-limits.md) · Q03, Q29 |
| Schedule, pause, resume or stop | Future and paused campaigns waited. Stopped work stayed stopped. An unsubscribe before processing excluded that person. | [Queue](M03-alpha.51-rehearsal-queue.md) · P16, A26, Q08–Q15, S17–S18 |
| Handle failures | Safe temporary failures retried after 5 and 30 minutes. Uncertain attempts stayed on hold without automatic replay. | [Recovery](M03-alpha.58-interruption-recovery.md) · Q16–Q21, S19 |
| Test messages and confirmations | Test requests shared the site limits. A simulated confirmation granted no consent. Controls required the right permissions. | [Confirmations](M03-alpha.63-confirmation-queue.md) · Q23–Q26, Q28 |
| Restore a backup | A mismatched copy stayed blocked. After restoring the matching backup and reapplying a withdrawal, the completed campaign stayed complete. | [Restore](M03-alpha.64-restore.md) · Q27 |

## Shared hosting

Alpha.64 needed a private folder to enable automatic batches. Alpha.65 stores the administrator’s opt-in in WordPress. The [shared-hosting test](../tests/editor/shared-hosting.py) ran on two new sites with restricted access above the web root.

| Parent folder access | Manual batch | Automatic batch and confirmation | Files created above web root |
|---|---|---|---|
| Read and traverse, no write | Passed | Passed | None |
| Traverse only | Passed | Passed | None |

Both sites honored an explicit restore hold and ignored duplicate callbacks. The optional backup hold and the separate erasure key still need private storage. A protected alpha.64 schedule survived the update, stopped when its marker was removed and ran once when the marker was restored.

## Verification

Alpha.65 passed 513 targeted checks, including all 18 shared-hosting checks, plus PHP syntax checks on 108 files. The [alpha.64 review](https://github.com/hankimuye/YT-News/blob/524a374faa0840c193f81afd5d253c4445bc71b4/docs/M03-completion-review.md) separately verified 3,780 checks. The agreed limits remain 5,000 subscribers per site and 1,000 unique recipients per campaign.

The isolated setup used WordPress 7.0, PHP 8.4.29, MySQL 8.4.13 and YOOtheme Pro 5.0.59. All 73 files in `YT_News_0.1.0-alpha.65.zip` matched the plugin source on `m03-campaign-queue`. SHA-256 `7f18f5369dd4a1dfcc74a80fe4b76e637a5c9991009571aca661efe68b816605`.

M04 and live delivery remain outside this milestone.
