# M01 local verification

Use a fresh scratch copy of the exact candidate with the plugin extracted as yt-news next to tests. Never use an existing site, real subscribers, an outbound mailer, or a production database. The test scripts deliberately interrupt operations and exercise synthetic removal. Destroy the disposable database and private test directories after testing.

## Isolated PHP
Run PHP 8.4 with intl and sodium. Lint all plugin and test PHP files. Run the m01-access, m01-contact, m01-expiry, m01-local, m01-retention-policy, m01-retired-bootstrap, m01-retirement and m01-review PHP files individually in separate processes. Require a zero exit status and no stderr. The public GET harness m01-unsubscribe-get.php takes either unsubscribe or confirmation. Expect a POST form, the privacy link, fragment clearing and no reflected UNTRUSTED_QUERY_TOKEN. These tests use adapters.

## Database suite
Use an isolated, unshared MySQL 8.4 service limited to 127.0.0.1 port 35078, with a disposable yt_news database and a private runtime directory set in YT_NEWS_TEST_RUNTIME. Provide its temporary local root password via a mode 0600 file named test-password in that directory. The test creates a second disposable schema and disconnects its own writer. Never expose the server or keep its credentials in source control.

Put unmodified WordPress 7.0 core in the runtime's wordpress directory. Its database, hooks, version and error files are used. Make a private tmp subdirectory and a php executable or wrapper there at the runtime root, supporting mysqli, intl, mbstring and sodium and disabling mail. Run the following in a fresh test directory with the environment variable above set.

```sh
YT_NEWS_DISPOSABLE=yes "$YT_NEWS_TEST_RUNTIME/php" -d disable_functions=mail -d error_reporting=-1 -d display_errors=stderr tests/m01-database.php
```

All scenarios are mandatory. The runner issues real SQL, starts independent database connections, injects faults and dispatches visitor page handlers through separate CLI processes. It simulates roles, upload validation, the host web root, HTTPS, WordPress options wrappers, scheduling and selected timestamps. The separate wordpress directory contains instructions for the real core lifecycle and upgrade tests. Neither suite qualifies a live web server.
