# Private editor checks

These are maintainer tests for a disposable single site. They install WordPress, create accounts and change options in a fresh database. Never point them at an existing installation. They use fictional addresses and require no live credentials or mail service.

## Preparation

Use the [WordPress verification environment](../wordpress/README.md) with Python 3, PHP CLI, the listed extensions and a disposable MySQL server bound to 127.0.0.1 on port 35078. Give that server its own empty `yt_news` database. Store its throwaway root password in `test-password` with permissions 0600 in the private runtime directory. Disable outbound network access. The runners also block WordPress HTTP requests, trap attempts to send mail and disable PHP mail.

Set the following environment variables to absolute paths.

| Variable | Local input |
|---|---|
| YT_NEWS_PHP | PHP CLI executable |
| YT_NEWS_WP_CORE | Unconfigured WordPress 7.0 tree including wp-admin, wp-includes and front controller |
| YT_NEWS_WP_EXTRA | Optional overlay of additional unchanged core files from the same commit when using partial sources. Leave unset for a complete tree. |
| YT_NEWS_TEST_RUNTIME | Private directory holding the disposable password file |
| YT_NEWS_WP_SCRATCH | Private, writable temporary directory outside the web root and core tree |
| YT_NEWS_THEME_ROOT | Directory containing 59/yootheme, extracted locally from the maintainer's licensed YOOtheme Pro package |

The theme directory must contain the theme's own style.css and functions.php. Keep these trees and any credentials outside the repository. The test copies each theme into a temporary WordPress installation. Only YT News belongs in the installable ZIP.

## Run from the repository root

Use trusted plugin archives. Python assertions must be enabled. The isolated PHP tests use the local checkout, which must match the candidate ZIP. The WordPress tests install the supplied archives. The storage test uses 5.0.59.

```sh
export YT_NEWS_DISPOSABLE=yes
ZIP=/absolute/path/to/YT_News_0.1.0-alpha.117.zip
PRIOR116=/absolute/path/to/YT_News_0.1.0-alpha.116.zip
PRIOR111=/absolute/path/to/YT_News_0.1.0-alpha.111.zip
PRIOR110=/absolute/path/to/YT_News_0.1.0-alpha.110.zip
PRIOR109=/absolute/path/to/YT_News_0.1.0-alpha.109.zip
PRIOR108=/absolute/path/to/YT_News_0.1.0-alpha.108.zip
PRIOR107=/absolute/path/to/YT_News_0.1.0-alpha.107.zip
PRIOR106=/absolute/path/to/YT_News_0.1.0-alpha.106.zip
PRIOR105=/absolute/path/to/YT_News_0.1.0-alpha.105.zip
PRIOR104=/absolute/path/to/YT_News_0.1.0-alpha.104.zip
PRIOR103=/absolute/path/to/YT_News_0.1.0-alpha.103.zip
PRIOR102=/absolute/path/to/YT_News_0.1.0-alpha.102.zip
PRIOR101=/absolute/path/to/YT_News_0.1.0-alpha.101.zip
PRIOR100=/absolute/path/to/YT_News_0.1.0-alpha.100.zip
PRIOR99=/absolute/path/to/YT_News_0.1.0-alpha.99.zip
PRIOR98=/absolute/path/to/YT_News_0.1.0-alpha.98.zip
PRIOR97=/absolute/path/to/YT_News_0.1.0-alpha.97.zip
PRIOR96=/absolute/path/to/YT_News_0.1.0-alpha.96.zip
PRIOR95=/absolute/path/to/YT_News_0.1.0-alpha.95.zip
PRIOR94=/absolute/path/to/YT_News_0.1.0-alpha.94.zip
PRIOR93=/absolute/path/to/YT_News_0.1.0-alpha.93.zip
PRIOR92=/absolute/path/to/YT_News_0.1.0-alpha.92.zip
PRIOR91=/absolute/path/to/YT_News_0.1.0-alpha.91.zip
PRIOR90=/absolute/path/to/YT_News_0.1.0-alpha.90.zip
WPMS=/absolute/path/to/wp-mail-smtp.4.11.0.zip
TRIAL_PRIOR=/absolute/path/to/YT_News_0.1.0-alpha.76.zip
PREVIEW_PRIOR=/absolute/path/to/YT_News_0.1.0-alpha.75.zip
SETTINGS_PRIOR=/absolute/path/to/YT_News_0.1.0-alpha.74.zip
SINGLE_PRIOR=/absolute/path/to/YT_News_0.1.0-alpha.60.zip
LOAD_PRIOR=/absolute/path/to/YT_News_0.1.0-alpha.59.zip
WORKER_PRIOR=/absolute/path/to/YT_News_0.1.0-alpha.58.zip
RECOVERY_PRIOR=/absolute/path/to/YT_News_0.1.0-alpha.57.zip
CONFIRMATION_PRIOR=/absolute/path/to/YT_News_0.1.0-alpha.56.zip
CAPTURE_PRIOR=/absolute/path/to/YT_News_0.1.0-alpha.55.zip
LIMIT_PRIOR=/absolute/path/to/YT_News_0.1.0-alpha.54.zip
FAIR_PRIOR=/absolute/path/to/YT_News_0.1.0-alpha.53.zip
RENAME_PRIOR=/absolute/path/to/YT_News_0.1.0-alpha.52.zip
QUEUE_PRIOR=/absolute/path/to/YT_News_0.1.0-alpha.51.zip
APPROVAL_PRIOR=/absolute/path/to/YT_News_0.1.0-alpha.50.zip
AUDIENCE_PRIOR=/absolute/path/to/YT_News_0.1.0-alpha.48.zip
CAMPAIGN_PRIOR=/absolute/path/to/YT_News_0.1.0-alpha.47.zip
LATEST_PRIOR=/absolute/path/to/YT_News_0.1.0-alpha.46.zip
LEGACY_PRIOR=/absolute/path/to/YT_News_0.1.0-alpha.45.zip
PRIOR=/absolute/path/to/YT_News_0.1.0-alpha.44.zip
EARLIER=/absolute/path/to/YT_News_0.1.0-alpha.43.zip
"$YT_NEWS_PHP" tests/editor/content.php
"$YT_NEWS_PHP" tests/editor/layout.php
"$YT_NEWS_PHP" tests/editor/media.php
"$YT_NEWS_PHP" tests/editor/profile.php
"$YT_NEWS_PHP" tests/editor/html.php
"$YT_NEWS_PHP" tests/editor/text.php
"$YT_NEWS_PHP" tests/editor/render.php
"$YT_NEWS_PHP" tests/editor/test-message.php
python3 tests/editor/wordpress-mail.py "$ZIP"
python3 tests/editor/test-capture.py "$ZIP" "$CAPTURE_PRIOR"
python3 tests/editor/capture-worker.py "$ZIP"
"$YT_NEWS_PHP" tests/editor/confirmation-message.php
python3 tests/editor/confirmation-lifecycle.py "$ZIP" "$CONFIRMATION_PRIOR"
python3 tests/editor/confirmation-guards.py "$ZIP"
python3 tests/editor/confirmation-notice.py "$ZIP"
python3 tests/editor/confirmation-queue.py "$ZIP"
"$YT_NEWS_PHP" tests/editor/rehearsal-recovery.php
python3 tests/editor/recovery.py "$ZIP" "$RECOVERY_PRIOR"
python3 tests/editor/recovery-faults.py "$ZIP"
python3 tests/editor/storage.py "$ZIP"
python3 tests/editor/roundtrip.py "$ZIP" 59 "$EARLIER"
python3 tests/editor/email.py "$ZIP" 59 "$PRIOR"
python3 tests/editor/theme-upgrade.py "$ZIP" "$LEGACY_PRIOR"
python3 tests/editor/campaigns.py "$ZIP" "$LATEST_PRIOR"
"$YT_NEWS_PHP" tests/editor/audience-plan.php
"$YT_NEWS_PHP" tests/editor/audience-proof.php
python3 tests/editor/audience.py "$ZIP" "$CAMPAIGN_PRIOR"
"$YT_NEWS_PHP" tests/editor/campaign-time.php
python3 tests/editor/approval.py "$ZIP" "$AUDIENCE_PRIOR"
"$YT_NEWS_PHP" tests/editor/rehearsal-ledger.php
python3 tests/editor/rehearsal.py "$ZIP" "$APPROVAL_PRIOR"
"$YT_NEWS_PHP" tests/editor/rehearsal-outcomes.php
python3 tests/editor/worker.py "$ZIP" "$QUEUE_PRIOR"
python3 tests/editor/rename.py "$ZIP" "$RENAME_PRIOR"
python3 tests/editor/fairness.py "$ZIP" "$FAIR_PRIOR"
"$YT_NEWS_PHP" tests/editor/rehearsal-plan.php
python3 tests/editor/manual-limit.py "$ZIP" "$LIMIT_PRIOR"
python3 tests/editor/slow-worker.py "$ZIP"
python3 tests/editor/queue-window.py "$ZIP"
python3 tests/editor/rehearsal-freshness.py "$ZIP" "$WORKER_PRIOR"
python3 tests/editor/worker-recheck.py "$ZIP"
python3 tests/editor/worker-comparison.py "$ZIP" "$WORKER_PRIOR"
python3 tests/editor/worker-upgrade.py "$ZIP" "$WORKER_PRIOR"
python3 tests/editor/queue-history.py "$ZIP"
python3 tests/editor/workload.py "$ZIP" "$LOAD_PRIOR"
python3 tests/editor/audience-sweep.py "$ZIP"
python3 tests/editor/queue-scale.py "$ZIP" --small
python3 tests/editor/subscriber-capacity.py "$ZIP"
python3 tests/editor/full-overlap.py "$ZIP"
python3 tests/editor/large-scope.py "$ZIP"
python3 tests/editor/single-campaign.py "$ZIP" "$SINGLE_PRIOR"
```

Expect 139 content, 195 layout, 54 media, 203 profile, 25 HTML, 7 text, 95 cross-format, 50 storage and 93 email checks on .59, and 34 explicit theme-upgrade checks. Older .58 layouts are simulated as historical data through the previous plugin release; no .58 installation is used. .59 is the active editor qualification baseline. The email run saves on alpha.44, upgrades, proves preview and exact download parity, saves a profile, exercises permissions, stale revision, changed image bytes and missing image refusal. Each editor run includes an alpha.43 draft with an empty headline. The runner replaces only the plugin files, reopens the existing record and corrects its empty field. It exercises the new example, all supported column arrangements, a real local attachment, validation, the removal of the attachment file in the disposable site and isolation of the existing page. Omit the prior archive to test a clean install instead.

Run the separate [upgrade test](../wordpress/README.md) with alpha.117 first and alpha.116 second to check existing audience records. A unique prefix separates each installation. The runner removes its temporary WordPress files. Discard the whole test database and its password after all runs.

## Review saved selection

From the checkout root, run `python3 tests/editor/saved_selection.py` with PHP CLI 8.3+ on PATH or set YT_NEWS_PHP to its absolute path. This uses the offline fixture below. It checks creation and reuse of approvals, a manual group of 1,000 full-length addresses, rejection of a whole selection of 1,001, changed consent, partial checks and the manual choices. The WordPress browser test `newsletter-guided-browser.py` exercises the saved single recipient and a manual alternative.

## Form requests and double opt-in

From the repository root, use PHP CLI 8.3+ with SQLite3. Point the second command at a trusted checkout of the YT Forms 1.1.0-rc.1 candidate.

```sh
php tests/editor/forms-signup.php
php tests/editor/forms-signup.php ../Forms4YT/yt-forms
php tests/editor/forms-confirmation.php
```

The first suite checks News admission without a real peer. The second exercises the actual Forms submission pipeline with the News bridge. The third follows staged requests through reviewed mail, confirmation, eligibility, withdrawal and expiry. The fixtures use an in-memory SQLite database and local mail recorders. MySQL row locks and mail delivery require separate qualification.

## Background delivery and scheduling

Use PHP CLI 8.3 or later from the checkout root. The Python runner also accepts the path to PHP in `YT_NEWS_PHP`.

```sh
python3 tests/editor/dispatch_run.py --capacity
python3 tests/editor/dispatch_run.py --safety
php tests/editor/dispatch-services.php
```

The capacity fixture exercises a new 1,000-person mailing using the plugin worker with simulated WordPress events, a controlled clock and a local recorder. The safety cases cover confirmation, replay, permissions, timing, withdrawals, rate limits and recovery. The service tests isolate delivery checks and mail responses. Neither suite uses an external mail server. Verify scheduling and transport behaviour on an isolated WordPress installation before relying on them for real newsletters.

## One confirmation for group delivery

These offline checks run against the local plugin source without a WordPress or MySQL installation. Use PHP CLI 8.3+ and Node 20+ at the repository root. The PHP fixture supplies fake WordPress services, a memory database and a local mail recorder. The history test verifies that the reports and saved mailing list read signed groups up to 1,000, show 995 accepted with five waiting, reject 1,001 and omit private positions. The JavaScript test exercises the controller with simulated controls, fetch and timers.

```sh
python3 tests/editor/group_capacity.py
python3 tests/editor/group_run_expiry.py
python3 tests/editor/group_run.py
php tests/editor/group-history.php
php tests/editor/group-messages.php
node tests/editor/group-run-ui.cjs
```

The [1,000-recipient test](../../docs/M04-alpha.115-thousand-recipients.md) starts with a new selection. It advances the simulated clock across the shared hourly limit and checks every handoff, in sequence, including a separate withdrawal during the final batch. The expiry test keeps the same group active until the two-hour limit. The controller test drives the actual JavaScript through 200 PHP-backed responses from a prepared group. The message test uses the plugin’s HTML and plain-text serializers. With Sodium available it uses the plugin’s token implementation. Otherwise it uses a lookup table local to the test process and reports this explicitly.

To check an upgrade, pass the extracted Alpha 116 plugin directory as the only argument to `group_run.py`. Use a trusted local installer. The script verifies the previous version, runs its fixture from a temporary copy and checks the candidate against the resulting records.

## Delivery in batches

Keep outbound access disabled. Run these on the same disposable installation with local mail recorders as the smaller delivery tests. Use the Chromium environment described below for the mobile test.

```sh
python3 tests/editor/newsletter-group-batches.py "$ZIP"
python3 tests/editor/newsletter-group-batches-browser.py "$ZIP"
python3 tests/editor/newsletter-group-batches-safety.py "$ZIP" "$PRIOR116"
```

The main test checks the manual fallback for 20 chosen from 22 and all 22 via the saved selection, including a final batch of two. It checks ordering, message privacy, limits and repeat submissions. The Dutch mobile test confirms a group of six in Advanced, pauses before the last copy, checks Reports and resumes. The safety test upgrades a paused Alpha 116 group. It also checks a rate limit inside a batch, loss of a mail service response and a withdrawal after review.

## Delivery to a small group

Keep outbound access disabled. These tests exercise real delivery controls against local recorders. The browser test uses the Chromium environment described below.

```sh
python3 tests/editor/newsletter-group-delivery.py "$ZIP"
python3 tests/editor/newsletter-group-delivery-faults.py "$ZIP"
python3 tests/editor/newsletter-group-delivery-routes.py "$ZIP" "$WPMS"
python3 tests/editor/newsletter-group-delivery-browser.py "$ZIP"
python3 tests/editor/newsletter-group-delivery-upgrade.py "$ZIP" "$PRIOR116"
```

The main test checks three, four and five chosen readers in separate 22-person selections and a two-reader mailing. The fault tests exercise races, consent changes, transport failures and resuming after a site limit. The routes test checks WP Mail SMTP and dedicated SMTP. The upgrade test covers a prior simulation, a pause between readers, a restore hold, missing evidence and repeat submissions. For the separate simulation controls use the next section.

## Small group checks

Use synthetic subscribers and the isolated site above. The first test opens an approved selection with 22 readers, checks overlapping groups, and returns to ordinary processing. The second interrupts a process and changes consent. The third exercises the private review and results in desktop Easy and mobile Advanced. The capacity test checks five readers among 1,000 subscribers confirmed on ten overlapping lists. The timing test advances the local monotonic clock after an intent and checks that the process pauses only after recording its result. None of these checks require a live mail service.

```sh
python3 tests/editor/newsletter-group.py "$ZIP"
python3 tests/editor/newsletter-group-faults.py "$ZIP"
python3 tests/editor/newsletter-group-browser.py "$ZIP"
python3 tests/editor/newsletter-group-capacity.py "$ZIP"
python3 tests/editor/newsletter-group-timing.py "$ZIP"
python3 tests/editor/newsletter-optimization-upgrade.py "$ZIP" "$PRIOR116"
```

## Newsletter delivery history

Use the same disposable WordPress setup and local recorders as the one-subscriber tests below. These checks run without an external SMTP server or real addresses.

```sh
python3 tests/editor/newsletter-delivery-reports.py "$ZIP" "$PRIOR116"
python3 tests/editor/newsletter-delivery-history.py "$ZIP"
python3 tests/editor/newsletter-delivery-reports-browser.py "$ZIP"
```

The first test uses a result from Alpha 107 through 116, replaces the plugin, then checks read-only navigation, failed writes, access changes and an invalid result among valid entries. The second seeds a full page of signed synthetic records. Check ordering for tied times, one versus twenty records, missing approvals, private names, a failed query, and no writes. The browser test checks English Easy mode and Dutch Advanced mode. Set `YT_NEWS_REPORT_SHOTS` to a private directory to capture screens.

## Easy and Advanced modes

Run the [interface checks](../../docs/M04-alpha.107-interface-mode.md) in disposable WordPress with a local recorder and network access disabled.

```sh
python3 tests/editor/interface-mode.py "$ZIP" "$PRIOR106"
python3 tests/editor/interface-mode-browser.py "$ZIP"
python3 tests/editor/admin-tabs.py "$ZIP"
python3 tests/editor/help-browser.py "$ZIP"
```

The service fixture checks the first-use path and an in-place replacement. Omit the prior ZIP to start fresh. The administrator, writer, preparer and reporter must retain their original permissions. A personal mode change must preserve the draft, stored campaign, options, scheduler and dispatch guard. Check the rejection of a changed draft during initial setup. The browser test follows keyboard and touch interactions in both languages and opens one campaign from both modes. Set `YT_NEWS_MODE_SHOTS` to an empty private directory to capture the interface screens.

## Guided newsletter review

Exercise [Review and send](../../docs/M04-alpha.106-review-and-send.md) on disposable WordPress with outbound mail disabled. Use only the private recorders and synthetic addresses.

```sh
python3 tests/editor/selection-trial.py "$ZIP"
python3 tests/editor/newsletter-guided.py "$ZIP"
python3 tests/editor/newsletter-guided-browser.py "$ZIP"
python3 tests/editor/newsletter-guided-upgrade.py "$ZIP" "$PRIOR105"
python3 tests/editor/newsletter-optimization-upgrade.py "$ZIP" "$PRIOR105"
```

The optional test must return to the saved selection. Check that the first 20 of 22 readers complete automatically and the page resumes when the allowance opens. Cancelling or reloading must leave the private recorder empty. Verify one explicit handoff and rejection of a second submission. Check the English desktop and Dutch mobile labels. The replacement test covers both a prepared mailing and one with an existing result. The separate browser groups below open **Advanced checks** for the individual controls.

## Delivery to one subscriber

Run the [Alpha 105 checks](../../docs/M04-alpha.105-single-subscriber.md) in disposable WordPress with PHP mail, sockets and outbound network access disabled. These tests exercise the real confirmation path. Use only synthetic readers, the in-memory relay and local mail recorders. Do not enter credentials for an external service.

```sh
python3 tests/editor/newsletter-single.py "$ZIP"
python3 tests/editor/newsletter-single-faults.py "$ZIP"
python3 tests/editor/newsletter-single-routes.py "$ZIP" "$WPMS"
python3 tests/editor/newsletter-single-browser.py "$ZIP"
python3 tests/editor/newsletter-single-upgrade.py "$ZIP" "$PRIOR104"
python3 tests/editor/newsletter-optimization-upgrade.py "$ZIP" "$PRIOR104"
python3 tests/editor/newsletter-worker-capacity.py "$ZIP" --with-single
```

Check both parts of the captured email, its unsubscribe links and the absence of test headers. Competing submissions must consume one shared slot and only the first chosen address may reach the recorder. The route fixtures cover native WordPress, a compatible SMTP hook, WP Mail SMTP Lite 4.11.0 and a dedicated relay. One hook withdraws consent after WordPress starts preparing the actual message. The recorder must remain empty in that case.

The upgrade fixtures cover completed and interrupted simulations, the stored attempt and a protected backup with a missing delivery result. The browser checks cover English desktop and Dutch mobile, cancellation, the required checkbox and the outcome after refresh. The extended capacity run includes the automatic simulation checks below. Count that group once.

## Delivery readiness

Run the [Alpha 104 checks](../../docs/M04-alpha.104-delivery-readiness.md) with a fresh disposable database and local mail recorders. Leave the default limits in place. Use the actual prior installers for both upgrade scenarios.

```sh
python3 tests/editor/newsletter-readiness.py "$ZIP"
python3 tests/editor/newsletter-readiness-browser.py "$ZIP"
python3 tests/editor/newsletter-readiness-upgrade.py "$ZIP" "$PRIOR103" "$PRIOR99"
python3 tests/editor/newsletter-optimization-upgrade.py "$ZIP" "$PRIOR103"
```

The service test compares state before and after opening a report, including consent changes, invalid settings, conflicting attempts and exhausted limits. The browser test covers English desktop and Dutch touch layouts. The two upgrade checks cover an active 22-reader simulation, historical rows from before the attempt journal, and an interrupted attempt with an existing shared allowance.

Also run the route and capacity checks below. They inspect the report with WP Mail SMTP and dedicated SMTP, then check all 1,000 eligible readers with a full and an available hourly allowance. Count each group once.

## Automatic newsletter simulation

Run the [automatic simulation checks](../../docs/M04-alpha.103-automatic-simulation.md) on a disposable HTTPS installation. Keep the default site limits for the full run. Use synthetic subscribers only.

```sh
python3 tests/editor/newsletter-optimization-upgrade.py "$ZIP" "$PRIOR102"
python3 tests/editor/newsletter-worker.py "$ZIP"
python3 tests/editor/newsletter-worker-browser.py "$ZIP"
python3 tests/editor/newsletter-worker-entry.py "$ZIP"
python3 tests/editor/newsletter-worker-routes.py "$ZIP" "$WPMS"
python3 tests/editor/newsletter-worker-faults.py "$ZIP"
python3 tests/editor/newsletter-worker-capacity.py "$ZIP"
```

The upgrade preserves an interrupted queue and existing allowance usage. The Cron fixture stores a real recurring event in WordPress. It advances the local test clock, aligns the next recurrence with that clock, removes the clock filter and calls the hook anonymously. It checks the recorded attempts, the schedule and the local mail recorder. It never waits for real traffic. The full run advances 50 one-minute intervals for 1,000 unique readers on overlapping lists.

The entry point test uses the real clock. It clears unrelated events in the disposable copy, invokes the unmodified WordPress `wp-cron.php` script early, waits about a minute, then invokes it twice to check dispatch and cleanup. The route checks use WP Mail SMTP Lite 4.11.0 and an offline SMTP fixture.

Chromium exercises English desktop and Dutch mobile layouts with a separate site time zone. The failure drills deliberately stop a PHP process after a committed attempt, issue overlapping callbacks and exercise deactivation, restore and damaged state on a temporary installation. Keep them away from a shared site.

## Site-wide limits

Run the [Alpha 102 checks](../../docs/M04-alpha.102-sending-limits.md) on the disposable environment. Start with the default limits. The fixtures supply lower or invalid host limits only during the corresponding PHP requests.

```sh
python3 tests/editor/delivery-budget.py "$ZIP"
python3 tests/editor/newsletter-rate.py "$ZIP"
python3 tests/editor/delivery-rate.py "$ZIP"
python3 tests/editor/newsletter-optimization-upgrade.py "$ZIP" "$PRIOR101"
python3 tests/editor/newsletter-batch-browser.py "$ZIP"
```

The storage checks use two database sessions, rollbacks, a corrupted test row and a restore hold. The queue checks share a site between two mailings. They advance the isolated YT News clock to exactly 59, 60, 3,599 and 3,600 seconds. The direct test covers WordPress mail, dedicated SMTP and confirmations with local recorders. No provider credentials or external mailbox are needed. Chromium checks the pause and refresh actions in English and Dutch. Count the browser group only once if also running the batch checks below.

## Batch database work

Compare the current build with Alpha 100 using the [Alpha 101 measurement method](../../docs/M04-alpha.101-batch-queries.md) on the disposable WordPress environment above. Both archives should remain unchanged throughout the run.

```sh
python3 tests/editor/newsletter-optimization-cost.py "$ZIP" "$PRIOR100"
python3 tests/editor/newsletter-optimization-guards.py "$ZIP"
python3 tests/editor/newsletter-optimization-locks.py "$ZIP"
python3 tests/editor/newsletter-optimization-upgrade.py "$ZIP" "$PRIOR100"
python3 tests/editor/newsletter-batch.py "$PRIOR100" --full-overlap
python3 tests/editor/newsletter-batch.py "$ZIP" --full-overlap
```

The cost comparison uses a fresh database prefix for each version, identical synthetic permissions and the same 20-reader batch. It counts calls to WordPress's database layer only while the batch is running. The check requires a reduction of at least 70% in total queries and 90% in platform and schema queries on this fixture. It also checks the consent reads, commits and separate records for each reader. These are local regression thresholds. Actual hosting costs depend on the database and other plugins.

The guard test changes stored inputs between readers. The lock test drops the site lock or changes the restore marker during a write. The upgrade test interrupts Alpha 100 through 116 and continues the queue under Alpha 117. The capacity runs print query totals and per-batch counts. Count the candidate run only once in the release evidence.

## Interrupted simulation recovery

Run the [attempt and recovery checks](../../docs/M04-alpha.100-attempt-recovery.md) on a disposable site with the local recorder. The failure fixtures interrupt test transactions and alter synthetic consent evidence.

```sh
python3 tests/editor/newsletter-attempts.py "$ZIP"
python3 tests/editor/newsletter-attempts-exit.py "$ZIP"
python3 tests/editor/newsletter-attempts-upgrade.py "$ZIP" "$PRIOR99"
python3 tests/editor/newsletter-attempts-browser.py "$ZIP"
```

The first test distinguishes a failed intent commit, an unconfirmed outcome and a lost acknowledgement of a successful commit. It also removes permissions after the intent. The second test stops a PHP worker during its second reader and runs a competing operator. The upgrade keeps 20 existing results from an Alpha 99 queue. The browser test uses English keyboard input and Dutch touch input to close an uncertain attempt and process only the remaining reader.

## Newsletter batch simulation

Use the disposable environment above for the [batch tests](../../docs/M04-alpha.99-batch-simulation.md). The first command deliberately expires the worker budget at the end of a transaction. The second prepares a queue in Alpha 98 before swapping the plugin files. The capacity test takes 50 separate steps with 1,000 original readers and 10,000 original permissions.

```sh
python3 tests/editor/newsletter-batch.py "$ZIP"
python3 tests/editor/newsletter-batch.py "$ZIP" "$PRIOR98"
python3 tests/editor/newsletter-batch.py "$ZIP" --full-overlap
python3 tests/editor/newsletter-batch-guards.py "$ZIP"
python3 tests/editor/newsletter-batch-browser.py "$ZIP"
```

The guard tests cover an interrupted commit, competing processes on one site, access, tampering and stale forms. The browser test checks the English desktop and Dutch touch workflows. Run the approval tests below for WP Mail SMTP overrides and dedicated SMTP settings.

## Paused newsletter queue

Run the [queue checks](../../docs/M04-alpha.98-delivery-queue.md) in the disposable environment. Only these test sites should use synthetic proof records, pause a transaction or simulate a damaged table.

```sh
python3 tests/editor/newsletter-queue.py "$ZIP"
python3 tests/editor/newsletter-queue.py "$ZIP" "$PRIOR97"
python3 tests/editor/newsletter-queue.py "$ZIP" --full-overlap
python3 tests/editor/newsletter-queue-guards.py "$ZIP"
python3 tests/editor/newsletter-queue-browser.py "$ZIP"
```

These cover competing WordPress requests, in-place upgrade, one-time setup, stale consent, archived lists, address changes, erasure, lost permissions, atomic publication at capacity and damaged records. The browser test covers the English desktop and Dutch touch workflows. Run the approval tests below to check forced sender and dedicated SMTP changes. No queue action can dispatch email.

## Individual newsletter emails

Run the [individual email checks](../../docs/M04-alpha.97-individual-emails.md) using the isolated setup above. Every address and newsletter is fictional. Only the test fixture inspects a private copy. Do not retain or print its message body or unsubscribe tokens.

```sh
php tests/editor/newsletter-token.php
python3 tests/editor/newsletter-messages.py "$ZIP"
python3 tests/editor/newsletter-messages.py "$ZIP" "$PRIOR96"
python3 tests/editor/newsletter-messages.py "$ZIP" --full-overlap
python3 tests/editor/newsletter-messages-browser.py "$ZIP"
python3 tests/editor/newsletter-links-browser.py "$ZIP"
```

The PHP test checks the form length, list limits and compatibility with earlier confirmation codes. The first Python command follows links through the existing withdrawal flow, checks membership changes and interrupts the second write to verify rollback. The upgrade command approves on Alpha 96 and uses a previously issued unsubscribe link during preparation. The capacity case compares unique links across HTML and plain text for all 1,000 readers. The browser checks use English keyboard navigation and Dutch mobile touch controls. They follow both links directly from the generated HTML, confirm the indicated choice and recheck the original approval. The WP Mail SMTP and dedicated SMTP runs below also check individual messages with changed mail settings.

## Newsletter approval

Run the [final review checks](../../docs/M04-alpha.96-newsletter-approval.md) with the same disposable database and network restrictions. Use the unmodified WP Mail SMTP Lite 4.11.0 archive for the forced sender checks. The dedicated SMTP test uses a fictional relay and credentials.

```sh
python3 tests/editor/newsletter-approval.py "$ZIP" "$WPMS"
python3 tests/editor/newsletter-approval.py "$ZIP" --full-overlap
python3 tests/editor/newsletter-approval-browser.py "$ZIP"
python3 tests/editor/newsletter-approval-smtp.py "$ZIP"
python3 tests/editor/newsletter-approval-upgrade.py "$ZIP" "$PRIOR95"
```

The upgrade check creates a real selection on the previous build with reserved addresses. It replaces the plugin in place, checks the approval, uses the original unsubscribe link and verifies erasure. The capacity case covers 50,000 memberships and 1,000 readers with overlapping permissions. The browser check exercises English keyboard and Dutch mobile touch controls. The rehearsal approval tests also check that a pending newsletter setup leaves existing rehearsal controls available.

## Saved subscriber selections

Run the [selection and consent checks](../../docs/M04-alpha.95-subscriber-selection.md) in the disposable environment. These tests use reserved addresses and local mail recorders. No mail credentials or external network access are needed.

```sh
python3 tests/editor/subscriber-selection.py "$ZIP"
python3 tests/editor/subscriber-selection.py "$ZIP" "$PRIOR94"
python3 tests/editor/subscriber-selection.py "$ZIP" --full-overlap
python3 tests/editor/subscriber-selection-browser.py "$ZIP"
```

The service checks exercise scoped saves, retry handling, stale submissions, role changes, restore holds, changed grants, withdrawals, new confirmations, private export, verified erasure and rejection by the rehearsal workflow. An Alpha 94 upgrade preserves both real and rehearsal records and honors a previously issued unsubscribe link. The optional full overlap case checks all ten lists for 1,000 recipients, then introduces a new eligible address and a suppression. The browser check uses an English keyboard session and a Dutch touch viewport to reopen saved groups and detect a replacement that leaves the total unchanged.

## Subscriber review

Run the [private review checks](../../docs/M04-alpha.94-subscriber-review.md) with the current installer and the Alpha 93 upgrade baseline. Use the same offline WordPress environment, local mail recorder and Chromium settings as the double opt-in checks. Leave network and native mail disabled.

```sh
python3 tests/editor/recipient-review.py "$ZIP" "$PRIOR93"
python3 tests/editor/recipient-review-browser.py "$ZIP"
```

The first script verifies existing and new subscriptions, overlapping lists, withdrawal, changing notices, denied access, invalid evidence and separate rehearsal saves. Its capacity fixture generates 50,000 memberships locally and checks pagination at the site limits. The browser test uses English keyboard navigation and Dutch touch input. It filters the same lists, checks a long address, restores the chosen checkboxes and returns to an aggregate test review without saving anything.

## Unsubscribe

Run the [Alpha 93 checks](../../docs/M04-alpha.93-unsubscribe.md) with the current ZIP, the Alpha 92 installer and WP Mail SMTP Lite 4.11.0. Keep native mail and external connections disabled. Use only a disposable database. See the Chromium setup below.

```sh
python3 tests/editor/withdrawal.py "$ZIP" "$WPMS" "$PRIOR92"
python3 tests/editor/withdrawal-browser.py "$ZIP"
python3 tests/editor/withdrawal-recovery.py "$ZIP"
```

The upgrade check covers a pending request and an existing confirmation. The visitor checks cover both scopes, repeat submissions, private links, renamed and missing lists, older proofs, restore holds and erasure. The recovery test exercises operator permissions, interrupted writes, overlapping submissions and verified exports. Run the double opt-in browser checks below for assisted withdrawal and the confirmation success page. Use the Help and subscriber checks for navigation and translated instructions.

## Double opt-in

Check [double opt-in](../../docs/M04-alpha.92-double-opt-in.md) with the current ZIP and the Alpha 91 installer for the in-place upgrade. Use the same offline WordPress, Chromium and WP Mail SMTP Lite 4.11.0 fixture as below. Keep PHP mail, external connections and automatic deliveries disabled. The fixture supplies reserved domains and a local recorder. Only use a disposable database.

```sh
python3 tests/editor/opt-in.py "$ZIP" "$WPMS" "$PRIOR91"
python3 tests/editor/opt-in-admin-browser.py "$ZIP"
python3 tests/editor/opt-in-browser.py "$ZIP"
python3 tests/editor/opt-in-recovery.py "$ZIP"
```

The [shared fixture](opt_in_site.py) loads a real-format subscriber and a pending association. The administrator test checks the approval process including cancellation. The visitor test exercises a copied code, the private link, a separate confirmation and reopening a used link on English desktop and Dutch touch layouts. The recovery test interrupts writes before submission, after handoff and during confirmation. It checks private export, verified erasure and clearing expired proofs.

## Stored addresses and privacy

Check [stored addresses](../../docs/M04-alpha.91-sender-subscribers.md) with the current installer and the Alpha 90 baseline with the disposable WordPress environment above. The sender test needs the WP Mail SMTP Lite 4.11.0 archive. The browser test needs the Chromium setup below. Keep network and external mail disabled.

```sh
python3 tests/editor/sender-profile.py "$ZIP" "$WPMS"
python3 tests/editor/subscriber-records.py "$ZIP" "$PRIOR90"
python3 tests/editor/subscriber-browser.py "$ZIP"
python3 tests/editor/subscriber-privacy.py "$ZIP"
```

The tests use reserved example domains, temporary files and local recorders. The upgrade test compares a rehearsal before and after adding a real-format address. It also checks a mixed CSV, repeat imports, evidence separation and reset protection. The privacy checks exercise the administrator’s recorded verification, one-time download, correction, suppression, hold and erasure. Run the [audience checks](../M01-verification.md) on the same source in an isolated environment for the underlying services.

## Administration tabs

Use the same isolated database and WordPress files. The browser test requires Playwright and a headless Chromium executable. Set `YT_NEWS_CHROMIUM` to its path. Every browser request stays inside the fixture. The CLI starts after authentication with a disposable user and loads the WordPress menu, permission checks, page hooks, header and footer.

```sh
python3 tests/editor/admin-tabs.py "$ZIP"
python3 tests/editor/help-browser.py "$ZIP"
python3 tests/editor/tab-access.py "$ZIP"
python3 tests/editor/tab-forms.py "$ZIP"
python3 tests/editor/roundtrip.py "$ZIP" 59
```

Check the sidebar, main and secondary tabs, translated controls, deep links, dashboard totals and draft creation separately from the YOOtheme round trip. Check Help in English and Dutch, including its index, question links, local search and the fallback with JavaScript disabled. The role tests request restricted URLs directly. The form tests check installation and settings redirects. Browser screenshots are optional and only use generated fixture data. Set `YTN_SHOTS` to a private scratch directory if needed.

## Interpretation

Each request starts a fresh PHP CLI process. The harness injects the user, HTTPS server variables and request body, and captures HTTP headers locally. WordPress runs its admin-post and admin-ajax entry points. The active theme generates its own customizer data, page bindings and visual preview. The runner submits edits directly using these responses. It checks revision changes, stale saves, preview isolation, denial of unauthorized access, and an ordinary page before and after the edit.

Browser JavaScript, the login and upload screens, web server configuration and actual editor controls require separate observation on the owner's installation. See the [original editor check](../../docs/M02-alpha.43-private-editor.md) and [expanded layout check](../../docs/M02-alpha.44-newsletter-layouts.md).

The browser viewport and email-client matrix remains unqualified. The generated markup has responsive and hybrid fallback structure; actual layout and client-specific support must be observed separately. No actual test mail is permitted in M02.

The M03a campaign test upgrades an alpha.46 newsletter, explicitly initializes new storage, exercises private review and capture, separate preparation permission, exact stored artifact bytes, duplicate/stale/competing edits, changed/missing media, source deletion, corrupt payload refusal and continued dispatch inhibition. This is a staged private preparation test, not a transport or actual email-client test.

The M03b checks cover audience selection, current local and legacy consent, identity, campaign-specific fingerprints, privacy erasure, concurrency and corrupted storage. The isolated server must permit a second fixture connection to terminate the first connection in the same test. Four disconnects must leave no partial data. The large history test uses 1,001 snapshots inside a rolled-back transaction. See [alpha.48 verification](../../docs/M03-alpha.48-audience-verification.md).

M03c uses the verified alpha.48 build as its starting point. The PHP clock tests cover gap, overlap, numeric offset and archived time cases. Python needs the standard zoneinfo data for Europe/Amsterdam. The WordPress test uses a local PNG and six existing audience candidates, including two for a single campaign. A peer connection holds or interrupts individual operations. The test confirms that the fixture cannot create two decisions for one campaign, reinterpret the UTC time, accept changed content or launch a worker. See [alpha.49 evidence](../../docs/M03-alpha.49-rehearsal-approval.md).

M03d uses alpha.50 to approve eight synthetic campaigns before upgrading. The WordPress suite tests the signed POST controls, role changes, evidence changes, site budget, partial batches, replay, competing writes, connection loss, erasure and independent event verification. As with M03b it requires a second local database connection with permission to disconnect the fixture session. The rate check exercises repeated requests within a rolling minute. Use a local test host that can execute consecutive batch requests within this window. The separate ledger suite uses explicit UTC times to test the full minute, hour and stale boundaries. See the [manual rehearsal verification](../../docs/M03-alpha.51-rehearsal-queue.md).

M03e first stages queues under alpha.51, then exercises automatic rehearsals on the candidate. The worker test uses a fixture clock defined in isolated PHP requests and invokes the real WordPress hooks with no logged-in account. It leaves WordPress core and the host clock unchanged. The harness disables outbound mail and external HTTP. The test does not depend on real visitor traffic or start a system scheduler. See [automatic rehearsals](../../docs/M03-alpha.52-automatic-rehearsals.md).

The [rename test](../../docs/M03-alpha.53-private-names.md) starts on alpha.52 with identical draft titles, campaign subjects and an approved rehearsal queue. It verifies that renaming only changes the chosen internal name. It covers separate grants, stale submissions, malformed input and a deliberately damaged name in the disposable database.

The [shared rehearsal tests](../../docs/M03-alpha.54-shared-rehearsals.md) check allocation with a fixed UTC clock. The fairness run upgrades an enabled alpha.53 site with an existing schedule. It exercises manual and automatic competition, suppression, stale totals, an interrupted second write and recovery. The window run prepares 21 one-recipient queues with identical creation times and checks both directions of pagination. Run it on its own so competing fixtures do not consume its 20-second worker budget. It prints local elapsed milliseconds, database query counts and peak PHP request memory.

The [rehearsal control checks](../../docs/M03-alpha.55-rehearsal-controls.md) upgrade an active queue from alpha.54. The manual limit test opens a run form before a minute expires and submits it afterwards. It also checks the case where a competing campaign uses part of the available budget. The slow worker fixture injects time only inside its temporary cron process. It simulates a failed schedule replacement and verifies that a repair leaves pending jobs alone.

## Browser navigation regression

Run `python3 tests/editor/navigation.py "$ZIP"` in the same disposable test environment with Python Playwright, Chromium and WebKit installed. Set YT_NEWS_CHROMIUM for a locally supplied Chromium executable. Playwright intercepts the fixture origin, serves local scripts and styles, forwards admin AJAX requests to the isolated PHP harness, and rejects external requests. The newsletter list return URL has a stand-in response. Browser login and upload of new files are outside this test.

The desktop run adds a new Image element, picks an existing local image via the real media dialog, enters alternative text, returns to the newsletter, saves, closes and reopens it. The WebKit run reopens the same record at 390 × 844 and taps the element's Back link. The regular website editor isolation check remains in roundtrip.py.

Run `python3 tests/editor/rename-browser.py "$ZIP"` with the same environment. The rename check uses the plugin screens in a minimal shell with WordPress admin styles, desktop Chromium and touch WebKit at 390 × 844. The handler must return a local 303 after a save. The harness follows the verified location through an intercepted page refresh to keep the browser offline. The test reloads each screen to verify the saved name.

Run `python3 tests/editor/queue-browser.py "$ZIP"` to follow a second-page queue shortcut, refresh status, rename the campaign from its review screen and return to the same list row on each browser. This reuses the isolated admin shell and request interception from the rename test.

## Delivery settings

Use a fresh disposable site for the [delivery settings](../../docs/M04-alpha.68-delivery-settings.md) checks. The scripts generate temporary keys and fictional credentials in the fixture. They need no operator secrets or external SMTP connection.

```sh
python3 tests/editor/delivery-settings.py "$ZIP"
python3 tests/editor/delivery-settings-browser.py "$ZIP"
```

The first script checks administrator access, switching the default for new campaigns, encrypted storage, key rotation, redaction, restore holds and removal. The second needs Python Playwright and local Chromium. Set `YT_NEWS_CHROMIUM` to its executable if it is outside `/usr/bin/chromium`. It submits the WordPress forms in English and Dutch at desktop and mobile widths and checks that login fields stay blank after reload.

## Local delivery test

Run these checks in the same disposable environment. The second uses the Chromium setup above.

```sh
python3 tests/editor/delivery-test.py "$ZIP"
python3 tests/editor/delivery-test-browser.py "$ZIP"
```

The [local delivery test](../../docs/M04-alpha.69-local-test.md) checks both saved methods. The first script covers access, fictional recipients, stale forms, duplicate requests and shared limits. The browser script runs the English desktop and Dutch phone layouts, then reloads each result to check that it appears only once. No external mail service is involved.

## WordPress mail plugins

Run these checks with the disposable site described above. Put the five official WordPress.org archives listed in the [compatibility report](../../docs/M04-alpha.79-mail-plugins.md) in one directory. The test verifies their SHA-256 values before installing anything and exercises one SMTP plugin at a time. Native mail and outbound sockets remain unavailable.

```sh
python3 tests/editor/other-mail-trial.py "$ZIP" /absolute/path/to/plugin-archives
python3 tests/editor/mail-hooks-trial.py "$ZIP"
```

The first runner checks actual plugin integration and logging. The second injects changes during preparation and after review, including a recipient redirect, extra recipients, a changed SMTP host and an attempted switch to PHP mail.

## Reviewed test download

Use the disposable site and mail recorder described under [One-time WordPress test](#one-time-wordpress-test). Run the [Alpha 90 attachment checks](../../docs/M04-alpha.90-reviewed-download.md) with the candidate alone.

```sh
python3 tests/editor/review-download.py "$ZIP"
```

This checks independent authorization, MIME parsing, exact body bytes against the recorder, replay on either side of an approved handoff, revoked access, expiry, failed storage, minute and hour limits. The draft and saved mailing browser scripts use [the download helper](review_download.py) to retrieve the file twice, inspect its contents and return without approving. Both mail plugin and dedicated SMTP tests below check downloads before approval. The draft and saved mailing tests also cover stale files and queue isolation.

## Test email review

Use the same isolated setup as the [WordPress trial](#one-time-wordpress-test). The [Alpha 89 review](../../docs/M04-alpha.89-test-review.md) is covered by the sample, draft, saved mailing, WordPress hook, WP Mail SMTP and dedicated SMTP tests below. The sample runner accepts a single candidate archive to omit the optional Alpha 76 upgrade.

The [shared browser checks](review_preview.py) run in the four browser scripts for the sample, draft, saved mailing and WP Mail SMTP. They verify native keyboard and touch switching, the separate preview document, disabled links, no image loads, both sender footers and an unchecked approval after switching back. The draft and saved mailing scripts cancel before confirmation. The WordPress sample script confirms only with a local recorder. To save screenshots of each view, point `YTN_SHOTS` at an existing private directory.

## Recent email tests

Use a disposable site with the candidate ZIP, the Alpha 90 installer and the existing Chromium setup. The [report checks](../../docs/M04-alpha.88-email-results.md) use local mail recorders and a controlled clock.

```sh
python3 tests/editor/email-results.py "$ZIP" "$PRIOR90"
python3 tests/editor/email-results-browser.py "$ZIP"
```

The upgrade test creates sample results under Alpha 90, replaces the plugin, checks equal timestamps and verifies the one-minute and one-hour limits. It covers duplicate requests, both local methods, hidden or damaged history and read-only access. The browser test uses the WordPress site time zone for Kathmandu and verifies the underlying UTC times, the links in both directions and the mobile layout. Set `YTN_SHOTS` to a private directory for optional screenshots. The WP Mail SMTP, draft and saved mailing tests below also check the new report or its links.

## Email test status

Run the [Alpha 87 checks](../../docs/M04-alpha.87-mail-status.md) with the same disposable site and Chromium setup. The first check takes the official WP Mail SMTP Lite 4.11.0 installer described below.

```sh
python3 tests/editor/mail-status.py "$ZIP" "$WPMS"
python3 tests/editor/mail-status-browser.py "$ZIP"
```

The first runner compares the status with all four combinations of read-only sender fields. It blocks DNS and socket calls, checks both defaults, and tests missing keys, missing PHP functions, paused mail, access restrictions and a restore hold. The browser runner checks both the saved default and the alternative in English and Dutch. It rejects any form submission and opens the page again with a mail hold. Set `YTN_SHOTS` to a private output directory for optional screenshots.

## SMTP delivery methods

Use a disposable local site with native mail and external connections disabled. The WP Mail SMTP tests take the [official Lite 4.11.0 installer](https://downloads.wordpress.org/plugin/wp-mail-smtp.4.11.0.zip) separately. They check its SHA-256, activate the plugin and replace only the external SMTP connection with a recorder. The browser check needs local Chromium.

```sh
python3 tests/editor/wp-mail-smtp-trial.py "$ZIP" "$WPMS"
python3 tests/editor/wp-mail-smtp-browser.py "$ZIP" "$WPMS"
python3 tests/editor/smtp-trial-settings.py "$ZIP" "$PRIOR90"
python3 tests/editor/smtp-trial.py "$ZIP"
```

The dedicated SMTP Settings test upgrades the Alpha 90 fixture and also accepts Alpha 77, 86, 87, 88 or 89. It replaces DNS and the socket opener with local functions and simulates a refusal. The protocol test uses a loopback TLS receiver with temporary keys and synthetic DNS. Neither requires live credentials. See [alpha.78 verification](../../docs/M04-alpha.78-mail-routes.md).

## Saved newsletter test

Use the disposable site, the local mail recorder and the same browser settings as the administration tabs.

```sh
python3 tests/editor/draft-trial.py "$ZIP"
python3 tests/editor/draft-browser.py "$ZIP"
```

The [draft checks](../../docs/M04-alpha.82-draft-test.md) compare the saved subject, image and both bodies to the captured copy. They also cover missing permissions, changed or deleted drafts, altered images, replay and the result shown after returning to the preview. The browser check downloads the reviewed message twice and cancels. It rejects any confirmation POST. The WP Mail SMTP and dedicated SMTP checks above also exercise the draft path.

## One-time WordPress test

Use the disposable site only. For the upgrade case supply the alpha.76 archive. The browser check needs local Chromium.

```sh
python3 tests/editor/wordpress-trial.py "$ZIP" "$TRIAL_PRIOR"
python3 tests/editor/wordpress-trial-browser.py "$ZIP"
```

The [test fixture](wordpress-trial-fixture.php) refuses to run unless native PHP mail and socket functions are disabled, the CLI harness is active and the sendmail path is inert. It replaces only the harness’s own mail guard with a local recorder so WordPress and PHPMailer prepare the complete message. The recorder writes synthetic messages to a private file inside the disposable installation. The installed plugin has no recorder switch.

The [manual test checks](../../docs/M04-alpha.77-wordpress-test.md) cover the review and confirmation forms, changes between them, two concurrent submits, failures before and after the handoff, the shared test allowance, and the previous preview-only build. The browser run covers English desktop and Dutch touch layouts, required approval, one acceptance notice and reload behavior. The two test files never use real addresses.

## Private WordPress email preview

Use the disposable site and the Chromium setup above. The first runner takes the alpha.75 installer as its optional second argument to verify that an existing Settings result survives the upgrade.

```sh
python3 tests/editor/wordpress-preview.py "$ZIP" "$PREVIEW_PRIOR"
python3 tests/editor/wordpress-preview-browser.py "$ZIP"
```

The [preview checks](../../docs/M04-alpha.76-wordpress-preview.md) use reserved example addresses. The WordPress runner verifies the downloaded headers and both footers, rejects altered and expired requests, and checks the shared limits. The browser runner inspects downloads in English on desktop and Dutch at phone width. Neither opens a mail app or contacts a mail service.

## Repeat submissions from Settings

Use the disposable WordPress site and the [local SMTP setup](#dedicated-smtp-capture). Supply the [alpha.74 installer](../../docs/M04-alpha.74-confirmation.md) to check compatibility with earlier three-field receipts.

```sh
python3 tests/editor/delivery-wordpress.py "$ZIP" "$SETTINGS_PRIOR"
python3 tests/editor/delivery-smtp.py "$ZIP"
```

Both runners submit the signed Settings form. Only the disposable CLI process can supply a capture callback. The [WordPress fixture](delivery-wordpress-fixture.php) holds the message in memory. The [SMTP runner](delivery-smtp.py) passes the sample and encrypted login through a private temporary directory to the loopback fixture. The key stays outside the directory. A second WordPress process submits the same form before the first saves the result. See the [outcomes](../../docs/M04-alpha.75-settings-test.md).

## Newsletter workflow

Use the same isolated site and Chromium as the administration tab checks.

```sh
python3 tests/editor/newsletter-flow.py "$ZIP"
python3 tests/editor/newsletter-flow-browser.py "$ZIP"
```

The [newsletter workflow](../../docs/M04-alpha.84-newsletter-workflow.md) checks signed setup and preparation, an unchanged draft and queue, duplicate submission, stale images and content, changed mail methods, permissions, recipient eligibility and saving. The browser test follows a saved draft through selecting a list, reviewing and saving recipients, then reopening the mailing on English desktop and Dutch touch layouts. It rejects mail and approval submissions.

## Guided rehearsal

Use the [Alpha 85 rehearsal](../../docs/M04-alpha.85-rehearse.md) controls with the same disposable database, theme and Chromium fixture.

```sh
python3 tests/editor/approval.py "$ZIP" /absolute/path/to/YT_News_0.1.0-alpha.90.zip
python3 tests/editor/queue-setup.py "$ZIP"
python3 tests/editor/rehearsal-flow-browser.py "$ZIP"
```

The checks exercise first-use setup, local times and daylight saving transitions, changed selections, restore holds, repeated clicks, approval rights, and manual simulation. English desktop and Dutch touch sessions each approve and simulate one eligible fictional recipient with a pending second member excluded. A recorder rejects email handoffs and the test checks that the site schedule stays unchanged.

## Rehearsal results

Use the same disposable site and Chromium setup as the rehearsal checks. The upgrade test takes Alpha 89 as its second archive.

```sh
python3 tests/editor/rehearsal-reports.py "$ZIP"
python3 tests/editor/rehearsal-reports-browser.py "$ZIP"
python3 tests/editor/report-outcomes.py "$ZIP" /absolute/path/to/YT_News_0.1.0-alpha.90.zip
php tests/editor/rehearsal-ledger.php
php tests/editor/rehearsal-plan.php
php tests/editor/rehearsal-outcomes.php
php tests/editor/rehearsal-recovery.php
```

The [reports checks](../../docs/M04-alpha.86-rehearsal-reports.md) page through 21 equal timestamps, restrict access, isolate one invalid event and compare the saved records before and after reading. Chromium opens the matching queue in English and Dutch. The upgrade fixture stages four rehearsals in Alpha 89 and finishes a 22-recipient failure drill in the new release. It expects 35 attempts, including retries, and no attempt for a separate recipient who withdrew consent.

## Campaign test email

Use the same isolated environment and browser as the Settings checks.

```sh
python3 tests/editor/campaign-test.py "$ZIP"
python3 tests/editor/campaign-test-browser.py "$ZIP"
python3 tests/editor/campaign-trial.py "$ZIP" /absolute/path/to/YT_News_0.1.0-alpha.90.zip
python3 tests/editor/campaign-trial-browser.py "$ZIP"
```

The [campaign download](../../docs/M04-alpha.70-campaign-test.md) checks create campaigns for both methods, edit the original newsletter, change the default and compare the decoded messages with the saved campaigns. They also cover missing permissions, changed credentials, test limits and restore holds. The browser test opens the form and downloads one file per layout in English and Dutch.

The [one-recipient campaign checks](../../docs/M04-alpha.83-campaign-test.md) open campaigns prepared in Alpha 82 through 89 and compare both recorded articles with the saved campaign after editing and deleting its source. They check approval, media, access, result notices, list position, replay and the state of a queued rehearsal. Browser checks use keyboard and touch, cancel at review and reject any submission that would send mail. The WP Mail SMTP and dedicated SMTP tests above also cover campaign approvals after a change to the default method.

## Dedicated SMTP capture

With the PHP and WordPress paths set as above, run `python3 tests/editor/smtp-mail.py "$ZIP"` in the disposable environment. Use the Python test dependencies `aiosmtpd==1.4.6` and `cryptography==50.0.0`. These stay outside the plugin. PHP needs OpenSSL. This check uses the packaged adapter and the WordPress copy of PHPMailer. It needs no database, WordPress account, external network or real credentials.

The [fixture](smtp-fixture.php) connects only to a server on 127.0.0.1 on an ephemeral port. The [server](smtp_capture.py) creates a temporary certificate authority and short-lived credentials for each case. Its messages stay in memory. The 200 checks cover destination selection, both TLS modes, exact message content, certificate and login errors, explicit rejection, stalled handshakes, partial replies and slow disconnects. The [timing tests](../../docs/M04-alpha.71-smtp-timeout.md) include a full 10-second attempt and shorter 1.2-second attempts. Allow about half a minute for this suite.

Run `python3 tests/editor/smtp-profile.py "$ZIP"` with the disposable WordPress site and MySQL database for the [saved SMTP login checks](../../docs/M04-alpha.72-smtp-server.md). This saves a temporary login through the Settings form for each port. A separate PHP process uses the encrypted record, its site context and the temporary test key. The WordPress process keeps its network restrictions throughout. The fixture checks the numeric destination and redirects only the simulated connection to the local capture. Neither test performs public DNS queries or contacts a provider.

## WordPress mail capture

Run `python3 tests/editor/wordpress-mail.py "$ZIP"` on the isolated installation described above. Its PHP fixture calls WordPress `wp_mail()` with a test mailer that captures the MIME bytes in memory. The test guard rejects all other mailers. Native mail and network functions stay disabled. The 56 [WordPress checks](../../docs/M04-alpha.73-wordpress-mail.md) include ordinary and nested messages, changed settings and callbacks, hook cleanup, uncertain outcomes and a byte comparison with the saved preview. One successful capture deliberately delays the return from a WordPress hook by 10.1 seconds.

## Subscription confirmation captures

Run `python3 tests/editor/confirmation-mail.py "$ZIP"` with the disposable site and local SMTP setup above. The [22 checks](../../docs/M04-alpha.74-confirmation.md) compare each message with the same pending request’s private download. They cover English and Dutch, a changed request binding, a different recipient, SMTP rejection and the separate visitor decision. The WordPress process cannot open a socket. Only the SMTP fixture can connect to the loopback server. Keep the private link and message out of logs.

## Offline test email

The [alpha.56 checks](../../docs/M03-alpha.56-offline-test-email.md) use 34 PHP message assertions, 72 WordPress checks and 6 additional shared budget assertions. Start the capture upgrade on alpha.55, which creates an illustrated newsletter and approved synthetic campaign before the first queue is initialized. The runner advances a private UTC clock through a full window of 50 saved requests. Expect a few minutes for the isolated PHP processes. Keep assertions enabled and leave the test site disposable. The final case damages its own receipt value to check that both a new download and a new batch are blocked.

The 11 scheduled competition checks use a separate 22-recipient campaign. The first receipt write fails deliberately in the test harness. Its retry and two more successful tests leave 17 slots for the scheduled callback. A subsequent callback with unreadable receipts must leave the journal untouched. The next healthy callback should finish the remaining five positions.

Run `python3 tests/editor/capture-browser.py "$ZIP"` with the same browser environment as the navigation test. Expect six checks. English Chromium verifies downloaded bytes. Dutch WebKit uses touch input and verifies the attachment response and message through the intercepted POST. A physical phone and mail client are outside this fixture.

## Offline confirmation email

The [alpha.57 checks](../../docs/M03-alpha.57-confirmation-email.md) exercise the saved notice language, the exact visitor link, a single pending intent and the shared test allowance. The PHP suite now makes 84 message checks, including the recipient and time limits for the mail tests. The lifecycle runner starts with a pending link on alpha.56 and verifies that upgrading leaves the link usable. It advances a private clock to both the 15-minute download deadline and the 48-hour visitor deadline. Use only the disposable site. Never print the generated link or attachment.

The 23 guard checks exercise the original signed POST, permission loss, lock contention, a failed receipt write, retry and competition with four newsletter downloads. The next scheduled callback has 15 places left for the 22-recipient campaign. Run `python3 tests/editor/confirmation-browser.py "$ZIP"` in the browser environment above for eight more checks, including a fresh GET after submitting the form. These checks never open a mail app or contact a mail service.

The default confirmation browser run uses desktop Chromium and touch WebKit. For a Chromium-only installation, append `--touch-chromium` to exercise a 390-pixel touch viewport and verify the downloaded bytes. Record the engine used.

## Shared hosting

Run `python3 tests/editor/shared-hosting.py "$ZIP"` as an unprivileged user on a disposable site. The 18 checks cover fresh installations with traverse-only (0100) and read-only with traverse (0500) access to the folder above the web root. They exercise manual and scheduled batches, confirmations, test downloads and explicit restore holds. No private files should appear above the web root.

## Backup and restore

Run the [restore tests](../../docs/M03-alpha.64-restore.md) on a disposable installation. The parent of the test web root must be private and writable. The browser test uses the same offline Chromium and WebKit setup as the navigation checks. Each script starts its own site. Discard its database and private marker files at the end.

```sh
python3 tests/editor/restore.py "$ZIP"
python3 tests/editor/restore-captures.py "$ZIP"
python3 tests/editor/restore-faults.py "$ZIP"
python3 tests/editor/restore-snapshot.py "$ZIP"
python3 tests/editor/restore-browser.py "$ZIP"
```

Expect 22 access and queue checks, 16 attachment and confirmation checks, 25 fault checks, 8 database restore checks and 10 browser checks. The snapshot test copies and replaces rows in the disposable plugin tables, plugin options and cron only. It also reapplies a withdrawal recorded after backup. Never run these scripts against an existing installation.

The fairness, recovery and worker upgrade suites also check that the old scheduled callback cannot advance work and that explicit authorization replaces only the rehearsal event.

## Queued confirmation rehearsals

The [alpha.63 checks](../../docs/M03-alpha.63-confirmation-queue.md) cover the separate opt-in queue on a fresh site. Keep outbound requests and mail blocked and use the 5.0.59 theme. Each script installs the candidate on a disposable site.

- `confirmation-notice.py` exercises signed Local Consent controls, withdrawal, stale proof, duplicate submissions, expiry, private export, erasure and grant isolation. The test deliberately rejects writes to check rollback. It needs no campaign.
- `confirmation-queue.py` uses the controlled WordPress worker clock. It exercises an interruption hold, failed reservation, confirmation priority, a manual competitor and callbacks with and without campaign work.
- Run `python3 tests/editor/notice-browser.py "$ZIP"` with the browser environment used by the navigation checks. English Chromium and Dutch touch WebKit verify the actual form controls and check that reloading keeps the outcome private without replaying it.

## Interruption and recovery

The [alpha.58 checks](../../docs/M03-alpha.58-interruption-recovery.md) use the same isolated environment. The PHP ledger suite covers deterministic replay, charge accounting, the 120-second boundary and terminal dispositions. The upgrade test stages a 22-recipient campaign on alpha.57, installs the candidate, interrupts it before and after a simulated start and advances the private clock. The final counts must show 21 simulated recipients, one uncertain result and exactly 22 attempts.

Run the fault suite only on its disposable installation. It deliberately rejects inserts and deletions, changes operator permissions in a single request and damages or removes a temporary hold before restoring it. Run `python3 tests/editor/recovery-browser.py "$ZIP"` with the browser environment above to check the confirmation boxes, the delayed release control and the separate resume step in English and Dutch.

## Consent timing and automatic batches

Use the same disposable WordPress and MySQL setup for the [alpha.59 comparison](../../docs/M03-alpha.59-worker-and-consent.md). Keep both archives unchanged. The exercises use synthetic subscribers and the WordPress test harness.

- `rehearsal-freshness.py` commits a withdrawal on a second MySQL connection immediately before the queue locks the first membership. Four checks reproduce the older behavior with the optional alpha.58 argument. Twelve checks on the candidate cover a manual run and both interruption controls. An excluded position must have zero attempts and no recovery hold.
- `worker-recheck.py` runs 15 checks. A fixture returns an invalid audience column description after the first campaign commits, then a separate run removes the operating permission after the second insert. Only the first campaign may consume a slot in either run. A later callback must process just the outstanding campaign.
- `worker-comparison.py` stages 21 campaigns in each of two fresh installations. Its 14 checks compare the selected campaigns, generations, eligibility decisions, attempt charges and query counts. It prints elapsed milliseconds and peak PHP allocation for context. The test requires fewer queries for the full window and no increase on the last campaign. The existing worker deadlines still apply.
- `worker-upgrade.py` runs 16 checks while replacing alpha.58 with an unresolved interruption. The original deadline and explicit recovery must still apply. The test confirms that the worker skips the uncertain position even an hour later.

## Audience workload

The [alpha.60 workload record](../../docs/M03-alpha.60-audience-workload.md) describes the measured run and its scope. The PHP worker uses the existing private test clock. The tests keep the normal 20-second worker deadline and do not change the host clock.

- `queue-history.py` uses the real ledger to generate a long sequence of pause and resume events. It checks the list, details, scheduled runs and charges across the 128-event page boundary.
- `workload.py` installs alpha.59 and the candidate separately. The count comparison covers review plus capture, staging and the first worker batch. It verifies that the candidate accepts a 101st membership in a new review while the older build refuses that selection.
- `audience-sweep.py` checks the table once per review and every imported record individually. It simulates an unavailable schema and a missing final proof. It then exercises ordinary list growth and withdrawal after the audience was frozen.
- `queue-scale.py` uses bulk synthetic input fixtures only in the disposable schema. Campaign preparation, selection, capture, approval, staging, execution and recovery use the installed plugin services. Two independent CLI processes share the same site database during the first callback. The first one deliberately waits for the second to arrive.

Use `--small` for the 200-recipient scheduler check. The historical `--full` fixture in [alpha.60](../../docs/M03-alpha.60-audience-workload.md) seeded 10,000 distinct people directly in SQL, beyond the current site limit. The current capacity tests below exercise a single site within the supported bounds.

## Subscriber and campaign capacity

The [alpha.62 checks](../../docs/M03-alpha.62-limits.md) use the local-only setup and the 5.0.59 theme. Use a fresh disposable installation for each test.

- `subscriber-capacity.py` starts with 4,998 people. It exercises manual entry, the directory, signed CSV imports and two processes competing for the last place. It checks correction, suppression, export, erasure and import replay at capacity.
- `full-overlap.py` assigns all 5,000 subscribers to all ten lists. Review and capture must retain all ten permissions for each qualifying person and exclude the other 40,000 memberships. Approval must recheck the full selection and queue exactly 1,000 people.
- `large-scope.py` checks deduplication, invalid and suppressed identities, changed consent evidence with the same unique count, and membership changes after approval. The first 20 positions must consume exactly 18 attempts.
- `single-campaign.py` keeps a paused campaign from alpha.60, installs the candidate, then reviews, approves, queues and resumes a different campaign with 1,000 recipients across 3,002 memberships. It tests a 1,001st qualifying person, 50 automatic batches on a controlled clock, export and erasure.
- `audience-plan.php` checks the maximum number of permissions, strict snapshot validation and redaction. `rehearsal-ledger.php` covers both encodings of eligibility decisions, byte boundaries, replay, drill mode and malformed inputs with recomputed digests.
