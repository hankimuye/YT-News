=== YT News ===
Version: 0.1.0-alpha.42
Requires WordPress: 7.0
Requires PHP: 8.3
License: GPL-3.0-only

M01 • Plugin foundation and local audience
For isolated single-site staging with outbound email disabled. Use only synthetic
addresses ending in .invalid. The plugin cannot send email. All demonstrations
leave delivery disabled, including a confirmed test subscription.

== Update and check ==
Upload the ZIP in Plugins > Add Plugin > Upload Plugin. Replace the installed
YT News version. Do not remove the plugin or reset the database first.
Go to YT News > Diagnostics and select Copy diagnostic report.
The report contains the build, UTC time and check results. If copying is
unavailable, expand View diagnostic report and copy the text manually.
Leave any existing data warnings in place for review. No setup, removal, reset,
backup operation or manual email test is part of this check.

== Changes in this build ==
* Confirmation, privacy and CSV import check deadlines after database waits.
* Removing a membership requires authorization for the selected subscriber and list.
* An offline cleanup rechecks protected records under lock and refuses writes
  on a different database session. Older retirement plans are invalid.
* The WordPress interface includes a Dutch (nl_NL) translation. Saved notices
  and list titles retain their original wording.
* Privacy lets an authorized administrator review retained test blocks.
  The review comes due on a change and at the configured interval, at least
  annually. It never removes, reactivates or automatically releases a block.
* A previously erased test address that you already know can be matched against
  its older block and protected with the private key after explicit confirmation.
  Earlier blocks remain effective without conversion. No automatic migration.
* No custom table changes. A review creates one site option on demand.
  Regenerate private recovery checkpoints when needed after updating.

== Scope and safeguards ==
Local lists, subscriber records, pending associations, scoped notices, CSV
preview and confirmation, simulated consent and withdrawals, suppression,
privacy requests and retention controls are available. Imports use an email
column, up to 100 data rows and 64 KiB. Imports never imply consent.
HTTPS and sodium are required for private test links. Do not share links or
tokens. Unicode domain conversion uses PHP intl. No public sign-up, campaigns,
delivery, YOOtheme authoring or Forms4YT integration is included.

Keep the private suppression key outside the web root and backed up separately.
Do not downgrade, clear a hold to run cleanup, or restore old data over a newer
block. A missing or mismatched key stops protected operations. Deactivation and
normal uninstall preserve data. Never share private files or subscriber exports.

Offline developer reset and retirement are disabled by default. They are only
for separately authorized, isolated disposable copies with verified backups,
stopped writers and retained keys. They are outside the staging check. Retirement
can remove only eligible synthetic rows and named settings. It retains empty
tables, a retirement flag, the key and its metadata. It leaves unrelated options,
WordPress roles, backups and logs alone. This is not a production purge.
Do not use these commands on the owner staging site.
