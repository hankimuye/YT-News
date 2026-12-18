=== YT News ===
Version: 0.1.0-alpha.43
Requires WordPress: 7.0
Requires PHP: 8.3
License: GPL-3.0-only

M02 · Private newsletter editor · First staging build
Install over alpha.42 on the isolated single-site installation. Keep outbound
email disabled. Do not remove the plugin or reset the database.

== Try one draft ==
Open YT News > Newsletters. Keep the suggested title or enter your own.
Select Create and open draft. In YOOtheme change the wording of the Headline
and Text elements, save and close the editor. Reopen the same draft with
Edit with YOOtheme. Your changes should still be there.

Only the wording of these two starter elements is supported in this first
check. Use synthetic text. Extra elements, styles, links and embedded content
are outside this test. If a change is unsupported, the preview shows the last
saved layout. Undo the change before saving. Close a stale tab and reopen the
draft from Newsletters. Do not share private editor URLs.

== Isolation and compatibility ==
Requires HTTPS, an initialized and delivery-locked YT News foundation, permission
to edit newsletters and WordPress theme options, and an active installation of
YOOtheme Pro 5.0.58 or later. YOOtheme is supplied by the site owner. Its source
is not part of this package. The editor uses same-origin assets and navigation.
The plugin does not add a website page. The preview is an editing aid only.
There is no email renderer, campaign, mail transport or connection to Forms4YT.

The 20 latest drafts are shown. Each private record is a WordPress post with
an empty body and a protected revision history. The first editor check supports
up to 100 revisions or 4 MiB of history per draft. Moving a draft across theme
versions requires separate compatibility review. Deactivation and ordinary
uninstall leave the records intact. No database upgrade or theme edit is needed.
The M01 recovery checkpoint covers the audience only. Include WordPress posts
and metadata in backups of private newsletter drafts.

== Local audience ==
Local lists, subscriber records, pending associations, scoped notices, CSV
preview and confirmation, simulated consent and withdrawals, suppression,
privacy requests and retention controls are available. Imports use an email
column, up to 100 data rows and 64 KiB. Imports never imply consent.
HTTPS and sodium are required for private test links. Do not share links or
tokens. Unicode domain conversion uses PHP intl. No public sign-up, campaigns,
delivery or Forms4YT integration is included.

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
