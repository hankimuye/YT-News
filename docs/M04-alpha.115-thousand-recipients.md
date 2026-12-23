# Alpha 115 · Delivery to 1,000 subscribers

Install over Alpha 114. Close and reopen any group confirmation left over from the old version. Previous results carry over. The same saved mailing cannot be sent again after completion.

## Send a large newsletter

1. Select up to 1,000 distinct eligible subscribers. Someone who qualifies on multiple lists counts once. Choose **Review and send** and check the newsletter and sender.
2. For the whole group, choose **Review saved selection**. For a subset or a different order, expand **Send to a small group** and enter one address per line. The first attempt fixes the recipients and order for the mailing.
3. Keep the page open for the checks. They consume the shared site allowance and send no email. At the default settings, allow about an hour before confirming a new 1,000-person mailing.
4. Check the addresses and count on the private review screen. Confirm within ten minutes or choose **Back without sending**. With JavaScript, leave the page open to follow automatic delivery in batches of up to five. Without JavaScript, confirm each batch separately.
5. **Pause delivery** stops the next batch. The current batch can finish. Reopen the saved mailing and check the results. The original sender can use **Review remaining recipients** to resume after a pause. If the outcome is uncertain, check the mail log before taking further action.

For groups over 100, an automatic run can continue for up to two hours from the private review. Each new batch must begin within ten minutes of the previous progress. The page stops if a wait would run past its deadline. Single sends, groups of up to 100 and manual confirmations retain the original ten-minute limit. No background job or scheduled sending is enabled.

## Test results

The extracted installer ran with a simulated clock, 20 attempts per minute and 1,000 per hour. Checks and handoffs charged the same site allowance. No other traffic used slots. All addresses were synthetic, and no external mail was sent.

| Milestone | Simulated elapsed time | Result |
| --- | ---: | --- |
| Last preparation batch | 49 min | 50 rounds checked all 1,000 subscribers |
| Private review available | 1 h | The hourly allowance reopened after an 11-minute wait |
| Last copy accepted by the local recorder | 1 h 49 min 55 s | 200 batches of five, in order, 1,000 distinct addresses, no duplicates |

The run confirmed immediately when review became available. These times describe the test clock. Server work, mail service latency, competing traffic and time spent reviewing can extend a real run. A separate run of the JavaScript controller completed all 200 batches. A withdrawal during the last batch of a separate test stopped the send at recipient 997. The first 996 copies were accepted and the final three stayed untouched.

The largest completed result in the run used 15,104 bytes. Delivery, history and restore checks now share a 16,384-byte read limit. Each batch computes the result digest once per state and binds each recipient to it. The server checks the original issue time, recent signed progress, session, approval and current permissions before continuing.

| [Offline suite](../tests/editor/README.md#one-confirmation-for-group-delivery) | Passed |
| --- | ---: |
| Full 1,000-recipient run | 8 |
| First confirmation, inactivity, two-hour expiry and recovery | 5 |
| Delivery and Alpha 114 upgrade | 45 |
| Saved and manual selections, including 1,000 full-length addresses and rejection of 1,001 | 43 |
| JavaScript controller and interruption handling | 19 |
| Recent reports and saved mailing history | 14 |
| Personalization of 1,000 HTML and plain-text copies with 2,000 distinct fixture links | 3 |
| **Total** | **137** |

The tests used PHP 8.3.0-dev from WordPress Playground, WordPress and queue test doubles, an in-memory database, a local mail recorder and simulated browser controls in Node. The message test used the plugin’s serializers and in-memory token fixtures because this PHP build lacks Sodium. Production token generation, live WordPress with MySQL and YOOtheme Pro, browser rendering and inbox delivery remain unverified in this run.

All 110 plugin PHP files passed syntax parsing. The Dutch catalogs contain 2,127 messages. The ZIP contains 118 plugin files.

Installer SHA-256

`6af710275a2646ee6f98eb5a4903fe8f922a1ba9b78fbbe189773c2585caa898`
