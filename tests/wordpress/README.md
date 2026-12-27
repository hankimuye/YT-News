# Isolated WordPress lifecycle verification for YT News 1.0.0-rc.3

For the maintainer only. The test installs a temporary single site into an empty, disposable MySQL service. It activates the specified YT News ZIP, exercises roles, signed actions, data and visitor hooks, requests core deletion of that temporary plugin copy, then extracts the ZIP again to check reactivation. Use a disposable workspace and an isolated MySQL instance without access to any other site. Never run on staging, production, or an existing WordPress installation.

Provide unconfigured WordPress 7.0 core (WordPress/WordPress tag 7.0, commit b16cd68ea199838d8f9daf0ff7e3f35042ba0ad0), PHP CLI with mysqli, intl, mbstring, sodium and required WordPress extensions, Python 3 and a fresh isolated MySQL server on loopback 127.0.0.1 port 35078. The server must have a database named yt_news and the temporary root password in a private file named test-password within the local test runtime directory. The runtime can be shared with the separate database suite. No credentials or core files belong in this archive.

Set YT_NEWS_WP_CORE to the absolute path of the clean WordPress tree, YT_NEWS_TEST_RUNTIME to the private runtime directory, YT_NEWS_WP_SCRATCH to a private temporary directory and YT_NEWS_PHP to the PHP CLI executable. Only after verifying these point to the disposable environment, run the following command alongside this file, replacing the ZIP path.

```sh
YT_NEWS_DISPOSABLE=yes python3 run-wp.py /absolute/path/to/YT_News_1.0.0-rc.3.zip
YT_NEWS_DISPOSABLE=yes python3 run-wp.py /absolute/path/to/YT_News_1.0.0-rc.3.zip /absolute/path/to/YT_News_1.0.0-rc.2.zip
```

The runner uses a unique random table prefix and working directory per run. It removes its temporary files. Discard the whole test database server after the run. The temporary must-use guard blocks HTTP requests through WordPress and treats mail attempts as errors. PHP mail is disabled. WordPress's own installation email function is suppressed before wp_install. The optional YT_NEWS_CAPTURE_PAGE=yes flag is for private inspection of the synthetic Dutch diagnostics HTML fragment only. Leave it unset for ordinary verification.

Core bootstrap starts at wp-settings.php, with real WP user roles, nonces, plugin lifecycle and persistence. The fixture injects the current account and CLI request variables, including an HTTPS server flag. It dispatches anonymous admin_post_nopriv hooks directly, tests WordPress gettext with nl_NL forced via locale filter, and invokes the scheduled callback in a cron context. It tests no real network, browser, web server, physical cron timing, user login form, YOOtheme, Forms4YT or mail delivery. WordPress core was loaded from the required subset of unchanged files at the cited commit. The test does not need any theme, third-party plugin or preconfigured site.

The fresh run checks 56 assertions. The 60-assertion upgrade run creates a list, membership, suppression and tokens under RC2, swaps the isolated plugin files before the next request, then checks the RC3 state and exercises both pre-existing links. It verifies that cleanup, reset, the development consent exercise and the synthetic download handlers stay disabled across the upgrade and that neither version creates the old consent test store. Both runs verify the RC3 diagnostic version, check the normal privacy and local consent handlers and confirm that reinstall leaves development controls disabled. The upload transport and WordPress update UI are outside this fixture.

With YT_NEWS_CAPTURE_PAGE=yes the first eligible redacted test page is saved as diagnostics.html alongside the runner. Use a fresh private directory and run `node diagnostics.cjs diagnostics.html` there to check the rendered report and its copy logic with in-memory browser adapters. No browser or system clipboard is involved.
