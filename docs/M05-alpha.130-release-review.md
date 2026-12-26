# Alpha 130 · Release preparation

Version 1.0 remains feature frozen. This build updates the installation guidance, corrects the delivery report, improves the newsletter preview on small screens and limits development controls to alpha builds.

## Install over Alpha 129

1. Make a current backup and replace YT News in place using **Plugins → Add New → Upload Plugin**. Leave YT Forms 1.1.0-rc.2 and the existing form in place. No database migration or reset is needed.
2. Open **YT News** and check for **Alpha 130**. The diagnostic report should identify the same version. The setup wizard remains optional. New installations can choose **Get started** and existing installations can choose **Start newsletter setup**. After skipping, choose **Resume setup** on the dashboard.
3. Close any group delivery confirmation screen left open across the upgrade. Reopen the saved mailing and review the current recipients before confirming. Old confirmation screens cannot start a new group delivery. Installation does not start a campaign.
4. Use **Preview email** to compare desktop, mobile and plain text. In a draft with linked articles, use **Refresh articles** and compare the two versions before deciding whether to replace the sections. See the [article review walkthrough](M05-alpha.129-article-review.md).
5. A passing **Delivery readiness** check reports that delivery requires separate confirmation. Running the check sends nothing. A real test email, a visitor requesting signup and an explicitly confirmed mailing can each send email.

## Which controls stay available?

| Operation | Alpha 130 | Release candidate and stable |
| --- | --- | --- |
| Selective test cleanup and full reset | Available unless disabled | Disabled even with the alpha switch on |
| Separate Consent Test exercise and development download for synthetic records | Available | Disabled |
| Start a failure drill or simulate an interruption | Available | Disabled |
| Offline test reset and fixture retirement | Restricted to eligible offline test environments | Disabled |
| Rehearse delivery, resolve a previous hold, create a checkpoint or handle a privacy request | Available | Available |

The existing permission, confirmation and eligibility checks still apply. To hide both cleanup tools on an alpha installation, set `YT_NEWS_ALPHA_CLEANUP` to `false`. This does not change the build or disable other alpha tools. **Do not run cleanup or reset to install this update.** A full reset can erase real subscription and delivery records.

## What remains before release

See [staging acceptance](M05-staging-acceptance.md) for the exact build and test results. The release checks use modified version headers on disposable copies to test availability. They produce no additional distributed build.

The next integrated review still needs real phone and desktop checks with the target WordPress and YOOtheme installation, controlled delivery to nominated inboxes, email client rendering, backup and restore evidence, and a final review of permissions, privacy settings, packaging and documentation. The [implementation plan](IP-01-implementation-plan-v1.0.md) keeps connected testing, release-candidate approval and public release separate. Nothing in this upgrade authorizes a live mailing.
