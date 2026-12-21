# YT News

YT News is a GPLv3 WordPress newsletter plugin for YOOtheme Pro. This development branch supports private newsletter drafts, HTML and plain-text previews, synthetic subscriber and consent records, and campaign rehearsals.

**0.1.0-alpha.83** lets an administrator [send one test of a saved campaign](docs/M04-alpha.83-campaign-test.md) to a mailbox they control. The [Help tab](docs/M04-alpha.81-help.md) explains both the one-time email and offline download in English and Dutch.

| Tab | What you can do |
| --- | --- |
| Dashboard | See private draft, subscriber record and active mailing list counts. |
| Newsletters | Open **Drafts**, start a **New newsletter** in YOOtheme or prepare **Campaigns**. |
| Subscribers | Manage addresses, consent, imports and privacy requests. |
| Mailing lists | Create and manage lists. |
| Reports | Review recorded test activity and the privacy journal. |
| Settings | Choose **Email delivery**, **Contact** or **Retention**. |
| Tools | Check installation, backup and access under **Maintenance**. Review diagnostics or run consent checks. |
| Help | Find a question, expand the answer and follow the steps. |

On a new installation open **Tools → Maintenance → Installation details**. On an existing site replace the plugin in place. No database update is needed.

## Test the saved campaign

Open **Newsletters → Campaigns → Review campaign draft → Send a test of this campaign**. Enter one address and choose **Review test email**. Check the campaign reference, sender, recipient and subject. To send a copy, select the approval box and choose **Send one test email**. The saved campaign keeps its original content and mail method, even if the draft or site default changes. Images are checked again. The test leaves the audience, schedule and queue alone.

## Preview a newsletter or check delivery

Save your changes in YOOtheme. Open **Newsletters → Drafts → Preview email → Send a test of this draft**. Enter one address you control, choose **Review test email** and check the revision, subject, sender, method and plain text. To proceed, select the approval box and choose **Send one test email**. The temporary sender also handles replies and appears in the footer. The saved draft stays unchanged.

For an offline check, **Test in a mail app (.eml)** downloads HTML and plain text in one private file. Subscriber delivery and subscription confirmations remain offline. Use fictional subscribers and addresses ending in `.invalid` for local tests.

In **YT News → Settings → Email delivery**, keep **WordPress mail** selected to use your existing mail setup. Leave SMTP and logging plugins enabled. A compatible SMTP plugin can configure the standard WordPress mailer without a second copy of its login. Choose **Dedicated SMTP** only for an independent connection.

For a separate test of the garden sample, expand the one-time test in Settings, enter a sender and one mailbox you control, then choose **Review test email**. Check the effective sender, delivery method and recipient. The approval checkbox and **Send one test email** are required for an attempt. A site mail logger may store the recipient and message. See [plugin compatibility and verification](docs/M04-alpha.79-mail-plugins.md) for the tested combinations and limits.

With WordPress mail selected in **YT News → Settings → Email delivery**, expand **Offline checks and sample downloads** and find **Preview a WordPress email**. Enter a sender name, sender email and one recipient, then choose **Download preview (.eml)**. This [private sample](docs/M04-alpha.76-wordpress-preview.md) accepts your own addresses for the file only. The sender email also appears as the reply and contact address. Reload Settings to change the details after a download.

Repeating a [Settings test](docs/M04-alpha.75-settings-test.md) reuses the saved result and consumes one test slot in total. If the result is uncertain, YT News leaves the request alone. You can still download the same private email again.

The [confirmation email tests](docs/M04-alpha.74-confirmation.md) check both WordPress mail and dedicated SMTP. Each message contains the same private review link as the download. Opening the link leaves the subscription pending until the visitor chooses to confirm.

To check a prepared campaign, open **YT News → Newsletters → Campaigns → Review campaign draft → Download campaign preview (.eml)**. Choose **Download test email (.eml)** to [open the saved message in your mail app](docs/M04-alpha.70-campaign-test.md). The file uses the campaign’s original content and delivery method. No audience selection is needed.

In **YT News → Settings → Email delivery**, choose the default for new campaigns. Existing campaigns keep their own choice. WordPress mail needs no SMTP key. See [dedicated SMTP settings](docs/M04-alpha.78-mail-routes.md) for the separate login.

Save the method, expand **Offline checks and sample downloads**, leave `preview@example.invalid` in the recipient field and choose **Run local test**. The [local test](docs/M04-alpha.69-local-test.md) checks a sample in HTML and plain text without contacting a mail server. No campaign is required.

[WordPress mail](docs/M04-alpha.66-wordpress-mail.md) and [dedicated SMTP](docs/M04-alpha.67-smtp.md) have each been tested in isolation. **Preview email → Test in a mail app** still downloads a private `.eml` file.

The [WordPress mail checks](docs/M04-alpha.73-wordpress-mail.md) compare the active mail plugins and their effective settings across requests. A changed setup requires a fresh capture. A late reply after handoff leaves the result uncertain, so YT News does not repeat the attempt.

The [SMTP timing checks](docs/M04-alpha.71-smtp-timeout.md) cover one 10-second limit across the entire attempt. If the server receives a message but its final reply is missing or incomplete, the outcome stays uncertain. YT News does not resend it.

The [SMTP server checks](docs/M04-alpha.72-smtp-server.md) use a temporary login saved through WordPress and a local mail server. The adapter checks every address returned by the simulated lookup and connects to one approved address. It still verifies the original server name. Saving settings and previewing a message never make a connection.

YT News supports **5,000 subscribers per site** and **1,000 unique eligible recipients per campaign**. Select up to ten active lists. Someone who qualifies on three lists gets one place. Suppressed and unverified addresses still occupy subscriber records. Erased addresses do not. If more than 1,000 people qualify, choose fewer lists and review again.

See the [subscriber and campaign limits](docs/M03-alpha.62-limits.md) for examples and test coverage.

Manual and automatic rehearsals work on a fresh site without a writable folder above the web root. An administrator can enable automatic batches in WordPress. See the [M03 completion review](docs/M03-completion-review.md).

## Optional backup protection

Under **YT News → Tools → Maintenance → Backup and restore**, choose **Place restore hold** before copying the database. Keep the matching private marker with the protected backup, separate from the public site. The hold blocks campaign runs, confirmation rehearsals and test email downloads. Unsubscribe actions remain available.

The [restore procedure](docs/M03-alpha.64-restore.md) explains how to keep a restored copy isolated and verify the recorded attempts and withdrawals. Releasing the hold leaves automatic processing off. The backup hold needs private storage above the web root. If a site already has a backup marker, keep it in place. The separate key used to protect erased addresses also needs private storage.

## Queue a test confirmation

In **YT News → Subscribers**, choose **Consent** for a test address. Select the agreement checkbox for one list, then **Queue test confirmation**. Save the private link from that page if you plan to confirm later. The queue keeps no copy of it.

Choose **Simulate confirmation now** on the same screen, or let automatic rehearsals process it. Each automatic pass checks up to five queued confirmations before campaigns. A simulation leaves the request pending. Only the visitor can confirm it through the original link. See the [walkthrough and test results](docs/M03-alpha.63-confirmation-queue.md).

## Rehearse an interruption

On an isolated site, open **YT News → Newsletters → Campaigns → Rehearsal queue** for an ordinary campaign that is ready to run. An administrator can expand **Optional interruption drill** and interrupt one test recipient before or after the attempt starts. This holds new attempts and test downloads across the entire site.

After two minutes select **Refresh status**, review the interruption, tick the confirmation box and choose **Release site hold**. A recipient whose attempt never started can return to pending. A started attempt without a result stays uncertain permanently. Use **Resume rehearsal** separately to continue any remaining work. See the [recovery guide](docs/M03-alpha.58-interruption-recovery.md) before testing or changing builds.

## Check a confirmation email

In **YT News → Subscribers**, open a synthetic subscriber and choose **Consent**. For a pending list with a current notice, tick the agreement box and choose **Create test confirmation link**. Choose **Download confirmation email (.eml)** on that same page within 15 minutes. The message follows the language of the saved notice.

Keep the file private. Both versions of the message contain the original working test link. Opening the file or reviewing the request leaves it pending. Only an explicit confirmation on the visitor page can grant test consent. The link expires after 48 hours and can become invalid sooner.

## Check a newsletter in a mail app

Open **YT News → Newsletters → Preview email → Test in a mail app (.eml)**. Keep the fictional address or choose one ending in `@example.invalid`. Choose **Download test email (.eml)** and open the file in a mail app. The message uses your saved subject, sender, reply address and both versions of the email. No campaign or test subscriber is needed.

The file is private. Article links can open websites and a mail app can load images. Unsubscribe links are inactive. Reopen the preview if you change the draft, picture or test address, or if the test form is over 15 minutes old.

## Rename a newsletter or campaign

Open **YT News → Newsletters** or **YT News → Newsletters → Campaigns**. Use the reference and revision to distinguish identical titles. Choose **Rename** under the item, enter its internal name and choose **Save name**. You can also rename a campaign while reviewing it.

Readers see the email subject. To edit it on a newsletter, use **Preview email → Email settings**. A prepared campaign keeps the exact subject, content and audience it had before renaming.

## Try a rehearsal

1. Back up the database, site files and private keys. Use a separate single-site WordPress 7.0 installation with HTTPS and YOOtheme Pro 5.0.59. The theme is supplied separately by its license holder.
2. Install the plugin ZIP containing the `yt-news/` folder or replace the previous build in place. Keep existing records. See the [setup notes](yt-news/readme.txt).
3. Save a newsletter, review its email output and create a private draft in **YT News → Newsletters → Campaigns**.
4. Choose a list with a published notice and at least one test subscriber with confirmed local consent or reviewed legacy evidence. Review the totals and save the audience.
5. Open the saved audience, initialize rehearsal approval storage once as an administrator, review the time and approve the rehearsal. Reopen the campaign to check the recorded decision.
6. Choose **Initialize rehearsal queue storage** once as an administrator and then **Queue the approved test audience**. At the approved time choose **Simulate next batch**. The number shown on the button is the maximum that click can check, even if you leave the page open. Refresh before using a run button from an earlier plugin version.
7. Review the pending, simulated, excluded and cancelled counts. The site shares a rolling limit of 20 simulations per minute and 1,000 per hour. When the limit is reached, refresh at the indicated UTC time. Pause keeps the remaining work. Stop cancels it permanently.

After queue setup, users with campaign control see the queue status and remaining count under **YT News → Newsletters → Campaigns**. Use **Older campaigns** to reach earlier work. **Rehearsal queue** opens that campaign’s totals and controls. **Back to campaigns** takes you to the original row, including after a rename, audience review or queue action. The automatic section reports site-wide totals for the last check, including any exclusions.

### Automatically rehearse or test failures

After queue setup, **Turn on automatic rehearsals** enables one recurring WP-Cron event for the site. Each check scans up to 20 campaign histories and shares up to 20 recipient checks among due campaigns. For example, two large due campaigns can each use ten places in the same minute. Only explicitly queued campaigns participate. Manual operation stays available and shares the site's limits. Deactivation disarms automatic processing.

For a new approved campaign, **Optional failure drill** lets an operator rehearse failures. Use five eligible test recipients to see the full pattern. Safe temporary failures wait five minutes, then another 30 minutes before a final attempt. An uncertain result is held and cannot be retried. Ordinary queues retain their original behavior.

## Project records

- [Implementation plan](docs/IP-01-implementation-plan-v1.0.md)
- [Private campaigns](docs/M03-alpha.47-campaign-preparation.md)
- [Audience selection and privacy](docs/M03-alpha.48-audience-verification.md)
- [Rehearsal approval and verification](docs/M03-alpha.49-rehearsal-approval.md)
- [Newsletter editor navigation](docs/M03-alpha.50-editor-navigation.md)
- [Manual rehearsal queue and verification](docs/M03-alpha.51-rehearsal-queue.md)
- [Automatic rehearsals, retries and verification](docs/M03-alpha.52-automatic-rehearsals.md)
- [Private newsletter and campaign names](docs/M03-alpha.53-private-names.md)
- [Shared rehearsal batches and campaign navigation](docs/M03-alpha.54-shared-rehearsals.md)
- [Manual batch limits, campaign navigation and scheduler recovery](docs/M03-alpha.55-rehearsal-controls.md)
- [Offline test email and verification](docs/M03-alpha.56-offline-test-email.md)
- [Offline confirmation email and verification](docs/M03-alpha.57-confirmation-email.md)
- [Interruption and recovery drill](docs/M03-alpha.58-interruption-recovery.md)
- [Queue performance and consent timing](docs/M03-alpha.59-worker-and-consent.md)
- [Audience and queue workload](docs/M03-alpha.60-audience-workload.md)
- [Subscriber and campaign limits](docs/M03-alpha.62-limits.md)
- [Queued test confirmations](docs/M03-alpha.63-confirmation-queue.md)
- [Backup and restore safeguards](docs/M03-alpha.64-restore.md)
- [Larger audiences in one campaign](docs/M03-alpha.61-single-campaign.md)
- [Isolated test instructions](tests/editor/README.md)
- [GPL v3 licence](LICENSE)

Subscriber delivery, external SMTP qualification and integration with the separate [Forms4YT project](https://github.com/hankimuye/Forms4YT) remain future work. Do not use the older M01 reset and recovery tools on campaign tables.
