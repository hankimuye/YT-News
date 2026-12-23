# M04 · Alpha 109 · Small group checks

23 December 2026 · WordPress plugin 0.1.0-alpha.109

A small group check simulates delivery for two to five confirmed subscribers you choose. It checks the same personalized copies as a regular simulation and records each result in the existing queue. Nobody receives email. To see a message in your inbox, use **Send a test of this mailing**.

## Try a group

1. Save a selection with at least two confirmed subscribers. Open **Review and send → Advanced checks** as an administrator. Set up approvals if prompted. Review the content, sender and selection, tick the approval box and choose **Approve newsletter**. Approval alone sends nothing.
2. Open the approved copy under **Newsletters → Saved mailings** in Easy or **Campaigns** in Advanced. Under **Advanced checks**, find **Check a small group**. This appears while the approval is current and the mailing has no real delivery attempt.
3. Enter two to five different addresses from the approved selection, one per line. Choose **Review group**. Check the subject and addresses. The group review expires in ten minutes. Leaving the review at this point has no effect on the queue or limits.
4. Choose **Check group**. On first use, YT News prepares the full selection and holds the other subscribers. Only new checks in your chosen group use slots. **Group checked** shows the number completed. The result page omits addresses.
5. Reopen the mailing to check another group or continue with the usual newsletter checks. If a subscriber belongs to more than one list, that person still counts once. Completed simulations count toward the full newsletter.

For example, check five people from a selection of 22. The queue now has five completed checks and 17 waiting. Review a second group made up of one of those five and one new address. The first has **Already checked** beside it. The second uses one slot, leaving 16 waiting. A fully checked group has no action button.

## If a check stops

| Situation | What to do |
| --- | --- |
| Large selection | YT News may pause after setup or after a completed reader to keep the next request short. Choose **Continue group check**. |
| Site limit reached | Wait until the time shown. Choose **Continue group check**. |
| Page closed, connection lost or review expired | Reopen the approved mailing, enter the same addresses and review the current results. Completed readers keep their original records. |
| Another administrator used the queue | Review the current group again. The previous form cannot run another batch after the queue changes. |
| Automatic simulation running | Let it finish or pause it before starting a group. |
| Consent, mailing or sender changed | Review the current selection and settings. If the approval is out of date, start a new copy from the draft. |
| Uncertain result | Check the queue. An attempt started without a verified result. It cannot run again. **Close without retry** excludes that reader permanently from this mailing. A mailing with an uncertain, closed or skipped check cannot pass the full set of delivery checks. |

## Implementation notes

- A nonce binds each administrator request to the mailing, selected form fields and return location. The second form carries per-reader values tied to the current session, approval, restore state and worker generation. The server derives the original positions again. No submitted ordinal chooses a recipient.
- Queue setup and execution are separate. A stale first-use review cannot adopt a concurrently prepared queue. One queue revision covers the whole mailing. Group checks run in frozen queue order and never fill spare slots with another subscriber.
- Before reserving an attempt and again before recording its result, the simulation locks the approval and consent records. Each intent and its site-wide slot commit together. A missing result stays uncertain. Later batches may safely advance earlier positions without replacing prior evidence.
- The existing 20-second simulation limit stays in effect. Group checks aim to pause after five seconds at a completed reader. Slow first-time setup can return a continuation before any slots are used. An unexpected interruption during a reader still leaves the usual safeguards in place.
- The group introduces no new table, scheduled work, stored address list or handoff to a mail provider. Installing over Alpha 108 preserves existing records. A separate real delivery still requires explicit confirmation for one subscriber. Bulk and scheduled sending remain disabled.

## Verification

The installable ZIP passed 353 checks in 21 targeted test groups, including fixture setup. 67 of these checks were in the five group-specific tests. These local tests cover a subset of the full release requirements.

- A 22-reader mailing recorded five selected readers, then one new reader in a second overlapping group. The regular queue completed the remaining 16. The separate one-reader confirmation remained available.
- The 1,000-reader test covered ten overlapping lists and 50,000 memberships. Checking five selected readers left 995 waiting and used five slots. Reordering and resubmitting the same group left the saved results unchanged.
- Development testing found that the largest selection could exceed the batch time limit during a reader. In the corrected build, the large test resumed after setup and between completed readers. A second test advanced the local timer by six seconds and verified that the group stopped before starting the next reader.
- A terminated process left one uncertain attempt. A lost commit reply, a competing automatic simulation, a restore hold, a consent withdrawal between readers and changed permissions were tested. An upgrade from Alpha 108 retained unfinished attempts, existing delivery results and previous allowance usage.
- Offline Chromium 156 covered English desktop Easy with JavaScript disabled and Dutch mobile Advanced with touch controls. Disposable WordPress 7.0 used PHP 8.4.27 and MySQL 8.4.13. WordPress mail and SMTP used private local recorders. No live newsletter was sent.

All 109 plugin PHP files passed syntax checks. The Dutch catalog contains 2,067 translated messages. All 116 files in the installer matched the checked sources. See [running the tests](../tests/editor/README.md#small-group-checks).

| Test group | Passed |
| --- | ---: |
| `help-browser` | 52 |
| `newsletter-attempts` | 22 |
| `newsletter-attempts-exit` | 7 |
| `newsletter-batch` | 7 |
| `newsletter-batch-guards` | 16 |
| `newsletter-delivery-reports` | 13 |
| `newsletter-group` | 23 |
| `newsletter-group-browser` | 18 |
| `newsletter-group-capacity` | 4 |
| `newsletter-group-faults` | 16 |
| `newsletter-group-timing` | 6 |
| `newsletter-guided` | 19 |
| `newsletter-guided-browser` | 10 |
| `newsletter-optimization-guards` | 8 |
| `newsletter-optimization-locks` | 5 |
| `newsletter-optimization-upgrade` | 11 |
| `newsletter-queue` | 10 |
| `newsletter-rate` | 13 |
| `newsletter-single-faults` | 12 |
| `newsletter-worker` | 21 |
| `wp-upgrade` | 60 |
| **Total** | **353** |

Installer SHA-256

`a374f6d98e30aaffbe8522f4200a5f9b3bf22866b9dfec417f5915ee0e46fa83`
