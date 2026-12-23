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

## Remaining verification

Use native 64-bit PHP 8.3+ with Sodium, OpenSSL and SQLite3 to repeat the PHP tests below. The paired WordPress 7.0 and MySQL fixture is [documented separately](../tests/wordpress/forms/README.md). It has passed syntax and refusal checks only. Its default theme stub covers version detection. The actual editor, current browsers, database concurrency, connected challenge providers and inbox delivery remain unverified. Keep connected operations separate from this offline run. This record grants no release approval.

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
