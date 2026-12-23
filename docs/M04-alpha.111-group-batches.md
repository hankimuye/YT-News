# Alpha 111 · Delivery in batches

One saved mailing can now cover 2 to 20 confirmed subscribers in the order you enter. You confirm up to 5 at a time. For one person, use **Choose one subscriber**. **Advanced checks → Check a small group** remains a simulation for 2 to 5 people and sends nothing.

Install over Alpha 110. Existing records stay in place. If you had a group confirmation page open, reopen the mailing and review the current recipients. A group that already started keeps its original membership, order and results.

## Try a group of six

Use confirmed test inboxes you control. Keep the usual WordPress mail plugin enabled if it handles your email.

1. Choose **Preview email → Select recipients**. Pick the lists, review the subscribers and save your selection. Check the subject, HTML and plain text.
2. Open **Review and send → Send to a small group**. Enter the six addresses, one per line, in the order you want to send. Approve the version if prompted and choose **Review group delivery**.
3. Leave the page open during automatic checks. They cover the entire approved selection, including anyone outside the group, and use the shared site allowance. They send no email.
4. Check the sender, reply address, delivery method and each address. The first five are marked **Selected for this send**. The sixth is marked **Waiting for a later confirmation**. Choose **Back without sending** to cancel. To send the first five copies, tick the box and choose **Send newsletter to 5 subscribers**.
5. On the result page, choose **Show individual results**. If the first five were accepted, the sixth is still waiting. Choose **Review remaining recipients** and verify that only the sixth is selected. Tick the new checkbox and choose **Send to one remaining subscriber**.

Each confirmation expires after ten minutes. The first attempt fixes the whole group. You cannot switch to sending a single copy or add another group to that mailing. There is no automatic delivery to the rest of the selection. Scheduled sending and sending to a full list without entering individual addresses remain disabled.

## Read the results

**Reports → Newsletter deliveries** shows an accepted count for larger groups. Expand **Show individual results** to check each numbered result in the order confirmed. Open the mailing to see **View recipients and results** while the approval is current. This private view pairs addresses with results. The regular report omits addresses.

**Accepted by mail service** means the service accepted the message for processing. Inbox delivery is unconfirmed. Compare the received copies, including the reply address and personal unsubscribe links, when testing with your own inboxes.

## When delivery pauses

In Easy, use **Newsletters → Saved mailings → Open mailing**. In Advanced, use **Campaigns → Open campaign**. Both open the same record.

- **Waiting after a successful batch**. Only the original administrator can review and confirm the next batch. Closing the page leaves everyone still waiting untouched.
- **Site limit or time limit**. Delivery may pause early between people. Wait for the displayed time if needed, refresh availability and check the new selection. If only three copies went out, the next batch starts with the fourth person and includes at most five.
- **Uncertain, pending or failed attempt**. Check the mail log. YT News does not automatically retry, switch delivery methods or continue past this result. Avoid creating a new mailing until you know who may have received a copy.
- **Changed consent or sender**. A change to the approved selection or mail settings can stop delivery. Check the saved result and current permissions. Never reinstate a withdrawn subscription to complete a batch.

## Implementation

The saved record retains the full ordered group, with positions in the approved selection and one outcome per person. The record contains no addresses. The confirmation covers the full ordered selection, the current result record and the batch limit. Review and delivery use the same calculation to choose the first five waiting positions. Each attempt still needs an individual reservation, fresh consent checks and its own mail handoff. The next person can proceed only after a recorded acceptance. The separate simulation controls retain their original five-person limit.

## Verification

The installer passed 313 checks in 15 targeted local test groups, including fixture setup. The three new batch tests account for 30 checks. All mail was intercepted by local recorders. No external service or live inbox was tested.

- Four confirmations selected 5 people each from an ordered group of 20. The recorder captured 20 distinct message IDs and 40 personal links. The other two people on the approved selection received no handoff. Replaying a submitted form could not advance delivery. The same test rejected 21 addresses, duplicates and invalid or unconfirmed addresses.
- In Dutch Advanced on a 390-pixel viewport, Reports showed 5 accepted and 1 waiting. Opening the report and returning to the mailing did not send a copy. The sixth required a separate confirmation. The complete result offered no further sending.
- A paused Alpha 110 mailing kept its first result on upgrade. Both old confirmations were rejected. A new review offered only the untouched second person. Restore protection also kept incomplete restores on hold.
- A limited first batch stopped after 3 handoffs. The next review selected recipients 4 through 8. A lost response for recipient 4 marked that attempt uncertain and blocked the rest. In a separate run, withdrawal by recipient 6 after the second review prevented that whole batch and preserved the first 5 results.
- Smaller groups of 2 to 5, single-recipient review, group simulations, Help and delivery reports were exercised. The mail tests included WP Mail SMTP 4.11.0 with a forced sender and a dedicated SMTP connection. Local fixtures used WordPress 7.0, PHP 8.4.27, MySQL 8.4.13, YOOtheme Pro 5.0.59 and Chromium 156.

All 110 plugin PHP files passed syntax checks. The Dutch catalog contains 2,104 translated messages. All 117 installer files matched the checked sources. See [running the tests](../tests/editor/README.md#delivery-in-batches).

| Test group | Passed |
| --- | ---: |
| `help-browser` | 55 |
| `newsletter-delivery-history` | 13 |
| `newsletter-delivery-reports` | 13 |
| `newsletter-group` | 23 |
| `newsletter-group-batches` | 11 |
| `newsletter-group-batches-browser` | 6 |
| `newsletter-group-batches-safety` | 13 |
| `newsletter-group-delivery` | 25 |
| `newsletter-group-delivery-browser` | 20 |
| `newsletter-group-delivery-faults` | 18 |
| `newsletter-group-delivery-routes` | 11 |
| `newsletter-group-delivery-upgrade` | 10 |
| `newsletter-guided` | 19 |
| `newsletter-single-browser` | 16 |
| `wp-upgrade` | 60 |
| **Total** | **313** |

Installer SHA-256

`a721f50ecf5c4161351efcf58b07d02062258c866d7baaf2acb92926dcb6d70b`
