# Alpha.52 · Automatic rehearsals and failure drills

M03e builds on the [manual queue](M03-alpha.51-rehearsal-queue.md) at `93e84c53a2dc16950a54a70acac054380af6113e`. It adds opt-in WP-Cron processing and a deterministic failure drill. All processing stays local and synthetic. The existing dispatch inhibit and disabled adapter remain mandatory. M03 is still open.

## Try it

1. Back up an isolated staging site, its database and keys. Keep outbound mail disabled. Replace alpha.51 in place. Existing approvals and queues remain readable. Upgrading adds no event and leaves automation off.
2. In **YT News → Campaigns**, open an approved test campaign. Initialize rehearsal queue storage once if necessary. Choose **Queue the approved test audience** for an ordinary simulation. For a separate experiment, use **Optional failure drill** on an approved campaign that has never been queued. You need operation permission and must confirm this choice.
3. The campaign page shows the current site setting. An administrator can confirm **Turn on automatic rehearsals**. This applies to every queued test campaign, including future ones. An approval alone never queues anyone. Manual controls share the same eligibility, timing and rate limits.
4. Reopen the campaign to inspect the most recent result, planned UTC check, pending recipients and retries. If the schedule needs attention, check WP-Cron, HTTPS, site identity and administrator access. **Restore schedule under my account** creates a fresh authorization and reinstates one recurring event.
5. **Pause** keeps one queue's pending work and original retry times. **Stop** permanently cancels the rest of that campaign. Turning off automation removes the site trigger and returns all campaigns to manual processing. Plugin deactivation disarms automation. Reactivation requires a fresh opt-in.

### A five-recipient drill

Each position in the approved audience follows a fixed pattern. The sequence repeats every five positions. This choice is permanent for the campaign. A loss of eligibility takes precedence over a simulated outcome. Ordinary campaigns retain the previous success simulation.

| Position | First eligible attempt | Five minutes later | Thirty minutes after the second attempt |
|---|---|---|---|
| 1 | Temporary failure | Success | Finished |
| 2 | Permanent failure | Finished | Finished |
| 3 | Uncertain | Held | Held |
| 4 | Temporary failure | Temporary failure | Retries exhausted |
| 5 | Success | Finished | Finished |

Times are earliest opportunities in UTC. Every attempt counts against the site limits, including uncertain and failed attempts. Retrying a temporary failure requires fresh evidence and unchanged images. An uncertain result remains isolated from retries and appears under **Complete with exceptions** when no runnable work remains. There is no force-resend operation.

## Worker boundaries

- The administrator signs a revision-specific site setting. One recurring event has a nominal 60-second interval and no recipient arguments. The callback requires the WordPress cron context and the dedicated hook. It never switches the logged-in account. The recorded actor is the authorizing administrator.
- Each callback checks site identity, current operator capabilities, setup, dispatch inhibition, database session and the active schedule. The queue also rechecks the original approver's authority. A missing approval or retired audience blocks work and still allows pause and stop.
- A site lock and heartbeat guard against competing or immediate repeat callbacks. The cursor visits up to 20 campaign histories per opportunity in rotating key order, skipping paused and stopped campaigns. A large number of completed histories can still delay a due campaign. The screen signals when the scan has more campaigns to visit. One opportunity processes at most one batch of 20 positions. There is no catch-up loop.
- The worker and manual controls share the journal and privacy lock. They verify that the due positions have not changed during checks. A retry becoming due during that interval cannot receive another position's eligibility result. Site budgets remain 20 attempts per rolling minute and 1,000 per rolling hour.
- The event stores results and rate units in one transaction. Eligibility and outcome records use approved positions, without copying subscriber identifiers or addresses. A crash before commit leaves the work pending. A missing heartbeat after commit cannot turn a recorded outcome into another attempt.
- The activity check warns when recent checks are missing or blocked. Site traffic, WP-Cron or the host scheduler can delay processing. The plugin leaves system scheduler settings alone. Work idle for over 24 hours requires explicit review before continuing.

## Verification

The [maintainer suites](../tests/editor/README.md) use disposable WordPress 7.0, PHP 8.4.28, MySQL 8.4.13 and active YOOtheme Pro 5.0.59. The worker suite prepares nine decisions and existing queues on alpha.51. It invokes the plugin's actual callback through the WordPress hook as an anonymous cron request. A test-only clock advances YT News time. The package contains no clock override. The tests cover a lost trigger, malformed heartbeat, stale work, revoked administrator and approver permissions, a moved site, old forms after reactivation, partial work, rate sharing, duplicate callbacks and stopping a pending retry.

Across 22 synthetic drill positions, the five batches recorded 20, 2, 8, 1 and 4 attempts. The 35 attempts reconciled to 9 simulated successes, 5 permanent failures, 4 exhausted retries and 4 uncertain results. Later opportunities could not repeat the uncertain cases. The website, original decisions and frozen audiences stayed unchanged.

A second database connection interrupted an automatic batch immediately before insertion, immediately before commit and immediately after commit. The first two cases preserved pending work and blocked immediate reentry. The last case deliberately lost the database response. The next call retained the two recorded results without repeating either one.

The offline browser tests checked the newsletter Back boundary in desktop Chromium and mobile-sized WebKit. Desktop image selection, saving and reopening passed. The mobile Save Layout target remains unchanged. Only historical layout data was used for the theme migration test.

### Results

| Suite | Passed |
|---|---:|
| Access, consent, privacy and retention | 665 |
| InnoDB | 179 |
| WordPress upgrade from alpha.51 | 60 |
| Newsletter content, layout, profile, media and rendering | 709 |
| Storage, editor, previews and historical migration | 50 + 83 + 93 + 34 |
| Campaigns, audience plan, proof, audience integration, timing and approval | 46 + 27 + 65 + 55 + 134 + 81 |
| Existing queue transitions, rate windows and integration | 89 + 85 |
| Retry and failure classifications | 57 |
| Automatic processing and recovery in WordPress | 108 |
| **Regression total** | **2,620** |
| Additional clean installation, Dutch diagnostics and browser checks | 56 + 5 + 6 |

All passed. The extended worker test replaces the shorter initial run in these totals. PHP lint covered 93 files. Both public fragment form checks passed. The Dutch catalogs passed source, placeholder and gettext checks for 1,165 keys including four plural entries.

The verified ZIP contains 62 files, 336,238 bytes. SHA-256 `99e587caed3e4768e70c3d93e12e0a46f9f41b82c60f457bea188bff7cb31cd4`. Its contents match the tested plugin source.

## Remaining M03 work

This worker simulates results without an external handoff. The transaction can therefore record the entire simulated outcome at once. A transport worker still needs separate durable intent, leases, isolated takeover and evidence-based reconciliation after a crash. Test and confirmation intents, broader fairness checks, restore handling and the planned 10,000-position staging and 1,000-attempt workload qualification remain open. Real WP-Cron timing on the owner's host, live mail, provider connections and real recipients were outside this verification.
