# M03 · Campaign rehearsal controls

Alpha.55 follows [alpha.54](M03-alpha.54-shared-rehearsals.md) on the campaign development branch. Use an isolated WordPress installation with fictional subscribers and outbound mail disabled. Back up the database, site files and private keys, then replace the plugin in place. Existing campaigns, approvals and queue history remain in the same tables. Refresh any open campaign tabs before running a manual batch.

## Manual batches

The maximum on **Simulate next batch** stays in effect until the operator refreshes the page. For example, if only one slot was available when the page opened, clicking the button can check at most one recipient even if the next minute has started. New retries can change which recipient is due first. A competing campaign can reduce the number checked or leave no available capacity.

On alpha.54 a test queue of 22 displayed a maximum of 19 after another campaign used one slot. Leaving that form open for 61 seconds and submitting it checked 20 recipients. Alpha.55 includes the displayed number in the signed form and checks it against the range 1–20. When it locks the queue it takes the smaller of the signed maximum and the available site budget, then uses only due positions. A changed or missing limit is rejected. Buttons left open from earlier builds require a page refresh.

## Returning to a campaign

From **YT News → Campaigns**, choose **Older campaigns**, then **Review campaign draft** or **Rehearsal queue**. After reviewing the audience, changing the private name or using a queue action, **Back to campaigns** returns to the original page and row. This also works after using **Newer campaigns**. The page position stays separate from the approved campaign data. Each form binds its return position to the signed action. Redirects use the local WordPress administration URL.

## Scheduling and recovery

The worker checks elapsed time after each campaign read. Once ten seconds have elapsed, it can stop adding campaigns to that pass and use the remaining time for the queues it has already inspected. The 20-second admission limit continues to apply. A planning read that uses the entire budget leaves pending work untouched and advances the next scan past that campaign. The scan wraps around to it later.

If a saved run record has an unreadable revision, automatic processing stops. An administrator can use **Restore schedule under my account**. The worker retains the damaged record until it has verified the replacement event and saved the new authorization. A failed attempt leaves the warning visible. Repair itself never runs a batch.

## Verification

The [maintainer checks](../tests/editor/README.md) use isolated WordPress 7.0, YOOtheme Pro 5.0.59, PHP 8.4.28 and MySQL 8.4.13. The test clock affects only the disposable fixture. The tests include saving a newsletter in alpha.44 and upgrading it directly to alpha.55 for HTML and plain-text preview and download checks. The queue upgrade uses alpha.54 records.

- The original 19-place button processed 19 after a fresh minute began. A second button offered two places and processed one because the first campaign had used 19. A one-place button still processed one after eight retries became due. Repeated requests added no extra events.
- The campaign list test used 21 queued campaigns with identical creation times and verified both navigation directions, saved names, audience selection, approval and queue actions. Altering the return position prevented the submitted changes.
- A simulated event-registration failure preserved the damaged run record. A successful administrator repair restored one event with no change to the queue. Three slow passes then reached three different campaigns. A callback that exhausted its time during planning committed nothing.

## Results

| Checks | Passed |
|---|---:|
| Prior coverage, including 12 existing campaign pagination and worker checks | 2,892 |
| Manual limits, delayed submissions and the alpha.54 queue upgrade | 30 |
| Slow reads and scheduler repair | 12 |
| Additional navigation and signed action checks | 13 |
| Second-page navigation in desktop Chromium and touch WebKit | 7 |
| **Total** | **2,954** |

The browser runs used WordPress styles and local request handlers in a minimal administration shell. Both desktop Chromium and WebKit at 390 × 844 opened the test queue, refreshed the status, returned to the correct list row and repeated that return after a rename. The browser runs used simulated touch input. Physical devices and the owner's site were outside these checks.

PHP syntax passed on 96 files. The Dutch catalog passed key, source reference, substitution and gettext checks for 1,185 entries. Both public confirmation and unsubscribe form checks passed separately.

In the isolated test, the 20-campaign pass took 3.477 seconds and 5,849 database queries. The remaining single-campaign pass took 0.221 seconds and 397 queries. This is still a substantial database load. The test gives no performance guarantee for shared hosting. Production scheduling, live delivery and the [remaining M03 qualification](M03-alpha.54-shared-rehearsals.md#verification) remain open.

The installable ZIP contains 64 files and is 348,973 bytes. SHA-256 `1c129ea46be8e7ab0a74b8bf32b812bb68e732cb3a674845d162b39256210a3a`.
