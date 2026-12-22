# M04 · Alpha 89 · Review a test email in HTML and plain text

22 December 2026 · WordPress plugin `0.1.0-alpha.89`

The final review shows the test copy with the sender that will appear in its footer. If your mail plugin supplies a different name or address, you can see it in the message before deciding whether to send. The same review is available for a saved draft, a saved mailing and the sample in Settings.

Install over Alpha 88. Your existing mail setup, drafts, saved mailings and [recent email tests](M04-alpha.88-email-results.md) stay in place. The update adds no tables, scheduled tasks or permissions. Subscriber delivery and automatic confirmation emails remain disabled.

## Try it without sending

1. Leave the site's usual mail plugin enabled. In **YT News → Newsletters → Drafts**, choose **Preview email → Send a test of this draft**. Enter one address you control. With WP Mail SMTP, check any sender fields that the plugin supplies.
2. Choose **Review test email**. Check the subject, recipient and delivery method. **Confirm before** shows when the original 15-minute form expires, using the WordPress site clock and its UTC offset.
3. In **HTML**, scroll inside the preview to check the layout and sender details at the bottom. Switch to **Plain text** to check the reading order and article addresses. On a keyboard, focus the format selector with Tab and use the arrow keys to switch.
4. Choose **Cancel** to return to the original draft. Opening the review or switching formats uses no test slots. Only approving and choosing **Send one test email** requests a real test.

For an earlier mailing, choose **Newsletters → Saved mailings → Open mailing → Send a test of this mailing**. For the garden sample, open **Settings → Email delivery** and expand the one-time test.

## Why an image can look different

The review replaces pictures with descriptions and disables links. This keeps the browser from contacting image hosts or opening article pages during review. The test email keeps the article links and image references, so the recipient’s mail app can load pictures. Unsubscribe links remain inactive in the test. Mail apps may render the layout differently.

Both views use the same temporary copy that goes through approval. The [review screen](../yt-news/includes/class-wordpress-trial.php) uses the [existing preview isolation](../yt-news/includes/class-newsletter-preview.php) for the HTML. It renders the text separately and keeps the format selector outside the approval form. Changing views needs no JavaScript or second request. The review carries over the renderer’s size warning when the message approaches the HTML limit.

The one-time test still checks the sender, recipient, content, approved method and expiry at confirmation. Changing the format cannot approve a test, extend its deadline or change what the mailer receives. Saved work and subscriber selections remain separate from the test.

## Isolated verification

The test environment used WordPress 7.0, PHP 8.4.27 and MySQL 8.4.13 with YOOtheme Pro 5.0.59 for the editor workflows. Chromium exercised an English desktop and a 390-pixel Dutch touch layout, plus WP Mail SMTP Lite 4.11.0 on a 390-pixel English layout. The Dutch draft review also passed at widths of 320 and 430 pixels. These two extra runs repeat the same checks and are excluded from the total below. Separate checks covered a site time zone of UTC+05:45, a sender changed by WordPress, two simultaneous approvals and the Alpha 88 upgrade.

WordPress mail and WP Mail SMTP used local recorders. Dedicated SMTP used simulated DNS and sockets. No external email was sent and no live site was changed. A physical iPhone, inbox rendering and delivery through a live provider remain unverified.

| Checks | Passed |
| --- | ---: |
| Email history, Alpha 88 results, access, privacy and time limits | 21 |
| Email history links, local time and desktop and mobile layouts | 10 |
| Saved and alternative mail methods, access and sender settings | 20 |
| Mail status on English desktop and Dutch mobile layouts | 10 |
| Delivery settings, login protection and local tests | 69 |
| WordPress test reviews, HTML and plain text, approval, time zone and plugin callbacks | 104 |
| Dedicated SMTP settings upgraded from Alpha 88 | 17 |
| Offline previews and one-time draft tests | 90 |
| Message headers, recipients and content checks | 34 |
| Rehearsal report navigation, permissions, privacy and isolation | 26 |
| Report links and layout in English and Dutch | 19 |
| Report outcomes and unfinished rehearsals upgraded from Alpha 88 | 21 |
| Queue history, batch planning, failure outcomes and recovery | 316 |
| Rehearsal approval, eligibility, timing, holds and upgrade from Alpha 88 | 85 |
| First-use queue setup, replay and access | 20 |
| Review, approval, queuing and manual simulation in the browser | 23 |
| Queue navigation, saved selections and batch processing | 25 |
| Newsletter preview through saved recipients and reopening on desktop and mobile | 57 |
| Navigation, permissions and Help | 118 |
| Saved mailings, draft and mailing reviews in both formats, offline downloads | 107 |
| WP Mail SMTP Lite 4.11.0 with sender overrides | 53 |
| HTML, plain text, language and size limits | 127 |
| WordPress lifecycle and Alpha 88 in-place upgrade | 60 |
| **Total** | **1432** |

All 130 PHP files passed syntax checks. The Dutch catalog compiled with format checks for 1,614 messages. The installer contains the 90 plugin files under `yt-news/`. See the [test instructions](../tests/editor/README.md) for reproduction.

Installer SHA-256 `0e16bf60b698a9019034f696f62224cc190224b0796b61b28118c4d674122c59`.
