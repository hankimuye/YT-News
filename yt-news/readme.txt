=== YT News ===
Version: 0.1.0-alpha.10
Requires WordPress: 7.0
Requires PHP: 8.3
License: GPL-3.0-only

DEVELOPMENT ONLY — M01g2b: reviewed historical consent evidence for synthetic subscriber scopes.
Install only on owner-confirmed isolated staging with recovery snapshot; no real addresses; email disabled. New subscriber entries and imports restricted to .invalid; existing records preserved.
No mailer, queue, public enrollment, actual consent, Forms4YT modification or YOOtheme code.
Existing list and subscriber records are preserved; never reset their storage.

1. Replace alpha.9 via WordPress ZIP upload. Confirm original lists/subscribers remain.
2. YT News > Consent & Import > Initialize consent-purpose storage only if uninitialized. If not ready, report the diagnostic; no automatic recovery.
3. Select an active list. The notice field is prefilled for new lists; edit as required, then save a synthetic plain-text notice, controller name and language.
4. Save the same notice again: version unchanged. Change the notice: version increases. Read-only history shows the original version.
5. Upload a CSV with a single column headed email, up to 100 data rows/64 KiB. Preview is read-only. Only new canonical records can be imported after explicit confirmation. Existing, duplicate, invalid and case-conflicting addresses are skipped without changing existing records.
6. Confirm import. New records have unverified status and pending association to the selected list. Repeat preview; imported addresses are existing. Do not use real addresses.
7. In Subscribers > Manage subscriber, confirm suppression of a synthetic mailbox. Existing associations remain visible as blocked. Re-adding and re-importing the address cannot reactivate it. There is no undo in this build.
8. As an administrator, open Manage subscriber > Local privacy tools. Download the JSON before removal and verify the selected record, timestamps and list associations. No other subscribers, internal matching digests or credentials should be present.
9. On an already suppressed .invalid address only, explicitly confirm removal. The mailbox and memberships disappear; re-adding the same address or a case variant must stay blocked. Export again: no mailbox, no memberships. A folded SHA-256 digest, UUID, status and removal timestamp remain. Do not treat this as anonymous data or a full erasure process.
10. Create a fresh synthetic .invalid address, give it a pending association to an active list with a published consent notice. Open Manage subscriber > Open consent test. Initialize consent test storage when prompted. Check the simulated agreement; generate a token, try an invalid token first, then paste the generated token and simulate confirmation. Token expires in 15 minutes; a replacement invalidates the previous one; consumed tokens cannot be used again. The subscriber and membership remain unverified and pending.
11. Download subscriber JSON to see simulated_consent_tests separate from empty consent_evidence. After suppression and synthetic removal, test history is removed transactionally with memberships.
12. Create a fresh .invalid subscriber, associate two active lists with current published notices. Open Manage subscriber > Open local consent, initialize new local storage. Request one scope and copy the inert token; confirm it. Fixture grant appears for that list only. Repeat for the other list; withdraw only first list, observe second still granted; withdraw all, observe both grants blocked. After the approved 15-minute per-list cooldown, request one explicitly selected list again; fresh token confirmation grants only that fixture scope. At most three requests per mailbox in rolling 24h. Tokens expire after 48h.
13. Check JSON export: local_fixture_events separate from simulated_consent_tests and empty real consent_evidence. Synthetic removal deletes both event stores.
14. No subscriber is eligible for delivery. Actual consent evidence, verification, complete privacy/consent workflow and delivery are not implemented. No public or production use. Local suppression and test removal use existing subscriber fields. No complete audit ledger, production erasure, external backup/file cleanup, or standalone suppression store. Do not downgrade to older builds.

The purpose, consent-test and new local consent ledger tables are independently versioned; existing list and subscriber schemas are unchanged. Fixture events separate from actual evidence. No public endpoint, actual delivery eligibility, actual legacy consent admission, site-wide/IP-risk request limits, controlled protective-hold release, actual provider reconciliation or retention jobs in this increment. There is no public token endpoint or actual consent verification; only administrator-controlled synthetic test exercises.
CSV preview expires after 30 minutes and is bound to the current user, site, list and notice version. Raw uploads are not retained by the plugin. Preview payload contains new addresses and must be treated as sensitive. No automatic import retry. PHP lint/runtime tests require a compatible environment; owner staging verification is required. Data preserved on deactivate/uninstall by default.

Alpha.9: Open Local Consent on a fresh synthetic subscriber. Select a reason under Protective fixture block, explicitly acknowledge and record. The subscriber becomes suppressed, pending fixture tokens are revoked, old grants fenced, reason is retained in local_fixture_events (kind hold; state is the selected reason). Existing unclassified blocks remain unchanged. No automatic release or provider contact. Review and real evidence remain later work within M01.

Alpha.10: On a fresh synthetic subscriber with a pending list association and published notice, open Local Consent. Enable legacy evidence review once. Under the list expand Review existing consent (test); choose a source, enter a TEST- reference and past UTC verification date/time; affirm that this fictional evidence is a verified opt-in for the selected notice. Record reviewed evidence. The list shows a fixture grant only. Prior withdrawal, hard blocks, notice/version changes and existing unrelated grants prevent admission. Historical evidence is retained separately in legacy_fixture_evidence and removed during synthetic erasure. Actual consent remains empty; no actual delivery. Do not downgrade.
