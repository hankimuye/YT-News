# Alpha 121 · Start with a clean slate

Use this only when every YT News record on this WordPress site is test data. Install Alpha 121 over Alpha 120. Installation and preview leave all existing records in place.

## Reset a test installation

1. Back up the WordPress database and stop testing on other devices. Finish any tests that depend on the existing records.
2. As an administrator, open **YT News → Tools → Maintenance → Start with a clean slate** (*Met een schone lei beginnen*) over HTTPS.
3. Check the totals. Tick the checkbox only if the backup is ready and all records are test data. Type `RESET YT NEWS` and choose **Delete all YT News test data**. To cancel, return to Maintenance.
4. Create your new mailing list with its consent notice. Reconnect any YT Forms subscription elements to the new list, save the page and review the published form again under **Settings → Newsletter forms**.

## What changes

The reset permanently removes all active and archived lists, notices, subscribers, memberships, consent and withdrawal records, suppressions, privacy requests, prior journal entries, private newsletter drafts, mailings, saved audiences, approvals, delivery records and rehearsals. An enabled privacy journal records one new aggregate reset entry. The reset cannot recall mail or remove copies outside YT News.

WordPress pages, media, users, YT Forms, site settings, the contact page, mail credentials, protection keys and rate limits stay in place. Database tables and ID sequences stay intact. Reusing an old list name does not authorize an old form for the new list.

A changed inventory needs another review. Active retention or recovery holds, active deliveries, unfinished confirmation sends and recent rehearsal reservations can prevent a reset. Check any blocked operations before retrying. Never release a real hold to perform a test reset. Use **Review test data** for [selective cleanup](M05-alpha.120-test-cleanup.md) instead when records must be retained.

Both controls are limited to eligible single-site administrators on alpha builds. Defining `YT_NEWS_ALPHA_CLEANUP` as false disables them early. A release build cannot enable them through this switch.
