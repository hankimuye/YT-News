# M03j · Consent timing and automatic campaign rehearsals

**Alpha.59 excludes a recipient when a withdrawal finishes just before a manual batch locks that recipient's records.** The exclusion costs no attempt and creates no recovery hold. The automatic worker also uses fewer database queries when several campaigns are due.

## Upgrade and check

Back up the database, site files and private keys on an isolated HTTPS staging site. Replace [alpha.58](M03-alpha.58-interruption-recovery.md) in place. Keep the existing plugin data. No table migration or settings change is needed. Earlier simulation totals remain as recorded. Keep outbound mail disabled and use only fictional addresses ending in `.invalid`.

1. Open **YT News → Campaigns**. If the site has an outstanding interruption, follow the [recovery procedure](M03-alpha.58-interruption-recovery.md) first. Replacing the plugin leaves that hold in place.
2. With automatic rehearsals off, queue a due test campaign containing one subscriber whose only eligible membership is on the selected list. Leave the queue page open.
3. In a second tab, withdraw that subscriber's consent for the list. After the withdrawal succeeds, choose **Simulate next batch** in the first tab.
4. Check for one exclusion, zero simulations and zero attempts. This is a simple manual check. The automated test also reproduces the much narrower interval inside the request itself.

If you need to return to a build that predates interruption records, restore a matching pre-test backup. Older builds cannot interpret those events.

## What changed

In alpha.58 a manual batch could read the recovery journal early in a MySQL `REPEATABLE READ` transaction. That read established an older view of consent. A second connection could then commit a withdrawal before the batch locked the membership, yet the batch would still count a simulation. The test reproduced this sequence using WordPress and two MySQL sessions. No message left the site.

The queue now resolves the initial approval, acquires the site lock and checks for outstanding interruptions before opening the batch transaction. Until it locks the recipient evidence, it uses locking reads for the queue, request and shared budget. It then rechecks the approval, permission and eligible positions. The same ordering protects both interruption controls. A later withdrawal cannot retroactively change a completed attempt.

The automatic worker verifies the shared table structure once while planning. It discards that result before each campaign transaction and validates the structure again after locking the evidence. The approval and audience summary use the same verified campaign record. A single locking query checks the scheduler settings, foundation state, connection and lock ownership. The worker still checks the operator's permission, current consent, saved content, images and deadline. It carries no eligibility result from one campaign to the next.

The worker can shorten planning after 10 seconds and still has a 20-second overall limit. A pass considers up to 20 campaigns and checks up to 20 positions. The rolling site limits remain 20 attempts per minute and 1,000 per hour. Manual runs and test downloads share this allowance.

## Comparison

Two fresh installations used the same 21 campaign IDs, with one eligible synthetic recipient per campaign. Both builds processed the first 20 campaigns, then the last one. Each recorded one attempt per campaign. The test compared the exact campaign IDs, event generations, charges and eligibility decisions. Each PHP request reported a peak allocation of 38.5 MiB.

| Worker pass | Alpha.58 queries | Alpha.59 queries | Reduction | Alpha.58 time | Alpha.59 time |
|---|---:|---:|---:|---:|---:|
| First 20 campaigns | 5,913 | 2,312 | 60.9% | 5.900 s | 2.841 s |
| Last campaign | 404 | 242 | 40.1% | 0.631 s | 0.376 s |

The comparison ran alongside other tests. Separate runs of the pagination suite measured 4.065 s and 1.658 s for the first 20 campaigns, with the same query counts. Elapsed time varies with machine load. The test uses the query counts and recorded outcomes as its comparison criteria.

## Verification

The [maintainer tests](../tests/editor/README.md) used disposable WordPress 7.0 installations, PHP 8.4.28 and MySQL 8.4.13. The editor and campaign tests used YOOtheme Pro 5.0.59. The harness blocked outbound mail and external requests.

| Coverage | Checks passed |
|---|---:|
| Existing regression suites, including browser checks and earlier upgrades | 3,398 |
| Reproduction on alpha.58 and three withdrawal cases on alpha.59 | 16 |
| Table and permission changes between campaigns | 15 |
| Two-build comparison across two scheduler passes | 14 |
| Upgrade during an unresolved interruption | 14 |
| **Total** | **3,457** |

The withdrawal test covers a list withdrawal before a manual run, a global withdrawal before a reservation and a list withdrawal before a simulated start. The two campaign tests also verified that a failed table check or permission loss in the second campaign preserves the first commit. Only one slot was charged. Once the prerequisite was restored, the next opportunity processed the pending campaign exactly once.

The upgrade test installed alpha.59 over alpha.58 during an unresolved attempt. The hold survived, including its original review time. The competing campaign waited for explicit recovery. After a separate resume, the 22 positions reconciled to 21 simulated successes and one uncertain result. The worker did not retry that position an hour later.

Separate checks covered PHP syntax in 105 files, both public GET forms and 1,230 Dutch catalog entries. The 70 plugin files in `YT_News_0.1.0-alpha.59.zip` match the corresponding Git objects. The archive is 373,552 bytes. Its SHA-256 is `02bdde799c5b2f03d9bf3b8b00119ff08cf40cc4b47e3fd868c9d19162e22844`.

## Remaining limits

The 100-membership selection limit remains. Journal history can still grow, and these small campaigns do not establish performance with large lists or long histories. Large workload testing, durable confirmation processing and real delivery remain separate work. This candidate is for isolated rehearsals only.
