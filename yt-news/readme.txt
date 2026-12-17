=== YT News ===
Version: 0.1.0-alpha.2
Requires WordPress: 7.0
Requires PHP: 8.3
License: GPL-3.0-only

DEVELOPMENT ONLY — M01a foundation and mailing lists.
Install only on the isolated staging site. No external runtime dependencies.
The plugin has no mailer or scheduling code, no subscribers, no public subscription endpoint, no YOOtheme or Forms4YT modification. It never sends mail. No newsletter delivery is implemented.

1. Upload the ZIP via Plugins > Add New > Upload Plugin; activate YT News.
2. Open YT News > Overview, review detected platform. If supported, click Initialize and verify database. This creates only the prefixed yt_news_lists InnoDB table and checks a synthetic insert and rollback. Initialization and schema state are persistent. Failure inhibits audience changes.
3. Open Mailing Lists. Create a synthetic list, archive it, check its ID is retained. Deactivate/reactivate; state and lists should remain. No automatic demo content is created.
4. Send back the displayed readiness and schema result and observations. If blocked, report its diagnostic code. Do not retry an unexpected schema without review.

MySQL-compatible 8.0.46-37 is an owner-approved additional staging qualification target, not a blanket claim of 8.0 compatibility. WordPress, Apache, PHP and YOOtheme versions supplied by owner, not independently tested. PHP source has not been runtime-tested in the build workspace. PHP lint was unavailable there. Actual database test must be run on staging.

M01a only: no subscriber data, purpose notices, CSV, confirmation, unsubscribe, privacy workflows or campaign work. List archive preserves ID; no purge or deletion in this increment. Default deactivation/uninstallation retains data and permissions. Administration uses WordPress capabilities and nonces. English translatable strings; Dutch translation and complete capability delegation flow remain later M01 work. The current administrator menu requires manage_options; the list commands additionally require the plugin capability. Do not use in production.


Alpha.2: scoped form field names, normalized boundary whitespace and line endings, direct plain-text validation, and safe classified list-operation notices. No schema change or reset. Actual original failure still unconfirmed.
