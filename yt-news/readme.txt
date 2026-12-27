=== YT News ===
Version: 1.0.0
Requires WordPress: 7.0
Requires PHP: 8.3
License: GPL-3.0-only

Create newsletters in YOOtheme Pro, preview HTML and plain text, collect
confirmed subscriptions and review recipients before sending.

Installing the plugin sends nothing. Connected signup forms, test emails
and authorized mailings can send real email. Check the first issue with a
confirmed inbox you control before sending it to your readers.

== Install or upgrade ==

Use HTTPS, a single WordPress site, PHP with mysqli and sodium, and InnoDB
on MySQL 8.0 or MariaDB 10.11 or later. Editing requires active YOOtheme
Pro 5.0.59 or later and permission to edit theme options. YOOtheme Pro is
supplied separately. Check compatibility on your own host and theme version.

1. Before upgrading, resolve outstanding delivery attempts and back up the
   installation as described below. Keep existing lists, forms and drafts
   in place.
2. In Plugins > Add New Plugin > Upload Plugin, upload YT_News_1.0.0.zip.
   For an upgrade, replace the installed copy. Activate YT News if needed.
   To collect signups with YOOtheme forms, install YT_Forms_1.1.0.zip
   separately. Both installer links are available on the project page.
   https://github.com/hankimuye/YT-News
3. Check the version on the YT News dashboard and open Tools > Diagnostics.
   Close any previously open delivery confirmation pages and reopen the
   saved mailing to review it again. Check Your YT News access if a tab
   is missing. This guide uses Settings > Interface > Easy.
4. For your first issue, choose Get started or Start newsletter setup
   on the dashboard. See First newsletter below for the steps.

== Languages ==

YT News follows your WordPress account language in the dashboard and
the WordPress site locale on public pages. It includes English, Dutch,
German, French, Spanish, Portuguese (Portugal) and Portuguese (Brazil).
If you use a regional variant, YT News looks for a matching language
pack first and otherwise uses its bundled translation where available.

When creating a mailing list, select the language of the consent notice.
The suggested wording and confirmation email use that language. Review
the suggestion before saving. Changing the selection leaves custom text
intact. Existing notices and subscriptions keep their saved settings.

For a newsletter, open Preview email > Email settings > Footer language.
This controls the standard footer and unsubscribe links in HTML and
plain text. It does not translate articles or text you wrote. YOOtheme Pro
and YT Forms have their own translations.

== Design the newsletter body ==

YT News opens your installed YOOtheme Pro page builder for the newsletter
body. The site header and footer stay out. The newsletter keeps its
sender details and unsubscribe links. Administrators with theme editing
and unfiltered HTML permissions get the native elements, settings,
presets and dynamic fields. Restricted editors retain the simpler tools
for compatible drafts. Your website layouts remain unchanged.

Use the Library to reuse designs. Save a newsletter template with
Library > My Layouts > Save Layout. When importing a design with remote
media, choose Remove Media Files and add images from your Media Library.
Access to online presets depends on your YOOtheme installation.

Save Layout keeps the original editable design. Preview email shows the
result subscribers will see. Sliders become cards, accordion items open,
video becomes a link and animations are left out. Website forms, search
and widgets need a link to the page instead. If an element needs work,
you can still save the design. Resolve the message before sending.

The email preview fits the width of your screen. Images keep their
proportions. Leave display width blank for automatic sizing. You can
still choose a smaller width or check the narrow Mobile view. The HTML
limit is 100 KiB, including space for both unsubscribe links.

== Dynamic Content in Grid and List ==

Use the native dynamic settings on an item to map public WordPress posts
or pages to fields like title, excerpt, image and link. For a quick
article feed, use the built-in newsletter shortcut below.

1. In the newsletter builder open a Grid or List. Choose Newsletter posts
   (Dynamic Content in the simpler editor)
   > WordPress posts. Set a category or tag if needed and choose the
   order, starting position and quantity (1 to 10 posts per element).
   For a lead Grid with two posts and a List below, use Start 1 and
   Quantity 2 in Grid, then Start 3 in List with the same filters.
2. Titles are included. Choose whether to show dates, excerpts, links
   and, in Grid, featured images. Choose Apply posts. If you already
   have items the button explains that it will replace them. Save the
   draft. To stop automatic selection, choose Manual items and keep
   the current items. You can then edit each item separately.
3. Reusing a newsletter template updates these selections. Saved drafts
   keep the reviewed posts until you apply a new selection in the builder
   or use Preview email > Refresh articles and approve the changes.
   Saved mailings keep their original content.

Only publicly available WordPress articles with usable HTTPS links are
eligible. A post can appear without a picture if its featured image is
unavailable. The saved email contains static content. Sending does not
run the theme, repeat content queries or execute scripts in the email.

== First newsletter ==

On the dashboard choose Get started or Start newsletter setup. Skip setup
keeps completed steps. Choose Resume setup when you return.

1. Name the list and review the organization, language and consent notice.
   Explain what readers will get and how often. Save the list and notice
   together. For an older list, use Mailing lists > Add consent notice.
2. Choose a published contact page and Set up confirmations and continue.
   To write first, choose Continue without signups. Finish setup later
   under Settings > Contact and Subscribers.
3. Choose a layout and Create and open draft. Try a Panel for the lead story
   and a Grid for other articles. Use HTTPS links and full-size public
   JPEG, PNG or static GIF files from this site's Media Library. Enter
   Image Alt or leave it blank to use the attachment's existing alt text.
   If neither has a description, add one before saving.
   In email, Grid and Gallery show up to two items per row and stack
   inside a split column. Captions stay visible and every Accordion
   answer is expanded. Use Preview email to check the final appearance.
4. Choose Insert an article in a section, select a public post and choose
   Insert below this section. Save the draft and close the builder.
5. Open Newsletters > Drafts > Preview email. Check desktop, mobile, plain
   text, links and images. Refresh articles shows proposed updates for
   linked sections, Grids and Lists. Applying changes replaces these blocks,
   including manual edits inside them. Saved mailings keep their original
   content. Check older static links separately.

To reuse a layout, choose Library > My Layouts > Save Layout > Save template
in the builder. Save the draft separately. In Newsletters > My templates >
Edit template, choose Add article group and select Recent posts or Handpicked
articles. Choose Use template to start a new issue and review its selection.

== Optional signups with YT Forms 1.1.0 ==

With YT Forms active, open a published page or post with its own saved
YOOtheme layout. Add Newsletter Subscription and choose the YT News
mailing list. Check the required email field and the separate, initially
unchecked, required consent checkbox. Save the layout and look for
Newsletter form connected. If the list is missing, check its active
status, notice, public contact page and confirmation settings. Reopen
the builder. If you change the list or consent notice, select the list
again and save the layout.

For Contact + Newsletter the checkbox is optional. Review the connection
under WordPress Settings > Newsletter forms. A contact request alone never
subscribes the visitor. Global and dynamic form placements are unsupported.

An eligible signup sends a confirmation email automatically. The reader
chooses Review subscription and then Confirm my subscription within 48
hours. Opening the link alone leaves the request pending. Check the list
under Subscribers > All subscribers > Manage subscriber. If mail is missing,
check the record, Diagnostics, spam folder and mail service logs. An issued
link is not automatically resent.

For manual signups, use Subscribers > All subscribers. A CSV import
under Subscribers > Consent & Import adds only new unverified records.
Neither action sends an email. For someone who asked to subscribe,
open Manage subscriber > Confirm a subscription, review the recipient
and notice, then choose Send confirmation email.

To design a result page, open YOOtheme > Templates > New Template and choose
Page > YT News > Subscription confirmed or another subscription state. Place
one YT News Subscription element in a column visible at every screen size.
Keep layouts simple and use local images. The built-in page remains available
if the assignment is missing or the layout is incompatible.

== Sender and tests ==

In Settings > Email delivery choose WordPress mail to use a compatible
existing mail plugin. Leave the separate SMTP login blank. Saved mailings
keep their original delivery method. Saving settings sends no email.

For Dedicated SMTP, ask the host administrator to configure OpenSSL and
YT_NEWS_SMTP_KEY as a private, base64-encoded random 32-byte key. Use a
public server hostname, STARTTLS on port 587 or TLS on port 465, and an
account supporting AUTH LOGIN. Leave both login fields blank to keep an
existing login. Re-enter both when changing the server or port.

Under Preview email > Email settings, save the subject, sender name,
authorized sender address, reply address and footer contact. Verify the
effective sender during review. A mail plugin may override it.

- Test in a mail app (.eml) with an address ending in .invalid downloads a
  preview. Opening it in a mail app may load remote images.
- Under Other recipient options, use Select recipients and Review test
  recipients to rehearse with confirmed synthetic addresses.
- Review test email followed by Send one test email makes a real attempt.
  Verify the recipient before confirming.

== Review and send ==

1. In Easy mode, open Preview email. Choose up to 10 lists under Recipients
   and select Review and send. YT News saves the copy and selection together.
   Each subscriber counts once. The limits are 1,000 eligible recipients
   per mailing and 5,000 subscriber records per site, including blocked
   and unverified addresses.
2. Check the subject, effective sender and recipient count. View subscribers
   shows who qualifies and why others are excluded. Choose Approve and
   continue. Keep the page open while YT News prepares the emails. Nothing
   is sent until you check the addresses, tick the box and confirm delivery.
3. Keep the page open for on-page delivery. To send in the background,
   check the site time zone and authorize Queue newsletter. Wait for Queued
   before closing. WP-Cron can run late on quiet sites. The default shared
   limits are 20 attempts per minute and 1,000 per hour. Simulations and
   tests also use this allowance.
4. Open Reports > Newsletter deliveries. Accepted by mail service means the
   service accepted the message. Inbox delivery still needs verification.
   For an uncertain result, pause remaining work and reconcile the mail
   logs. Never repeat an uncertain attempt. An in-progress copy may finish
   after a pause. Only the original sender can resume background delivery.

== Privacy and retention ==

Readers can unsubscribe from one list or all newsletters. The second choice
also blocks the address site-wide. Preserve blocks during imports and
restores. Keep private links, logs, keys and subscriber exports confidential.

Use Manage subscriber > Privacy > Open privacy requests. Verify identity
before export, correction or erasure. Erasure of a blocked address retains
a keyed fingerprint to prevent re-import. Protect the matching private key.
Review records under Settings > Retention and honor active retention holds.
Deactivation and ordinary uninstall preserve stored data.

== Back up and restore ==

1. Record delivery results privately before placing a hold. Keep separate
   evidence of later attempts, withdrawals, blocks and erasures. Disable
   automatic expiry housekeeping before taking a recovery checkpoint.
2. Open Tools > Maintenance > Backup and restore. Choose Place restore hold
   and verify that it is active. The hold pauses newsletter delivery and
   queued confirmations. Visitors can still unsubscribe. If private storage
   is unavailable, arrange isolation and recovery with your host first.
3. Back up the database, posts, metadata, files and configuration. Preserve
   the matching rehearsal-v1.marker from the private .ytnews-private-...
   directory above the web root separately with that backup. Releasing the
   hold replaces the host marker. Protect the suppression key, WordPress
   salts and any SMTP key separately.
4. Before starting a restored copy, isolate the site, block outbound traffic,
   stop external scheduling and set YT_NEWS_RESTORE_HOLD to true in a
   protected wp-config.php outside the restored data. Restore the matching
   database and held marker together. Verify the match in Backup and restore.
5. Reconcile every attempt against independent records, including uncertain
   results. Reapply later withdrawals, erasures and blocks. A matching
   backup cannot reveal later events. If any key, marker or record is
   missing, keep the site isolated and the hold active.
6. After reconciliation, remove the external override while the site is
   isolated and the stored hold remains in place. Complete both checks and
   choose Release restore hold. Review other holds and paused mailings
   separately. Automatic processing remains off. Never reset a queue to
   clear uncertainty.
