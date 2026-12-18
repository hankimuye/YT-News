# YT News M02 · First private newsletter draft

18 December 2026 · Server checks passed · Owner confirmed the staging check

[M01 was accepted and M02 authorized](M01-acceptance-M02-entry.md). This is the first step of [IP-01](IP-01-implementation-plan-v1.0.md) under [DD-03](DD-03-yootheme-authoring-email-rendering-v1.0.md). The editor must work on an isolated private draft before the element set and email renderer can expand.

## Staging check

Install `YT_News_0.1.0-alpha.43.zip` over alpha.42 on the isolated site. Keep outbound mail disabled. Leave the audience and site pages alone.

1. Select **YT News → Newsletters → Create and open draft**. The suggested title is fine.
2. In YOOtheme, change the wording of both the headline and the paragraph. Save and close.
3. Under **Private drafts**, select **Edit with YOOtheme** on that draft. Both changes should still be there.

If the editor opens a website page, close it without saving. Report where the check stopped and any visible error, without copying private URLs or tokens.

## Owner result

The owner reported success with the private Headline and Text edit, save and reopen flow on the reported YOOtheme Pro 5.0.59 staging site and requested continued development. Broader layout editing, the ordinary page comparison in a browser and other theme versions were outside this short check. M02 remains in progress.

## Build identity

| Item | Value |
|---|---|
| Branch | `m02-native-authoring` |
| Acceptance record | `2d57bba3a1200f6f7999ccffcbb88e2a21b8bbca` |
| Product and tests | `833eb6fed87bc1176901984e1e7eb1819453b3df` |
| ZIP | 224,654 bytes, 39 files beneath `yt-news/`, integrity and contents checked against source |
| SHA-256 | `6b18c79eba0950e1b4e536e720fea819520f98d3ff908b0e5f38d59f446cd782` |

## What changed

The private WordPress post type uses a generic title and an empty body. Protected metadata holds the actual title and versioned layout. A save compares the expected revision and editor identity before updating the history. Concurrent or stale edits cannot silently replace the saved version. The list shows the latest 20 drafts. The proof limits one draft to 100 revisions or 4 MiB of history. Drafts from another theme version remain stored and cannot be reopened until compatibility is reviewed.

Editing requires the YT News newsletter permission, WordPress theme editing privileges, HTTPS on one origin, a ready single-site foundation with delivery locked, and an active compatible YOOtheme Pro installation. The installed customizer opens in the builder section. Signed, authenticated preview and save requests are separate from ordinary page editing. The preview uses the installed builder on a validated Headline and Text layout. Unsupported edits leave the saved copy intact. The launch, preview and save integration depends on the theme's request format and must be checked again after theme changes.

No theme source ships in this ZIP. There is no new database table, public newsletter page, email renderer, campaign or delivery action. Backups of newsletter drafts must include the WordPress posts and post metadata tables. The M01 audience recovery checkpoint alone does not include them.

## Local results

The [editor tests](../tests/editor/README.md) used disposable WordPress 7.0 core files at `b16cd68ea199838d8f9daf0ff7e3f35042ba0ad0`, PHP 8.4.29 CLI and MySQL 8.4.13. Unmodified owner-supplied themes were loaded separately. The runner submitted private requests using WordPress and the active theme's server responses. No browser scripts ran.

| Check | Result | Coverage |
|---|---|---|
| Native routes on YOOtheme Pro 5.0.58 | 46 passed | Launch, preview, discard, save twice, reopen, access and site isolation |
| Native routes on YOOtheme Pro 5.0.59 | 46 passed | Same checks on the staging theme version |
| Layout | 56 passed | Starter layout, text edits, rejected structures and unsafe content |
| Draft storage | 30 passed | Private metadata, revisions and a write conflict on two database connections |
| WordPress replacement from alpha.42 | 60 passed | Existing audience and links, roles, lifecycle and dispatch lock |
| Audience database regression | 179 passed | Local audience and privacy operations |
| Isolated regression | 665 passed and two GET renders | Foundation, access, operations and visitor pages |

The private route rejected anonymous requests, ordinary editor access, invalid tokens, stale saves and attempts to write website configuration. Tests checked ordinary page content, controls, widgets, saved theme settings and unsaved site settings before and after the private edit. The record was absent from public search, feed and sitemap results. No test sent email.

## Remaining evidence

R01 and R02 have server evidence. The owner confirmed the private draft check above. The separate ordinary-page comparison and the other theme version have server evidence only. The owner's reported WordPress 7.2, PHP 8.5, Apache and database server 8.0.46-37 differ from the local setup. R24 remains a stop condition if the private route fails. S06 has evidence for page isolation only. The interactive canvas does not qualify as the future inert email preview or export.

M02 stays open. The earlier M01 staging observations about address format and housekeeping remain documented. No authorization for a main merge, Forms4YT changes, mail or M03 is implied.
