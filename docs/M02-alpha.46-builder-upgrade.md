# M02 final compatibility increment — alpha.46

18 December 2026 · YT News · Private authoring and rendering

## Owner direction and implementation decision

The owner stated that YOOtheme Pro 5.0.58 received a security update in 5.0.59 and requested that routine testing of .58 cease. The qualification baseline is therefore 5.0.59 only. This release also sets 5.0.59 as the minimum active builder version, rather than allowing authoring through an earlier release. Previous .58 test results remain historical evidence and are not represented as a new compatibility claim.

The old version-based editor gate had a practical consequence: drafts stored with .58 could not be opened for editing when the installed theme was .59. Alpha.46 offers a narrowly qualified, explicit transition **5.0.58 → 5.0.59**, with no automatic data changes during plugin/theme activation and no old theme install required. This is the only supported cross-version draft transition in this release; other source/target combinations retain the compatibility-review gate.

## One staging check

Install the plugin ZIP over alpha.45 with YOOtheme Pro 5.0.59 active. The old .58 draft remains available for independent email preview and download. In **YT News → Newsletters**, select **Upgrade draft to YOOtheme 5.0.59** in the row of a legacy draft, if present. A new revision appears; **Edit with YOOtheme** becomes available. Check the text, settings and images, then save an ordinary edit. Existing .59 drafts require no upgrade. If there are no .58 drafts, use the normal preview and save flow from [alpha.45](M02-alpha.45-email-rendering.md).

The new active-builder floor is separate from historical rendering: a stored .58 record remains accessible where normal permissions and validation permit, but the older installed theme is no longer used for new editing.

## Security and integrity

- Explicit POST action with a nonce bound to the exact draft ID and source revision, normal newsletter permissions, HTTPS and foundation readiness; GET and forged requests rejected.
- Server rechecks the exact source and active target, validates the source and converted manifests and local image originals. Historical blank text can be opened for correction but is not accepted as a finished save.
- Conversion changes only the native layout version marker and appends exactly one revision. The existing conditional storage append enforces revision and whole-history compare-and-swap protection; all older bytes and the profile remain intact; previous save tickets are invalidated. No bulk rewrite or database schema change.
- A repeated/competing request, unsupported transition, invalid layout, missing original or full history fails without overwriting data. The old and converted email bodies are byte-identical where content is valid; the revision-bound digest changes, so stale export controls cannot silently download the new revision.
- Existing newsletter/website editing and profile/preview capability preserved. No new mail, campaign, subscriber or Forms4YT action.

## Verification

The source is derived from the exact alpha.45 archive and candidate branch (46 original plugin blob hashes matched). The new package contains 46 plugin files and is 262,468 bytes. ZIP CRC and byte parity passed; SHA-256 `862bbc2614b61ffb9d94c4da7cc35ac17185f7e86bb7bc2942fdd911bcdb0eae`.

Used existing isolated WordPress 7.0 / PHP 8.4.29 / MySQL 8.4.13 and **actual licensed YOOtheme Pro 5.0.59 only**. Historical .58 draft fixtures were created through the previous alpha.45 plugin's storage API with .58 source metadata; they were not created by executing the old theme. The new builder transition is tested by opening and saving them through the .59 native server endpoints. The prior qualified .58 layout manifest supports the bounded marker-only change. The old active-version gate was exercised by simulating reported version in the .59 runtime; this is not renewed .58 qualification.

| Scope | Checks passed |
|---|---:|
| Explicit compatibility/upgrade path, source/revision, authorization, old/new exports, native opening/saving, invalid/missing media, unchanged website | 34 |
| Independent structure, content, media, profile, HTML/text and artifact tests | 709 |
| Draft storage including competing append | 50 |
| Native editor regression on 5.0.59 | 81 |
| Canonical preview/export regression on 5.0.59 | 93 |
| WordPress alpha.45 → alpha.46 audience/lifecycle upgrade | 60 |
| **Current increment total** | **1,027** |

The 72 PHP files passed lint; the 1,004-message Dutch catalog (four plurals) passed source extraction, format checks and binary round-trip. No older .58 theme runtime was tested; former M01 full isolated/SQL suite evidence remains in the previous record and is not included in this increment's count. Reproduce through [tests/editor/README.md](../tests/editor/README.md) and [tests/wordpress/README.md](../tests/wordpress/README.md).

## M02 gate

No further change to the authoring manifest is needed for the planned M02 increment. The installed server-side theme tests support the qualified private authoring and canonical render interfaces. Actual browser controls, mobile/desktop visual observation and client display remain unqualified; the latter is assigned later to M06. Earlier alpha.45 record lists the unexecuted browser check and future campaign artifact freeze/pre-launch asset checks. Nothing here authorizes actual delivery or an integration with Forms4YT.

The owner's observation and explicit acceptance of M02, together with authorization for M03 campaign and queue development, are still required by IP-01. Main remains unchanged.
