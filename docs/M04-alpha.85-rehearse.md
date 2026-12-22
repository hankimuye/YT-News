# M04 · Alpha 85 · Rehearse a newsletter

22 December 2026 · WordPress plugin `0.1.0-alpha.85`

After **Save recipients**, step four is now **Rehearse**. You can check the saved message, approve a test run, and see how many fictional recipients the plugin processed. Nobody receives an email during a rehearsal. Sending or scheduling a newsletter to subscribers remains disabled. The separate one-time inbox test still requires explicit approval.

Install over Alpha 84. Keep the existing plugin folder, database and mail settings. Reopen outstanding review pages. The upgrade introduces no new tables or scheduled jobs. On a fresh site the administrator can set up the existing approval and queue tables as part of the workflow.

## Try it

1. Open **YT News → Newsletters → Drafts → Preview email**. Choose **Select recipients** and select a list with a published consent notice and at least one eligible fictional `.invalid` address. Check **Review recipients** and choose **Save recipients**. A pending address should remain excluded.
2. Under **Rehearse**, choose **Set up and review rehearsal** on first use. The default time is **At approval**. Use **Change rehearsal time** to choose a later time. On later visits, leave the time blank to start as soon as you approve and queue the rehearsal, or select a future time in the site time zone. Choose **Review rehearsal**.
3. Check the message, warnings, sender, reply address, recipient count, mail method and time. The saved preview uses image descriptions to avoid loading files that could have changed since you saved it. Downloads and one-time email tests keep their original image references.
4. Tick the confirmation box and choose **Approve rehearsal**. Check the recorded time and selection. Approval saves your decision. You can leave the mailing here and return later.
5. Choose **Set up and queue rehearsal** on first use or **Queue rehearsal** on a configured site. When due, select **Simulate next batch**. Check the simulated, excluded and pending totals. Manual processing is the default. If automatic processing was already enabled for the site, it can process queued test records when due.

Return through **Newsletters → Saved mailings → Open mailing**. Before approval, use **Previous selections** to continue with a saved list choice. After approval, the mailing opens at the queue. Only the approved selection controls that queue. To change an approved newsletter or selection, start again from the newsletter preview.

## What the controls protect

Preparation and approval are separate permissions. Only administrators can initialize storage. A user who can prepare a mailing without approval access can save a selection for a colleague. Operators can run simulated batches. Opening a page, reviewing the time or setting up approval storage never records an approval or starts a batch.

The server checks the selection, images, time zone, permissions and restore state again. Replaying the signed setup and queue request for one mailing cannot add another batch. A separate setup-only action remains available under **Set up a failure drill instead**. The new workflow leaves site-wide automatic processing settings unchanged.

## Isolated verification

The tests used WordPress 7.0, PHP 8.4.27, MySQL 8.4.13 and YOOtheme Pro 5.0.59. The core upgrade test ran without YOOtheme. Chromium exercised a 1,366-pixel English desktop and a 390-pixel Dutch touch layout. Mail tests used local recorders. No website was updated and no mail was sent. Live provider delivery and physical iPhone rendering remain unverified for this build.

| Checks | Passed |
| --- | ---: |
| Rehearsal approval, eligibility, timing, holds and upgrade from Alpha 84 | 85 |
| First-use queue setup, replay and access | 20 |
| Review, approval, queuing and manual simulation in the browser | 23 |
| Queue navigation, saved selections and batch processing | 25 |
| Newsletter preview through saved recipients and reopening on desktop and mobile | 57 |
| Navigation, permissions and Help | 118 |
| Existing mailings, test reviews and offline message downloads | 93 |
| WP Mail SMTP Lite 4.11.0 with sender overrides | 45 |
| HTML, plain text, language and size limits | 127 |
| WordPress lifecycle and Alpha 84 in-place upgrade | 60 |
| **Total** | **653** |

All 128 PHP files passed syntax checks. The Dutch catalog compiled with format checks for 1,563 messages. The installer contains the 88 plugin files under `yt-news/`. See the [test instructions](../tests/editor/README.md) for reproduction.

Installer SHA-256 `68043c3f2089928287a48c9d5ab0555d9d840ce19b32cdf1fbc1544efc98ceb5`.
