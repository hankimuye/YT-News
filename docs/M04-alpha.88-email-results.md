# M04 · Alpha 88 · Recent email tests

22 December 2026 · WordPress plugin `0.1.0-alpha.88`

You can now check the outcome of a test email after its notice disappears. **YT News → Reports → Recent email tests** covers the last hour of activity across the site. The same report opens from **Settings → Email delivery** and from the result notice after a one-time draft or saved mailing test.

Install over Alpha 87 and keep the current mail setup. The report can read results from the previous version immediately. This release adds no database tables, permissions or scheduled jobs. Subscriber delivery and automatic confirmation emails remain disabled.

## Try it without sending mail

1. Open **Settings → Email delivery**. Leave your usual WordPress mail plugin enabled. Check the [saved method](M04-alpha.87-mail-status.md).
2. Expand **Offline checks and sample downloads**, keep the suggested fictional address and choose **Run local test**. This prepares a sample on the site and consumes one test slot.
3. Choose **Recent email tests**, then **View test history**. Look for a local check with the saved method and start time. Times follow the WordPress site time zone. Reloading the page uses no additional slots.
4. Choose **Email delivery settings** to return. If you already ran a one-time test during the past hour, you can open the report directly and skip the local test.

## Reading the report

| Result | Meaning |
| --- | --- |
| Accepted | The mail service accepted the message for processing. Check the mailbox and spam folder to confirm receipt. |
| Failed | The attempt was blocked or failed. Review the saved method and settings. |
| Uncertain | The attempt may be in progress or its final outcome may be missing. Check the mailbox and mail logs before considering another test. YT News does not automatically repeat it. |
| Local check | The site prepared the sample using the named method. No email was sent. |

One recorded attempt appears once, even after a repeated confirmation. Attempts that stop before reserving a test slot have no result. Previews and confirmation rehearsals can consume slots without producing an email result. The counters show usage against the shared test limits of five per minute and fifty per hour. Other queue limits and holds can also apply.

The report displays the newest attempts first. It omits addresses, sender names, subjects, message content and private identifiers. A one-time result records the time and outcome only. Its historical method and newsletter cannot be inferred from today’s settings. Separate [rehearsal results](M04-alpha.86-rehearsal-reports.md) still use UTC and describe simulated batches.

## Access and storage

Only administrators with access to Reports, delivery settings, credentials and tests can see this section. A restore hold hides it. The report reads the existing validated test records without modifying them or extending their lifetime. At sixty minutes a result leaves the view. The underlying record can remain until the next reservation. Damaged records make the history unavailable instead of showing misleading counts.

## Isolated verification

The test setup used WordPress 7.0, PHP 8.4.27 and MySQL 8.4.13, with YOOtheme Pro 5.0.59 for editor workflows. The browser checks covered an English desktop layout and a 390-pixel Dutch touch layout, including a site clock five hours and forty-five minutes ahead of UTC. WordPress and WP Mail SMTP Lite 4.11.0 used local recorders. Dedicated SMTP used simulated DNS and a socket stub. No live site was changed and no external email was sent. Physical iPhone rendering and live provider delivery remain unverified.

| Checks | Passed |
| --- | ---: |
| Email history, Alpha 87 results, access, privacy and time limits | 21 |
| Email history links, local time and desktop and mobile layouts | 10 |
| Saved and alternative mail methods, access and sender settings | 20 |
| Mail status on English desktop and Dutch mobile layouts | 10 |
| Delivery settings, login protection and local tests | 69 |
| WordPress one-time tests and plugin callbacks | 91 |
| Dedicated SMTP settings upgraded from Alpha 87 | 17 |
| Offline previews and one-time draft tests | 89 |
| Message headers, recipients and content checks | 34 |
| Rehearsal report navigation, permissions, privacy and isolation | 26 |
| Report links and layout in English and Dutch | 19 |
| Report outcomes and unfinished rehearsals upgraded from Alpha 87 | 21 |
| Queue history, batch planning, failure outcomes and recovery | 316 |
| Rehearsal approval, eligibility, timing, holds and upgrade from Alpha 87 | 85 |
| First-use queue setup, replay and access | 20 |
| Review, approval, queuing and manual simulation in the browser | 23 |
| Queue navigation, saved selections and batch processing | 25 |
| Newsletter preview through saved recipients and reopening on desktop and mobile | 57 |
| Navigation, permissions and Help | 118 |
| Existing mailings, test reviews and offline message downloads | 94 |
| WP Mail SMTP Lite 4.11.0 with sender overrides | 47 |
| HTML, plain text, language and size limits | 127 |
| WordPress lifecycle and Alpha 87 in-place upgrade | 60 |
| **Total** | **1399** |

All 130 PHP files passed syntax checks. The Dutch catalog compiled with format checks for 1,613 messages. The installer contains the 90 plugin files under `yt-news/`. See the [test instructions](../tests/editor/README.md) for reproduction.

Installer SHA-256 `0c20c20120fea4231b30bb5e92969d3c92939c11a40a83110749b90e95dfadf9`.
