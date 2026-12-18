# M03k · Audience and queue workload

**Alpha.60 completed the 1,000-recipient rehearsal in 61 simulated minutes.** The test staged 10,000 distinct recipients across 101 campaigns. No live email or external delivery service was involved.

## What changes for administrators

Use a backed-up, isolated HTTPS staging site with outbound mail disabled and fictional addresses ending in `.invalid`. Replace [alpha.59](M03-alpha.59-worker-and-consent.md) in place. No table migration, new setting or change to existing approvals is required.

The limit is still **100 selected memberships per campaign**. This includes overlaps and excluded memberships. The plugin rejects a selection of 101 in full. The workload used independent campaigns. A single campaign with 10,000 recipients remains outside this build.

The plugin checks the structure of the legacy test consent table once per audience review, capture, approval check or batch that needs it. Each membership still requires its own permission, event history and matching evidence. The next operation verifies the table again. Tests simulated both a failed second table check and a missing final record after 99 valid records. Both blocked the affected review. Restoring the records reproduced the original digest.

## Database work for 100 imported recipients

Two fresh installations ran the same workload against their respective ZIPs. The saved audience was approved and queued. The first automatic pass processed 20 positions.

| Operation | Alpha.59 queries | Alpha.60 queries | Reduction |
|---|---:|---:|---:|
| Review and save the audience | 1,146 | 552 | 51.8% |
| Stage the approved audience in the queue | 1,224 | 927 | 24.3% |
| First 20-recipient automatic batch | 418 | 361 | 13.6% |

In a separate run the source list grew beyond the limit and one original member withdrew. The new member could not replace that person. Five batches accounted for all 100 frozen positions with 99 simulations, one exclusion and 99 charges.

The history test also exercised a pause at event 128, resume at 129 and completion at 130. The list and detail counts agreed on both sides of the page boundary. A second campaign completed while the first waited. Together they used exactly two charges.

## Reference workload

The [DD-05 Q29 workload](DD-05-campaign-management-delivery-queue-v1.0.md) ran once at full size under the [M03 implementation plan](IP-01-implementation-plan-v1.0.md). The harness inserted synthetic input rows in a disposable database. The installed plugin prepared each campaign, reviewed and saved its audience, and ran the approvals and queue. The harness read back every snapshot, verified its digest and compared all recipient IDs with the disjoint fixture sets.

| Stage | Result |
|---|---:|
| Selected memberships | 10,003 |
| Excluded before freezing | 2, one invalid address and one suppressed subscriber |
| Eligible memberships | 10,001 |
| Duplicate membership across selected lists | 1 |
| Distinct recipients frozen across 101 campaigns | 10,000 |
| Recipients due across 11 approved, queued campaigns | 1,000 |
| Recipients in the other 90 saved audiences | 9,000 |

The first batch ran at minute one. Two independent PHP processes invoked the same WordPress callback. The second saw the first process holding the worker lock. Only 20 attempts were recorded. A repeated call during the same minute left the journal unchanged.

At minute two the operator interrupted one started attempt. The site held further attempts. The test omitted the next callback and explicitly recovered and resumed at minute four. A second skipped callback at minute 12 caused no catch-up burst. Safe temporary failures observed the five- and thirty-minute minimum retry waits. The two uncertain positions were never retried.

| Simulated minute | Cumulative attempts | Outstanding positions |
|---:|---:|---:|
| 4 | 41 | 960 |
| 10 | 161 | 842 |
| 20 | 341 | 662 |
| 30 | 541 | 462 |
| 40 | 741 | 262 |
| 50 | 941 | 62 |
| 60 | 1,000 | 3 |
| 61 | 1,003 | 0 |

The final 1,000 positions comprised **996 simulated successes, two uncertain results, one permanent failure and one exhausted retry sequence**. Three repeat attempts account for the difference between recipients and attempts. All 521 journal entries had distinct request IDs. The peak rolling charges were 20 per minute and 1,000 per hour. Minutes 54 through 60 were rate limited. Once the first batch aged out, the last three positions finished. Another callback an hour later left the journal unchanged.

## Measurements and limits

| Measured operation | Cumulative PHP time | Database queries | Peak PHP allocation |
|---|---:|---:|---:|
| 101 audience reviews and captures | 25.304 s | 55,056 | 42.5 MiB |
| 58 measured worker callbacks | 57.474 s | 68,628 | 40.5 MiB |

The slowest measured callback took 1.628 seconds. The largest query count for a callback was 1,447. Measurements cover the named operations only. The first worker waited deliberately for contention. Setup, approval, manual actions, the competing callback and independent verification requests are outside the totals. The 61 minutes represent time on the controlled schedule. Hosting performance, real WP-Cron frequency and mail transport latency remain unmeasured.

## Verification

The [maintainer tests](../tests/editor/README.md) used WordPress 7.0, YOOtheme Pro 5.0.59, PHP 8.4.29 and MySQL 8.4.13. WordPress core matched all 3,951 published file checksums. The browser checks used desktop Chromium and touch WebKit in isolation.

| Coverage | Passed |
|---|---:|
| Repeated regression suites including earlier releases and upgrades | 3,457 |
| Long queue histories | 15 |
| Imported audience comparison and selection boundary | 11 |
| Evidence checks and list growth | 9 |
| Full workload and reconciliation | 17 |
| **Total** | **3,509** |

The rebuilt test environment initially lacked permission to create the separate disposable restore schema and a PHP launcher for the visitor fixture. After supplying both, the unchanged database suite passed 179 checks. Only that completed run is counted. The smaller 200-recipient trial is excluded from the total. Separate checks covered PHP syntax in 105 files, 1,230 Dutch catalog entries and both public GET forms.

The archive `YT_News_0.1.0-alpha.60.zip` contains 70 plugin files and is 372,460 bytes. Its SHA-256 is `b778fbb18f9fbc52ab58349a621172162d387328017763707d358a22ca7a0f52`. This is evidence for the isolated multi-campaign workload. M03 acceptance and authorization for actual transport remain separate decisions.
