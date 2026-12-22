# M04 · Alpha 95 · Save and recheck newsletter subscribers

22 December 2026 · WordPress plugin `0.1.0-alpha.95`

Save the subscribers you reviewed for one newsletter. Open the selection again to see what changed. Saving and checking do not approve, schedule or send a newsletter.

## Try it in WordPress

Install the ZIP over Alpha 94. No database update is required. Leave the normal WordPress mail plugin enabled. Use test accounts you control.

1. Go to **YT News → Newsletters → Drafts**. Choose **Preview email → Select recipients**. This saves the chosen newsletter revision. You can also open an unapproved copy under **Saved mailings**.
2. Select up to ten active lists with current consent notices. Choose **Review subscribers**. You need permission to prepare mailings, manage subscribers and review consent.
3. Check who qualifies. **Save selection** keeps all eligible subscribers across every page, even when you are looking at the **Excluded** filter. Saving requires between 1 and 1,000 eligible people. A person on several lists counts once.
4. YT News checks the group again before saving. If you see a message that the selection changed, return to the review and refresh it. The saved screen gives a fresh comparison against the original selection.
5. To return later, go to **Newsletters → Saved mailings → Open mailing**. Choose a group under **Saved subscriber selections**. The most recent 20 entries for that mailing are shown with their list names, original count and UTC time. Choose **Check again** to refresh the comparison.
6. If anything changes, choose **Review current subscribers**, check the reasons and save a new selection. The previous selection remains separate.

The [Help tab](../yt-news/includes/class-help-topics.php) explains both workflows in English and Dutch. **Review test recipients** and **Save recipients** still lead to a separate rehearsal with fictional addresses ending in `.invalid`.

## Read the comparison

| Result | Meaning |
| --- | --- |
| Originally selected | Unique subscribers at the time of saving. |
| Still eligible | The same people at the same addresses still qualify on at least one selected list. |
| Of these, consent changed | A subset of those still eligible has a different set of confirmed permissions. For example, someone left one list but still qualifies on a second list. |
| No longer eligible | An original recipient has no remaining permission, has a different address or is blocked. |
| Newly eligible outside this selection | These people qualify now but were outside the saved group. They cannot silently replace anyone. |

If one of 50 readers leaves and someone else joins, the check shows 49 still eligible, one no longer eligible and one newly eligible. A review of today's lists would show 50. That total alone would hide the change.

A list rename calls for a fresh review. The [Alpha 94 compatibility notes](M04-alpha.94-subscriber-review.md) explain why some older confirmations become unverifiable after renaming a list. A changed consent notice requires fresh confirmation. An archived list prevents the entire selection from passing the check. Return to the available lists and review a new group.

## Storage and privacy

The [selection service](../yt-news/includes/class-campaign-audience.php) reads the newsletter, list purposes, memberships, confirmation records and suppression status together. A signed form binds the save to the exact mailing, selection, return page and request. The server rebuilds the selection before inserting an immutable record. Retrying the same request cannot create a duplicate. The selected newsletter revision and intended mail route are fixed. The save records no delivery authorization.

The existing [snapshot format](../yt-news/includes/class-campaign-audience-plan.php) has separate subscriber and rehearsal modes. Real selections retain subscriber identifiers, keyed address fingerprints, confirmed list origins and evidence fingerprints. They contain no subscriber email strings, unsubscribe tokens or excluded identities. Treat the records as private. Review links carry no subscriber details.

A [verified export](../yt-news/includes/class-subscribers.php) includes the requesting person's selection dates and list references. The existing private export is bounded to 1,000 saved records per person and fails if it cannot include the full history. Verified erasure streams all matching records, removes the identity and retires affected selections. Other subscribers can still export their own entries. Rotating the site's authentication salts can invalidate older selections for use while leaving their records available for privacy work.

A successful check describes that moment only. A future approval must repeat the check under lock. A future delivery worker must check again before each handoff. This version has no approval or delivery path for real selections.

## Verification

The [automated checks](../tests/editor/README.md#saved-subscriber-selections) used disposable WordPress 7.0 sites, PHP 8.4.27, MySQL 8.4.13 and YOOtheme Pro 5.0.59. Upgrading from Alpha 94 preserved previously confirmed permissions and a rehearsal for the same mailing. An unsubscribe link issued before the upgrade still excluded the reader. English desktop and Dutch touch layouts ran in Chromium. Local mail recorders isolated the tests, including the WP Mail SMTP Lite 4.11.0 checks. No external email, physical phone or live site was involved.

The largest private selection used 5,000 subscribers across ten lists, 50,000 memberships and 10,000 qualifying permissions for 1,000 people. It preserved every grant. A subsequent confirmation and a suppression changed eligibility without replacing a saved recipient. The original record remained unchanged.

| Checks | Passed |
| --- | ---: |
| Saving real selections, checking changes, permissions, isolation, private export and erasure | 35 |
| Existing Alpha 94 confirmations, rehearsal history and unsubscribe link after an upgrade | 5 |
| All ten lists, late confirmation and suppression at capacity | 4 |
| Saving, checking and reopening with English keyboard and Dutch touch input | 26 |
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
| **Total** | **3,553** |

The total covers 81 test groups and excludes repeat runs. All 138 PHP files passed syntax checks. The Dutch catalog compiled with format checks for 1,744 messages. The installer contains the same executable files used throughout the suite. A clarification in the packaged readme was followed by a repeat of the selection, full overlap and WordPress upgrade checks.

Installer SHA-256 `fe1f70082a9eae38954d5e541c358204ce1dbc00763fc2de7f8ee60513c824a5`.
