# YT News

YT News is a GPLv3 WordPress newsletter plugin for YOOtheme Pro. Write a private newsletter, preview HTML and plain text, prepare subscriber lists and check delivery before a real send.

**1.0.0-rc.7** adds German, French, Spanish, European Portuguese and Brazilian Portuguese alongside English and Dutch. The dashboard follows your WordPress account. Choose the [reader language](docs/M06-operator-guide.md#choose-a-language) when you set up the list and the newsletter footer. Existing notices and drafts keep their saved text.

YT News opens the installed YOOtheme Pro builder for the newsletter body. Design the content as you would design a page. Website navigation, header and footer stay out. The newsletter retains its own sender information and unsubscribe links.

Use native elements, settings, presets and public dynamic post or page fields. In a Grid or List, open an item to map its fields. For a quick feed use **Newsletter posts → WordPress posts** on the parent element. Save your design to use it again, or insert a copy from the library.

**Preview email** shows the static version. Sliders become cards and videos become links. If a widget or source requires a website, the draft remains editable and the preview explains what to change. Check the [editor guide](docs/M06-operator-guide.md#design-a-newsletter) for access, media and email limits.

Easy mode keeps the shorter sending path from RC2. Choose your lists directly in the email preview and select **Review and send**. The mailing and its recipient selection are saved together. The test email is optional. Approval and final delivery confirmation remain separate decisions.

Back up the site, replace RC6 in place and reopen any group delivery confirmation screens. Keep existing lists, forms and drafts. Alpha cleanup and full reset stay disabled. See the [RC7 results](docs/M06-RC7.md), [operator guide](docs/M06-operator-guide.md) and [evidence ledger](docs/M06-evidence.md).

The optional [YT Forms 1.1.0-rc.2 candidate](https://github.com/hankimuye/Forms4YT/tree/yt-news-subscriptions) supports subscription requests. A connected form can automatically send a confirmation to an eligible visitor. Only an explicit confirmation grants consent. Installing YT News does not itself send an email. The existing Contact Form and Blank Form presets never enroll visitors.

Use the [setup wizard](docs/M05-alpha.122-first-newsletter.md), [save a newsletter layout](docs/M05-alpha.125-save-layout.md), [insert an article](docs/M05-alpha.124-builder-articles.md) or [design a subscription page](docs/M05-alpha.128-subscription-pages.md).

For a practice run with two to five people, use [Check a small group](docs/M04-alpha.109-small-group-checks.md) under **Advanced checks**. This sends no email.

Previous [newsletter delivery results](docs/M04-alpha.108-delivery-reports.md) remain available under **Reports → Newsletter deliveries** and on the saved mailing in both modes.

To change the [Easy or Advanced interface](docs/M04-alpha.107-interface-mode.md), open **Settings → Interface**. Select a mode and choose **Save changes**. The mode beside YT News links back to this setting. Each WordPress account starts in Easy. The interface and Help are available in English and Dutch.

**Easy** offers [Review and send](#review-and-send) and the familiar **Newsletters → Saved mailings** path. In **Advanced**, use **Campaigns → Open campaign** to reach the same saved copy. Instructions below use Easy mode unless indicated.

Both modes support the same delivery choices. Each saved mailing can go to one subscriber or one group of up to 1,000. You can send from the open page or confirm background delivery.

| Tab | What you can do |
| --- | --- |
| Dashboard | See private draft, subscriber record and active mailing list counts. |
| Newsletters | Open **Drafts**, start a **New newsletter** in YOOtheme or reopen **Saved mailings**. |
| Campaigns (Advanced) | Choose a draft and delivery method, name a saved copy, select recipients and review individual checks. |
| Subscribers | Manage addresses, consent, imports and privacy requests. |
| Mailing lists | Create and manage lists. |
| Reports | Review real newsletter attempts, email tests, rehearsal results, consent activity and the privacy journal. |
| Settings | Choose **Interface** for your account. Administrators can manage email delivery, contact and retention where authorized. |
| Tools | Check installation, backup and access under **Maintenance**. Review diagnostics or run consent checks. |
| Help | Find a question, expand the answer and follow the steps. |

On a new installation open **Tools → Maintenance → Installation details**. On an existing site replace the plugin in place. An administrator’s first review sets up the necessary approval and delivery storage when they choose **Continue to confirmation** or **Review group delivery**.

## Prepare addresses without sending

1. Open **Newsletters → Drafts → Preview email → Email settings**. Save a sender name, sender email, reply address and footer contact. Use three real addresses you control, or use the same one in every field. For a fictional sender, leave all three addresses ending in `.invalid`. The [downloadable test](docs/M04-alpha.90-reviewed-download.md) shows the effective sender and preserves real reply and contact details.
2. Open **Subscribers → All subscribers**. Add an address you have permission to store. The subscriber opens at **Overview**. Pick a list and choose **Add to list (pending consent)**. Use **Address type** to find real or test addresses.
3. For a CSV, use **Subscribers → Consent & Import**. Check the list, notice, addresses and labels before confirming. Importing creates only new unverified records. The **Privacy** tab provides verified requests for export, correction and erasure.

Use only approved inboxes for connected testing. Only `.invalid` addresses qualify for consent simulations and rehearsals. Adding or importing a record sends nothing. See [saved sender details and subscriber records](docs/M04-alpha.91-sender-subscribers.md).

## Confirm one requested subscription

1. Check the notice saved with your list and review **Settings → Contact**. Keep the usual mail plugin enabled. The site needs HTTPS and a published contact page.
2. Open **Subscribers → All subscribers → Manage subscriber**. Add the requested list if necessary. Under **Confirm a subscription**, choose **Set up confirmations** if prompted.
3. Enter the sender name and email address. Choose **Review confirmation email**. Check the recipient, effective sender, delivery method and notice. You can cancel here without sending.
4. Only for a person who requested that subscription, check the approval box and choose **Send confirmation email**. This sends a real message. The mail service accepting it leaves the subscription pending.
5. The recipient follows **Review subscription**, reads the notice and chooses **Confirm my subscription**. Reopen the record to see **Confirmed** beside that list. Verification applies to that list and notice version only.

A confirmation link works once for up to 48 hours. A new request replaces the old link. Wait 15 minutes per list and observe the three-request limit per mailbox in 24 hours. Never share the link. A mail plugin or provider may retain the message.

## Unsubscribe from a list or all newsletters

Use a disposable address you control. Open **Unsubscribe from this list or all newsletters** in the confirmation email or on the page shown after confirming. Opening the link changes nothing. No WordPress account is needed.

- **Unsubscribe from this list** leaves other subscriptions unchanged.
- **Unsubscribe from all newsletters** ends subscriptions and pending requests across the site and blocks this address.

Neither action can be undone in this build. The unsubscribe link stays useful after the confirmation link expires. No follow-up email goes out.

If someone already confirmed in Alpha 92 or has lost the email, verify their request. As an administrator, open **Subscribers → All subscribers → Manage subscriber → Overview**. Choose **Unsubscribe options** beside the list, then select only the option requested. Reopen the profile to check the status. The [Alpha 93 walkthrough](docs/M04-alpha.93-unsubscribe.md) explains how to test both choices.

## Review and send

**Use a confirmed subscription you control for your first run.** An administrator needs real sender, reply and footer contact addresses, a published page under **Settings → Contact**, and a working mail setup. Keep your usual WordPress mail plugin enabled.

1. In **Newsletters → Drafts → Preview email**, check the subject and message. Under **Recipients**, choose up to ten lists and select **Review and send**. This saves a private copy and selects the eligible subscribers. Each reader counts once. You can still send yourself a sample from the preview.
2. Check the sender, reply address, lists and count. **View subscribers** explains exclusions. Use **Back to review** to return. Check the message under **Preview email** if needed. Choose **Approve and continue**. YT News checks the content, consent and unsubscribe links. Keep the page open. Nothing has been sent yet.
3. Review the exact addresses. Tick the confirmation box and choose the send button for that audience, or choose **Back without sending**. For an eligible group, you can also [queue or schedule delivery](#send-in-the-background-or-schedule-for-later). **Reports → Newsletter deliveries** records the outcome.

To send to a single person from a larger selection, expand **Choose one subscriber**, enter the address, tick the approval box if prompted and select **Continue to confirmation**. Sending to that one subscriber closes this mailing. To send to the entire selection in Advanced mode, use **Review saved selection**.

A mailing can include up to 1,000 distinct subscribers. YT News counts overlapping list memberships once and never truncates the selection. To choose a different order or a subset, follow the steps below.

Checks and delivery share the site allowance. At the default 20 attempts per minute and 1,000 per hour, allow about an hour for checks and another hour for delivery to 1,000 people. Confirm within ten minutes after checks finish. When sending from the open page to groups over 100, automatic delivery can continue for up to two hours from review, provided each new batch starts within ten minutes of the previous one finishing. If the page closes or delivery pauses, reopen the mailing and review the remaining addresses.

### Send in the background or schedule for later

Keep the page open through the initial checks. On a new mailing’s private confirmation page expand **Send in the background or schedule for later**. Choose the next WordPress batch or enter a future time in the site time zone. Check the addresses, tick the separate authorization box and choose **Queue newsletter**. This permits real delivery. Once the status is **Queued** you can close the page.

Reopen the mailing to see results, pause or permanently cancel the remaining copies. Only the original sender can resume. A copy already in progress can finish. WordPress checks up to 20 recipients per scheduled run. A quiet site may run late. A delay over 24 hours pauses delivery for review. An uncertain outcome stops the mailing for investigation. Check the mail log before taking further action.

### Send to a small group from the open page

1. After saving a selection with at least two confirmed subscribers, open **Review and send → Send to a small group**.
2. Enter 2 to 1,000 different addresses from that selection in the order you want to send, one per line. Approve the version if prompted. Choose **Review group delivery**. YT News checks the whole selection without sending email.
3. Check the subject, sender, reply address and each selected address. Choose **Back without sending** to cancel. To send real copies, tick the confirmation box and choose the button showing the number of subscribers.
4. With more than five recipients left, keep the page open. The accepted count updates after each batch of up to five. A short wait for a site limit can finish automatically. Without JavaScript, confirm each batch separately.
5. **Pause delivery** prevents the next batch from starting. Closing the tab has the same effect. The current batch can finish. Open the mailing to check the results. The original administrator can choose **Review remaining recipients** to confirm the unsent copies.

The first attempt fixes the group for this mailing. You cannot add another subscriber or start a second group. See [delivery safeguards and recovery](docs/M04-alpha.112-group-progress.md#when-delivery-pauses).

### Review and save newsletter subscribers manually

1. Open **Newsletters → Drafts → Preview email**. In Easy mode expand **Other recipient options**. Choose **Select recipients**. Choose up to ten active lists with published notices.
2. Choose **Review subscribers**. The private page shows eligible and excluded subscribers. A person confirmed on two selected lists counts once. You can still see the reason for each list.
3. Use **Eligible** or **Excluded** to filter the results. Choose **Change lists** to revise the selection. If more than 1,000 people qualify, choose fewer lists. Refresh the review to see current confirmations and withdrawals.
4. Choose **Save selection** to keep everyone eligible across all pages. YT News checks again before saving. If someone joins or leaves before the save, review the new selection first.
5. Open **Newsletters → Saved mailings → Open mailing**. Choose an entry under **Saved subscriber selections** to check current permissions. **Check again** refreshes this comparison. An unsubscribe affects eligibility immediately, and a later signup stays outside the saved selection.
6. If anything changes, choose **Review current subscribers** and save a new selection. The original stays separate. Neither selection can enter the rehearsal queue.

The review requires access to prepare mailings, manage subscribers and review consent. Saving stores subscriber references and evidence of consent. It saves no email address in the selection and sends nothing. Confirmations made in Alpha 92 or 93 can become unverifiable after a list rename. See the [walkthrough and compatibility notes](docs/M04-alpha.94-subscriber-review.md).

## Check a newsletter delivery

An administrator can open **Reports → Newsletter deliveries**. The three most recent attempts appear first. **Earlier attempts** expands the rest of the ten most recent attempts. **Open mailing** or **Open campaign** returns to the original result. Older results remain available in **Saved mailings** or **Campaigns**. Use **View newsletter deliveries** to get back to Reports.

For groups larger than five, choose **Show individual results** below the accepted count. Results are numbered in the order you entered the addresses. Open the mailing and choose **View recipients and results** to see the addresses privately while the approval is current.

**Accepted by mail service** means the service accepted the message for processing. Inbox arrival is unconfirmed. For an uncertain outcome, check the mail log before taking further action. Looking at a result never repeats the attempt. Test emails and rehearsals have separate reports.

## Advanced checks

The controls below are optional. Expand **Advanced checks** to inspect a previous record or investigate a problem. For an approval without automatic preparation, use **Advanced checks** on the review page. Readers with delegated review access retain their existing controls.

### Check a small group

1. Save a selection that includes at least two confirmed subscribers. As an administrator, expand **Advanced checks** on **Review and send**. Set up approvals if prompted. Review the message, sender and selection, tick the approval box and choose **Approve newsletter**. You can skip this step for an already approved mailing.
2. Open the approved copy in **Newsletters → Saved mailings** or **Campaigns**. Under **Advanced checks → Check a small group**, enter two to five different addresses from that selection, one per line.
3. Choose **Review group**. Check the subject, addresses and **Already checked** labels. Choose **Check group** to run the local simulation. No email is sent. Initial setup prepares the full selection and leaves everyone outside this group waiting.
4. For large selections, YT News may pause after preparing the queue or completing a subscriber. Choose **Continue group check** to resume. If you reach the site limit, wait until the time shown. If the page closes or the review expires, enter the same addresses again. Completed checks carry over to other groups and the usual workflow. An uncertain result blocks another group check. See [interrupted checks](#simulate-a-batch-manually).

### Check individual emails

1. Open a newsletter you [approved](docs/M04-alpha.96-newsletter-approval.md) under **Newsletters → Saved mailings → Open mailing**. Approvals from Alpha 96 still work. No new setup is needed.
2. Choose **Check individual emails**. The check compares your approval with current permissions and mail settings before and after preparing the messages. You can leave WP Mail SMTP active.
3. Check the email and link totals. If 20 readers are on one selected list and five of them also belong to a second selected list, you should see 20 emails and 40 personal unsubscribe links. Both versions use the same two links per reader.
4. The preview keeps its links inactive. In a prepared email, the first link opens a review of the lists that qualified this reader. The second offers to stop all newsletters on the site. Either action requires a separate confirmation.

This check runs only when requested. It saves no personalised files or links, schedules no work and contacts no mail server. The result is temporary. Reopen the mailing or repeat the check whenever needed. If the approval is out of date, prepare a new copy from the draft preview.

### Prepare the delivery queue

1. Open a currently approved newsletter under **Newsletters → Saved mailings → Open mailing**. The first time, an administrator chooses **Set up delivery queue**. This creates one site-wide table without adding recipients.
2. Choose **Prepare delivery queue**. This includes the [individual email checks](docs/M04-alpha.97-individual-emails.md). When the checks pass, YT News saves one held entry per approved reader. Repeating the request cannot add a second job for the same reader.
3. Choose **Check queue** whenever you want to review the waiting readers without starting a batch. Anyone who leaves one list may still qualify through another list in the original selection. New subscribers stay outside this queue.

The [queue walkthrough](docs/M04-alpha.98-delivery-queue.md) covers setup and consent changes. Previously prepared queues keep their recorded state.

### Simulate a whole newsletter

1. Open **Newsletters → Saved mailings → Open mailing**. In **Delivery queue**, choose **Start automatic simulation**. An administrator can start one prepared mailing at a time. You can close the page.
2. WP-Cron checks up to 20 waiting readers per minute, subject to the [shared sending limits](docs/M04-alpha.102-sending-limits.md). Quiet sites may run later. A delayed check processes at most one batch. No newsletter goes out.
3. Return to **Saved mailings → View progress**. Choose **Refresh progress** to see updated counts. The simulation ends when the queue is complete.
4. To stop or switch to manual checks, choose **Pause automatic simulation** on the list or in the queue. Let the current batch finish. **Resume automatic simulation** continues with the remaining readers. For a missing schedule or interrupted attempt, see [recovery](docs/M04-alpha.103-automatic-simulation.md#if-progress-stops).

### Simulate a batch manually

YT News allows 20 attempts in the previous 60 seconds and 1,000 in the previous hour by default. All saved mailings share this allowance with one-time test emails and subscription confirmations. If one test used a slot ten seconds ago, the next simulation can process up to 19 eligible readers until that slot opens again. The upgrade preserves usage recorded since Alpha 102.

1. Open **Newsletters → Saved mailings → Open mailing** and look under **Delivery queue**. You need permission to operate delivery in addition to the permissions for newsletter approval.
2. Choose **Simulate next batch**. This checks up to 20 waiting readers and privately builds both email formats for each reader who still qualifies. It makes no contact with the mail service.
3. Check the totals. **Held** counts readers who are waiting. **Simulated** counts successful local checks. **Skipped** counts readers who no longer qualified.
4. If the connection drops, reopen the mailing. Wait for any active batch to finish and check the totals again. **Uncertain** means the attempt was saved and its result is missing. **Close without retry** permanently moves these readers to **Closed** for this mailing. It leaves all other readers alone.
5. If the site limit has been reached, wait until the time shown and choose **Refresh availability**. Refreshing leaves the queue unchanged. Choose **Simulate next batch** again for the remaining readers. You are finished when **Queue complete** appears. Reusing an old form cannot start another group.

The [attempt history](docs/M04-alpha.100-attempt-recovery.md) stores no email copy, address or unsubscribe link. Manual simulation schedules no work. Queues prepared in Alphas 98 through 104 need no migration. Earlier results stay in the totals. The automatic rehearsal setting applies only to the separate rehearsal workflow below.

### Check delivery readiness

1. Open **Newsletters → Saved mailings → Open mailing**. Choose **Check delivery readiness** on an approved newsletter. You need permission to run batches.
2. Read the seven checks. They cover the approval, current consent, content and sender, both email formats and private links, simulation history, automatic activity and available sending slots. You can run this check before finishing the simulation to see what remains.
3. Follow the instructions beside any issue. If the simulation just used the last available slot, wait until the time shown. Leave completed readers alone. Run the check again.
4. **Local checks passed** means all seven checks passed at that moment. No email is sent, no slots are used and no permission to send is granted. Use a [separate test email](#test-a-saved-mailing) to check inbox delivery.

Opening the report link again within ten minutes checks the current state. Once the link expires, reopen the mailing and choose **Check delivery readiness**. See [how to read each result](docs/M04-alpha.104-delivery-readiness.md#how-to-read-the-report).

## From a draft to a rehearsal

1. Open **YT News → Newsletters → Drafts** and choose **Preview email**. Check the last saved revision, subject and message. An administrator can send a one-time test to a personal inbox.
2. In Easy mode, expand **Other recipient options**. Choose **Select recipients**. On first use, an administrator may see **Set up and select recipients**. This saves the reviewed version with the displayed mail method. Nothing is sent.
3. Choose up to ten mailing lists and select **Review test recipients**. Check the unique count and exclusions, then choose **Save recipients**. Only eligible fictional test addresses can qualify.
4. In [**Rehearse**](docs/M04-alpha.85-rehearse.md), choose **Set up and review rehearsal** on first use or **Review rehearsal** once configured. Check the saved content, recipient count, method and time. Approval and queuing are separate actions. See [Try a rehearsal](#try-a-rehearsal) for the steps.

Return through **Newsletters → Saved mailings → Open mailing**. Open **Previous selections** for an undecided mailing. Approved rehearsals reopen at the queue. Approved newsletters reopen at the receipt. To include later edits, start from the updated newsletter preview. Rehearsals never send a newsletter.

## Check a recent email test

As an administrator, open [**YT News → Reports → Recent email tests → View test history**](docs/M04-alpha.88-email-results.md). The newest test appears first. Start times use the WordPress site time zone. You can also open the report from **Settings → Email delivery**.

**Accepted** means the mail service took the message for processing. Check the inbox to confirm delivery. If a result is **Uncertain**, check the mailbox and logs before starting another test. **Local checks** prepare samples without sending. Downloads and confirmation simulations use test slots but have no email result.

## Read rehearsal results

Open [**YT News → Reports → Rehearsal results**](docs/M04-alpha.86-rehearsal-reports.md). Choose **View report** for a queued mailing, or use the same link in its rehearsal queue. Each test recipient counts once, even after several attempts. A recipient who no longer qualifies when checked again appears under **Excluded**. Times are in UTC.

**Open rehearsal** returns to the matching queue. **All rehearsals** returns to the most recently queued mailings. Reports show totals without subscriber addresses. Reading a report leaves the queue unchanged. You need permission to view activity, prepare mailings and control rehearsals.

## Download the reviewed test without sending

On **Review test email**, choose **Download test email (.eml)** below the [HTML and plain text preview](docs/M04-alpha.89-test-review.md). Both formats and the sender selected by your mail setup are included. Keep the file private because it contains email addresses. Your mail app may load images. Article links work and unsubscribe links stay inactive.

Leave the approval box unchecked and choose **Cancel** to return without sending. The first download uses one shared test slot. Repeating it on that review uses no extra slot. Sending needs its own approval and another slot.

## Test a saved mailing

Before approving your newsletter, open **Newsletters → Saved mailings → Open mailing → Send a test of this mailing**. Enter one address and choose **Review test email**. Check the mailing reference, sender, recipient and subject. Use **HTML** and **Plain text** to check the saved copy. To send a copy, select the approval box and choose **Send one test email**. The saved mailing keeps its original content and mail method, even if the draft or site default changes. Images are checked again. The test leaves the audience, schedule and queue alone.

## Preview a newsletter or check delivery

Save your changes in YOOtheme. Open **Newsletters → Drafts → Preview email → Send a test of this draft**. Enter one address you control, choose **Review test email** and check the revision, subject, sender and method. Switch between **HTML** and **Plain text** to check the message. The review replaces images with descriptions and disables links. **Cancel** returns to the draft without sending. To send a test, select the approval box and choose **Send one test email**. If the draft uses .invalid addresses, the temporary sender also handles replies and appears in the footer. A real sender profile keeps its own reply address and footer contact even if the mail plugin changes the sender. The saved draft stays unchanged.

For an offline check, **Test in a mail app (.eml)** downloads HTML and plain text in one private file. Confirming a subscription and sending a newsletter each require their own review. Use fictional subscribers and addresses ending in `.invalid` for local tests.

In **YT News → Settings → Email delivery**, check [**Saved default**](docs/M04-alpha.87-mail-status.md). **Test form available** means you can open a review for one mailbox. **Test unavailable** includes a reason. The other method has its own status. Opening it leaves your saved choice in place.

Keep **WordPress mail** selected to use your existing mail setup. Leave SMTP and logging plugins enabled. A compatible SMTP plugin can configure the standard WordPress mailer without a second copy of its login. Choose **Dedicated SMTP** only for an independent connection.

For a separate test of the garden sample, expand the one-time test in Settings, enter a sender and one mailbox you control, then choose **Review test email**. Check the effective sender, delivery method and recipient. The approval checkbox and **Send one test email** are required for an attempt. A site mail logger may store the recipient and message. See [plugin compatibility and verification](docs/M04-alpha.79-mail-plugins.md) for the tested combinations and limits.

With WordPress mail selected in **YT News → Settings → Email delivery**, expand **Offline checks and sample downloads** and find **Preview a WordPress email**. Enter a sender name, sender email and one recipient, then choose **Download preview (.eml)**. This [private sample](docs/M04-alpha.76-wordpress-preview.md) accepts your own addresses for the file only. The sender email also appears as the reply and contact address. Reload Settings to change the details after a download.

Repeating a [Settings test](docs/M04-alpha.75-settings-test.md) reuses the saved result and consumes one test slot in total. If the result is uncertain, YT News leaves the request alone. You can still download the same private email again.

The [confirmation email tests](docs/M04-alpha.74-confirmation.md) check both WordPress mail and dedicated SMTP. Each message contains the same private review link as the download. Opening the link leaves the subscription pending until the visitor chooses to confirm.

To check a prepared mailing, open **YT News → Newsletters → Saved mailings → Open mailing → Download preview (.eml)**. Choose **Download test email (.eml)** to [open the saved message in your mail app](docs/M04-alpha.70-campaign-test.md). The file uses the mailing’s original content and delivery method. No audience selection is needed.

In **YT News → Settings → Email delivery**, choose the default for new mailings. Existing mailings keep their own choice. WordPress mail needs no SMTP key. See [dedicated SMTP settings](docs/M04-alpha.78-mail-routes.md) for the separate login.

Save the method, expand **Offline checks and sample downloads**, leave `preview@example.invalid` in the recipient field and choose **Run local test**. The [local test](docs/M04-alpha.69-local-test.md) checks a sample in HTML and plain text without contacting a mail server. No mailing is required.

[WordPress mail](docs/M04-alpha.66-wordpress-mail.md) and [dedicated SMTP](docs/M04-alpha.67-smtp.md) have each been tested in isolation. **Preview email → Test in a mail app** still downloads a private `.eml` file.

The [WordPress mail checks](docs/M04-alpha.73-wordpress-mail.md) compare the active mail plugins and their effective settings across requests. A changed setup requires a fresh capture. A late reply after handoff leaves the result uncertain, so YT News does not repeat the attempt.

The [SMTP timing checks](docs/M04-alpha.71-smtp-timeout.md) cover one 10-second limit across the entire attempt. If the server receives a message but its final reply is missing or incomplete, the outcome stays uncertain. YT News does not resend it.

The [SMTP server checks](docs/M04-alpha.72-smtp-server.md) use a temporary login saved through WordPress and a local mail server. The adapter checks every address returned by the simulated lookup and connects to one approved address. It still verifies the original server name. Saving settings and previewing a message never make a connection.

YT News supports **5,000 subscribers per site** and **1,000 unique eligible recipients per mailing**. Select up to ten active lists. Someone who qualifies on three lists gets one place. Suppressed and unverified addresses still occupy subscriber records. Erased addresses do not. If more than 1,000 people qualify, choose fewer lists and review again.

See the [subscriber and mailing limits](docs/M03-alpha.62-limits.md) for examples and test coverage.

Manual and automatic rehearsals work on a fresh site without a writable folder above the web root. An administrator can enable automatic batches in WordPress. See the [M03 completion review](docs/M03-completion-review.md).

## Optional backup protection

Under **YT News → Tools → Maintenance → Backup and restore**, choose **Place restore hold** before copying the database. Keep the matching private marker with the protected backup, separate from the public site. The hold blocks mailing runs, subscription confirmations, confirmation rehearsals and test email downloads. Unsubscribe actions remain available.

The [restore procedure](docs/M03-alpha.64-restore.md) explains how to keep a restored copy isolated and verify the recorded attempts and withdrawals. Releasing the hold leaves automatic processing off. The backup hold needs private storage above the web root. If a site already has a backup marker, keep it in place. The separate key used to protect erased addresses also needs private storage.

## Queue a test confirmation

In **YT News → Subscribers**, choose **Consent** for a test address. Select the agreement checkbox for one list, then **Queue test confirmation**. Save the private link from that page if you plan to confirm later. The queue keeps no copy of it.

Choose **Simulate confirmation now** on the same screen, or let automatic rehearsals process it. Each automatic pass checks up to five queued confirmations before mailings. A simulation leaves the request pending. Only the visitor can confirm it through the original link. See the [walkthrough and test results](docs/M03-alpha.63-confirmation-queue.md).

## Review an interrupted rehearsal

If an earlier rehearsal left the site on hold, open **YT News → Newsletters → Saved mailings → Rehearsal queue**. Choose **Refresh status** when the waiting period ends and review the affected attempt. After verifying the history, tick the confirmation box and choose **Release site hold**. A recipient whose attempt never started can return to pending. A started attempt without a result stays uncertain. Use **Resume rehearsal** separately for remaining work. See the [recovery guide](docs/M03-alpha.58-interruption-recovery.md) for background on interrupted attempts.

## Check a confirmation email

In **YT News → Subscribers**, open a synthetic subscriber and choose **Consent**. For a pending list with a current notice, tick the agreement box and choose **Create test confirmation link**. Choose **Download confirmation email (.eml)** on that same page within 15 minutes. The message follows the language of the saved notice.

Keep the file private. Both versions of the message contain the original working test link. Opening the file or reviewing the request leaves it pending. Only an explicit confirmation on the visitor page can grant test consent. The link expires after 48 hours and can become invalid sooner.

## Check a newsletter in a mail app

Open **YT News → Newsletters → Preview email → Test in a mail app (.eml)**. Keep the fictional address or choose one ending in `@example.invalid`. Choose **Download test email (.eml)** and open the file in a mail app. The message uses your saved subject, sender, reply address and both versions of the email. No mailing or test subscriber is needed.

The file is private. Article links can open websites and a mail app can load images. Unsubscribe links are inactive. Reopen the preview if you change the draft, picture or test address, or if the test form is over 15 minutes old.

## Rename a newsletter or mailing

Open **YT News → Newsletters** or **YT News → Newsletters → Saved mailings**. Use the reference and revision to distinguish identical titles. Choose **Rename** next to the name, enter its internal name and choose **Save name**. You can also rename a mailing while reviewing it.

Readers see the email subject. To edit it on a newsletter, use **Preview email → Email settings**. A prepared mailing keeps the exact subject, content and audience it had before renaming.

## Try a rehearsal

1. Back up the database, site files and private keys. Use a separate single-site WordPress 7.0 installation with HTTPS and YOOtheme Pro 5.0.59. The theme is supplied separately by its license holder.
2. Install the plugin ZIP containing the `yt-news/` folder or replace the previous build in place. Keep existing records. See the [setup notes](yt-news/readme.txt).
3. Open **Newsletters → Drafts → Preview email**. In Easy mode expand **Other recipient options**. Choose **Select recipients**.
4. Choose a list with a published notice and at least one test subscriber with confirmed local consent or reviewed legacy evidence. Choose **Review test recipients**, check the totals and select **Save recipients**.
5. On first use choose **Set up and review rehearsal** and use **Change rehearsal time** for a future rehearsal. On later runs leave the time blank for immediate approval or choose a future time and select **Review rehearsal**. Check the message, sender, warnings, recipients, mail method and time, tick the box and choose **Approve rehearsal**.
6. Choose **Set up and queue rehearsal** the first time or **Queue rehearsal** once configured. At the approved time choose **Simulate next batch**. The number shown on the button is the maximum that click can check, even if you leave the page open. Refresh before using a run button from an earlier plugin version.
7. Review the pending, simulated, excluded and cancelled counts. The site shares a rolling limit of 20 simulations per minute and 1,000 per hour. When the limit is reached, refresh at the indicated UTC time. Pause keeps the remaining work. Stop cancels it permanently.

After queue setup, users with mailing control see the queue status and remaining count under **YT News → Newsletters → Saved mailings**. Use **Older mailings** to reach earlier work. **Rehearsal queue** opens that mailing’s totals and controls. **Back to saved mailings** takes you to the original row, including after a rename, audience review or queue action. The automatic section reports site-wide totals for the last check, including any exclusions.

### Automatic rehearsals

After queue setup, **Turn on automatic rehearsals** enables one recurring WP-Cron event for the site. Each check scans up to 20 mailing histories and shares up to 20 recipient checks among due mailings. For example, two large due mailings can each use ten places in the same minute. Only explicitly queued mailings participate. Manual operation stays available and shares the site's limits. Deactivation disarms automatic processing.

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
- [Delivery readiness](docs/M04-alpha.104-delivery-readiness.md)
- [Review and send](docs/M04-alpha.106-review-and-send.md)
- [Delivery to one subscriber](docs/M04-alpha.105-single-subscriber.md)
- [Easy and Advanced modes](docs/M04-alpha.107-interface-mode.md)
- [Newsletter delivery reports](docs/M04-alpha.108-delivery-reports.md)
- [Small group checks](docs/M04-alpha.109-small-group-checks.md)
- [Delivery to a small group](docs/M04-alpha.110-group-delivery.md)
- [Delivery in batches](docs/M04-alpha.111-group-batches.md)
- [One confirmation for group delivery](docs/M04-alpha.112-group-progress.md)
- [Review saved selection](docs/M04-alpha.113-saved-selection.md)
- [Delivery to 100 subscribers](docs/M04-alpha.114-larger-groups.md)
- [Delivery to 1,000 subscribers](docs/M04-alpha.115-thousand-recipients.md)
- [Background sending, scheduling and recovery](docs/M04-alpha.116-background-delivery.md)
- [Subscription requests and administrator review](docs/M05-alpha.117-forms.md)
- [Isolated test instructions](tests/editor/README.md)
- [GPL v3 licence](LICENSE)

Connected testing of RC7, live scheduling checks and external SMTP qualification remain open. Follow the [staging guide](docs/M05-staging-acceptance.md) for a controlled test.
