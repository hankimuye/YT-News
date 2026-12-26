# Alpha 131 · Recovery and database checks

The feature set is frozen. This preparation build clarifies the restore hold in English and Dutch. A hold pauses newsletter delivery as well as rehearsals. The review now explicitly asks the operator to verify later blocks, withdrawals and erasures. No schema migration, data cleanup or change to YT Forms is needed. Replace Alpha 130 in place and reopen any group confirmation screen. The alpha cleanup buttons are still available.

See the [operator guide](M06-operator-guide.md#back-up-and-restore) for the recovery procedure and the [evidence ledger](M06-evidence.md) for the remaining release decisions.

## Reproducible test record

The [isolated run](https://github.com/hankimuye/YT-News/actions/runs/51975996930) used [this test revision](https://github.com/hankimuye/YT-News/tree/10829624c2e815849a5dd9394d8fe1ae28676a36) and the [Alpha 130 upgrade source](https://github.com/hankimuye/YT-News/commit/88928cd466df33af3899a3cc50a518adacb24eb6). The optional [YT Forms 1.1.0-rc.2](https://github.com/hankimuye/Forms4YT/commit/2495f2eb4b5251cb53a81691d772abf9482f1540) was unchanged. The installation was disposable. It used synthetic addresses, a theme substitute and local transport recorders. No inbox, production data or exit route to a real mail service was used.

WordPress 7.0 and PHP 8.3.6 ran the following checks. Each row repeats the same paired and lifecycle tests on a different database.

| Database | Fresh install | Upgrade from Alpha 130 | Lifecycle | Failures |
| --- | ---: | ---: | ---: | ---: |
| MySQL 8.0.46 | 532 | 504 | 60 | 0 |
| MySQL 8.4.13 | 532 | 504 | 60 | 0 |
| MariaDB 10.11.20 | 532 | 504 | 60 | 0 |

The MySQL 8.0 job also ran the browser checks and the separate transport recorder exercise with 1,000 distinct handoffs. A network-disabled PHP 8.5.14 container checked syntax, article handling, subscription templates and release controls. This was a targeted compatibility check. The full WordPress database runs used PHP 8.3.6.

A private test with WordPress 7.0, SQLite, PHP 8.4.29 and YOOtheme Pro 5.0.59 checked the native builder, saved article references, subscriber page templates and guest pages. The separate JavaScript exercise used simulated responses. The Dutch catalog retained all 2,415 messages and their format placeholders. Connected email and physical device checks remain open.

## Two recovery exercises

**WordPress and database.** The [snapshot fixture](../tests/wordpress/forms/restore-hold.php) used a separate WordPress installation, a random table prefix and private test files outside its web root. It preserved an existing suppression, made a held copy of the plugin tables, options and scheduler state, released the original site and blocked a second address. Restoring the old database alone left an incompatible marker. Restoring its matching marker under an independent override still kept processing blocked. Removing the override left the original stored hold in place.

The fixture also checked missing key material, each missing review acknowledgement and reuse of an obsolete revision. It reapplied the second suppression from separate evidence before explicitly releasing the hold. Both addresses remained blocked on a fresh bootstrap. No delivery or rehearsal events returned. The fixture did not restore a full host image or a live database.

**Delivery record.** The [offline dispatch test](../tests/editor/restore-delivery.py) ran a group of 23 synthetic recipients through the actual delivery handlers with simulated SQL, time, WordPress, locks and transport. It saved a held snapshot after 20 accepted handoffs, then simulated a lost response for recipient 21. The test checked delayed events, a stale database with a newer marker, a matching stale pair under an external hold, and separately rolled-back delivery and budget records. Recovering the latest complete records kept the uncertain attempt on hold. No duplicate handoff occurred and the last two recipients stayed unsent.

**Operational limit.** A complete older backup cannot reveal later events. The tests supplied independent evidence for that reason. The operator must keep a restored site isolated and held if even one relevant outcome remains unknown. Earlier [rehearsal coverage](M03-alpha.64-restore.md) and these tests are partial evidence for P14, A27, Q27 and S23. They do not certify a real host migration, reapplication of a real erasure or a provider's delivery result.

## Installer identity

The installer contains 146 files under `yt-news/`, comprising 132 PHP files, six scripts, four stylesheets, the Dutch source and compiled catalog, the readme and the GPLv3 license. WordPress, its PHPMailer dependency, the proprietary theme, YT Forms, CI fixtures and private test files are outside the package. The plugin identifies GPL-3.0-only. The license text matched the local GNU GPLv3 copy after trimming trailing whitespace. File type and path checks and a targeted scan for private key material, common embedded credentials, tracking markers and Mailchimp references found no matches of concern. These checks are limited to the tested source.

Installer SHA-256 `57e7ef598a07f2c1a3b624e6b325b1af33ef37dad15382e74e87f9b6edade3fd`.

The [packager used for this run](https://github.com/hankimuye/YT-News/blob/10829624c2e815849a5dd9394d8fe1ae28676a36/tests/rc1/archives.py) checks path and content digests before writing. With clean checkouts at the revisions above, a fresh output directory and Python 3, run the following from the test revision. The first argument points to the YT News checkout, the second to Forms, and the third to the upgrade source. The resulting `news.zip` is the installable plugin.

```sh
mkdir -m 700 build
python3 -B tests/rc1/archives.py . ../Forms4YT ../YT-News-alpha130 build
sha256sum build/news.zip
```

No stable version, tag, public release or live deployment is implied by this preparation build.
