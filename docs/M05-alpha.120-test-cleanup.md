# Alpha 120 · Temporary test cleanup

26 December 2026

## How to use it

Back up the staging database before removing records. In **YT News → Tools → Maintenance → Review test data**, check the items you recognize. Only eligible fictional subscribers ending in `.invalid` are preselected. An active list stays in place. If you have finished testing a particular list, archive it before reviewing it for removal.

You can select saved trial mailings, private newsletter drafts, eligible archived lists and individual unverified, unlinked mailboxes. The screen identifies required selections. Review the selection and confirm permanent deletion. The tool requires the privacy journal, available under Reports.

## Boundaries

- The button is available to authorized administrators on single-site HTTPS installations during the alpha series. Setting `YT_NEWS_ALPHA_CLEANUP` to `false` disables the panel and write route early. The version check refuses every non-alpha build. A true override cannot bypass it.
- Subscriber records with active holds, suppression, privacy requests, non-simulated consent history or recorded withdrawals stay protected. Real addresses with membership history are excluded. List and campaign names alone never establish test status.
- Mailings with real recipient selections, delivery approvals, live queue rows or any durable send receipt stay protected. Rehearsals that are still running, interrupted or within their one-hour rate window cannot be removed. Drafts tied to retained mailings or unrelated WordPress data stay protected.
- Confirmation rechecks the signed inventory and dependencies inside a transaction with the site worker and suppression locks. A changed plan requires another review. The operation records an aggregate count in the existing journal. No database tables or sequences are reset. Settings, delivery budgets, suppression keys, YT Forms data, ordinary WordPress posts and media are preserved.

## Verification

[Isolated qualification](https://github.com/hankimuye/YT-News/actions/runs/51906172576) used disposable WordPress 7.0 and MySQL databases with PHP mail disabled. The paired tests use a theme version stub. No owner site or inbox was used.

On a fresh site 115 paired checks passed. After upgrading from Alpha 119, 113 paired checks passed. Another 60 News lifecycle checks passed. The cleanup tests exercised the actual administrator form, permissions, a stale preview, duplicate and truncated selections, holds, a failed delete, a disabled build and a second attempt after success.

On both sites one confirmed operation removed 1,000 synthetic subscribers together with their selected test list, saved audience, rehearsal approval, mailing and draft. Tests checked that an opaque delivery receipt protected related data and that the bulk operation preserved protected contacts, ordinary posts, form data, mail settings and earlier audit entries. The separate 1,000-copy delivery simulation still used only local recorders.

Installer SHA-256 for YT News 0.1.0-alpha.120 is `909fc1047eb4418fb48fc300d5b7dbe0a0c22c910322415511f78f19aee82ba4`. The YT Forms 1.1.0-rc.1 installer remains unchanged.
