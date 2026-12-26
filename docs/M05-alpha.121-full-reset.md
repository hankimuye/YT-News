# Alpha 121 · Start with a clean slate

Use this only when every YT News record on this WordPress site is test data. Install Alpha 121 over Alpha 120. Installation and preview leave all existing records in place.

## Reset a test installation

1. Back up the WordPress database and stop testing on other devices. Finish any tests that depend on the existing records. If recurring rehearsals are enabled, pause them so their background status updates do not invalidate your review.
2. As an administrator, open **YT News → Tools → Maintenance → Start with a clean slate** (*Met een schone lei beginnen*) over HTTPS.
3. Check the totals. Tick the checkbox only if the backup is ready and all records are test data. Type `RESET YT NEWS` and choose **Delete all YT News test data**. To cancel, return to Maintenance.
4. Create your new mailing list with its consent notice. Reconnect any YT Forms subscription elements to the new list, save the page and review the published form again under **Settings → Newsletter forms**.

## What changes

The reset permanently removes all active and archived lists, notices, subscribers, memberships, consent and withdrawal records, suppressions, privacy requests, prior journal entries, private newsletter drafts, mailings, saved audiences, approvals, delivery records and rehearsals. An enabled privacy journal records one new aggregate reset entry. The reset cannot recall mail or remove copies outside YT News.

WordPress pages, media, users, YT Forms, site settings, the contact page, mail credentials, protection keys and rate limits stay in place. Database tables and ID sequences stay intact. Reusing an old list name does not authorize an old form for the new list.

A changed inventory needs another review. Active retention or recovery holds, active deliveries, unfinished confirmation sends and recent rehearsal reservations can prevent a reset. Check any blocked operations before retrying. Never release a real hold to perform a test reset. Use **Review test data** for [selective cleanup](M05-alpha.120-test-cleanup.md) instead when records must be retained.

Both controls are limited to eligible single-site administrators on alpha builds. Defining `YT_NEWS_ALPHA_CLEANUP` as false disables them early. A release build cannot enable them through this switch.

## Verification

The [isolated WordPress run](https://github.com/hankimuye/YT-News/actions/runs/51911165895) passed 200 paired checks on a fresh install, 195 on an upgrade from Alpha 120 and 60 separate lifecycle checks. Both sites used WordPress 7.0, PHP 8.3.6, MySQL 8.0.46, a theme compatibility stub and YT Forms 1.1.0-rc.1. All mail was confined to the test environment.

Both full reset tests used exactly 1,000 synthetic subscriber records including consent, withdrawal and suppression history. The tests compared settings, credentials, other WordPress content and Forms data after rollback and after confirmed deletion. They checked access controls, stale reviews, blocked operations, same-name list recreation, old form isolation and a simulated release header. Chrome exercised the captured form offline at 320, 402 and 1024 pixels. A separate fresh test used just one list before subscriber or audit storage was enabled.

The verified YT News Alpha 121 installer has 127 files and SHA-256 `6b1268714db8910ac99cd9fa51b9e38454750448a8684e71f1ca243e177b2462`.
