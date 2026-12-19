# M03o · Backup and restore

Alpha.64 adds an administrator hold for isolated WordPress rehearsal sites. It covers the offline parts of DD-01 P14, DD-02 A27, DD-05 Q27 and DD-07 S23. All addresses are fictional and email delivery remains disabled.

## Take a backup

1. Open **YT News → Overview → Backup and restore** over HTTPS. Choose **Place restore hold**. Wait for **Restore hold active** and check that automatic rehearsals are off. If the operation fails, keep the site isolated and check the status before copying anything.
2. Take a consistent backup of the site files and database. Preserve the matching private file `rehearsal-v1.marker` separately with this specific backup. It is in the site’s `.ytnews-private-…` directory one level above the public document root. Keep the existing suppression key under separate protected custody. Never place either file in the public site or the plugin ZIP.
3. Keep a record of withdrawals, erasures and work completed after the backup. If testing continues on the original site, release the hold there after review. Each successful release replaces the host marker. The protected copy made in step 2 must stay with its own backup.

The hold stops automatic processing, new campaign runs, new queued confirmations and both types of test email download. Administrators can still pause or stop a campaign. Visitors can unsubscribe. An interruption already awaiting review keeps its own hold.

## Restore on the same installation

1. Isolate the target from outbound traffic. Disable external scheduling and set `define('YT_NEWS_RESTORE_HOLD', true);` in the active WordPress configuration before loading the restored database. Keep this setting independent of the backup. Leave it active throughout the restore. A complete copy that includes the original configuration, paths, database and host marker can otherwise look identical to the original.
2. Restore the consistent backup and its **held** private marker. In Overview, verify that the external hold is active and that the marker matches a held backup. A mismatch, a changed installation identity or a missing file blocks processing. Do not copy an open marker, remove the database record or create a new file to dismiss a warning.
3. Check all activity since the snapshot. Reapply withdrawals and erasures. Verify the complete attempt history, including uncertain results, against independent records. If later attempts are missing, use a newer consistent backup or keep the affected site isolated and held. This version cannot reconstruct missing handoffs or infer what happened after a backup.
4. Only with a matching held pair, remove the configuration override while still isolated. The stored hold remains. Review both confirmations in **Backup and restore** and choose **Release restore hold**. The plugin checks the attempt history, receipt window, confirmation requests and independent interruption state. Failed verification leaves processing blocked.
5. Check the remaining campaign states. Only if desired, enable **Automatic rehearsals** separately under **Campaigns**. A release performs no batch and never enables a schedule. Paused and stopped work retains its status. An interrupted attempt still needs [its own recovery decision](M03-alpha.58-interruption-recovery.md).

A schedule inherited from an older alpha needs explicit authorization. The first automatic opt-in or manual restore hold creates the private marker. The host must allow private file creation and replacement above the web root. An open site without a marker can use manual tests before that first opt-in. A copy moved to a different host identity needs separate qualification. There is no automatic rebind.

## What the checks cover

- A signed database record binds the current administrator, time, installation identity and external marker. Reads use the authoritative database record. Missing counterparts, invalid permissions, a symlink, an interrupted replacement or an unreadable record deny processing. The independent configuration override always takes priority.
- The held file retains the last recorded generation of each campaign under an opaque key and fingerprints of pending, unexpired confirmation requests. The file is limited to 4 MiB. It contains no subscriber addresses, email bodies or reusable visitor tokens. Treat the file as private operational data.
- The plugin replays the journal in pages of 128 and checks the recorded prefix and test receipts. Later pauses and stops are allowed. A lost earlier stop or attempt blocks release. A pending notice can expire or be erased. A completed notice cannot reappear as a live queued request.
- These checks protect a planned backup. An arbitrary rollback of data from the same open period cannot always be detected. There is no live mailer, independent provider log, automated post-backup reconciliation or production restore qualification.

## Verification

The [maintainer tests](../tests/editor/README.md) ran with WordPress 7.0, PHP 8.4.29, MySQL 8.4.13 and YOOtheme Pro 5.0.59. Both browser tests used local fixture responses. Outbound delivery was disabled throughout.

| Test | Result |
|---|---|
| Full local snapshot | Copied the plugin tables, plugin options and cron. Restoring the database alone stayed blocked. Restoring the matching held marker permitted review. After a later withdrawal was reapplied and the scheduler explicitly enabled, one completed attempt stayed complete and the withdrawn position was excluded. |
| Partial restore | A missing final attempt, a missing stop, a missing receipt window or a simulated confirmation restored to pending blocked release. Restoring the exact evidence allowed review. |
| Interrupted writes | Losing the marker during an attempt rolled back the event. A database write failure after file replacement kept the site blocked through reactivation. |
| Controls and permissions | English desktop Chromium and Dutch touch WebKit exercised the hold, reload, two required checks and release. A stale form, revoked permission or copied callback could not restart processing. |
| Existing limits | The [subscriber and campaign boundaries](M03-alpha.62-limits.md) remained 5,000 subscriber records and 1,000 unique eligible recipients per campaign. |

| Coverage | Passed |
|---|---:|
| Inherited checks | 3,694 |
| Schedule authorization after upgrade | 6 |
| Site hold, controls and permissions | 22 |
| Queued confirmations and test email downloads | 16 |
| Partial restores and fault injection | 24 |
| Database backup and restore | 8 |
| Desktop and mobile controls | 10 |
| **Total** | **3,780** |

The total counts each case once across the alpha.64 regression run and focused reruns after the additional control and notice checks. The final package was used for all five restore suites, schedule upgrades, worker comparisons, confirmation processing, affected browser controls and WordPress activation and upgrade. The browser test now checks the form inside the collapsed panel after release. Hidden buttons are absent from the accessibility tree.

The installable archive contains 73 plugin files and 393,073 bytes. SHA-256 `b774ce80b7542f864be2eca10b4ed876c6e7c69c109aec2e7341d1d420746c32`. To roll back, keep outbound traffic off and use an isolated, consistent backup from before this change. Earlier builds do not enforce this hold.
