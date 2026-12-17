=== YT News ===
Version: 0.1.0-alpha.5
Requires WordPress: 7.0
Requires PHP: 8.3
License: GPL-3.0-only

DEVELOPMENT ONLY — M01d: default consent notice, notice history and local global suppression.
Install only on owner-confirmed isolated staging; no real addresses; email disabled.
No mailer, queue, public enrollment, actual consent, Forms4YT modification or YOOtheme code.
Existing list and subscriber records are preserved; never reset their storage.

1. Replace alpha.4 via WordPress ZIP upload. Confirm original lists/subscribers remain.
2. YT News > Consent & Import > Initialize consent-purpose storage only if uninitialized. If not ready, report the diagnostic; no automatic recovery.
3. Select an active list. The notice field is prefilled for new lists; edit as required, then save a synthetic plain-text notice, controller name and language.
4. Save the same notice again: version unchanged. Change the notice: version increases. Read-only history shows the original version.
5. Upload a CSV with a single column headed email, up to 100 data rows/64 KiB. Preview is read-only. Only new canonical records can be imported after explicit confirmation. Existing, duplicate, invalid and case-conflicting addresses are skipped without changing existing records.
6. Confirm import. New records have unverified status and pending association to the selected list. Repeat preview; imported addresses are existing. Do not use real addresses.
7. In Subscribers > Manage subscriber, confirm suppression of a synthetic mailbox. Existing associations remain visible as blocked. Re-adding and re-importing the address cannot reactivate it. There is no undo in this build.
8. No subscriber is eligible for delivery. Actual consent evidence, verification, complete privacy/consent workflow and delivery are not implemented. No public or production use. Local suppression is stored as a subscriber status and UTC update timestamp, not a complete audit ledger, erasure or standalone suppression store. Do not downgrade to older builds.

The new purpose table is independently versioned; list and subscriber schemas are unchanged.
CSV preview expires after 30 minutes and is bound to the current user, site, list and notice version. Raw uploads are not retained by the plugin. Preview payload contains new addresses and must be treated as sensitive. No automatic import retry. PHP lint/runtime tests require a compatible environment; owner staging verification is required. Data preserved on deactivate/uninstall by default.
