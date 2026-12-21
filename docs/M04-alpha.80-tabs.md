# M04 · Alpha 80 · Tabbed administration

21 December 2026 · WordPress plugin `0.1.0-alpha.80` · M04 remains in progress.

The site owner confirmed inbox receipt of the Alpha 79 sample with WP Mail SMTP active in Apple Mail. The earlier standard WordPress delivery test also reached the inbox. This build changes how administrators find the controls. It keeps both delivery methods, the existing confirmation step and the one-recipient limit.

## Upgrade and use

Replace Alpha 79 in place. Reopen **YT News** in the WordPress sidebar. No storage migration or SMTP reconfiguration is needed. The dashboard shows private draft records, subscriber records excluding erased addresses, and active lists. Subscriber totals include pending and blocked records. An unavailable count appears as a dash.

| Main tab | Destinations |
| --- | --- |
| Dashboard | Counts, shortcuts, outstanding setup and restore warnings |
| Newsletters | Drafts, New newsletter, Campaigns |
| Subscribers | All subscribers, Consent & Import, Privacy requests |
| Mailing lists | List management and membership links |
| Reports | Recorded test activity and privacy journal |
| Settings | Email delivery, Contact, Retention |
| Tools | Maintenance, Diagnostics, Consent Test, Local Consent |

To edit a saved draft, choose **Newsletters → Drafts → Edit with YOOtheme**. Use **Preview email** to inspect saved content or download a private file. The **New newsletter** tab displays the layout choices. Visiting the tab creates nothing. Campaign preparation, audience selection and simulated batches are under **Newsletters → Campaigns**.

**Settings → Email delivery** keeps the one-time garden sample separate from the collapsed offline checks and downloads. No real draft, campaign or subscription confirmation goes out. Reports shows the existing activity history. Delivery analytics remain outside this build.

For a new installation open **Tools → Maintenance → Installation details**. Restore holds are still visible on the dashboard and the old restore bookmark leads to the new panel. The permissions reference and platform details are collapsed during normal use.

## Navigation and access

The tabs are links with visible current states and keyboard focus. They support bookmarking, browser history and navigation without JavaScript. At 390 pixels the seven main tabs occupy two rows. Secondary links wrap as needed. Only the selected screen renders. Draft, campaign and subscriber references are kept out of links to other sections.

The WordPress menu entries and load hooks remain registered through dispatch, title resolution and capability checks. Only the sidebar rows owned by YT News are removed before the sidebar renders. A user with campaign preparation alone reaches Campaigns directly through Newsletters. A settings administrator without delivery or retention access lands on Contact. A status-only account retains Dashboard. This update assigns no roles or capabilities.

## Isolated verification

The candidate ZIP was checked with WordPress 7.0, PHP 8.4.27, MySQL 8.4.13 and the supplied YOOtheme Pro 5.0.59. The core-only upgrade fixture uses no active theme. The browser checks use headless Chromium with intercepted local requests, an English desktop viewport and a Dutch 390 × 844 touch viewport. They do not establish compatibility with every physical device or browser.

| Test group | Passed |
| --- | ---: |
| Main tabs, secondary tabs, sidebar, dashboard totals, keyboard, touch and direct links | 57 |
| Eight restricted accounts, available tabs and denied URLs | 18 |
| First setup, settings redirects and malformed section fallback | 7 |
| YOOtheme editing, saving, reopening, validation and site isolation | 77 |
| In-place upgrade from Alpha 79, WordPress lifecycle and preserved data | 60 |
| Delivery settings, local checks and private sample downloads | 22 |
| One-time WordPress sample and WP Mail SMTP 4.11.0 review with local interception | 16 |
| Restore holds, permissions and queue safeguards | 22 |
| **Total** | **279** |

All 126 PHP files in the plugin and tests passed syntax checks. The Dutch catalog compiled with format checks. The installer contains only the 84 files under `yt-news/`. No live mail attempt or change to the owner's website was part of this verification.

Installer SHA-256 `62c562a09a58cc8b038ee4a927619d7d78dee1403001d7b5ea3984d185e78f0c`.
