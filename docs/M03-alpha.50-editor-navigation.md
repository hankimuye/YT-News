# Alpha.50 · Newsletter editor navigation

## Change

YOOtheme Pro 5.0.59 creates a Home screen above the parentless Newsletter panel. In the private customizer the top Back link could reach that extra screen. The signed editor now marks its Newsletter panel and loads one CSS rule in that editor's head. The root link is hidden from view, focus and pointer input while the native header retains its layout. A nested panel keeps its own Back link. Close retains the WordPress newsletter list as its destination.

No changes to the theme, browser history, website editor, save handler, image rules, mobile button sizing, campaign storage or delivery controls. The rule uses CSS :has() and the current theme's sidebar structure. Recheck after a theme change. The button can still extend beyond the visible area on a narrow screen. Use desktop for image editing.

## Verification

The previous build reproduced both the extra Home screen and the 500-pixel panel at a 390-pixel viewport. Alpha.50 passed a new offline browser regression using WordPress 7.0, PHP 8.4.28, MySQL 8.4.13, YOOtheme Pro 5.0.59 and a synthetic PNG attachment.

- Chromium desktop at 1366 × 860 opened the real builder, added an Image element and selected an existing PNG in the WordPress Media Library. Element Back returned to Newsletter, where the top Back link was hidden. Save Layout persisted the new image and alt text. Close requested the newsletter list URL. Reopening recovered both values.
- WebKit at 390 × 844 reopened the saved draft, exposed Back inside the image settings and returned to the Newsletter panel on tap. The extra Back link was hidden. This is browser emulation. A physical phone and saving on a phone remain unqualified.
- The harness intercepts all requests, blocks external origins and uses the local PHP handlers. The Close destination is a URL assertion with a local stand-in. No connected WordPress site or live mailbox was used.

| Verification | Passed |
|---|---:|
| Access, consent, privacy and retention suites | 665 |
| InnoDB suite | 179 |
| WordPress upgrade from alpha.49 | 60 |
| Content, layout, profile, media and rendering | 709 |
| Storage, native editing, previews and historical layout migration | 50 + 83 + 93 + 34 |
| Campaigns, audience plan, proof, integration, timing and rehearsal approval | 46 + 27 + 65 + 55 + 134 + 81 |
| Regression total | 2,281 |
| Additional clean installation, Dutch diagnostics and browser runs | 56 + 5 + 6 |

All passed. Also verified the 86 PHP files with PHP lint, checked both public fragment forms and confirmed the 1,092-key Dutch catalog loads. Only 5.0.59 was activated. The migration test uses historical data.

The staging archive contains 57 files, 308,770 bytes. SHA-256 `67a8a19391b3d2d795629ff28edb1f34cdb716b241e40703abc5cf1ae6f5f464`. Verified contents match the plugin sources. Back up before replacing alpha.49 on isolated staging. Existing drafts remain in place. No additional setup is needed for this fix.
