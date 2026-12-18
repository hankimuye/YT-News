# Q0 — Entry qualification disposition v0.2 (owner-operated staging)

17 December 2026. IP-01 v1.0; CR-02 approved. Owner selected existing isolated staging and ZIP handoff, supplied version details, confirmed no real subscriber data and outbound mail disabled, explicitly instructed completion of Q0 and proceeding with M01. No production access requested. Q0 was previously blocked due to absent local runtime; the selected owner-operated environment removes the provisioning blocker. Runtime evidence cannot be directly observed here.

| Gate | Disposition |
|---|---|
| E01 | Documentation-only remote baseline verified in Q0 v0.1; branch m01-foundation-audience created from Q0 commit 524f0ff194954cc8ebe023d045cb4418ca427a84. Main unchanged. ZIP candidate source and checksum recorded with package. |
| E02 | Owner-reported WP 7.2/PHP 8.5/Apache, mysqli, DB 8.0.46-37, mysqlnd 8.5.13; CR-02 allows exact additional qualification target. Actual platform and database InnoDB/schema/transaction rollback verification deferred to explicit first-run staging readiness gate, which must pass before audience storage is enabled. |
| E03 | Installed YOOtheme Pro 5.0.59 owner-reported; no archive bundled or extraction needed. Forms4YT stable source and ZIP identity verified read-only in Q0 v0.1; no changes. Native builder qualification remains M02. |
| E04 | GPLv3 source license verified; first increment uses WordPress APIs only, no bundled third-party dependencies or theme code. Actual staging versions and licensing of installed products remain owner responsibility. |
| E05 | Owner confirmed isolated staging, no real subscribers and outbound email blocked; no mail functionality in candidate. Owner installs/runs first candidate; ensure staging backup/snapshot before installation. Backup/reset evidence requested as part of staging handoff, not claimed verified. |
| E06 | Build workspace lacks PHP runtime, WP and database. ZIP/static source inspection only here; real PHP/schema/lifecycle/list tests delegated to owner on isolated staging under explicit authorization. |

**Disposition:** owner-directed M01 entry permitted for guarded development ZIP, not Q0 runtime certification. The initialization page is a preflight: exact platform detection, single site, mysqli, candidate database version, owned InnoDB/utf8mb4 table, unique request key and actual write/rollback. Until the owner demonstrates readiness the audience feature is blocked. No real data, real email, external service, Forms changes, main merge, new milestone or claim of check acceptance. If any gate fails do not proceed; report diagnostic and review. Remaining M01b/M01c subscriber, consent/import, privacy work will follow verification of this increment.
