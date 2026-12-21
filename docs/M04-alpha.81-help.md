# M04 · Alpha 81 · Help

21 December 2026 · WordPress plugin `0.1.0-alpha.81`

Replace Alpha 80 in place and open **YT News → Help**. This update adds a tab to the existing administration screens. It requires no database changes or new SMTP settings.

## Using Help

Choose a topic or search for a word such as **SMTP**. Expand a question to read the steps and use the link below them to open the relevant screen. **Clear search** or Escape restores the complete list. Each section has a link back to the topic index. The questions, instructions and screen links remain available without JavaScript.

An administrator can browse 36 questions in nine sections. The WordPress account language selects English or Dutch. The available sections and links depend on access to the corresponding screens and actions. No permissions are added. Searching uses only the visible page's guide text, including the text inside closed answers. Search terms are neither stored by YT News nor sent to the server.

## Quick walkthrough

1. Under **Getting started**, expand **How do I try YT News for the first time?** and follow the link to Newsletters.
2. Return to Help and search for **CSV import**. The matching answer explains the file format and links to **Consent & Import**.
3. Search for **SMTP** to see how to use a WordPress mail plugin and when to choose a separate SMTP connection.
4. Search for **inbox**. A saved newsletter can be downloaded as a private email file. Only the built-in garden sample can go to one mailbox after explicit review and approval. Campaigns and subscription confirmations remain offline.

## Isolated verification

The installer was checked with WordPress 7.0, PHP 8.4.27 and MySQL 8.4.13. The browser fixtures use YOOtheme Pro 5.0.59 with local requests in headless Chromium. The upgrade fixture uses WordPress core without a theme. No live site was changed and no email was sent. The phone checks use emulated viewports. Physical devices and Safari remain unverified.

| Check | Passed |
| --- | ---: |
| English and Dutch Help, local search, keyboard, touch, no JavaScript, 13 distinct destinations and expanded answers down to 320 pixels | 28 |
| Restricted navigation, direct access and help for nine delegated accounts | 28 |
| Main tabs, secondary tabs, sidebar, dashboard totals and deep links | 59 |
| Installation and settings forms | 7 |
| In-place upgrade from Alpha 80, preserved records and WordPress lifecycle | 60 |
| **Total** | **182** |

All 128 PHP files in the plugin and tests passed syntax checks. The new script passed the JavaScript syntax check. The Dutch catalog compiled with format checks. The ZIP contains only the 88 plugin files under `yt-news/`.

Installer SHA-256 `22598f2428ae3d4ac66cfc7d1e1ed65508bd24ac9721a3d7a1b2809a7c67ed94`.
