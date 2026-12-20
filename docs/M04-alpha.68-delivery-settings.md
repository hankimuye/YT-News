# M04c · Delivery settings · 21 December 2026

**YT News → Settings → Email delivery** sets the proposed route for new campaigns. WordPress mail is the default. Changing this setting leaves saved campaigns and their approvals alone. Saving opens no connection. Live sending remains disabled.

## Optional SMTP test login

Use fictional credentials only. The test hostname is fixed to `smtp.example.invalid`. The two options are STARTTLS on 587 and implicit TLS on 465. This build cannot connect to your provider.

1. For SMTP storage only, supply `YT_NEWS_SMTP_KEY` as a server environment variable or protected configuration constant. Use a fresh, independent 32-byte random key encoded in standard Base64. Generate it locally, for example with `openssl rand -base64 32`. Keep it outside the database, repository and public files. WordPress mail needs no key.
2. Open **SMTP test settings**, choose a port and enter both login fields. Choose **Dedicated SMTP** as the default and save. Both fields clear on reload. Leaving both blank preserves the login. Enter both again to replace it or change the port.
3. To rotate the key, make the old key temporarily available as `YT_NEWS_SMTP_PREVIOUS_KEY` and install a fresh current key. Select **Protect login with new key**. Verify the saved status with only the new key present. Keep any keys needed for retained backups in protected custody.
4. If the old key is lost, replace the login under a fresh key or choose **Remove SMTP login and use WordPress mail**. Removing the saved copy leaves the provider account unchanged.

The username and password share one AES-256-GCM record with a fresh 12-byte nonce and 16-byte tag. The site, setting, host, port and key identifier are authenticated. An invalid record or unavailable key blocks reuse. The plugin keeps the option out of autoload and returns no credential value to the form or diagnostics. During a restore hold, editing is disabled.

## Verification

The [isolated tests](../tests/editor/README.md) passed 28 settings checks, 8 Chromium checks and 496 existing checks. English and Dutch forms were exercised at 390 and 1366 pixels wide. All 115 PHP files passed syntax checks. The ZIP contains 78 plugin files.

SHA-256 `c5ce2bd5eb3adffc9033f18e425e6d944a0502d2a002a3f90123747d2772c6e3`

M04 remains open. The next step is an explicit test of the selected route with a local capture and fictional recipient. Saving a login does not verify it with a provider.
