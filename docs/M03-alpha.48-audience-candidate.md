# M03b — Audience eligibility rehearsal (alpha.48 provisional candidate)

18 December 2026 · continuation authorized by the owner's “Continue” after alpha.47.
This is not an M03 acceptance or an authorization of real mail or provider access.

## Design choices

M01's current consent implementation is deliberately fixture-only: a synthetic
`.invalid` subscriber with `unverified` identity status and `pending` list
association can hold a separately verified local rehearsal grant. That grant
does **not** make the identity an active production subscriber. Alpha.48 retains
that boundary. Marketing eligibility as specified by DD-02 must eventually
require an active, verified live identity and membership; this candidate never
starts that path or treats an ordinary pending membership as sufficient.

A campaign preparer selects up to 10 active mailing lists with a current,
published purpose version. The UI offers the latest 100 such lists. The scan
caps at 100 selected memberships (all associations, not just qualifying ones);
over-limit input is refused rather than truncated. A scope's relevant fixture
history is capped at 200 events. These conservative single-request rehearsal
limits are design choices, not final production capacity targets.

The reader reuses M01's generation, hold and grant logic and additionally
checks current proof references and legacy evidence for the exact scope.
Require a canonical, synthetic address whose exact and case-folded identities
match storage, pending fixture membership, current purpose, verified fixture
grant or reviewed legacy evidence, current withdrawal generation, no hard hold,
and no erased/suppression marker match. Unknown and non-fixture identities are
excluded; unsafe evidence/schema/key reads block the candidate. Origin evidence
hashes and original list/purpose versions are retained. The deduplication key
is stable subscriber ID with exact canonical identity; ambiguous duplicates,
duplicate scopes and inconsistent identity fail closed. One qualifying origin
is sufficient for fixture rehearsal, even when another origin is withdrawn.

## Storage and consistency

New private table `yt_news_audience_snapshots` and option
`yt_news_audience_snapshot_schema` have an explicit administrator-only
initialization, exact schema/index validation, named setup lock and rollback
probe. No migration runs automatically on activation or viewing a campaign.
No update/delete/approve/schedule/send command. Record ID is the idempotency key;
repeat with same actor, campaign, digest and selection returns the same result.
A different intent is refused. Multiple consciously prepared candidates may
exist for one campaign; none is published or approved.

Read review and capture separately under a bounded MySQL repeatable-read,
consistent-snapshot transaction. The suppression-key named lock is held for the
read/write duration; the connection is checked and the conditional insert is
fenced to its original session, campaign, frozen artifact hash/digest and route.
The aggregate digest binds exact selected purposes and the evaluated input
fingerprint, eligibility counts, unique recipient identities and scope proofs.
Review is read-only; capture recomputes the plan and compares its digest before
writing. Subsequent changes do not mutate a saved candidate. Because local
consent can change after a consistent read starts, the candidate is authorized
for **no work**, and approval must independently revalidate the exact reviewed
digest and asset validity before any publication. Do not imply synchronization
with a remote provider or instantaneous suppression of in-flight mail.

The UI shows counts and list/purpose labels only. The payload contains UUIDs
and exact and folded address fingerprints for qualifying synthetic recipients,
not their raw mailbox or excluded identities. A fingerprint is not anonymity;
the future lifecycle/retention/recovery contract must cover these records.
The source fence is HMAC-bound with site salt; opaque fingerprint only. Neither
raw consent tokens nor rejected identity details are stored in the snapshot.
Frozen candidate display validates the payload and its parent artifact binding.
No production addresses, queue jobs, approval, transports, or provider calls.

## Qualification boundary

Source derived from the exact saved alpha.47 ZIP, SHA-256
`12543c23ddfd828dc14ff951a021f4441864633de05be5231ddf868777712ca6`.
All 49 plugin blobs verified against M03 branch commit
`308d8011f9e9c9f0a582b097b290a5bdd8355b50`. Automated workspace maintenance
removed the temporary PHP CLI, MySQL server and WordPress/YOOtheme test
installation. No actual PHP or MySQL runtime could be recovered in this
environment; Debian package acquisition did not succeed. The licensed theme
package remains in the owner's Library. No connected WordPress site was used.

Completed checks, **not runtime tests**:
- 62 available PHP source/test files parsed with independent glayzzle/php-parser
  PHP 8.3 grammar, verified source tree `94f6b40fa502e7e8e07d0dc2f8a7f13be65cd98c`,
  zero parse errors. This is not PHP CLI lint or execution.
- 8 available Python test runner sources parsed; no WordPress test run.
- 1,066 Dutch gettext keys, 32 new messages, source references, matching format
  placeholders, binary round trips and English fallback verified.
- 52 plugin files, verified ZIP CRC/file parity, SHA-256
  `e2541268af41bf40cb63197056326f831bf745ffba6497d1300bc6f027dc6912`
  (289,968 bytes).

Keep alpha.47 (1,206 prior checks) as the last runtime-verified build; no prior
test counts are represented as current. Candidate package is provided as a
development checkpoint for future disposable qualification only. Do not
install it into a live or established staging database. Dedicated provisional
branch preserves the verified M03 branch.

## Required before promotion of alpha.48

Rebuild disposable PHP/MySQL and WordPress 7.0 environment with YOOtheme
**5.0.59 only**; no .58 runtime. PHP lint, execute
`tests/editor/audience-plan.php`, `tests/editor/audience.py CANDIDATE PRIOR47`,
M03a regression (prior46), WordPress upgrade prior47 → candidate, existing
content/layout/render/storage/preview/native editor/consent/SQL/lifecycle
regressions. Test additional transaction reconnection, over-limit, concurrent
source changes, corrupted storage, archived lists, wrong nonces, separate
permissions, privacy holds and legacy vs normal fixture proof. Verify live
addresses never qualify. Owner staging and actual browser UI qualification
remain subsequent. The existing older recovery/reset/retirement tools remain
blocked for new campaign/snapshot tables; preserve full separate backups.
Only after runtime and safety gates pass may the next M03 increment introduce
approval, with production and M04 transports still locked. No merge to main.
