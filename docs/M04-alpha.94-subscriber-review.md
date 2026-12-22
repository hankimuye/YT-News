# M04 · Alpha 94 · Review newsletter subscribers

22 December 2026 · WordPress plugin `0.1.0-alpha.94`

You can now see which subscribers qualify for a newsletter, which list gives them permission and why other addresses are excluded. The review reads current records. It saves no recipient snapshot and cannot send a newsletter.

## Try it in WordPress

Install the ZIP over Alpha 93. No database update is required. Leave the normal WordPress mail plugin enabled. The review works without submitting anything to the mail service.

1. Go to **YT News → Newsletters → Drafts**. Open **Preview email** for a saved newsletter and choose **Select recipients**. On a new installation, follow the setup prompts. This step keeps a copy of the selected newsletter revision. You can also open an unapproved copy under **Saved mailings**.
2. Select up to ten active lists with published consent notices. Choose **Review subscribers**. Address details appear only for users who can prepare mailings, manage subscribers and review consent.
3. Check **Eligible subscribers**, **Excluded subscribers** and **Duplicate entries removed**. Choose **Eligible** or **Excluded** to narrow the results. The totals always refer to the full selection. Each page shows up to 25 people in alphabetical order.
4. Choose **Change lists** to return with your choices checked. To see the latest results after someone confirms or unsubscribes, refresh the review. The previous page is never an instruction to send.

The test workflow remains available through **Review test recipients**. It counts only fictional addresses ending in `.invalid`. Only these test selections can be saved and rehearsed. The [Help tab](../yt-news/includes/class-help-topics.php) describes both options in English and Dutch.

## Reading the results

A subscriber on two lists appears once. If they confirmed both, their second eligible membership contributes one duplicate entry. If they later leave just one list, the remaining confirmation still counts. The row shows the outcome for each selected list. A person is excluded only when no selected list qualifies.

| What you see | What it means |
| --- | --- |
| Confirmed | The subscriber confirmed this list and its current consent notice. |
| No confirmation requested | The address was added or imported without a confirmation request for this notice. |
| Awaiting confirmation | A request exists and the subscriber has yet to confirm. |
| Confirmation link expired | A pending request went past its 48-hour deadline. Existing confirmations do not expire after 48 hours. |
| Confirmation email failed | The request was blocked or the mail service rejected it. |
| Consent notice changed | A previous confirmation covered a different version of the notice. Fresh consent is needed. |
| Unsubscribed from this list or removed from this list | The address is excluded from that list. Check the other selected lists on the same row. |
| Unsubscribed from all newsletters or address blocked | The address is excluded across the site. |
| Address under review or consent could not be verified | The evidence is incomplete or inconsistent. Check the record before proceeding. |

If more than 1,000 people qualify, the review shows everyone and warns you to choose fewer lists. It never silently drops the last addresses. Test addresses and erased records stay outside the subscriber count.

## Boundaries and compatibility

The [private administration page](../yt-news/includes/class-campaign-audience-admin.php) carries the mailing, list selection, filter, page and navigation position in its links. No subscriber addresses, personal codes or proof values enter those links. The page has no approval or delivery form. Keep it private, as it displays addresses. The older aggregate rehearsal remains separate.

The [reader](../yt-news/includes/class-campaign-audience.php) takes a fresh, consistent database view of the mailing and the selected records. It rejects missing or archived lists, conflicting review parameters, unavailable suppression data and restore holds. The [eligibility check](../yt-news/includes/class-subscriber-review.php) reads the matching request, mail attempt and confirmation for the current purpose version. It respects list withdrawals, global withdrawals, administrative blocks and removal. A request accepted by a mailer does not by itself qualify anyone. Only the displayed page leaves the service.

[New confirmations](../yt-news/includes/class-opt-in.php) bind the subscriber, request and consent notice to the stable list ID. Renaming a list leaves those confirmations valid. Alpha 92 and 93 included the visible list title in the recorded proof. After a rename, earlier confirmations may show **Consent could not be verified**. Check the original title and notice before requesting any new confirmation. A change to the original WordPress authentication salt or confirmation endpoint can also invalidate proofs. An unverifiable record stays excluded. No existing consent record is rewritten on upgrade.

## Verification

The [isolated tests](../tests/editor/README.md#subscriber-review) used WordPress 7.0, PHP 8.4.27, MySQL 8.4.13 and YOOtheme Pro 5.0.59. Chromium exercised English desktop and Dutch touch layouts, including a long address and the return to selected lists. The small fixture followed the confirmation and withdrawal routes with local mail recorders. The capacity test generated 5,000 subscribers on ten lists and checked 50,000 memberships at the 1,000 and 1,001 recipient boundaries. These checks used no live site, physical phone or external email delivery.

| Checks | Passed |
| --- | ---: |
| Individual subscriber selection, overlap, permissions, withdrawal, prior confirmations, capacity and limits | 36 |
| Private review, filters and list selection on English desktop and Dutch touch layouts | 18 |
| Individual and site-wide withdrawal, upgrades, erasure and WP Mail SMTP | 33 |
| Subscriber unsubscribe pages, manual codes, replay and mobile choices | 14 |
| Administrator assistance, rollback, private export and concurrent confirmation | 15 |
| Individual confirmation, repeated approvals, mail plugins, replacements and expiry | 52 |
| Administrator approval and cancellation in English and Dutch | 18 |
| Public review, confirmation, manual entry and replay in English and Dutch | 14 |
| Setup, interrupted writes, verified privacy requests and expired proof cleanup | 11 |
| Saving sender, reply and footer details with WordPress and WP Mail SMTP | 25 |
| Alpha 90 upgrade, mixed CSV imports, list isolation and recovery | 30 |
| Subscriber directory, filters and profiles on English desktop and Dutch mobile | 20 |
| Identity verification, export, corrections, erasure and holds for real addresses | 24 |
| Concurrent creation, import limits and subscriber capacity | 26 |
| Subscriber data, access, retention, cleanup and recovery services | 671 |
| Audience, consent, privacy and recovery with MySQL | 179 |
| Reviewed file, matching message bodies, approval and replay | 41 |
| Email history, access and time limits | 31 |
| Mail status and method settings | 30 |
| Delivery settings, login protection and local tests | 69 |
| WordPress test reviews, approval and plugin callbacks | 104 |
| Dedicated SMTP settings upgraded from Alpha 90 | 19 |
| Offline previews and one-time draft tests | 96 |
| Message headers, recipients and content checks | 34 |
| Confirmation simulations and test-only eligibility | 156 |
| Rehearsal reports and simulated outcomes | 66 |
| Audience selection, batch planning, failure outcomes and recovery | 356 |
| Rehearsal review, approval, queue and simulation | 153 |
| Newsletter preview through saved recipients and reopening | 57 |
| Navigation, permissions, forms and Help | 131 |
| Saved mailings, browser reviews and repeated downloads | 121 |
| WP Mail SMTP Lite 4.11.0 sender overrides and file comparisons | 55 |
| Email settings, layout, media, HTML and text | 718 |
| WordPress lifecycle and in-place upgrade | 60 |
| **Total** | **3,483** |

The total covers 77 test groups and excludes repeat runs. All 138 PHP files passed syntax checks. The Dutch catalog compiled with format checks for 1,724 messages. The final change to how new confirmations handle list renames was checked by rerunning the subscriber review, opt-in, unsubscribe, upgrade and newsletter workflow browser tests.

Installer SHA-256 `96ddab1ea2085c0f6ea788af89accb3e0b7533feb2326deec42d1f8cce3391d9`.
