# M01 · Alpha.42 staging review

18 December 2026 · Owner-operated isolated WordPress site · Awaiting formal acceptance

**Recommendation.** Accept the foundation and local audience implementation for isolated development, with the limits below. The requested staging check is complete. There is no need to change settings or delete data for this review.

The owner supplied the diagnostic report below. Its build and all 20 check names match the [reviewed package](M01-consolidated-verification-alpha.42.md) at product revision `401d5779aab2cb88a7b6928cd52098914eade3ba`. This is a report from the installed plugin. It does not independently verify every installed file or certify the host.

## Findings

18 checks reported ready. The installed build is 0.1.0-alpha.42 and YT News delivery is locked. The privacy journal now reports ready, resolving the earlier initialization finding. Membership links, erased records, subscriber states and notice references passed the reported consistency checks.

| Check | Interpretation | Decision for this review |
|---|---|---|
| `expiry_housekeeping` | Alpha.42 reports `not_checked` when optional automatic expiry cleanup is off or waiting for its first recorded run. The report cannot distinguish those states. | Leave settings unchanged. Scheduled execution on this host remains unverified. |
| `test_addresses_only` | At least one subscriber record that has not been erased has an address outside the .invalid test domain. This check also includes suppressed records. The report gives no address, owner or count. | Keep this warning open. Leave records untouched and exclude them from testing. Use only synthetic .invalid addresses. The report cannot establish that the database contains only test data. |

The address finding concerns existing data. The warning itself is working as designed. Keep outbound delivery disabled and the site isolated. If any record is a real subscriber, stop audience testing on that dataset and use a clean isolated copy. No address or private file is required for this decision.

## Verification and scope

The installed report satisfies the requested build and delivery-lock checks. The alpha.42 diagnostic and expiry sources were compared with the ZIP. The 73 isolated expiry checks passed again, including disabled and waiting states. This repeat is excluded from the original total of 900. Existing integration and recovery limits remain in the consolidated review. There is no claim of owner backup verification, scheduler execution, production readiness or real consent.

Only this record was added. The plugin and verification ZIPs remain unchanged. Formal M01 acceptance and permission to start M02 require explicit owner decisions. No merge, live connection, mail or Forms4YT change is authorized by this report.

## Owner-supplied diagnostic results

```json
{
  "format": "yt-news-diagnostics-v1",
  "build": "0.1.0-alpha.42",
  "recorded_utc": "2026-12-18 09:14:23",
  "checks": {
    "foundation": "ready",
    "subscribers": "ready",
    "notices": "ready",
    "consent_test": "ready",
    "local_consent": "ready",
    "legacy_evidence": "ready",
    "request_budget": "ready",
    "privacy_requests": "ready",
    "privacy_audit": "ready",
    "suppression_protection": "ready",
    "visitor_contact": "ready",
    "retention_policy": "ready",
    "expiry_housekeeping": "not_checked",
    "dispatch_inhibited": "ready",
    "membership_links": "ready",
    "erased_addresses": "ready",
    "erased_memberships": "ready",
    "subscriber_states": "ready",
    "test_addresses_only": "attention",
    "purpose_links": "ready"
  }
}
```
