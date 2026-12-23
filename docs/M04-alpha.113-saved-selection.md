# Alpha 113 · Review saved selection

A saved selection of 1 to 20 eligible subscribers can now go straight to the private address review. The administrator no longer has to copy each email address into the mailing.

Install over Alpha 112 and reopen any group confirmation page. Existing results and completed checks carry over. A group that has already started keeps its membership and order.

## Try it

1. From the preview, choose **Select recipients**, pick your lists, choose **Review subscribers** and save the selection. The saved selection includes eligible subscribers across all pages and filters. A person on several chosen lists counts once.
2. Open **Review and send**. Check the subject, sender, reply address, newsletter and subscriber count. Tick the approval box if prompted. Choose **Review saved selection**. These checks send no email.
3. The private page shows the selected addresses in alphabetical order. Check each address and the count on the button. Choose **Back without sending** to cancel.
4. To send real emails, tick the final box and confirm. With more than five subscribers, leave the page open to follow progress and pause between batches. Without JavaScript, the button confirms up to five at a time. See [progress and recovery](M04-alpha.112-group-progress.md#when-delivery-pauses).

For a smaller group or a different order, expand **Send to a small group** and enter the addresses manually. For one person from a larger selection, choose **Choose one subscriber**. Selections above 20 only offer manual choices. The plugin never picks the first 20 automatically.

## When the selection changes

If someone unsubscribes, a permission changes or an address no longer matches the saved selection, review the current subscribers. Do not restore a withdrawn subscription just to complete a send. Check existing delivery results before preparing another mailing. Confirmation of a group fixes the recipient order once the first attempt begins.

The new form submits a signed selection reference and count. The server resolves the complete eligible group through the existing approval service. It rejects missing, duplicate, invalid or excess addresses before approving. If preparation pauses, the next request must still match the original signed choice. The final confirmation and delivery use the existing single-recipient or group path. No new tables, background sends or scheduled jobs are involved.

## Verification

The [isolated tests](../tests/editor/README.md#review-saved-selection) used the extracted installer, PHP 8.3.0-dev from WordPress Playground, a memory database, WordPress test doubles, a local mail recorder and a Node controller harness.

| Suite | Passed | Coverage |
| --- | ---: | --- |
| Saved selection | 40 | Groups of 1, 2, 6 and 20, rejection at 21, changed consent and addresses, approval, progress, manual choices and Dutch fallback |
| Group delivery and upgrade | 40 | Separate confirmation, replay prevention, limits, interrupted delivery and resuming after an Alpha 112 upgrade |
| JavaScript controller | 20 | Automatic progress, pausing, timeouts, missing responses and fallback |
| Total | 100 | No external email sent |

All 110 plugin PHP files passed syntax parsing. The Dutch catalog contains 2,123 translated messages. The installer contains 118 plugin files. Full WordPress, MySQL and YOOtheme integration, browser rendering and live inbox delivery remain unverified for this build.

Installer SHA-256

`59539d5af4e5d609671a7a5d4579fd9c0c52e19d9f4fc610970433aa881d5748`
