# YT News — DD-03 YOOtheme Authoring and Email Rendering

**Version:** 1.0 — owner approved  
**Date:** 17 December 2026  
**Authority:** REQ-01 v1.0; HLD-01 v1.0; DD-01 v1.0; DD-02 v1.0 (commit `45e49bdc871f438e8d9fc2077950d6fa0143d072`). DD03-01–10, initial manifest, style profile and verification plan owner approved; DD-04 only authorized.  
**Status:** Design only. No PHP, JavaScript, HTML template implementation, tests, installation, external provider requests or actual sending.  
**Limitation:** Exact approved AR-01 N01–N18 and v1.0 scope reconciliation O01/O08 remain pre-implementation blockers. YOOtheme proprietary installed version source and live authoring context have not been independently qualified.

## 1. Scope and source qualification

Design private draft authoring within the real YOOtheme Pro editor, supported native elements and email-aware constraints, renderer input/output, explicit style translation, safe asset handling, canonical preview/export and immutable campaign rendering. Do not design Forms4YT action (DD-04), actual dispatch jobs and approval transaction (DD-05), provider API/SMTP/MIME and header behavior (DD-06), full permissions/UX/localization (DD-07) or final test standard (DD-08).

Sources consulted 17 December 2026:

- [YOOtheme Page Builder](https://yootheme.com/docs/wordpress/page-builder): section → row → column → element layouts, visual editing and save/cancel behavior. This documents page authoring; not proof of a private newsletter-specific editor context.
- [Builder Elements](https://yootheme.com/docs/wordpress/developers-elements), [Modules](https://yootheme.com/docs/wordpress/developers-modules), [Starter Plugin](https://yootheme.com/docs/wordpress/developers-starter-plugin): extension mechanisms for modules, elements, settings and related features. Actual API/version and editor context need independent qualification.
- [Element Library](https://yootheme.com/docs/wordpress/element-library) and [Newsletter Signup Forms](https://yootheme.com/features/newsletter-signup-forms): the existing YOOtheme Newsletter element is a website signup form, not an email authoring/delivery feature. Do not repurpose it or its provider credentials.
- [WordPress register_post_type reference](https://developer.wordpress.org/reference/functions/register_post_type/): private post-type exposure controls; they must be combined with capability and route checks.
- [Forms4YT plugin bootstrap](https://github.com/hankimuye/Forms4YT/blob/main/yt-forms/yt-forms.php) and published README: current related plugin uses theme compatibility gate, module registration and builder/editor integration. Reviewed as precedent only; no modification or assumption that its custom element approach supports private draft editing.
- [Emailens compatibility overview](https://emailens.dev/email-css/display-flex) documents that flexbox support varies by client. Use client fixtures, conservative table layouts and measured fallback behavior, not a claim of pixel equivalence. [RFC 8058](https://www.rfc-editor.org/rfc/rfc8058.html) and DD-02 govern qualified mail-client one-click unsubscribe.

No theme files copied, no external service assets fetched for rendering, no YOOtheme licence data requested, no connected WordPress tests. Documented custom modules are usable qualification candidates, not proven private draft support.

## 2. Approved decisions

| ID | Proposed decision | Requirement trace |
|---|---|---|
| DD03-01 | Use actual YOOtheme Pro visual editor through a qualified, newsletter-specific private authoring context; offer native supported elements. No imitation editor, public page, core patch or global theme settings mutation. | 01-02,02-01,03-01; H01,H02 |
| DD03-02 | Store editable native layout and draft metadata as private, versioned authoring records; authenticated revision-aware save/cancel and preview; no silent layout conversion/destruction. | 02-01,03-01/03,16-01; H02,H06 |
| DD03-03 | Freeze a manifest v1 initial subset: sections, rows, columns (one or two), Headline, Text, Image, Button, Divider; qualify bounded static Panel/Grid as future additions only through controlled decisions. Reject unsupported content and properties explicitly. | 02-02,03-02,04-01; H02,H03 |
| DD03-04 | Dedicated versioned email design settings and mapping, independent of global website stylesheet; conservative table-based responsive baseline with safe formatting and graceful client fallbacks. | 02-03,04-01–02/05; H03 |
| DD03-05 | Deterministic side-effect-free renderer: validate native layout, normalize to typed email structure, emit canonical HTML and semantic plain text plus diagnostics; never reuse arbitrary frontend output or execute dynamic sources. | 04-01–03,16-02; H03 |
| DD03-06 | Explicit asset and link policy: absolute validated HTTPS assets, primarily publicly reachable site media; versioned references and explicit warnings for mutable/unqualified assets. No remote fetch or executable asset formats in renderer. | 04-02/05,16-02/04; H03,H09 |
| DD03-07 | One canonical revision and artifact for preview/export/dispatch, with explicit scoped delivery substitutions and artifact identity; immutable content snapshot with version and asset manifest. | 03-03,04-03,09-03; H03,H06 |
| DD03-08 | Required accessible HTML/plain-text footer, verified list-origin and global unsubscribe placeholders, language-aware content and safe preview/export stubs; no tracking or arbitrary personalization in 1.0. | 04-04,08-03,14-03,15-02; H03,H05,H10 |
| DD03-09 | Strict trust boundary for rich text, URLs, CSS and isolated preview; block unknown executable/unsupported semantics, report actionable diagnostics; never send as a side effect of render/preview/export. | 02-02,04-01–04,16-01–04,18-01; H03,H09 |
| DD03-10 | Mandatory editor capability qualification (versions 5.0.58, 5.0.59 and later selected stable), reference layout and hostile-fixture verification, representative email-client matrix. No full authoring support claim until demonstrated. | 01-02,02-01–03,04-05,18-01–04; H11,H12 |

Trace shorthand refers to REQ-01.<chapter>-<requirement>; ranges inclusive. All ten design decision rows and 24 planned verification rows are preserved verbatim from v0.1 and approved. Where original wording describes a proposed default, it is now accepted subject to explicitly deferred qualification, not evidence that the actual editor or client works.

## 3. DD03-01/02 — Native authoring contract

### Preferred authoring workflow
1. Administrator opens YT News → Newsletters → New newsletter (private draft title, subject, sender name/address and reply-to where approved). No public page or published post.
2. Select Edit with YOOtheme. Open the **actual installed YOOtheme Pro builder** in a positively identified newsletter-specific authoring context, with authenticated session and capability checks. Use documented module/element integration where qualified; no customizer lookalike or fork.
3. Build using supported native structure and elements, constrained by explicit email profile. Layout editing must not change active site theme styles, templates, widget settings, unrelated post content or existing YT Forms/Icons integrations. Other builder contexts remain untouched.
4. Save creates new authoring revision, cancel discards transient edits, concurrent stale save is rejected or explicitly resolved. Return to newsletter and render canonical email preview with warnings; ordinary layout preview is a design aid, not final email fidelity evidence.
5. Subject/sender/settings edits create revision or independently invalidate any prior candidate artifact/approval. Reopen exact draft for editing, without replacing approved campaign artifact. Test sending is a separately approved workflow (not invoked by editor).

### Qualification alternatives

| Route | Disposition |
|---|---|
| Private custom post type or qualified equivalent supported by actual YOOtheme editor | Preferred. Must prove authenticated open/save/reopen, isolated context and no public page requirement. |
| Documented custom module authoring context | Alternative if private records cannot be edited directly; must preserve native builder and private records with same capability isolation, no global theme mutation. |
| Import layout from existing authorized builder page | Read-only optional migration aid, not a substitute for the editable private authoring requirement. Not in initial UI unless separately approved. |
| Hidden but public URL, editing a live page, scraping frontend HTML, copying editor or arbitrary undocumented patch | Rejected. If both preferred routes fail, stop affected implementation and seek design amendment rather than weaken privacy or silently substitute another editor. |

Newsletter element availability should be filtered or grouped only inside the confirmed newsletter context if qualified; inability to hide native unsupported options is not itself a blocker provided they are visibly identified and server validation prevents dispatch. Do not hide, rename or remove normal website elements globally. No dependency on YT Forms to edit emails; its website subscription action is not an email-renderable element.

### Private draft record

Stable draft ID; revision ID and optimistic version; author/editor reference; internal title; localized authored content; subject/sender/reply-to; email style profile version and frozen values; native layout payload plus schema/source theme version; save timestamp; derived validation status and diagnostics. Actual WP persistence follows DD-01. Use private query exposure and capability checks; no search, feed, sitemap, public REST route, oEmbed, front-end template or anonymous preview. If editor requires authenticated REST/custom route, qualify and enforce permissions on every read/write. Publicly accessible approved media is separate from draft privacy.

Preserve original layout structure and native properties even when renderer reports unsupported nodes. Unknown native payload is inert and bounded; do not strip/execute it during save. Editing unsupported content may be unavailable in incompatible theme, but storage and safe admin access remain. Renderer accepts only its explicit manifest projection. No hidden change of non-newsletter context; no global editor modification.

## 4. DD03-03 — Supported element manifest v1

The manifest is versioned by source schema, semantic node type, renderer adapter, allowed fields, default mapping, validation and explicit unsupported-field policy. The native type names below are documented element names or candidate identifiers; exact version-specific shape and active/default properties require source qualification. Do not assume JSON schemas or property names.

| Structure / element | Proposed supported input | HTML projection and plain-text rule | Restrictions |
|---|---|---|---|
| Section | Order, explicit email background, spacing, rows | Table grouping; text in document order | No full viewport effects, parallax, video/background image |
| Row | One column, two simple columns; 1/2–1/2 or 1/3–2/3 (either order), gap, vertical alignment | Responsive table cells with controlled widths and reading order; text left-to-right in authoring order, locale-aware | No nested rows, masonry, custom breakpoints, >2 columns in initial subset |
| Column | Element sequence, supported background/padding and alignment | Table cell content; plain text sequence | No arbitrary flex/grid/custom ordering |
| Headline (native Headline/heading) | Text, heading level, alignment, safe inline style mapping, optional HTTPS link | Semantic heading element with inline type styles; heading separated in text; link destination preserved | No auto text transforms or animation required for meaning |
| Text | Formatted paragraphs, basic emphasis, line breaks, lists and approved links | Safe semantic markup and meaningful text paragraphs/lists/link targets | No raw HTML/script/embed, arbitrary styles, shortcodes or dynamic sources |
| Image | Selected site media asset, explicit dimensions, alt text or marked decorative, optional valid link and alignment | Responsive raster image with dimensions/alt; text alt plus link when meaningful | JPEG/PNG/GIF (static qualification first), no SVG, WebP/AVIF, video, base64 or CID in initial profile; no private assets or external image tracking |
| Button | One or two text-labelled buttons from native items, link, style, alignment | Visible table/anchor-based CTA with accessible text and usable destination; plain text label + URL | Stack or wrap safely; no JS actions, submit, icons-only or custom SVG |
| Divider | Width, alignment, color and simple line spacing | Safe border/table divider; plain-text separator where helpful | No animated or bespoke decoration |
| Required footer (YT News controlled output) | Approved sender identity/context, applicable notice/contact details and protected unsubscribe placeholders | Consistent HTML and text footer outside editable body, both withdrawal options | Cannot delete, conceal or replace with nonfunctional link |

Panel and Grid: not part of baseline v1 manifest. Bounded static panel/grid may later qualify as composition of image/text/button parts; no automatic inclusion or scope promise without owner-approved manifest change. List/quotation or other elements may be considered later; text-block semantic lists already supported. Custom third-party elements, raw HTML/code, Icon/SVG, forms, native Newsletter signup, maps, sliders, galleries, video, accordions, tabs, countdowns, dynamic content queries, nested layouts and interactive widgets are explicitly blocked initially. No silent static screenshot or conversion without qualified manifest and explicit approval.

Property handling: supported → validated and mapped; benign inactive/default metadata → preserve native, ignore only if demonstrably nonsemantic and manifest-whitelisted; explicitly active unsupported or unknown behavior → blocking diagnostic. Known degradations (rounded corners, mobile stacking in specific clients) must be visible and versioned, not omitted meaningful content. Disabled nodes may be excluded only when clearly disabled by author and shown in diagnostics/count; no auto-disable on render failure.

## 5. DD03-04 — Email style profile and responsive behavior

Separate newsletter style values from global YOOtheme theme settings; optional future qualified style-token mapping copies explicit resolved values to an email profile, never consumes entire website CSS or runtime theme state. No global setting edits. Proposed starter profile:

| Setting | Default / allowed design constraint |
|---|---|
| Container | 600 px maximum, 100% fluid width within viewport; bounded editable range 480–640 px qualified |
| Typography | System-safe font stacks (Arial/sans-serif default); body 16 px, line-height 1.5; heading levels with limited controlled sizes; no external web fonts |
| Colors | White message background; dark text; explicit link/CTA color and accessible contrast validation; hex or qualified simple opaque colors |
| Spacing | 24 px section padding, 16 px column gap, bounded nonnegative values 0–48 px; no negative margins |
| Links/buttons | Underlined descriptive text links by default; CTA visible, meaningful text; 44 px target height where client supports it; fallback usable text link |
| Image | Responsive maximum cell width, explicit dimensions/aspect, no distortion; alt text or explicit decorative designation |
| Mobile | Stack columns in authoring order at narrow viewport where supported; fluid/hybrid fallback avoids clipping when media queries ignored; no dependence on media query for core content |
| Dark mode | Maintain readable fallback with explicit colors; do not promise control over client color transforms |
| Payload budget | Proposed warning at 80 KB and block at 100 KB canonical HTML after worst-case permitted substitutions; separate image byte guidance and MIME/transport limits DD-06. Not a guarantee against client clipping. |

Renderer uses presentation tables for layout, semantic headings/text/image/link markup, safe inline style declarations from typed values, limited renderer-owned responsive stylesheet only if qualified. No arbitrary CSS input, CSS variables, flex/grid dependency, scripts, external stylesheets, animation, background images, forms or embeds. Ensure actual rendered links and content remain readable with CSS stripped or images disabled; columns remain navigable in document order. Explicit fallback differences may include square buttons, nonidentical fonts and spacing. Qualify 320/375/600 px viewport and wide desktop. If a column ratio cannot maintain usable reading order and no horizontal clipping in qualified clients, block it or return for design amendment, not claim universal stacking.

## 6. DD03-05 — Renderer stages and artifact

Input is an immutable copy of selected draft revision and approved profile; no database mutations, provider calls, network fetch, executing YOOtheme dynamic source, shortcode, PHP, JavaScript or arbitrary frontend CSS/render pipeline. Mode and context supplied explicitly, no request-dependent theme defaults. Authoring may save its native layout separately; validated email renderer can operate on captured compatible layout and manifest without live theme execution.

Pipeline:
1. Bounded parse, schema/version check, depth/node/payload quotas, manifest lookup; reject malformed tree, unsupported fields, invalid types, recursion and unknown executable semantics.
2. Normalize to typed semantic email intermediate representation (section/row/column/heading/rich-text/image/button/divider and generated footer). Carry source path/node diagnostic and deterministic ordering. Rich text parsed as explicit allowlist, not executed.
3. Resolve approved style values, absolute URL/site origin values and selected asset metadata from frozen input, validate dimensions/contrast/link context and required fields; no remote reads. Classify blocking errors vs explicit nonblocking qualified fallback warnings.
4. Serialize canonical UTF-8 HTML document and semantic plain-text alternative from same representation. Plain text preserves heading order, paragraphs, link targets, meaningful image alt, footer and withdrawal placeholders; not simply tag stripping. Stable serialization, escaping, whitespace normalization only when semantically appropriate, no random IDs/timestamps in base artifact.
5. Validate generated markup/URLs, quotas and typed placeholder inventory; compute content digest over canonical artifact and manifest/profile versions, input revision, asset references and required substitution schema. Return result/diagnostics; no send or campaign state mutation.
6. Only a valid current artifact may be approved; freeze canonical data under Campaign owner and verify revision matches author intent. DD-05 defines approval transaction; change after approval makes new draft/artifact, not mutation.

Artifact fields: draft/revision ID; native source/schema version; manifest and renderer version; explicit email style profile and language/reading direction; canonical HTML and text; subject/sender/reply-to candidate values; asset manifest and URL base; placeholder inventory/version; diagnostics and validated state; deterministic digest and content byte count. Campaign approval adds immutable selection/provider identity and exact artifact identity. Do not regenerate already approved artifact from current theme or settings at delivery. Renderer upgrades never rewrite existing historical artifacts. If prior artifact no longer meets required safety/substitution/provider readiness, block rather than silently reinterpret; revision review required.

## 7. DD03-06 — Images, URLs and media

Use selected public WordPress Media Library raster assets as primary path. Validate selected attachment reference, actual allowed raster type, stable public HTTPS URL, appropriate size and dimensions/alt metadata; no private/admin/authenticated URL or expiring download token. Resolve relative paths against explicit frozen canonical site base without trusting request host. Assets can be publicly served without publishing draft content. Use explicit approved image variant rather than blindly copy responsive website srcset/lazy-load attributes. No network calls from renderer, no SSRF-prone remote probes, no upload from arbitrary URL, no arbitrary SVG/HTML/documents, signed private URLs, transparent tracking pixels, base64 or embedded executable media. Externally hosted images not included in initial qualified media policy unless separately reviewed (remote content may observe recipient IP or change after approval). External public HTTPS destination links allowed if validated; no automatic redirects or tracking rewriting. Proposed link schemes HTTPS and deliberately chosen safe mailto where qualified, no javascript/data/file, credential-bearing URL, control chars, protocol-relative URL or malformed host. Required unsubscribe routes are HTTPS. Never fetch destination just to validate syntax.

Asset manifest captures attachment ID, selected variant, absolute URL, dimensions, content type and version/fingerprint if available from trusted metadata. Frozen artifact means rendered message bytes/URLs immutable; **remote image bytes can change or disappear after delivery**. Prefer stable version-specific public asset paths under WordPress media policy; if available local content fingerprint, pre-launch compare current reference and block unexpected change; do not guarantee lifetime asset immutability or indefinitely duplicate media without approved policy. DD-05 handoff checks and DD-07 asset access/retention determine qualification. Missing asset at validation blocks; rendering with images disabled still shows meaningful content. Preview should not silently load unqualified remote content or expose private drafts via image referrers.

## 8. DD03-07/08 — Preview, export, language and substitutions

| Surface | Required behavior |
|---|---|
| Native editor canvas | Layout authoring aid, not final email appearance; explicit link to canonical email preview. |
| Email preview | Render captured artifact with safe synthetic substitution context in isolated/sandboxed display; desktop/mobile widths and HTML/plain-text tab. No subscriber lookup or live token generation. Disable external navigation/action by default; any sandbox/asset-display differences labelled. |
| HTML export | Authorized private download of canonical template with documented inert placeholder markers and explicit not-ready-for-bulk-send warning; no real recipient addresses, live tokens or provider credentials. Export is derived from same artifact, not second renderer. |
| Plain-text preview/export | Derived from same semantic representation; protected placeholder inventory and link target semantics preserved. |
| Test send | Separate nomination and capture/authorized staged workflow DD-05/06; same approved candidate artifact and synthetic or safe expressly scoped test substitution, no subscriber activation/suppression or campaign creation. |
| Campaign delivery | Exact approved artifact plus narrowly qualified contextual substitutions. HTML/plain-text inserted using encoding appropriate to context; fail on missing/unknown/duplicate mismatched placeholder or unapproved provider rewrite. No per-recipient regeneration from draft. |

Typed placeholder scope in 1.0: list-origin withdrawal URL and global withdrawal URL, approved stable sender/controller/contact context where needed (prefer canonical literal settings); no free-form template syntax, arbitrary properties, subscriber names/profile personalization, tracking tokens, dynamic WordPress queries or arbitrary URL replacement. Subscriber scope comes from DD-02 qualifying origin set, not editor-authored values. Never expose raw subscriber IDs/email in public links. Unsubscribe tokens are minted/validated by owning Audience workflow, not renderer, and real tokens never in preview, export, logs or fixtures. If provider mandates different syntax, DD-06 must prove mapping preserves both withdrawal scopes and content; otherwise block integration. Distinguish exact canonical template bytes from explicitly authorized delivery encoding, substitution and mail-client transformations. Test actual captures, not merely hash of base template.

Footer is mandatory and outside editable element sequence: understandable unsubscribe-from-this-list(s) and unsubscribe-all actions, sender identification and configured controller/contact information, plus any context approved for production deployment. Text alternative equivalent. Generated labels localized from frozen campaign language, authored content not machine-translated or silently changed. Site/user locale for admin as appropriate; campaign authored language explicitly chosen/default site language, captured in artifact, no per-subscriber multilingual campaign orchestration or preference centre in scope. Support semantic UTF-8, document language and reading direction (qualify Latin and RTL fixtures before claiming support). Native one-click mail header only if DD-06 qualifies RFC 8058/DKIM; manual body/plain-text withdrawal required regardless.

## 9. DD03-09 — Validation and security

- All editor/draft/preview/export operations authorization and server-side validation; no anonymous preview or public artifact route. Never trust user-visible element library filter as validation.
- Rich text allowed semantic tags for text, p, br, strong/em, lists, and qualified links; reject or explicitly diagnose unsupported semantics. Strip nonfunctional editor metadata only under manifest; malicious payload blocks artifact, not silently convert active content. Escape according to HTML text/attribute/URL contexts. No inline event handlers, form or iframe, script, SVG, remote styles, custom CSS functions, markup injected via subject/sender/address, arbitrary comments or conditional blocks from author input.
- Preview isolated without script, form submission, inherited admin origin capabilities or external navigation or real unsubscribe effects. Display canonical HTML via qualified sandbox; state any preview-only restrictions so no false visual-fidelity claim. No remote renderer with private content. No hidden tracking.
- Proposed payload limits: native layout 512 KiB, normalized max depth 8, max 250 semantic nodes, max 2 columns per row; reject rather than truncate unknown. Resource/time limits and image size qualification in testing; these limits are design proposals, not measured host performance.
- Diagnostics include code/severity, source element path, property and human remedy; no credentials, raw token, personal address or untrusted HTML rendered into admin diagnostics. Blocking: unsupported active element/property, invalid schema, invalid link/required alt, unavailable asset, insecure URL, missing mandatory footer, unsafe placeholder, invalid author metadata or byte limit. Warnings only approved nonsemantic/degradation differences; require review before launch DD-05.
- No preview/export/save/test-button action automatically creates campaign or performs external dispatch. If authoring capability disappears, existing approved artifacts remain stored; dependent actions blocked if readiness cannot be established. No automatic resend.

## 10. DD03-10 — Qualification and planned verification

### Native editor capability gate

Before authoring implementation acceptance, obtain legitimately available YOOtheme Pro 5.0.58, .59 and selected later stable install with exact versions and inspect actual private context extension, layout serialization/version, supported-property defaults and event/save behavior. Read-only inspection/practical tests require separate authorization; no copy/distribution of proprietary theme code inside plugin. Verify on approved DD-01 WordPress/PHP/database matrix. Mandatory gate:
- Private draft opens actual builder, native core structure and elements editable; existing drafts survive disable/re-enable; save/cancel/reopen preserves content; stale save controlled.
- No public post/feed/search/archive/anonymous endpoint leaks; ability to constrain only newsletter context; no global style/template or other page mutation; YT Forms/Icons ordinary behavior unchanged.
- Manifest version fixtures describe precisely observed field names/types and active/default status; unknown future behavior blocked, newer theme not rejected by version number alone. If context unsafe or unsupported, do not release claimed authoring; return for design review.

### Representative email client matrix

Browser canonical preview at 320, 375, 600 and desktop viewport; isolated captures and, after separately authorized staging, actual mail display in Gmail web and mobile (Android/iOS as available), Apple Mail macOS/iOS, Outlook classic Windows, new Outlook/Outlook web, Thunderbird. Exact client versions, OS, image-on/off, light/dark mode and provider path recorded. No claim that all available client versions are supported without evidence. When owner lacks a client, identify evidence gap and choose separately approved controlled tester/service with synthetic content or declare limitation; no sending private drafts/subscribers to third-party testing by default.

Pass criteria: correct content order and CTA/links; no unintended clipping or horizontal scroll in qualified narrow viewport; footer visible and both actions usable; plain text understandable; images scaled or meaningful alt shown; graceful fallback such as font/spacing/radius allowed and recorded. No pixel-identical rendering promise. A failed essential content/readability gate blocks affected profile/client claim; return for decision if no feasible fallback.

### Planned acceptance ledger (R01–R24)

| ID | Scenario / acceptance |
|---|---|
| R01 | Actual installed builder opens private newsletter context, save/cancel/reopen preserves native layout and draft revision. |
| R02 | Anonymous query, feed, sitemap, public REST/preview and unauthorized draft edits blocked; existing ordinary page editing unaffected. |
| R03 | Theme missing/below-minimum/unsupported capabilities produce safe diagnostics; compatible later version tested without artificial upper gate. |
| R04 | Context-specific manifest/filter does not mutate normal builder, theme settings, templates, YT Forms or YT Icons. |
| R05 | One-column fixture: each of Headline, Text, Image, Button, Divider generates valid meaningful HTML/text; source order retained. |
| R06 | Two-column ratios/stacking and RTL fixture: content order, links and readability preserved in supported views. |
| R07 | Invalid/unknown structure, active unsupported property, unsupported element (including native signup) blocks launch and reports source path. |
| R08 | Whitelisted disabled/inactive metadata is preserved without unintended output; warning/degradation explicit. |
| R09 | Canonical style profile maps safe colors, sizes, spacing and typography; site global style change cannot mutate frozen artifact. |
| R10 | Deterministic identical input creates byte-identical HTML/text and digest; version/style/revision change detected. |
| R11 | Malicious rich text, script/event handler, CSS injection, shortcode/dynamic source rejected without execution. |
| R12 | URL validation rejects malformed/unsafe schemes, credentials, injection and unsafe asset path without remote fetch. |
| R13 | Qualified public site image, dimensions, alt/decorative and link produce correct artifact; private/missing/unqualified media blocked. |
| R14 | Asset source changed after render diagnosed before launch where fingerprint available; external post-delivery mutability disclosed. |
| R15 | Plain text retains heading, list, link destinations, CTA and both unsubscribe actions; not tag stripping. |
| R16 | Footer required, nonremovable, appropriate language and valid protected placeholders; missing values block. |
| R17 | Preview/export uses canonical artifact identity with synthetic/inert context, no actual subscriber/tokens or external dispatch. |
| R18 | Isolated preview cannot execute script, submit external form, access admin origin or activate live unsubscribe. |
| R19 | Payload/depth/nodes/HTML size limit fixtures produce clear safe errors and no truncation. |
| R20 | Post-approval draft/theme/profile edits or renderer upgrade do not change frozen approved artifact. |
| R21 | Captured test and approved dispatch correspondence: authorized substitutions/encoding only; missing or changed scope fails. |
| R22 | Representative email clients with image off, mobile, desktop and dark/light mode; record readability, fallback and limitations. |
| R23 | Native one-click header only when qualified provider/authentication; body and text unsubscribe work independently; DD-02 integration fixtures. |
| R24 | Unsupported/failing editor route does not create public page or theme patch; return design blocker; no external sending during unapproved work. |

Primary coverage REQ-01.02-01–03, 03-01–03, 04-01–05, 08-03, 09-01/03, 14-03, 15-02, 16-01–04, 18-01–04. Provider, actual dispatch, subscriber tokens, campaign transactions and complete authorization tested in their own later design increments; no tests executed.

## 11. Exit gate and open matters

- O02 supported first manifest and style profile approved above; actual version-specific extension, source field names, default mapping and email client results require qualification. Panel/Grid not automatically included.
- O01/O08 unresolved AR-01 full decision text and final v1.0 scope; reconcile before implementation authorization. Explicit design decisions here do not silently override missing final approved architecture.
- DD-04: inspect stable YT Forms version and qualify additive subscription integration contract; DD-02 audience service remains owner.
- DD-05: artifact approval/queue snapshot, test-send isolation and worker dispatch checks, asset validity recheck.
- DD-06: transport MIME, sender/reply-to validation, unsubscribe tokens/substitution mapping, provider-specific HTML changes, one-click authentication; no calls before separate permission.
- DD-07: permission matrix, endpoint/preview isolation, locale/admin diagnostics, media access/retention, resource limits and production context.
- DD-08: exact requirement trace, tests and standards, pre-implementation review. Further design only after explicit acceptance.

**Approval record (17 December 2026):** “I approve DD03-01 through DD03-10, including the proposed element manifest, style profile and verification plan. Finalize DD-03 v1.0 and authorize DD-04 — YT Forms Integration only. Do not write implementation code.” Original blob `1bee8dc11a796da2c3306a2cc96b8a1352d82764`, commit `809d2bd87e3026b1b69dfd3e611b8d8eb1aab32b`. DD-04 alone authorized; DD-05 onward remain locked; O01/O08 remain pre-implementation blockers.

No implementation, live qualification, connected tests, provider calls or email dispatch performed.
