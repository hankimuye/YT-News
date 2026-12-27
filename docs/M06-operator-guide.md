# YT News · Operator guide for release testing

Use this guide for a controlled test of **YT News 1.0.0-rc.7**. Start with a private draft and a test list. **Publishing a connected signup form allows real confirmation emails. Sending a test email contacts the mail service. Queuing a newsletter authorizes later delivery.** Keep outbound mail blocked on a disposable site. Use only approved inboxes for a connected test.

## Install or upgrade

Use HTTPS and a single WordPress installation. Minimum versions are WordPress 7.0, PHP 8.3 with mysqli and sodium, MySQL 8.0 or MariaDB 10.11, and YOOtheme Pro 5.0.59. See the [RC7 test record](M06-RC7.md) for the environments actually checked. The minimum versions describe installation checks. The supported release combinations still require approval.

1. For an upgrade, [back up the site](#back-up-and-restore) and resolve any outstanding delivery uncertainty first. Use **Plugins → Add New → Upload Plugin** to install the YT News ZIP or replace the existing copy in place. Activate it if needed. Keep YT Forms 1.1.0-rc.2 for connected signups. The alpha cleanup and reset tools remain disabled. Leave existing lists, forms and drafts intact.
2. Open **YT News → Dashboard**. Check the build and **Tools → Diagnostics**. Close any delivery confirmation page left open across the upgrade and reopen the saved mailing. Installation alone sends nothing.
3. These instructions use **Settings → Interface → Easy**. In Advanced mode, find saved mailings under **Campaigns**. Check **Your YT News access** on the dashboard or, for administrators, under **Tools → Maintenance**. A missing tab can mean your account lacks access. Editing requires theme editing permission. Subscriber, consent and privacy permissions are separate. Use an authorized administrator for email settings and actual delivery.

## Choose a language

YT News includes English, Dutch, German, French, Spanish, Portuguese (Portugal) and Portuguese (Brazil). Use **Users → Profile → Language** to set your WordPress dashboard language. The public interface uses the WordPress site locale. The labels below use English.

- **Mailing Lists → Create mailing list → Language** sets the suggested consent notice and confirmation email. Start with the list title so the suggestion includes its name. Switching languages preserves wording you have edited. Review the final text before saving.
- **Preview email → Email settings → Footer language** controls the built-in footer and unsubscribe wording in HTML and plain text. Check the preview after saving. New drafts start from the site language. A saved newsletter keeps its own language when another administrator opens or sends it.
- Write your article content, titles, custom templates and form labels in the intended language. YT News leaves existing content and published notices intact. The YOOtheme builder and YT Forms have separate language settings and translations.

To check the interface without sending mail, open a new list, switch the language of the suggested notice and leave the page without saving. For translations of longer guidance and consent wording, arrange a fluent review before publication.

## Create the first issue

Choose **Get started** or, on an existing site, **Start newsletter setup** when offered. **Skip setup** keeps completed steps. **Resume setup** returns to the unfinished step.

1. Name the list, for example *The Paper Calf Weekly*. Review the responsible organization, language and consent text. Explain what readers will receive and how often. Save the list and notice together. For a list missing its notice, use **Mailing lists → Add consent notice**.
2. Choose a published contact page on this HTTPS site and **Set up confirmations and continue**. To work on the newsletter first, choose **Continue without signups**. Finish later under **Settings → Contact** and **Subscribers**.
3. Choose a layout and **Create and open draft**. Put the introduction and footer in separate sections. In the introduction section, choose **Insert an article**, find a public post and choose **Insert below this section**. Save the draft.
4. To reuse the design, choose **Library → My Layouts → Save Layout → Save template**. Save the draft separately. Under **Newsletters → My templates → Edit template**, choose **Add article group** and select **Recent posts** or **Handpicked articles**. Choose **Use template** to start a new issue.
5. Close the builder and open **Newsletters → Drafts → Preview email**. Check desktop, mobile, plain text and links as a signed-out reader. For linked articles, **Refresh articles** compares the saved and proposed sections. **Apply article changes** replaces entire changed sections, including manual edits inside them. Existing saved mailings keep their earlier content.

## Design a newsletter

Open a newsletter draft in YOOtheme. Work in the same sections, rows, columns and elements as a page. YT News leaves the website header and footer out. It adds the sender information and unsubscribe links to the email automatically.

The full editor needs permission to edit theme options and use unfiltered HTML. Users with limited permissions keep the simpler controls on supported drafts. The elements and online presets you see depend on your installed theme, extensions and YOOtheme account. Use **My Layouts** to start from a copy of a saved website design. Save newsletter designs separately. When importing online layouts, choose **Remove Media Files** and select local images.

For a weekly edition, add a Panel Slider for the lead stories. Add a Grid, open one item and select **Advanced → Dynamic Content → Custom Posts**. Choose the category and number of stories. Under Content, map Title, Excerpt, Featured Image and Link as needed. Save the draft and open **Preview email**. Use **My Layouts → Save Layout** to reuse the design. Reusing the template resolves the current posts. Previously prepared mailings keep their own copy.

| Choose | What the reader sees |
| --- | --- |
| Slider or Slideshow | Cards or stories in reading order. No animation or swipe controls are needed. |
| Video | A link to watch it on the web. |
| Switcher | Its items in sequence. |
| Countdown | A fixed date and time. |
| Rows | Up to six columns. Unequal widths may be simplified. Columns stack on narrow screens. |
| Panel | An optional image, title, metadata, body and link. Enter link text for a button. |
| Grid or Gallery | Up to two items per row. A three-item group ends with a full-width item. Items stack in a split column and on narrow screens. Gallery captions remain readable without hovering. |
| Quotation | A quotation with optional author, source and author link. |
| List or Description List | Bullets or titled entries with descriptions. A linked list item can use a single formatted line. |
| Alert | A highlighted notice. |
| Accordion | All questions and answers in order, with every answer visible. |

Use **Preview email** to check mobile, desktop and plain text before sending. The preview shrinks to fit your window. Mobile limits it to 375 pixels. Leave image width blank for automatic sizing or specify a smaller display width. Individual text fields keep their own size and formatting limits. The assembled HTML still has a 100 KiB limit including space for the unsubscribe links. The YOOtheme canvas can display browser effects that email cannot reproduce. The email uses saved values for supported dynamic fields. Scripts and interactive embeds cannot run in it. Save the design under **Library → My Layouts** to reuse it.

If an element needs a website, save the design, then replace that element with a public link before preparing the email. Search forms, site widgets, scripts and arbitrary data sources cannot run in an email. If a save fails, keep the editor open and follow the displayed correction. For **Image Alt**, enter the description in the element or use an existing description from the WordPress Media Library by leaving the field blank. YT News checks the actual attachment first. It needs a full-size, public JPEG, PNG or static GIF from this site. For a size warning, clear the display width and try again. A browser or connectivity failure can leave the save unconfirmed. A version conflict means another edit may have been saved. Copy your changes before reopening.

### Fill a Grid or List with published posts

1. Open the element. Under **Newsletter posts** (or **Dynamic Content** in the simpler editor), select **WordPress posts**. For a weekly summary, pick a category and choose **Newest first**. You can combine the category with a tag. For older stories, try **Oldest first** or choose a later starting position.
2. Enter **Start** and **Quantity**. For example, start a Grid at 1 with a quantity of 2, then start a List at 3 with a quantity of 5. Keep the same filters and order to show seven different articles. Each element accepts 1 to 10 posts and a starting position from 1 to 101.
3. Each item gets its post title. Choose dates, excerpts and links as needed. Grid can include featured images. A story with an unsuitable picture still appears with its text. Choose **Apply posts**. If the element already has items, **Replace manual items with posts** replaces them. Save the draft after checking the canvas.
4. Reuse a newsletter template for a new issue to pick up the current selection. For an existing draft, use **Preview email → Refresh articles** to compare and apply changes. A prepared mailing keeps its approved copy. To edit the generated items individually, select **Manual items → Keep current items as manual items** and save.

This shortcut is limited to public WordPress posts with titles and valid HTTPS links on this site. Private, password-protected and unpublished stories are excluded. Native field mappings also support published pages. Avoid account details, private metadata and sources that depend on the page visitor.

## Choose the sender and test method

In **Settings → Email delivery**, use **WordPress mail** with an existing compatible mail plugin. Leave the separate login blank. For **Dedicated SMTP**, have the administrator configure OpenSSL and a private `YT_NEWS_SMTP_KEY` on the server. Under **SMTP test settings**, enter the provider’s server and login with STARTTLS on 587 or TLS on 465. Choose **Save delivery settings**. Saving does not test the connection. Existing mailings keep their original method.

In **Preview email → Email settings**, save the subject, sender name, authorized sender address, reply address and footer contact. Check the effective sender during review because a mail plugin may override it.

| To check | Choose | Mail sent |
| --- | --- | --- |
| Layout in a mail app | **Preview email → Test in a mail app (.eml)** with an address ending in `.invalid` | None. Opening the file may load images. |
| Queue behavior | **Other recipient options → Select recipients → Review test recipients** with confirmed synthetic addresses, then approve and queue a rehearsal | None |
| Inbox appearance | **Review test email** and, only after checking the recipient, **Send one test email** | One real test attempt |
| Actual publication | Final send button with the recipient count or **Queue newsletter** | Authorizes real delivery |

## Connect a signup form

In YOOtheme, add **Newsletter Subscription** to a public page. Choose the **YT News mailing list** and verify that the email and required, initially unchecked consent fields map to the right controls. Save and check for **Newsletter form connected.** The separate **Contact + Newsletter** preset needs review under **Settings → Newsletter forms** in WordPress. Contact alone grants no subscription.

For an approved inbox test, open the published page while signed out. Request one subscription. In the message choose **Review subscription**, then **Confirm my subscription** within 48 hours. Check **Subscribers → All subscribers → Manage subscriber** for **Confirmed** on the intended list. Opening the link alone leaves consent pending. Imports also start unverified.

To customize the result, use **YOOtheme → Templates → New Template** and assign **YT News → Subscription confirmed** under **Page**. Include exactly one visible **YT News Subscription** element on every screen size. See [subscriber page designs](M05-alpha.128-subscription-pages.md) for the other assignments.

## Review recipients and delivery

1. In Easy mode, open **Preview email**. Under **Recipients**, choose up to ten active lists and select **Review and send**. YT News saves the mailing and the eligible selection automatically. A subscriber on several lists counts once. The site limit is 5,000 subscriber records, including blocked and unverified addresses. The mailing limit is 1,000 eligible people.
2. Verify the subject, effective sender and counts. **View subscribers** shows eligibility and exclusions. Choose **Back to review** and **Approve and continue**. In Advanced mode, use **Select recipients → Review subscribers → Save selection**, then **Review and send → Review saved selection**. Keep the page open while the checks run. Check the exact addresses and confirm only the intended recipients. **Back without sending** cancels delivery. For a first connected test, use only a confirmed address you control. **Send newsletter to one subscriber** sends a real message with personal unsubscribe links.
3. For an authorized group, confirm the recipient count and keep the page open through on-page delivery. For background delivery, choose **Send in the background or schedule for later**, verify the site time zone and confirm **Queue newsletter**. Wait for **Queued** before closing. WP-Cron can run late on quiet sites. Default site limits are 20 attempts per minute and 1,000 per hour.
4. Check **Reports → Newsletter deliveries**. **Accepted by mail service** confirms handoff only. For an uncertain result, pause remaining work and reconcile provider logs. Never repeat an uncertain attempt. A batch already in progress can finish after a pause.

## Manage requests and retention

Readers can unsubscribe from one list or all newsletters. The second choice also blocks the address site-wide. Respect withdrawals when importing or rebuilding a list.

Use **Manage subscriber → Privacy → Open privacy requests** and independently verify identity before approving an export, correction or erasure. Download the private JSON once and protect it. Corrections apply to unverified addresses and start a new record without consent. Erasure of a blocked address is permanent and retains a fingerprint to prevent re-import. Preserve the private key and honor retention holds.

Enable **Reports → Privacy journal** when prompted. In **Settings → Retention**, set review periods and choose **Review old records**. Saving periods deletes nothing. Optional hourly housekeeping clears expired codes and temporary records while retaining subscriber profiles and consent history.

## Back up and restore

Ask the host administrator to handle private files. A restore hold controls YT News processing. It does not create a backup or stop unrelated WordPress mail.

1. Before the hold, record delivery results privately, including uncertain attempts. Keep independent records of later attempts, withdrawals, blocks and erasures. Delivery reports may be unavailable while held.
2. Under **Tools → Maintenance → Backup and restore**, choose **Place restore hold** and verify that it is active. This stops new mailing attempts, disarms scheduled delivery and pauses confirmations. Visitors can still unsubscribe. If private storage is unavailable, arrange host-level isolation and a verified recovery procedure before relying on a backup.
3. Back up the database, files, configuration and matching private `rehearsal-v1.marker` in the `.ytnews-private-…` directory above the web root. Protect the matching suppression key, WordPress salts and any SMTP key separately. Releasing the hold replaces the marker on the host.
4. Before starting a restored copy, isolate it, block outbound traffic and set `YT_NEWS_RESTORE_HOLD` to `true` in a protected `wp-config.php` outside the restored data. Restore matching data and marker together. Verify the held backup in **Backup and restore**. A complete copy can look identical to the original.
5. Reconcile all attempts against independent records. Do not resend uncertain copies and reapply later withdrawals, blocks and erasures. **If the marker, keys or records are missing, keep the site isolated and the hold active.** A matching marker alone cannot establish what happened after the backup.
6. Only on an isolated, reconciled installation, remove the external override while the internal hold remains active. Complete both confirmations and choose **Release restore hold**. Check each paused mailing and any interruption separately. Automatic processing remains off. Never reset a queue to clear uncertainty.

## If something is missing

- **Empty list picker or unavailable form** — Check for an active list, a consent notice, a public contact page and enabled confirmations. Reopen YOOtheme, verify the mappings and save the connection again.
- **No confirmation email** — Check **Tools → Diagnostics**, **Settings → Email delivery**, the spam folder and mail logs. An already issued link is not resent automatically. Avoid repeated submissions.
- **Blocked or changed mailing** — Recheck public articles, images, consent and sender settings. Review a fresh selection if needed. Keep the original attempt history.
