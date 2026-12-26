# Alpha 122 · Your first newsletter

Activate YT News on a new single-site WordPress installation. Standard individual activation takes the site administrator to the welcome screen. After bulk activation or a command-line installation, open **YT News → Dashboard**.

An upgrade or reactivation keeps the site's current setup. To try the wizard on an existing installation, use **YT News → Dashboard → Start newsletter setup** (*Nieuwsbrief instellen*). You can do this without resetting the site.

## Walk through setup

1. **Welcome** · Choose **Get started** to prepare and check the mailing list database. Opening the welcome screen leaves the tables alone.
2. **Mailing list** · Name the list, check who is responsible for it, choose the language and edit the suggested consent notice. Save the list and notice together. When an active list already has a notice, the wizard moves past this step.
3. **Signups** · Choose a public contact page on the same HTTPS website and set up confirmations, or choose **Continue without signups**. If already configured, the existing page and confirmations stay in place. You can finish under **Settings → Contact** and **Subscribers**. To collect subscriptions, add and review a YT Forms signup form separately.
4. **Draft** · Enter a title and choose a one-column or two-column layout. **Create and open draft** creates a private draft and opens it in YOOtheme. This step requires HTTPS and a compatible YOOtheme Pro installation. After saving, open **Preview email** to review subject, sender, reply address and footer before selecting any recipients.

Use **Skip setup** (*Instellen overslaan*) on any screen, even when a required field is empty. **Resume setup** (*Doorgaan met instellen*) returns to the unfinished step. Progress is shared by site administrators. Completed steps stay saved. Unsaved field edits are discarded. Setup never adds a subscriber, publishes a form, schedules delivery or sends mail.

## Verification

The [26 December 2026 verification run](https://github.com/hankimuye/YT-News/actions/runs/51913779066) passed 529 WordPress checks. The fresh pair passed 236, the upgrade pair passed 233 and the separate lifecycle tests passed 60. The environment used WordPress 7.0, PHP 8.3.6, MySQL 8.0.46 and a compatibility stub for YOOtheme Pro 5.0.59.

The run verified single and bulk activation, reactivation after skipping, resume with a saved list, invalid consent and contact settings, confirmation setup, optional deferral, private draft creation and repeat submissions. No subscriber or message was created by setup. The separate 1,000-recipient delivery simulations used local recorders. Offline Chrome checked all four steps at 320, 402, 768 and 1200 pixels, including keyboard skip with empty required fields.

The editor check stops at the authenticated handoff. Saving a layout inside the licensed YOOtheme editor remains a staging check.

The verified installer contains 130 files and has SHA-256 `2cb6af4613c542330981829a19bc36978e47110e4009ad8017156342985f0b0d`.
