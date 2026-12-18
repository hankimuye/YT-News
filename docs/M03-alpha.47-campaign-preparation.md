# M03a — Private campaign preparation (alpha.47)
18 December 2026 · YT News

## Scope and implementation

The owner accepted M02 and authorized M03 (see [entry](M02-acceptance-M03-entry.md)). This first increment deliberately separates newsletter authorship, campaign preparation and eventual approval/delivery. It implements neither recipient selection nor a state transition beyond a private draft.

- In YT News → Campaigns, administrators explicitly initialize a single site-local InnoDB table and schema option. Installation and page viewing do not create or alter campaign data. Unknown/partial schemas fail closed. Schema checks and a rollback probe qualify the new table before readiness.
- An independent preparation capability permits review/capture without any authority to edit the newsletter, configure transports, grant roles, manage subscribers or initialize storage. The UI requires HTTPS, authenticated capability checks and POST nonces. Administrators receive preparation authority through the existing capability map.
- Choose a saved newsletter, inspect its exact HTML and plain text, and propose WordPress mail or dedicated SMTP. These values are route intent only; no provider credentials are configured and no message is sent. Managed-provider campaigns are deferred.
- Capture binds the exact source revision and canonical digest to the user request. A single conditional INSERT checks private post identity and exact saved history, rejects duplicate meta, and uses the UUID as a unique idempotency key. A repeat with identical actor, source, digest and route is a success without a second row. Different values, stale source or changed assets refuse capture.
- The private row stores the exact HTML, plain text, email profile, image references/fingerprints, version envelope, subject, revision, route intent, actor and UTC time. It checks the envelope hash and reconstructed canonical digest on read. No update/delete command is supplied. Frozen HTML/text review does not regenerate the newsletter; it disables live image requests because publicly served originals are mutable.
- No recipients, list snapshots, unsubscribes with actual tokens, approval, launch, scheduling, transport, queue worker or new cron event. Sender addresses remain test-only, and dispatch inhibition is unchanged. No Forms4YT modification.

## Operational boundary

Use isolated staging with YOOtheme Pro 5.0.59. Keep outbound delivery disabled. Back up the entire database and private key/configuration before installing. Newly initialized campaign storage is intentionally unrecognized by the M01-only recovery checkpoint/reset and retirement inventory: these commands fail closed. The Diagnostics page explains this hold; a complete campaign-aware recovery/export/retention contract must be added before M03 is accepted. Do not rely on the older checkpoint as a backup of new content. No automatic cleanup or rollback of a partially initialized campaign schema. A supported schema migration/read compatibility plan is required before changing the artifact version tuple.

External image bytes are not copied or pinned by this increment. Their original references and hashes are retained. The capture rechecks them, and future approval/dispatch preflights must reject changed assets. Public image hosting remains outside the private campaign storage boundary.

## Staging procedure

1. Replace alpha.46 using the candidate ZIP. Open YT News → Campaigns.
2. Select Initialize campaign storage once. Choose an existing newsletter.
3. Review both HTML and plain text. Select WordPress mail (or Dedicated SMTP) **as intent only** and create the private campaign draft.
4. Open the saved campaign. Edit the original newsletter separately, then revisit the campaign. Its stored subject, revision and canonical text should remain unchanged. The frozen review intentionally does not retrieve images.
5. Check list and draft separation. No recipient or send action is available.

## Verification

ZIP: `YT_News_0.1.0-alpha.47.zip`, 49 plugin files, 276,195 bytes. SHA-256 `12543c23ddfd828dc14ff951a021f4441864633de05be5231ddf868777712ca6`. Package CRC and local file byte parity passed. Accepted prior ZIP's 46 plugin blob hashes match the accepted Git tree.

| Tests | Passed |
|---|---:|
| Campaign preparation, permissions, exact artifact, duplicate requests, stale/concurrent changes, media, source deletion, corruption and dispatch gate | 42 |
| Independent structure/content/media/profile/HTML/text/render suites | 709 |
| Private draft storage including competing append | 50 |
| Native editor 5.0.59 regression (upgrade from alpha.43) | 81 |
| Canonical preview/export 5.0.59 regression (upgrade from alpha.44) | 93 |
| WordPress in-place replacement alpha.46 to alpha.47 | 60 |
| M01 isolated capability and request gates | 171 |
| **Total** | **1,206** |

All listed runs passed. 75 PHP source/test files passed lint. Dutch GNU PO/MO catalog validated, 1,037 messages including 4 plurals. The WordPress tests use isolated WordPress 7.0 / PHP 8.4.29 / MySQL 8.4.13; actual YOOtheme Pro 5.0.59 only. No .58 runtime test. In the campaign test a real local fixture image and a saved draft originate on alpha.46. No actual mail or provider contact. Browser-visible interactive controls and email-client previews have not been independently qualified. The historical .58-to-.59 transition-specific test and the remainder of the M01 isolated/SQL suite were not rerun in this increment; previous evidence remains historical.

## Next increment

M03b: local list/audience selection and an immutable deduplicated recipient eligibility snapshot tied to the campaign and source purpose version; exclude pending, unsubscribed, suppressed and blocked memberships. Only after that, build explicit review/approval, schedule/control and simulated durable queue; M04 transports remain locked. Campaign preparation acceptance does not equate to M03 completion.
