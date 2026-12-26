=== YT News ===
Version: 0.1.0-alpha.131
Requires WordPress: 7.0
Requires PHP: 8.3
License: GPL-3.0-only

M05 · Optional YT Forms subscription requests
For controlled testing with WordPress 7.0 and YOOtheme Pro 5.0.59.
Install over Alpha 130. Previous delivery records and completed checks
carry over. Reopen any confirmation page left open during the upgrade.

== Backup and recovery review in Alpha 131 ==
The restore warning now identifies the pause on newsletter delivery.
Under Tools > Maintenance > Backup and restore, check the matching private
marker and review independent records of later delivery attempts,
withdrawals, erasures and blocks. A matching backup cannot show later
events. Keep processing on hold when records are missing. No database
migration or reset is required. The feature set remains frozen.

== Release preparation in Alpha 130 ==
The version shown in the dashboard and diagnostics follows the installed
plugin. Updated setup instructions cover the skippable wizard. Newsletter
previews and article reviews have more space for controls on small screens.

This alpha still includes the test cleanup and reset tools. Release builds
omit them, the separate developer consent exercise and test record download,
deliberate failure and interruption drills and offline test reset commands.
Ordinary test emails, rehearsals, existing recovery holds and privacy
requests remain available. Installing the update never starts a mailing.

== Article review in Alpha 129 ==
Save your draft and close the builder. In Preview email, choose Refresh
articles to compare the saved sections with the latest WordPress content.
Apply the changes only if you want to replace those whole sections,
including any edits to them. Other sections and saved mailings stay intact.
Review a new draft before preparing a replacement mailing.

Articles inserted from Alpha 129 onward are checked when preparing and
approving a mailing. Remove or replace sections with unavailable posts.
Refresh changed links before saving a new mailing. Older inserted sections
and ordinary links remain static. Check those destinations yourself.

== YOOtheme layout guidance and local images in Alpha 128 ==
A warning at the top of the YOOtheme preview explains how to fix an
incomplete subscription layout. Add one YT News Subscription element
and keep its column, row and section visible on all screen sizes.
The warning disappears when you resolve the layout problem. Visitors
see the built-in page until a suitable design is available.

Section backgrounds can use static JPG, PNG, GIF, WebP or AVIF images
from the local media library, /images or the parent theme. The visitor
page can use the original local image even when automatic AVIF and WebP
conversions are both enabled. Use web-sized files for backgrounds.

== Design subscription pages with YOOtheme in Alpha 127 ==
Open YOOtheme > Templates > New Template. Under Page, choose YT News
and the state you want to design. Start with Subscription confirmed.
Save, edit the layout and place one YT News Subscription element in a
visible column. Adjust the panel, heading, button and alignment settings.
Add sections, text, a local image, a link to your homepage or a grid of
articles. Save the template. Repeat for other states as needed.

The editor shows examples only. YT News supplies each real notice, action,
result and help link. These private pages use the local theme stylesheet
without the site header, footer or tracking scripts. Use simple layouts
with local images and links. Remote media, custom scripts, forms, embeds,
custom CSS and interactive widgets are outside this first version.
An unassigned or incompatible layout leaves the built-in page in place.
Disable the template to switch back. Existing email links still work.

== Automatic signup confirmation in Alpha 126 ==
Eligible signups on connected YT Forms now send one real confirmation
email immediately, using the site delivery method. Installing this build
sends nothing. It does not process a backlog or start a newsletter.
The default sender is the site title and wordpress@your-domain. A mail
plugin may enforce another sender. The recipient must still confirm.

To test an earlier signup that is waiting for review, submit the form
again with the same address. An intact, unexpired request with no previous
attempt can be used once. Already issued links are not resent automatically.
Check the subscriber record before any manual recovery.

== Save a newsletter design inside YOOtheme in Alpha 125 ==
In a private newsletter, choose Library > My Layouts > Save Layout.
Name the design and choose Save template. This creates an independent
template from the whole layout, including edits you have yet to save
in the draft. Save the draft separately to keep those changes there.

Inserted articles become fixed content. For a changing selection of
posts, save the header and footer, then add article groups through
YT News > Newsletters > My templates. Manage, rename or delete designs
there. Saving from the editor always creates a new template. It does
not overwrite an existing design or modify the website layout library.

== Articles and templates inside YOOtheme in Alpha 124 ==
In a private newsletter, edit a section and choose Insert an article.
Search by title or leave the box empty for recent posts. Choose the
fields to include and insert the story immediately below the section.
The linked headline stays editable, even when the post has no image.

Open Library > My Layouts to insert a copy of a newsletter template.
Choose Insert at the top or Insert at the bottom to keep existing
sections. Replace layout can discard the current design. Manage
existing templates in YT News > Newsletters.
Review the saved email before sending. No website layouts are changed.

== Newsletter templates and WordPress articles in Alpha 123 ==
In YT News > Newsletters, choose Save as template beside a saved draft.
The base design stays private. Add groups of recent posts or handpick
older articles, choose a position and the fields to show, then save.
In My templates, choose Use template, review the current matches and
open a new draft in YOOtheme. Each issue has its own editable copy.
A saved issue does not fetch newer posts when you reopen or send it.
Check that every story remains public and its link works before sending.
The website's shared layout library stays unchanged.

== First newsletter wizard in Alpha 122 ==
On a fresh installation, open YT News to start the guided setup. Prepare
the database, name a mailing list and review its consent notice, then
choose a public contact page or leave signups for later. Pick a layout
and open a private draft in YOOtheme. Setup sends no email.

Choose Skip setup at any step. Saved work stays in place. Use YT News >
Dashboard to resume. Existing installations can start the wizard from
the dashboard without going through it automatically on upgrade.

== Full reset for test sites in Alpha 121 ==
Back up the database first. Use YT News > Tools > Maintenance > Start
with a clean slate to review the totals. Only proceed on a site where
every YT News record is test data. Check the box, type RESET YT NEWS
and choose Delete all YT News test data. Installing the plugin, opening
the review and cancelling it leave the data intact.

The reset permanently deletes all lists and subscribers, including
consent and withdrawal history, suppression records, privacy requests,
drafts, templates, saved mailings and reports. An enabled privacy journal keeps
one new reset entry. Site settings, delivery credentials, request and
delivery limits, WordPress content and YT Forms remain in place.
Create new lists and reconnect any subscription forms after resetting.
Active holds and deliveries block the reset. Both cleanup options are
disabled automatically outside the alpha series.

== Selective test cleanup ==
Back up the database first. Sign in as an administrator over HTTPS.
Under YT News > Tools > Maintenance choose Review test data. Review
the choices and select only records you know were created for testing.
Only eligible fictional .invalid subscribers are preselected. Check
related saved mailings and drafts together. To discard an unused list,
archive it first. Confirm only when the selection is correct. Deletion
is permanent. Changes since the preview require another review.

The tool keeps active lists, real consent and delivery history, blocked
addresses, privacy records, settings, keys and rate limits. It records
the cleanup in the privacy journal. No email is sent. Set the constant
YT_NEWS_ALPHA_CLEANUP to false to turn it off early. Only alpha builds
register the button and action. This is separate from offline retirement.

== Mailing lists ==
Alpha 119 saves a new mailing list and its first consent notice together.
For an active list without a notice, choose Add consent notice in Mailing
lists. Check the suggested wording, controller name and language, then
choose Save changes. This keeps the list ID and existing subscribers.
No subscription is granted and no email is sent. Use Consent & Import
for later revisions to a published notice or to review earlier versions.

== Connect YT Forms ==
For controlled testing, use YT Forms 1.1.0-rc.2 with this build. YT Forms
1.0.0 and ordinary contact forms cannot enroll a visitor. Both plugins
still work independently.

1. In YT News > Mailing lists, enter the list title, review the consent
   notice and choose Create list. Set up confirmations under Subscribers
   and select a published help page in Settings > Contact. Use HTTPS and
   PHP Sodium. Reopen the YOOtheme builder to refresh the list choices.
2. In the YOOtheme Forms tab, add Newsletter Subscription or Contact +
   Newsletter. Select the list. Map a required email field and a separate
   unchecked newsletter checkbox. Only the subscription-only preset
   requires the checkbox. Use a new preset for each instance.
3. For Newsletter Subscription, select the list and save the published
   page in YOOtheme. For Contact + Newsletter, also review the contact
   recipient under WordPress Settings > Newsletter forms. A signup only
   takes place when the visitor checks the newsletter box.
4. Sign up once using an inbox you control. Open the confirmation email,
   choose Review subscription, then Confirm my subscription on the site.
   Check the subscriber record for Confirmed. The link lasts 48 hours.
5. You can disable the form under Settings > Newsletter forms. Existing
   consent and confirmation records stay in News.

Use published single pages or posts with a directly saved YOOtheme layout.
Global and dynamic template placements are outside this candidate. A mixed
contact submission can succeed independently of its optional signup.

== Background delivery and scheduling ==
Keep the page open while YT News checks the selection. On the private review
page you can send from the open page or authorize background delivery.

== Send in the background or schedule for later ==
1. Check the recipients and open Send in the background or schedule for later
   on the final confirmation page for a new mailing.
2. Choose the next WordPress batch or a future date and time in the site
   time zone. Avoid times that repeat or do not exist when clocks change.
3. Tick the separate authorization box and choose Queue newsletter. This
   permits real email. Once the mailing shows Queued you can close the page.
4. Open the saved mailing to see results, pause or cancel remaining copies.
   Only the original sender can resume. Cancelling is permanent. A copy
   already in progress may finish. Accepted copies cannot be recalled.

WordPress checks once a minute when its scheduler runs. Quiet sites can run
late. A delay over 24 hours pauses the mailing for review. Each run handles
up to 20 copies. YT News skips subscribers who no longer qualify. A temporary
SMTP refusal can be retried after five minutes and then after 30 minutes.
A permanent refusal ends that copy. An uncertain result stops the mailing.
Check the mail log before taking any further action. Acceptance by the
mail service does not confirm inbox delivery.

== Send from the open page ==
Keep the page open during delivery. Checks and sending share the site
allowance of 20 attempts per minute and 1,000 per hour by default. For a new
mailing to 1,000 people, allow about an hour for checks and another hour
for delivery. Confirm within ten minutes of the private review opening.
For groups over 100, automatic delivery can continue for up to two hours
from review while each batch follows within ten minutes of the last one.
If delivery pauses, review the remaining copies. Accepted copies are skipped.

== Use a saved selection ==
1. Choose Select recipients, pick the lists and choose Review subscribers.
   Save the selection and open Review and send. Check the subject, sender,
   reply address and newsletter. Tick the approval box if prompted.
2. For 1 to 1,000 subscribers, choose Review saved selection. YT News checks
   current consent and shows all addresses in alphabetical order on the
   private confirmation page. Each person appears once, even if they
   belong to several lists. The checks send no email.
3. Check the addresses and the number on the send button. Cancel with
   Back without sending or tick the final box and confirm delivery.

Choose up to 1,000 distinct eligible subscribers. Overlapping lists count
each person once. The plugin does not truncate a larger selection.

== Send to a small group from the open page ==
1. For a subset or a different order, open Review and send and expand
   Send to a small group in either interface.
2. Enter 2 to 1,000 different confirmed addresses from the selection, one
   per line, in the order you want to send. Approve the version if asked.
   Choose Review group delivery. Checks for the full selection send no mail.
3. Review the subject, sender, reply address and all selected recipients.
   Choose Back without sending to cancel. To send real copies, tick the
   box and choose the button showing how many subscribers will receive one.
4. For more than five remaining copies, keep the page open. YT News sends
   up to five at a time, checks consent before each email and shows the
   accepted count after each batch. The page waits automatically for
   short delays within the time limits described above.
5. Pause delivery or close the page to stop the next batch. The current
   batch can still finish. Reopen the mailing to check individual results.
   The original sender can choose Review remaining recipients and confirm
   the copies that are still waiting. Anyone already accepted is skipped.

If JavaScript is unavailable, review and confirm each batch separately.
A group with five or fewer copies left uses the single-batch form.

Each copy has personal unsubscribe links. The first attempt fixes the
group for that mailing. You can also send to one subscriber instead.
You cannot combine these choices or send again to an attempted address
on the same mailing. A failed or uncertain attempt stops the group.
Check the mail log. Acceptance alone does not confirm inbox delivery.
The current real delivery limit is 1,000 per mailing.

== Check a small group ==
As an administrator, select at least two confirmed subscribers. Under
Review and send, expand Advanced checks and choose Approve newsletter.
If prompted, set up newsletter approvals first. Open the approved copy
under Newsletters > Saved mailings in Easy or Campaigns in Advanced.

Under Advanced checks, find Check a small group. Enter two to five
different subscriber addresses, one per line. Choose Review group.
Check the subject and the addresses, then choose Check group.
This is a simulation. It sends and schedules no email.

The first check prepares the full selection. Only the group uses
simulation slots. Large checks may pause between subscribers. Choose
Continue group check, waiting until the time shown if necessary.
If the page closes or the ten-minute review expires, review
the same addresses again. Completed checks are kept and never use
a second slot. If the queue shows Uncertain, see After an interruption.

== Check a newsletter delivery ==
In Reports, administrators can see up to ten recent mailings under
Newsletter deliveries. Each group shows individual results in the
confirmed order. The newest three mailings appear first.
Expand Earlier attempts to see the rest. Open the saved copy for the
original result. Saved mailings in Easy and Campaigns in Advanced
also show recorded outcomes. Older copies remain accessible there.

Accepted by mail service means the message was accepted for processing.
Inbox delivery remains unconfirmed. Check the mail log if the outcome
is uncertain or missing. YT News never retries an attempt from Reports.
Test messages, subscription confirmations and rehearsals are separate.
Existing Alpha 107 results appear without a migration.

== Choose your interface ==
Open Settings → Interface or click the current mode beside YT News.
Choose Easy or Advanced and click Save changes. Each WordPress account
has its own preference. Upgrading from Alpha 106 starts in Easy mode.

Easy keeps the guided newsletter steps. Find previous copies under
Newsletters → Saved mailings. Advanced gives campaign managers a
Campaigns tab for the same copies. Choose New campaign, select a draft,
review the newsletter and choose the delivery method. Create campaign
saves that copy without sending email. You can also start from Drafts.
Manual checks start expanded. Writers see each draft's YOOtheme Pro
version. Permissions and sending limits remain the same in both modes.

== Send your first newsletter ==
Use a confirmed email address you control for the first run.

1. Write your newsletter in YOOtheme. Save it and open Preview email.
2. Choose Select recipients, pick your lists, then choose Review
   subscribers and Save selection.
3. To check your inbox first, open Send a test of this mailing. You can
   skip this step. A test returns you to the same selection.
4. Choose Review and send. Check the newsletter and sender. For a single
   saved subscriber, approve the version and choose Review saved selection.
   To send to just one person in a larger selection, open Choose one
   subscriber, enter the address and choose Continue to confirmation.

The checks run automatically and send nothing. Leave the page open
while YT News checks a larger list. The page continues when a sending
slot becomes available. With JavaScript off, choose Continue checks if
prompted. To resume later, open Newsletters > Saved mailings > Open
mailing. Completed checks are preserved.

Review the recipient, sender, reply address, subject and mail method.
To cancel, choose Back without sending. To send the real newsletter
with personal unsubscribe links, tick the final box and choose Send
newsletter to one subscriber within ten minutes. YT News checks consent
again. Reopen the mailing to see the result. Acceptance means the mail
service took the message for processing. Check the inbox to confirm
delivery. If interrupted, check the mail log. Once an attempt starts,
the mailing cannot be retried, even if it fails. Nobody else is sent a copy.

== Upgrade from Alpha 105 ==
Install the ZIP over the existing plugin. Keep your mail plugin active.
No additional migration is needed. The update preserves approvals,
checks, previous attempts, limits and active simulation schedules.

== Advanced checks ==
The following controls are optional. Open Advanced checks on a saved
mailing to investigate an issue or inspect previously recorded results.
You can skip these sections for ordinary newsletter delivery.

== Check delivery readiness ==
Open Newsletters > Saved mailings > Open mailing. After approval, choose
Check delivery readiness. You need permission to run batches. The report
covers approval, consent, content and sender, both email formats and
unsubscribe links, simulation results, automatic runs and sending limits.

A pass requires a complete simulation for the current approved audience
and an available sending slot. A full allowance means you must wait.
The report uses no slots and sends no mail. Corrections and withdrawals
can change the outcome. The check link works in your session for ten
minutes and runs the checks again when opened. Use a separate test email
to check actual inbox delivery. See Help for instructions.

== Automatic simulation ==
Open Newsletters > Saved mailings > Open mailing. In a prepared queue,
choose Start automatic simulation. This is optional. WP-Cron checks one
batch of up to 20 waiting readers each minute. It may run later on a
quiet site. You can close the page and return to Saved mailings.

Only one newsletter can run automatically at a time. Pause automatic
simulation to switch back to manual controls. Resume automatic simulation
continues with the waiting readers. If WP-Cron is missing or an attempt
was interrupted, review the queue before resuming. No newsletter is sent.

== Site-wide sending limits ==
YT News counts simulations, real newsletter attempts, one-time email
tests and confirmation attempts together. The default limits are 20 attempts in
any 60 seconds and 1,000 in any hour. Separate test and confirmation
limits still apply. The shared counter introduced in Alpha 102
continues across the upgrade. Earlier queue results stay in place.

Automatic simulation waits for available slots. In manual mode, wait
until the time shown and choose Refresh availability. Then choose
Simulate next batch. Failed and uncertain attempts count. Checking a queue
and downloading a preview leave this shared allowance unchanged.

== Simulate a batch ==
Open a prepared mailing under Newsletters > Saved mailings.
Choose Simulate next batch to check up to 20 waiting readers. For each
reader YT News checks current consent and prepares both formats using
only the remaining original lists. It discards the email straight away.

Held means waiting. Simulated means the individual email passed the
check. Skipped means the reader no longer qualified before their turn.
No newsletter is sent or scheduled.

== After an interruption ==
Reopen the mailing. Each completed result stays saved. If you see
Uncertain, an attempt was recorded without a final result. Wait for
any active batch to finish, then reopen the mailing to check again.

Choose Close without retry to leave unresolved readers out of this
mailing permanently. They move to Closed. You can then simulate the
next batch of waiting readers. Closing never repeats an attempt.

Alpha 98 and 99 queues need no migration. Earlier simulation results
stay in the totals. Only Alpha 100 and later record separate attempts.

== Prepare the delivery queue ==
Open an approved newsletter under Newsletters > Saved mailings.
An administrator chooses Set up delivery queue once per site. This adds
one private database table. Choose Prepare delivery queue to check every
message and save one held entry per reader. Repeat clicks cannot create
a second entry for the same reader in this mailing.

Use Check queue to review waiting readers. Readers who leave one selected
list can still qualify through another list they originally confirmed.
Readers with no remaining permission are skipped. Later signups stay
outside this mailing. The totals describe the last successful check.
Preparing or checking the queue alone never authorizes delivery.

== Check individual emails ==
Under Newsletters > Saved mailings, open a currently approved newsletter.
Choose Check individual emails. YT News checks each message in HTML and
plain text, then discards it. No email is sent, scheduled or queued.

Each reader gets one copy with two private unsubscribe links. One covers
all the lists that qualified that reader for this newsletter. The other
covers all newsletters on this site. Each action needs confirmation.
The check shows only totals. Personal links stay out of the saved preview.

== Final newsletter review ==
Open a saved subscriber selection and choose Review and send. Check the
subject, sender, reply address, footer contact, delivery method and lists.
Read the saved newsletter and expand Plain text. If your mail plugin
changes the sender, the From line shows the identity being approved.

Use real addresses in the email settings and publish a contact page.
Continue to confirmation saves your approval and checks consent.
The separate controls under Advanced checks let an administrator
record approval without starting the remaining checks.

Open the mailing under Saved mailings to check its receipt. A change to
recipients, sender or message can make the approval outdated. To prepare
a new one, return to the draft preview and select recipients again.

== Check subscribers before sending ==
In Newsletters > Drafts, open Preview email > Select recipients. Choose
up to ten lists, then Review subscribers. Use Eligible or Excluded to see
who qualifies and why. You need permission to prepare mailings, manage
subscribers and review consent. Keep this page private.

An address with a current confirmed subscription to any selected list
counts once. Each list has a separate explanation. Leaving one list keeps
other subscriptions intact. A site-wide unsubscribe excludes every list.
If more than 1,000 people qualify, choose fewer lists. No one is silently
removed. Choose Change lists to revise your selection.

Choose Save selection to keep all eligible subscribers across all pages.
Open the same mailing under Saved mailings and select the saved group
to check it again. The check compares current subscriptions with the
original recipients, even when the total has stayed the same. People who
join later are listed separately in the counts. To include them, choose
Review current subscribers and save a new selection. Saving does not
approve, send or schedule a newsletter.
For test addresses ending in .invalid, use Review test recipients instead.

== Unsubscribe ==
Use a disposable address you control. Open the private link at the bottom
of a new confirmation email or on the page shown after confirmation.
Opening the link leaves subscriptions unchanged. No login is needed.

Choose Unsubscribe from this list to keep your other subscriptions.
Unsubscribe from all newsletters cancels all pending requests and blocks
this address across the site. This build cannot reverse either choice.
The 48-hour limit applies only to the confirmation link.

If the email is missing or predates this feature, verify the request.
As an administrator, go to Subscribers > All subscribers > Manage
subscriber > Overview. Choose Unsubscribe options beside the list.
Select only the option requested. No further email goes out.
Keep private links out of logs, screenshots and forwarded messages.

== Confirm a manually added subscription ==
For a YT Forms signup, the confirmation is automatic.
For a manual request, test with an inbox you control. Choose a list with a saved notice.
Set a published contact page under Settings > Contact. Open a subscriber
and assign the requested list. Select Set up confirmations if prompted.
Under Confirm a subscription, enter the sender name and address. Review
the recipient, sender, method and notice. Approve only a requested signup.

In the email, open Review subscription. Read the notice and choose
Confirm my subscription. Reopen the subscriber to see Confirmed next to
the list. Opening the link alone grants no permission. A replacement
invalidates the old link. Each confirmation link works once for up to 48 hours.
Wait 15 minutes per list and allow three requests per address in 24 hours.
A mail plugin or provider may retain the message and private link.

== Save a sender and prepare a list ==
Open Newsletters > Drafts > Preview email > Email settings. Save a sender
name and three addresses you control for sending, replies and the footer.
You can use the same address in all three fields. For practice, keep all
three addresses ending in .invalid. A mail plugin can override the sender.
Review the actual addresses before approving a test.

Open Subscribers > All subscribers. Enter one address you have permission
to store, then choose Add unverified subscriber. Select a list on the
new profile to add a pending association. The directory lets you filter
real and test addresses separately. Keep using .invalid for rehearsals.

Subscribers > Consent & Import accepts a CSV with one email column,
up to 100 data rows and 64 KiB. Check the address types before confirming.
Existing records stay unchanged. All new records are unverified. Adding,
importing and assigning addresses never grants consent or sends email.
The 5,000 subscriber limit covers both types.

Use Privacy on a subscriber profile to manage a verified request. Verify
identity separately. Erasure needs a block and the protected key stored
outside the web root. Keep a separate backup of the key. A fingerprint
prevents adding the erased address again. A correction keeps the original
address blocked and creates an unverified record of the same type.
Use only accounts you control while testing. Do not load a production list.

== Using the tabs ==
Open YT News once in the WordPress sidebar. The available tabs depend
on your permissions. Direct links to saved items continue to work.

Dashboard shows draft, subscriber and active mailing list counts.
Under Newsletters, use New newsletter to start in YOOtheme. Drafts
opens your saved work. Preview email shows the saved version and can
download a private .eml. Administrators can also send a one-time test.
Choose Select recipients to save a private copy under Saved mailings.
Use Review subscribers to save a real selection. Only saved test
recipients can go to step 4, Rehearse. No list will receive a message.

Create each list with its notice in Mailing lists. Under Subscribers,
open Consent & Import for CSV or notice revisions, or Privacy requests
for data requests.
Reports shows email tests, rehearsal results, consent activity and the privacy journal.
Settings separates Email delivery, Contact and Retention.
Tools contains Maintenance, Diagnostics, Consent Test and Local Consent.
On a new site, open Tools > Maintenance > Installation details first.

Open Help for step-by-step guides. Choose a topic or search for a word
such as CSV or SMTP, then expand a question. The link below the steps
opens the relevant screen. Guides follow your account permissions.
Search runs in your browser. You can also browse without JavaScript.

== Test your own newsletter ==
Save in YOOtheme and open Newsletters > Drafts > Preview email.
Expand Send a test of this draft. Check the sender and delivery method,
enter one address you control, then choose Review test email.
Check the revision, subject, recipient and sender. Switch between HTML
and Plain text to check the message and its footer. Cancel returns to
the same draft. To send a real test, select the approval checkbox and
choose Send one test email.

The review also works for saved mailings and the sample in Settings.
It uses the sender chosen by the mail setup. The preview disables links
and replaces images with descriptions. Changing views uses no test slots.
Confirm before shows the time limit in the site time zone with its UTC
offset. Opening the review leaves the original 15-minute limit in place.

The subject starts with [YT News test]. The saved reply address and
footer contact stay in place. A sample or .invalid draft uses the
reviewed sender for both. Article links work, remote images can load
and unsubscribe links are inactive. A mail logging plugin may save a copy.
After an edit or a changed image, reopen the preview for a fresh review.

== Open the reviewed test email in a mail app ==
On the review page for a draft, saved mailing or the sample in Settings,
choose Download test email (.eml). The file contains both versions of the
message, the test subject, the recipient and the sender shown on screen.
The sender can come from your WordPress mail plugin.

Keep the file private. When you open it, your mail app may load images.
Article links work and unsubscribe links stay inactive. Cancel returns to
the original screen without sending anything.

The first download uses one shared test slot. Downloading the same file
from the same review again uses no extra slot. Sending a test separately
uses another slot. For a fictional recipient, use Test in a mail app (.eml)
on the draft preview. The file still includes the saved sender details.

== Check your email setup ==
Open Settings > Email delivery. Saved default shows the method used for
new mailings. Test form available means you can review a one-time test.
The check makes no connection and cannot confirm inbox delivery.

WP Mail SMTP can set the sender name, the address or both. Other plugins
can change the sender and method during review. If you see Test unavailable,
read the reason under Saved default. Expand the other method’s status to
check its setup. Viewing it never changes the default or sends a message.

== One-time email test ==
In YT News > Settings > Email delivery, choose WordPress mail for
standard WordPress delivery or a compatible SMTP plugin. Keep the
site plugin active and leave the separate SMTP login fields blank.

This build checks how WordPress prepares the message. SMTP plugins
that configure the standard mailer with one verified TLS connection
can use that setup. Review shows the selected server and effective
sender. Check both before confirming. The sample includes HTML and
plain text for one recipient. Site logging plugins may store a copy.

Tested with Simple SMTP Mailer 1.1.0, Simple SMTP 1.3.4.1 and WP Mail
SMTP Lite 4.11.0 (Other SMTP), each with WP Mail Logging 1.17.1.
WP Mail SMTP keeps its own sender controls. Earlier takeovers such as
SMTP Mailer 1.1.27, unknown replacement mailers and unsupported queues
can prevent the test. See Saved default for the reason.
YT News never disables a plugin to deliver the sample.

Choose Dedicated SMTP only for a separate, authorized connection.
See Delivery settings below. Save your choice before opening a test.

To test the garden sample in Settings, expand the one-time test,
verify the displayed delivery method and
enter an authorized sender and one mailbox you control. Choose Review
test email. Check the site, method, sender, recipient and message.
Only tick the approval box and choose Send one test email if you want
to send a real email. The form expires after 15 minutes. Cancel or
leave the review page to stop without sending.

The test never switches to another method. After acceptance or an
uncertain result, check the mailbox and spam folder. Repeating the
same confirmation never starts a second attempt. An uncertain result
may mean the message already went through. Keep the pre-upgrade backup.

== WordPress email preview ==
In YT News > Settings > Email delivery, with WordPress mail selected,
expand Offline checks and sample downloads. Enter a sender name,
sender email and one recipient under Preview a
WordPress email. Download the private .eml to inspect both formats.
The sender is also the reply and contact address. The file can show
ordinary addresses. No settings or subscriber lists change.
Reload Settings before changing an address after the first download.
No mail is sent.

== Recent email tests ==
Open YT News > Reports > Recent email tests. You can also follow the link
from Settings > Email delivery. Choose View test history for start times
in the site time zone. The report covers the past hour across this site.

Accepted means the mail service accepted the message for processing.
Check the mailbox to confirm delivery. For an uncertain result, check
the inbox and mail logs before starting another test. A local check
prepares a sample without sending it. Downloads and confirmation
rehearsals use test slots but have no email result.

The report uses existing records and omits names, addresses, subjects
and message content. Only administrators with activity, configuration,
credential and test access can view it. Reading it sends nothing.

== Duplicate test prevention ==
Submitting the same Settings test again returns its recorded result.
If the result is uncertain, YT News does not repeat the attempt.
Private email downloads remain repeatable.

== Confirmation email tests ==
WordPress mail and dedicated SMTP can now capture a confirmation in
isolated tests. The message has one recipient and the same review link
in HTML and plain text. The subscription stays pending until the visitor
confirms it. These simulations use test addresses only.

== WordPress mail checks ==
The isolated WordPress test compares mail plugins and delivery settings
with a previous local capture. A changed setup requires a fresh check.
A late response after handoff leaves the result uncertain. This test
never authorizes a mailing. The Settings screen prepares a local sample.

== SMTP server checks ==
The isolated SMTP test uses an encrypted login saved for the same site
and port. It checks all simulated DNS answers, uses one numeric address
and verifies the original server name during TLS. Only the final
confirmation of a dedicated SMTP test starts a provider connection.

== SMTP timing ==
The local SMTP fixture now uses one 10-second limit across the entire
attempt. An incomplete final reply leaves the result uncertain. The
plugin does not retry or switch to WordPress mail.

== Delivery settings ==
In YT News > Settings > Email delivery, choose Default delivery method. Existing
mailings keep their saved choice. WordPress mail needs no SMTP key.

For Dedicated SMTP, the server must provide YT_NEWS_SMTP_KEY as a
separate base64-encoded random 32-byte key. Use a public DNS hostname,
STARTTLS on port 587 or TLS on port 465, and an account that supports
AUTH LOGIN. The username and password are encrypted together. To keep
them, leave both fields blank. Enter both again to change the server
or port. Removing the login selects WordPress mail for new drafts.
Saving never opens a connection. A legacy offline login with no server
can only run local checks. It cannot be reused for a real connection.

== Run a local test ==
In YT News > Settings, save the method you want to check. Expand
Offline checks and sample downloads, then enter one
fictional address ending in @example.invalid and choose Run local test.
The test prepares a sample in HTML and plain text and checks the saved
login for SMTP. It never contacts a provider or sends email. It shares
the same limit as test downloads (5 per minute and 50 per hour).

== Test a saved mailing ==
Open YT News > Newsletters > Saved mailings > Open mailing. Choose
Send a test of this mailing to send one real email as an administrator.
The test uses the saved mailing and its original delivery method.
Later edits to the newsletter do not appear in the test. No audience
is needed. No audience, schedule or queued work is changed.

Enter one mailbox you control and choose Review test email. Check
the mailing reference, sender, recipient and saved message. Cancel
returns to the mailing. To proceed, tick the approval box and choose
Send one test email. Look for [YT News test] in the subject. Check
the reply address and footer contact on the review page.
Unsubscribe links stay inactive. The test stops if a saved image
changes or disappears. Restore the image or prepare a new mailing.

For an offline check, expand Download preview (.eml).
Download the file and open it privately in a mail app. The download
uses the mailing's saved message and delivery method. Later newsletter
edits and changes to the site default do not change the mailing.
An SMTP mailing needs an accessible test login. No email is sent.

== Rehearsals on shared hosting ==
On a fresh site, manual and automatic mailings use WordPress storage.
No private folder or server setup is needed to run a batch. Automatic
processing starts only when you enable it in Saved mailings. Keep working
with fictional test addresses. Batches cannot send email.

== Optional backup and restore ==
Use YT News > Tools > Maintenance > Backup and restore before taking a backup.
Place a restore hold and verify that it is active before copying data.
Keep the site isolated. The hold disables automatic rehearsals and blocks
mailing attempts, queued confirmations and test email downloads. Visitors
can still unsubscribe. Save the matching rehearsal-v1.marker from the
private host directory separately with this held backup. Releasing the
hold replaces the marker. Keep suppression keys in protected custody.

The optional backup hold uses a private folder above the web root.
Sites that already use a private marker, including alpha.64 schedules,
continue to verify it. Preserve it when upgrading. A missing or mismatched
marker on a protected site keeps the queue blocked. The separate key
for protecting erased addresses still requires private storage.

Before restoring or cloning, disable outbound traffic and set
YT_NEWS_RESTORE_HOLD to true in wp-config.php outside the restored data.
Restore the matching held marker and database together in isolation.
Leave the override on while reconciling all changes
since the backup. A complete copy including the private marker can look
identical to the source. Never rely on automatic detection alone.

Only remove this external override on an isolated site with matching held
records. Verify all attempts, uncertainty, withdrawals and erasures before
releasing the hold in Tools. Missing evidence means keep the hold.
Automatic rehearsals stay off until you opt in again under Saved mailings.
A mailing pause or interruption still needs its own review.

== Queue a test confirmation ==
In YT News > Subscribers, open Consent for a fictional subscriber on a
pending list with a published notice. Tick the agreement box and choose
Queue test confirmation. Save the private link now if you want to test
the visitor page. The queue retains no copy of that link.

Choose Simulate confirmation now or enable automatic rehearsals under
Saved mailings. Each automatic pass checks up to five queued confirmations
first. A successful simulation uses one shared test slot. Changed or
expired requests are skipped. The subscriber must still confirm through
the visitor page. No mail is sent.

For an immediate .eml download, use Create test confirmation link instead.

== Subscriber and mailing limits ==
A site can store up to 5,000 subscribers. Each person uses one place
across all lists, including unverified and suppressed records. Erased
records do not use a place. A CSV import still accepts up to 100 rows.

Select up to 10 active lists for a mailing. YT News checks who qualifies
and counts each eligible subscriber once. If more than 1,000 people
qualify, choose fewer lists. No partial audience is saved. The worker
checks up to 20 recipients per batch, so 1,000 recipients take at least
50 batches. All attempts are simulations.

== Queue checks in alpha.59 ==
A withdrawal committed before the recipient records are locked now excludes
that position from a manual batch or interruption drill. It uses no slot.
Earlier test totals are preserved. The automatic worker checks shared table
structure once while planning and again for each mailing before it records
work. Permissions, consent, saved content and images are still checked.
The existing schedule, batch limits and administrator controls are unchanged.

== Try an interruption on staging ==
In YT News > Newsletters > Saved mailings, open Rehearsal queue for an ordinary, due test
mailing. As an administrator, expand Optional interruption drill. Select one
scenario and confirm it. All new attempts and test downloads on the site
will be blocked until you review this interruption. No email is sent.

After two minutes, choose Refresh status, read the outcome, tick the box
and choose Release site hold. An unstarted claim can return to pending.
A started attempt remains uncertain and is never retried. If there is work
left, review it and choose Resume rehearsal separately. Stopping a held
mailing cancels other pending work. You still need to release the hold.
Complete recovery before changing builds. Older versions cannot read these
new journal events. Never delete a hold or reset the queue to clear it.

== Test a confirmation email ==
On HTTPS, open YT News > Subscribers, choose a fictional .invalid subscriber
and open Consent. For a pending list with a current notice, tick the simulated
agreement box and choose Create test confirmation link. Choose Download
confirmation email (.eml) below the link within 15 minutes on that page.
The saved notice sets the language (English or Dutch). Keep the file private.
It contains a working, single-use test link, valid for up to 48 hours from
creation. Opening the file or reviewing the request leaves it pending. Only
an explicit choice on the visitor page confirms this test subscription.

Setup, consent review and test permissions are required. Use plain text for
list and organization names. Both email tests share the limits below.
Nothing is sent. No real consent or delivery eligibility is created.

== Test a newsletter in a mail app ==
Open Newsletters > Drafts > Preview email > Test in a mail app (.eml). Keep the
fictional address or use one ending in @example.invalid. Choose Download
test email (.eml) and open the file locally. It contains the saved subject,
sender, reply address and the HTML and plain-text versions of this revision.
No email is sent. Keep the file private. Unsubscribe links are inactive.
Your mail app may load external images and article links can open websites.

Administrators with newsletter access can test. Delegated editors also need
yt_news_test_transport. No new role or permission is assigned. Each new test
uses one shared rehearsal slot, up to 5 tests per minute and 50 per hour per
site. Repeating the same download within 15 minutes reuses its slot. Reopen
the preview after changing an address, a draft or a picture, or after expiry.
A test needs no mailing or subscriber. It does not check mail delivery.

== Rename a newsletter or mailing ==
In Newsletters > Drafts or Newsletters > Saved mailings, find the correct row by its reference
and revision. Choose Rename below the name, edit it and select Save name.
Saved mailings also have Rename on the review screen. The internal name is
independent of the subject, email content, saved revisions and rehearsals.
To change a newsletter subject, use Preview email > Email settings.
A mailing keeps the subject and content recorded when it was prepared.
Existing names are available immediately after the upgrade. Include WordPress
options in backups to preserve renamed items.

== Select recipients ==
Open Newsletters > Drafts > Preview email. Review the saved revision and the
mail method. Sending yourself a test is optional. Choose Select recipients.
On first use an administrator can choose Set up and select recipients.
This creates private storage for mailings and, if consent records are
ready, recipient selections. It saves the reviewed HTML, plain text, revision,
subject, sender, method and image references. Later edits stay in Drafts.
If a reviewed image, the revision or the default mail method changes before
you continue, reopen the preview. Continuing from a fresh preview saves
a new copy. To continue earlier work, choose Saved mailings > Open mailing.

Use View saved email to check the stored message. It does not load external
images because public image files can change. If you have permission to
select recipients but cannot edit newsletters, open Newsletters and choose
Review newsletter from Saved mailings. You can also use Choose a newsletter
and mail method to prepare a copy with a different method.

Rehearsal approval applies only to a local rehearsal. Automatic processing
of test queues is optional. Real delivery requires a separate confirmation.
Do not use the M01-only recovery,
reset or retirement commands with mailing records.
Keep a full WordPress database backup, including the private mailing table,
protected draft metadata and key material. No new sample mailing is created
automatically.

== Review test recipients ==
After setting up subscribers and consent, choose Set up recipient selection
if prompted. Select up to 10 active lists
with published notices (maximum 1,000 unique eligible recipients per mailing).
Choose Review test recipients. Check the totals for list entries, eligible entries, unique
test recipients, duplicates removed and excluded or unresolved memberships.
Only .invalid test addresses with confirmed local consent or reviewed legacy
evidence for the current purpose can qualify. Adding someone to a list alone
does not grant consent. More than 200 relevant events for one membership
blocks the review. The list picker shows the latest 100 eligible lists.

Choose Save recipients after reviewing the totals. If the underlying data changes
between review and save, review again. Each saved audience records its mailing,
lists, purpose versions, eligible subscriber IDs and keyed address fingerprints.
The rehearsal screen shows totals without subscriber addresses. A snapshot
records a past review. It grants no permission to send. Verified erasure removes
the affected subscriber's entries and permanently retires those snapshots.

== Approve a rehearsal ==
Choose Save recipients or open a saved selection under Previous selections.
At least one fictional recipient needs to qualify. On first use, an administrator
chooses Set up and review rehearsal. The review opens at the default time,
At approval. Choose Change rehearsal time to enter a future time.

On later visits, enter a future time in the site time zone or leave it empty
to record the time of approval. Choose Review rehearsal. If the local hour
repeats, choose one of the two UTC offsets. Review the
message, warnings, sender, route, audience and time. Tick the confirmation
box and select Approve rehearsal. The saved decision is visible when you
reopen the mailing. It never creates a scheduled event or sends mail.

Approval requires both yt_news_prepare_campaigns and
yt_news_control_campaigns for delegates. It checks the frozen images and
current audience again. A changed or empty audience requires a new review.
Each mailing can have one recorded decision. Start a new mailing to change
it. If the audience is later retired by erasure, the decision becomes
unavailable. No new subscriber data is copied into the approval record.

== Rehearse a batch ==
After approval, stay on the page or reopen the mailing under Newsletters >
Saved mailings. On first use, an administrator chooses Set up and queue
rehearsal. This creates the private queue table and queues the approved
selection. On later mailings, choose Queue rehearsal. Each recipient has one position,
even when several lists qualified. Adding subscribers later cannot expand it.

At or after the approved time, select Simulate next batch. Refresh status to see
when another batch can run. Each click checks at most the number on the button,
even if capacity increases or more retries become due. A competing mailing
can reduce this number. Refresh mailing pages left open during the upgrade
before using the manual run button. The shared limit is 20 simulations per minute
and 1,000 per hour. Retries count against both limits. No mail is sent.
The original consent, purpose, address, suppression status and images are
checked again. Excluded recipients do not come back into this queue.

Pause preserves the remaining work. Review and confirm before resuming.
If an otherwise due queue has been idle for over 24 hours, pause it and review
it before resuming. Stop permanently cancels pending work. If an approval is
retired by erasure, stop the queue. If a request is interrupted, reopen the
mailing to see the saved counts. A repeated request cannot run a second batch.

Delegated operators need yt_news_operate_delivery in addition to the mailing
preparation and control permissions. This release assigns no new roles.

== Rehearsal results ==
Open YT News > Reports > Rehearsal results. You can also choose View
report in a mailing's rehearsal queue. Only queued rehearsals appear.
The newest ten appear first. Choose Older rehearsals to see earlier work.

View report shows one mailing. Each test recipient counts once.
The attempt count includes retries. For example, one test recipient who
needs a second attempt still counts as one recipient. Excluded means the
recipient no longer qualified when checked again. All times are UTC.

Open rehearsal returns to the matching queue. Reading the report never
runs a batch. Results omit recipient addresses and do not prove delivery.
Viewing these results requires permission to view activity, prepare
mailings and control rehearsals. No additional permission is granted.

== Optional failure drill ==
On a fresh site, expand Set up a failure drill instead and choose Set up the
queue only. Before queuing the rehearsal, open Optional failure drill. Confirm the
choice and select Queue a failure drill. Only operators can choose this mode.
It applies to that mailing for its entire rehearsal. With five qualifying
test recipients you can see all five outcomes in order. The pattern repeats.

1. Temporary failure followed by success on the first retry.
2. Permanent failure.
3. Uncertain result, held without retry.
4. Three temporary failures, then no further attempts.
5. Success on the first attempt.

A temporary failure waits five minutes for the first retry. A second temporary
failure waits another 30 minutes. Pausing and resuming cannot shorten a wait.
Each attempt checks the original consent again. The screen separates attempts
from recipient counts and shows when the next retry is due in UTC.

== Optional automatic rehearsals ==
Processing is manual by default. An administrator can open a mailing after
queue setup, confirm the site-wide scope and select Turn on automatic rehearsals.
This affects all current and future queued test mailings on this site. It adds
one WP-Cron event. Approving an audience alone does not queue it.

WP-Cron normally checks every minute. Each check looks at up to 20 mailing
histories and shares up to 20 recipient checks among the mailings due in that
group. Older work gets the first turn. Small mailings release spare places
to larger ones. An excluded recipient uses one check and no simulated attempt.
The minute and hour limits include manual runs, retries and new test files.

On YT News > Newsletters > Saved mailings, use Older mailings and Newer mailings to browse
20 at a time. After queue setup, users with mailing control can see the
status, remaining work (including retries) and a Rehearsal queue shortcut.
Back to saved mailings returns to the original row after review, renaming, audience
selection, approval and queue actions. The mailing screen also shows site
totals for the last automatic check.
A blocked or interrupted check can leave some mailings processed. Check
their individual counts. The next check skips work already recorded.

Replacing alpha.60 preserves existing queues and the current automatic setting.
On slower sites the worker can shorten a scan to reserve time for processing.
A check that runs out of time during a read leaves those recipients pending.
The next check continues through the other mailings before returning to them.
Traffic, hosting and WP-Cron configuration can delay checks. Use HTTPS. Check
the last result and next planned check on the mailing page. A site change,
missing event or loss of administrator rights can block processing. Review the
site before restoring the schedule. No server task is installed by this plugin.

Turn off automatic rehearsals to go back to manual operation across the site.
Use Pause or Stop to control one mailing. Plugin deactivation also disables the
automatic worker. Reactivating the plugin does not restart it.

== Preview a saved draft ==
Open YT News > Newsletters. Choose Preview email next to an existing draft.
Desktop shows the full message. Mobile stacks the two articles on a narrow
screen. Plain text keeps the reading order, link targets and image descriptions.
Save in YOOtheme before opening the preview. The preview link inside the editor
always opens the last saved version.

Email settings lets you change the subject, sender, reply address,
contact, footer language, reading direction, font, width, spacing and color.
The footer is available in English and Dutch. Your
own text stays as written. Earlier drafts start with an English footer.
Close the builder before saving settings. Saving makes a new revision.

Download HTML or Download plain text exports the same saved revision. Keep
the files private. The HTML download retains working article links and uses
the original site images. The preview disables navigation. Both files include
two inactive markers, #yt-news-unsubscribe-list and #yt-news-unsubscribe-all.
They contain no real unsubscribe tokens. Do not send these staging files.
Refresh the preview after an edit or image replacement. Shorten the message
if the HTML would exceed 100 KiB including space for both unsubscribe URLs.

== Newsletter editor navigation ==
Use the back arrow when editing an element to return to the newsletter.
At the top level, use Close to return to the WordPress newsletter list.
Save your layout first to keep changes. On a narrow phone screen, the
Save Layout button may extend past the visible area. Use desktop for editing.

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
Saved mailings are private. Subscription requests from a compatible YT Forms installation are optional.

The 20 latest drafts are shown. Each private record is a WordPress post with
an empty body and a protected revision history. Limits are 250 layout items,
512 KiB per native layout, 32 KiB per text element and 100 revisions or 4 MiB
of history per draft. A 5.0.58 draft remains previewable. With active YOOtheme 5.0.59, use Upgrade
draft to YOOtheme 5.0.59 in Newsletters. This validates the layout and images
and appends a revision while preserving earlier revisions. Then select Edit with
YOOtheme. Other version changes require separate compatibility review. Deactivation and ordinary uninstall leave the records
intact. The draft upgrade requires no theme edit. Back up WordPress posts and
metadata along with all YT News tables.

== Local audience ==
Local lists, subscriber records, pending associations, scoped notices, CSV
preview and confirmation, simulated consent and withdrawals, suppression,
privacy requests and retention controls are available. Imports use an email
column, up to 100 data rows and 64 KiB. Imports never imply consent.
HTTPS and sodium are required for private test links. Do not share links or
tokens. Unicode domain conversion uses PHP intl. A form request alone grants no mailing permission.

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
