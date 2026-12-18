# M03c · Approve a private rehearsal

This development increment builds on the [qualified audience checkpoint](M03-alpha.48-audience-verification.md) at `e3c1bc564198a89f50728201154b618511c50429`. It exercises DD05-01 and DD05-02 and the timing portion of DD05-03. M03 is still in progress. This decision is valid only for a local rehearsal. A future delivery worker must never treat it as permission to send.

## Operator workflow

1. On isolated staging, keep outbound mail disabled and use only synthetic .invalid addresses. Back up all tables, posts, metadata and private keys. Replace the plugin in place. Keep the existing campaign and audience records.
2. Go to **YT News → Campaigns**. Open a prepared campaign and a saved audience with qualifying test recipients. An administrator initializes the approval table once. Viewing a campaign does not initialize it.
3. Choose a future time in the WordPress site time zone or leave it empty for the time of approval. A skipped local hour is invalid. A repeated hour requires an explicit UTC offset. Review the UTC conversion, frozen HTML and plain text, warnings, subject, sender, reply address, proposed route and audience totals.
4. Confirm the checkbox and choose **Approve rehearsal**. Reopen the campaign to check its historical decision. A later site time zone change displays a warning and preserves the originally recorded instant. A new decision requires a new campaign.
5. Delegated accounts require read, yt_news_prepare_campaigns and yt_news_control_campaigns. An administrator retains the site setup step. No automatic role changes occur.

## What the record means

The local adapter is always disabled. The selected WordPress or SMTP route is an intention. The estimated batch count uses 20 per minute and a maximum of 1,000 per hour. There are no worker jobs, transport calls or scheduler events for this decision. The rehearsal retains the existing limits of ten lists, 100 associations and 200 relevant consent events per scope.

The site-local table yt_news_rehearsal_approvals has one primary key per campaign and a unique request ID. It records the approval actor, UTC timestamp, reviewed intent, time zone, offset, selected time, content hashes, draft revision, audience ID, audience digest, unique count, proposed route and simulated limits. Sender, reply address and rendered bytes remain bound through the frozen campaign. The approval contains no copied subscriber mailboxes, tokens or raw proof records. Opening a record checks its checksum, row bindings, canonical content and original audience. An affected decision becomes unavailable after verified erasure retires that audience.

A fresh read at review detects changed evidence or assets. At approval the service acquires the marker lock, locks the campaign, snapshot, zone options and selected inputs under InnoDB repeatable read, then recomputes the audience digest. Locking reads cover membership and consent ranges including the gaps for additions. The decision requires positive eligibility and unchanged local image bytes, references and metadata. Input locks persist through the conditional insert. Every approval insert requires the original database session. The same signed request by the same actor can return the first result without changing its time. Other decisions cannot replace it. A lost response requires checking the campaign status.

Local files can change after inspection. The application cannot lock the filesystem in the MySQL transaction. Future dispatch still requires independent verification of assets, current consent and suppression, the permitted original audience, transport identity and operational readiness. Historic decisions remain historical.

## Verification

The installable package contains 57 files and 308,370 bytes. SHA-256 `1c0cbc50637051378507bceea06687a7fd724acedfab26c0e267005365f83bab`. The isolated runtime uses WordPress 7.0, PHP 8.4.28 and MySQL 8.4.13. Only YOOtheme Pro 5.0.59 was activated in editor and campaign tests. Historical .58 data was used only in the layout migration case.

| Suite | Passed |
|---|---:|
| M01 isolated access, consent, privacy and retirement | 665 |
| M02 isolated newsletter rendering and settings | 709 |
| M01 InnoDB | 179 |
| WordPress lifecycle and alpha.48 upgrade | 60 |
| Private draft storage | 50 |
| YOOtheme native editor | 81 |
| Email previews and export | 93 |
| Historical layout migration | 34 |
| Frozen campaign and image integrity | 46 |
| Snapshot encoding, validation and erasure | 27 |
| Consent history validation | 65 |
| WordPress audience and privacy integration | 55 |
| Clock, DST, numeric offsets and historical time | 134 |
| WordPress approval and concurrency integration | 81 |
| **Total** | **2,279** |

All suites passed on the final source or its byte-identical package. No earlier run is added to the total. Additional checks include PHP lint for 86 files, public confirmation and unsubscribe forms, ZIP CRC and source parity, and Dutch gettext round trips and placeholders for 1,092 keys.

The approval tests start on alpha.48 with six saved audiences and a local image. They cover granted and revoked permissions, invalid requests, immediate and repeated local times, changed site zone, image replacement and deletion, withdrawal, audience growth, loss of the database connection before insertion, concurrent list update, replay, competing approvals, altered approval data, retired audience, unchanged YOOtheme website and unchanged scheduler hooks. The separate audience suite upgrades from alpha.47.

Run the [maintainer tests](../tests/editor/README.md) only on disposable sites. The integration harness uses real WordPress handlers and YOOtheme server code from PHP CLI. Browser interaction, WordPress plugin upload, external mail clients, MariaDB and production hosts were not tested. No SMTP, provider or connected WordPress credentials were used. The previous M01-only recovery, reset and retirement commands remain unsuitable for M03 sites.

## Next increment

Implement the durable simulated queue and explicit control states behind the dispatch inhibit. Verify one logical job per approved synthetic recipient, renewed eligibility checks, pause and stop, restart safety and bounded batch execution. Separate actual transport approval remains outside M03.
