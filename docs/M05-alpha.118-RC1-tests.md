# Alpha 118 and YT Forms 1.1.0-rc.1

23 December 2026 · Isolated tests only

This build retains the [Alpha 117 subscription workflow](M05-alpha.117-forms.md) and the same [Forms RC1 installer](https://github.com/hankimuye/Forms4YT/blob/42df8d56465693990b42a895761728a85aac017b/docs/newsletter-candidate.md). Test Alpha 118 over Alpha 117 on a disposable site. Reopen any group delivery confirmation after the update. Previously recorded handoffs stay in the history. There is no new Forms download required for sites already testing RC1.

## Findings

- With the real newsletter link code in 32-bit PHP, Alpha 117 could issue an individual confirmation or withdrawal link but failed at the first campaign recipient. The host could not encode an eight-byte integer with PHP's J format. Alpha 118 preserves that format on 64-bit hosts. On a 32-bit host it writes the same eight bytes using two words and rejects converted IDs outside the local range. The URL and token format stay unchanged. The tests reproduced the original failure and verified the corrected path.
- The first upgrade rehearsal accepted a group confirmation issued before the update. The final build advances the group confirmation revision. The repeat test rejected the old initial and continuation approvals and resumed an interrupted 12-person group without duplicating the first five handoffs.
- The Forms keyboard test had assigned a JavaScript object directly to a data attribute. The corrected test uses serialized JSON as the plugin does. All changes to the Forms candidate branch during this run were to tests and documentation.

## Recorded evidence

| Run | Result | Boundary |
| --- | ---: | --- |
| News admission and paired AJAX submission | 79 + 15 passed | SQLite in memory, WordPress functions supplied by tests |
| Administrator review through recipient confirmation and withdrawal | 30 passed | Real token classes also exercised with the system Sodium library |
| Delivery, reports, saved selections, recovery, personalization and Alpha 117 upgrade | 159 passed | Includes 1,000 distinct synthetic copies in 50 simulated background callbacks |
| Newsletter wire format and cross-plugin token checks | 15 + 12 passed | 32-bit PHP, host library adapter |
| YT Forms PHP and upgrade checks | 484 passed per runtime | 468 assertions after removing repeated contact tests, plus 16 upgrade checks on both PHP 8.3 and 7.4 |
| Browser | Passed | Embedded Chromium 83, 11 intercepted newsletter requests, two ordinary requests, keyboard and Dutch status checks |

The News runs used 32-bit WordPress Playground PHP 8.3.0-dev. Forms also ran on PHP 7.4.31-dev with the WordPress compatibility function for the Builder check. Both Forms runs used the supplied YOOtheme Pro 5.0.59 Builder classes and real OpenSSL. The original Forms 1.0.0 ZIP supplied the two older forms used in the upgrade checks.

For the additional token run, an isolated adapter connected PHP to the installed libsodium 1.0.18 through private pipes. Only the test selection of the two token classes was adjusted to use the available functions. The extracted plugin files were unchanged. Both the 30 confirmation cases and the three message cases passed again with actual plugin tokens. The 1,000 personalized HTML and text pairs used 2,000 recipient-specific links. These repeats are already included in the table. The scheduled-delivery recorder and the message-personalization test ran separately. No external delivery was attempted.

## Native runner verification, 23 December 2026

The [first isolated GitHub Actions run](https://github.com/hankimuye/YT-News/actions/runs/51351670550) passed on Ubuntu 24.04 with 64-bit PHP 8.3.6, OpenSSL 3.0.13, Sodium 1.0.18, Google Chrome 158.0.8127.88, WordPress 7.0 and MySQL 8.0.46. The runner rebuilt Alpha 118, Forms RC1 and the Alpha 117 baseline from pinned commits. All three ZIP hashes matched the saved installers. All 141 PHP files passed native syntax checks. No licensed theme files, real site credentials or subscriber records were copied to the runner.

| Check | Result |
| --- | --- |
| Forms on native PHP | 462 distinct checks plus 16 upgrade and endpoint checks passed. The six licensed Builder assertions were covered by the separate local runs. |
| News services and integration | 310 checks passed, including 15 paired AJAX cases. Confirmation and newsletter message tests used the plugin token classes with the native Sodium extension. |
| Background delivery and upgrade | The recorder received exactly 1,000 unique synthetic handoffs across 50 simulated callbacks. The upgrade invalidated earlier group confirmations and preserved completed work. |
| Chrome | Both conventional form submissions, 11 intercepted newsletter requests, duplicate protection, keyboard focus and Dutch feedback passed. |
| WordPress and MySQL | 38 paired checks passed on each of a fresh installation and an upgrade. Separate database sessions contended for the same lock. There was one pending enrollment and no partial write or automatic grant. |
| News without Forms | 60 core checks passed, including permissions, suppression, visitor confirmation and withdrawal, upgrade and reactivation. |

The totals overlap earlier local runs. The browser used local responses. The WordPress tests invoked the real hooks in PHP CLI and used a theme version stub. The background worker and personalized message checks used separate fixtures. The PHP mail function was disabled. The disposable database was removed at the end of the job.

The [extended run](https://github.com/hankimuye/YT-News/actions/runs/51352523455) repeated the original 38 paired checks and added 20. All 58 passed on each installation. The runner exercised both plugin load orders. An unchecked box left the newsletter tables unchanged. When the local recorder declined a contact notification, only the mapped newsletter address received a pending membership. The reply address remained outside the audience.

With News disabled, a cached combined form could still send to the local contact recorder. It created no subscription and reactivation replayed nothing. With Forms disabled, News retained its audience. Temporarily installing the verified Forms 1.0.0 ZIP removed the newsletter endpoint. Both legacy endpoints rejected cached newsletter submissions. Restoring RC1 preserved the pending membership without sending a message.

The public runner used a theme compatibility stub and intercepted mail. A full editing session in the licensed YOOtheme interface, live challenge providers and delivery to a real test inbox remain outside these checks. The plugin installers are unchanged. These results do not authorize a public release.

## Repeat the checks

The [tested workflow at the qualification commit](https://github.com/hankimuye/YT-News/blob/5a33f4133c8540acbbeb1cfb20065590966d2f52/.github/workflows/rc1.yml) records the exact versions and setup. The temporary workflow was confined to a separate branch. Use the [disposable WordPress instructions](../tests/wordpress/forms/README.md) for the paired runs. To repeat only the PHP token and submission checks, use native PHP 8.3+ with Sodium, OpenSSL and SQLite3.

```bash
set -eu
for case in forms-signup forms-confirmation newsletter-token paired-tokens group-messages
do
    php -d disable_functions=mail "tests/editor/$case.php"
done
php -d disable_functions=mail tests/editor/forms-signup.php ../Forms4YT/yt-forms
```

## Installers

| File | Files in ZIP | SHA-256 |
| --- | ---: | --- |
| YT_News_0.1.0-alpha.118.zip | 121 | `63c8d49eff3f97ceac511a8c49c1effbdbabd6a6bd5415be2a7984ebe11ca8cc` |
| YT_Forms_1.1.0-rc.1.zip | 44 | `46f9c62b7e5dc85c0e9ad0936bdb4373093887ef1c9dd790449e553f036eb064` |
