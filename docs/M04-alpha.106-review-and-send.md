# M04 · Alpha 106 · Review and send

23 December 2026 · WordPress plugin 0.1.0-alpha.106

**The test email is optional.** You can go straight from a saved selection to **Review and send**. YT News checks the mailing and stops at a separate confirmation screen. This alpha still allows one real delivery attempt to one confirmed subscriber per approved mailing. It cannot send to a whole list or schedule a send.

## Try it with your own address

Install the ZIP over Alpha 105. Keep your normal WordPress mail plugin enabled. For a real delivery, use an inbox you control that has already confirmed its subscription to a selected list. Check the saved sender, reply address, footer contact and published contact page first.

1. Write the newsletter in YOOtheme, save it and open **Preview email**.
2. Choose **Select recipients**, pick the lists, then choose **Review subscribers** and **Save selection**.
3. If you want to see a sample in your inbox, use **Send a test of this mailing**. You can return to the same selection afterwards. To skip the sample, go directly to the next step.
4. Choose **Review and send**. Read the subject, check the sender and look at the HTML and plain text. Enter your confirmed address, approve the version and selection if asked, then choose **Continue to confirmation**. This step sends nothing.

On the last screen, verify the address, subject, sender, reply address and delivery method. **Back without sending** stops here. To make the actual delivery attempt, tick the checkbox and choose **Send newsletter to one subscriber**. That copy includes personal unsubscribe links. An accepted result means the mail service accepted the handoff. Check your inbox to confirm arrival.

| English | Nederlands |
| --- | --- |
| Save selection | Selectie opslaan |
| Review and send | Controleren en verzenden |
| Choose one subscriber | Kies één abonnee |
| Continue to confirmation | Verder naar bevestiging |
| Back without sending | Terug zonder te verzenden |
| Send newsletter to one subscriber | Nieuwsbrief naar één abonnee verzenden |

## If the review takes time

Keep the page open. YT News checks the selection in groups of up to 20. With 22 eligible subscribers it may check the first 20, wait for capacity and then check the remaining two. Only the one address you chose appears on the final confirmation. The default allowance of 20 attempts per minute and 1,000 per hour is shared with other mail activity. A completed check can also leave a short wait for the final delivery slot.

- If scripting is disabled, choose **Continue checks** after any displayed wait.
- If you close the page or the review expires, reopen **Newsletters → Saved mailings** and enter the address again. Completed checks are reused when still valid. The preparation form lasts up to two hours. Final confirmation lasts ten minutes.
- If the address is outside the selection, check its spelling and the current subscription to the selected list. If the sender, newsletter or consent has changed, review the updated selection before proceeding.
- If a previous automatic check is already running, let it finish or pause it in **Advanced checks**. The individual tools remain available there for troubleshooting.
- If delivery was already attempted, reopen the saved result. For an uncertain result, inspect the provider log before taking further action. The mailing cannot be submitted a second time.

## Implementation and upgrade

Opening the review does not create an approval, queue or delivery attempt. The first authorized submission checks the current selection and address before preparing the approved copy. Each continuation uses a signed form tied to the operator, selection, chosen recipient, queue revision and current restore state. The address stays out of continuation fields and URLs. The open page advances the checks without creating a scheduled job. Only the separate [single-subscriber confirmation](M04-alpha.105-single-subscriber.md) can hand off a newsletter.

The in-place upgrade checks cover a prepared mailing, an interrupted run and a mailing with a recorded result. Existing limits and delivery records remain in effect. The test instructions are in the [editor test guide](../tests/editor/README.md#guided-newsletter-review) and the [WordPress test guide](../tests/wordpress/README.md).

## Verification

The packaged ZIP passed 657 checks in 31 targeted test groups on disposable WordPress 7.0 with PHP 8.4.27 and MySQL 8.4.13. Counts include fixture checks. These groups cover the changed workflow and related delivery controls. They are a subset of the full release suite. Browser runs used Chromium 156 with English desktop and Dutch mobile views. The mail tests used local recorders, including a WP Mail SMTP Lite 4.11.0 fixture. No production mail server or live subscriber was used.

All 105 plugin PHP files passed syntax checks. The Dutch catalog covers 1,965 messages. All 112 packaged files matched the checked sources.

| Test group | Passed |
| --- | ---: |
| `help-browser` | 46 |
| `newsletter-approval` | 41 |
| `newsletter-approval-browser` | 24 |
| `newsletter-approval-smtp` | 14 |
| `newsletter-attempts` | 22 |
| `newsletter-attempts-browser` | 16 |
| `newsletter-batch` | 7 |
| `newsletter-batch-browser` | 20 |
| `newsletter-flow` | 31 |
| `newsletter-flow-browser` | 26 |
| `newsletter-guided` | 19 |
| `newsletter-guided-browser` | 10 |
| `newsletter-guided-upgrade` | 8 |
| `newsletter-messages` | 27 |
| `newsletter-messages-browser` | 18 |
| `newsletter-optimization-upgrade` | 11 |
| `newsletter-queue` | 10 |
| `newsletter-queue-browser` | 22 |
| `newsletter-readiness` | 21 |
| `newsletter-readiness-browser` | 16 |
| `newsletter-single` | 17 |
| `newsletter-single-browser` | 16 |
| `newsletter-single-faults` | 12 |
| `newsletter-single-routes` | 28 |
| `newsletter-worker` | 21 |
| `newsletter-worker-browser` | 10 |
| `newsletter-worker-routes` | 16 |
| `selection-trial` | 7 |
| `subscriber-selection` | 35 |
| `subscriber-selection-browser` | 26 |
| `wp-upgrade` | 60 |
| **Total** | **657** |

Installer SHA-256

`a30b5832906676bab42e34d272662fdd8e123c73919a19e987025a347e56c696`
