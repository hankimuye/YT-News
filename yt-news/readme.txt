=== YT News ===
Version: 0.1.0-alpha.48
Requires WordPress: 7.0
Requires PHP: 8.3
License: GPL-3.0-only

M03 · Private campaign and audience rehearsal
PROVISIONAL CANDIDATE: PHP/MySQL runtime qualification is pending. Do not
install on a live or established staging database. For maintainer qualification
only, replace alpha.47 on a fresh disposable single-site installation. Keep outbound
email disabled. Leave the existing plugin and database in place.

== Prepare a campaign ==
Open YT News > Campaigns. A site administrator initializes campaign storage
once (additive private table). Choose a saved newsletter, review its HTML and
plain text, select the intended direct route and click Create private campaign
draft. Stored templates retain the exact reviewed HTML/text and source revision,
subject, sender, settings and image fingerprints. Later newsletter edits do not
rewrite them. Loaded images are disabled in frozen reviews; original public
image bytes can change. Only synthetic recipient selection for rehearsal is available. No approval,
queue, scheduling or delivery exists yet. The M01-only recovery checkpoint/reset/retirement
commands refuse the new table pending a complete M03 recovery contract.
Keep a full WordPress database backup, including the private campaign table,
protected draft metadata and key material. No new sample campaign is created
automatically.

== Review a rehearsal audience ==
Open a prepared campaign. Initialize audience snapshot storage once after
subscriber, purpose and local consent setup. Select up to 10 active lists
with published notices (maximum 100 selected memberships per rehearsal).
Review counts of selected memberships, qualifying test memberships, unique
test recipients, duplicates removed and excluded or unresolved memberships.
Save the candidate only after reviewing the aggregate counts. The current
fixture-only consent model admits no real recipients. Each candidate is
immutable and bound to the reviewed artifact, selected purposes, exact
synthetic identities and consent evidence; only address hashes are stored.
Review/capture use separate consistent reads and changed evidence requires a
fresh review. A historical candidate is not present consent or approval.
Existing recovery tools remain blocked; retain a full database backup.

== Preview a saved draft ==
Open YT News > Newsletters. Choose Preview email next to an existing draft.
Desktop shows the full message. Mobile stacks the two articles on a narrow
screen. Plain text keeps the reading order, link targets and image descriptions.
Save in YOOtheme before opening the preview. The preview link inside the editor
always opens the last saved version.

Email settings lets you change the subject, test sender, reply address,
contact, footer language, reading direction, font, width, spacing and color.
Use .invalid addresses. The footer is available in English and Dutch. Your
own text stays as written. Earlier drafts start with an English footer.
Close the builder before saving settings. Saving makes a new revision.

Download HTML or Download plain text exports the same saved revision. Keep
the files private. The HTML download retains working article links and uses
the original site images. The preview disables navigation. Both files include
two inactive markers, #yt-news-unsubscribe-list and #yt-news-unsubscribe-all.
They contain no real unsubscribe tokens. Do not send these staging files.
Refresh the preview after an edit or image replacement. Shorten the message
if the HTML would exceed 100 KiB including space for both unsubscribe URLs.

== Supported edits ==
Use one or more sections. Choose a full row, halves, or thirds split between
two columns. Add Headline, Text, Image, Button or Divider. A Button can have
one or two labelled items. Use complete HTTPS links. Links are inactive in
the editing canvas. Use paragraphs, emphasis, simple lists and text links.
Website widgets, inline images inside Text, styles, shortcodes and dynamic
sources cannot be saved here.

Add an Image element to select a public full-size JPEG, PNG or static GIF from
this site's Media Library. Supply Image Alt text. Use the standard local
wp-content/uploads location, with simple filenames and no external CDN.
Images must be at least 16 pixels on each side, at most 8192 on either side,
up to 25 megapixels, 10 MiB each and 32 MiB combined. Originals are checked
locally. Do not remove a referenced image while a draft uses it. You may
need to restore the file and attachment to reopen the draft.

Finish entering required fields before saving. For incomplete or unsupported
edits the canvas shows the last saved layout and the reason. Fix or undo the
flagged change. A stale tab must reopen the draft from Newsletters. Keep
private editor URLs private.

== Isolation and compatibility ==
Requires HTTPS, an initialized and delivery-locked YT News foundation, permission
to edit newsletters and WordPress theme options, and an active installation of
YOOtheme Pro 5.0.59 or later. YOOtheme is supplied by the site owner. Its source
is not part of this package. The editor uses same-origin assets and navigation.
The plugin does not add a website page. The canvas is an editing aid only.
Campaign preparation is private only. There is no mail transport or connection to Forms4YT.

The 20 latest drafts are shown. Each private record is a WordPress post with
an empty body and a protected revision history. Limits are 250 layout items,
512 KiB per native layout, 32 KiB per text element and 100 revisions or 4 MiB
of history per draft. A 5.0.58 draft remains previewable. With active YOOtheme 5.0.59, use Upgrade
draft to YOOtheme 5.0.59 in Newsletters. This validates the layout and images
and appends a revision; older revisions are preserved. Then select Edit with
YOOtheme. Other version changes require separate compatibility review. Deactivation and ordinary uninstall leave the records
intact. No database upgrade or theme edit is needed. The M01 recovery checkpoint
covers the audience only. Include WordPress posts and metadata in backups of
private newsletter drafts.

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
