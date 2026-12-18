# YT News · M01 acceptance review

18 December 2026 · Plugin foundation and local audience · 0.1.0-alpha.42

**Decision proposed — submit the M01 implementation for isolated staging review.** The local candidate passed the checks below. Owner acceptance remains open. M02, deployment, actual enrollment, sending, integration with Forms4YT and a merge to main remain outside this decision.

## One check on staging

On the isolated WordPress site with outbound email disabled, upload **YT_News_0.1.0-alpha.42.zip** using Plugins → Add Plugin → Upload Plugin. Choose **Replace current with uploaded**. Keep the existing data.

Open **YT News → Diagnostics → Copy diagnostic report**. In Dutch, use **YT News → Diagnose → Diagnoserapport kopiëren**. The report should show **0.1.0-alpha.42** and **dispatch_inhibited** should say **ready**. Send only the copied JSON. If the browser blocks copying, expand **View diagnostic report**. Leave warnings unchanged. No reset, deletion, key setup or mail test is needed.

The last supplied report, dated 18 December at 05:52:28 UTC, showed an uninitialized privacy journal and an address check needing attention. An address outside the .invalid test domain is enough to trigger the latter. Neither finding has been rechecked on that site. The earlier phone screenshots demonstrate the previous test unsubscribe page and acknowledgement. They do not establish which lists changed.

## What is ready for review

- Manage lists, pending memberships and versioned notices. Preview a CSV of up to 100 data rows and 64 KiB, then review the counts before committing. Import alone grants no permission.
- Exercise confirmation, withdrawal, resubscription, reviewed evidence and protective blocks with synthetic records. Opening a test link makes no consent change. Test confirmation leaves real delivery disabled.
- Review synthetic privacy requests, make scoped exports and apply retention holds. A periodic review records whether retained blocks remain necessary. Changes to the set reopen review. No automatic release is available.
- If an administrator already knows an erased synthetic address, an explicitly confirmed match can strengthen its older suppression marker with the private key. The record stays blocked. Existing markers continue working without conversion. No such action is requested on staging.
- Use English or Dutch WordPress administration. Existing list titles and consent text stay as entered. Copy a diagnostic report containing build, UTC time and check results.

### Changes since alpha.41

Confirmation, privacy actions and CSV commits recheck deadlines after database waits. Membership removal now binds authorization to both identities. Offline cleanup rechecks protections while holding locks and stops on a database session change. Old retirement plans cannot be reused. No new custom tables are required. A review creates one site option on demand.

## Candidate identity

Q0 entry is recorded in docs/Q0-entry-qualification-record-v0.2.md at the start of M01, based on the owner’s isolated-site confirmation and CR-02. The branch started from `524f0ff194954cc8ebe023d045cb4418ca427a84`. The expanded local test environment described below is new since Q0. The earlier staging record showed foundation readiness. Owner backup and recovery evidence is still separate.

| Item | Exact value |
|---|---|
| Repository | hankimuye/YT-News |
| Development branch | m01-foundation-audience |
| Product and tests | `401d5779aab2cb88a7b6928cd52098914eade3ba` |
| Predecessor | `b8355fcdc46488f1c65014e240317c4d79334adb` |
| Package | YT_News_0.1.0-alpha.42.zip · 209,495 bytes · 35 files under yt-news/ |
| SHA-256 | `a40d0db14b27f542650d48ef5b9b2457c66bdb127048044a5886e4ec2f8c57e8` |
| Upgrade input | YT_News_0.1.0-alpha.41.zip · SHA-256 `ef3d4be282bb7357765c34289c6088f1002cc9561508dafbe4f65664c0d76bee` |
| Evidence | YT_News_M01_Consolidated_Verification-alpha.42.zip · review and logs only |

The review is a separate documentation change on the same branch. The evidence archive records both revisions and per-file hashes. The plugin ZIP excludes tests, credentials, site data and core files.

## Verification results

| Run | Passed | Failed | Evidence inside the review ZIP |
|---|---:|---:|---|
| Isolated PHP | 665 | 0 | candidate/suites.txt |
| Disposable MySQL | 179 | 0 | candidate/database.txt |
| Clean WordPress lifecycle | 56 | 0 | candidate/wordpress.txt |
| **Local total** | **900** | **0** | Counts assertions across scenarios |
| Upgrade from alpha.41, overlaps the clean run | 60 | 0 | candidate/upgrade.txt |

Additional results are excluded from 900. All 51 PHP files passed lint. Both isolated visitor GET pages rendered. The local suite passed with the IDN converter disabled (165) and separately with sodium secretbox functions disabled (150). These are targeted disabled-function runs. The alpha.41 baseline passed 465 isolated checks plus both renders. See candidate/lint.txt, candidate/without-intl.txt, candidate/without-sodium.txt and base/.

The 665 checks cover access (171), contact links (50), deadlines (73), local audience (167), retention policy (80), retired startup (9), retirement (86) and block review (29). Dutch catalog validation covered 869 entries including four plurals, placeholder parity and a binary catalog round trip. WordPress loaded Dutch labels. Five diagnostics checks used a simulated clipboard in Node, including permission refusal and fallback markup. See candidate/clipboard.txt and candidate/locale.txt. Browser permissions and full Dutch usability remain unverified.

### Test conditions and reproducibility

Use the test tree at the product revision above. The maintainer instructions are in tests/M01-verification.md and tests/wordpress/README.md. They require a disposable environment. Do not run these destructive fixtures on staging. The owner check uses only Diagnostics.

- PHP 8.4.29 CLI with mysqli, intl, mbstring and sodium. Mail was disabled. The database suite used MySQL 8.4.13, InnoDB, WordPress 7.0 database components, two independent connections, deliberately delayed writes and injected failures. Selected clocks, user checks, uploads and HTTP variables were simulated.
- The separate WordPress suite used unchanged core files required for bootstrap and installation from WordPress/WordPress 7.0 at `b16cd68ea199838d8f9daf0ff7e3f35042ba0ad0`. It ran real roles, nonces, gettext, options, anonymous action hooks, activation, deactivation, uninstall and reinstall. The current user and HTTPS flags were supplied by the harness. Cron was invoked directly. The harness blocked outgoing WordPress HTTP and mail.
- The upgrade started with the alpha.41 package and seeded a pending membership, notice, protected record and visitor links. The candidate preserved those records, honored the earlier links and stayed inhibited. This checks file replacement and plugin lifecycle without a browser.
- The owner's WordPress 7.2, PHP 8.5, Apache, YOOtheme Pro 5.0.59 and MySQL 8.0.46-37 environment was not accessed. The approved database compatibility adjustment is unchanged. No conclusion about real mailbox control, live cron timing, Apache routing or private backup custody follows from these tests.

### Defects found during qualification

A delayed privacy export could cross its deadline. Regression tests now reject late export, correction, erasure, CSV and confirmation writes. Competing suppression and an interrupted database connection exposed risks during offline cleanup. With the fixes, the newly protected record survived and the disconnected writer could not replay a delete. An initial marker conversion ignored an individual hold after the site hold was lifted. The corrected conversion now respects both holds. The final logs show the reruns. Initial fixture expectations were corrected to account for the intentional site budget record.

## IP-01 verification ledger

This ledger uses the 50 M01 IDs from IP-01 §5 and the expected outcomes in DD-01, DD-02 and DD-07. It updates the earlier M01 reviews without changing the approved scope. A **local pass** means the expected result was observed for the defined M01 scenario with synthetic data. **Partial** identifies the missing part of the evidence. **Dependency** requires an unimplemented component. No partial or dependent item is counted as fully verified.

**50 assigned checks** · 41 local passes · 7 partial · 2 dependent. The 900 assertions are supporting evidence across these checks.

For each ID, look up the same ID in candidate/database.txt, candidate/wordpress.txt or candidate/upgrade.txt. The isolated suite names in candidate/suites.txt identify additional cases in the corresponding test files. The test scripts and design tables specify expected outcomes. The rows below record observations and remaining gaps.

### Platform and lifecycle

| ID | Result | Observation and limit |
|---|---|---|
| P02 | Partial | Without a theme, the audience screens loaded and authoring was absent. Incompatible YOOtheme and existing draft preservation require M02. |
| P03 | Partial | No Forms dependency or enrollment appeared on bare WordPress. Stable and unsupported Forms installations need later integration testing. |
| P04 | Local pass | Activation stayed inhibited with no automatic schedule. Initialization created ten InnoDB stores with site budget metadata and no subscribers. A second initialization preserved that state. |
| P05 | Local pass | A nondefault prefix and Unicode label round-tripped. A separate WordPress option survived reinstall and retirement. |
| P06 | Dependency | Draft changes after approval require the editor and an immutable campaign snapshot. |
| P07 | Local pass | Concurrent identity creation converged on one row. Replaying a list request reused the list. |
| P08 | Local pass | Failed audit writes and mid-operation deletion errors rolled back. A changed database session could not continue cleanup. |
| P09 | Local pass | A competing migration owner was refused. An interrupted table creation left the version unchanged and subsequent writes blocked. |
| P10 | Local pass | Replacement preserved alpha.41 audience state, suppression and pending links. A simulated newer schema refused writes. |
| P11 | Local pass | Deactivation stopped the schedule. Reactivation retained associations and kept dispatch inhibited. Future queue recovery needs queue tests. |
| P12 | Local pass | Core removed the disposable plugin copy. Audience data and an unrelated option persisted across reinstall. |
| P13 | Local pass | Only an eligible disposable inventory could be retired. Missing backup confirmation, a stale plan and protected data blocked removal. Empty tables, the retirement flag and unrelated settings remained. |
| P15 | Partial | Ten admin renders, a scoped export and diagnostics excluded seeded secrets. External logs, later rendering and transport artifacts remain outside these tests. |
| P17 | Partial | Dispatch stayed inhibited after activation, replacement, recovery safeguards and reinstall. Independent campaign stops and worker attempts need later components. |

### Audience, consent and privacy

| ID | Result | Observation and limit |
|---|---|---|
| A01 | Local pass | Surrounding spaces and domain case resolved to one stored identity. A second create returned an existing-record result. |
| A02 | Local pass | A case-only local-part collision put the original record under review. Suppression and erasure blocked case variants. Dispatch is disabled. |
| A03 | Local pass | Unicode and ASCII domain forms resolved to one identity with intl. Malformed input, multiple @ signs, controls and non-ASCII local parts were rejected. |
| A04 | Dependency | Deduplication and contributing list origins need the M03 campaign selection and recipient snapshot. |
| A05 | Local pass | Creating lists gave no grant. Renaming preserved scope and archiving preserved the complaint block and event count. |
| A06 | Local pass | Changing a notice invalidated an existing grant, an earlier CSV preview and a confirmation reviewed before the change. |
| A07 | Partial | Missing agreement and an unassociated list created no intent. Spam rejection, forged form bindings and ordinary contact submissions need Forms integration. |
| A08 | Local pass | One explicit request created an assertion, one pending intent and one captured test link. No grant followed until confirmation. |
| A09 | Local pass | Anonymous WordPress GET and review POST left the intent pending. Explicit confirmation granted only the reviewed test scope. Replay failed. |
| A10 | Local pass | Tampered, wrong-purpose, replayed, superseded and expired proofs failed, including expiry during an InnoDB lock wait. |
| A11 | Local pass | A second connection committed withdrawal before confirmation acquired the subscriber lock. The old proof failed and the scope remained withdrawn. |
| A12 | Local pass | The list cooldown and fourth request across lists blocked repeats. A repeat on a granted list created no event. Fixture timestamps simulated elapsed time. |
| A13 | Local pass | A scoped withdrawal preserved the second grant. Repeated POST had no extra effect. Campaigns with multiple contributing lists remain under A04. |
| A14 | Local pass | Repeated global withdrawal wrote one event. Import replay and legacy review could not reopen consent. Pending confirmation also failed after withdrawal. |
| A15 | Local pass | An invalid proof revealed no identity. Same-site contact, privacy link and fallback checks passed. Live contact monitoring and optional email headers were not exercised. |
| A16 | Local pass | After global withdrawal, a fresh request and confirmation restored just one selected test scope. Actual mailbox ownership remains unverified. |
| A17 | Local pass | Objection, complaint, provider hold and unresolved state each blocked CSV and fresh requests. A pending proof failed after a complaint. Switching direct transports needs later testing. |
| A18 | Local pass | Seven mixed CSV rows reconciled through preview, commit and replay. Only one new pending association was added, with no consent event. Upload handling was simulated and mail disabled. |
| A19 | Local pass | Missing attestation failed. Reviewed fictional evidence remained distinct and repeat-safe, and could not override a withdrawal. Actual evidence verification remains with the controller. |
| A20 | Local pass | Competing imports, identity and membership writes, confirmation requests and redemptions produced no duplicate associations, intents or grants. |
| A21 | Local pass | A verified synthetic request permitted one scoped export. Wrong subject, administrator, key, replay and expiry were denied. No real identity check or browser download was performed. |
| A22 | Local pass | Correction blocked the old identity and left the new one unverified without lists or grants. Failed audit insertion rolled back the correction. |
| A23 | Partial | Holds blocked erasure. Approved test erasure removed email and memberships. The keyed block survived restore. Pending campaign inhibition and aggregate preservation need queue and campaign evidence. |
| A24 | Local pass | WordPress scheduled a single job and ran its callback. Holds prevented cleanup. Audit failure rolled back deletion and manual retry succeeded. Simulated annual expiry reopened review without releasing any block. |

### Administration, security and operations

| ID | Result | Observation and limit |
|---|---|---|
| S01 | Local pass | The administrator received the News grants. Editors, authors, contributors and subscribers had none. No Forms plugin was installed. |
| S02 | Local pass | Activity and audience delegation stayed separate from privacy privileges. The isolated tests checked all 21 registered privileged actions for unauthorized access. Future editor and integration routes need their own checks. |
| S03 | Local pass | Conflicting request IDs, stale notice edits and changed subjects were rejected. A list removal could not be redirected to a different list. Revoking the grant overrode a valid nonce. |
| S04 | Local pass | WordPress denied mutation by GET and missing, malformed, wrong-action and wrong-user nonces. Ten admin page reads left the audience unchanged. Isolated route tests extended coverage. |
| S05 | Local pass | Invalid IDs, control characters, markup, oversized identifiers and excess CSV rows failed. Browser uploads, builder media and mail headers were not exercised. |
| S07 | Local pass | Scanner visits, forged reviews, replay, expiry and competing redemptions could not silently confirm a subscriber. Explicit confirmation left actual eligibility unchanged. |
| S08 | Local pass | Both withdrawal scopes were repeat-safe. Withdrawal remained available under peer or mailbox throttling. Optional one-click mail handling needs transport qualification. |
| S09 | Local pass | Peer, mailbox and site thresholds blocked excess requests. Failed intents rolled back reservations. Expired buckets were removed in bounded batches without touching live ones. |
| S20 | Local pass | The privacy journal, block summary, diagnostic JSON and ten admin surfaces passed seeded redaction checks. These tests cover plugin outputs only. |
| S21 | Local pass | Restricted one-use export, verified correction and erasure respected scope and lock-time expiry. Old consent did not transfer to a new address. All identity evidence was synthetic. |
| S22 | Partial | Holds, annual review, failed cleanup, safe retry, retained keyed blocks and same-host restore passed. Independent custody, owner recovery and reconciliation against later live changes remain unverified. |
| S24 | Local pass | Reinstall preserved data and kept dispatch disabled. Authorized disposable retirement left unrelated options intact. A protected history vetoed destructive cleanup. |

## Recovery and decision

A disposable logical restore to a separate schema on the same host reproduced the recovery checkpoint with the matching private key and preserved the block on an erased address. A missing or mismatched key prevented protected admission. This exercise cannot establish physical backup independence or recoverability on the owner's server.

Normal deactivation and uninstall preserve audience data. The separate offline retirement exercise removed only eligible synthetic rows and named settings, retaining empty tables, a retirement flag and key custody information. It gives no authority for a production purge. Keep the private key separately backed up outside the web root. Do not send it with diagnostics.

If an update fails, keep delivery disabled and stop further changes. Preserve the current database, private key and newest suppression history. Do not downgrade or restore an older snapshot over later withdrawals. Recovery requires a separate isolated copy, matching key, a fresh checkpoint for this build and reconciliation before any return to service. No owner backup, recovery, downgrade or site change was performed during this review.

**Next decision.** Review the staging report first. Resolve or document a decision on any open staging findings before asking the owner to accept M01 at the product revision above. The integration evidence stays attached to its original IDs. Formal M01 acceptance does not itself authorize M02, a main merge, live enrollment or delivery.
