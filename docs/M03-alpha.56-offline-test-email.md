# M03g · Check a saved newsletter in a mail app

Alpha.56 follows [alpha.55](M03-alpha.55-rehearsal-controls.md) on the M03 development branch. Use an isolated HTTPS WordPress installation with fictional data and outbound mail disabled. Back up the database, site files and private keys, then replace the plugin in place. Existing drafts and campaign queues need no conversion.

## Try it

1. Open **YT News → Newsletters**. Use **Rename** under a title to give the draft a private name if needed. The subject your readers see is under **Preview email → Email settings**.
2. Save the layout and email settings, then check **Preview email**. The file includes only that saved revision.
3. Below the HTML and plain-text downloads, expand **Test in a mail app (.eml)**. Leave `preview@example.invalid` in place or enter one fictional address ending in `@example.invalid`.
4. Choose **Download test email (.eml)**. Open the file in a mail app that supports this format. Check the subject, sender, reply address and the rendering of the newsletter. A mail app normally displays only one of the two alternatives. Use **Plain text** in the WordPress preview to check the text version directly.

No campaign, audience, subscription or configured route is required. This operation creates a local file. It never contacts a mail server or adds the nominated address to a list. Article links in the downloaded message can open websites, and the mail app can load images from their original URLs. Keep the file private. Both unsubscribe links are inert placeholders.

Reopen the preview after a change to the saved revision or an image, to choose another address after downloading, or when the form is 15 minutes old. A second click on an unchanged, valid request downloads the same bytes with no second charge. The message date is the UTC time the test form was generated.

## Access and storage

Administrators need the normal newsletter access, including theme editing. A delegated tester needs `read`, `edit_theme_options`, `yt_news_edit_newsletters` and `yt_news_test_transport`. No role is modified. Revoking either newsletter or test authority blocks a previously opened form.

Only an authenticated POST can create the file. The signed form binds the site, user, draft, revision, artifact digest, unique request and issue time. The handler checks the current draft under a row lock, revalidates its images and rerenders the message before returning any bytes. The download is a private, non-cacheable multipart/alternative message with a UTF-8 plain-text part followed by HTML. It carries an X-YT-News-Test header with the value capture-only. There is no send action, provider fallback or live unsubscribe token.

The site permits at most five new tests per rolling minute and 50 per rolling hour. Each consumes one shared rehearsal slot from the existing 20 per minute and 1,000 per hour. The extra ceiling leaves room for campaign work. A queue can exhaust the shared allowance first. The test message never enters a campaign journal.

A non-autoloaded WordPress option, `yt_news_test_receipts_v1`, retains at most 50 entries. Each contains a random request ID, a UTC reservation timestamp and a keyed digest binding the operator and exact message to the preview. No mailbox or body is stored there. Older entries stop counting at one hour and are pruned on the next successful new capture. The site lock serializes new receipts with manual and scheduled reservations. An unreadable receipt window blocks further reservations. The handler returns a file only after the receipt commits.

## Verification

The [maintainer checks](../tests/editor/README.md) use WordPress 7.0, YOOtheme Pro 5.0.59, PHP 8.4.28 and MySQL 8.4.13 on disposable installations. The upgrade case starts with an illustrated newsletter saved on alpha.55. Both decoded message parts match the independent HTML and plain-text exports byte for byte, including the image reference and the two inactive links. The tests check that no subscriber, consent, campaign, approval, website or scheduler data changes during a test download.

The browser checks use local request handlers and WordPress styles. English desktop Chromium downloaded the exact response. Dutch touch WebKit at 390 × 844 exercised the test controls and returned the attachment. The intercepted WebKit request does not expose a saved file to the test runner. Neither run establishes how a particular physical phone or mail app displays the message. Some structured address parsers insert a space between encoded words in a long sender name. The raw header decodes to the original name.

| Coverage | Passed |
|---|---:|
| Prior suites, including the editor, private names and campaign navigation | 2,954 |
| Message encoding and header checks | 34 |
| WordPress upgrade, authorization, stale content, replay and rolling limits | 72 |
| Shared minute and hour calculations | 6 |
| Scheduled competition and failed receipt writes or reads | 11 |
| English desktop and Dutch touch browser checks | 6 |
| **Total** | **3,083** |

Three local tests left 17 places for a scheduled batch. A failed receipt read then held the queue. The next successful callback completed the remaining five of 22 positions. In a separate manual run, two test downloads left 18 places for a campaign. A fresh request at the limit was rejected and a duplicate download was still available. In a separate hour-long simulated window, test 51 was refused at 3,599 seconds and the earliest reservation expired at 3,600 seconds.

The automatic pass over 20 campaigns took 8.069 seconds and 5,870 database queries in the isolated runner. The final campaign took 0.526 seconds and 399 queries. This remains expensive. The current selection ceiling is 100 memberships. The large staging and workload qualifications are still open.

PHP syntax checks passed on 100 files. All 1,196 Dutch catalog entries passed the gettext, reference and substitution checks. The two public GET form checks passed separately. The installable ZIP contains 67 files and is 357,483 bytes. SHA-256 `e92afbb969b78080e91f68970ca1eb96678bf7398cfc0287913fcf8147e4e817`.

### Recovery observation

The first combined run stopped at the existing M01 P08/P13 check that disconnects the database during an offline fixture retirement. The compound assertion did not identify which condition failed. The unchanged 179-check database suite passed on a fresh isolated rerun. Ten separate disconnect trials and twelve more distributed over three concurrent runners each observed a new database session, the expected refused operation, the original subscriber and an unchanged checkpoint. Those repeats are excluded from the total. The initial failure remains unexplained. No retirement command was run on the owner's installation.

### M03 scope

These checks exercise DD05 Q01, Q11 and Q24 for offline tests and part of Q25 for competition with campaigns. Confirmation work, recovery from ambiguous handoffs, restore safeguards and large workloads still need separate verification. No transport has been enabled or tested against a mail service. No changes were deployed to a live site.
