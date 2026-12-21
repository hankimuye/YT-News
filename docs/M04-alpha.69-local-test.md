# M04d · Local delivery test · 21 December 2026

1. Open **YT News → Settings → Email delivery**. WordPress mail works with the defaults. For dedicated SMTP, save a [fictional login](M04-alpha.68-delivery-settings.md) first.
2. Save any changes to the delivery method. Check the method shown above the test form.
3. Leave **Test recipient** set to `preview@example.invalid` and choose **Run local test**. No campaign or subscriber list is required.

The plugin prepares a sample in memory and checks the recipient, HTML and plain text. For SMTP, it also checks that the saved login can be decrypted and uses the saved port. If the login is unavailable, the SMTP test is blocked. It never switches to WordPress mail on failure.

The test calls no site mail hooks and opens no mail connection. A successful result cannot confirm provider authentication or inbox delivery. M04 remains open and live delivery stays disabled.

The form accepts one address ending in `@example.invalid`. Reload Settings if the form is 15 minutes old or the saved settings have changed. The result appears once. Refreshing does not repeat the test. Local tests and test downloads share the site limit of five per minute and 50 per hour.

## Verification

The [isolated checks](../tests/editor/README.md) passed on WordPress 7.0, PHP 8.4.27, MySQL 8.4.13 and YOOtheme Pro 5.0.59. The 565 checks include 25 local test cases and eight browser checks in English at 1366 pixels and Dutch at 390 pixels. All 116 PHP files passed syntax checks. The installer contains 79 plugin files.

ZIP SHA-256 `9b8aa6fb02c0a56ad93fb4996cf6a546ada9355fbd7f51c254f92dfd8d565325`
