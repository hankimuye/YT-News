# YT News 1.0.0-rc.7 and YT Forms 1.1.0-rc.2 on WordPress

Use only on a private, disposable runner with no access to live websites or outbound delivery. Use a fresh loopback MySQL 8.0+ or MariaDB 10.11+ database named `yt_news`. Give the test DB user access only to that database. The runner installs isolated single sites using WordPress core directly. The default run also starts a temporary PHP server on a random port on 127.0.0.1 for the editor requests.

Use an unconfigured WordPress/WordPress 7.0 checkout pinned to `b16cd68ea199838d8f9daf0ff7e3f35042ba0ad0`. The script checks that commit for Git checkouts. For clean exported sources, verify the commit outside the runner. Use Python 3.9+ and PHP CLI 8.3+ with mysqli, intl, mbstring, OpenSSL and Sodium. Use only the verified plugin archives. Put the disposable password in the private runtime directory in a file named `test-password`. The test uses localhost TCP only. Use an empty scratch directory, separate from core, and set absolute paths.

```sh
export YT_NEWS_DISPOSABLE=yes
export YT_NEWS_WP_CORE=/absolute/wordpress
export YT_NEWS_TEST_RUNTIME=/absolute/runtime
export YT_NEWS_WP_SCRATCH=/absolute/scratch
export YT_NEWS_PHP=/absolute/php
export YT_NEWS_DB_PORT=3306
export YT_NEWS_DB_USER=rc_fixture
python3 tests/wordpress/forms/run.py /absolute/YT_News_1.0.0-rc.7.zip /absolute/YT_Forms_1.1.0-rc.2.zip
python3 tests/wordpress/forms/run.py /absolute/YT_News_1.0.0-rc.7.zip /absolute/YT_Forms_1.1.0-rc.2.zip /absolute/YT_News_1.0.0-rc.6.zip
```

Each run uses a separate random table prefix and private content directory. Discard the whole database service afterwards. The runner deletes its temporary plugin, theme, site and token files in a finally block. Never upload or publish the DB or diagnostics. For isolated debugging only, `RC_PRIVATE_DEBUG=yes` retains private failure output in a random subdirectory of the scratch directory.

The default run uses a dummy theme header and simulated services. For the fresh signed-out subscription journey, a test double also supplies template layouts and rendered placeholders. To exercise an authorized local installation instead, supply `YT_NEWS_THEME` pointing at the extracted 5.0.59 theme directory. The runner copies it into the private directory. Avoid distributing proprietary files. The checks use published layout JSON, a WordPress singular query, internal review and approval functions, a real stored binding, and the anonymous AJAX hook. They do not exercise interactive page building, the login screen, network HTTPS, SMTP or external delivery. The optional upgrade swaps only the News plugin files between bootstraps after seeding the list, notice, suppression and two queued requests while the mail route is unavailable on RC6. The synthetic site uses the reserved host `rc1.example.org` to exercise the built-in WordPress sender. HTTP and external delivery are blocked.

One request waits after acquiring the plugin's own MySQL site lock. Another PHP process must observe that same lock owner on a different SQL connection, attempt the same signup, report it unavailable, and observe no partial rows while the original still holds the lock. Only then can the original proceed. Sequential runs fail this check. Further checks verify a single automatic confirmation for the winning request, the linked admission and dispatch records, replay, suppression, revocation and reactivation. Mail is disabled in PHP, unexpected WordPress mail attempts fail, and the WordPress HTTP API is blocked. Core's install notice is suppressed.

## Mailing lists and consent notices

The fresh run opens Mailing lists after initializing the foundation. It checks that opening the form makes no storage changes and that submitting the suggested setup creates the subscriber and notice tables with the first list. Both runs post the rendered WordPress form, check that the list appears in the Forms catalog and exercise failed writes, resubmission, conflicting text, an older list with no notice, stale edits and preservation of existing versions. The tests compare subscriber, membership, consent and mail counts.

For optional offline browser coverage set `RC_LIST_BROWSER=yes`, point `CHROMIUM_PATH` at Chrome, and make Playwright available to Node.js. The test reads the rendered WordPress admin markup in the disposable directory, applies the core and plugin styles, and checks the notice suggestions, preservation of custom text and list layout at 320, 402, 768 and 1024 pixels. No form is submitted to a remote site.

## Activating a subscription from the editor

After setting up the lists, the runner posts a saved standalone form's list choice to the authenticated WordPress action. It verifies that an unchanged form keeps its connection after other page edits or a move. A refresh can reconnect a label edit only on an approved form with the same list and notice. The tests cover changed fields, outdated notices, copied forms, dynamic sources, missing permissions, revocation and combined contact forms.

A separate signed-out request renders the installed Forms subscription template with a minimal outer tag helper. It checks the required email and consent checkbox, current notice and usable token on a static homepage. It also checks that a posts index cannot borrow the form and that a disabled form stays off. The test simulates the builder's save notification after a WordPress update. It does not load the builder interface.

## Optional combined form and rollback checks

Set `YT_FORMS_100_ZIP` to the absolute path of the original `downloads/YT_Forms_1.0.0.zip` from the Forms4YT repository. The fixture verifies its digest before swapping a private copy of the plugin. The extended run exercises both plugin load orders, unchecked consent, notification failure with an independent pending subscription, disabling each plugin, a cached request with News disabled, temporary replacement by 1.0.0 and the return to Forms RC2. The only allowed contact notifications are intercepted by the must-use plugin before transport. The three combined submissions expect one contact attempt each. Only the checked request with a compatible News service can send its separate confirmation to the mapped newsletter email address. A simulated contact notification failure leaves that confirmation intact.

## Saved mailing and article on upgrade

The `mailing_save` phase creates a published WordPress post and a private draft, prepares a mailing with that article and records its digest and references. It runs on RC6 for the upgrade path and on RC7 for a fresh installation. On RC7, `mailing_check` reopens the draft and compares the frozen mailing digest, article references and dispatch restriction. It initializes the empty approval and queue stores required by the signup checks.

After the withdrawal checks, `mailing_approval` uses a separate test list. Making the post private must prevent rehearsal approval. Restoring publication permits approval. The approval record must remain readable after deleting the source post. No handoff may occur.

## Alpha 128 subscriber pages

Run `php tests/editor/subscription-templates.php` to check assignment registration, ordinary 404 preservation, the private editor boundary, the element picker definition and inert previews against test doubles. The fresh WordPress visitor journey selects all five templates and decorates the real confirmation and withdrawal forms. Thirteen unusable layouts check the fallback, including mobile visibility, duplicated elements, conflicting forms and exceptions. The replay and withdrawal assertions examine both the rendered result and the stored events. On the upgrade path the same endpoints use the standalone fallback. Keep the tests separate from the [installed theme walkthrough](../../../docs/M05-alpha.128-subscription-pages.md).

The fresh run also includes ten checks in `subscription-markup.php` for editor guidance, consecutive picture sources, local section images, thumbnail paths and rejection of unsuitable assets. With a private theme directory, `subscription-native.php` adds seven checks for the native page menu, component resolution and signed-out rendering of the five in-memory layouts. It restores the original template collection and user after the checks. The public runner never includes the commercial theme.

## Easy sending from the preview

In the isolated eligibility phase, `easy-send.php` prepares a draft and reads the signed controls for the real list picker. A valid POST must land on the private final review with the effective sender and one eligible reader. Retrying the POST must reuse the same copy. A bad nonce, changed selection ID, missing list, duplicate list, excessive lists or unknown choice must stop before saving. The clicked approval button must supply the required acknowledgement. No approval, queue work or handoff can result from the list choice. The withdrawal phase must reject reopening or approving the stale review.

The separate `tests/editor/saved_selection.py` suite exercises both approval interfaces through final confirmation using a local recorder. It checks a partial batch when automatic checks have already used some of the shared minute allowance.

## Confirmation and list withdrawal

The fresh-install run follows an anonymous signup through the automatic confirmation email, explicit recipient decision and list withdrawal. The upgrade run verifies that installing RC7 sends no backlog. A fresh public submission claims just one of the two RC6 requests. The other remains available for the legacy administrator review tests. Both paths verify that signup and opening a link alone leave the reader ineligible. A private mailing checks that explicit confirmation enables the selected list, withdrawal ends eligibility, and missing automatic delivery evidence fails closed.

Native PHP mail stays disabled and the sendmail path stays set to `/bin/false`. A separate check verifies that a `pre_wp_mail` interceptor prevents native confirmation review. In selected processes the disposable must-use plugin defines an inert PHP function in place of the disabled transport. WordPress and PHPMailer build the message. The recorder enforces a single allowed envelope and rejects unexpected addresses, headers, attachments and more than one attempt. The runner parses the actual MIME alternatives, extracts matching links and removes the message. The codes and rendered pages stay inside that directory until the runner removes it.

Two further anonymous submissions use a token extracted from the rendered Forms RC2 static homepage. One mail filter substitutes a recipient, which must block the envelope. Another recorder reports an uncertain result. Neither submission can cause an automatic retry or a grant.

Each visitor request boots WordPress again with user ID zero. The test reads the review values from the actual response forms. With `RC_LIST_BROWSER=yes`, Chrome also exercises the captured pages offline at widths of 320, 402 and 1024 pixels. It uses a dummy URL fragment for the automatic preview, intercepts form submission and checks keyboard operation. This leaves real theme editing, network delivery and inbox rendering for staging.

## Alpha 122 first newsletter wizard

Each run also creates two isolated installations under separate database prefixes. The first follows the activation redirect, skips and reactivates, resumes through consent and confirmations, then opens a private draft through the local theme route stub. The second checks bulk activation, signup deferral and leaving setup without an editor. The upgrade path checks that skipping setup under RC6 persists through upgrade and reactivation.

With `RC_LIST_BROWSER=yes`, the offline browser renders all four steps from the WordPress fixture at 320, 402, 768 and 1200 pixels. It checks keyboard skip with blank required fields and the editable Dutch notice suggestion. The stub only checks handoff parameters. The licensed editor still needs a separate visual check.


## Alpha 123 newsletter templates

The isolated wizard installation continues with WordPress posts and terms. It tests recent and handpicked article selection, editable layouts, protected content, repeated submissions, review changes between issues, independent drafts and stale template edits. The offline browser uses the actual template forms to check adding, removing and ordering articles at four widths. The editor route remains a compatibility stub.

## Alpha 125 private newsletter editor

After the template checks, `wizard_library` boots the disposable wizard site in AJAX mode. It calls the signed WordPress action with real nonces, inspects the section field and its configuration, and checks the private library, search, optional fields and insertion. It also checks malformed requests, revoked access, unavailable posts, conflicting revisions and rejection of library writes. The fixture assembles the returned elements, persists a revision through the draft service, changes the source posts and compares both email formats.


## Editor saves and reopening a draft

With the default stub, the runner starts PHP’s built-in server with an empty document root and a per-run access guard. It passes real session cookies for the disposable WordPress administrator, signed editor tickets and nonces. Local HTTP requests carry the actual JSON bodies through the PHP input stream. The fixture sets the WordPress HTTPS environment flags locally. It discards server logs, removes temporary credentials and stops the listener on exit. This phase is skipped when an installed theme is supplied.

The test selects a newsletter template, inserts a native Panel, a two-item List and an archived article with its featured image. It adds Grid and List post queries, saves an independent template and opens it in a second WordPress session. Invalid queries, damaged sources and unreadable posts have separate checks. It then saves the draft twice in succession, restoring the original selection and changing the headline between saves and using the new revision token without a preview round trip. A fresh WordPress process compares the stored sections, media, HTML and plain text against the reviewed design. The test also rejects invalid template writes, duplicate names, stale saves and attempts to change the website library. Test the visual controls separately in the installed builder.

For the image checks, the template POST leaves the description blank and the second draft POST omits it. Both saved copies must contain the original Media Library description from the verified attachment. Separate requests for a missing upload and a malformed image width must return HTTP 422 with actionable JSON, identifying the affected image without exposing input values, paths or editor credentials. The corrected POST must still succeed with the same revision token.

With `RC_LIST_BROWSER=yes`, the runner also calls `editor-state.cjs` on the installed editor script. It uses isolated JavaScript doubles for late preview responses, library startup, duplicate names, rejected saves and independent designs. Run it independently with `node tests/wordpress/forms/editor-state.cjs`.

## Alpha 129 article refresh and approval

The template fixture reads the administrator review form and exercises cancel, explicit apply, changed inputs, stale revisions, replay, permissions and frozen mailing contents. The picker and private editor fixtures check references through save and reopen. The candidate mailing fixture tests a post becoming private between audience review and rehearsal approval, then restores publication and checks successful approval and retained history. The tests use isolated WordPress posts and never deliver to subscribers.

Run `php tests/editor/campaign-articles.php` for the offline envelope, visibility and locking checks. See [the editor walkthrough](../../../docs/M05-alpha.129-article-review.md) for the controls and the boundary for pre-existing drafts.

## Release controls

The upgrade path checks RC6 with cleanup explicitly disabled in `prior_controls`. Both paths use the actual candidate archive with the default configuration in `release_default` and with `YT_NEWS_ALPHA_CLEANUP` forced on in `release_override`. The version header stays unchanged. Check the absence of cleanup, reset, drill and development controls, ordinary rehearsal actions, privacy links, existing hold recovery and the readiness message. Diagnostic JSON retains the optional test status. Verify neither the RC6 baseline nor RC7 creates the legacy storage or displays empty test sections. The alpha cleanup and reset fixtures remain historical and do not run on these release candidates.

For the separate offline tests, use one process per version. The test stubs WordPress header reads and WP-CLI command registration. No database, filesystem mutation or email delivery is involved.

```sh
for version in 0.1.0-alpha.131 1.0.0-beta.1 1.0.0-rc.1 1.0.0-rc.2 1.0.0-rc.3 1.0.0-rc.4 1.0.0-rc.5 1.0.0-rc.6 1.0.0-rc.7 1.0.0 invalid 1.0.0-alpha.131-extra ''; do
    php -d disable_functions=mail -d allow_url_fopen=0 tests/editor/release-controls.php "$version" || exit 1
done
```

## Backup and restore

The fresh run also creates a separate site under a random `bkp_` table prefix. Its private document root, test key, evidence and marker live in the disposable work directory. The test snapshots this site's YT News tables, plugin options and cron record, releases the original hold and suppresses a second synthetic address. It restores the earlier database with the independent configuration override already active. It checks a mismatched marker, a matching pair, a missing private key, both incomplete release forms and explicit reapplication of the later block before a reviewed release. It verifies that both addresses remain suppressed, no work is scheduled and dispatch remains inhibited after a new WordPress bootstrap.

Run `python3 -B tests/editor/restore-delivery.py` from the repository root, with `YT_NEWS_PHP` pointing to a mail-disabled PHP CLI, for the companion delivery check. This uses the plugin's actual dispatch, attempt ledger, budget and restore proof. The database, WordPress, clock and transport are test doubles. It covers an uncertain attempt after the first snapshot, a partial rollback of the record or budget, delayed events, an independent hold and recovery from complete evidence. Never use live recipients or a production database.
