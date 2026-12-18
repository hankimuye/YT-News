# YT News M02 · Native newsletter layouts

18 December 2026 · Alpha.44 · Private authoring

The owner confirmed the [first editor check](M02-alpha.43-private-editor.md) and requested continued development. This increment expands the authoring controls under [DD-03](DD-03-yootheme-authoring-email-rendering-v1.0.md). The browser check of the expanded layout is pending.

## One staging check

Install the plugin ZIP over alpha.43. In **YT News → Newsletters**, keep the two-column option selected and click **Create and open draft**. Change the second article heading **Help the bees**. Save, close and select **Edit with YOOtheme** for that draft. The new heading should appear in the second article. Narrow screens may stack the articles. No media upload, audience changes or mail are needed.

## Editor scope

The standard starter remains available. The new example has an introduction, divider, two short articles and a button. It needs no external page, image or subscriber. The draft stays private. The native controls and field allowlist apply to the signed newsletter session.

| Native structure | Accepted in this build |
|---|---|
| Section, Row, Column | Multiple sections and rows. Whole, halves and either order of the one-third and two-thirds split. The row choice and medium column widths must agree. |
| Headline and Text | Headings H1–H6, basic emphasis, paragraphs, breaks, lists and validated HTTPS destinations. No active source, executable markup, inline images, scripts or arbitrary styles. |
| Image | Standard local Media Library originals in JPEG, PNG or static GIF. A description is required. Optional proportional display width and HTTPS link. |
| Button | One or two labelled items, HTTPS destinations, default, primary or secondary style. |
| Divider | Simple horizontal rule or short line with alignment. |

For a partial edit the preview shows the last saved layout with the reason. A rejected save does not append a revision. The editor preserves the authorized native layout and removes link navigation from the working canvas. A separate email renderer will determine the outgoing presentation. The broader built-in rich text toolbar may still offer formatting the validator refuses.

Images must match the site origin, WordPress attachment, local file, file type and native dimensions. The checker inspects the file structure and computes a SHA-256 fingerprint. It does not decode all pixels or test public reachability. This build requires the standard uploads path and simple filenames. The file limits are 16–8192 pixels on each side, 25 megapixels, 10 MiB per image and 32 MiB combined. External media, private parents and animated images are excluded. If an original is removed, restore it and its attachment before reopening the draft. No public media copies are created by the preview.

The draft limits are 250 native nodes including structural nodes, 512 KiB per layout, 32 KiB per rich text field and a history of 100 revisions or 4 MiB per draft. Earlier empty headlines and paragraphs can be opened for correction. Unsupported legacy markup remains stored and may block editing. The editor requires the original theme version for a saved layout.

## Verification

The [reproduction notes](../tests/editor/README.md) describe the installation and guards. Tests used local WordPress 7.0 core files at `b16cd68ea199838d8f9daf0ff7e3f35042ba0ad0`, PHP 8.4.29 CLI, MySQL 8.4.13 and the unchanged theme packages. WordPress and the active theme handled the private requests. The harness supplied the request body and identity. Browser JavaScript and the owner's actual Apache, WordPress 7.2, PHP 8.5 and MySQL 8.0.46-37 environment were outside these local tests.

| Scope | Results and evidence |
|---|---|
| R01, R02, R04, R07 and S06 editor isolation | 81 server checks passed on 5.0.58 and 81 on 5.0.59. `roundtrip.py` opens a draft saved under alpha.43, upgrades the plugin, edits both starter layouts, tests stale and unauthorized requests and compares ordinary page content, settings and the native element catalog. |
| R05–R08, R19 authoring inputs | 195 structural checks passed in `layout.php`. The expanded server run also saved and reopened five elements and checked asymmetric columns. Email output remains untested. |
| R11–R12 text and links | 139 checks passed in `content.php` covering semantic markup, encoding, input limits, disallowed URLs and active content. |
| R13–R14 media inputs | 54 checks passed in `media.php`. The server run added a local WordPress attachment, rejected unrecognized media and blocked a missing original. Frozen asset comparisons at approval remain open. |
| Storage and audience | 30 storage checks passed, including a competing write. 60 separate WordPress upgrade checks passed, including suppression, retained associations and the delivery lock. |
| Regression and language | 63 PHP files passed lint. 665 isolated checks and two visitor GET renders passed. The Dutch catalog validated 940 entries including four plural forms. |

Review uncovered two issues before handoff. The first strict text rule could prevent reopening an older draft with an empty headline. The upgrade fixture now covers both correction and refusal of a new empty save. The image controls now explain missing Media Library privileges, and size guidance names the visible width control.

## Build and boundaries

- Branch `m02-native-authoring`, product and tests `21963930fe2d40ba5247964cd1c858c62c213dc0`.
- `YT_News_0.1.0-alpha.44.zip` contains 41 plugin files, 238,959 bytes. CRC and extracted files match the source.
- SHA-256 `0ea958327ae16a0715363c1fa396a9f0b2fc83a9800feceaf1a048ebdd7f45af`.

M02 remains open. Next work covers the independent email style profile, deterministic HTML and plain text, required footer, artifact identity and isolated preview and export. The current evidence covers authoring only. No campaign, actual mail, Forms4YT modification, main merge or later milestone is included.
