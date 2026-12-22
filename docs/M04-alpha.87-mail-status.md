# M04 · Alpha 87 · Email test status

22 December 2026 · WordPress plugin `0.1.0-alpha.87`

On **YT News → Settings → Email delivery**, **Saved default** shows the current choice for new mailings. The status tells you whether you can open a one-time test form. A blocked test now explains why at the top of the page. You can check this without sending a message.

Install over Alpha 86. Your existing mail settings, saved mailings, rehearsals and reports stay in place. The update adds no database tables, scheduled work or permissions. Subscriber delivery and automatic confirmation emails remain disabled.

## Check your setup

1. Leave the site’s usual mail plugin enabled. If it handles WordPress mail, keep **WordPress mail** selected. Leave the separate SMTP login fields blank.
2. Under **Saved default**, check the method and the explanation. With WP Mail SMTP and its supported **Other SMTP** configuration, the status identifies which sender fields the plugin controls. If another plugin sets the sender during review, check it on the review screen.
3. Expand **Dedicated SMTP status** or **WordPress mail status** to inspect the alternative. Opening that section leaves the default and the test form unchanged. To change the default, choose a method and save it first. A saved mailing keeps its original method.
4. If you see **Test form available**, you can expand the one-time test, enter one inbox you control and choose **Review test email**. Cancel to finish without sending anything. Only a separate, explicit approval can start an attempt.

If **Test unavailable** appears, follow the explanation under the method. For example, YT News respects a pause in WP Mail SMTP. A separate SMTP login saved for offline use needs a server and matching credentials before a real test. An unavailable method never triggers an automatic switch. For a local check, use **Offline checks and sample downloads** when available.

## What the status checks

The saved method uses the same configuration check as its form. The alternative is informational and cannot authorize a test. Only administrators with setup, credential and email test access see the summary. A restore hold keeps the settings locked.

The summary omits sender values, server names, account names, passwords, keys and recipient addresses. The actual review still shows the details needed for approval. Opening Settings does not call the mail transport, look up the relay or test a login. Configuration can change, so YT News checks the method again at review and confirmation. Inbox delivery can only be confirmed by checking the receiving mailbox.

## Isolated verification

The integration tests used WordPress 7.0, PHP 8.4.27, MySQL 8.4.13 and YOOtheme Pro 5.0.59 for the editor workflows. Chromium exercised a 1,366-pixel English desktop and a 390-pixel Dutch touch layout. WP Mail SMTP Lite 4.11.0 ran with a local recorder. Dedicated SMTP used simulated DNS and a socket stub. No external email was sent and no live website was changed. Physical iPhone rendering and live provider delivery remain unverified.

| Checks | Passed |
| --- | ---: |
| Saved and alternative mail methods, access and sender settings | 20 |
| Mail status on English desktop and Dutch mobile layouts | 10 |
| Delivery settings, login protection and local tests | 69 |
| WordPress one-time tests and plugin callbacks | 91 |
| Dedicated SMTP settings upgraded from Alpha 86 | 17 |
| Offline previews and one-time draft tests | 88 |
| Message headers, recipients and content checks | 34 |
| Rehearsal report navigation, permissions, privacy and isolation | 26 |
| Report links and layout in English and Dutch | 19 |
| Report outcomes and unfinished rehearsals upgraded from Alpha 86 | 21 |
| Queue history, batch planning, failure outcomes and recovery | 316 |
| Rehearsal approval, eligibility, timing, holds and upgrade from Alpha 86 | 85 |
| First-use queue setup, replay and access | 20 |
| Review, approval, queuing and manual simulation in the browser | 23 |
| Queue navigation, saved selections and batch processing | 25 |
| Newsletter preview through saved recipients and reopening on desktop and mobile | 57 |
| Navigation, permissions and Help | 118 |
| Existing mailings, test reviews and offline message downloads | 93 |
| WP Mail SMTP Lite 4.11.0 with sender overrides | 46 |
| HTML, plain text, language and size limits | 127 |
| WordPress lifecycle and Alpha 86 in-place upgrade | 60 |
| **Total** | **1365** |

All 129 PHP files passed syntax checks. The Dutch catalog compiled with format checks for 1,594 messages. The installer contains the 89 plugin files under `yt-news/`. See the [test instructions](../tests/editor/README.md) for reproduction.

Installer SHA-256 `a8769d8380bd6d4a4757f24aa859d1ed12faaa8f011ae9f5e6aa4ce53feb91a7`.
