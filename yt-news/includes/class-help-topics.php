<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/** Loaded only on the Help screen. Keep the question IDs stable for links and access checks. */
final class HelpTopics
{
    public static function all(bool $drafts, bool $mailings): array
    {
        $advanced = InterfaceMode::advanced();
        return [
            'interface-mode' => [
                'group' => 'settings',
                'page' => InterfaceMode::PAGE,
                'title' => __('How do I switch between Easy and Advanced?', 'yt-news'),
                'steps' => [
                    __('Open Settings → Interface or choose the mode beside YT News. Select Easy or Advanced and choose Save changes.', 'yt-news'),
                    $mailings
                        ? __('Easy guides you through a newsletter. Advanced moves Saved mailings to the Campaigns tab and opens manual checks. Both show the same copies.', 'yt-news')
                        : __('Easy keeps the draft list short. Advanced adds the YOOtheme Pro version for each draft.', 'yt-news'),
                    __('This choice only affects your account. Switching modes leaves your permissions, mailing lists and sending limits unchanged.', 'yt-news'),
                ],
            ],
            'first-steps' => [
                'group' => 'start',
                'page' => 'yt-news-newsletters',
                'title' => __('How do I try YT News for the first time?', 'yt-news'),
                'steps' => [
                    __('Start with Newsletters → New newsletter. Name your draft, choose a layout and open it in YOOtheme. You can start without a mailing list.', 'yt-news'),
                    __('Change the headline and a paragraph, then save and close the editor. Open Drafts → Preview email to check the result.', 'yt-news'),
                    __('Check the subject and read the plain text. An administrator can also choose Send a test of this draft to send one copy to a real inbox.', 'yt-news'),
                    $mailings
                        ? __('Choose Select recipients. Pick a list, choose Review subscribers and then Save selection. You can send yourself a test email or go straight to Review and send. A real send needs separate confirmation from an administrator.', 'yt-news')
                        : __('If you only edit newsletters, tell the person preparing the mailing which draft and revision to use.', 'yt-news'),
                ],
            ],
            'setup' => [
                'group' => 'start',
                'page' => 'yt-news-tools',
                'title' => __('How do I set up a new installation?', 'yt-news'),
                'steps' => [
                    __('On a new test site, use HTTPS and activate YOOtheme Pro 5.0.59 or later. Open Tools → Maintenance → Installation details.', 'yt-news'),
                    __('Review the platform checks. If setup is required, choose Initialize and verify database. Leave existing tables in place when upgrading.', 'yt-news'),
                    __('Return to the Dashboard. You can start writing as soon as New newsletter appears. Follow the setup prompts when you first add subscribers or select recipients.', 'yt-news'),
                    __('If a check fails, open Tools → Diagnostics and review the warning before trying again.', 'yt-news'),
                ],
            ],
            'dashboard' => [
                'group' => 'start',
                'page' => 'yt-news',
                'title' => __('What do the numbers on the Dashboard mean?', 'yt-news'),
                'steps' => [
                    __('Newsletter drafts counts the newsletters you can still edit. Opening a draft or choosing recipients does not increase this count.', 'yt-news'),
                    __('Subscriber records counts each stored address once, including pending and blocked addresses. Fewer people may qualify for a mailing.', 'yt-news'),
                    __('Active mailing lists shows how many lists are still in use. Archived lists are excluded. A dash means the count is unavailable. Check the setup message before adding records.', 'yt-news'),
                ],
            ],
            'access' => [
                'group' => 'start',
                'page' => 'yt-news',
                'title' => __('Why is a tab or button missing?', 'yt-news'),
                'steps' => [
                    __('YT News shows the tabs your WordPress account can use. If you have only one option in a section, it opens directly without a second row of tabs.', 'yt-news'),
                    __('Check Your YT News access on the Dashboard. Administrators will find it in Tools → Maintenance.', 'yt-news'),
                    __('If you cannot edit, check whether setup is complete and YOOtheme is active. Ask your site administrator about missing permissions or a restore hold.', 'yt-news'),
                ],
            ],
            'create-newsletter' => [
                'group' => 'newsletters',
                'page' => 'yt-news-newsletters&new=1',
                'title' => __('How do I create or edit a newsletter in YOOtheme?', 'yt-news'),
                'steps' => [
                    __('Open Newsletters → New newsletter. Give the draft a name you will recognize and choose a one-column or two-column layout.', 'yt-news'),
                    __('Choose Create and open draft. To continue an existing newsletter, go to Drafts and choose Edit with YOOtheme.', 'yt-news'),
                    __('Replace the example content. Use the back arrow to return from an element to the layout.', 'yt-news'),
                    __('Save the layout before closing the editor. If the save button is out of reach on your phone, use a computer for editing.', 'yt-news'),
                ],
            ],
            'images-links' => [
                'group' => 'newsletters',
                'page' => 'yt-news-newsletters',
                'title' => __('How do I add images, buttons and links?', 'yt-news'),
                'steps' => [
                    __('In YOOtheme, use a separate Image element. Choose a public JPEG, PNG or static GIF from this site’s Media Library and describe it in Image Alt.', 'yt-news'),
                    __('Use up to 10 MiB per image and 32 MiB in total. Keep the original files in the Media Library so the draft can reopen.', 'yt-news'),
                    __('Add a link in Text or use a Button with one or two labeled items. Enter the complete web address starting with HTTPS.', 'yt-news'),
                    __('Links are inactive in the editor and preview. To check a destination, open a private HTML or .eml download.', 'yt-news'),
                ],
            ],
            'newsletter-subject' => [
                'group' => 'newsletters',
                'page' => 'yt-news-newsletters',
                'title' => __('How do I change the name, email subject or sender?', 'yt-news'),
                'steps' => [
                    __('Choose Rename under the draft title and then Save name. This changes the name you see in the list. The email subject stays the same.', 'yt-news'),
                    __('To change what readers see, save and close YOOtheme. In Drafts, open Preview email → Email settings.', 'yt-news'),
                    __('Edit the subject and sender name. Enter a sender address you may use, a reply address and a footer contact. Use real addresses for all three or end all three in .invalid for a test draft.', 'yt-news'),
                    __('Choose Save email settings. This creates a new revision. Saved mailings keep the subject and content they had when you selected recipients.', 'yt-news'),
                ],
            ],
            'preview-newsletter' => [
                'group' => 'newsletters',
                'page' => 'yt-news-newsletters',
                'title' => __('How do I check the mobile layout, HTML and plain text?', 'yt-news'),
                'steps' => [
                    __('Save in YOOtheme, then open Newsletters → Drafts → Preview email. Only saved changes appear.', 'yt-news'),
                    __('Switch between Desktop and Mobile. Check whether the columns stack in the right order on a narrow screen.', 'yt-news'),
                    __('Choose Plain text to check the reading order, web addresses and image descriptions.', 'yt-news'),
                    __('Use Download HTML or Download plain text to keep a private copy. The unsubscribe links are inactive. Reopen the preview after editing.', 'yt-news'),
                ],
            ],
            'send-draft' => [
                'group' => 'newsletters',
                'page' => 'yt-news-newsletters',
                'title' => __('Can I send my own draft to my inbox?', 'yt-news'),
                'steps' => [
                    __('Save your changes in YOOtheme. In Newsletters → Drafts, choose Preview email for your newsletter and expand Send a test of this draft.', 'yt-news'),
                    __('Use one inbox you control. Your mail plugin may set the sender. Real drafts keep the saved reply address and footer contact. With .invalid settings, the test sender handles both.', 'yt-news'),
                    __('Choose Review test email. Check the recipient, revision and sender. Switch between HTML and Plain text to check the layout and footer. Links are inactive here and images appear as descriptions.', 'yt-news'),
                    __('To open the reviewed copy in your mail app, choose Download test email (.eml). Keep the file private. You can cancel after downloading without sending anything.', 'yt-news'),
                    __('To send a real test, tick the approval box and choose Send one test email. Look for [YT News test] in your inbox or spam folder.', 'yt-news'),
                ],
            ],
            'newsletter-eml' => [
                'group' => 'newsletters',
                'page' => 'yt-news-newsletters',
                'title' => __('How do I open my newsletter in a mail app without sending it?', 'yt-news'),
                'steps' => [
                    __('In Drafts, open Preview email → Test in a mail app (.eml). Keep the suggested fictional recipient.', 'yt-news'),
                    __('Choose Download test email (.eml) and open the file in a compatible mail app. It contains both HTML and plain text. Nothing is sent.', 'yt-news'),
                    __('For a file with the sender your mail plugin uses, open Send a test of this draft and choose Review test email. Download the file on the review page. The first download uses one test slot. Repeating it on that page uses no extra slot.', 'yt-news'),
                    __('Keep the file private. The app may load images and the article links work. The unsubscribe links are inactive.', 'yt-news'),
                ],
            ],
            'existing-mail' => [
                'group' => 'delivery',
                'page' => 'yt-news-settings',
                'title' => __('How do I use WP Mail SMTP or another mail plugin?', 'yt-news'),
                'steps' => [
                    __('Leave your mail plugin active. Open Settings → Email delivery and select WordPress mail under Default delivery method.', 'yt-news'),
                    __('Leave the separate SMTP login fields blank and choose Save delivery settings. Saved mailings keep their original delivery method.', 'yt-news'),
                    __('Saved default shows which sender fields WP Mail SMTP controls. Other plugins may set the sender during review. Check the sender and method before approving.', 'yt-news'),
                ],
            ],
            'send-sample' => [
                'group' => 'delivery',
                'page' => 'yt-news-settings',
                'title' => __('How do I test delivery with the garden sample?', 'yt-news'),
                'steps' => [
                    __('In Settings → Email delivery, check Saved default. When you see Test form available, open the one-time email test for the garden sample. The status alone cannot confirm delivery.', 'yt-news'),
                    __('Use an authorized sender and a real inbox you control. Choose Review test email. The review itself sends nothing.', 'yt-news'),
                    __('To open the reviewed copy in your mail app, choose Download test email (.eml). Keep the file private. You can cancel after downloading without sending anything.', 'yt-news'),
                    __('Check the sender, recipient and delivery method. Review the HTML and Plain text versions. To send a copy, tick the approval box and choose Send one test email. A mail logging plugin may save a copy.', 'yt-news'),
                    __('Check the inbox and spam folder. Acceptance by the mail service means it took the message for processing. Inbox delivery can still fail.', 'yt-news'),
                ],
            ],
            'mail-problems' => [
                'group' => 'delivery',
                'page' => 'yt-news-settings',
                'title' => __('Why is the email test blocked or missing from my inbox?', 'yt-news'),
                'steps' => [
                    __('Open Settings → Email delivery. Read the reason under Saved default. You can also expand the other method’s status. Checking it leaves your saved method unchanged.', 'yt-news'),
                    __('If the form expired or settings changed, reopen the draft preview, saved mailing or Settings and review a fresh test. The form lasts 15 minutes. The site allows 5 tests per minute and 50 per hour.', 'yt-news'),
                    __('Choose Recent email tests to check the last hour. For an uncertain result, check the inbox, spam folder and mail logs before starting another test. YT News does not automatically retry.', 'yt-news'),
                ],
            ],
            'offline' => [
                'group' => 'delivery',
                'page' => 'yt-news-settings',
                'title' => __('How do I check a sample without sending anything?', 'yt-news'),
                'steps' => [
                    __('Open Settings → Email delivery → Offline checks and sample downloads. Leave preview@example.invalid in the test recipient field and choose Run local test.', 'yt-news'),
                    __('The local test prepares HTML and plain text. It makes no connection to the mail server and cannot tell you whether the server will accept mail.', 'yt-news'),
                    __('With WordPress mail selected, choose Download preview (.eml) to inspect the sample in a mail app. For your own draft, start in Newsletters instead.', 'yt-news'),
                ],
            ],
            'separate-smtp' => [
                'group' => 'delivery',
                'page' => 'yt-news-settings',
                'title' => __('When should I choose Dedicated SMTP?', 'yt-news'),
                'steps' => [
                    __('Choose this only if YT News needs a separate mail account. For an existing WordPress SMTP plugin, use WordPress mail.', 'yt-news'),
                    __('Ask the site administrator to configure YT_NEWS_SMTP_KEY on the server. Keep that key private. Open Settings → Email delivery → SMTP test settings.', 'yt-news'),
                    __('Enter the server name and login supplied by the provider. Choose STARTTLS on port 587 or TLS on port 465 as instructed by the provider. Save the settings.', 'yt-news'),
                    __('Leave both login fields blank to keep an existing login. Enter both again if you change the server or port. Saving alone does not test the connection.', 'yt-news'),
                ],
            ],
            'manage-lists' => [
                'group' => 'lists',
                'page' => 'yt-news-lists',
                'title' => __('How do I create or change a mailing list?', 'yt-news'),
                'steps' => [
                    __('Open Mailing lists. Enter a title such as “Garden news” and an optional description. Review the controller, language and consent notice, then choose Create list.', 'yt-news'),
                    __('Use View subscribers to see who is on the list. This view also includes pending and blocked addresses.', 'yt-news'),
                    __('For older lists without a notice, choose Add consent notice and save your changes. To rename a list that already has a notice, choose Edit and confirm its purpose is unchanged.', 'yt-news'),
                    __('Choose Archive when you no longer want to use a list. Its records remain available for review.', 'yt-news'),
                ],
            ],
            'consent-notice' => [
                'group' => 'subscribers',
                'page' => 'yt-news-lists',
                'title' => __('How do I write the consent notice for a list?', 'yt-news'),
                'steps' => [
                    __('Open Mailing lists. The consent notice is part of the new list form. For an existing list without one, choose Add consent notice.', 'yt-news'),
                    __('Check the name of the responsible person or organization. Choose English or Dutch and explain what readers will receive, how often and how to unsubscribe.', 'yt-news'),
                    __('Choose Create list or Save changes. To revise a published notice later, open Subscribers → Consent & Import and save a new version.', 'yt-news'),
                    __('Saving records the wording. Each subscriber still needs to agree to that version for that list.', 'yt-news'),
                ],
            ],
            'add-subscriber' => [
                'group' => 'subscribers',
                'page' => 'yt-news-subscribers',
                'title' => __('How do I add a subscriber to a list?', 'yt-news'),
                'steps' => [
                    __('Open Subscribers → All subscribers. If prompted, ask an administrator to choose Initialize subscriber storage.', 'yt-news'),
                    __('Enter an address you may store. Choose Add unverified subscriber to open its record. Only addresses ending in .invalid can take part in rehearsals.', 'yt-news'),
                    __('Under Overview, select an active list and choose Add to list (pending consent). To find the record again, filter by email, address type, status or list.', 'yt-news'),
                    __('Adding an address sends nothing. Confirm each subscription separately. One address counts once toward the 5,000 limit across all lists.', 'yt-news'),
                ],
            ],
            'import-csv' => [
                'group' => 'subscribers',
                'page' => 'yt-news-consent',
                'title' => __('How do I import a CSV file?', 'yt-news'),
                'steps' => [
                    __('Create one column headed email. Use one address per row, up to 100 data rows and 64 KiB. Check the Real address and Test address labels in the preview.', 'yt-news'),
                    __('Choose a list with a consent notice. Under Subscribers → Consent & Import, select the list and choose Open list.', 'yt-news'),
                    __('Select your file and choose Preview CSV. Check the result for each row. You can still cancel without saving anything.', 'yt-news'),
                    __('Within 30 minutes, choose Confirm import of new unverified subscribers. Existing addresses stay unchanged. Importing grants no consent and sends no email.', 'yt-news'),
                ],
            ],
            'request-confirmation' => [
                'group' => 'subscribers',
                'page' => 'yt-news-subscribers',
                'title' => __('How do I send a real confirmation email?', 'yt-news'),
                'steps' => [
                    __('For a YT Forms signup, open Subscribers → All subscribers → Form requests awaiting review. Open the subscriber and check the requested list. A form request expires after 48 hours.', 'yt-news'),
                    __('Start with your own inbox. Check the notice under Mailing lists and select a published page under Settings → Contact.', 'yt-news'),
                    __('Open Subscribers → All subscribers → Manage subscriber. Add the address to the requested list. Choose Set up confirmations if prompted.', 'yt-news'),
                    __('Under Confirm a subscription, open the list. Enter the sender name and email address. Choose Review confirmation email and check the actual sender, recipient and notice.', 'yt-news'),
                    __('Only if the person asked to join, tick the approval box and choose Send confirmation email. The link expires in 48 hours. Opening it alone leaves the subscription pending.', 'yt-news'),
                    __('The recipient reads the notice and chooses Confirm my subscription. Reopen the record to see Confirmed beside that list.', 'yt-news'),
                    __('Check spam and mail logs before trying again. A new request replaces the old link. Wait 15 minutes per list and allow up to three requests per address in 24 hours.', 'yt-news'),
                ],
            ],
            'confirm-subscription' => [
                'group' => 'subscribers',
                'page' => 'yt-news-subscribers',
                'title' => __('How do I test double opt-in without sending email?', 'yt-news'),
                'steps' => [
                    __('In Subscribers, choose Manage subscriber → Consent for a test address on a pending list with a saved notice. If prompted, ask an administrator to initialize local consent storage and enable request protection.', 'yt-news'),
                    __('Under the correct list, tick the agreement box and choose Create test confirmation link. Keep this link private. No email goes out.', 'yt-news'),
                    __('Choose Open test confirmation page, read the notice and choose Confirm test subscription. The link works once for up to 48 hours.', 'yt-news'),
                    __('Reopen Consent and look for Fixture grant current. This qualifies the list for a rehearsal only. You can request one link per list every 15 minutes and at most three per mailbox in 24 hours.', 'yt-news'),
                ],
            ],
            'queue-confirmation' => [
                'group' => 'subscribers',
                'page' => 'yt-news-subscribers',
                'title' => __('How do I rehearse a confirmation email?', 'yt-news'),
                'steps' => [
                    __('Open a pending test subscriber’s Consent tab. Select the agreement for a list with a current notice and choose Queue test confirmation.', 'yt-news'),
                    __('Save the private link immediately. You cannot retrieve it later from the queue. Choose Simulate confirmation now to process the test without sending email.', 'yt-news'),
                    __('The subscription stays pending until you open the private link and confirm. To inspect the email file on a different test, use Create test confirmation link and then Download confirmation email (.eml).', 'yt-news'),
                ],
            ],
            'unsubscribe-or-block' => [
                'group' => 'subscribers',
                'page' => 'yt-news-subscribers',
                'title' => __('How do I unsubscribe someone or block an address?', 'yt-news'),
                'steps' => [
                    __('Subscribers can open the unsubscribe link at the bottom of their confirmation email or on the page shown after confirmation. No login is needed. Opening the link changes nothing.', 'yt-news'),
                    __('Choose Unsubscribe from this list to keep other subscriptions. Unsubscribe from all newsletters also cancels pending requests and blocks this address across the site. Neither choice can be reversed here.', 'yt-news'),
                    __('If someone has lost the email or received an older one without a link, verify their request. As an administrator, open Subscribers → All subscribers → Manage subscriber → Overview. Choose Unsubscribe options beside the list and select only the option requested.', 'yt-news'),
                    __('For a test address ending in .invalid, open the Consent tab. Choose Create test unsubscribe link, then Open test unsubscribe page to practise.', 'yt-news'),
                    __('For a permanent block, open Overview → Email block. Check the address, confirm the global block and choose Block subscriber. This cannot be undone. Existing records remain.', 'yt-news'),
                ],
            ],
            'export-or-correct' => [
                'group' => 'subscribers',
                'page' => 'yt-news-subscribers',
                'title' => __('How do I export a subscriber’s data or correct an email address?', 'yt-news'),
                'steps' => [
                    __('In Subscribers, choose Manage subscriber → Privacy → Open privacy requests. If prompted, ask an administrator to enable privacy requests. Corrections also require the privacy journal under Reports.', 'yt-news'),
                    __('Choose Create data export request or, for an unverified address, Create correction request. Verify the person’s identity independently before marking the request as verified.', 'yt-news'),
                    __('For an export, choose Download private JSON (once). Keep the file private. The download authorization works only once.', 'yt-news'),
                    __('For a correction, use the same address type and choose Apply correction. The old address is blocked. The new record starts without lists or consent.', 'yt-news'),
                ],
            ],
            'erase-subscriber' => [
                'group' => 'subscribers',
                'page' => 'yt-news-subscribers',
                'title' => __('How do I permanently erase a blocked subscriber?', 'yt-news'),
                'steps' => [
                    __('Open Manage subscriber → Privacy for the blocked address. Ask an administrator to check re-import protection, back up the private key separately and enable the privacy journal in Reports.', 'yt-news'),
                    __('Choose Open privacy requests → Create erasure request. Verify the person’s identity independently before approving the request. Respect any retention hold.', 'yt-news'),
                    __('Erasure removes the address, list associations and consent history. Saved test audiences containing this subscriber become unusable. A fingerprint prevents re-import, and minimal request history remains.', 'yt-news'),
                    __('Check these consequences, tick the permanent removal box and confirm erasure. This cannot be undone.', 'yt-news'),
                ],
            ],
            'prepare-campaign' => [
                'group' => 'campaigns',
                'page' => 'yt-news-campaigns',
                'title' => $advanced ? __('How do I create a campaign from a newsletter?', 'yt-news')
                    : __('How do I go from a newsletter to selecting recipients?', 'yt-news'),
                'steps' => $advanced ? [
                    __('A newsletter is the draft you edit. A campaign keeps a copy of one revision with a delivery method and the recipients you select.', 'yt-news'),
                    __('Open Campaigns → New campaign. Choose a draft and select Review newsletter. If setup is required, ask an administrator to choose Set up campaigns.', 'yt-news'),
                    __('Check the saved copy, choose a delivery method and select Create campaign. This saves the copy without sending email.', 'yt-news'),
                    __('Choose your lists and review the subscribers. To come back later, go to Campaigns → Open campaign. Use Review and send for the separate confirmation.', 'yt-news'),
                ] : [
                    $drafts
                        ? __('Open Newsletters → Drafts and choose Preview email. Check the message, revision and delivery method. Sending yourself a test is optional.', 'yt-news')
                        : __('Open Newsletters. Under Saved mailings, select the draft and choose Review newsletter. Check the subject and delivery method.', 'yt-news'),
                    $drafts
                        ? __('Choose Select recipients. On first use, an administrator may see Set up and select recipients instead.', 'yt-news')
                        : __('Choose Select recipients. Ask an administrator to complete the setup if prompted.', 'yt-news'),
                    __('YT News saves a private copy under Saved mailings. You can return to it later with Open mailing. No email goes out.', 'yt-news'),
                    __('Edits to the draft leave that copy unchanged. To use a newer version, select recipients again from the updated newsletter.', 'yt-news'),
                ],
            ],
            'campaign-audience' => [
                'group' => 'campaigns',
                'page' => 'yt-news-campaigns',
                'title' => __('How do I choose lists and check who qualifies?', 'yt-news'),
                'steps' => [
                    __('Under Select recipients, choose up to 10 active lists with a published consent notice. If needed, ask an administrator to choose Set up recipient selection.', 'yt-news'),
                    __('Choose Review subscribers to see who qualifies now. This private view requires permission to prepare mailings, manage subscribers and review consent. It sends nothing and saves no addresses.', 'yt-news'),
                    __('Use Eligible or Excluded to check each address. One confirmed subscription to a selected list is enough. An address confirmed on several lists counts once. The limit is 1,000 eligible subscribers.', 'yt-news'),
                    __('Check the reason beside each list. A changed consent notice needs a new confirmation. Respect unsubscribes and blocks. Choose Change lists to adjust the selection.', 'yt-news'),
                    __('Choose Save selection to keep all eligible subscribers, even when you are looking at a single page or the Excluded filter. If the selection changed while you were reviewing it, refresh and check again.', 'yt-news'),
                    $advanced
                        ? __('Go to Campaigns → Open campaign and choose a saved selection. Use Check again to see the latest subscription counts.', 'yt-news')
                        : __('Under Newsletters → Saved mailings, open the mailing and choose a saved subscriber selection. It checks consent and unsubscribes each time you open it. Choose Check again to refresh the counts.', 'yt-news'),
                    __('Someone who left one list may still qualify through another. New subscribers stay outside the saved selection. Choose Review current subscribers and save a new selection after changes. Saving never approves or sends a newsletter.', 'yt-news'),
                    __('With an unchanged selection, you can send yourself a test of the saved copy. Then choose Review and send. Only an administrator can confirm a real send to one subscriber or a group of up to 1,000.', 'yt-news'),
                    __('For 1 to 1,000 subscribers, choose Review saved selection. Check the addresses in alphabetical order before confirming. A subscriber on several lists receives one copy.', 'yt-news'),
                    __('For a rehearsal, choose Review test recipients. Only test addresses ending in .invalid with verified consent count here.', 'yt-news'),
                    __('Choose Save recipients. If you can approve rehearsals, continue to step 4, Rehearse. To return later, open the saved mailing and look under Previous selections.', 'yt-news'),
                ],
            ],
            'send-campaign' => [
                'group' => 'campaigns',
                'page' => 'yt-news-campaigns',
                'title' => __('How do I send myself a test of a saved mailing?', 'yt-news'),
                'steps' => [
                    $advanced
                        ? __('After Save selection, expand Send a test of this mailing. You can also use Campaigns → Open campaign before selecting lists.', 'yt-news')
                        : __('After Save selection, expand Send a test of this mailing. You can also find this option before you choose any lists under Newsletters → Saved mailings → Open mailing.', 'yt-news'),
                    __('Check the subject and delivery method. The test uses the saved copy, even if the draft or site default has changed.', 'yt-news'),
                    __('Enter one address you control and choose Review test email. Check the sender, recipient and both versions of the saved message under HTML and Plain text.', 'yt-news'),
                    __('To open the reviewed copy in your mail app, choose Download test email (.eml). Keep the file private. You can cancel after downloading without sending anything.', 'yt-news'),
                    __('To send the test, tick the box and choose Send one test email. If you started from a saved selection, you return there to continue with Review and send.', 'yt-news'),
                ],
            ],
            'single-delivery' => [
                'group' => 'campaigns',
                'page' => 'yt-news-campaigns',
                'title' => __('How do I send the newsletter to one subscriber?', 'yt-news'),
                'steps' => [
                    __('In Drafts, choose Preview email and then Select recipients. Pick your lists, choose Review subscribers and choose Save selection. For your first send, use a confirmed address you control.', 'yt-news'),
                    __('To try the saved copy in your own inbox, choose Send a test of this mailing. You can skip the test and choose Review and send.', 'yt-news'),
                    __('Check the message, subject, sender, reply address and lists. Your mail plugin may change the sender. If the selection contains several people, open Choose one subscriber and enter the exact address.', 'yt-news'),
                    __('Tick the approval box if shown. For a single saved subscriber, choose Review saved selection. For a typed address, choose Continue to confirmation. Keep the page open while YT News checks consent.', 'yt-news'),
                    __('Check the recipient, subject, sender, reply address and delivery method. Choose Back without sending to cancel. The review expires after ten minutes.', 'yt-news'),
                    __('To send the real newsletter, tick the box and choose Send newsletter to one subscriber. YT News checks consent again. The email includes personal unsubscribe links.', 'yt-news'),
                    __('Reopen the mailing to see the result. Acceptance means the mail service took the message for processing. If the result is uncertain, check the mail log. Sending to one person closes the mailing, even if the attempt fails. No other subscribers receive it.', 'yt-news'),
                ],
            ],
            'group-delivery' => [
                'group' => 'campaigns',
                'page' => 'yt-news-campaigns',
                'title' => __('How do I send the newsletter to a small group?', 'yt-news'),
                'steps' => [
                    __('Choose Review and send. To include everyone in a saved selection of up to 1,000 subscribers, tick the approval box if shown and choose Review saved selection. The automatic checks send nothing.', 'yt-news'),
                    __('For a smaller group or a different order, expand Send to a small group. Enter 2 to 1,000 confirmed addresses, one per line. Tick the approval box if shown and choose Review group delivery.', 'yt-news'),
                    __('With the default limits, allow about an hour to check 1,000 subscribers and another hour for delivery. Confirm within ten minutes after the checks. For groups over 100, automatic delivery can continue for up to two hours while batches keep progressing.', 'yt-news'),
                    __('Check the sender and every selected address. Choose Back without sending to cancel. To send, tick the box and choose the button showing the number of subscribers. Each copy has personal unsubscribe links.', 'yt-news'),
                    __('Keep the page open for groups larger than five. YT News sends up to five copies at a time and shows progress after each batch. At the site limit, the page shows when delivery can continue. Pause delivery stops the next batch. Without JavaScript, confirm each batch separately.', 'yt-news'),
                    $advanced
                        ? __('Open Campaigns → Open campaign to see each result. After a pause, only the original sender can choose Review remaining recipients and confirm the unsent copies.', 'yt-news')
                        : __('Open Newsletters → Saved mailings → Open mailing to see each result. After a pause, only the original sender can choose Review remaining recipients and confirm the unsent copies.', 'yt-news'),
                    __('The results follow the order you confirmed. Choose View recipients and results to check addresses while the approval is current. If the mail service reports a failure or a result is uncertain, delivery stops. Check the mail log.', 'yt-news'),
                ],
            ],
            'delivery-readiness' => [
                'group' => 'campaigns',
                'page' => 'yt-news-campaigns',
                'title' => __('What happens when I choose Review and send?', 'yt-news'),
                'steps' => [
                    __('You can review the saved newsletter before you confirm anything. Once you continue, YT News checks consent, the sender, both email formats and the personal unsubscribe links automatically.', 'yt-news'),
                    __('If an address no longer qualifies, review the current subscribers. Never add someone back just to pass a check. If the message or audience needs to change after approval, start again from the draft preview.', 'yt-news'),
                    __('A test email lets you check your inbox. The automatic checks send nothing. For more detail on an approved mailing, open Advanced checks → Check delivery readiness.', 'yt-news'),
                    __('To close the page after confirmation, expand Send in the background or schedule for later. Choose the next batch or enter a future time in the site time zone. Check the recipients, tick the box and choose Queue newsletter. This authorizes real email.', 'yt-news'),
                    __('Reopen the saved mailing to check progress, pause delivery or cancel the remaining copies. Only the original sender can resume. A quiet site can run late. If a result is uncertain, check the mail log before taking further action.', 'yt-news'),
                ],
            ],
            'check-group' => [
                'group' => 'campaigns',
                'page' => 'yt-news-campaigns',
                'title' => __('How can I check a small group without sending email?', 'yt-news'),
                'steps' => [
                    __('Save a selection with at least two confirmed subscribers. On Review and send, expand Advanced checks. Set up newsletter approvals if prompted, review the newsletter and choose Approve newsletter.', 'yt-news'),
                    $advanced
                        ? __('In Campaigns, open the approved campaign and find Check a small group under Advanced checks.', 'yt-news')
                        : __('In Newsletters → Saved mailings, open the approved mailing and expand Advanced checks → Check a small group.', 'yt-news'),
                    __('Enter two to five different subscriber addresses, one per line. Choose Review group and check the addresses. Choose Check group to simulate delivery. This uses the shared sending limit. Nobody receives email.', 'yt-news'),
                    __('Large checks can pause between subscribers. Choose Continue group check to resume. If a time is shown, wait until then. If you close the page, review the same group again. Completed checks count toward the full newsletter and are skipped automatically.', 'yt-news'),
                    __('If a result is uncertain, review the delivery queue before continuing. For a real delivery, choose Review and send and confirm the recipients separately.', 'yt-news'),
                ],
            ],
            'delivery-queue' => [
                'group' => 'campaigns',
                'page' => 'yt-news-campaigns',
                'title' => __('Why is YT News waiting before I can confirm?', 'yt-news'),
                'steps' => [
                    __('Keep the page open. YT News checks up to 20 subscribers at a time. A larger selection takes longer, even when you plan to send to just one person.', 'yt-news'),
                    __('YT News shares one sending limit across all mailings, test emails and confirmation emails on this site. The defaults are 20 attempts in the last 60 seconds and 1,000 in the last hour. A site may have different limits.', 'yt-news'),
                    $advanced
                        ? __('Automatic checks also count towards these limits. If you close the page, open Campaigns → Open campaign and return to Review and send.', 'yt-news')
                        : __('Automatic checks also count towards these limits. YT News waits until space is available. If you close the page, open Newsletters → Saved mailings → Open mailing and return to Review and send.', 'yt-news'),
                    __('Set up delivery queue, Prepare delivery queue and Check queue are available under Advanced checks for troubleshooting. YT News handles these steps for you during normal use.', 'yt-news'),
                    __('A reader can leave one list and still qualify through another list in the original selection. If they leave both before their turn, they are skipped.', 'yt-news'),
                    __('If a check stops, follow the instructions on screen. Reopening the mailing shows the result of any real send. Never repeat a send when the result is uncertain.', 'yt-news'),
                ],
            ],
            'campaign-eml' => [
                'group' => 'campaigns',
                'page' => 'yt-news-campaigns',
                'title' => __('How do I open a saved mailing in my mail app?', 'yt-news'),
                'steps' => [
                    $advanced
                        ? __('Go to Campaigns → Open campaign and expand Download preview (.eml).', 'yt-news')
                        : __('Go to Newsletters → Saved mailings, choose Open mailing and expand Download preview (.eml).', 'yt-news'),
                    __('Keep the fictional test recipient. Choose Download test email (.eml) and open the file privately. This download sends nothing.', 'yt-news'),
                    __('The file contains the saved copy. Later edits to the draft only appear if you select recipients again from the updated newsletter.', 'yt-news'),
                ],
            ],
            'approve-campaign' => [
                'group' => 'campaigns',
                'page' => 'yt-news-campaigns',
                'title' => __('How do I approve a rehearsal and choose a time?', 'yt-news'),
                'steps' => [
                    __('Start with at least one eligible test recipient. A rehearsal simulates delivery without sending email to anyone.', 'yt-news'),
                    __('On first use, an administrator chooses Set up and review rehearsal. The review opens with the time set to At approval. Choose Change rehearsal time to pick a later time.', 'yt-news'),
                    __('When the time field appears, leave it blank to use the time of approval or enter a future time in the site’s time zone. Choose Review rehearsal.', 'yt-news'),
                    __('Check the message, sender, recipients, delivery method, time and any warnings. Tick the confirmation box and choose Approve rehearsal. Queuing is a separate step.', 'yt-news'),
                ],
            ],
            'run-rehearsal' => [
                'group' => 'campaigns',
                'page' => 'yt-news-campaigns',
                'title' => __('How do I run, pause or stop a rehearsal?', 'yt-news'),
                'steps' => [
                    __('Open the approved mailing. On first use, an administrator chooses Set up and queue rehearsal. Once the queue is set up, choose Queue rehearsal.', 'yt-news'),
                    $advanced
                        ? __('To resume a rehearsal, choose Campaigns → Open campaign. When the approved time arrives, choose Simulate next batch and check the remaining count.', 'yt-news')
                        : __('To resume an earlier rehearsal, open Newsletters → Saved mailings → Open mailing and check the queue. When the approved time arrives, choose Simulate next batch and check how many recipients remain.', 'yt-news'),
                    __('Rehearsals are manual by default. Turning on automatic rehearsals covers all queued rehearsals on this site. Each newsletter simulation has its own controls.', 'yt-news'),
                    __('Pause rehearsal preserves pending work. Review it before choosing Resume rehearsal. Stop rehearsal permanently cancels the remaining work.', 'yt-news'),
                ],
            ],
            'automatic' => [
                'group' => 'campaigns',
                'page' => 'yt-news-campaigns',
                'title' => __('How do I run rehearsals automatically?', 'yt-news'),
                'steps' => [
                    __('After setting up the queue, open a saved mailing and find Automatic rehearsals across this site. Check all queued mailings and test confirmations first. This setting also applies to future queues.', 'yt-news'),
                    __('Confirm the scope and choose Turn on automatic rehearsals. You still need to queue each approved audience. No email goes out.', 'yt-news'),
                    __('Check the last result and next planned check in the saved mailing. WordPress runs these checks through WP-Cron. A quiet site may run them late.', 'yt-news'),
                    __('Use Pause rehearsal for one mailing or Turn off automatic rehearsals to return the whole site to manual processing.', 'yt-news'),
                ],
            ],
            'reports' => [
                'group' => 'reports',
                'page' => 'yt-news-activity',
                'title' => __('What can I check in Reports?', 'yt-news'),
                'steps' => [
                    __('Open Reports for recent consent tests and privacy operations. The entries omit subscriber identities.', 'yt-news'),
                    ... (NewsletterDeliveryHistory::allowed() ? [
                        __('Open Newsletter deliveries to review up to ten mailings. Group deliveries show a result for each recipient. Expand Earlier attempts for older results or open a result to check the original mailing.', 'yt-news'),
                        __('Accepted by mail service does not confirm inbox delivery. If a result is uncertain or missing, check the mail log before taking further action. Opening Reports never sends another copy.', 'yt-news'),
                    ] : []),
                    __('Administrators can open Recent email tests → View test history to check the past hour. Accepted means the mail service took the message for processing. Local checks send nothing.', 'yt-news'),
                    $mailings && Access::can(Access::CONTROL)
                        ? __('Under Rehearsal results, choose View report for a queued mailing. The recipient total counts each person once. Simulated attempts include retries. Excluded recipients no longer qualified when checked again.', 'yt-news')
                        : __('To see rehearsal results, you also need permission to prepare mailings and approve rehearsals.', 'yt-news'),
                    __('A rehearsal sends no email. Open rehearsal takes you back to its queue. From there, View report returns to the results.', 'yt-news'),
                ],
            ],
            'journal' => [
                'group' => 'reports',
                'page' => 'yt-news-activity',
                'title' => __('When do I need the privacy journal?', 'yt-news'),
                'steps' => [
                    __('In Reports, open Privacy journal. If prompted, choose Enable privacy journal before correcting or erasing addresses or changing retention settings.', 'yt-news'),
                    __('Check the recorded actions and the available space. If the journal is full, review any holds and outstanding requests before considering cleanup.', 'yt-news'),
                ],
            ],
            'contact' => [
                'group' => 'settings',
                'page' => 'yt-news-settings&section=contact',
                'title' => __('Where can subscribers get help with an expired link?', 'yt-news'),
                'steps' => [
                    __('Publish a public contact page on your site with instructions for subscribing, unsubscribing and requesting help when a link expires.', 'yt-news'),
                    __('In Settings → Contact, select the page and choose Save contact page. Verify that visitors can open it without signing in.', 'yt-news'),
                    __('If no suitable page is selected, visitor pages link to the site homepage.', 'yt-news'),
                ],
            ],
            'retention' => [
                'group' => 'settings',
                'page' => 'yt-news-settings&section=retention',
                'title' => __('How do I review older records and expired links?', 'yt-news'),
                'steps' => [
                    __('In Settings → Retention, set the review periods for unconfirmed profiles, withdrawals, blocks and closed requests. Check whether each field uses days or months.', 'yt-news'),
                    __('Confirm and choose Save review periods. Choose Review old records to inspect the results. Saving these periods deletes nothing and leaves blocks in place.', 'yt-news'),
                    __('Enable hourly housekeeping is optional. It clears expired codes and temporary records. Subscriber profiles and consent history remain in place.', 'yt-news'),
                ],
            ],
            'diagnostics' => [
                'group' => 'tools',
                'page' => 'yt-news-diagnostics',
                'title' => __('How do I investigate a setup warning?', 'yt-news'),
                'steps' => [
                    __('Open Tools → Diagnostics. “Not initialized” means that setup is incomplete. “Not checked” means the check could not run. Review any item marked “Needs attention”.', 'yt-news'),
                    __('Check the affected tab for setup instructions. Choose Refresh checks after correcting a setting. Do not remove existing tables to clear a warning.', 'yt-news'),
                    __('For support, choose Copy diagnostic report or View diagnostic report. Share the check results only. Keep passwords, private links and subscriber data to yourself.', 'yt-news'),
                ],
            ],
            'consent-test' => [
                'group' => 'tools',
                'page' => 'yt-news-consent-test',
                'title' => __('How do Consent Test and Local Consent differ?', 'yt-news'),
                'steps' => [
                    __('Consent Test is a separate practice exercise. Choose an unverified .invalid address with a list and a consent notice. Under Overview, expand Development tools → Open consent test.', 'yt-news'),
                    __('Tick the agreement box, choose Generate test confirmation token and copy the code. Paste it under the same list within 15 minutes and choose Simulate confirmation.', 'yt-news'),
                    __('To try the visitor’s confirmation and unsubscribe pages, open the subscriber’s Consent tab. This uses Local Consent. Both exercises use fictional records.', 'yt-news'),
                ],
            ],
            'restore' => [
                'group' => 'tools',
                'page' => 'yt-news-tools',
                'title' => __('What does a restore hold do?', 'yt-news'),
                'steps' => [
                    __('Open Tools → Maintenance → Backup and restore. A hold pauses simulations, rehearsals, queued confirmations and test downloads. Visitors can still unsubscribe.', 'yt-news'),
                    __('Before copying a site, have the administrator follow the backup procedure in the plugin readme. If the hold is available, choose Place restore hold first. Preserve the matching private marker with the backup.', 'yt-news'),
                    __('Keep a restored site isolated while reviewing attempts, withdrawals and erasures. Leave the hold active if any evidence is missing. Release it only after completing both checks. Automatic rehearsals remain off.', 'yt-news'),
                ],
            ],
        ];
    }
}
