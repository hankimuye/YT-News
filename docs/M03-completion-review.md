# M03 completion review · 19 December 2026

**Recommendation — make one shared-hosting fix before sign-off.** The offline campaign workflow passed. Ordinary queue operation still depends on access to a folder above the public web root. No live email was sent.

## What passed

| Everyday task | Observed result | Evidence |
|---|---|---|
| Prepare and approve a campaign | Changes to the reviewed message, schedule or audience required a fresh review. Overlapping lists counted each eligible person once. | [Approval](M03-alpha.49-rehearsal-approval.md) · Q01–Q07, S16 |
| Stay within the agreed limits | Subscriber 5,001 and recipient 1,001 were refused. A 1,000-person campaign completed in 50 batches of 20 without duplicates. | [Limits](M03-alpha.62-limits.md) · Q03, Q29 |
| Schedule, pause, resume or stop | Future and paused campaigns waited. Stopped work stayed stopped. An unsubscribe before processing excluded that person. | [Queue](M03-alpha.51-rehearsal-queue.md) · P16, A26, Q08–Q15, S17–S18 |
| Handle failures | Safe temporary failures retried after 5 and 30 minutes. Uncertain attempts stayed on hold without automatic replay. | [Recovery](M03-alpha.58-interruption-recovery.md) · Q16–Q21, S19 |
| Test messages and confirmations | Test requests shared the site limits. A simulated confirmation granted no consent. Controls required the right permissions. | [Confirmations](M03-alpha.63-confirmation-queue.md) · Q23–Q26, Q28 |
| Restore a backup | A mismatched copy stayed blocked. After restoring the matching backup and reapplying a withdrawal, the completed campaign stayed complete. | [Restore](M03-alpha.64-restore.md) · Q27 |

## One practical issue

On a fresh, disposable installation with one approved recipient and no restore hold, the review varied only the permissions on the folder above the web root.

| PHP access to the parent folder | Manual batch | Automatic processing |
|---|---|---|
| Read and write | Passed | Passed |
| Read and traverse, no write | One recipient processed | Enabling failed with HTTP 409 |
| Traverse only | Blocked, queue unchanged | Enabling failed with HTTP 409 |

Remove this dependency for ordinary rehearsals on a fresh site. Keep explicit restore holds and existing safeguards effective. Repeat the two restricted-folder checks before sign-off. No additional feature work is proposed.

## Review record

Candidate [17aed32](https://github.com/hankimuye/YT-News/commit/17aed326c28904b547cc232da984c153b71672bd) on `m03-campaign-queue`. Verified all 73 files in `YT_News_0.1.0-alpha.64.zip` against Git. SHA-256 `b774ce80b7542f864be2eca10b4ed876c6e7c69c109aec2e7341d1d420746c32`.

The review verified the saved results of 3,780 passing checks and separately exercised the folder permissions above. The isolated setup used WordPress 7.0, PHP 8.4.29, MySQL 8.4.13 and YOOtheme Pro 5.0.59. The [controlled workload](M03-alpha.60-audience-workload.md) took 61 simulated minutes against a 65-minute target. Actual hosting speed and live delivery remain untested.

For rollback use the matching pre-upgrade backup with outbound mail disabled. M03 acceptance and permission to start M04 with local mail captures remain with the owner.
