# M01a — Foundation / first development candidate

Version 0.1.0-alpha.1, 17 Dec 2026. Q0 owner-operated staging via CR-02. This is a bounded first increment of authorized M01 only; not completion of M01 or any subsequent milestone.

Implemented: WordPress bootstrap, single-site/readiness checks, initial administrator capability, persistent inhibit, explicit schema initialization, scoped database lock, exact initial table collation/engine/columns/unique-key verification, real rollback probe, safe read-only state on failure, explicit retry only where not marked recovery-required, list create and archive via nonce/capability protected POST; immutable numeric list identity, no consent purpose (version 0 means unconfigured), unique request key/replay; UTC timestamps. Read-only list display capped at 100 in this early build. WordPress-native menu. No new dependencies, no transport, cron, enrollment, public endpoints or third-party/plugin changes, no actual subscriber table. English translatable strings; full delegated administration, Dutch translations, subscriber/list membership/consent/notice, CSV, rights, recovery/purge workflows later in M01. No data removed on deactivation or uninstall. No actual support/qualification claim.

Owner staging verification:
1. Back up staging. Upload ZIP, activate; open YT News > Overview. Confirm no error and reported versions, all platform checks pass, readiness initially uninitialized. No sending or real data.
2. Click Initialize and verify database once. Expect status Ready, schema 1, and rollback verified. If not, report diagnostic without further changes. This writes only our namespaced table and persistent options/cap, rolls back synthetic row.
3. Mailing Lists: create "Development test", verify active/no consent purpose; archive and verify retained ID; optionally create another list and ensure distinct ID. No real contact details.
4. Deactivate/reactivate, check lists unchanged and readiness still ready. Confirm ordinary WordPress/YOOtheme and existing Forms unaffected. Do not remove plugin data or use production.
5. Report observations and errors. No need for terminal commands; screenshot of Overview and list page adequate for first practical report, not claim of complete ledger.

Static checks: package inspection, source inspection for absent mail/network functions and no cron/public enrollment, ZIP extraction integrity and source hash. PHP lint and actual WordPress/transaction checks cannot be executed in this workspace; owner staging evidence pending. No P/A/S test ID accepted yet. P02/P03/P04/P05/P06/P07/P08/P09/P11/P15/P17, A05 and S01–S05/S20 partial implementation potential; none logged as passed without test execution. Do not label production ready or M01 complete. GPLv3 source and package. 

Package: YT_News_0.1.0-alpha.1.zip (21,517 bytes), SHA-256 f5a3cc192a4d2011b5ee60572b517edf1d1d7f26c724e6ce5bd91545fd50c6eb. Five package members byte-compared with source; ZIP integrity passed and static scan found no mail/network/cron/REST registration calls. No PHP lint or runtime acceptance.
