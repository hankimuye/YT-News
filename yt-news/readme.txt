=== YT News ===
Version: 0.1.0-alpha.3
Requires WordPress: 7.0
Requires PHP: 8.3
License: GPL-3.0-only

DEVELOPMENT ONLY — M01b local subscriber records and pending list associations.
Install only on owner-confirmed isolated staging; no real addresses; email disabled.
No mailer, queue, public enrollment, actual consent, Forms4YT modification or YOOtheme code.
Existing list table/state is unchanged; do not reinitialize or reset it.

1. Replace alpha.2 via WordPress ZIP upload. Confirm original mailing lists remain.
2. YT News > Subscribers > Initialize subscriber storage. Creates two namespaced InnoDB tables and verifies cross-table rollback. On failure report the short diagnostic; no automatic recovery or deletion.
3. Add test@example.invalid, then test@EXAMPLE.INVALID (already recorded). Add a second synthetic mailbox. Search for test. Test@EXAMPLE.INVALID (case-only local part variation) should mark test for review, not create another record.
4. Open Manage lists for a separate unverified mailbox. Associate an active list; pending only. Remove; retained as removed and cannot be re-added in this increment. Archived lists cannot be assigned.
5. No subscriber is eligible for delivery. No verification, consent purpose, CSV import, deletion, privacy/suppression workflow or actual mailing present. No public or production use.

ASCII dot-atom local parts; ASCII domains including existing A-labels. Unicode-domain conversion and SMTPUTF8 not qualified and rejected. UTF-8/length validation and read-only bounded search. Case collision conservatively quarantines existing record, refuses second. No real address or DNS verification. No names/profile fields added. English translatable strings. Subscriber table and membership schema separately versioned; list schema remains 1. No PHP lint/runtime tests in build workspace; owner staging verification required. Data preserved on deactivate/uninstall by default.
