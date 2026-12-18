# M03m · Subscriber and campaign limits

YT News is designed for small websites. This build sets two limits for version 1.0.

| Limit | How YT News counts |
|---|---|
| 5,000 subscribers on a site | Each stored subscriber counts once across every list. Unverified, review and suppressed records count. An erased address leaves a protection marker that takes no subscriber place. |
| 1,000 recipients per campaign | Each person who qualifies on at least one selected list counts once. Duplicate memberships and ineligible addresses add no recipients. A campaign may select up to ten active lists. |

For example, if 600 people qualify on one list and 500 on another, with 100 on both, the campaign reaches exactly 1,000 people. If only 99 are on both lists, the audience is too large. YT News asks you to choose fewer lists and saves no partial selection.

## What administrators see

**Subscribers** and **Import subscribers from CSV** show how many places are in use. When all 5,000 are occupied, the add and upload forms disappear. Search, list management, suppression, private export and verified erasure remain available. A correction that creates a replacement record needs a free place because the original address stays suppressed. A failed correction leaves the verified request intact.

CSV files still accept at most 100 data rows. The preview counts only new addresses. The signed import checks again while holding the same database lock as manual additions and corrections. When a file no longer fits, no rows from it are imported. A competing import that cannot obtain the lock stops before processing its first row. The individual write also checks both capacity and lock ownership.

In **Campaigns**, choose up to ten lists and select **Review selected audience**. Check **Unique test recipients** before saving. One person can have several qualifying memberships. The saved audience preserves each original permission for later checks. Someone who loses all original qualifying memberships is excluded, even if they have joined another list since approval.

## What was tested

All tests use synthetic addresses on disposable sites. Email delivery is disabled.

- With 4,999 subscribers, two independent WordPress processes tried to add the last person. One succeeded. A new request for number 5,001, a stale add form and a signed CSV file that no longer fit all left the count unchanged. Verified erasure freed one place while the erased address stayed blocked.
- A campaign included 3,002 memberships. Two were excluded, and 1,000 people qualified on three lists each. A new review and a new save were both refused when a further person qualified. The approved audience still completed 50 simulated batches of 20. Repeated callbacks created no extra attempts. Erasing one recipient retained the other 999 people and their 2,997 qualifying origins.
- On a fresh site with all 5,000 subscribers in every selected list, 4,000 suppressed subscribers accounted for 40,000 exclusions. The remaining 10,000 eligible memberships resolved to 1,000 recipients. The saved audience occupied 1,344,637 bytes. Approval rechecked the full selection, and the queue contained exactly 1,000 positions.

### Cost at maximum overlap

| Operation | Measured seconds | Database queries | Peak PHP allocation |
|---|---:|---:|---:|
| Review | 7.97 | 20,177 | 58.5 MiB |
| Save audience | 7.46 | 20,185 | 72.5 MiB |
| Approve | 24.32 | 90,406 | 68.5 MiB |
| Queue | 11.51 | 43,228 | 76.5 MiB |

These figures come from one local run with other tests running concurrently. The high number of database queries means approval at maximum overlap can be slow on shared hosting. Real delivery and hosting performance remain unmeasured.

### Implementation and verification

The [previous build](M03-alpha.61-single-campaign.md) applied its limit to raw memberships. The new reader uses pages of 500 ordered membership pairs from one consistent read. Every pair affects the approval digest. Only qualifying origins enter the saved recipient list. The payload ceiling is 2 MiB to hold up to ten origins per person. Private history reads two snapshots per page. The queue retains its separate 1,000-position ceiling, 20-position batches and existing attempt limits.

The [maintainer suite](../tests/editor/README.md) runs on WordPress 7.0, PHP 8.4.29, MySQL 8.4.13 and YOOtheme Pro 5.0.59 with Chromium and touch WebKit.

| Coverage | Passed |
|---|---:|
| Regression and unit checks including the revised campaign limit and CSV lock behavior | 3,550 |
| Subscriber capacity, imports, Dutch controls, concurrency and privacy | 26 |
| Consent and list changes after approval | 11 |
| Single campaign including 50 simulated batches | 33 |
| Full overlap through approval and queueing | 9 |
| **Total** | **3,629** |

The installable archive `YT_News_0.1.0-alpha.62.zip` contains 70 plugin files. Its SHA-256 is `144ab357d7a003d66546c7de73643d869e87e4b83e3705db7034d83522812265`.
