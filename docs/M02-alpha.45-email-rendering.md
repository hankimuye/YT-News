# YT News M02 · Canonical HTML and plain text

18 December 2026 · Alpha.45 · Private authoring and rendering candidate

The owner verified alpha.44 and requested HTML and plain-text rendering. This candidate completes the next implementation increment under DD-03. It is not a production mailer or acceptance of the entire milestone.

## One staging check

Install the ZIP over alpha.44 on the existing isolated single-site installation. Keep delivery disabled. Use **YT News → Newsletters**, select **Preview email** alongside an existing two-column draft, and check Desktop, Mobile and Plain text. The desktop preview should contain the two articles side by side; Mobile should stack them in reading order. Both should include the article link/label, contact and two unsubscribe actions. Save the draft in the builder before previewing it.

Under **Email settings**, change a subject or choose Dutch for the footer and save. This appends a private revision. Download both files, and open them locally to compare content, order and footer with the preview. The HTML is the canonical template with article destinations, while links in the admin preview are disabled. The two unsubscribe marker strings are inactive. Do not send the files. Use only synthetic .invalid mailbox values.

## Implementation and boundaries

- Independent validated style and message profile, including subject, sender identity, contact, language, direction, width, padding, gap, color and font; old layout revisions receive deterministic staging defaults, not a bulk database rewrite.
- One validated semantic projection feeds separate HTML and plain-text serializers. Ordered layout, links, lists, meaningful image descriptions, required localized footer and strict escaping are preserved. No YOOtheme frontend rendering, dynamic sources, scripts, shortcode evaluation or network fetch by the renderer.
- HTML uses presentation tables, typed inline styling, a responsive stylesheet and hybrid fallback. Blocks beyond 100 KiB including reserved unsubscribe link space; warning at 80 KiB.
- A readonly, versioned template artifact binds the draft revision, style profile, ordered image metadata and fingerprints, HTML, plain text and marker schema into one SHA-256 digest. Preview and exports share this identity; stale forms or changed images cannot silently export a different template. The renderer is on-demand; campaign approval and persisted immutable approved artifacts are M03 responsibilities (DD03-05 / DD-05).
- Private authorized POST downloads; current-revision form nonces, capability checks, no-cache headers, exact digest recheck and a sandboxed preview with inactive links and a restrictive content policy.
- Sender/contact addresses are synthetic only, and the footer explicitly identifies the template as not for sending. Images remain existing public originals; their bytes may change after download. The scoped URL/fingerprint check is not a guarantee of lifetime asset availability.
- No campaign, queue, transmission, subscriber selection, live unsubscribe token or Forms4YT modification. No new database migration; preserve WordPress posts and protected revision history in backups.

## Verification

The exact alpha.44 package was compared to the GitHub candidate branch: all 41 plugin blobs match. The alpha.45 ZIP contains 46 plugin files, 261,060 bytes. CRC and extracted byte parity passed. SHA-256 `7e1f1ceafe660ae2bd8a60addc0c12e26bbac7512a03a8209cd56ca5ce4705ba`.

Environment: isolated WordPress 7.0 core, PHP 8.4.29 CLI, disposable MySQL 8.4.13; owner-supplied YOOtheme Pro 5.0.58 and 5.0.59. WordPress/core and the installed theme handled local requests; the harness supplied request identity and data. No mail or external traffic.

| Check area | Result |
|---|---|
| R05–R16, R19 content, layout, media, profile, HTML, text and render tests | 709 assertions passed (139 + 195 + 54 + 203 + 25 + 7 + 86). |
| R01/R02/R04/R07/R13/R24 and S06 private editor regression | 81 passed per theme version, including alpha.43 draft upgrade and unchanged ordinary page. |
| R17/R18 email preview/export and profile upgrade | 93 passed per theme version, including alpha.44 upgrade, exact export bytes, matching preview structure, nonce/capability guards, revision staleness and changed-image rejection. |
| R09 draft revision storage | 50 passed including competing saves and damaged histories; earlier profile remains in its revision. |
| M01 audience and consent regression | 665 isolated checks, 179 database checks, two visitor GET checks and 60 real WordPress alpha.44 → alpha.45 lifecycle/upgrade checks passed. |
| Syntax and Dutch catalog | 72 PHP files linted; binary catalog parsed (1,005 entries including header and separate plural forms). |

Reproduction: [editor tests](../tests/editor/README.md), [M01 tests](../tests/M01-verification.md) and [WordPress verification](../tests/wordpress/README.md). One attempted roundtrip invocation supplied alpha.44 to a deliberately alpha.43-specific compatibility fixture; it stopped at the expected version assertion before testing the candidate. Corrected invocation used alpha.43 and both theme-version runs passed.

**Open evidence and gates:** Browser viewport screening was attempted but the installed Chromium launcher had no executable; actual browser rendering is not certified. Desktop/mobile visual observation on the owner staging installation and later email-client checks remain open, particularly R06/R18 visual/browser behavior and R22 client display. Theme support is limited to tested evidence, not all future versions. R20 approved artifact persistence and R14 pre-launch asset validation are dependent on M03's freeze/approval transaction. R21–R23 transport, client and unsubscribe integration await their assigned later work. No main merge, live send, production route enable or Forms4YT change is authorized by this increment. Await owner staging feedback and an explicit M02 acceptance/M03 authorization.
