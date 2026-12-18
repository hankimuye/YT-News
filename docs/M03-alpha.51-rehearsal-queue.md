# Alpha.51 · Manual rehearsal queue

This M03d increment starts with [alpha.50](M03-alpha.50-editor-navigation.md) at `ce686c1a1c33468783879335caaeb56c061ae8f8`. It implements manual, bounded processing for [local rehearsal approvals](M03-alpha.49-rehearsal-approval.md). An approval for this simulation can never authorize a future transport. M03 remains open.

## Try it on isolated staging

1. Keep outbound mail disabled and use synthetic addresses ending in `.invalid`. Back up the full database, files and private keys. Replace alpha.50 in place. No setup runs on page load.
2. In **YT News → Campaigns**, open a campaign with an approved rehearsal. The recorded time and reviewed audience link identify the decision. An administrator chooses **Initialize rehearsal queue storage** once.
3. Select **Queue the approved test audience**. Review the four totals. Each unique approved person starts in exactly one position. Anyone who has already lost their last qualifying membership is immediately excluded.
4. Once due, choose **Simulate next batch**. Only the next pending positions can advance. Review the counts or reopen the campaign if the response was interrupted. A replay of the same request returns to the recorded result without consuming another batch.
5. To exercise a withdrawal, use a fresh queue with at least two test recipients. Pause, remove one recipient's only qualifying consent in the local consent controls, then review and confirm **Resume rehearsal**. Verify that the excluded count rises. A new grant or an addition to the list cannot expand the queue.
6. **Stop rehearsal** requires confirmation. It permanently cancels the pending remainder, retaining previous counts. A stopped campaign cannot resume. Create a separate campaign for a different decision.

No worker runs in the background. The displayed UTC instant is the earliest manual start. After five minutes of overdue work the page displays a warning. After more than 24 hours without a successful batch or reviewed resume, pause and explicitly review before continuing. A late staging operation by itself cannot reset the clock.

An administrator can perform all actions. Delegated controls require read, yt_news_prepare_campaigns and yt_news_control_campaigns. Running a batch additionally requires yt_news_operate_delivery. YT News does not grant these capabilities automatically. Every action uses a signed WordPress POST bound to the actor, campaign, operation, displayed generation and unique request.

## Data and recovery model

The new site-local InnoDB table yt_news_rehearsal_queue stores one event per accepted operation. The primary key pairs campaign and generation. A unique request ID protects against replay across campaigns. A time index supports site-wide rolling limits. An explicit setup checks columns, keys, engine, collation and rollback before marking the schema ready. Unknown or interrupted setups require inspection.

Each logical job is the position of a unique recipient in the immutable, verified audience. The approval digest binds that ordering, content, schedule, route and disabled adapter. A compact decision mask covers the next pending positions in order. Replaying the events reconstructs each outcome. The journal stores the operator, timestamps, units, previous checksum and approval binding. It contains no copied subscriber identifiers, addresses, raw proofs or tokens. It stores recipient outcomes only. Per-list disposition reports and personalized footers remain future work.

Staging and resuming check all pending positions. Running checks at most 20 and respects available site capacity. The service locks the original lists, memberships, identities and proof ranges. It verifies the approved snapshot, the original purpose, unchanged address, consent evidence and generation, global holds, suppressions and local images. A still-valid original list can qualify someone after a different list is withdrawn. Unknown evidence blocks the transaction. Erasure retires the affected snapshot. Its positions cannot be remapped, and an operator can still stop pending work.

The existing site marker lock serializes these short operations. The service checks generation and original database session, locks the budget and inputs, then records the command, simulated result and reservation in one transaction. No transport can have started if it rolls back. The 20-second elapsed-time check guards the write and commit. A blocking database call can still take longer. The filesystem can also change after the final image check.

Simulations consume at most 20 units in a rolling minute and 1,000 in a rolling hour across campaigns. Exclusions use no units. The page offers a refresh time when limits apply and the command checks capacity again. Missing or inconsistent reservation data that fails verification blocks a run. More than 1,000 recent run rows also blocks a run until the window shrinks.

The per-campaign checksum chain detects altered fields and missing interior rows. It cannot establish that a complete suffix or a whole history has been deleted. Back up the full site. Do not use the M01-only reset, recovery or retirement commands on campaign sites.

## Scope of verification

The [maintainer tests](../tests/editor/README.md) use isolated WordPress 7.0, PHP 8.4.28, MySQL 8.4.13 and active YOOtheme Pro 5.0.59. The migration fixture uses historical layout data. The upgrade fixture prepares eight approvals on alpha.50 and carries them into alpha.51. It checks permissions, scheduled work, duplicate requests, partial progress over 22 recipients, competing writes, missing media, changed consent, additions, complaints, retired audiences and disconnections immediately before insertion and commit. It independently reconstructs each event chain.

The separate in-memory clock test models 1,000 positions over ten campaigns to exercise the hourly ceiling. It is a deterministic arithmetic check. The DD-05 synthetic workload qualification with 10,000 staged entries, 1,000 worker outcomes and measured throughput remains open. So do automatic worker selection, leased attempts, retry classification, uncertain outcomes, separate test and confirmation intents, and operational recovery. No live site, provider, production scheduler or mail system participated.

## Verification results

| Suite | Passed |
|---|---:|
| Access, consent, privacy and retention | 665 |
| InnoDB | 179 |
| WordPress upgrade from alpha.50 | 60 |
| Newsletter content, layout, profile, media and rendering | 709 |
| Storage, editor, previews and historical migration | 50 + 83 + 93 + 34 |
| Campaigns, audience plan, proof, audience integration, timing and approval | 46 + 27 + 65 + 55 + 134 + 81 |
| Rehearsal transitions, clock and rate windows | 89 |
| WordPress queue integration | 85 |
| **Regression total** | **2,455** |
| Additional clean installation, Dutch diagnostics and browser checks | 56 + 5 + 6 |

All suites above passed on the final source or its byte-identical ZIP. PHP lint covered 91 files. Both public fragment forms passed their checks. The Dutch catalog contains 1,128 translation keys, including four plural entries. All placeholders and gettext round trips passed.

The package contains 61 files and 325,050 bytes. SHA-256 `9f6edb5772e0097ff6db5cee51f8a1534f340da68889c68acac96c9b7dd2e965`.

The offline browser regression ran the real YOOtheme editor in Chromium and mobile-sized WebKit. Desktop selection of an existing Media Library image, save, close and reopen passed. In both engines, Back returned from the image to Newsletter and stopped there. The list destination had a local stand-in. Mobile Save Layout placement is unchanged and deferred.
