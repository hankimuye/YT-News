# M04 · Alpha 84 · Choose recipients from a newsletter

22 December 2026 · WordPress plugin `0.1.0-alpha.84`

Start with the newsletter you wrote. **Select recipients** saves the version you just checked and takes you straight to the mailing lists. There is no separate campaign to name or create. If you only want a preview or a test in your own inbox, you can stop before choosing recipients.

Install over Alpha 83 and reopen any outstanding review forms. Existing mailings, selections, permissions and mail settings stay in place. Old links still open. This release adds no tables, scheduled jobs or database migration.

## Try it

1. Open **YT News → Newsletters → Drafts** and select **Preview email** for a saved newsletter. Check its subject, revision and content. To change it, edit and save in YOOtheme, then reopen the preview.
2. Optionally, open **Send a test of this draft**. Only an administrator with the required permissions can approve a one-time email to a real address. Keep **WordPress mail** selected if the site uses a compatible plugin such as WP Mail SMTP.
3. Check the displayed mail method and choose **Select recipients**. On first use, an administrator may see **Set up and select recipients**. The private copy now appears under **Saved mailings**.
4. Choose up to ten active mailing lists with published consent notices. Select **Review recipients** to check the number of unique recipients and see why entries were excluded. For this rehearsal, use eligible fictional addresses ending in `.invalid`. A person on several selected lists counts once. The limit is 1,000 unique recipients.
5. Choose **Save recipients**. To return later, open **Newsletters → Saved mailings → Open mailing** and look under **Previous selections**. The counts reflect the saved selection. Consent is checked again for rehearsal approval.

To see which version you saved, edit the original newsletter and return to **View saved email** in the mailing. The earlier version stays intact. To use the updated draft, choose **Select recipients** from its new preview.

**Send or schedule** is marked unavailable. Saving a mailing or a selection sends no email. Rehearsals use test records only. Subscriber delivery, live scheduling and live subscription confirmations remain disabled.

## Access and compatibility

The progress indicator follows **Write → Preview & test → Recipients → Send or schedule**. It appears for users with both newsletter editing and preparation permissions. The Help tab covers the workflow in English and Dutch. Users with preparation access can still choose a newsletter and mail method from **Saved mailings**, including when they cannot edit newsletters.

The existing campaign record stores the private copy and its mail method. The signed form ties the current user and request to the draft, revision, rendered content, method and setup choice. The server checks permissions and the restore hold again. A changed draft, image or default method requires a fresh preview. Submitting the same form twice returns the same saved copy. Viewing a preview creates no mailing.

First use requires setup access. When the site's consent tools are ready, the same action initializes both mailing and selection storage. Otherwise, finish subscriber and consent setup before setting up recipient selection. Previously configured sites keep their existing storage.

## Isolated verification

Tests used WordPress 7.0, PHP 8.4.27, MySQL 8.4.13 and YOOtheme Pro 5.0.59. The core upgrade ran without YOOtheme. Browser tests used headless Chromium at 1,366 pixels in English and a simulated 390-pixel touch screen in Dutch. Mail checks used local recorders. No site was deployed and no real messages were sent. Physical iPhone rendering and live mail delivery remain unverified for this build.

| Checks | Passed |
| --- | ---: |
| Preview, setup, changed drafts and images, repeated clicks, permissions and recipient eligibility | 31 |
| Selecting, saving and reopening recipients with keyboard and touch | 26 |
| Navigation, access and Help destinations | 118 |
| Existing Alpha 83 mailings, signed test review, cancellation and offline downloads | 85 |
| One-time draft tests and review in the browser | 41 |
| WP Mail SMTP Lite 4.11.0 with a recorder and sender overrides | 45 |
| WordPress mail and dedicated SMTP settings | 28 |
| List navigation, renaming, saved recipients and rehearsal queues | 25 |
| HTML and plain text rendering, multilingual content and size limits | 127 |
| WordPress lifecycle and upgrade from Alpha 83 | 60 |
| **Total** | **586** |

All 128 PHP files passed syntax checks. The Dutch catalog compiled with format checks for 1,549 messages. The ZIP contains only the 88 plugin files under `yt-news/`. See the [test instructions](../tests/editor/README.md) to repeat the checks.

Installer SHA-256 `28d0e5c25b2a53e30d2ed78584d17fac1d0df5f5734278ed345d7939b7d22cc8`.
