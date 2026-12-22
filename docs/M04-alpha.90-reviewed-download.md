# M04 · Alpha 90 · Download the reviewed test email

22 December 2026 · WordPress plugin `0.1.0-alpha.90`

**Download test email (.eml)** on the [review page](M04-alpha.89-test-review.md) lets you check the test in your mail app before you decide whether to send it. The file uses the sender and reply address shown during review, including any sender enforced by a supported WordPress mail plugin.

Install over Alpha 89 and reopen the review page. Your saved mail setup, drafts, saved mailings and subscribers stay in place. There are no new permissions, tables or scheduled jobs. Subscriber delivery and automatic subscription confirmations remain disabled.

## Try it without sending

1. Leave your mail plugin enabled. In **YT News → Newsletters → Drafts**, open **Preview email → Send a test of this draft**. Enter one address you control and choose **Review test email**.
2. Check the recipient, subject and sender. Below the preview, choose **Download test email (.eml)**. Leave the approval box unchecked.
3. Open the file in a compatible mail app. Compare the subject and footer with the review. Keep the file private because it contains both email addresses.
4. Choose **Cancel** to return without sending. To request an actual test instead, use the separate approval box and **Send one test email**.

For a saved mailing, use **Newsletters → Saved mailings → Open mailing → Send a test of this mailing**. For the garden sample, use the one-time test under **Settings → Email delivery**. If the mail method is unavailable or you prefer fictional addresses, you can still use **Test in a mail app (.eml)** on the draft preview where available.

## What the file contains

The file includes both HTML and plain text, whichever view was open. The subject starts with **[YT News test]**. The browser replaces pictures with descriptions and disables links. The file keeps the original image references and article links, so your mail app may fetch images. Unsubscribe links stay inactive.

Downloading makes no mail connection and does not approve a send. The file carries a private preview identifier and the original form time. A separately approved test has its own message identifier and transport headers. A successful download says nothing about delivery to an inbox.

## Limits and changes

The first download uses one of the shared five slots per minute and fifty per hour. Repeating the same download from that review reuses the slot, including when the allowance is full. A send uses a separate slot. [Recent email tests](M04-alpha.88-email-results.md) counts the download toward usage without showing it as a mail attempt.

The original 15-minute window applies. Reopen the form if you edit a draft or change its images or mail settings. A saved mailing continues to use its saved version and method. To use later edits, start from the updated draft.

## Implementation and verification

The [review](../yt-news/includes/class-wordpress-trial.php) issues separate signed forms for downloading and sending. The server rebuilds the test from the reviewed source, checks access, content, settings and expiry, then [reserves the file](../yt-news/includes/class-delivery-test.php) with the same source checks as the send. The file and send use distinct receipts. No new address, content or login fields are stored in the receipt history.

The [download tests](../tests/editor/review-download.py) compare the decoded bodies with a local WordPress handoff, check signature separation, exercise failed writes and both allowance windows, and replay the file before and after sending. Browser checks cover draft and saved mailing downloads, a second download, approval remaining unchecked and cancellation. The WP Mail SMTP Lite 4.11.0 fixture checks a forced sender. Dedicated SMTP is tested using simulated DNS and sockets.

The isolated environment used WordPress 7.0, PHP 8.4.27, MySQL 8.4.13 and YOOtheme Pro 5.0.59. Chromium covered English desktop and Dutch touch layouts, with a separate English phone layout for WP Mail SMTP. No live site was changed or external mail sent. Physical iPhone rendering, mail app behavior and live provider delivery remain unverified.

| Checks | Passed |
| --- | ---: |
| Reviewed file, matching message bodies, approval, replay, permissions and limits | 41 |
| Email history, Alpha 89 results, access, privacy and time limits | 21 |
| Email history links, local time and desktop and mobile layouts | 10 |
| Saved and alternative mail methods, access and sender settings | 20 |
| Mail status on English desktop and Dutch mobile layouts | 10 |
| Delivery settings, login protection and local tests | 69 |
| WordPress test reviews, HTML and plain text, approval, time zone and plugin callbacks | 104 |
| Dedicated SMTP settings and reviewed downloads upgraded from Alpha 89 | 19 |
| Offline previews and one-time draft tests | 96 |
| Message headers, recipients and content checks | 34 |
| Rehearsal report navigation, permissions, privacy and isolation | 26 |
| Report links and layout in English and Dutch | 19 |
| Report outcomes and unfinished rehearsals upgraded from Alpha 89 | 21 |
| Queue history, batch planning, failure outcomes and recovery | 316 |
| Rehearsal approval, eligibility, timing, holds and upgrade from Alpha 89 | 85 |
| First-use queue setup, replay and access | 20 |
| Review, approval, queuing and manual simulation in the browser | 23 |
| Queue navigation, saved selections and batch processing | 25 |
| Newsletter preview through saved recipients and reopening on desktop and mobile | 57 |
| Navigation, permissions and Help | 121 |
| Saved mailings, browser reviews and repeated downloads from drafts and mailings | 121 |
| WP Mail SMTP Lite 4.11.0 with sender overrides and file comparison | 55 |
| HTML, plain text, language and size limits | 127 |
| WordPress lifecycle and Alpha 89 in-place upgrade | 60 |
| **Total** | **1500** |

All 130 PHP files passed syntax checks. The Dutch catalog compiled with format checks for 1,618 messages. The Dutch mobile draft checks also passed at 320 and 430 pixels. These repeats are excluded from the total. The installer contains the 90 plugin files under `yt-news/`. See the [test instructions](../tests/editor/README.md) for reproduction.

Installer SHA-256 `92e17bc2c298174054a788bde665d8cb4043af638873b87d17e5135e0455c1f1`.
